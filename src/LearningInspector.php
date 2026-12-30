<?php

declare(strict_types=1);

namespace voku\AgentLearning;

use DateTimeImmutable;
use voku\AgentLearning\Catalog\FindingProjection;
use voku\AgentLearning\Catalog\GuidanceProjection;
use voku\AgentLearning\Catalog\ProposalProjection;

/**
 * Read-only view of a whole Learning root for a user interface: every record in one list, and one record in full
 * with the records it is linked to and the decisions the owner accepts for it.
 *
 * @phpstan-type RecordRow array{kind: string, id: string, status: string, waiting_for: ?string, title: string, created_at: string, tasks: list<string>, target: ?string}
 * @phpstan-type RelatedRow array{relation: string, kind: string, id: string, status: ?string, title: string}
 * @phpstan-type ActionRow array{command: string, status: string, requires: list<string>, accepts: list<string>}
 */
final readonly class LearningInspector
{
    public const string SCHEMA_VERSION = '1.0';

    /** A reported Finding nobody has checked yet. */
    public const string WAITING_FOR_CHECK = 'check';

    /** A confirmed Finding no LearningNote and no decided Proposal has taken up. */
    public const string WAITING_FOR_HANDLING = 'handling';

    /** A candidate Proposal. */
    public const string WAITING_FOR_DECISION = 'decision';

    /** An approved Proposal whose change is not made yet. */
    public const string WAITING_FOR_APPLICATION = 'application';

    /** An active LearningNote whose proof changed, is gone, or was never recorded. */
    public const string WAITING_FOR_EVIDENCE = 'evidence';

    private const int TITLE_CHARS = 220;

    private LearningCatalog $catalog;

    private LearningNoteService $noteService;

    /** @var array<string, LearningNote> */
    private array $notes;

    public function __construct(
        private string $root,
        private string $projectRoot,
        private ?string $taskIdPattern = null,
        LearningNoteService $noteService = new LearningNoteService(),
    ) {
        $this->noteService = $taskIdPattern === null ? $noteService : $noteService->withTaskIdPattern($taskIdPattern);
        $this->catalog = (new LearningCatalog($root, taskIdPattern: $taskIdPattern))->snapshot();
        $notes = [];
        foreach ((new LearningNoteRepository())->loadAll($root) as $note) {
            $notes[$note->id] = $note;
        }
        $this->notes = $notes;
    }

    /**
     * @return array{
     *     schema_version: string,
     *     counts: array{findings: array<string, int>, proposals: array<string, int>, notes: array<string, int>},
     *     records: list<RecordRow>
     * }
     */
    public function overview(): array
    {
        $overview = $this->catalog->overview();
        $open = array_fill_keys($overview->findingAttentionIds, true);
        $noteCounts = array_fill_keys(array_map(static fn (LearningNoteStatus $status): string => $status->value, LearningNoteStatus::cases()), 0);
        $findings = $this->catalog->findings();
        $taskByFinding = [];
        $rows = [];
        foreach ($findings as $finding) {
            $taskByFinding[$finding->id] = $finding->taskId;
            $rows[] = $this->findingRow($finding, isset($open[$finding->id]));
        }
        foreach ($this->catalog->proposals() as $proposal) {
            $rows[] = $this->proposalRow($proposal);
        }
        foreach ($this->notes as $note) {
            ++$noteCounts[$note->status->value];
            $rows[] = $this->noteRow($note, $taskByFinding);
        }
        usort($rows, static fn (array $left, array $right): int => [new DateTimeImmutable($right['created_at']), $right['id']] <=> [new DateTimeImmutable($left['created_at']), $left['id']]);

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'counts' => ['findings' => $overview->findingCounts, 'proposals' => $overview->proposalCounts, 'notes' => $noteCounts],
            'records' => $rows,
        ];
    }

    /**
     * @return array{
     *     schema_version: string,
     *     kind: string,
     *     id: string,
     *     status: string,
     *     waiting_for: ?string,
     *     revision: string,
     *     record: array<string, mixed>,
     *     related: list<RelatedRow>,
     *     signals: list<string>,
     *     actions: list<ActionRow>
     * }|null null when the root has no such record
     */
    public function show(string $id): ?array
    {
        $finding = $this->catalog->finding($id);
        if ($finding !== null) {
            return $this->showFinding($finding);
        }
        $proposal = $this->catalog->proposal($id);
        if ($proposal !== null) {
            return $this->showProposal($proposal);
        }
        $note = $this->notes[$id] ?? null;

        return $note === null ? null : $this->showNote($note);
    }

    /**
     * @return array{schema_version: string, kind: string, id: string, status: string, waiting_for: ?string, revision: string, record: array<string, mixed>, related: list<RelatedRow>, signals: list<string>, actions: list<ActionRow>}
     */
    private function showFinding(FindingProjection $listed): array
    {
        // The catalog lists the record; what is shown and its revision come from one read of its file.
        $file = RecordFile::read((new FindingTransitionManager())->resolveFindingPath($listed->id, $this->root), $listed->id);
        $recorded = $file->finding();
        $finding = FindingProjection::fromFinding($recorded, $listed->proposalIds);
        $signals = [];
        foreach ((new FindingReviewQueue(taskIdPattern: $this->taskIdPattern))->build($this->root, $this->projectRoot) as $row) {
            if ($row->id === $finding->id) {
                $signals = $row->signals;
            }
        }
        $related = [];
        foreach ($finding->proposalIds as $proposalId) {
            $related[] = $this->related('proposal', $proposalId);
        }
        foreach (['supersedes_findings' => 'supersedes', 'conflicts_with' => 'conflicts_with', 'contradicts_proposal_id' => 'contradicts'] as $field => $relation) {
            foreach ((array) ($recorded->raw[$field] ?? []) as $id) {
                if (is_string($id)) {
                    $related[] = $this->related($relation, $id);
                }
            }
        }
        foreach ($this->notes as $note) {
            if (in_array($finding->id, $note->sourceFindings, true)) {
                $related[] = $this->related('note', $note->id);
            }
        }
        $isOpen = in_array($finding->id, $this->catalog->overview()->findingAttentionIds, true);

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'kind' => 'finding',
            'id' => $finding->id,
            'status' => $finding->status,
            'waiting_for' => $this->findingRow($finding, $isOpen)['waiting_for'],
            'revision' => $file->revision,
            'record' => $finding->toArray(),
            'related' => $related,
            'signals' => $signals,
            'actions' => self::actions(RecordAction::forFinding(FindingStatus::from($finding->status), trim($finding->validatedConclusion ?? '') !== '')),
        ];
    }

    /**
     * @return array{schema_version: string, kind: string, id: string, status: string, waiting_for: ?string, revision: string, record: array<string, mixed>, related: list<RelatedRow>, signals: list<string>, actions: list<ActionRow>}
     */
    private function showProposal(ProposalProjection $listed): array
    {
        $file = RecordFile::read((new ProposalTransitionManager())->resolveProposalPath($listed->id, $this->root), $listed->id);
        $proposal = ProposalProjection::fromProposal($file->proposal(), $listed->sourceTaskIds);
        $signals = [];
        foreach ((new ProposalReviewQueue($this->taskIdPattern))->build($this->root, $this->projectRoot) as $row) {
            if ($row->id !== $proposal->id) {
                continue;
            }
            $signals = $row->signals;
            foreach ($row->wordingMatches as $match) {
                $signals[] = 'wording_in:' . $match->file . '(' . ($match->exact ? 'exact' : $match->containmentPercent . '%') . ')';
            }
        }
        $related = array_map(fn (string $id): array => $this->related('source', $id), $proposal->sourceFindingIds);
        foreach ($proposal->supersedesProposalIds as $id) {
            $related[] = $this->related('supersedes', $id);
        }
        foreach ($proposal->conflictsWithProposalIds as $id) {
            $related[] = $this->related('conflicts_with', $id);
        }
        if ($proposal->correctsProposalId !== null) {
            $related[] = $this->related('corrects', $proposal->correctsProposalId);
        }
        foreach ($this->notes as $note) {
            if (in_array($proposal->id, $note->sourceProposals, true)) {
                $related[] = $this->related('note', $note->id);
            }
        }
        $guidance = $this->catalog->guidance($proposal->id);

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'kind' => 'proposal',
            'id' => $proposal->id,
            'status' => $proposal->status,
            'waiting_for' => $this->proposalRow($proposal)['waiting_for'],
            'revision' => $file->revision,
            'record' => [
                ...$proposal->toArray(),
                'usage' => $guidance === null ? null : self::usage($guidance),
            ],
            'related' => $related,
            'signals' => $signals,
            'actions' => self::actions(RecordAction::forProposal(ProposalStatus::from($proposal->status), Action::from($proposal->action))),
        ];
    }

    /**
     * @return array{schema_version: string, kind: string, id: string, status: string, waiting_for: ?string, revision: string, record: array<string, mixed>, related: list<RelatedRow>, signals: list<string>, actions: list<ActionRow>}
     */
    private function showNote(LearningNote $note): array
    {
        $signals = [];
        if ($note->status === LearningNoteStatus::ACTIVE) {
            $review = $this->noteService->reviewEvidence($this->root, $note->id, $this->projectRoot);
            foreach ($review->repositoryEvidence as $evidence) {
                $signals[] = 'evidence_' . $evidence->state->value . ':' . $evidence->sourceRef;
            }
            if ($review->repositoryEvidence === []) {
                $signals[] = $review->evidenceState->value;
            }
        }
        $related = array_map(fn (string $id): array => $this->related('source', $id), [...$note->sourceFindings, ...$note->sourceProposals]);

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'kind' => 'note',
            'id' => $note->id,
            'status' => $note->status->value,
            'waiting_for' => $this->noteWaitsFor($note),
            'revision' => $note->digest(),
            'record' => $note->toArray(),
            'related' => $related,
            'signals' => $signals,
            // A LearningNote changes only through agent-learning-note, which needs its proof in the repository.
            'actions' => [],
        ];
    }

    /** @return RecordRow */
    private function findingRow(FindingProjection $finding, bool $isOpen): array
    {
        return [
            'kind' => 'finding',
            'id' => $finding->id,
            'status' => $finding->status,
            'waiting_for' => match (true) {
                !$isOpen => null,
                $finding->status === FindingStatus::CANDIDATE->value => self::WAITING_FOR_CHECK,
                default => self::WAITING_FOR_HANDLING,
            },
            'title' => self::title($finding->validatedConclusion ?? $finding->observation),
            'created_at' => $finding->createdAt,
            'tasks' => [$finding->taskId],
            'target' => null,
        ];
    }

    /** @return RecordRow */
    private function proposalRow(ProposalProjection $proposal): array
    {
        return [
            'kind' => 'proposal',
            'id' => $proposal->id,
            'status' => $proposal->status,
            'waiting_for' => match ($proposal->status) {
                ProposalStatus::CANDIDATE->value => self::WAITING_FOR_DECISION,
                ProposalStatus::APPROVED->value => self::WAITING_FOR_APPLICATION,
                default => null,
            },
            'title' => self::title($proposal->proposedChange ?? $proposal->proposalReason ?? $proposal->reason),
            'created_at' => $proposal->createdAt,
            'tasks' => $proposal->sourceTaskIds,
            'target' => $proposal->target,
        ];
    }

    /**
     * @param array<string, string> $taskByFinding
     *
     * @return RecordRow
     */
    private function noteRow(LearningNote $note, array $taskByFinding): array
    {
        $tasks = [];
        foreach ($note->sourceFindings as $findingId) {
            if (isset($taskByFinding[$findingId])) {
                $tasks[] = $taskByFinding[$findingId];
            }
        }

        return [
            'kind' => 'note',
            'id' => $note->id,
            'status' => $note->status->value,
            'waiting_for' => $this->noteWaitsFor($note),
            'title' => self::title($note->content->title),
            'created_at' => $note->createdAt,
            'tasks' => array_values(array_unique($tasks)),
            'target' => null,
        ];
    }

    private function noteWaitsFor(LearningNote $note): ?string
    {
        return $note->status === LearningNoteStatus::ACTIVE && $this->noteService->evidenceState($note, $this->projectRoot) !== LearningNoteEvidenceState::CURRENT
            ? self::WAITING_FOR_EVIDENCE
            : null;
    }

    /** @return RelatedRow a status of null says that the root does not have the record */
    private function related(string $relation, string $id): array
    {
        $finding = $this->catalog->finding($id);
        if ($finding !== null) {
            return ['relation' => $relation, 'kind' => 'finding', 'id' => $id, 'status' => $finding->status, 'title' => self::title($finding->validatedConclusion ?? $finding->observation)];
        }
        $proposal = $this->catalog->proposal($id);
        if ($proposal !== null) {
            return ['relation' => $relation, 'kind' => 'proposal', 'id' => $id, 'status' => $proposal->status, 'title' => self::title($proposal->proposedChange ?? $proposal->proposalReason ?? $proposal->reason)];
        }
        $note = $this->notes[$id] ?? null;

        return $note === null
            ? ['relation' => $relation, 'kind' => 'unknown', 'id' => $id, 'status' => null, 'title' => '']
            : ['relation' => $relation, 'kind' => 'note', 'id' => $id, 'status' => $note->status->value, 'title' => self::title($note->content->title)];
    }

    /** @return array{eligible: int, selected: int, applied: int, helpful: int, irrelevant: int, harmful: int, violation_detected: int} */
    private static function usage(GuidanceProjection $guidance): array
    {
        $usage = $guidance->usage;

        return [
            'eligible' => $usage->eligible,
            'selected' => $usage->selected,
            'applied' => $usage->applied,
            'helpful' => $usage->helpful,
            'irrelevant' => $usage->irrelevant,
            'harmful' => $usage->harmful,
            'violation_detected' => $usage->violationDetected,
        ];
    }

    /**
     * @param list<RecordAction> $actions
     *
     * @return list<ActionRow>
     */
    private static function actions(array $actions): array
    {
        return array_map(static fn (RecordAction $action): array => $action->toArray(), $actions);
    }

    private static function title(string $text): string
    {
        $text = preg_replace('/\s+/u', ' ', trim($text)) ?? trim($text);

        return mb_strlen($text) > self::TITLE_CHARS ? mb_substr($text, 0, self::TITLE_CHARS) . '…' : $text;
    }
}
