<?php

declare(strict_types=1);

namespace voku\AgentLearning;

/**
 * The valid continuation after `constraint-export`, derived from the Proposal's
 * current state.
 *
 * The export writes a generation package, not an active constraint. This
 * projection names the owner command, its preconditions, the authoring skill
 * and the completion artifact. The preconditions come from the checks
 * ConstraintLoopRunner, ConstraintManifestActivator and the apply transition
 * enforce. It decides nothing: approval stays with a named human.
 */
final readonly class ConstraintNextStep
{
    public const KIND_RUN_LOOP = 'run_constraint_loop';
    public const KIND_ACTIVATE = 'activate_constraint';
    public const KIND_NONE = 'none';

    public const REQUIRED_SKILL = 'agent-hard-constraint-author';

    /**
     * @param list<array{command: string, argv: list<string>}>                                      $commands         executable as printed
     * @param list<array{command: string, argv: list<string>, placeholders: array<string, string>}> $commandTemplates need authored input
     * @param list<string>                                                                          $preconditions
     */
    private function __construct(
        public string $kind,
        public string $proposalId,
        public string $proposalStatus,
        public array $commands,
        public array $commandTemplates,
        public array $preconditions,
        public ?string $manifestPath,
        public string $instruction,
    ) {
    }

    public static function fromProposal(
        Proposal $proposal,
        string $root,
        string $outputDir,
        ?string $taskIdPattern = null,
        ?string $projectRoot = null,
    ): self {
        $constraint = $proposal->constraint;
        if (!$constraint instanceof ConstraintSpecification) {
            throw new ValidationException($root, null, $proposal->id, 'constraint next step requires a constraint proposal');
        }

        $status = $proposal->status->value;
        $loopAccepts = [ProposalStatus::CANDIDATE, ...ConstraintManifestActivator::ACTIVATABLE_STATUSES];
        if (!in_array($proposal->status, $loopAccepts, true)) {
            return new self(
                self::KIND_NONE,
                $proposal->id,
                $status,
                [],
                [],
                [],
                null,
                'Proposal ' . $proposal->id . ' is ' . $status . '. Only an approved or applied constraint Proposal can be activated; there is no constraint step.',
            );
        }

        $common = ['--root', $root];
        if ($taskIdPattern !== null) {
            $common = [...$common, '--task-id-pattern', $taskIdPattern];
        }
        if ($projectRoot !== null) {
            $common = [...$common, '--project-root', $projectRoot];
        }
        $common = [...$common, '--proposal', $proposal->id];

        $files = 'The target rule file `' . $constraint->targetRulePath . '` and every registration file ('
            . implode(', ', array_map(static fn (string $file): string => '`' . $file . '`', $constraint->registrationFiles))
            . ') exist in the project.';
        $manifestPath = ConstraintManifestActivator::defaultManifestPath($root, $constraint->ruleId);
        $manifest = 'No manifest exists at `' . $manifestPath . '` yet; pass --overwrite only to replace a reviewed one.';

        if ($proposal->status === ProposalStatus::APPLIED) {
            return new self(
                self::KIND_ACTIVATE,
                $proposal->id,
                $status,
                [ConsolidationNextStep::command([ConsolidationNextStep::LEARNING_BINARY, 'constraint-activate', ...$common])],
                [],
                ['Proposal ' . $proposal->id . ' is applied; its validation report is already recorded.', $files, $manifest],
                $manifestPath,
                'Implement or adopt the enforcement as the generation prompt describes, then write the active manifest.',
            );
        }

        $approval = $proposal->status === ProposalStatus::CANDIDATE
            ? 'Proposal ' . $proposal->id . ' is a candidate. constraint-loop refuses it until it is approved: a named human runs `proposal-approve ' . $proposal->id . ' --by <name>`, or passes --approve-candidate to constraint-loop with their own name in --by. An agent never picks the approver.'
            : 'Proposal ' . $proposal->id . ' is approved.';

        return new self(
            self::KIND_RUN_LOOP,
            $proposal->id,
            $status,
            [],
            [ConsolidationNextStep::template(
                [ConsolidationNextStep::LEARNING_BINARY, 'constraint-loop', ...$common, '--output-dir', $outputDir, '--by', '{ACTOR}', '--commit', '{COMMIT}', '--validation', '{VALIDATION_JSON}'],
                [
                    'ACTOR' => 'Name recorded as applying the change. With --approve-candidate it is also the approver, so it must be the approving human.',
                    'COMMIT' => 'Commit (or working-tree) that contains the enforcement, registration and fixtures.',
                    'VALIDATION_JSON' => 'Path of the validation report JSON. ' . self::validationReportRule(),
                ],
            )],
            [$approval, '--validation names a JSON report. ' . self::validationReportRule(), $files, $manifest],
            $manifestPath,
            'Implement or adopt the enforcement as the generation prompt describes, validate it, record the report, then run constraint-loop. It applies the approved Proposal and writes the active manifest.',
        );
    }

    /**
     * The fields the apply transition requires in a constraint validation report.
     */
    public static function validationReportRule(): string
    {
        $quote = static fn (array $fields): string => implode(', ', array_map(static fn (string $field): string => '`' . $field . '`', $fields));

        return 'It needs non-empty arrays ' . $quote(ProposalTransitionManager::CONSTRAINT_VALIDATION_ARRAY_FIELDS)
            . ', non-empty strings ' . $quote(ProposalTransitionManager::CONSTRAINT_VALIDATION_STRING_FIELDS)
            . ', and a non-empty object `' . ProposalTransitionManager::CONSTRAINT_VALIDATION_RESULT_FIELD . '`.';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'proposal_id' => $this->proposalId,
            'proposal_status' => $this->proposalStatus,
            'required_skill' => $this->kind === self::KIND_NONE ? null : self::REQUIRED_SKILL,
            'preconditions' => $this->preconditions,
            'commands' => $this->commands,
            'command_templates' => $this->commandTemplates,
            'expected_artifact' => $this->kind === self::KIND_NONE ? 'none' : 'active_constraint_manifest',
            'manifest_path' => $this->manifestPath,
            'instruction' => $this->instruction,
        ];
    }

    public function render(): string
    {
        $lines = ['## Next step', '', $this->instruction, ''];
        if ($this->kind === self::KIND_NONE) {
            return implode("\n", $lines);
        }
        $lines[] = 'Authoring skill: `' . self::REQUIRED_SKILL . '` (load it if your host installed it).';
        $lines[] = '';
        $lines[] = 'Preconditions:';
        $lines[] = '';
        foreach ($this->preconditions as $precondition) {
            $lines[] = '- ' . $precondition;
        }
        $lines[] = '';
        foreach ($this->commands as $command) {
            $lines[] = 'Run as printed:';
            $lines[] = '';
            $lines[] = '    ' . $command['command'];
            $lines[] = '';
        }
        foreach ($this->commandTemplates as $template) {
            $lines[] = 'Fill in, then run (shell-quote each value):';
            $lines[] = '';
            $lines[] = '    ' . $template['command'];
            $lines[] = '';
            foreach ($template['placeholders'] as $name => $description) {
                $lines[] = '- `{' . $name . '}`: ' . $description;
            }
            $lines[] = '';
        }
        $lines[] = 'Complete when: the command prints `Activated constraint manifest: <path>` and that manifest has status `active` (default `' . $this->manifestPath . '`).';

        return implode("\n", $lines) . "\n";
    }
}
