<?php

declare(strict_types=1);

namespace voku\AgentLearning\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLearning\Action;
use voku\AgentLearning\ConsolidationResultContract;
use voku\AgentLearning\ConstraintEngine;
use voku\AgentLearning\Detectability;
use voku\AgentLearning\FalsePositiveRisk;
use voku\AgentLearning\FindingValidator;
use voku\AgentLearning\GuidanceType;
use voku\AgentLearning\LearningClassification;
use voku\AgentLearning\ProposalImporter;
use voku\AgentLearning\ValidationException;

/**
 * `prepare` must hand over everything needed to continue: the result contract,
 * the guidance context it actually used, and the classification-specific next
 * step. Regression for an agent that had to reconstruct the result format from
 * old Proposal files and the validator source (voku/agent-learning#233).
 *
 * The CLI tests are black-box: they run `prepare`, then only what it printed or
 * rendered, from a consumer-shaped working directory (`vendor/bin/...`).
 */
final class ConsolidationHandoffTest extends TestCase
{
    private string $project;

    private string $root;

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/agent-learning-handoff-' . bin2hex(random_bytes(8));
        $this->root = $this->project . '/.agent-loop/learning';
        self::assertTrue(mkdir($this->root . '/findings', 0777, true));
        self::assertTrue(mkdir($this->project . '/vendor/bin', 0777, true));
        foreach (['agent-learning', 'agent-learning-note'] as $binary) {
            self::assertTrue(symlink(dirname(__DIR__) . '/bin/' . $binary, $this->project . '/vendor/bin/' . $binary));
        }
    }

    public function testRenderedContractNamesEveryValueAndKeyTheOwnersAccept(): void
    {
        $rendered = ConsolidationResultContract::render();

        foreach ([...Action::cases(), ...LearningClassification::cases(), ...GuidanceType::cases(), ...ConstraintEngine::cases(), ...Detectability::cases(), ...FalsePositiveRisk::cases()] as $case) {
            self::assertStringContainsString('`' . $case->value . '`', $rendered);
        }
        foreach ([...ConsolidationResultContract::DURABLE_KEYS, ...ConsolidationResultContract::NO_DURABLE_KEYS, ...ConsolidationResultContract::FORBIDDEN_KEYS, ...ConsolidationResultContract::CONSTRAINT_KEYS] as $key) {
            self::assertStringContainsString('`' . $key . '`', $rendered);
        }
        foreach (ConsolidationResultContract::conditionalRules() as $rule) {
            self::assertStringContainsString($rule, $rendered);
        }
    }

    /**
     * Each rendered conditional rule is pinned to the owner rejection it
     * describes, through the real import path. A rule added to the prompt
     * without a case here fails this test.
     */
    public function testEveryRenderedConditionalRuleMatchesAnOwnerRejection(): void
    {
        $skill = $this->createFinding('finding.2026-12-03.d00001', LearningClassification::UPDATE_SKILL);
        $create = $this->createFinding('finding.2026-12-03.d00002', LearningClassification::CREATE_SKILL);
        $ignore = $this->createFinding('finding.2026-12-03.d00003', LearningClassification::IGNORE);
        $updateExample = $this->exampleFor([$skill]);
        $createExample = $this->exampleFor([$create]);
        $ignoreExample = $this->exampleFor([$ignore]);
        $constraint = $this->constraintResult([$skill]);
        $validationCase = ['given' => 'g', 'when' => 'w', 'then' => 't'];

        $cases = [
            'decision_needs_pattern' => [[array_diff_key($updateExample, ['pattern_key' => true]), 'learning_decision requires pattern_key']],
            'no_durable_decisions' => [[['learning_decision' => 'UPDATE_SKILL', 'pattern_key' => 'a.b', 'validation_case' => $validationCase] + $ignoreExample, 'NO_DURABLE_LEARNING allows only']],
            'ignore_needs_no_durable' => [[['learning_decision' => 'IGNORE'] + array_diff_key($updateExample, ['pattern_key' => true, 'validation_case' => true]), 'IGNORE learning_decision requires NO_DURABLE_LEARNING action']],
            'durable_target' => [[array_diff_key($updateExample, ['target' => true]), 'missing or empty target']],
            'durable_wording' => [
                [['old' => 5] + $updateExample, 'old content must be a string'],
                [['new' => null] + $updateExample, 'ADD proposal requires new wording'],
                [['action' => 'DELETE', 'old' => null] + $updateExample, 'DELETE proposal requires old wording'],
                [['action' => 'REPLACE', 'old' => null] + $updateExample, 'REPLACE proposal requires old and new wording'],
            ],
            'durable_boundary' => [
                [['boundary' => null] + $updateExample, 'durable proposal requires known boundary'],
                [['validation' => []] + $updateExample, 'durable proposal requires validation list'],
            ],
            'update_skill_target' => [[['target_type' => 'memory'] + $updateExample, 'UPDATE_SKILL requires target_type=skill']],
            'create_skill' => [[['overlap_check' => ['inspected' => ['x'], 'max_overlap_percent' => 60, 'decision' => 'd']] + $createExample, 'max_overlap_percent <= 50']],
            'constraint_object' => [
                [['constraint' => ['engine' => 'eslint'] + $constraint['constraint']] + $constraint, 'unsupported constraint engine: eslint'],
                [array_diff_key($constraint, ['constraint' => true]), 'constraint target_type requires constraint object'],
                [['constraint' => $constraint['constraint']] + $updateExample, 'constraint specification requires target_type=constraint'],
            ],
            'constraint_promotion' => [[array_diff_key($constraint, ['critical_incident' => true, 'critical_incident_justification' => true]), 'requires several source findings or critical incident justification']],
            'no_placeholders' => [[ConsolidationResultContract::exampleFor([$this->finding($skill)]) ?? [], 'unfilled example placeholder in consolidation result field: reason']],
            'scope_justification' => [[['scope' => ['elsewhere/'], 'reason' => 'too short'] + $updateExample, 'broadened scope requires justification']],
        ];

        self::assertSame(array_keys(ConsolidationResultContract::conditionalRules()), array_keys($cases));
        foreach ($cases as $rule => $ruleCases) {
            foreach ($ruleCases as [$result, $expectedMessage]) {
                try {
                    $this->import($result);
                    self::fail('rule ' . $rule . ' was not enforced: ' . $expectedMessage);
                } catch (ValidationException $exception) {
                    self::assertStringContainsString($expectedMessage, $exception->getMessage(), 'rule ' . $rule);
                }
            }
        }
    }

    public function testEveryRouteExampleImportsAsCandidate(): void
    {
        $update = $this->createFinding('finding.2026-12-03.e00001', LearningClassification::UPDATE_SKILL);
        $create = $this->createFinding('finding.2026-12-03.e00002', LearningClassification::CREATE_SKILL);
        $ignore = $this->createFinding('finding.2026-12-03.e00003', LearningClassification::IGNORE);
        $none = $this->createFinding('finding.2026-12-03.e00004', LearningClassification::NO_DURABLE_LEARNING);

        foreach ([$update, $create, $ignore, $none] as $id) {
            // The rendered skill examples keep `old: null`, which the prose allows for ADD.
            self::assertStringStartsWith('proposal.', $this->import($this->exampleFor([$id])));
        }
        self::assertStringStartsWith('proposal.', $this->import($this->constraintResult([$update])));
        self::assertNull(ConsolidationResultContract::exampleFor([]));
    }

    /**
     * The path the reported agent took, using only prepare's output: the
     * example from the rendered prompt and the printed import template.
     */
    public function testSkillHandoffCompletesFromPrepareOutputAlone(): void
    {
        $id = $this->createFinding('finding.2026-12-03.b00001', LearningClassification::UPDATE_SKILL);

        $prepared = $this->prepareJson(['--finding', $id]);
        $next = $prepared['next_action'];

        self::assertSame(['status' => 'not_supplied', 'paths' => [], 'record_count' => 0], $prepared['guidance_context']);
        self::assertSame('author_consolidation_result', $next['kind']);
        self::assertSame('agent-skill-promotion', $next['required_skill']);
        self::assertSame([], $next['commands']);
        self::assertTrue($next['approval_required_for_activation']);
        self::assertStringNotContainsString('or constraint', $next['instruction']);

        $prompt = (string) file_get_contents($prepared['input_path']);
        self::assertStringContainsString('## Guidance context', $prompt);
        self::assertStringContainsString('Neither is evidence of missing overlap', $prompt);
        self::assertStringContainsString('`agent-skill-promotion`', $prompt);

        $output = $this->authorFromPromptAndRun($prompt, $next['command_templates'][0]);
        self::assertStringContainsString('Imported proposal: proposal.', $output);
    }

    public function testIgnoreHandoffImportsANoDurableCandidate(): void
    {
        $id = $this->createFinding('finding.2026-12-03.b00002', LearningClassification::IGNORE);

        $prepared = $this->prepareJson(['--finding', $id]);
        $prompt = (string) file_get_contents($prepared['input_path']);

        self::assertNull($prepared['next_action']['required_skill']);
        $output = $this->authorFromPromptAndRun($prompt, $prepared['next_action']['command_templates'][0]);
        self::assertStringContainsString('Imported proposal: proposal.', $output);
        $candidates = glob($this->root . '/proposals/candidate/*.json') ?: [];
        self::assertCount(1, $candidates);
        self::assertStringContainsString('"action": "NO_DURABLE_LEARNING"', (string) file_get_contents($candidates[0]));
    }

    public function testClassifyHandoffRunsAndReprepares(): void
    {
        $id = $this->createFinding('finding.2026-12-03.b00003');

        $next = $this->prepareJson(['--finding', $id])['next_action'];
        self::assertSame('classify_findings', $next['kind']);

        $filled = strtr($next['command_templates'][0]['command'], [
            '{LEARNING_DECISION}' => 'UPDATE_SKILL',
            '{PATTERN_KEY}' => 'testing.schema.single_ddl_source',
            '{GIVEN}' => escapeshellarg('A test shadows a real table.'),
            '{WHEN}' => escapeshellarg('The test creates its table.'),
            '{THEN}' => escapeshellarg('The DDL comes from the real schema.'),
        ]);
        $this->assertNoPlaceholder($filled);
        [$exitCode, $output] = $this->shell($filled);
        self::assertSame(0, $exitCode, $output);

        self::assertSame('command_templates_then_commands', $next['run_order']);
        $this->assertNoPlaceholder($next['commands'][0]['command']);
        self::assertContains('--finding', $next['commands'][0]['argv']);
        [$exitCode, $output] = $this->shell($next['commands'][0]['command'] . ' --format json');
        self::assertSame(0, $exitCode, $output);
        self::assertStringContainsString('"kind": "author_consolidation_result"', $output);
    }

    public function testThePromptShowsTheRecordedOutcomesOfTheSuppliedGuidance(): void
    {
        $finding = $this->createFinding('finding.2026-12-03.b00006', LearningClassification::ADD_LEARNING_NOTE, 'PROJ#1', '/^PROJ#[0-9]+$/');
        file_put_contents($this->root . '/guidance.md', "---\nid: skill.unit-testing\ntype: skill\nscope: src/\n---\nUse one DDL source.\n");
        if (!is_dir($this->root . '/history')) {
            mkdir($this->root . '/history');
        }
        $lines = '';
        foreach (['skill.unit-testing' => 'guidance-outcome.2026-12-03.001', 'skill.other' => 'guidance-outcome.2026-12-03.002'] as $guidance => $id) {
            $lines .= json_encode([
                'schema_version' => '1.0', 'id' => $id, 'compilation_id' => 'compilation.PROJ-1.001', 'task_id' => 'PROJ#1',
                'guidance_id' => $guidance, 'outcome' => 'harmful', 'applied' => true, 'comment' => 'It named the wrong schema.',
                'commit' => 'abc', 'recorded_by' => 'lars', 'recorded_at' => '2026-12-03T12:00:00+00:00',
            ], JSON_THROW_ON_ERROR) . "\n";
        }
        file_put_contents($this->root . '/history/outcomes.jsonl', $lines);

        $this->prepareJson(['--finding', $finding, '--task-id-pattern', '/^PROJ#[0-9]+$/', '--guidance', 'guidance.md', '--output', $this->project . '/input.md']);

        $prompt = (string) file_get_contents($this->project . '/input.md');
        self::assertStringContainsString('guidance-outcome.2026-12-03.001', $prompt);
        self::assertStringNotContainsString('guidance-outcome.2026-12-03.002', $prompt);
    }

    /**
     * A split must keep the selection context: the custom task-ID pattern the
     * Findings need and the supplied guidance. Each printed command runs as is
     * and writes its own prompt.
     */
    public function testSplitCommandsRunAndKeepSelectionContext(): void
    {
        $pattern = '/^PROJ#[0-9]+$/';
        $skill = $this->createFinding('finding.2026-12-03.b00004', LearningClassification::UPDATE_SKILL, 'PROJ#1', $pattern);
        $note = $this->createFinding('finding.2026-12-03.b00005', LearningClassification::ADD_LEARNING_NOTE, 'PROJ#2', $pattern);
        file_put_contents($this->root . '/guidance.md', "---\nid: skill.unit-testing\ntype: skill\nscope: src/\n---\nUse one DDL source.\n");

        $prepared = $this->prepareJson(['--finding', $skill, '--finding', $note, '--task-id-pattern', $pattern, '--guidance', 'guidance.md', '--output', $this->project . '/input.md']);
        $next = $prepared['next_action'];

        self::assertSame(['status' => 'supplied', 'paths' => ['guidance.md'], 'record_count' => 1], $prepared['guidance_context']);
        self::assertSame('split_selection', $next['kind']);
        self::assertSame(['ADD_LEARNING_NOTE' => [$note], 'UPDATE_SKILL' => [$skill]], $next['findings_by_classification']);
        self::assertSame([], $next['command_templates']);
        self::assertCount(2, $next['commands']);

        foreach ($next['commands'] as $command) {
            $this->assertNoPlaceholder($command['command']);
            [$exitCode, $output] = $this->shell($command['command'] . ' --format json');
            self::assertSame(0, $exitCode, $output);
            self::assertStringContainsString('"record_count": 1', $output);
        }
        $notePrompt = $this->project . '/input.add_learning_note.testing.schema.single_ddl_source.md';
        $skillPrompt = $this->project . '/input.update_skill.testing.schema.single_ddl_source.md';
        self::assertFileExists($notePrompt);
        self::assertFileExists($skillPrompt);
        self::assertStringContainsString('agent-learning-note publish', (string) file_get_contents($notePrompt));
        self::assertStringNotContainsString('## Required result schema', (string) file_get_contents($notePrompt));

        // The note group's owner commands carry the pattern too, so they run as printed (#236).
        [$exitCode, $output] = $this->shell($next['commands'][0]['command'] . ' --format json');
        self::assertSame(0, $exitCode, $output);
        /** @var array{next_action: array{commands: list<array{command: string}>, command_templates: list<array{argv: list<string>}>}} $noteStep */
        $noteStep = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertContains('--task-id-pattern', $noteStep['next_action']['command_templates'][0]['argv']);
        [$exitCode, $output] = $this->shell($noteStep['next_action']['commands'][0]['command']);
        self::assertSame(0, $exitCode, $output);
        self::assertStringContainsString('"candidate_contract"', $output);

        // The skill group's import must accept Findings that only match the custom pattern.
        [$exitCode, $output] = $this->shell(end($next['commands'])['command'] . ' --format json');
        self::assertSame(0, $exitCode, $output);
        /** @var array{next_action: array{command_templates: list<array{command: string, argv: list<string>, placeholders: array<string, string>}>}} $skillStep */
        $skillStep = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('--task-id-pattern', $skillStep['next_action']['command_templates'][0]['command']);
        $output = $this->authorFromPromptAndRun((string) file_get_contents($skillPrompt), $skillStep['next_action']['command_templates'][0]);
        self::assertStringContainsString('Imported proposal: proposal.', $output);
    }

    public function testUnrelatedPatternKeysSplitEvenWithOneClassification(): void
    {
        $first = $this->createFinding('finding.2026-12-03.b00007', LearningClassification::UPDATE_SKILL);
        $second = $this->createFinding('finding.2026-12-03.b00008', LearningClassification::UPDATE_SKILL, patternKey: 'deploy.release.marker_order');

        $next = $this->prepareJson(['--finding', $first, '--finding', $second])['next_action'];

        self::assertSame('split_selection', $next['kind']);
        self::assertCount(2, $next['commands']);
        self::assertNull(ConsolidationResultContract::exampleFor([$this->finding($first), $this->finding($second)]));
    }

    public function testEmptySelectionKeepsAnObjectShape(): void
    {
        $json = json_encode(\voku\AgentLearning\ConsolidationNextStep::fromFindings([], new \voku\AgentLearning\ConsolidationPrepareContext('/root'))->toArray(), JSON_THROW_ON_ERROR);

        self::assertStringContainsString('"findings_by_classification":{}', $json);
        self::assertStringContainsString('"kind":"none"', $json);
    }

    public function testLearningNoteHandoffRunsTheNoteOwnerAsPrinted(): void
    {
        $id = $this->createFinding('finding.2026-12-03.b00006', LearningClassification::ADD_LEARNING_NOTE);

        $next = $this->prepareJson(['--finding', $id])['next_action'];

        self::assertSame('author_learning_note', $next['kind']);
        self::assertSame('agent-learning-note', $next['required_skill']);
        self::assertStringNotContainsString('proposal-import', json_encode($next, JSON_THROW_ON_ERROR));
        self::assertSame('commands_then_command_templates', $next['run_order']);
        $this->assertNoPlaceholder($next['commands'][0]['command']);
        [$exitCode, $output] = $this->shell($next['commands'][0]['command']);
        self::assertSame(0, $exitCode, $output);
        self::assertStringContainsString($id, $output);
        self::assertStringContainsString('{CANDIDATE_JSON}', $next['command_templates'][0]['command']);
    }

    /**
     * @param array{command: string, placeholders: array<string, string>} $template
     */
    private function authorFromPromptAndRun(string $prompt, array $template): string
    {
        if (preg_match('/Example for this selection[^\n]*\n\n```json\n(.*?)\n```/s', $prompt, $match) !== 1) {
            self::fail('prompt has no example');
        }
        self::assertSame(['RESULT_JSON'], array_keys($template['placeholders']));
        $resultPath = $this->project . '/result.json';
        $command = str_replace('{RESULT_JSON}', escapeshellarg($resultPath), $template['command']);
        $this->assertNoPlaceholder($command);

        // Importing the example unchanged must fail: it would turn the placeholders into a Proposal.
        file_put_contents($resultPath, $match[1]);
        [$exitCode, $output] = $this->shell($command);
        self::assertNotSame(0, $exitCode, $output);
        self::assertStringContainsString('unfilled example placeholder', $output);

        /** @var array<string, mixed> $example */
        $example = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
        file_put_contents($resultPath, json_encode(self::fill($example), JSON_THROW_ON_ERROR));
        [$exitCode, $output] = $this->shell($command);
        self::assertSame(0, $exitCode, $output);

        return $output;
    }

    private function assertNoPlaceholder(string $command): void
    {
        self::assertDoesNotMatchRegularExpression('/\{[A-Z_]+\}/', $command);
    }

    /**
     * @param list<string> $findingIds
     *
     * @return array<string, mixed>
     */
    private function exampleFor(array $findingIds): array
    {
        $example = ConsolidationResultContract::exampleFor(array_map($this->finding(...), $findingIds));
        self::assertNotNull($example);

        return self::fill($example);
    }

    private function finding(string $id): \voku\AgentLearning\Finding
    {
        return (new FindingValidator(taskIdPattern: '/^.+$/'))->validateFile($this->root . '/findings/validated/' . $id . '.json');
    }

    /**
     * What an author does with the example: replace every marked value.
     *
     * @param array<array-key, mixed> $value
     *
     * @return array<array-key, mixed>
     */
    private static function fill(array $value, string $path = ''): array
    {
        foreach ($value as $key => $item) {
            $itemPath = $path === '' ? (string) $key : $path . '.' . $key;
            if (is_array($item)) {
                $value[$key] = self::fill($item, $itemPath);
            } elseif (is_string($item) && str_contains($item, ConsolidationResultContract::PLACEHOLDER_MARKER)) {
                $value[$key] = 'Authored ' . $itemPath . ' for the drifted DDL case.';
            }
        }

        return $value;
    }

    /**
     * @param list<string> $findingIds
     *
     * @return array<string, mixed>
     */
    private function constraintResult(array $findingIds): array
    {
        return [
            'action' => 'ADD',
            'source_findings' => $findingIds,
            'reason' => 'One critical incident shows the forbidden state is objectively detectable.',
            'target_type' => 'constraint',
            'critical_incident' => true,
            'critical_incident_justification' => 'A drifted test schema hid a production defect.',
            'constraint' => [
                'rule_id' => 'testing.schema.no-hand-written-ddl',
                'engine' => 'ci',
                'rule_class_name' => 'NoHandWrittenDdlGate',
                'target_rule_path' => 'tools/no-hand-written-ddl.php',
                'registration_files' => ['composer.json'],
                'scope' => ['src/'],
                'violation' => 'A test creates a table from a hand-written DDL copy.',
                'allowed_boundaries' => [],
                'detectability' => 'static',
                'false_positive_risk' => 'low',
                'validation_commands' => ['php tools/no-hand-written-ddl.php'],
                'example_rule_paths' => [],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $result
     */
    private function import(array $result): string
    {
        $path = $this->project . '/import-' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($path, json_encode($result, JSON_THROW_ON_ERROR));

        return (new ProposalImporter())->import($this->root, $path);
    }

    /**
     * @param list<string> $arguments
     *
     * @return array<string, mixed>
     */
    private function prepareJson(array $arguments): array
    {
        $command = 'vendor/bin/agent-learning prepare --root ' . escapeshellarg($this->root) . ' --format json '
            . implode(' ', array_map(escapeshellarg(...), $arguments));
        [$exitCode, $output] = $this->shell($command);
        self::assertSame(0, $exitCode, $output);

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    private function createFinding(string $id, ?LearningClassification $classification = null, string $taskId = 'PROJECT-233', ?string $pattern = null, string $patternKey = 'testing.schema.single_ddl_source'): string
    {
        $patternArgs = $pattern === null ? '' : ' --task-id-pattern ' . escapeshellarg($pattern);
        [$exitCode, $output] = $this->shell('vendor/bin/agent-learning finding-create --root ' . escapeshellarg($this->root) . $patternArgs . ' ' . implode(' ', array_map(escapeshellarg(...), [
            '--id', $id,
            '--task', $taskId,
            '--session', 'session_233',
            '--by', 'test',
            '--scope', 'src/',
            '--observation', 'Hand-written test DDL drifted from the real table schema.',
            '--hypothesis', 'A second hand-maintained schema copy drifts silently.',
            '--conclusion', 'Test tables must derive their DDL from one source.',
            '--confidence', 'high',
            '--sensitivity', 'public',
            '--evidence-json', json_encode(['type' => 'manual_verification', 'summary' => 'Compared the real schema with the test copy.'], JSON_THROW_ON_ERROR),
        ])));
        self::assertSame(0, $exitCode, $output);

        if ($classification !== null) {
            $options = $classification === LearningClassification::IGNORE ? [] : [
                '--pattern-key', $patternKey,
                '--given', 'A test shadows a real table.',
                '--when', 'The test creates its table.',
                '--then', 'The DDL comes from the real schema.',
            ];
            [$exitCode, $output] = $this->shell('vendor/bin/agent-learning finding-classify ' . escapeshellarg($id) . ' ' . $classification->value
                . ' --root ' . escapeshellarg($this->root) . $patternArgs . ' ' . implode(' ', array_map(escapeshellarg(...), $options)));
            self::assertSame(0, $exitCode, $output);
        }

        return $id;
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function shell(string $command): array
    {
        $output = [];
        $exitCode = 0;
        exec('cd ' . escapeshellarg($this->project) . ' && ' . $command . ' 2>&1', $output, $exitCode);

        return [$exitCode, implode("\n", $output)];
    }
}
