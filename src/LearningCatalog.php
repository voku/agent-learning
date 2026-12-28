<?php

declare(strict_types=1);

namespace voku\AgentLearning;

use voku\AgentLearning\Catalog\FindingProjection;
use voku\AgentLearning\Catalog\GuidanceProjection;
use voku\AgentLearning\Catalog\LearningOverview;
use voku\AgentLearning\Catalog\ProposalProjection;
use voku\AgentLearning\Catalog\TaskLearningProjection;

/**
 * Stable read-only query boundary over Learning-owned state.
 *
 * The catalog delegates parsing, lifecycle validation, redaction and history
 * integrity to existing owner repositories. It performs no state transition and
 * never infers task lineage from filenames or content.
 */
final readonly class LearningCatalog
{
    public function __construct(
        private string $root,
        private LearningRepositoryValidator $validator = new LearningRepositoryValidator(),
        private GuidanceUsageProjector $usageProjector = new GuidanceUsageProjector(),
        private ?LearningRepositoryValidationResult $snapshot = null,
        /** @var array<string, true>|ValidationException|null finding ids cited by LearningNotes, active or retired, at the snapshot's moment, or why they could not be read then */
        private array|ValidationException|null $snapshotPrecedentFindingIds = null,
        /** Task-ID pattern Findings are validated against; null is FindingValidator's default. */
        private ?string $taskIdPattern = null,
    ) {
    }

    /**
     * A catalog that answers every query from one validation of the repository.
     *
     * Each query of this catalog re-validates the whole Learning root, which is
     * what a reader that must see the latest state needs. A caller that asks
     * many questions about the same moment (one rendered page listing findings
     * and opening each of them) takes a snapshot instead: the repository is read
     * once, the answers cannot disagree with each other, and a later change is
     * seen by the next snapshot, never by this one. The LearningNotes that
     * overview() consults are captured at the same moment. corpusAnalytics() is a
     * separate analysis and openValidatedFindings() a separate read; both always
     * read the current root.
     */
    public function snapshot(): self
    {
        try {
            $currentPrecedentFindingIds = $this->currentPrecedentFindingIds();
        } catch (ValidationException $exception) {
            // Only overview() needs the notes, so only overview() reports the damaged one.
            $currentPrecedentFindingIds = $exception;
        }

        return new self($this->root, $this->validator, $this->usageProjector, $this->state(), $currentPrecedentFindingIds, $this->taskIdPattern);
    }

    public function overview(): LearningOverview
    {
        $state = $this->state();
        $findingCounts = array_fill_keys(array_map(static fn (FindingStatus $status): string => $status->value, FindingStatus::cases()), 0);
        $proposalCounts = array_fill_keys(array_map(static fn (ProposalStatus $status): string => $status->value, ProposalStatus::cases()), 0);
        $guidanceCounts = array_fill_keys(array_map(static fn (GuidanceType $type): string => $type->value, GuidanceType::cases()), 0);
        $findingAttention = [];
        $proposalAttention = [];
        $currentPrecedentFindingIds = $this->currentPrecedentFindingIds();
        $durable = [];
        $recentFindings = [];
        $recentProposals = [];

        // A validated finding whose proposals all reached a terminal decision is bookkeeping, not open work.
        $openProposalFindingIds = [];
        $citedFindingIds = [];
        foreach ($state->proposalsById as $proposal) {
            foreach ($proposal->sourceFindings as $findingId) {
                $citedFindingIds[$findingId] = true;
                if ($proposal->status === ProposalStatus::CANDIDATE || $proposal->status === ProposalStatus::APPROVED) {
                    $openProposalFindingIds[$findingId] = true;
                }
            }
        }

        foreach ($state->findingsById as $finding) {
            ++$findingCounts[$finding->status->value];
            $recentFindings[] = [$finding->createdAt, $finding->id];
            if (
                $finding->status === FindingStatus::CANDIDATE
                ||
                (
                    $finding->status === FindingStatus::VALIDATED
                    && !isset($currentPrecedentFindingIds[$finding->id])
                    && (!isset($citedFindingIds[$finding->id]) || isset($openProposalFindingIds[$finding->id]))
                )
            ) {
                $findingAttention[] = $finding->id;
            }
        }
        foreach ($state->proposalsById as $proposal) {
            ++$proposalCounts[$proposal->status->value];
            $recentProposals[] = [$proposal->createdAt, $proposal->id];
            if ($proposal->status === ProposalStatus::CANDIDATE) {
                $proposalAttention[] = $proposal->id;
            }
            if (!in_array($proposal->status, [ProposalStatus::APPROVED, ProposalStatus::APPLIED], true)) {
                continue;
            }
            $type = $proposal->targetType === null ? null : GuidanceType::tryFrom($proposal->targetType);
            if ($type === null) {
                continue;
            }
            ++$guidanceCounts[$type->value];
            $durable[] = [$proposal->createdAt, $proposal->id];
        }

        sort($findingAttention, SORT_STRING);
        sort($proposalAttention, SORT_STRING);
        usort($durable, self::recentFirst(...));
        usort($recentFindings, self::recentFirst(...));
        usort($recentProposals, self::recentFirst(...));

        return new LearningOverview(
            $findingCounts,
            $proposalCounts,
            $guidanceCounts,
            $findingAttention,
            $proposalAttention,
            self::idsOf($durable),
            self::idsOf($recentFindings),
            self::idsOf($recentProposals),
        );
    }

    /** @return list<FindingProjection> */
    public function findings(?string $status = null): array
    {
        $state = $this->state();
        $findings = [];
        foreach ($state->findingsById as $finding) {
            if ($status !== null && $finding->status->value !== $status) {
                continue;
            }
            $findings[] = $this->findingProjection($finding, $state->proposalsById);
        }

        usort(
            $findings,
            static fn (FindingProjection $left, FindingProjection $right): int => [$right->createdAt, $right->id] <=> [$left->createdAt, $left->id],
        );

        return $findings;
    }

    /**
     * Validated Findings that are still open: no LearningNote, active or retired, cites them, no Proposal beyond
     * the candidate stage does, and no other Finding that was confirmed supersedes them. Findings classified as
     * nothing to keep, or about another package, are left out as well. The rule compares recorded IDs, so a second
     * Finding with the lesson of a note is open until a note cites it.
     *
     * An active note without repository evidence settles nothing: Recall does not deliver it, so its Findings stay
     * open. A retired note settles its Findings either way, and so does an active one whose evidence needs a review.
     *
     * The conclusion was confirmed at validatedAt. Nothing checks it against the current source again, so a
     * reader must present it as an observation from that time.
     *
     * It reads Findings, Proposals and LearningNotes, always from the current root. Neither the event history nor
     * a guidance file that was edited after a Proposal was applied can stop this read.
     *
     * @return list<FindingProjection> ordered by ID
     */
    public function openValidatedFindings(): array
    {
        $findingsById = (new FindingRepository($this->taskIdPattern === null ? new FindingValidator() : new FindingValidator(taskIdPattern: $this->taskIdPattern)))->loadAll($this->root);
        $proposalsById = (new ProposalRepository())->loadRecorded($this->root);
        $settled = [];
        foreach ((new LearningNoteRepository())->loadAll($this->root) as $note) {
            // Recall withholds an active note without repository evidence, so the lesson would reach no task.
            if ($note->status === LearningNoteStatus::ACTIVE && $note->repositoryEvidence === []) {
                continue;
            }
            $settled += array_fill_keys($note->sourceFindings, true);
        }
        foreach ($proposalsById as $proposal) {
            if ($proposal->status !== ProposalStatus::CANDIDATE) {
                $settled += array_fill_keys($proposal->sourceFindings, true);
            }
        }
        foreach ($findingsById as $finding) {
            // A confirmed correction still counts after it was settled itself, for example archived.
            if ($finding->validationStatus !== 'validated' || $finding->status === FindingStatus::REJECTED) {
                continue;
            }
            foreach ((array) ($finding->raw['supersedes_findings'] ?? []) as $supersededId) {
                if (is_string($supersededId)) {
                    $settled[$supersededId] = true;
                }
            }
        }

        $open = [];
        foreach ($findingsById as $finding) {
            if (
                $finding->status !== FindingStatus::VALIDATED
                || isset($settled[$finding->id])
                || $finding->targetPackage !== null
                || in_array($finding->classification, [LearningClassification::IGNORE, LearningClassification::NO_DURABLE_LEARNING], true)
            ) {
                continue;
            }
            $open[] = $this->findingProjection($finding, $proposalsById);
        }
        usort($open, static fn (FindingProjection $left, FindingProjection $right): int => $left->id <=> $right->id);

        return $open;
    }

    /** @return list<ProposalProjection> */
    public function proposals(?string $status = null): array
    {
        $state = $this->state();
        $proposals = [];
        foreach ($state->proposalsById as $proposal) {
            if ($status !== null && $proposal->status->value !== $status) {
                continue;
            }
            $proposals[] = $this->proposalProjection($proposal, $state->findingsById);
        }

        usort(
            $proposals,
            static fn (ProposalProjection $left, ProposalProjection $right): int => [$right->createdAt, $right->id] <=> [$left->createdAt, $left->id],
        );

        return $proposals;
    }

    /**
     * Cost: every call validates the whole Learning root again (the catalog caches nothing, so it never
     * serves a stale snapshot to a long-lived host). Looking up N ids one by one costs N validations;
     * on a mature root that is about 0.2s each. For more than one id call {@see findings()} once and index
     * the result, or ask a {@see snapshot()}, which validates once.
     */
    public function finding(string $findingId): ?FindingProjection
    {
        $state = $this->state();
        $finding = $state->findingsById[$findingId] ?? null;
        if (!$finding instanceof Finding) {
            return null;
        }

        return $this->findingProjection($finding, $state->proposalsById);
    }

    /**
     * Cost: every call validates the whole Learning root again (the catalog caches nothing, so it never
     * serves a stale snapshot to a long-lived host). Looking up N ids one by one costs N validations;
     * on a mature root that is about 0.2s each. For more than one id call {@see proposals()} once and index
     * the result, or ask a {@see snapshot()}, which validates once.
     */
    public function proposal(string $proposalId): ?ProposalProjection
    {
        $state = $this->state();
        $proposal = $state->proposalsById[$proposalId] ?? null;
        if (!$proposal instanceof Proposal) {
            return null;
        }

        return $this->proposalProjection($proposal, $state->findingsById);
    }

    /**
     * Cost: every call validates the whole Learning root again; the catalog caches nothing. Do not call it
     * in a loop over many ids; ask a {@see snapshot()} instead.
     */
    public function guidance(string $guidanceId): ?GuidanceProjection
    {
        $state = $this->state();
        $proposal = $state->proposalsById[$guidanceId] ?? null;
        if (!$proposal instanceof Proposal) {
            return null;
        }
        $usage = $this->usageProjector->project($state->recallSelectionEvents, $state->guidanceOutcomeEvents);

        return GuidanceProjection::fromProposal($proposal, $usage[$guidanceId] ?? null);
    }

    public function forTask(string $taskId): TaskLearningProjection
    {
        $taskId = trim($taskId);
        if ($taskId === '') {
            throw new ValidationException($this->root, null, null, 'task id must not be empty');
        }
        $state = $this->state();
        $taskFindings = array_filter(
            $state->findingsById,
            static fn (Finding $finding): bool => $finding->taskId === $taskId,
        );
        ksort($taskFindings, SORT_STRING);
        $findingIds = array_fill_keys(array_keys($taskFindings), true);
        $taskProposals = array_filter(
            $state->proposalsById,
            static function (Proposal $proposal) use ($findingIds): bool {
                foreach ($proposal->sourceFindings as $findingId) {
                    if (isset($findingIds[$findingId])) {
                        return true;
                    }
                }

                return false;
            },
        );
        ksort($taskProposals, SORT_STRING);
        $usage = $this->usageProjector->project($state->recallSelectionEvents, $state->guidanceOutcomeEvents);

        $findings = [];
        foreach ($taskFindings as $finding) {
            $findings[] = $this->findingProjection($finding, $state->proposalsById);
        }
        $proposals = [];
        $guidance = [];
        foreach ($taskProposals as $proposal) {
            $proposals[] = $this->proposalProjection($proposal, $state->findingsById);
            $projected = GuidanceProjection::fromProposal($proposal, $usage[$proposal->id] ?? null);
            if ($projected !== null) {
                $guidance[] = $projected;
            }
        }
        $outcomeIds = [];
        foreach ($state->outcomes as $outcome) {
            if (($outcome['task_id'] ?? null) !== $taskId || !is_string($outcome['id'] ?? null)) {
                continue;
            }
            $outcomeIds[] = $outcome['id'];
        }
        sort($outcomeIds, SORT_STRING);

        return new TaskLearningProjection($taskId, $findings, $proposals, $guidance, $outcomeIds);
    }

    /**
     * @param array{0: string, 1: string} $left
     * @param array{0: string, 1: string} $right
     */
    private static function recentFirst(array $left, array $right): int
    {
        return [$right[0], $right[1]] <=> [$left[0], $left[1]];
    }

    /**
     * @param list<array{0: string, 1: string}> $items
     * @return list<string>
     */
    private static function idsOf(array $items): array
    {
        return array_map(
            static fn (array $item): string => $item[1],
            array_slice($items, 0, 20),
        );
    }

    public function corpusAnalytics(): CorpusAnalysisResult
    {
        return (new CorpusAnalyticsService())->analyze($this->root);
    }

    /** @return array<string, true> */
    private function currentPrecedentFindingIds(): array
    {
        if ($this->snapshotPrecedentFindingIds instanceof ValidationException) {
            throw $this->snapshotPrecedentFindingIds;
        }
        if ($this->snapshotPrecedentFindingIds !== null) {
            return $this->snapshotPrecedentFindingIds;
        }
        $ids = [];
        foreach ((new LearningNoteRepository())->loadAll($this->root) as $note) {
            foreach ($note->sourceFindings as $findingId) {
                $ids[$findingId] = true;
            }
        }

        return $ids;
    }

    private function state(): LearningRepositoryValidationResult
    {
        return $this->snapshot ?? $this->validator->validate($this->root, $this->taskIdPattern);
    }

    /** @param array<string, Proposal> $proposalsById */
    private function findingProjection(Finding $finding, array $proposalsById): FindingProjection
    {
        $proposalIds = [];
        foreach ($proposalsById as $proposal) {
            if (in_array($finding->id, $proposal->sourceFindings, true)) {
                $proposalIds[] = $proposal->id;
            }
        }

        return FindingProjection::fromFinding($finding, $proposalIds);
    }

    /** @param array<string, Finding> $findingsById */
    private function proposalProjection(Proposal $proposal, array $findingsById): ProposalProjection
    {
        $taskIds = [];
        foreach ($proposal->sourceFindings as $findingId) {
            $finding = $findingsById[$findingId] ?? null;
            if ($finding instanceof Finding) {
                $taskIds[] = $finding->taskId;
            }
        }
        $taskIds = array_values(array_unique($taskIds));

        return ProposalProjection::fromProposal($proposal, $taskIds);
    }
}
