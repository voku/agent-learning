<?php

declare(strict_types=1);

namespace voku\AgentLearning;

use DateTimeImmutable;

final class EvidenceQualityAuditor
{
    public function __construct(
        private readonly ScopePathMaintenanceResolver $scopePaths = new ScopePathMaintenanceResolver(),
    ) {
    }

    /**
     * @param array<string, Finding> $findingsById
     * @param array<string, Proposal> $proposalsById
     * @param list<RecallSelectionEvent> $selectionEvents
     * @param list<GuidanceOutcomeEvent> $outcomeEvents
     * @param array<string, LearningNote> $notes active and retired
     * @return list<DreamWarning>
     */
    public function audit(
        array $findingsById,
        array $proposalsById,
        array $selectionEvents,
        array $outcomeEvents,
        ?string $projectRoot,
        int $reviewHorizonDays,
        DateTimeImmutable $now,
        array $notes = [],
    ): array {
        $warnings = [];
        // Selected-but-unjudged guidance is neutral, not missing evidence.
        // Asking for a judgement on every selected item made sessions invent
        // `not_used`/`irrelevant` rows (82% of all outcomes in one real
        // consumer) that no retirement ever relied on. Coverage stays visible
        // through the judged/selected metric instead of as a warning.
        $unknownIds = [];
        foreach ($outcomeEvents as $event) {
            if ($event->outcome === OutcomeValue::UNKNOWN) {
                $unknownIds[] = $event->id;
            }
        }
        if ($unknownIds !== []) {
            sort($unknownIds);
            $warnings[] = new DreamWarning(
                'outcome_unknown',
                'Explicit unknown outcomes are tracked separately from harmful or negative outcomes.',
                $this->bounded($unknownIds),
                'Replace unknown outcomes with a specific signal when the task can be reviewed safely.',
            );
        }

        $agedFindingIds = [];
        $danglingReferenceIds = [];
        foreach ($findingsById as $finding) {
            if ($finding->status === FindingStatus::CANDIDATE || $finding->status === FindingStatus::VALIDATED) {
                $createdAt = new DateTimeImmutable($finding->createdAt);
                if ($createdAt->modify('+' . $reviewHorizonDays . ' days') < $now) {
                    $agedFindingIds[] = $finding->id;
                }
            }

            if ($projectRoot === null) {
                continue;
            }
            foreach ($finding->evidence as $index => $evidence) {
                if (($evidence['type'] ?? null) !== 'file_reference' || !is_string($evidence['path'] ?? null)) {
                    continue;
                }
                $path = $evidence['path'];
                $fullPath = str_starts_with($path, '/') ? $path : rtrim($projectRoot, '/') . '/' . ltrim($path, '/');
                if (!is_file($fullPath)) {
                    $danglingReferenceIds[] = $finding->id . ':evidence:' . $index;
                }
            }
        }
        if ($agedFindingIds !== []) {
            sort($agedFindingIds);
            $warnings[] = new DreamWarning(
                'finding_review_horizon_exceeded',
                'Candidate or validated findings have exceeded the configured review horizon.',
                $this->bounded($agedFindingIds),
                'Review the finding: validate, invalidate, supersede, consolidate, archive, or retain it with an explicit reason.',
            );
        }
        if ($danglingReferenceIds !== []) {
            sort($danglingReferenceIds);
            $warnings[] = new DreamWarning(
                'evidence_reference_unresolvable',
                'File-reference evidence no longer resolves under the supplied project root.',
                $this->bounded($danglingReferenceIds),
                'Update the evidence reference or record why the source is intentionally unavailable.',
            );
        }

        $incompleteLineageIds = [];
        foreach ($proposalsById as $proposal) {
            if (!in_array($proposal->status, [ProposalStatus::APPROVED, ProposalStatus::APPLIED, ProposalStatus::RETIRED], true)) {
                continue;
            }
            if ($proposal->sourceFindings === [] || $proposal->approvedBy === null || $proposal->approvedAt === null) {
                $incompleteLineageIds[] = $proposal->id;
                continue;
            }
            foreach ($proposal->sourceFindings as $findingId) {
                if (!isset($findingsById[$findingId])) {
                    $incompleteLineageIds[] = $proposal->id . ':source:' . $findingId;
                }
            }
        }
        if ($incompleteLineageIds !== []) {
            sort($incompleteLineageIds);
            $warnings[] = new DreamWarning(
                'guidance_lineage_incomplete',
                'Applied, approved, or retired guidance has incomplete source-finding or decision lineage.',
                $this->bounded($incompleteLineageIds),
                'Restore the source finding and recorded reviewer decision before changing active guidance.',
            );
        }

        if ($projectRoot !== null) {
            array_push($warnings, ...$this->staleScopeWarnings($proposalsById, $projectRoot));
        }

        array_push($warnings, ...$this->noteUsefulnessWarnings($notes, $proposalsById, $projectRoot, $reviewHorizonDays, $now));

        usort($warnings, static fn (DreamWarning $a, DreamWarning $b): int => $a->code <=> $b->code);

        return $warnings;
    }

    /**
     * Recorded facts that make it worth asking whether an active LearningNote is still needed. None of them proves
     * that it is not, so this asks the question and never retires a note.
     *
     * @param array<string, LearningNote> $notes
     * @param array<string, Proposal> $proposalsById
     * @return list<DreamWarning>
     */
    private function noteUsefulnessWarnings(array $notes, array $proposalsById, ?string $projectRoot, int $reviewHorizonDays, DateTimeImmutable $now): array
    {
        $reasons = [];
        foreach ($notes as $note) {
            if ($note->status !== LearningNoteStatus::ACTIVE) {
                continue;
            }
            foreach ($proposalsById as $proposal) {
                if ($proposal->status === ProposalStatus::APPLIED && array_intersect($proposal->sourceFindings, $note->sourceFindings) !== []) {
                    $reasons[] = $note->id . ':applied_guidance:' . $proposal->id;
                }
            }
            if ((new DateTimeImmutable($note->updatedAt))->modify('+' . $reviewHorizonDays . ' days') < $now) {
                $reasons[] = $note->id . ':review_horizon_exceeded';
            }
            try {
                $evidenceState = $projectRoot === null ? null : (new LearningNoteService())->evidenceState($note, $projectRoot);
            } catch (ValidationException) {
                // One note with evidence that must not be read does not stop the review of everything else.
                $reasons[] = $note->id . ':evidence_unreadable';
                continue;
            }
            if ($evidenceState === LearningNoteEvidenceState::REVIEW_NEEDED || $evidenceState === LearningNoteEvidenceState::SOURCE_MISSING) {
                $reasons[] = $note->id . ':evidence_' . $evidenceState->value;
            }
        }
        if ($reasons === []) {
            return [];
        }
        sort($reasons);

        return [new DreamWarning(
            'learning_note_usefulness_review',
            'Active LearningNotes may no longer be needed: their evidence changed or cannot be read, other guidance was applied for the same finding, or nobody looked at them within the review horizon.',
            $this->bounded($reasons),
            'Check whether a test or check now prevents the problem: put the mistake back and see it fail. Then retire the note with that evidence, keep the part that is not covered, or keep the note.',
        )];
    }

    /**
     * Active guidance whose scope names a path that no longer exists (agent-learning#217).
     * The lesson stays valid; only its scope is stale. Never rewrites or retires guidance.
     *
     * @param array<string, Proposal> $proposalsById
     * @return list<DreamWarning>
     */
    private function staleScopeWarnings(array $proposalsById, string $projectRoot): array
    {
        $rescope = [];
        $maintenance = [];
        foreach ($proposalsById as $proposal) {
            if (!in_array($proposal->status, [ProposalStatus::APPROVED, ProposalStatus::APPLIED], true)) {
                continue;
            }
            foreach ($proposal->scope as $scopePath) {
                $resolution = $this->scopePaths->resolve($projectRoot, $scopePath);
                if ($resolution === null) {
                    continue;
                }
                if ($resolution['state'] === ScopePathMaintenanceResolver::RESCOPE_CANDIDATE) {
                    $rescope[] = $proposal->id . ':scope:' . $resolution['path'] . ' -> ' . $resolution['candidate'];
                } else {
                    $maintenance[] = $proposal->id . ':scope:' . $resolution['path'] . ' (' . $resolution['state']
                        . ($resolution['candidates'] === [] ? '' : ': ' . implode(', ', $resolution['candidates'])) . ')';
                }
            }
        }

        $warnings = [];
        if ($rescope !== []) {
            sort($rescope);
            $warnings[] = new DreamWarning(
                'guidance_scope_rescope_candidate',
                'Active guidance is scoped to a path that Git history shows was moved; the lesson itself is not invalidated.',
                $this->bounded($rescope),
                'Review the proposed current path and re-scope the guidance through a reviewed proposal update, keeping its lesson, provenance and lineage.',
            );
        }
        if ($maintenance !== []) {
            sort($maintenance);
            $warnings[] = new DreamWarning(
                'guidance_scope_maintenance_required',
                'Active guidance is scoped to a path that no longer exists and has no single current location in Git rename history.',
                $this->bounded($maintenance),
                'Choose a durable scope or example by hand, or record why the path is intentionally gone; do not retire the lesson only because its path moved.',
            );
        }

        return $warnings;
    }

    /**
     * @param list<string> $ids
     * @return list<string>
     */
    private function bounded(array $ids): array
    {
        return array_slice($ids, 0, 20);
    }
}
