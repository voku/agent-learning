<?php

declare(strict_types=1);

namespace voku\AgentLearning\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLearning\ConstraintManifestActivator;
use voku\AgentLearning\ConstraintNextStep;
use voku\AgentLearning\LearningRepositoryValidator;
use voku\AgentLearning\ProposalStatus;
use voku\AgentLearning\ProposalTransitionManager;
use voku\AgentLearning\ProposalValidator;

/**
 * `constraint-export` must hand over how to continue: the next owner command,
 * its preconditions, the authoring skill and the completion artifact. The
 * preconditions are pinned to the checks that enforce them
 * (voku/agent-learning#235).
 */
final class ConstraintHandoffTest extends TestCase
{
    private string $project;

    private string $root;

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/constraint-handoff-' . bin2hex(random_bytes(8));
        $this->root = $this->project . '/.agent-loop/learning';
        mkdir($this->root . '/findings/validated', 0777, true);
        mkdir($this->root . '/history', 0777, true);
        mkdir($this->project . '/infra/PHPStan', 0777, true);
        file_put_contents($this->project . '/infra/PHPStan/ProjectTranslationParametersRule.php', "<?php\n");
        file_put_contents($this->project . '/infra/phpstan_bootstrap.php', "<?php\n");
        foreach (['finding.2026-12-04.001', 'finding.2026-12-04.002'] as $id) {
            file_put_contents($this->root . '/findings/validated/' . $id . '.json', json_encode($this->findingRecord($id), JSON_THROW_ON_ERROR));
        }
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->project);
    }

    public function testCandidateExportNamesTheLoopItsPreconditionsSkillAndManifest(): void
    {
        $this->writeProposal('candidate');
        $package = $this->root . '/constraint-generation/proposal.2026-12-04.001';

        // Without the rule file the package is in generate mode; with it, in adopt_existing mode.
        $rule = $this->project . '/infra/PHPStan/ProjectTranslationParametersRule.php';
        rename($rule, $rule . '.bak');
        [$exitCode, $generateOutput] = $this->cli(['constraint-export', '--root', $this->root, '--proposal', 'proposal.2026-12-04.001', '--output-dir', $package . '-generate']);
        self::assertSame(0, $exitCode, $generateOutput);
        rename($rule . '.bak', $rule);
        $generationPrompt = (string) file_get_contents($package . '-generate/generation-prompt.md');
        self::assertStringContainsString('# Constraint Generation Prompt', $generationPrompt);

        [$exitCode, $output] = $this->cli(['constraint-export', '--root', $this->root, '--proposal', 'proposal.2026-12-04.001']);
        self::assertSame(0, $exitCode, $output);
        $prompt = (string) file_get_contents($package . '/generation-prompt.md');
        self::assertStringContainsString('# Constraint Adoption Prompt', $prompt);

        foreach ([$generateOutput, $generationPrompt, $output, $prompt] as $text) {
            self::assertStringContainsString('## Next step', $text);
            self::assertStringContainsString('agent-learning constraint-loop', $text);
            self::assertStringContainsString('--approve-candidate', $text);
            self::assertStringContainsString('proposal-approve proposal.2026-12-04.001 --by <name>', $text);
            self::assertStringContainsString('`' . ConstraintNextStep::REQUIRED_SKILL . '`', $text);
            self::assertStringContainsString('Activated constraint manifest', $text);
            self::assertStringContainsString('constraint.project.translation.parameters.json', $text);
            foreach ([...ProposalTransitionManager::CONSTRAINT_VALIDATION_ARRAY_FIELDS, ...ProposalTransitionManager::CONSTRAINT_VALIDATION_STRING_FIELDS, ProposalTransitionManager::CONSTRAINT_VALIDATION_RESULT_FIELD] as $field) {
                self::assertStringContainsString('`' . $field . '`', $text);
            }
        }
        self::assertStringNotContainsString('use the existing constraint activation path', $prompt);
    }

    /**
     * The printed loop fails on a candidate exactly as the precondition says,
     * and runs as printed once a named human approved the Proposal.
     */
    public function testPrintedLoopRunsOnceTheStatedPreconditionsHold(): void
    {
        $this->writeProposal('candidate');
        $step = $this->step();
        self::assertSame(ConstraintNextStep::KIND_RUN_LOOP, $step['kind']);
        self::assertSame([], $step['commands']);
        $template = $step['command_templates'][0];
        self::assertSame(['ACTOR', 'COMMIT', 'VALIDATION_JSON'], array_keys($template['placeholders']));
        self::assertNotContains('--approve-candidate', $template['argv'], 'The handoff must not approve on the human\'s behalf.');

        $report = $this->project . '/validation.json';
        file_put_contents($report, json_encode($this->validationRecord(), JSON_THROW_ON_ERROR));
        $argv = $this->fill($template['argv'], ['{ACTOR}' => 'lars', '{COMMIT}' => 'working-tree', '{VALIDATION_JSON}' => $report]);

        [$exitCode, $output] = $this->runPrinted($argv);
        self::assertNotSame(0, $exitCode);
        self::assertStringContainsString('requires an approved/applied proposal or --approve-candidate', $output);

        [$exitCode, $output] = $this->cli(['proposal-approve', 'proposal.2026-12-04.001', '--root', $this->root, '--by', 'lars']);
        self::assertSame(0, $exitCode, $output);
        $approved = $this->step();
        self::assertStringContainsString('is approved', $approved['preconditions'][0]);

        [$exitCode, $output] = $this->runPrinted($this->fill($approved['command_templates'][0]['argv'], ['{ACTOR}' => 'lars', '{COMMIT}' => 'working-tree', '{VALIDATION_JSON}' => $report]));
        self::assertSame(0, $exitCode, $output);
        self::assertStringContainsString('Activated constraint manifest: ' . $approved['manifest_path'], $output);
        $manifest = json_decode((string) file_get_contents($approved['manifest_path']), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('active', $manifest['status']);
    }

    /** Every report field the precondition names is one apply rejects when missing. */
    public function testValidationReportPreconditionIsPinnedToTheApplyCheck(): void
    {
        $fields = [...ProposalTransitionManager::CONSTRAINT_VALIDATION_ARRAY_FIELDS, ...ProposalTransitionManager::CONSTRAINT_VALIDATION_STRING_FIELDS, ProposalTransitionManager::CONSTRAINT_VALIDATION_RESULT_FIELD];
        $record = $this->validationRecord();
        $keys = array_keys($record);
        sort($keys);
        $expected = $fields;
        sort($expected);
        self::assertSame($expected, $keys);

        foreach ($fields as $field) {
            $this->removeDirectory($this->root . '/proposals');
            $this->writeProposal('approved');
            $report = $this->project . '/validation-without-' . $field . '.json';
            $partial = $record;
            unset($partial[$field]);
            file_put_contents($report, json_encode($partial, JSON_THROW_ON_ERROR));
            $template = $this->step()['command_templates'][0];

            [$exitCode, $output] = $this->runPrinted($this->fill($template['argv'], ['{ACTOR}' => 'lars', '{COMMIT}' => 'working-tree', '{VALIDATION_JSON}' => $report]));
            self::assertNotSame(0, $exitCode, $field . ' is named as required but apply accepted a report without it');
            self::assertStringContainsString($field, $output);
            self::assertStringContainsString('`' . $field . '`', $template['placeholders']['VALIDATION_JSON']);
        }
    }

    public function testAppliedProposalRoutesToActivateWhichRunsAsPrinted(): void
    {
        $this->writeProposal('applied');
        $step = $this->step();

        self::assertSame(ConstraintNextStep::KIND_ACTIVATE, $step['kind']);
        self::assertSame([], $step['command_templates']);
        self::assertSame('constraint-activate', $step['commands'][0]['argv'][1]);
        [$exitCode, $output] = $this->runPrinted($step['commands'][0]['argv']);
        self::assertSame(0, $exitCode, $output);
        self::assertFileExists($step['manifest_path']);
    }

    public function testRejectedProposalHasNoConstraintStep(): void
    {
        $this->writeProposal('rejected');
        $step = $this->step();

        self::assertSame(ConstraintNextStep::KIND_NONE, $step['kind']);
        self::assertNull($step['required_skill']);
        self::assertSame([], $step['commands']);
        self::assertSame([], $step['command_templates']);
        self::assertNotContains(ProposalStatus::REJECTED, ConstraintManifestActivator::ACTIVATABLE_STATUSES);
    }

    /**
     * @return array{kind: string, required_skill: ?string, preconditions: list<string>, commands: list<array{command: string, argv: list<string>}>, command_templates: list<array{command: string, argv: list<string>, placeholders: array<string, string>}>, manifest_path: string}
     */
    private function step(): array
    {
        $path = (string) (glob($this->root . '/proposals/*/proposal.2026-12-04.001.json') ?: [''])[0];
        $proposal = (new ProposalValidator())->validateFile($path, (new LearningRepositoryValidator())->validateFindings($this->root));
        /** @var array{kind: string, required_skill: ?string, preconditions: list<string>, commands: list<array{command: string, argv: list<string>}>, command_templates: list<array{command: string, argv: list<string>, placeholders: array<string, string>}>, manifest_path: string} $step */
        $step = json_decode(json_encode(ConstraintNextStep::fromProposal($proposal, $this->root, $this->root . '/constraint-generation/' . $proposal->id)->toArray(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        return $step;
    }

    /**
     * @param list<string>          $argv
     * @param array<string, string> $values
     *
     * @return list<string>
     */
    private function fill(array $argv, array $values): array
    {
        return array_map(static fn (string $argument): string => $values[$argument] ?? $argument, $argv);
    }

    /**
     * Runs a handed-over argv with the package binary in place of vendor/bin.
     *
     * @param list<string> $argv
     *
     * @return array{int, string}
     */
    private function runPrinted(array $argv): array
    {
        self::assertSame('vendor/bin/agent-learning', $argv[0]);

        return $this->cli(array_slice($argv, 1));
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string}
     */
    private function cli(array $arguments): array
    {
        $command = implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, dirname(__DIR__) . '/bin/agent-learning', ...$arguments])) . ' 2>&1';
        exec($command, $output, $exitCode);

        return [$exitCode, implode("\n", $output)];
    }

    private function writeProposal(string $status): void
    {
        $record = [
            'id' => 'proposal.2026-12-04.001',
            'created_at' => '2026-12-04T10:00:00+00:00',
            'action' => 'ADD',
            'target_type' => 'constraint',
            'source_findings' => ['finding.2026-12-04.001', 'finding.2026-12-04.002'],
            'reason' => 'Repeated translation parameter defects should become an executable static rule.',
            'constraint' => [
                'rule_id' => 'project.translation.parameters',
                'engine' => 'phpstan',
                'rule_class_name' => 'ProjectTranslationParametersRule',
                'target_rule_path' => 'infra/PHPStan/ProjectTranslationParametersRule.php',
                'registration_files' => ['infra/phpstan_bootstrap.php'],
                'scope' => ['src/'],
                'violation' => 'Translation placeholders and supplied parameter keys differ.',
                'allowed_boundaries' => [],
                'detectability' => 'static',
                'false_positive_risk' => 'low',
                'validation_commands' => ['vendor/bin/phpstan analyse'],
                'example_rule_paths' => ['infra/PHPStan/ProjectTranslationParametersRule.php'],
            ],
            'status' => $status,
            'proposed_by' => 'agent',
            'approved_by' => $status === 'candidate' || $status === 'rejected' ? null : 'lars',
            'approved_at' => $status === 'candidate' || $status === 'rejected' ? null : '2026-12-04T11:00:00+00:00',
        ];
        if ($status === 'applied') {
            $record += ['applied_by' => 'lars', 'applied_at' => '2026-12-04T12:00:00+00:00', 'commit' => 'working-tree', 'applied_validation' => $this->validationRecord()];
        }
        if ($status === 'rejected') {
            $record += ['rejected_by' => 'lars', 'rejected_at' => '2026-12-04T11:00:00+00:00', 'rejection_reason' => 'Not objectively detectable.'];
        }
        mkdir($this->root . '/proposals/' . $status, 0777, true);
        file_put_contents($this->root . '/proposals/' . $status . '/proposal.2026-12-04.001.json', json_encode($record, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function validationRecord(): array
    {
        return [
            'generated_files' => ['infra/PHPStan/ProjectTranslationParametersRule.php'],
            'registration_file' => 'infra/phpstan_bootstrap.php',
            'commit' => 'working-tree',
            'tests' => ['vendor/bin/phpstan analyse'],
            'validation_result' => ['phpstan' => 'passed'],
            'content_hashes' => ['infra/PHPStan/ProjectTranslationParametersRule.php' => 'hash'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function findingRecord(string $id): array
    {
        return [
            'id' => $id,
            'task_id' => 'PROJECT-235',
            'session' => 'session_PROJECT-235',
            'created_at' => '2026-12-04T09:00:00+00:00',
            'created_by' => 'agent',
            'scope' => ['src/'],
            'observation' => 'Translation parameter mismatch was found in review.',
            'evidence' => [['type' => 'manual_verification', 'summary' => 'Validated that a static rule detects the mismatch.']],
            'hypothesis' => 'A static PHPStan rule can detect the recurring mismatch.',
            'validated_conclusion' => 'Translation parameters can be checked statically.',
            'confidence' => 'high',
            'validation_status' => 'validated',
            'status' => 'validated',
            'sensitivity' => 'public',
        ];
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $file) {
            $path = $dir . '/' . $file;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }
}
