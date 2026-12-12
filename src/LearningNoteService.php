<?php

declare(strict_types=1);

namespace voku\AgentLearning;

use DateTimeImmutable;
use DateTimeInterface;

final readonly class LearningNoteService
{
    public function __construct(
        private FindingRepository $findingRepository = new FindingRepository(),
        private ProposalRepository $proposalRepository = new ProposalRepository(),
        private LearningNoteRepository $noteRepository = new LearningNoteRepository(),
        private RecordIdGenerator $idGenerator = new RecordIdGenerator(),
        private RedactionGuard $redactionGuard = new RedactionGuard(),
        private ?LearningLineageService $lineageService = null,
    ) {
    }

    /**
     * The same service validating Findings against $taskIdPattern instead of the
     * default pattern, including the lineage rebuild after a write.
     */
    public function withTaskIdPattern(string $taskIdPattern): self
    {
        $findingRepository = new FindingRepository(new FindingValidator(taskIdPattern: $taskIdPattern));
        $reader = new self($findingRepository, $this->proposalRepository, $this->noteRepository, $this->idGenerator, $this->redactionGuard);

        return new self(
            $findingRepository,
            $this->proposalRepository,
            $this->noteRepository,
            $this->idGenerator,
            $this->redactionGuard,
            $this->lineageService ?? new LearningLineageService(noteService: $reader, noteRepository: $this->noteRepository, taskIdPattern: $taskIdPattern),
        );
    }

    /**
     * Whether one Finding could source a LearningNote right now.
     *
     * Read-only: this is the same rule `prepare()` enforces, evaluated without
     * writing anything and without stopping at the first problem, so a caller
     * can ask "is any of this reusable yet" instead of only "promote this now".
     */
    public function promotionReadiness(string $root, string $findingId): LearningNotePromotionReadiness
    {
        $findingsById = $this->findingRepository->loadAll($root);

        return $this->readinessFor($findingId, $findingsById[$findingId] ?? null);
    }

    /**
     * Readiness for every Finding a note could conceivably come from.
     *
     * Findings the lifecycle has already closed out - invalidated, rejected,
     * superseded, archived - are not candidates and are omitted rather than
     * listed as blocked, because they are not waiting for anything.
     *
     * @return list<LearningNotePromotionReadiness> ordered by Finding id
     */
    public function candidatePromotionReadiness(string $root): array
    {
        $findings = $this->findingRepository->loadAll($root);
        ksort($findings, SORT_STRING);

        $readiness = [];
        foreach ($findings as $findingId => $finding) {
            if (!in_array($finding->status, [FindingStatus::VALIDATED, FindingStatus::CONSOLIDATED], true)) {
                continue;
            }
            $readiness[] = $this->readinessFor((string) $findingId, $finding);
        }

        return $readiness;
    }

    private function readinessFor(string $findingId, ?Finding $finding): LearningNotePromotionReadiness
    {
        if ($finding === null) {
            return new LearningNotePromotionReadiness(
                $findingId,
                false,
                [LearningNotePromotionReadiness::BLOCKER_MISSING],
            );
        }

        $blockers = [];
        if (!in_array($finding->status, [FindingStatus::VALIDATED, FindingStatus::CONSOLIDATED], true)) {
            $blockers[] = LearningNotePromotionReadiness::BLOCKER_STATUS;
        }
        if ($finding->classification !== LearningClassification::ADD_LEARNING_NOTE) {
            $blockers[] = LearningNotePromotionReadiness::BLOCKER_CLASSIFICATION;
        }
        if ($finding->patternKey === null || trim($finding->patternKey) === '') {
            $blockers[] = LearningNotePromotionReadiness::BLOCKER_PATTERN_KEY;
        }
        if ($finding->validationCase === null) {
            $blockers[] = LearningNotePromotionReadiness::BLOCKER_VALIDATION_CASE;
        }
        if ($finding->validatedConclusion === null || trim($finding->validatedConclusion) === '') {
            $blockers[] = LearningNotePromotionReadiness::BLOCKER_VALIDATED_CONCLUSION;
        }

        return new LearningNotePromotionReadiness(
            $finding->id,
            $blockers === [],
            $blockers,
            $finding->patternKey,
        );
    }

    private function blockerMessage(string $blocker): string
    {
        return match ($blocker) {
            LearningNotePromotionReadiness::BLOCKER_MISSING => 'LearningNote source Finding does not exist',
            LearningNotePromotionReadiness::BLOCKER_STATUS => 'LearningNote source Finding must be validated or consolidated',
            LearningNotePromotionReadiness::BLOCKER_CLASSIFICATION => 'LearningNote source Finding must be classified ADD_LEARNING_NOTE',
            LearningNotePromotionReadiness::BLOCKER_PATTERN_KEY => 'LearningNote source Finding requires pattern_key',
            LearningNotePromotionReadiness::BLOCKER_VALIDATION_CASE => 'LearningNote source Finding requires validation_case',
            LearningNotePromotionReadiness::BLOCKER_VALIDATED_CONCLUSION => 'LearningNote source Finding requires validated_conclusion',
            default => 'LearningNote source Finding cannot be promoted',
        };
    }

    /** @param list<string> $findingIds */
    public function prepare(string $root, array $findingIds, ?string $projectRoot = null): LearningNotePreparation
    {
        if ($findingIds === []) {
            throw new ValidationException($root, null, null, 'LearningNote prepare requires at least one Finding');
        }

        $findingsById = $this->findingRepository->loadAll($root);
        /** @var list<Finding> $selected */
        $selected = [];
        foreach (array_values(array_unique($findingIds)) as $findingId) {
            $finding = $findingsById[$findingId] ?? null;
            $readiness = $this->readinessFor($findingId, $finding);
            if (!$readiness->promotable) {
                throw new ValidationException($root, null, $findingId, $this->blockerMessage($readiness->blockers[0]));
            }
            /** @var Finding $finding */
            $selected[] = $finding;
        }

        $patternKey = $selected[0]->patternKey;
        $validationCase = $selected[0]->validationCase;
        foreach ($selected as $finding) {
            if ($finding->patternKey !== $patternKey) {
                throw new ValidationException($root, null, $finding->id, 'LearningNote prepare cannot merge different pattern_key values');
            }
            if ($finding->validationCase?->toArray() !== $validationCase?->toArray()) {
                throw new ValidationException($root, null, $finding->id, 'LearningNote source Findings disagree on validation_case');
            }
        }
        if ($patternKey === null || $validationCase === null) {
            throw new ValidationException($root, null, null, 'LearningNote prepare lost required classification metadata');
        }

        $scope = [];
        $findingPayloads = [];
        foreach ($selected as $finding) {
            $scope = array_merge($scope, $finding->scope);
            $findingPayloads[] = [
                'id' => $finding->id,
                'task_id' => $finding->taskId,
                'scope' => $finding->scope,
                'observation' => $finding->observation,
                'hypothesis' => $finding->hypothesis,
                'validated_conclusion' => (string) $finding->validatedConclusion,
                'evidence' => $finding->evidence,
            ];
        }
        $scope = $this->sortedUniqueStrings($scope);

        $projectRoot ??= (new LearningProjectPaths())->projectRootForLearningRoot($root);
        $existing = $this->noteRepository->findActiveByPatternKey($root, $patternKey);
        if ($existing !== null) {
            $this->assertStoredLineage($root, $existing);
        }
        if ($scope === [] && $existing === null) {
            throw new ValidationException(
                $root,
                null,
                $selected[0]->id,
                'LearningNote source Findings have no scope; add a validated Finding for the same pattern_key whose scope names the lesson\'s home',
            );
        }
        $existingProjection = $existing === null ? null : $this->project($existing, $projectRoot);
        $overlapCandidates = [];
        foreach ($this->noteRepository->loadActive($root) as $note) {
            $this->assertStoredLineage($root, $note);
            if ($existing !== null && $note->id === $existing->id) {
                continue;
            }
            $scopeOverlap = array_values(array_intersect($scope, $note->scope));
            if ($scopeOverlap === []) {
                continue;
            }
            sort($scopeOverlap, SORT_STRING);
            $overlapCandidates[] = [
                'id' => $note->id,
                'pattern_key' => $note->patternKey,
                'scope_overlap' => $scopeOverlap,
                'tag_overlap' => [],
            ];
        }
        usort($overlapCandidates, static fn (array $left, array $right): int => $left['id'] <=> $right['id']);

        return new LearningNotePreparation(
            patternKey: $patternKey,
            validationCase: $validationCase,
            scope: $scope,
            findings: $findingPayloads,
            existingNote: $existingProjection,
            overlapCandidates: $overlapCandidates,
        );
    }

    public function publish(string $root, LearningNoteDraft $draft, ?string $projectRoot = null): LearningNoteProjection
    {
        $preparation = $this->prepare($root, $draft->sourceFindings, $projectRoot);
        $findingsById = $this->findingRepository->loadAll($root);
        $proposalsById = $this->proposalRepository->loadAll($root, $findingsById);
        foreach ($draft->sourceProposals as $proposalId) {
            if (!isset($proposalsById[$proposalId])) {
                throw new ValidationException($root, null, $proposalId, 'LearningNote source Proposal does not exist');
            }
        }

        $existing = $this->noteRepository->findActiveByPatternKey($root, $preparation->patternKey);
        if ($existing !== null && $draft->id !== null && $draft->id !== $existing->id) {
            throw new ValidationException($root, null, $draft->id, 'active pattern_key is already owned by LearningNote ' . $existing->id);
        }
        if ($existing === null && $draft->id !== null && $this->noteRepository->find($root, $draft->id) !== null) {
            throw new ValidationException($root, null, $draft->id, 'LearningNote ID already exists');
        }

        $id = $existing instanceof LearningNote
            ? $existing->id
            : ($draft->id ?? $this->idGenerator->generate('learning-note'));
        $now = (new DateTimeImmutable('now'))->format(DateTimeInterface::ATOM);
        $existingScope = $existing instanceof LearningNote ? $existing->scope : [];
        $existingTags = $existing instanceof LearningNote ? $existing->tags : [];
        $existingSourceFindings = $existing instanceof LearningNote ? $existing->sourceFindings : [];
        $existingSourceProposals = $existing instanceof LearningNote ? $existing->sourceProposals : [];
        $existingRepositoryEvidence = $existing instanceof LearningNote ? $existing->repositoryEvidence : [];
        $scope = $this->sortedUniqueStrings(array_merge($existingScope, $preparation->scope));
        $tags = $this->sortedUniqueStrings(array_merge($existingTags, $draft->tags));
        $sourceFindings = $this->sortedUniqueStrings(array_merge($existingSourceFindings, $draft->sourceFindings));
        $sourceProposals = $this->sortedUniqueStrings(array_merge($existingSourceProposals, $draft->sourceProposals));
        $repositoryEvidence = $this->mergeRepositoryEvidence(
            $existingRepositoryEvidence,
            $draft->repositoryEvidence,
        );
        $createdAt = $existing instanceof LearningNote ? $existing->createdAt : $now;

        $note = new LearningNote(
            id: $id,
            patternKey: $preparation->patternKey,
            status: LearningNoteStatus::ACTIVE,
            scope: $scope,
            tags: $tags,
            sourceFindings: $sourceFindings,
            sourceProposals: $sourceProposals,
            validationCase: $preparation->validationCase,
            repositoryEvidence: $repositoryEvidence,
            content: $draft->content,
            createdAt: $createdAt,
            updatedAt: $now,
        );
        $this->assertStoredLineage($root, $note);
        $this->redactionGuard->assertSafeValue($note->toArray(), 'LearningNote ' . $id, null, $id);
        $this->noteRepository->publish($root, $note);

        $projectRoot ??= (new LearningProjectPaths())->projectRootForLearningRoot($root);
        ($this->lineageService ?? new LearningLineageService())->rebuild($root, $projectRoot);

        return $this->project($note, $projectRoot);
    }

    public function retire(string $root, string $id, string $reason): LearningNoteProjection
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new ValidationException($root, null, $id, 'LearningNote retirement requires a reason');
        }
        $existing = $this->noteRepository->find($root, $id);
        if ($existing === null || $existing->status !== LearningNoteStatus::ACTIVE) {
            throw new ValidationException($root, null, $id, 'active LearningNote not found');
        }
        $this->assertStoredLineage($root, $existing);
        $retired = new LearningNote(
            id: $existing->id,
            patternKey: $existing->patternKey,
            status: LearningNoteStatus::RETIRED,
            scope: $existing->scope,
            tags: $existing->tags,
            sourceFindings: $existing->sourceFindings,
            sourceProposals: $existing->sourceProposals,
            validationCase: $existing->validationCase,
            repositoryEvidence: $existing->repositoryEvidence,
            content: $existing->content,
            createdAt: $existing->createdAt,
            updatedAt: (new DateTimeImmutable('now'))->format(DateTimeInterface::ATOM),
            retiredReason: $reason,
        );
        $this->redactionGuard->assertSafeValue($retired->toArray(), 'LearningNote ' . $id, null, $id);
        $this->noteRepository->publish($root, $retired);
        $this->noteRepository->removeActive($root, $id);
        $projectRoot = (new LearningProjectPaths())->projectRootForLearningRoot($root);
        ($this->lineageService ?? new LearningLineageService())->rebuild($root, $projectRoot);

        return $this->project($retired, $projectRoot);
    }

    /** @return list<LearningNoteProjection> */
    public function activeProjections(string $root, ?string $projectRoot = null): array
    {
        $projectRoot ??= (new LearningProjectPaths())->projectRootForLearningRoot($root);
        $notes = $this->noteRepository->loadActive($root);
        if ($notes === []) {
            return [];
        }

        $findingsById = $this->findingRepository->loadAll($root);
        $proposalsById = null;
        $result = [];
        foreach ($notes as $note) {
            $this->assertStoredFindingLineage($root, $note, $findingsById);
            if ($proposalsById === null) {
                $proposalsById = $this->proposalRepository->loadAll($root, $findingsById);
            }
            $this->assertStoredProposalLineage($root, $note, $proposalsById);
            $result[] = $this->project($note, $projectRoot);
        }
        usort($result, static fn (LearningNoteProjection $left, LearningNoteProjection $right): int => $left->id <=> $right->id);

        return $result;
    }

    public function reviewEvidence(string $root, string $id, ?string $projectRoot = null): LearningNoteEvidenceReview
    {
        $note = $this->noteRepository->find($root, $id);
        if ($note === null || $note->status !== LearningNoteStatus::ACTIVE) {
            throw new ValidationException($root, null, $id, 'active LearningNote not found');
        }
        $this->assertStoredLineage($root, $note);
        $projectRoot ??= (new LearningProjectPaths())->projectRootForLearningRoot($root);

        return $this->reviewEvidenceForNote($note, $projectRoot);
    }

    /**
     * Replace one active note's repository-evidence path after a content-identical move.
     *
     * This is deliberately narrower than publishing a revised note: the replacement
     * file must resolve inside the project root and retain the exact recorded bytes.
     * A changed source remains review-needed and needs the normal authoring review.
     */
    public function reanchorEvidence(
        string $root,
        string $id,
        string $fromSourceRef,
        string $toSourceRef,
        ?string $projectRoot = null,
    ): LearningNoteProjection {
        $note = $this->noteRepository->find($root, $id);
        if ($note === null || $note->status !== LearningNoteStatus::ACTIVE) {
            throw new ValidationException($root, null, $id, 'active LearningNote not found');
        }
        $this->assertStoredLineage($root, $note);
        $projectRoot ??= (new LearningProjectPaths())->projectRootForLearningRoot($root);

        $placeholderHash = str_repeat('0', 64);
        $from = new LearningNoteRepositoryEvidence($fromSourceRef, $placeholderHash);
        $to = new LearningNoteRepositoryEvidence($toSourceRef, $placeholderHash);
        if ($from->sourceRef === $to->sourceRef) {
            throw new ValidationException($root, null, $id, 'LearningNote evidence re-anchor source and target must differ');
        }

        $reanchoredEvidence = [];
        $replaced = false;
        foreach ($note->repositoryEvidence as $evidence) {
            if ($evidence->sourceRef !== $from->sourceRef) {
                $reanchoredEvidence[] = $evidence;
                continue;
            }

            $replacement = new LearningNoteRepositoryEvidence($to->sourceRef, $evidence->sha256);
            $actualHash = $this->currentEvidenceHash($projectRoot, $replacement, $id);
            if (!hash_equals($evidence->sha256, $actualHash)) {
                throw new ValidationException(
                    $root,
                    null,
                    $id,
                    'LearningNote evidence re-anchor target content does not match the recorded SHA-256',
                );
            }
            $reanchoredEvidence[] = $replacement;
            $replaced = true;
        }
        if (!$replaced) {
            throw new ValidationException($root, null, $id, 'LearningNote evidence re-anchor source is not recorded on the active note');
        }

        $sourceRefs = array_map(static fn (LearningNoteRepositoryEvidence $evidence): string => $evidence->sourceRef, $reanchoredEvidence);
        if (count($sourceRefs) !== count(array_unique($sourceRefs))) {
            throw new ValidationException($root, null, $id, 'LearningNote evidence re-anchor target duplicates an existing source_ref');
        }
        usort($reanchoredEvidence, static fn (LearningNoteRepositoryEvidence $left, LearningNoteRepositoryEvidence $right): int => $left->sourceRef <=> $right->sourceRef);

        $reanchored = new LearningNote(
            id: $note->id,
            patternKey: $note->patternKey,
            status: $note->status,
            scope: $note->scope,
            tags: $note->tags,
            sourceFindings: $note->sourceFindings,
            sourceProposals: $note->sourceProposals,
            validationCase: $note->validationCase,
            repositoryEvidence: $reanchoredEvidence,
            content: $note->content,
            createdAt: $note->createdAt,
            updatedAt: (new DateTimeImmutable('now'))->format(DateTimeInterface::ATOM),
        );
        $this->redactionGuard->assertSafeValue($reanchored->toArray(), 'LearningNote ' . $id, null, $id);
        $this->noteRepository->publish($root, $reanchored);
        ($this->lineageService ?? new LearningLineageService())->rebuild($root, $projectRoot);

        return $this->project($reanchored, $projectRoot);
    }

    /**
     * Remove one recorded repository-evidence source from an active note (#246).
     *
     * `publish` merges evidence and never removes a source, so a note that recorded the
     * file its own guidance tells agents to edit could not be corrected: it went
     * review-needed on every correct application. This removes exactly one named source.
     * The last source cannot be removed: a note without hashable evidence is a different
     * claim and goes through the normal authoring or retire path.
     */
    public function dropEvidence(
        string $root,
        string $id,
        string $sourceRef,
        ?string $projectRoot = null,
    ): LearningNoteProjection {
        $note = $this->noteRepository->find($root, $id);
        if ($note === null || $note->status !== LearningNoteStatus::ACTIVE) {
            throw new ValidationException($root, null, $id, 'active LearningNote not found');
        }
        $this->assertStoredLineage($root, $note);
        $projectRoot ??= (new LearningProjectPaths())->projectRootForLearningRoot($root);

        $target = new LearningNoteRepositoryEvidence($sourceRef, str_repeat('0', 64));
        $remaining = array_values(array_filter(
            $note->repositoryEvidence,
            static fn (LearningNoteRepositoryEvidence $evidence): bool => $evidence->sourceRef !== $target->sourceRef,
        ));
        if (count($remaining) === count($note->repositoryEvidence)) {
            throw new ValidationException($root, null, $id, 'LearningNote evidence source is not recorded on the active note');
        }
        if ($remaining === []) {
            throw new ValidationException($root, null, $id, 'LearningNote evidence drop would remove the last recorded source; publish or retire the note instead');
        }

        $updated = new LearningNote(
            id: $note->id,
            patternKey: $note->patternKey,
            status: $note->status,
            scope: $note->scope,
            tags: $note->tags,
            sourceFindings: $note->sourceFindings,
            sourceProposals: $note->sourceProposals,
            validationCase: $note->validationCase,
            repositoryEvidence: $remaining,
            content: $note->content,
            createdAt: $note->createdAt,
            updatedAt: (new DateTimeImmutable('now'))->format(DateTimeInterface::ATOM),
        );
        $this->redactionGuard->assertSafeValue($updated->toArray(), 'LearningNote ' . $id, null, $id);
        $this->noteRepository->publish($root, $updated);
        ($this->lineageService ?? new LearningLineageService())->rebuild($root, $projectRoot);

        return $this->project($updated, $projectRoot);
    }

    public function evidenceState(LearningNote $note, string $projectRoot): LearningNoteEvidenceState
    {
        return $this->reviewEvidenceForNote($note, $projectRoot)->evidenceState;
    }

    private function reviewEvidenceForNote(LearningNote $note, string $projectRoot): LearningNoteEvidenceReview
    {
        if ($note->repositoryEvidence === []) {
            return new LearningNoteEvidenceReview(
                noteId: $note->id,
                evidenceState: LearningNoteEvidenceState::NO_HASHABLE_REPOSITORY_EVIDENCE,
                repositoryEvidence: [],
            );
        }

        $realProjectRoot = realpath($projectRoot);
        if ($realProjectRoot === false || !is_dir($realProjectRoot)) {
            throw new ValidationException($projectRoot, null, $note->id, 'LearningNote project root does not exist');
        }
        $projectPrefix = rtrim(str_replace('\\', '/', $realProjectRoot), '/') . '/';
        $overallState = LearningNoteEvidenceState::CURRENT;
        $review = [];

        foreach ($note->repositoryEvidence as $evidence) {
            $path = rtrim($projectRoot, '/\\') . '/' . $evidence->sourceRef;
            if (!is_file($path)) {
                $overallState = LearningNoteEvidenceState::SOURCE_MISSING;
                $review[] = new LearningNoteRepositoryEvidenceReview(
                    sourceRef: $evidence->sourceRef,
                    recordedSha256: $evidence->sha256,
                    currentSha256: null,
                    state: LearningNoteEvidenceState::SOURCE_MISSING,
                );
                continue;
            }

            $realSource = realpath($path);
            if ($realSource === false) {
                $overallState = LearningNoteEvidenceState::SOURCE_MISSING;
                $review[] = new LearningNoteRepositoryEvidenceReview(
                    sourceRef: $evidence->sourceRef,
                    recordedSha256: $evidence->sha256,
                    currentSha256: null,
                    state: LearningNoteEvidenceState::SOURCE_MISSING,
                );
                continue;
            }

            $normalizedSource = str_replace('\\', '/', $realSource);
            if (!str_starts_with($normalizedSource, $projectPrefix)) {
                throw new ValidationException($path, null, $note->id, 'LearningNote repository evidence resolves outside project root');
            }

            $hash = hash_file('sha256', $realSource);
            if (!is_string($hash)) {
                $overallState = LearningNoteEvidenceState::SOURCE_MISSING;
                $review[] = new LearningNoteRepositoryEvidenceReview(
                    sourceRef: $evidence->sourceRef,
                    recordedSha256: $evidence->sha256,
                    currentSha256: null,
                    state: LearningNoteEvidenceState::SOURCE_MISSING,
                );
                continue;
            }

            $state = hash_equals($evidence->sha256, $hash)
                ? LearningNoteEvidenceState::CURRENT
                : LearningNoteEvidenceState::REVIEW_NEEDED;
            if ($state === LearningNoteEvidenceState::REVIEW_NEEDED && $overallState === LearningNoteEvidenceState::CURRENT) {
                $overallState = LearningNoteEvidenceState::REVIEW_NEEDED;
            }
            $review[] = new LearningNoteRepositoryEvidenceReview(
                sourceRef: $evidence->sourceRef,
                recordedSha256: $evidence->sha256,
                currentSha256: $hash,
                state: $state,
            );
        }

        usort(
            $review,
            static fn (LearningNoteRepositoryEvidenceReview $left, LearningNoteRepositoryEvidenceReview $right): int => $left->sourceRef <=> $right->sourceRef,
        );

        return new LearningNoteEvidenceReview(
            noteId: $note->id,
            evidenceState: $overallState,
            repositoryEvidence: $review,
        );
    }

    private function currentEvidenceHash(
        string $projectRoot,
        LearningNoteRepositoryEvidence $evidence,
        string $noteId,
    ): string {
        $realProjectRoot = realpath($projectRoot);
        if ($realProjectRoot === false || !is_dir($realProjectRoot)) {
            throw new ValidationException($projectRoot, null, $noteId, 'LearningNote project root does not exist');
        }
        $path = rtrim($projectRoot, '/\\') . '/' . $evidence->sourceRef;
        if (!is_file($path)) {
            throw new ValidationException($path, null, $noteId, 'LearningNote evidence re-anchor target source is missing');
        }
        $realSource = realpath($path);
        if ($realSource === false) {
            throw new ValidationException($path, null, $noteId, 'LearningNote evidence re-anchor target source is missing');
        }
        $projectPrefix = rtrim(str_replace('\\', '/', $realProjectRoot), '/') . '/';
        $normalizedSource = str_replace('\\', '/', $realSource);
        if (!str_starts_with($normalizedSource, $projectPrefix)) {
            throw new ValidationException($path, null, $noteId, 'LearningNote repository evidence resolves outside project root');
        }
        $hash = hash_file('sha256', $realSource);
        if (!is_string($hash)) {
            throw new ValidationException($path, null, $noteId, 'LearningNote evidence re-anchor target source is unreadable');
        }

        return $hash;
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private function sortedUniqueStrings(array $values): array
    {
        $values = array_values(array_unique(array_map('trim', $values)));
        $values = array_values(array_filter($values, static fn (string $value): bool => $value !== ''));
        sort($values, SORT_STRING);

        return $values;
    }

    /**
     * @param list<LearningNoteRepositoryEvidence> $existing
     * @param list<LearningNoteRepositoryEvidence> $incoming
     * @return list<LearningNoteRepositoryEvidence>
     */
    private function mergeRepositoryEvidence(array $existing, array $incoming): array
    {
        $bySourceRef = [];
        foreach (array_merge($existing, $incoming) as $evidence) {
            $bySourceRef[$evidence->sourceRef] = $evidence;
        }
        ksort($bySourceRef, SORT_STRING);

        return array_values($bySourceRef);
    }

    private function assertStoredLineage(string $root, LearningNote $note): void
    {
        $findingsById = $this->findingRepository->loadAll($root);
        $this->assertStoredFindingLineage($root, $note, $findingsById);

        $proposalsById = $this->proposalRepository->loadAll($root, $findingsById);
        $this->assertStoredProposalLineage($root, $note, $proposalsById);
    }

    /** @param array<string, Finding> $findingsById */
    private function assertStoredFindingLineage(string $root, LearningNote $note, array $findingsById): void
    {
        foreach ($note->sourceFindings as $findingId) {
            if (!isset($findingsById[$findingId])) {
                throw new ValidationException($root, null, $note->id, 'LearningNote source Finding is missing: ' . $findingId);
            }
        }
    }

    /** @param array<string, Proposal> $proposalsById */
    private function assertStoredProposalLineage(string $root, LearningNote $note, array $proposalsById): void
    {
        foreach ($note->sourceProposals as $proposalId) {
            if (!isset($proposalsById[$proposalId])) {
                throw new ValidationException($root, null, $note->id, 'LearningNote source Proposal is missing: ' . $proposalId);
            }
        }
    }

    private function project(LearningNote $note, string $projectRoot): LearningNoteProjection
    {
        return new LearningNoteProjection(
            id: $note->id,
            patternKey: $note->patternKey,
            status: $note->status,
            scope: $note->scope,
            tags: $note->tags,
            sourceFindings: $note->sourceFindings,
            sourceProposals: $note->sourceProposals,
            validationCase: $note->validationCase,
            content: $note->content,
            digest: $note->digest(),
            evidenceState: $this->evidenceState($note, $projectRoot),
        );
    }
}
