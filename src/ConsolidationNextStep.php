<?php

declare(strict_types=1);

namespace voku\AgentLearning;

/**
 * The valid continuation after `prepare`, derived from the selected Findings'
 * current classification.
 *
 * `prepare` writes a prompt, not a result. This projection names the owner
 * commands, the authoring skill and the completion artifact, so a host can
 * continue without reconstructing the Learning workflow itself. It decides
 * nothing: classification and approval stay with their existing owners.
 *
 * `commands` run as printed. `command_templates` need authored input first;
 * every `{NAME}` in a template is listed in its `placeholders`.
 */
final readonly class ConsolidationNextStep
{
    public const KIND_CLASSIFY = 'classify_findings';
    public const KIND_SPLIT = 'split_selection';
    public const KIND_AUTHOR_PROPOSAL = 'author_consolidation_result';
    public const KIND_AUTHOR_NOTE = 'author_learning_note';
    public const KIND_NONE = 'none';

    private const IMPORT_TEMPLATE_PLACEHOLDERS = [
        'RESULT_JSON' => 'Path of the consolidation result JSON you authored from the prompt schema, outside the Learning root.',
    ];

    /**
     * @param list<string>                                                      $findingIds
     * @param array<string, list<string>>                                       $findingsByClassification classification value (or "unclassified") => Finding IDs
     * @param list<string>                                                      $commands                 executable as printed
     * @param list<array{command: string, placeholders: array<string, string>}> $commandTemplates         need authored input
     */
    private function __construct(
        public string $kind,
        public array $findingIds,
        public array $findingsByClassification,
        public ?string $requiredSkill,
        public array $commands,
        public array $commandTemplates,
        public string $expectedArtifact,
        public string $instruction,
    ) {
    }

    /**
     * @param list<Finding> $findings
     * @param list<string>  $guidancePaths the --guidance paths prepare used; re-prepare keeps them
     * @param string|null   $outputPath    the prompt path prepare wrote; split outputs are derived from it
     */
    public static function fromFindings(
        array $findings,
        string $root,
        ?string $taskIdPattern = null,
        array $guidancePaths = [],
        ?string $outputPath = null,
    ): self {
        if ($findings === []) {
            return new self(self::KIND_NONE, [], [], null, [], [], 'none', 'No Finding is selected; there is nothing to consolidate.');
        }

        $ids = array_map(static fn (Finding $finding): string => $finding->id, $findings);
        $groups = [];
        foreach ($findings as $finding) {
            $groups[$finding->classification instanceof LearningClassification ? $finding->classification->value : 'unclassified'][] = $finding->id;
        }
        ksort($groups);

        $rootArgs = '--root ' . escapeshellarg($root);
        // Findings were selected under this pattern; commands that re-read them must use it too.
        $patternArgs = $taskIdPattern === null ? '' : ' --task-id-pattern ' . escapeshellarg($taskIdPattern);
        $prepare = static function (array $findingIds, ?string $output) use ($rootArgs, $patternArgs, $guidancePaths): string {
            $command = 'vendor/bin/agent-learning prepare ' . $rootArgs . $patternArgs;
            foreach ($guidancePaths as $guidancePath) {
                $command .= ' --guidance ' . escapeshellarg($guidancePath);
            }
            if ($output !== null) {
                $command .= ' --output ' . escapeshellarg($output);
            }
            foreach ($findingIds as $findingId) {
                $command .= ' --finding ' . escapeshellarg((string) $findingId);
            }

            return $command;
        };

        if (isset($groups['unclassified'])) {
            $templates = array_map(
                static fn (string $id): array => [
                    'command' => 'vendor/bin/agent-learning finding-classify ' . escapeshellarg($id) . ' {LEARNING_DECISION} ' . $rootArgs . $patternArgs
                        . ' --pattern-key {PATTERN_KEY} --given {GIVEN} --when {WHEN} --then {THEN}',
                    'placeholders' => [
                        'LEARNING_DECISION' => 'One of ' . implode(', ', array_map(static fn (LearningClassification $case): string => $case->value, LearningClassification::cases())) . ', decided from the evidence.',
                        'PATTERN_KEY' => 'Stable dot-separated lowercase key. IGNORE takes no pattern key or validation case; drop those options for it.',
                        'GIVEN' => 'Validation case precondition, shell-quoted.',
                        'WHEN' => 'Validation case action, shell-quoted.',
                        'THEN' => 'Validation case expectation, shell-quoted.',
                    ],
                ],
                $groups['unclassified'],
            );

            return new self(
                self::KIND_CLASSIFY,
                $ids,
                $groups,
                null,
                [$prepare($ids, $outputPath)],
                $templates,
                'classified_findings',
                'Classify every unclassified Finding from its evidence first (fill in the templates), then run the same prepare again. The classification decides which owner authors the result.',
            );
        }

        if (count($groups) > 1) {
            $commands = [];
            foreach ($groups as $classificationValue => $groupIds) {
                // A distinct output per group: one shared path would let the second prepare overwrite the first.
                $commands[] = $prepare($groupIds, self::splitOutputPath($root, $outputPath, (string) $classificationValue));
            }

            return new self(
                self::KIND_SPLIT,
                $ids,
                $groups,
                null,
                $commands,
                [],
                'one_selection_per_classification',
                'The selection mixes classifications that have different owners. Run each prepare command; each writes its own prompt and prints its own next step.',
            );
        }

        $classification = LearningClassification::from((string) array_key_first($groups));
        $importTemplate = [
            'command' => 'vendor/bin/agent-learning proposal-import ' . $rootArgs . ' --input {RESULT_JSON}',
            'placeholders' => self::IMPORT_TEMPLATE_PLACEHOLDERS,
        ];

        return match ($classification) {
            LearningClassification::UPDATE_SKILL, LearningClassification::CREATE_SKILL => new self(
                self::KIND_AUTHOR_PROPOSAL,
                $ids,
                $groups,
                'agent-skill-promotion',
                [],
                [$importTemplate],
                'candidate_proposal',
                'Author one result matching the schema with learning_decision ' . $classification->value . ' and target_type skill, then import it. '
                    . 'If the evidence instead describes an objectively detectable rule, do not import a skill result: a constraint result omits learning_decision and is authored through agent-hard-constraint-author.',
            ),
            LearningClassification::ADD_LEARNING_NOTE => new self(
                self::KIND_AUTHOR_NOTE,
                $ids,
                $groups,
                'agent-learning-note',
                ['vendor/bin/agent-learning-note prepare ' . $rootArgs . implode('', array_map(static fn (string $id): string => ' --finding ' . escapeshellarg($id), $ids))],
                [[
                    'command' => 'vendor/bin/agent-learning-note publish ' . $rootArgs . ' --input {CANDIDATE_JSON}',
                    'placeholders' => ['CANDIDATE_JSON' => 'Path of the LearningNote candidate you authored from the note prepare output.'],
                ]],
                'learning_note',
                'A LearningNote has its own prepare/publish owner. Do not import a consolidation result for it.',
            ),
            LearningClassification::NO_DURABLE_LEARNING, LearningClassification::IGNORE => new self(
                self::KIND_AUTHOR_PROPOSAL,
                $ids,
                $groups,
                null,
                [],
                [$importTemplate],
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
            'command_templates' => $this->commandTemplates,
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
        if ($this->commands !== []) {
            $lines[] = 'Run as printed:';
            $lines[] = '';
            foreach ($this->commands as $command) {
                $lines[] = '    ' . $command;
            }
            $lines[] = '';
        }
        foreach ($this->commandTemplates as $template) {
            $lines[] = 'Fill in, then run:';
            $lines[] = '';
            $lines[] = '    ' . $template['command'];
            $lines[] = '';
            foreach ($template['placeholders'] as $name => $description) {
                $lines[] = '- `{' . $name . '}`: ' . $description;
            }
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

    private static function splitOutputPath(string $root, ?string $outputPath, string $classification): string
    {
        $base = $outputPath ?? rtrim($root, '/') . '/consolidation-input.md';
        $info = pathinfo($base);
        $directory = !isset($info['dirname']) || $info['dirname'] === '.' ? '' : $info['dirname'] . '/';
        $extension = isset($info['extension']) ? '.' . $info['extension'] : '';

        return $directory . $info['filename'] . '.' . strtolower($classification) . $extension;
    }
}
