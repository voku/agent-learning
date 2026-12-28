<?php

declare(strict_types=1);

namespace voku\AgentLearning;

use DateTimeImmutable;

final class FindingToMemoryPromotionPolicy
{
    public function __construct(
        private readonly PromotionThresholds $thresholds = new PromotionThresholds(),
    ) {
    }

    /**
     * A pattern whose LearningNote was retired is not offered again for the Findings that existed at that time. A
     * confirmed Finding recorded later says that the problem came back, and then the whole pattern counts again.
     *
     * @param array<string, Finding> $findingsById
     * @param array<string, LearningNote> $notes active and retired
     * @return list<EvolutionDecision>
     */
    public function evaluate(array $findingsById, array $notes = []): array
    {
        $retiredNotes = $this->lastRetiredNotes($notes);
        $groups = [];
        foreach ($findingsById as $finding) {
            if (
                !$finding->isValidatedEvidence()
                || $finding->classification === LearningClassification::NO_DURABLE_LEARNING
                || $finding->classification === LearningClassification::IGNORE
            ) {
                continue;
            }
            $key = $finding->patternKey ?? implode('|', $finding->scope);
            if ($key === '') {
                continue;
            }
            // A path such as composer.json can be spelled like a pattern key, so the two never share a group.
            $groups[($finding->patternKey === null ? 'scope:' : 'pattern:') . $key][] = $finding;
        }
        ksort($groups);

        $decisions = [];
        foreach ($groups as $findings) {
            $patternKey = $findings[0]->patternKey;
            $key = $patternKey ?? implode('|', $findings[0]->scope);
            $retiredNote = $patternKey === null ? null : ($retiredNotes[$patternKey] ?? null);
            $recurrences = $retiredNote === null ? [] : $this->recurrences($findings, $retiredNote);
            if ($retiredNote !== null && $recurrences === []) {
                continue;
            }
            $taskIds = [];
            $sourceFindings = [];
            $scope = [];
            $criticalJustification = false;
            foreach ($findings as $finding) {
                $taskIds[$finding->taskId] = true;
                $sourceFindings[] = $finding->id;
                foreach ($finding->scope as $scopeItem) {
                    $scope[$scopeItem] = true;
                }
                $criticalJustification = $criticalJustification || is_string($finding->raw['critical_incident_justification'] ?? null);
            }
            $distinctTasks = array_keys($taskIds);
            sort($distinctTasks);
            $sourceFindings = array_values(array_unique($sourceFindings));
            sort($sourceFindings);
            $scopeList = array_keys($scope);
            sort($scopeList);

            if (
                count($sourceFindings) < $this->thresholds->findingToMemoryValidatedFindings
                ||
                (count($distinctTasks) < 2 && !$criticalJustification)
                ||
                $scopeList === []
            ) {
                continue;
            }

            $wordingSource = $recurrences[0] ?? $findings[0];
            $memoryText = $wordingSource->validatedConclusion ?? $wordingSource->observation;
            $decisions[] = new EvolutionDecision(
                EvolutionDecisionType::PROMOTION_CANDIDATE,
                'finding-group.' . $key,
                GuidanceType::MEMORY,
                GuidanceType::MEMORY,
                [],
                $distinctTasks,
                $retiredNote === null
                    ? 'Validated findings recur across independent tasks and have explicit repository scope.'
                    : 'The problem occurred again after its LearningNote was retired.',
                $retiredNote === null
                    ? 'A reviewer must confirm the wording is durable memory rather than task-specific advice.'
                    : 'A reviewer must first check why the reason for retiring ' . $retiredNote->id . ' did not hold; repairing that check may be enough.',
                $scopeList,
                ['review source findings and confirm memory wording'],
                $sourceFindings,
                Action::ADD,
                null,
                'Remember this recurring repository pattern: ' . $memoryText,
            );
        }

        return $decisions;
    }

    /**
     * The last retired note of every pattern that has no active note. An active note means the lesson moved.
     *
     * @param array<string, LearningNote> $notes
     * @return array<string, LearningNote> by pattern key
     */
    private function lastRetiredNotes(array $notes): array
    {
        $active = [];
        $retired = [];
        foreach ($notes as $note) {
            if ($note->status === LearningNoteStatus::ACTIVE) {
                $active[$note->patternKey] = true;
                continue;
            }
            $previous = $retired[$note->patternKey] ?? null;
            if ($previous === null || new DateTimeImmutable($previous->updatedAt) < new DateTimeImmutable($note->updatedAt)) {
                $retired[$note->patternKey] = $note;
            }
        }

        return array_diff_key($retired, $active);
    }

    /**
     * @param list<Finding> $findings
     * @return list<Finding> newest first
     */
    private function recurrences(array $findings, LearningNote $retiredNote): array
    {
        $retiredAt = new DateTimeImmutable($retiredNote->updatedAt);
        $recurrences = array_values(array_filter(
            $findings,
            static fn (Finding $finding): bool => !in_array($finding->id, $retiredNote->sourceFindings, true)
                && new DateTimeImmutable($finding->createdAt) > $retiredAt,
        ));
        usort(
            $recurrences,
            static fn (Finding $left, Finding $right): int => [new DateTimeImmutable($right->createdAt), $right->id] <=> [new DateTimeImmutable($left->createdAt), $left->id],
        );

        return $recurrences;
    }
}
