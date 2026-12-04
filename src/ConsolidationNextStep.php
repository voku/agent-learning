<?php

declare(strict_types=1);

namespace voku\AgentLearning;

/**
 * The valid continuation after `prepare`, derived from the selected Findings'
 * current classification and pattern.
 *
 * `prepare` writes a prompt, not a result. This projection names the owner
 * commands, the authoring skill and the completion artifact, so a host can
 * continue without reconstructing the Learning workflow itself. It decides
 * nothing: classification and approval stay with their existing owners.
 *
 * `commands` run as printed. `command_templates` need authored input first;
 * every `{NAME}` in a template is listed in its `placeholders`. Each entry has
 * the shell string and the same call as `argv`, so a host can swap the binary
 * or run it without a shell. `run_order` says which list runs first.
 */
final readonly class ConsolidationNextStep
{
    public const KIND_CLASSIFY = 'classify_findings';
    public const KIND_SPLIT = 'split_selection';
    public const KIND_AUTHOR_PROPOSAL = 'author_consolidation_result';
    public const KIND_AUTHOR_NOTE = 'author_learning_note';
    public const KIND_NONE = 'none';

    public const RUN_COMMANDS_ONLY = 'commands';
    public const RUN_TEMPLATES_ONLY = 'command_templates';
    public const RUN_TEMPLATES_THEN_COMMANDS = 'command_templates_then_commands';
    public const RUN_COMMANDS_THEN_TEMPLATES = 'commands_then_command_templates';

    public const LEARNING_BINARY = 'vendor/bin/agent-learning';
    public const NOTE_BINARY = 'vendor/bin/agent-learning-note';

    /**
     * @param list<string>                                                                             $findingIds
     * @param array<string, list<string>>                                                              $findingsByClassification classification value (or "unclassified") => Finding IDs
     * @param list<array{command: string, argv: list<string>}>                                         $commands                 executable as printed
     * @param list<array{command: string, argv: list<string>, placeholders: array<string, string>}>    $commandTemplates         need authored input
     */
    private function __construct(
        public string $kind,
        public array $findingIds,
        public array $findingsByClassification,
        public ?string $requiredSkill,
        public array $commands,
        public array $commandTemplates,
        public string $runOrder,
        public string $expectedArtifact,
        public string $instruction,
    ) {
    }

    /**
     * @param list<Finding> $findings
     */
    public static function fromFindings(array $findings, ConsolidationPrepareContext $context): self
    {
        if ($findings === []) {
            return new self(self::KIND_NONE, [], [], null, [], [], self::RUN_COMMANDS_ONLY, 'none', 'No Finding is selected; there is nothing to consolidate.');
        }

        $ids = array_map(static fn (Finding $finding): string => $finding->id, $findings);
        $byClassification = [];
        $byPattern = [];
        foreach ($findings as $finding) {
            $classification = $finding->classification instanceof LearningClassification ? $finding->classification->value : 'unclassified';
            $byClassification[$classification][] = $finding->id;
            $byPattern[self::groupKey($finding)][] = $finding->id;
        }
        ksort($byClassification);
        ksort($byPattern);

        $rootArgs = ['--root', $context->root];
        // Findings were selected under this pattern; commands that re-read them must use it too.
        $patternArgs = $context->taskIdPattern === null ? [] : ['--task-id-pattern', $context->taskIdPattern];

        if (isset($byClassification['unclassified'])) {
            $templates = [];
            foreach ($byClassification['unclassified'] as $id) {
                $templates[] = self::template(
                    [self::LEARNING_BINARY, 'finding-classify', $id, '{LEARNING_DECISION}', ...$rootArgs, ...$patternArgs, '--pattern-key', '{PATTERN_KEY}', '--given', '{GIVEN}', '--when', '{WHEN}', '--then', '{THEN}'],
                    [
                        'LEARNING_DECISION' => 'One of ' . implode(', ', array_map(static fn (LearningClassification $case): string => $case->value, LearningClassification::cases())) . ', decided from the evidence.',
                        'PATTERN_KEY' => 'Stable dot-separated lowercase key. IGNORE takes no pattern key or validation case; drop those options for it.',
                        'GIVEN' => 'Validation case precondition.',
                        'WHEN' => 'Validation case action.',
                        'THEN' => 'Validation case expectation.',
                    ],
                );
            }

            return new self(
                self::KIND_CLASSIFY,
                $ids,
                $byClassification,
                null,
                // The same selection again: once classified, prepare prints the owner's step.
                [self::command(self::prepareArgv($context, $context->selectorArgs, $context->outputPath))],
                $templates,
                self::RUN_TEMPLATES_THEN_COMMANDS,
                'classified_findings',
                'Classify every unclassified Finding from its evidence first (fill in the templates), then run the same prepare again. The classification decides which owner authors the result.',
            );
        }

        if (count($byPattern) > 1) {
            $commands = [];
            foreach ($byPattern as $group => $groupIds) {
                $selector = [];
                foreach ($groupIds as $groupId) {
                    $selector = [...$selector, '--finding', $groupId];
                }
                // A distinct output per group: one shared path would let the second prepare overwrite the first.
                $commands[] = self::command(self::prepareArgv($context, $selector, self::splitOutputPath($context, $group)));
            }

            return new self(
                self::KIND_SPLIT,
                $ids,
                $byClassification,
                null,
                $commands,
                [],
                self::RUN_COMMANDS_ONLY,
                'one_selection_per_classification',
                'The selection mixes classifications or unrelated pattern keys, which need separate results. Run each prepare command; each writes its own prompt and prints its own next step. '
                    . 'Each selects its Findings by ID, so rejected guidance that matched only the original --scope or --task selector is not repeated there.',
            );
        }

        $classification = LearningClassification::from((string) array_key_first($byClassification));
        $import = self::template(
            [self::LEARNING_BINARY, 'proposal-import', ...$rootArgs, ...$patternArgs, '--input', '{RESULT_JSON}'],
            ['RESULT_JSON' => 'Path of the consolidation result JSON you authored from the prompt schema, outside the Learning root.'],
        );
        $reclassify = ' If the evidence does not support ' . $classification->value . ', do not author a different decision here: reclassify with finding-classify and run prepare again.';

        return match ($classification) {
            LearningClassification::UPDATE_SKILL, LearningClassification::CREATE_SKILL => new self(
                self::KIND_AUTHOR_PROPOSAL,
                $ids,
                $byClassification,
                'agent-skill-promotion',
                [],
                [$import],
                self::RUN_TEMPLATES_ONLY,
                'candidate_proposal',
                'Author one result matching the schema with learning_decision ' . $classification->value . ' and target_type skill, then import it.' . $reclassify
                    . ' If the evidence is an objectively detectable rule rather than skill guidance, author a constraint result instead (target_type constraint, no learning_decision; see the schema) and import it with the same command. Generating and activating the rule afterwards belongs to agent-hard-constraint-author.',
            ),
            LearningClassification::ADD_LEARNING_NOTE => new self(
                self::KIND_AUTHOR_NOTE,
                $ids,
                $byClassification,
                'agent-learning-note',
                [self::command([self::NOTE_BINARY, 'prepare', ...$rootArgs, ...$patternArgs, ...array_merge(...array_map(static fn (string $id): array => ['--finding', $id], $ids))])],
                [self::notePublishTemplate($context->root, $context->taskIdPattern)],
                self::RUN_COMMANDS_THEN_TEMPLATES,
                'learning_note',
                'A LearningNote has its own prepare/publish owner. Do not import a consolidation result for it. Run note prepare first, author the candidate from its output, then publish.',
            ),
            LearningClassification::NO_DURABLE_LEARNING, LearningClassification::IGNORE => new self(
                self::KIND_AUTHOR_PROPOSAL,
                $ids,
                $byClassification,
                null,
                [],
                [$import],
                self::RUN_TEMPLATES_ONLY,
                'candidate_proposal',
                'Author one result with action NO_DURABLE_LEARNING and learning_decision ' . $classification->value . ', then import it. A named human acknowledges or rejects the candidate.' . $reclassify,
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
            // An object even when empty, so the JSON type does not depend on the selection.
            'findings_by_classification' => (object) $this->findingsByClassification,
            'required_skill' => $this->requiredSkill,
            'run_order' => $this->runOrder,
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
            $lines[] = 'Authoring skill: `' . $this->requiredSkill . '` (load it if your host installed it; this prompt is sufficient when it is unavailable).';
            $lines[] = '';
        }
        $commands = [];
        if ($this->commands !== []) {
            $commands[] = 'Run as printed:';
            $commands[] = '';
            foreach ($this->commands as $command) {
                $commands[] = '    ' . $command['command'];
            }
            $commands[] = '';
        }
        $templates = [];
        foreach ($this->commandTemplates as $template) {
            $templates[] = 'Fill in, then run (shell-quote each value in this command line; the argv form in --format=json needs no quoting):';
            $templates[] = '';
            $templates[] = '    ' . $template['command'];
            $templates[] = '';
            foreach ($template['placeholders'] as $name => $description) {
                $templates[] = '- `{' . $name . '}`: ' . $description;
            }
            $templates[] = '';
        }
        $lines = $this->runOrder === self::RUN_TEMPLATES_THEN_COMMANDS
            ? [...$lines, ...$templates, ...$commands]
            : [...$lines, ...$commands, ...$templates];
        $lines[] = 'Complete when: ' . match ($this->expectedArtifact) {
            'candidate_proposal' => 'the import prints a candidate Proposal ID. It is not approved or active guidance.',
            'learning_note' => 'publish prints a LearningNote ID. It is precedent, not active guidance.',
            'classified_findings' => 'every selected Finding has a classification and prepare has been run again.',
            'one_selection_per_classification' => 'each group has been prepared on its own.',
            default => 'nothing is selected.',
        };

        return implode("\n", $lines);
    }

    /**
     * The `agent-learning-note publish` call, shared by this step and the note owner's own prepare output.
     *
     * @return array{command: string, argv: list<string>, placeholders: array<string, string>}
     */
    public static function notePublishTemplate(string $root, ?string $taskIdPattern, ?string $projectRoot = null): array
    {
        $argv = [self::NOTE_BINARY, 'publish', '--root', $root];
        if ($taskIdPattern !== null) {
            $argv = [...$argv, '--task-id-pattern', $taskIdPattern];
        }
        if ($projectRoot !== null) {
            $argv = [...$argv, '--project-root', $projectRoot];
        }

        return self::template(
            [...$argv, '--input', '{CANDIDATE_JSON}'],
            ['CANDIDATE_JSON' => 'Path of the LearningNote candidate JSON you authored from the candidate_contract in the agent-learning-note prepare output, outside the Learning-private notes/ directory.'],
        );
    }

    /**
     * @param list<string> $selectorArgs
     *
     * @return list<string>
     */
    private static function prepareArgv(ConsolidationPrepareContext $context, array $selectorArgs, ?string $output): array
    {
        $argv = [self::LEARNING_BINARY, 'prepare', '--root', $context->root];
        if ($context->taskIdPattern !== null) {
            $argv = [...$argv, '--task-id-pattern', $context->taskIdPattern];
        }
        foreach ($context->guidancePaths as $guidancePath) {
            $argv = [...$argv, '--guidance', $guidancePath];
        }
        if ($output !== null) {
            $argv = [...$argv, '--output', $output];
        }

        return [...$argv, ...$selectorArgs];
    }

    /**
     * @param list<string> $argv
     *
     * @return array{command: string, argv: list<string>}
     */
    private static function command(array $argv): array
    {
        return ['command' => self::shellLine($argv), 'argv' => $argv];
    }

    /**
     * @param list<string>          $argv
     * @param array<string, string> $placeholders
     *
     * @return array{command: string, argv: list<string>, placeholders: array<string, string>}
     */
    private static function template(array $argv, array $placeholders): array
    {
        return ['command' => self::shellLine($argv), 'argv' => $argv, 'placeholders' => $placeholders];
    }

    /**
     * Placeholders stay bare so they can be replaced by a shell-quoted value.
     *
     * @param list<string> $argv
     */
    private static function shellLine(array $argv): string
    {
        return implode(' ', array_map(
            static fn (string $argument): string => preg_match('/^(?:\{[A-Z_]+\}|[A-Za-z0-9_.\/:=-]+)$/', $argument) === 1 ? $argument : escapeshellarg($argument),
            $argv,
        ));
    }

    private static function groupKey(Finding $finding): string
    {
        $classification = $finding->classification instanceof LearningClassification ? $finding->classification->value : 'unclassified';

        return $finding->patternKey === null ? $classification : $classification . '.' . $finding->patternKey;
    }

    private static function splitOutputPath(ConsolidationPrepareContext $context, string $group): string
    {
        $base = $context->outputPath ?? rtrim($context->root, '/') . '/consolidation-input.md';
        $info = pathinfo($base);
        $directory = !isset($info['dirname']) || $info['dirname'] === '.' ? '' : $info['dirname'] . '/';
        $extension = isset($info['extension']) ? '.' . $info['extension'] : '';

        return $directory . $info['filename'] . '.' . strtolower($group) . $extension;
    }
}
