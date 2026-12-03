<?php

declare(strict_types=1);

namespace voku\AgentLearning;

/**
 * The valid continuation after `prepare`, derived from the selected Findings'
 * current classification.
 *
 * `prepare` writes a prompt, not a result. This projection names the owner
 * command, the authoring skill and the completion artifact, so a host can
 * continue without reconstructing the Learning workflow itself. It decides
 * nothing: classification and approval stay with their existing owners.
 */
final readonly class ConsolidationNextStep
{
    public const KIND_CLASSIFY = 'classify_findings';
    public const KIND_SPLIT = 'split_selection';
    public const KIND_AUTHOR_PROPOSAL = 'author_consolidation_result';
    public const KIND_AUTHOR_NOTE = 'author_learning_note';
    public const KIND_NONE = 'none';

    /**
     * @param list<string>                $findingIds
     * @param array<string, list<string>> $findingsByClassification classification value (or "unclassified") => Finding IDs
     * @param list<string>                $commands
     */
    private function __construct(
        public string $kind,
        public array $findingIds,
        public array $findingsByClassification,
        public ?string $requiredSkill,
        public array $commands,
        public string $expectedArtifact,
        public string $instruction,
    ) {
    }

    /**
     * @param list<Finding> $findings
     */
    public static function fromFindings(array $findings, string $root = '<learning-root>'): self
    {
        $ids = array_map(static fn (Finding $finding): string => $finding->id, $findings);
        $groups = [];
        foreach ($findings as $finding) {
            $groups[$finding->classification instanceof LearningClassification ? $finding->classification->value : 'unclassified'][] = $finding->id;
        }
        ksort($groups);
        $root = self::shellArgument($root);
        $findingArgs = implode(' ', array_map(static fn (string $id): string => '--finding ' . self::shellArgument($id), $ids));

        if ($findings === []) {
            return new self(self::KIND_NONE, [], [], null, [], 'none', 'No Finding is selected; there is nothing to consolidate.');
        }

        if (isset($groups['unclassified'])) {
            $commands = array_map(
                static fn (string $id): string => 'vendor/bin/agent-learning finding-classify ' . self::shellArgument($id) . ' <LEARNING_DECISION> --root ' . $root . ' --pattern-key <key> --given <text> --when <text> --then <text>',
                $groups['unclassified'],
            );

            return new self(
                self::KIND_CLASSIFY,
                $ids,
                $groups,
                null,
                $commands,
                'classified_findings',
                'Classify every unclassified Finding from its evidence first, then run prepare again. The classification decides which owner authors the result.',
            );
        }

        if (count($groups) > 1) {
            $commands = [];
            foreach ($groups as $ids) {
                $commands[] = 'vendor/bin/agent-learning prepare --root ' . $root . ' ' . implode(' ', array_map(static fn (string $id): string => '--finding ' . self::shellArgument($id), $ids));
            }

            return new self(
                self::KIND_SPLIT,
                array_merge(...array_values($groups)),
                $groups,
                null,
                $commands,
                'one_selection_per_classification',
                'The selection mixes classifications that have different owners. Prepare one selection per classification.',
            );
        }

        $classification = LearningClassification::from((string) array_key_first($groups));

        return match ($classification) {
            LearningClassification::UPDATE_SKILL, LearningClassification::CREATE_SKILL => new self(
                self::KIND_AUTHOR_PROPOSAL,
                $ids,
                $groups,
                'agent-skill-promotion',
                ['vendor/bin/agent-learning proposal-import --root ' . $root . ' --input <consolidation-result.json>'],
                'candidate_proposal',
                'Author one result matching the schema with learning_decision ' . $classification->value . ' (target_type skill, or constraint when the agent-hard-constraint-author route applies), then import it. The import returns a candidate Proposal ID; a named human approves it.',
            ),
            LearningClassification::ADD_LEARNING_NOTE => new self(
                self::KIND_AUTHOR_NOTE,
                $ids,
                $groups,
                'agent-learning-note',
                [
                    'vendor/bin/agent-learning-note prepare --root ' . $root . ' ' . $findingArgs,
                    'vendor/bin/agent-learning-note publish --root ' . $root . ' --input <candidate.json>',
                ],
                'learning_note',
                'A LearningNote has its own prepare/publish owner. Do not import a consolidation result for it.',
            ),
            LearningClassification::NO_DURABLE_LEARNING, LearningClassification::IGNORE => new self(
                self::KIND_AUTHOR_PROPOSAL,
                $ids,
                $groups,
                null,
                ['vendor/bin/agent-learning proposal-import --root ' . $root . ' --input <consolidation-result.json>'],
                'candidate_proposal',
                'Author one result with action NO_DURABLE_LEARNING and learning_decision ' . $classification->value . ', then import it. A named human acknowledges or rejects the candidate.',
            ),
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'source_findings' => $this->findingIds,
            'findings_by_classification' => $this->findingsByClassification,
            'required_skill' => $this->requiredSkill,
            'commands' => $this->commands,
            'expected_artifact' => $this->expectedArtifact,
            'approval_required_for_activation' => true,
            'instruction' => $this->instruction,
        ];
    }

    public function render(): string
    {
        $lines = ['## Next step', '', $this->instruction, ''];
        if ($this->requiredSkill !== null) {
            $lines[] = 'Authoring skill: `' . $this->requiredSkill . '` (load it if your host installed it; the schema above is sufficient when it is unavailable).';
            $lines[] = '';
        }
        foreach ($this->commands as $command) {
            $lines[] = '    ' . $command;
        }
        if ($this->commands !== []) {
            $lines[] = '';
        }
        $lines[] = 'Complete when: ' . match ($this->expectedArtifact) {
            'candidate_proposal' => 'the import prints a candidate Proposal ID. It is not approved or active guidance.',
            'learning_note' => 'publish prints a LearningNote ID. It is precedent, not active guidance.',
            'classified_findings' => 'every selected Finding has a classification and prepare has been run again.',
            'one_selection_per_classification' => 'each classification group has been prepared on its own.',
            default => 'nothing is selected.',
        };

        return implode("\n", $lines);
    }

    private static function shellArgument(string $value): string
    {
        return preg_match('/^[A-Za-z0-9_.\/<>:-]+$/', $value) === 1 ? $value : escapeshellarg($value);
    }
}
