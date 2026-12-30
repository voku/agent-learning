<?php

declare(strict_types=1);

namespace voku\AgentLearning;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * Governs state transitions for Proposals (Approve, Reject, Apply).
 */
final class ProposalTransitionManager
{
    /** Validation report fields `apply` requires as non-empty arrays for a constraint Proposal. */
    public const array CONSTRAINT_VALIDATION_ARRAY_FIELDS = ['generated_files', 'tests', 'content_hashes'];

    /** Validation report fields `apply` requires as non-empty strings for a constraint Proposal. */
    public const array CONSTRAINT_VALIDATION_STRING_FIELDS = ['registration_file', 'commit'];

    /** Validation report field `apply` requires as a non-empty object for a constraint Proposal. */
    public const string CONSTRAINT_VALIDATION_RESULT_FIELD = 'validation_result';

    private readonly ProposalLifecycle $lifecycle;

    public function __construct()
    {
        $this->lifecycle = new ProposalLifecycle();
    }

    /**
     * Resolve the absolute path of a proposal file.
     *
     * @param string $proposalId
     * @param string $root
     * @return string
     * @throws ValidationException
     */
    public function resolveProposalPath(string $proposalId, string $root): string
    {
        foreach ($this->lifecycle->directories() as $dir) {
            $path = $root . '/proposals/' . $dir . '/' . $proposalId . '.json';
            if (is_file($path)) {
                return $path;
            }
        }
        throw new ValidationException('', null, $proposalId, 'proposal file not found: ' . $proposalId);
    }

    /**
     * Approve a candidate proposal.
     *
     * @param string $root
     * @param string $proposalId
     * @param string $actor
     * @param string|null $revision the revision that was shown; a record that changed since is refused
     * @throws ValidationException
     */
    public function approve(string $root, string $proposalId, string $actor, ?string $revision = null): void
    {
        if (trim($actor) === '') {
            throw new ValidationException('', null, $proposalId, 'actor name must be explicit');
        }

        $proposalPath = $this->resolveProposalPath($proposalId, $root);
        RecordRevision::assertShown($proposalPath, $proposalId, $revision);
        $read = RecordRevision::ofFile($proposalPath, $proposalId);
        $proposal = (new ProposalParser())->parseFile($proposalPath);

        if ($proposal->status !== ProposalStatus::CANDIDATE) {
            throw new ValidationException($proposalPath, null, $proposalId, 'proposal is not a candidate');
        }

        if (!$proposal->action->canBeApproved()) {
            throw new ValidationException($proposalPath, null, $proposalId, 'proposal with action ' . $proposal->action->value . ' cannot be approved');
        }

        $findingsById = $this->loadValidatedFindings($root);
        foreach ($proposal->sourceFindings as $findingId) {
            $finding = $findingsById[$findingId] ?? null;
            if ($finding === null) {
                throw new ValidationException($proposalPath, null, $proposalId, 'source finding does not exist: ' . $findingId);
            }
            if ($finding->status !== FindingStatus::VALIDATED && $finding->status !== FindingStatus::CONSOLIDATED && $finding->status !== FindingStatus::ARCHIVED) {
                throw new ValidationException($proposalPath, null, $proposalId, 'source finding is not validated, consolidated, or archived: ' . $findingId);
            }
        }

        if ($proposal->target !== null) {
            $allProposals = (new ProposalRepository())->loadAll($root, $findingsById);
            foreach ($allProposals as $p) {
                if ($p->target === $proposal->target && $p->status === ProposalStatus::APPROVED && strcmp($p->createdAt, $proposal->createdAt) > 0) {
                    throw new ValidationException($proposalPath, null, $proposalId, 'newer conflicting proposal already approved for target: ' . $proposal->target);
                }
            }
        }

        $now = new DateTimeImmutable('now');
        $nowStr = $now->format(DateTimeInterface::ATOM);

        $decisionsPath = $root . '/history/decisions.jsonl';

        $data = $proposal->raw;
        $data['status'] = ProposalStatus::APPROVED->value;
        $data['approved_by'] = $actor;
        $data['approved_at'] = $nowStr;

        $updatedContent = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $targetDir = $root . '/proposals/approved';
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0777, true);
        }
        $targetPath = $targetDir . '/' . $proposalId . '.json';

        $decisionLine = fn (): string => json_encode([
            'id' => $this->generateDecisionId($root, $now),
            'proposal_id' => $proposalId,
            'status' => 'approved',
            'approved_by' => $actor,
            'approved_at' => $nowStr,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";

        $this->persistTransition($root, $proposalId, $proposalPath, $targetPath, $updatedContent, $decisionsPath, $decisionLine, 'approval', $read);
    }

    /**
     * Reject a candidate proposal.
     *
     * @param string $root
     * @param string $proposalId
     * @param string $actor
     * @param string $reason
     * @param string|null $revision the revision that was shown; a record that changed since is refused
     * @throws ValidationException
     */
    public function reject(string $root, string $proposalId, string $actor, string $reason, ?string $revision = null): void
    {
        if (trim($actor) === '') {
            throw new ValidationException('', null, $proposalId, 'actor name must be explicit');
        }
        if (trim($reason) === '') {
            throw new ValidationException('', null, $proposalId, 'rejection reason must be explicit');
        }

        $proposalPath = $this->resolveProposalPath($proposalId, $root);
        RecordRevision::assertShown($proposalPath, $proposalId, $revision);
        $read = RecordRevision::ofFile($proposalPath, $proposalId);
        $proposal = (new ProposalParser())->parseFile($proposalPath);

        if ($proposal->status !== ProposalStatus::CANDIDATE) {
            throw new ValidationException($proposalPath, null, $proposalId, 'proposal is not a candidate');
        }

        $now = new DateTimeImmutable('now');
        $nowStr = $now->format(DateTimeInterface::ATOM);
        $rejectedPath = $root . '/history/rejected-proposals.jsonl';

        $data = $this->withTerminalReason($proposal->raw, $reason);
        $data['status'] = ProposalStatus::REJECTED->value;
        $data['rejected_by'] = $actor;
        $data['rejected_at'] = $nowStr;

        $updatedContent = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $targetDir = $root . '/proposals/rejected';
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0777, true);
        }
        $targetPath = $targetDir . '/' . $proposalId . '.json';

        $rejectionLine = fn (): string => json_encode([
            'id' => $this->generateRejectionId($root, $now),
            'proposal_id' => $proposalId,
            'rejected_by' => $actor,
            'rejected_at' => $nowStr,
            'reason' => $reason,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";

        $this->persistTransition($root, $proposalId, $proposalPath, $targetPath, $updatedContent, $rejectedPath, $rejectionLine, 'rejection', $read);
        $this->consolidateSourceFindings($root, $proposal, $actor, 'rejection');
    }

    /**
     * Formally close a candidate NO_DURABLE_LEARNING proposal without approving or
     * rejecting it. Distinct from `reject()`: NO_DURABLE_LEARNING already represents a
     * correct, considered conclusion ("nothing durable to change here"), not a decision
     * the maintainer disagreed with. Before this transition existed, closing such a
     * proposal required misusing `reject()`, producing an audit trail that reads as
     * disapproval for what is actually acceptance of the analysis.
     *
     * @param string $root
     * @param string $proposalId
     * @param string $actor
     * @param string $reason
     * @param string|null $revision the revision that was shown; a record that changed since is refused
     * @throws ValidationException
     */
    public function acknowledge(string $root, string $proposalId, string $actor, string $reason, ?string $revision = null): void
    {
        if (trim($actor) === '') {
            throw new ValidationException('', null, $proposalId, 'actor name must be explicit');
        }
        if (trim($reason) === '') {
            throw new ValidationException('', null, $proposalId, 'acknowledgement reason must be explicit');
        }

        $proposalPath = $this->resolveProposalPath($proposalId, $root);
        RecordRevision::assertShown($proposalPath, $proposalId, $revision);
        $read = RecordRevision::ofFile($proposalPath, $proposalId);
        $proposal = (new ProposalParser())->parseFile($proposalPath);

        if ($proposal->status !== ProposalStatus::CANDIDATE) {
            throw new ValidationException($proposalPath, null, $proposalId, 'proposal is not a candidate');
        }

        if ($proposal->action !== Action::NO_DURABLE_LEARNING) {
            throw new ValidationException($proposalPath, null, $proposalId, 'only a NO_DURABLE_LEARNING proposal can be acknowledged; use approve() or reject() instead');
        }

        $now = new DateTimeImmutable('now');
        $nowStr = $now->format(DateTimeInterface::ATOM);

        $acknowledgedPath = $root . '/history/acknowledged-proposals.jsonl';

        $data = $this->withTerminalReason($proposal->raw, $reason);
        $data['status'] = ProposalStatus::ACKNOWLEDGED->value;
        $data['acknowledged_by'] = $actor;
        $data['acknowledged_at'] = $nowStr;

        $updatedContent = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $targetDir = $root . '/proposals/acknowledged';
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0777, true);
        }
        $targetPath = $targetDir . '/' . $proposalId . '.json';

        $acknowledgementLine = fn (): string => json_encode([
            'id' => $this->generateAcknowledgementId($root, $now),
            'proposal_id' => $proposalId,
            'acknowledged_by' => $actor,
            'acknowledged_at' => $nowStr,
            'reason' => $reason,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";

        $this->persistTransition($root, $proposalId, $proposalPath, $targetPath, $updatedContent, $acknowledgedPath, $acknowledgementLine, 'acknowledgement', $read);
        $this->consolidateSourceFindings($root, $proposal, $actor, 'acknowledgement');
    }

    /**
     * Set the terminal decision's reason without losing why the proposal was made.
     *
     * Readers treat `reason` on a terminal proposal as the decision reason, so it is
     * replaced; the proposal's own rationale moves to `proposal_reason` once and is
     * never overwritten by a later decision. The committed proposal file is then the
     * complete audit record, even where `history/` is not version-controlled.
     *
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     */
    private function withTerminalReason(array $data, string $reason): array
    {
        if (!array_key_exists('proposal_reason', $data) && is_string($data['reason'] ?? null)) {
            $data['proposal_reason'] = $data['reason'];
        }
        $data['reason'] = $reason;

        return $data;
    }

    public function generateAcknowledgementId(string $root, ?DateTimeImmutable $date = null): string
    {
        return $this->generateSequentialHistoryId(
            $root . '/history/acknowledged-proposals.jsonl',
            'acknowledgement.' . ($date ?? new DateTimeImmutable('now'))->format('Y-m-d') . '.',
        );
    }

    /**
     * Retire an applied proposal once its durable change is fully captured in its
     * target skill/doc/memory home, so it stops being read into every future active
     * recall guidance pool. Distinct from `reject()` (which discards a candidate that
     * never took effect) and from `FindingStatus::ARCHIVED`/`CONSOLIDATED` (which only
     * cover findings, not proposals).
     *
     * @param string $root
     * @param string $proposalId
     * @param string $actor
     * @param string $reason
     * @return list<string> active constraint manifests deactivated because they named this proposal as their source
     * @throws ValidationException
     */
    public function retire(
        string $root,
        string $proposalId,
        string $actor,
        string $reason,
        ?string $supersededByProposalId = null,
        ?string $activeConstraintsDirectory = null,
    ): array {
        if (trim($actor) === '') {
            throw new ValidationException('', null, $proposalId, 'actor name must be explicit');
        }
        if (trim($reason) === '') {
            throw new ValidationException('', null, $proposalId, 'retirement reason must be explicit');
        }

        $proposalPath = $this->resolveProposalPath($proposalId, $root);
        $proposal = (new ProposalParser())->parseFile($proposalPath);

        if ($proposal->status === ProposalStatus::RETIRED) {
            // Retry/repair route: a constraint proposal retired before retirement deactivated
            // its manifest (or by an interrupted run) may still be selected as active guidance.
            // The retirement is already recorded; only the stale manifest is removed.
            $manifests = [];
            $this->withRootLock($root, function () use ($root, $proposal, $proposalPath, $activeConstraintsDirectory, &$manifests): void {
                $manifests = $this->activeManifestsOwnedBy($root, $proposal->id, $activeConstraintsDirectory);
                if ($manifests === []) {
                    throw new ValidationException($proposalPath, null, $proposal->id, 'proposal is already retired and no active constraint manifest names it');
                }
                foreach ($manifests as $manifestPath) {
                    if (!unlink($manifestPath)) {
                        throw new ValidationException($manifestPath, null, $proposal->id, 'failed to remove stale active constraint manifest');
                    }
                }
            });

            return $manifests;
        }

        if ($proposal->status !== ProposalStatus::APPLIED) {
            if ($proposal->status !== ProposalStatus::APPROVED) {
                throw new ValidationException($proposalPath, null, $proposalId, 'proposal is not applied');
            }

            $this->assertApprovedProposalIsSupersededByActiveConstraint(
                $root,
                $proposal,
                $proposalPath,
                $supersededByProposalId,
            );
        }

        $now = new DateTimeImmutable('now');
        $nowStr = $now->format(DateTimeInterface::ATOM);

        $retiredPath = $root . '/history/retired-proposals.jsonl';

        $data = $this->withTerminalReason($proposal->raw, $reason);
        $data['status'] = ProposalStatus::RETIRED->value;
        $data['retired_by'] = $actor;
        $data['retired_at'] = $nowStr;
        if ($supersededByProposalId !== null && trim($supersededByProposalId) !== '') {
            $data['superseded_by'] = trim($supersededByProposalId);
        }

        $updatedContent = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $targetDir = $root . '/proposals/retired';
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0777, true);
        }
        $targetPath = $targetDir . '/' . $proposalId . '.json';

        $retirementLine = fn (): string => json_encode([
            'id' => $this->generateRetirementId($root, $now),
            'proposal_id' => $proposalId,
            'retired_by' => $actor,
            'retired_at' => $nowStr,
            'reason' => $reason,
            'superseded_by' => $data['superseded_by'] ?? null,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";

        $deactivated = [];
        $this->withRootLock($root, function () use (
            $root,
            $proposal,
            $proposalId,
            $proposalPath,
            $targetPath,
            $updatedContent,
            $retiredPath,
            $retirementLine,
            $activeConstraintsDirectory,
            &$deactivated,
        ): void {
            // Only manifests that name this proposal as their source are deactivated, so retiring
            // an older proposal never removes a newer active constraint sharing the rule identity.
            $deactivated = $proposal->targetType === GuidanceType::CONSTRAINT->value
                ? $this->activeManifestsOwnedBy($root, $proposalId, $activeConstraintsDirectory)
                : [];
            $this->persistTransitionLocked($root, $proposalId, $proposalPath, $targetPath, $updatedContent, $retiredPath, $retirementLine, 'retirement', $deactivated);
        });

        return $deactivated;
    }

    /**
     * Active constraint manifests whose `source_proposal` is the given proposal, in every
     * directory Recall selects manifests from.
     *
     * @return list<string>
     * @throws ValidationException when a manifest cannot be read, so ownership is never guessed
     */
    private function activeManifestsOwnedBy(string $root, string $proposalId, ?string $activeConstraintsDirectory = null): array
    {
        $owned = [];
        foreach ((new LearningRootResolver())->activeConstraintDirectories($root, $activeConstraintsDirectory) as $directory) {
            if (!is_dir($directory)) {
                continue;
            }
            $files = glob($directory . '/*.json') ?: [];
            sort($files);
            foreach ($files as $manifestPath) {
                $content = file_get_contents($manifestPath);
                try {
                    $manifest = is_string($content) ? json_decode($content, true, 512, JSON_THROW_ON_ERROR) : null;
                } catch (\JsonException) {
                    $manifest = null;
                }
                if (!is_array($manifest)) {
                    throw new ValidationException($manifestPath, null, $proposalId, 'cannot read active constraint manifest to determine its source proposal; this blocks constraint retirement until the file is fixed or removed');
                }
                if (($manifest['source_proposal'] ?? null) === $proposalId) {
                    $owned[] = $manifestPath;
                }
            }
        }

        return $owned;
    }

    /**
     * An approved prompt item is normally still active guidance. It can leave that
     * pool without first becoming a physical memory/skill only when an already
     * applied, active constraint demonstrably supersedes the same source evidence.
     * This preserves the original approval and makes the smaller prompt surface an
     * auditable enforcement decision rather than an unreviewed deletion.
     *
     * @throws ValidationException
     */
    private function assertApprovedProposalIsSupersededByActiveConstraint(
        string $root,
        Proposal $proposal,
        string $proposalPath,
        ?string $supersededByProposalId,
    ): void {
        $supersededByProposalId = $supersededByProposalId === null ? '' : trim($supersededByProposalId);
        if ($supersededByProposalId === '') {
            throw new ValidationException(
                $proposalPath,
                null,
                $proposal->id,
                'approved proposal retirement requires an explicit applied constraint superseder',
            );
        }

        $supersederPath = $this->resolveProposalPath($supersededByProposalId, $root);
        $superseder = (new ProposalParser())->parseFile($supersederPath);
        if (
            $superseder->status !== ProposalStatus::APPLIED
            || $superseder->targetType !== GuidanceType::CONSTRAINT->value
            || $superseder->constraint === null
        ) {
            throw new ValidationException(
                $supersederPath,
                null,
                $supersededByProposalId,
                'approved proposal retirement superseder must be an applied constraint',
            );
        }

        foreach ($proposal->sourceFindings as $findingId) {
            if (!in_array($findingId, $superseder->sourceFindings, true)) {
                throw new ValidationException(
                    $supersederPath,
                    null,
                    $supersededByProposalId,
                    'approved proposal retirement superseder does not cover source finding: ' . $findingId,
                );
            }
        }

        $manifestPath = $root . '/constraints/active/constraint.' . $superseder->constraint->ruleId . '.json';
        $manifestContent = is_file($manifestPath) ? file_get_contents($manifestPath) : false;
        if ($manifestContent === false) {
            throw new ValidationException(
                $manifestPath,
                null,
                $supersededByProposalId,
                'approved proposal retirement superseder does not have an active constraint manifest',
            );
        }

        try {
            $manifest = json_decode($manifestContent, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new ValidationException(
                $manifestPath,
                null,
                $supersededByProposalId,
                'approved proposal retirement superseder has invalid active constraint manifest: ' . $exception->getMessage(),
            );
        }

        if (
            !is_array($manifest)
            || ($manifest['status'] ?? null) !== 'active'
            || ($manifest['source_proposal'] ?? null) !== $superseder->id
        ) {
            throw new ValidationException(
                $manifestPath,
                null,
                $supersededByProposalId,
                'approved proposal retirement superseder manifest does not prove active constraint lineage',
            );
        }
    }

    /**
     * Automatically re-anchor applied guidance proofs whose target files have changed,
     * provided all applied guidance rules on the target are demonstrably satisfied
     * (Situations 1 & 2: file changed with rules unchanged, or rules moved with identical content).
     *
     * If any applied proposal on a target fails semantic verification (Situation 3:
     * guidance wording was altered or deleted), this method fails closed and throws
     * ValidationException without modifying any file or history record.
     *
     * @param string $root The learning root
     * @param string|null $targetSourceRef Optional single target ref to restrict auto-reanchoring
     * @param string $actor The actor recording the re-anchor (defaults to 'auto-reanchor')
     * @param string $reason The reason for re-anchoring
     *
     * @return list<string> The repaired proposal IDs in stable deterministic order
     *
     * @throws ValidationException when target doesn't exist, escapes root, has missing guidance wording,
     *                             or repository validation fails
     */
    public function autoReanchor(
        string $root,
        ?string $targetSourceRef = null,
        string $actor = 'auto-reanchor',
        string $reason = 'Automated re-anchor: target file changed, anchored guidance content demonstrably identical',
    ): array {
        $actor = trim($actor);
        if ($actor === '') {
            throw new ValidationException($root, null, null, 'actor name must be explicit');
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw new ValidationException($root, null, null, 're-anchor reason must be explicit');
        }

        $projectRoot = (new LearningRootResolver())->resolve($root)->projectRoot;
        $canonicalFilterTarget = null;
        if ($targetSourceRef !== null) {
            $targetSourceRef = trim(str_replace('\\', '/', $targetSourceRef));
            if ($targetSourceRef === '') {
                throw new ValidationException($root, null, null, 'target source ref must be explicit');
            }
            if ($this->escapesProjectRoot($targetSourceRef)) {
                throw new ValidationException($root, null, null, 'target source ref must stay inside the project root: ' . $targetSourceRef);
            }
            $canonicalFilterTarget = $this->canonicalTargetPath($projectRoot, $targetSourceRef);
            if ($canonicalFilterTarget === null) {
                throw new ValidationException($root, null, null, 'applied guidance target does not exist: ' . $targetSourceRef);
            }
        }

        $now = new DateTimeImmutable('now');
        $nowStr = $now->format(DateTimeInterface::ATOM);
        $parser = new ProposalParser();
        $guidanceValidator = new AppliedGuidanceTargetValidator();

        /** @var array<string, list<array{path: string, record: Proposal, ref: string}>> $byTarget */
        $byTarget = [];
        foreach ($this->appliedGuidanceFiles($root) as $proposalPath) {
            $record = $parser->parseFile($proposalPath);
            if (!in_array($record->targetType, [GuidanceType::MEMORY->value, GuidanceType::SKILL->value], true)) {
                continue;
            }

            $validation = $record->raw['applied_validation'] ?? null;
            if (!is_array($validation)) {
                if ($guidanceValidator->isPreProofPolicyRecord($record)) {
                    continue;
                }
                throw new ValidationException(
                    $proposalPath,
                    null,
                    $record->id,
                    'applied memory/skill proposal requires applied_validation evidence for automatic re-anchor',
                );
            }

            $recordRef = $validation['target_source_ref'] ?? null;
            if (!is_string($recordRef) || trim($recordRef) === '') {
                if ($guidanceValidator->isPreProofPolicyRecord($record)) {
                    continue;
                }
                throw new ValidationException(
                    $proposalPath,
                    null,
                    $record->id,
                    'applied memory/skill proposal requires target_source_ref for automatic re-anchor',
                );
            }
            if ($this->escapesProjectRoot($recordRef)) {
                throw new ValidationException(
                    $proposalPath,
                    null,
                    $record->id,
                    'applied guidance target escapes project root: ' . $recordRef,
                );
            }

            $canonicalTarget = $this->canonicalTargetPath($projectRoot, $recordRef);
            if ($canonicalTarget === null) {
                if ($guidanceValidator->isPreProofPolicyRecord($record)) {
                    continue;
                }
                throw new ValidationException(
                    $proposalPath,
                    null,
                    $record->id,
                    'applied guidance target does not exist: ' . $recordRef,
                );
            }

            if ($canonicalFilterTarget !== null && $canonicalTarget !== $canonicalFilterTarget) {
                continue;
            }

            $byTarget[$canonicalTarget][] = [
                'path' => $proposalPath,
                'record' => $record,
                'ref' => $recordRef,
            ];
        }

        if ($canonicalFilterTarget !== null && !isset($byTarget[$canonicalFilterTarget])) {
            throw new ValidationException($root, null, null, 'no applied memory/skill proof names target: ' . $targetSourceRef);
        }

        $writes = [];
        $repairedEntries = [];

        foreach ($byTarget as $canonicalTarget => $entries) {
            $currentHash = hash_file('sha256', $canonicalTarget);
            if ($currentHash === false) {
                throw new ValidationException($root, null, null, 'cannot hash applied guidance target: ' . $entries[0]['ref']);
            }
            $currentHash = strtolower($currentHash);

            $staleEntries = [];
            foreach ($entries as $entry) {
                $expectedHash = strtolower((string) ($entry['record']->raw['applied_validation']['target_content_hash'] ?? ''));
                if (!hash_equals($expectedHash, $currentHash)) {
                    $staleEntries[] = $entry;
                }
            }

            if ($staleEntries === []) {
                continue;
            }

            // Verify ALL entries for this target (both stale and current) still satisfy semantic guidance.
            // If any proposal fails (Situation 3), fail closed immediately!
            foreach ($entries as $entry) {
                $record = $entry['record'];
                $proposalPath = $entry['path'];
                $data = $record->raw;
                $validation = $data['applied_validation'];
                $validation['target_content_hash'] = $currentHash;
                $validation['reanchored_by'] = $actor;
                $validation['reanchored_at'] = $nowStr;
                $validation['reanchor_reason'] = $reason;
                $data['applied_validation'] = $validation;

                try {
                    if ($guidanceValidator->isPreProofPolicyRecord($record)) {
                        throw new ValidationException(
                            $proposalPath,
                            null,
                            $record->id,
                            'pre-policy applied guidance requires manual review',
                        );
                    }
                    $guidanceValidator->validate($parser->parseRecord($data, $proposalPath), $root, $proposalPath);
                } catch (ValidationException $exception) {
                    throw new ValidationException(
                        $proposalPath,
                        null,
                        $record->id,
                        'automatic re-anchor refused for target ' . $entry['ref'] . ': ' . $exception->getMessage() . '. Manual review required.',
                    );
                }
            }

            // All proposals on this target passed semantic verification!
            // Prepare writes and history entries for the stale proposals on this target:
            foreach ($staleEntries as $entry) {
                $record = $entry['record'];
                $proposalPath = $entry['path'];
                $data = $record->raw;
                $validation = $data['applied_validation'];
                $validation['target_content_hash'] = $currentHash;
                $validation['reanchored_by'] = $actor;
                $validation['reanchored_at'] = $nowStr;
                $validation['reanchor_reason'] = $reason;
                $data['applied_validation'] = $validation;

                $writes[$proposalPath] = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $repairedEntries[] = [
                    'id' => $record->id,
                    'ref' => $entry['ref'],
                    'hash' => $currentHash,
                ];
            }
        }

        if ($repairedEntries === []) {
            return [];
        }

        usort($repairedEntries, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));

        $historyLines = function () use ($root, $now, $repairedEntries, $actor, $nowStr, $reason): string {
            $lines = '';
            foreach ($repairedEntries as $sequence => $entry) {
                $lines .= json_encode([
                    'id' => $this->generateReanchorId($root, $now, $sequence),
                    'proposal_id' => $entry['id'],
                    'reanchored_by' => $actor,
                    'reanchored_at' => $nowStr,
                    'reason' => $reason,
                    'target_source_ref' => $entry['ref'],
                    'target_content_hash' => $entry['hash'],
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
            }

            return $lines;
        };

        $this->persistReanchor($root, $writes, $historyLines, []);

        return array_column($repairedEntries, 'id');
    }

    /**
     * Re-anchor every applied guidance proof pinned to one target file.
     *
     * `applied_validation.target_content_hash` pins the whole target, so a shared
     * guidance home such as `MEMORY.md` cannot be edited again - not even to
     * repair an evidence path a directory move invalidated - without every
     * applied record on that file reporting drift it did not cause. Retiring
     * answers a curation question nobody asked, and `apply()` is closed to a
     * record that is already applied, so the proof had no way back to the truth.
     *
     * The unit of repair is the target rather than one proposal, because drift is
     * a property of the file: repairing one of several proofs on the same target
     * would leave the root invalid and could therefore never commit.
     *
     * This is a proof repair, not a decision. Each proposal's own guidance wording
     * must still be present - the same assertion the validator makes - and the
     * approval, application and validation evidence stay exactly as they were.
     * Only the hash, an explicit actor and an explicit reason are added.
     *
     * A proof whose reviewed wording itself changed is semantic drift, not a
     * stale hash, and re-anchoring must never cover it. It still blocks every
     * other proof on the same file, because each transition validates the whole
     * root. `$supersessions` names such proofs explicitly, each with the proposal
     * that replaces it: they are retired in the same transaction instead of being
     * re-pinned, so the file's remaining proofs can commit. Nothing is approved
     * or applied here; supersession requires a previously approved replacement.
     *
     * @param array<string, string> $supersessions superseded applied proposal id => replacement proposal id
     * @return list<string> the repaired proposal ids, in stable order
     * @throws ValidationException when no applied proof names the target, the
     *                             target is missing, one of them no longer
     *                             carries the guidance it claims, or a
     *                             supersession is not provable
     */
    public function reanchorTarget(string $root, string $sourceRef, string $actor, string $reason, array $supersessions = []): array
    {
        foreach ($supersessions as $supersededId => $replacementId) {
            if (trim($supersededId) === '' || trim($replacementId) === '' || trim($supersededId) === trim($replacementId)) {
                throw new ValidationException($root, null, null, 'a supersession must name two different proposal ids');
            }
        }
        $sourceRef = trim(str_replace('\\', '/', $sourceRef));
        if ($sourceRef === '') {
            throw new ValidationException($root, null, null, 'target source ref must be explicit');
        }
        if (trim($actor) === '') {
            throw new ValidationException($root, null, null, 'actor name must be explicit');
        }
        if (trim($reason) === '') {
            throw new ValidationException($root, null, null, 're-anchor reason must be explicit');
        }

        $projectRoot = (new LearningRootResolver())->resolve($root)->projectRoot;
        if ($this->escapesProjectRoot($sourceRef)) {
            throw new ValidationException($root, null, null, 'target source ref must stay inside the project root: ' . $sourceRef);
        }
        $canonicalTarget = $this->canonicalTargetPath($projectRoot, $sourceRef);
        $hash = $canonicalTarget === null ? false : hash_file('sha256', $canonicalTarget);
        if ($hash === false) {
            throw new ValidationException($root, null, null, 'applied guidance target does not exist: ' . $sourceRef);
        }
        $hash = strtolower($hash);

        $now = new DateTimeImmutable('now');
        $nowStr = $now->format(DateTimeInterface::ATOM);
        $parser = new ProposalParser();
        $guidanceValidator = new AppliedGuidanceTargetValidator();

        $writes = [];
        $repaired = [];
        $retirements = [];
        foreach ($this->appliedGuidanceFiles($root) as $proposalPath) {
            $record = $parser->parseFile($proposalPath);
            if (!in_array($record->targetType, [GuidanceType::MEMORY->value, GuidanceType::SKILL->value], true)) {
                continue;
            }

            $validation = $record->raw['applied_validation'] ?? null;
            if (!is_array($validation)) {
                continue;
            }
            // Proofs are matched by the file they resolve to, not by how they
            // spell it. `MEMORY.md` and `./MEMORY.md` are both valid in-root
            // references to the same target, and repairing only one spelling
            // would leave the others stale - which the repository validation at
            // the end of the transaction would then roll the whole repair back
            // for, naming a proposal the caller never had a way to reach.
            $recordRef = $validation['target_source_ref'] ?? null;
            if (!is_string($recordRef) || $this->escapesProjectRoot($recordRef)) {
                continue;
            }
            if ($this->canonicalTargetPath($projectRoot, $recordRef) !== $canonicalTarget) {
                continue;
            }

            if (array_key_exists($record->id, $supersessions)) {
                // A superseded proof is retired, never re-pinned: its wording is
                // not asserted because the caller already declared it drifted.
                $replacementId = trim($supersessions[$record->id]);
                $replacement = $parser->parseFile($this->resolveProposalPath($replacementId, $root));
                if (
                    $replacement->id !== $replacementId
                    || !in_array($replacement->status, [ProposalStatus::APPROVED, ProposalStatus::APPLIED], true)
                    || $replacement->action !== Action::REPLACE
                    || $replacement->targetType !== $record->targetType
                    || $replacement->target !== $record->target
                ) {
                    throw new ValidationException($proposalPath, null, $record->id, 'superseding proposal must identify an approved REPLACE on the same target and guidance type: ' . $replacementId);
                }

                $retiredId = $record->id;
                $retiredData = $this->withTerminalReason($record->raw, $reason);
                $retiredData['status'] = ProposalStatus::RETIRED->value;
                $retiredData['retired_by'] = $actor;
                $retiredData['retired_at'] = $nowStr;
                $retiredData['superseded_by'] = $replacementId;
                $retirements[] = [
                    'id' => $retiredId,
                    'from' => $proposalPath,
                    'to' => $root . '/proposals/retired/' . $retiredId . '.json',
                    'content' => json_encode($retiredData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    // Allocated inside the lock, after the previous retirement
                    // line was appended, so ids in one transaction never collide.
                    'line' => fn (): string => json_encode([
                        'id' => $this->generateRetirementId($root, $now),
                        'proposal_id' => $retiredId,
                        'retired_by' => $actor,
                        'retired_at' => $nowStr,
                        'reason' => $reason,
                        'superseded_by' => $replacementId,
                    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n",
                ];

                continue;
            }

            $validation['target_content_hash'] = $hash;
            $validation['reanchored_by'] = $actor;
            $validation['reanchored_at'] = $nowStr;
            $validation['reanchor_reason'] = $reason;
            $data = $record->raw;
            $data['applied_validation'] = $validation;

            // A target that lost the rule must fail before anything is written,
            // rather than be re-pinned to a file that no longer proves it.
            $guidanceValidator->validate($parser->parseRecord($data, $proposalPath), $root, $proposalPath);

            $writes[$proposalPath] = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $repaired[] = $record->id;
        }

        $retiredIds = array_column($retirements, 'id');
        foreach (array_keys($supersessions) as $supersededId) {
            if (!in_array($supersededId, $retiredIds, true)) {
                throw new ValidationException($root, null, $supersededId, 'superseded proposal is not an applied memory/skill proof on target: ' . $sourceRef);
            }
        }

        if ($repaired === [] && $retirements === []) {
            throw new ValidationException($root, null, null, 'no applied memory/skill proof names target: ' . $sourceRef);
        }

        // Allocated inside the transaction's lock rather than here: ids are read
        // from the log that this write is about to extend, so allocating them
        // before the lock is exactly the window where two runs agree on the same
        // sequence number.
        $historyLines = function () use ($root, $now, $repaired, $actor, $nowStr, $reason, $sourceRef, $hash): string {
            $lines = '';
            foreach ($repaired as $sequence => $proposalId) {
                $lines .= json_encode([
                    'id' => $this->generateReanchorId($root, $now, $sequence),
                    'proposal_id' => $proposalId,
                    'reanchored_by' => $actor,
                    'reanchored_at' => $nowStr,
                    'reason' => $reason,
                    'target_source_ref' => $sourceRef,
                    'target_content_hash' => $hash,
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
            }

            return $lines;
        };

        $this->persistReanchor($root, $writes, $repaired === [] ? null : $historyLines, $retirements);

        return $repaired;
    }

    /**
     * @param array<string, string> $writes proposal path => repaired content
     * @param (Closure(): string)|null $historyLines
     * @param list<array{id: string, from: string, to: string, content: string, line: Closure(): string}> $retirements
     * @throws ValidationException when the repaired root does not validate
     */
    private function persistReanchor(string $root, array $writes, ?Closure $historyLines, array $retirements): void
    {
        $this->withRootLock($root, function () use ($root, $writes, $historyLines, $retirements): void {
            $this->persistReanchorLocked($root, $writes, $historyLines, $retirements);
        });
    }

    /**
     * @param array<string, string> $writes proposal path => repaired content
     * @param (Closure(): string)|null $historyLines
     * @param list<array{id: string, from: string, to: string, content: string, line: Closure(): string}> $retirements
     * @throws ValidationException when the repaired root does not validate
     */
    private function persistReanchorLocked(string $root, array $writes, ?Closure $historyLines, array $retirements): void
    {
        $historyPath = $root . '/history/reanchored-proposals.jsonl';
        $retiredHistoryPath = $root . '/history/retired-proposals.jsonl';
        $originalProposals = [];
        foreach ([...array_keys($writes), ...array_column($retirements, 'from')] as $path) {
            $original = file_get_contents($path);
            if ($original === false) {
                throw new ValidationException($path, null, null, 'cannot read proposal file');
            }
            $originalProposals[$path] = $original;
        }
        $originalHistory = is_file($historyPath) ? file_get_contents($historyPath) : null;
        if ($originalHistory === false) {
            throw new ValidationException($historyPath, null, null, 'cannot read proposal history file');
        }
        $originalRetiredHistory = is_file($retiredHistoryPath) ? file_get_contents($retiredHistoryPath) : null;
        if ($originalRetiredHistory === false) {
            throw new ValidationException($retiredHistoryPath, null, null, 'cannot read proposal history file');
        }

        $moved = [];
        try {
            foreach ($writes as $path => $content) {
                if (file_put_contents($path, $content) === false) {
                    throw new ValidationException($path, null, null, 'failed to write proposal file');
                }
            }
            $historyDir = dirname($historyPath);
            if (!is_dir($historyDir) && !mkdir($historyDir, 0777, true) && !is_dir($historyDir)) {
                throw new ValidationException($historyPath, null, null, 'failed to create proposal history directory');
            }

            foreach ($retirements as $retirement) {
                if (is_file($retirement['to'])) {
                    throw new ValidationException($retirement['to'], null, $retirement['id'], 'target file already exists');
                }
                $retiredDir = dirname($retirement['to']);
                if (!is_dir($retiredDir) && !mkdir($retiredDir, 0777, true) && !is_dir($retiredDir)) {
                    throw new ValidationException($retiredDir, null, $retirement['id'], 'failed to create retired proposal directory');
                }
                if (file_put_contents($retirement['from'], $retirement['content']) === false) {
                    throw new ValidationException($retirement['from'], null, $retirement['id'], 'failed to write proposal file');
                }
                if (!rename($retirement['from'], $retirement['to'])) {
                    throw new ValidationException($retirement['from'], null, $retirement['id'], 'failed to move proposal file');
                }
                $moved[$retirement['to']] = $retirement['from'];
                if (file_put_contents($retiredHistoryPath, ($retirement['line'])(), FILE_APPEND) === false) {
                    throw new ValidationException($retiredHistoryPath, null, $retirement['id'], 'failed to append proposal history');
                }
            }

            if ($historyLines !== null && file_put_contents($historyPath, $historyLines(), FILE_APPEND) === false) {
                throw new ValidationException($historyPath, null, null, 'failed to append proposal history');
            }

            $this->validateRepository($root);
        } catch (\Throwable $exception) {
            foreach ($moved as $retiredPath => $appliedPath) {
                if (is_file($retiredPath)) {
                    rename($retiredPath, $appliedPath);
                }
            }
            foreach ($originalProposals as $path => $content) {
                file_put_contents($path, $content);
            }
            $this->restoreHistory($historyPath, $originalHistory);
            $this->restoreHistory($retiredHistoryPath, $originalRetiredHistory);

            throw new ValidationException($root, null, null, 'proposal re-anchor failed and was rolled back: ' . $exception->getMessage());
        }
    }

    private function restoreHistory(string $path, ?string $original): void
    {
        if ($original === null) {
            if (is_file($path)) {
                unlink($path);
            }

            return;
        }

        file_put_contents($path, $original);
    }

    /**
     * Whether a target source ref points outside the project root.
     *
     * Mirrors `AppliedGuidanceTargetValidator`: an absolute path, a drive letter
     * or any `..` segment is not an in-root reference.
     */
    private function escapesProjectRoot(string $sourceRef): bool
    {
        $normalized = str_replace('\\', '/', trim($sourceRef));

        return $normalized === ''
            || str_starts_with($normalized, '/')
            || preg_match('~^[A-Za-z]:/~', $normalized) === 1
            || in_array('..', explode('/', $normalized), true);
    }

    /**
     * The real path an in-root target source ref names, or null when it does not
     * resolve to a file inside the project root.
     */
    private function canonicalTargetPath(string $projectRoot, string $sourceRef): ?string
    {
        $normalized = ltrim(str_replace('\\', '/', trim($sourceRef)), '/');
        $realProjectRoot = realpath($projectRoot);
        $realTargetPath = realpath(rtrim($projectRoot, '/\\') . '/' . $normalized);
        if ($realProjectRoot === false || $realTargetPath === false || !is_file($realTargetPath)) {
            return null;
        }

        $projectPrefix = rtrim(str_replace('\\', '/', $realProjectRoot), '/') . '/';
        $target = str_replace('\\', '/', $realTargetPath);

        return str_starts_with($target, $projectPrefix) ? $target : null;
    }

    /**
     * @return list<string>
     */
    private function appliedGuidanceFiles(string $root): array
    {
        $directory = $root . '/proposals/applied';
        if (!is_dir($directory)) {
            return [];
        }

        $files = glob($directory . '/*.json');
        if ($files === false) {
            return [];
        }
        sort($files, SORT_STRING);

        return $files;
    }

    /**
     * One re-anchor repairs every proof on a target, and the log has not been
     * written yet while those ids are allocated, so the caller passes how many
     * records it already allocated in this transaction.
     */
    public function generateReanchorId(string $root, ?DateTimeImmutable $date = null, int $offset = 0): string
    {
        return $this->generateSequentialHistoryId(
            $root . '/history/reanchored-proposals.jsonl',
            'reanchor.' . ($date ?? new DateTimeImmutable('now'))->format('Y-m-d') . '.',
            $offset,
        );
    }

    public function generateRetirementId(string $root, ?DateTimeImmutable $date = null): string
    {
        return $this->generateSequentialHistoryId(
            $root . '/history/retired-proposals.jsonl',
            'retirement.' . ($date ?? new DateTimeImmutable('now'))->format('Y-m-d') . '.',
        );
    }

    public function generateDecisionId(string $root, ?DateTimeImmutable $date = null): string
    {
        return $this->generateSequentialHistoryId(
            $root . '/history/decisions.jsonl',
            'decision.' . ($date ?? new DateTimeImmutable('now'))->format('Y-m-d') . '.',
        );
    }

    public function generateRejectionId(string $root, ?DateTimeImmutable $date = null): string
    {
        return $this->generateSequentialHistoryId(
            $root . '/history/rejected-proposals.jsonl',
            'rejection.' . ($date ?? new DateTimeImmutable('now'))->format('Y-m-d') . '.',
        );
    }

    /**
     * Mark an approved proposal as applied.
     *
     * @param string $root
     * @param string $proposalId
     * @param string $actor
     * @param string $commit
     * @param string $validationFilePath
     * @throws ValidationException
     */
    public function apply(string $root, string $proposalId, string $actor, string $commit, string $validationFilePath): void
    {
        if (trim($actor) === '') {
            throw new ValidationException('', null, $proposalId, 'actor name must be explicit');
        }
        if (trim($commit) === '') {
            throw new ValidationException('', null, $proposalId, 'commit reference must be explicit');
        }
        if (!is_file($validationFilePath)) {
            throw new ValidationException($validationFilePath, null, $proposalId, 'validation file not found');
        }

        $validationContent = file_get_contents($validationFilePath);
        if ($validationContent === false) {
            throw new ValidationException($validationFilePath, null, $proposalId, 'cannot read validation file');
        }
        try {
            $validationData = json_decode($validationContent, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new ValidationException($validationFilePath, null, $proposalId, 'validation file is not valid JSON: ' . $e->getMessage());
        }

        $proposalPath = $this->resolveProposalPath($proposalId, $root);
        $read = RecordRevision::ofFile($proposalPath, $proposalId);
        $proposal = (new ProposalParser())->parseFile($proposalPath);

        if ($proposal->status !== ProposalStatus::APPROVED) {
            throw new ValidationException($proposalPath, null, $proposalId, 'proposal is not approved');
        }
        // Applying records that an approved change landed; it must never stand in
        // for the approval itself, so the approval comes only from the proposal.
        $approvedBy = $proposal->approvedBy;
        $approvedAt = $proposal->approvedAt;
        if ($approvedBy === null || trim($approvedBy) === '' || $approvedAt === null || trim($approvedAt) === '') {
            throw new ValidationException($proposalPath, null, $proposalId, 'approved proposal requires approved_by and approved_at');
        }

        if (!in_array($proposal->targetType, [
            GuidanceType::MEMORY->value,
            GuidanceType::SKILL->value,
            GuidanceType::CONSTRAINT->value,
        ], true)) {
            throw new ValidationException(
                $proposalPath,
                null,
                $proposalId,
                'new applied guidance requires target_type=memory, skill, or constraint',
            );
        }

        if ($proposal->targetType === GuidanceType::CONSTRAINT->value) {
            $this->validateConstraintAppliedMetadata($validationData, $validationFilePath, $proposalId);
        }

        $now = new DateTimeImmutable('now');
        $nowStr = $now->format(DateTimeInterface::ATOM);

        $decisionsPath = $root . '/history/decisions.jsonl';

        $data = $proposal->raw;
        $data['status'] = ProposalStatus::APPLIED->value;
        $data['applied_by'] = $actor;
        $data['applied_at'] = $nowStr;
        $data['commit'] = $commit;
        $data['applied_validation'] = $validationData;

        $updatedContent = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $targetDir = $root . '/proposals/applied';
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0777, true);
        }
        $targetPath = $targetDir . '/' . $proposalId . '.json';

        $decisionLine = fn (): string => json_encode([
            'id' => $this->generateDecisionId($root, $now),
            'proposal_id' => $proposalId,
            'status' => 'applied',
            'approved_by' => $approvedBy,
            'approved_at' => $approvedAt,
            'applied_by' => $actor,
            'applied_at' => $nowStr,
            'commit' => $commit,
            'validation' => $validationData,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";

        $this->persistTransition($root, $proposalId, $proposalPath, $targetPath, $updatedContent, $decisionsPath, $decisionLine, 'apply', $read);
        $this->consolidateSourceFindings($root, $proposal, $actor, 'apply');
    }

    /**
     * A decided proposal implies its still-validated source findings are handled. Recording that here keeps
     * the backlog an honest count of open work; a finding another proposal still waits on stays validated.
     * The proposal transition has already succeeded, so a failure here names the repair instead of undoing it.
     */
    private function consolidateSourceFindings(string $root, Proposal $proposal, string $actor, string $transition): void
    {
        try {
            (new FindingConsolidationService())->consolidate($root, $actor, $proposal->sourceFindings);
        } catch (ValidationException $e) {
            throw new ValidationException(
                $root,
                null,
                $proposal->id,
                'proposal ' . $transition . ' succeeded, but consolidating its source findings failed: ' . $e->getMessage() . '; repair with finding-reconcile',
            );
        }
    }

    /**
     * Next sequential id for a dated history prefix in a JSONL transition log.
     *
     * Every transition log allocates its ids the same way; keeping one scan means
     * a new transition cannot quietly disagree with the existing ones about what
     * "next" is.
     */
    private function generateSequentialHistoryId(string $path, string $prefix, int $offset = 0): string
    {
        $maxNum = 0;
        if (is_file($path)) {
            $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($lines !== false) {
                foreach ($lines as $line) {
                    $decoded = json_decode($line, true);
                    $id = is_array($decoded) && is_string($decoded['id'] ?? null) ? $decoded['id'] : '';
                    if (str_starts_with($id, $prefix)) {
                        $suffix = substr($id, strlen($prefix));
                        if (is_numeric($suffix)) {
                            $maxNum = max($maxNum, (int) $suffix);
                        }
                    }
                }
            }
        }

        return $prefix . sprintf('%03d', $maxNum + 1 + $offset);
    }

    /**
     * Runs one transition's history-id allocation and its writes under a single
     * root-scoped exclusive lock.
     *
     * Every transition allocates its next id by scanning the log it is about to
     * append to, so allocation and persistence have to be one critical section:
     * two runs that both read the log before either appends agree on the same
     * sequence number and write duplicate audit ids. The lock is per learning
     * root because that, not the individual log file, is the unit transitions
     * validate as a whole.
     *
     * The lock file lives beside the logs it guards, so a project that already
     * ignores `history/` ignores it too.
     *
     * @param Closure(): void $operation
     * @throws ValidationException when the lock cannot be taken
     */
    private function withRootLock(string $root, Closure $operation): void
    {
        $lockDirectory = $root . '/history';
        if (!is_dir($lockDirectory) && !mkdir($lockDirectory, 0777, true) && !is_dir($lockDirectory)) {
            throw new ValidationException($lockDirectory, null, null, 'failed to create the transition lock directory');
        }

        $lockPath = $lockDirectory . '/.transition.lock';
        $handle = fopen($lockPath, 'c');
        if ($handle === false) {
            throw new ValidationException($lockPath, null, null, 'cannot open the transition lock');
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new ValidationException($lockPath, null, null, 'cannot acquire the transition lock');
            }

            try {
                $operation();
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Writes one transition's proposal and history under the root lock.
     *
     * `$historyLine` is a closure rather than a finished string on purpose: it
     * allocates the record's id from the log this call is about to append to, so
     * it must run inside the lock. Building the line at the call site would put
     * the allocation back outside it, which is the race this indirection exists
     * to close.
     *
     * @param (Closure(): string)|null $historyLine
     * @param string $read the revision the new content was built from, read before the lock
     * @throws ValidationException when the write fails or leaves the root invalid
     */
    private function persistTransition(
        string $root,
        string $proposalId,
        string $proposalPath,
        string $targetPath,
        string $updatedContent,
        ?string $historyPath,
        ?Closure $historyLine,
        string $transition,
        string $read,
    ): void {
        $this->withRootLock($root, function () use (
            $root,
            $proposalId,
            $proposalPath,
            $targetPath,
            $updatedContent,
            $historyPath,
            $historyLine,
            $transition,
            $read,
        ): void {
            RecordRevision::assertShown($proposalPath, $proposalId, $read);
            $this->persistTransitionLocked(
                $root,
                $proposalId,
                $proposalPath,
                $targetPath,
                $updatedContent,
                $historyPath,
                $historyLine,
                $transition,
            );
        });
    }

    /**
     * @param (Closure(): string)|null $historyLine
     * @param list<string> $removeFiles files deleted inside the transition and restored on rollback
     * @throws ValidationException
     */
    private function persistTransitionLocked(
        string $root,
        string $proposalId,
        string $proposalPath,
        string $targetPath,
        string $updatedContent,
        ?string $historyPath,
        ?Closure $historyLine,
        string $transition,
        array $removeFiles = [],
    ): void {
        $originalProposalContent = file_get_contents($proposalPath);
        $originalRemovedContent = [];
        foreach ($removeFiles as $removeFile) {
            $content = file_get_contents($removeFile);
            if ($content === false) {
                throw new ValidationException($removeFile, null, $proposalId, 'cannot read file to remove during proposal ' . $transition);
            }
            $originalRemovedContent[$removeFile] = $content;
        }
        if ($originalProposalContent === false) {
            throw new ValidationException($proposalPath, null, $proposalId, 'cannot read proposal file');
        }

        $originalHistoryContent = null;
        if ($historyPath !== null && is_file($historyPath)) {
            $originalHistoryContent = file_get_contents($historyPath);
            if ($originalHistoryContent === false) {
                throw new ValidationException($historyPath, null, $proposalId, 'cannot read proposal history file');
            }
        }

        $moved = false;
        try {
            if ($proposalPath !== $targetPath && is_file($targetPath)) {
                throw new ValidationException($targetPath, null, $proposalId, 'target file already exists');
            }
            if (file_put_contents($proposalPath, $updatedContent) === false) {
                throw new ValidationException($proposalPath, null, $proposalId, 'failed to write proposal file');
            }
            if ($proposalPath !== $targetPath) {
                if (!rename($proposalPath, $targetPath)) {
                    throw new ValidationException($proposalPath, null, $proposalId, 'failed to move proposal file');
                }
                $moved = true;
            }
            if ($historyPath !== null && $historyLine !== null) {
                $historyDir = dirname($historyPath);
                if (!is_dir($historyDir) && !mkdir($historyDir, 0777, true) && !is_dir($historyDir)) {
                    throw new ValidationException($historyPath, null, $proposalId, 'failed to create proposal history directory');
                }
                if (file_put_contents($historyPath, $historyLine(), FILE_APPEND) === false) {
                    throw new ValidationException($historyPath, null, $proposalId, 'failed to append proposal history');
                }
            }
            foreach ($removeFiles as $removeFile) {
                // constraint-activate does not take the root lock; never delete a manifest that
                // was rewritten (for example by a newer proposal) after ownership was checked.
                if (file_get_contents($removeFile) !== $originalRemovedContent[$removeFile]) {
                    throw new ValidationException($removeFile, null, $proposalId, 'file changed during proposal ' . $transition . '; rerun the transition');
                }
                if (!unlink($removeFile)) {
                    throw new ValidationException($removeFile, null, $proposalId, 'failed to remove file during proposal ' . $transition);
                }
            }

            $this->validateRepository($root);
        } catch (\Throwable $e) {
            foreach ($originalRemovedContent as $removeFile => $content) {
                if (!is_file($removeFile)) {
                    file_put_contents($removeFile, $content);
                }
            }
            if ($moved && is_file($targetPath)) {
                rename($targetPath, $proposalPath);
            }
            file_put_contents($proposalPath, $originalProposalContent);
            if ($historyPath !== null) {
                if ($originalHistoryContent === null) {
                    if (is_file($historyPath)) {
                        unlink($historyPath);
                    }
                } else {
                    file_put_contents($historyPath, $originalHistoryContent);
                }
            }
            throw new ValidationException($proposalPath, null, $proposalId, 'proposal ' . $transition . ' failed and was rolled back: ' . $e->getMessage());
        }
    }

    /**
     * @return array<string, Finding>
     */
    private function loadValidatedFindings(string $root): array
    {
        $findingsById = [];
        $findingLifecycle = new FindingLifecycle();
        $findingValidator = new FindingValidator();
        foreach ($findingLifecycle->findingFiles($root) as $file) {
            $finding = $findingValidator->validateFile($file);
            $findingLifecycle->assertPathMatchesStatus($finding, $file, $root);
            $findingsById[$finding->id] = $finding;
        }
        return $findingsById;
    }

    private function validateRepository(string $root): void
    {
        $findingsById = $this->loadValidatedFindings($root);
        $proposalsById = (new ProposalRepository())->loadAll($root, $findingsById);
        (new DecisionHistoryValidator())->validateHistory($root, $proposalsById);
        (new OutcomeRepository())->loadAll($root);
    }

    /**
     * @param mixed $validationData
     */
    private function validateConstraintAppliedMetadata(mixed $validationData, string $file, string $proposalId): void
    {
        if (!is_array($validationData)) {
            throw new ValidationException($file, null, $proposalId, 'constraint applied validation must be a JSON object');
        }

        foreach (self::CONSTRAINT_VALIDATION_ARRAY_FIELDS as $field) {
            $value = $validationData[$field] ?? null;
            if (!is_array($value) || $value === []) {
                throw new ValidationException($file, null, $proposalId, 'constraint applied validation requires non-empty array: ' . $field);
            }
        }

        foreach (self::CONSTRAINT_VALIDATION_STRING_FIELDS as $field) {
            $value = $validationData[$field] ?? null;
            if (!is_string($value) || trim($value) === '') {
                throw new ValidationException($file, null, $proposalId, 'constraint applied validation requires non-empty string: ' . $field);
            }
        }

        $validationResult = $validationData[self::CONSTRAINT_VALIDATION_RESULT_FIELD] ?? null;
        if (!is_array($validationResult) || $validationResult === []) {
            throw new ValidationException($file, null, $proposalId, 'constraint applied validation requires validation_result object');
        }
    }
}
