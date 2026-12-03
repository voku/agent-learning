<?php

declare(strict_types=1);

namespace voku\AgentLearning\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLearning\Action;
use voku\AgentLearning\AddResult;
use voku\AgentLearning\ConsolidationNextStep;
use voku\AgentLearning\ConsolidationResultContract;
use voku\AgentLearning\ConsolidationResultValidator;
use voku\AgentLearning\FindingValidator;
use voku\AgentLearning\GuidanceType;
use voku\AgentLearning\LearningClassification;
use voku\AgentLearning\ValidationException;

/**
 * `prepare` must hand over everything needed to continue: the result contract,
 * the guidance context it actually used, and the classification-specific next
 * step. Regression for an agent that had to reconstruct the result format from
 * old Proposal files and the validator source (voku/agent-learning#233).
 */
final class ConsolidationHandoffTest extends TestCase
{
    public function testRenderedContractNamesEveryValueTheValidatorAccepts(): void
    {
        $rendered = ConsolidationResultContract::render();

        foreach ([...Action::cases(), ...LearningClassification::cases(), ...GuidanceType::cases()] as $case) {
            self::assertStringContainsString('`' . $case->value . '`', $rendered);
        }
        foreach ([...ConsolidationResultContract::DURABLE_KEYS, ...ConsolidationResultContract::NO_DURABLE_KEYS, ...ConsolidationResultContract::FORBIDDEN_KEYS] as $key) {
            self::assertStringContainsString('`' . $key . '`', $rendered);
        }
    }

    public function testContractExamplePassesTheValidator(): void
    {
        $finding = (new FindingValidator())->validateFile($this->classifiedFindingFile(LearningClassification::UPDATE_SKILL));

        $result = (new ConsolidationResultValidator())->validate(
            ConsolidationResultContract::updateSkillExample([$finding->id]),
            [$finding->id => $finding],
        );

        self::assertInstanceOf(AddResult::class, $result);
        self::assertSame(LearningClassification::UPDATE_SKILL, $result->learningDecision);
    }

    public function testValidatorRejectsAKeyOutsideTheContract(): void
    {
        $finding = (new FindingValidator())->validateFile($this->classifiedFindingFile(LearningClassification::UPDATE_SKILL));
        $data = ConsolidationResultContract::updateSkillExample([$finding->id]);
        $data['notes'] = 'not part of the contract';

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('unknown field for action ADD: notes');
        (new ConsolidationResultValidator())->validate($data, [$finding->id => $finding]);
    }

    public function testUnclassifiedFindingRoutesToClassificationFirst(): void
    {
        $root = $this->createLearningRoot();
        $id = $this->createFinding($root, 'finding.2026-12-03.a00001');

        $next = $this->prepareJson($root, [$id]);

        self::assertSame('classify_findings', $next['next_action']['kind']);
        self::assertNull($next['next_action']['required_skill']);
        self::assertStringContainsString('finding-classify ' . $id, $next['next_action']['commands'][0]);
    }

    public function testSkillClassificationRoutesToPromotionSkillAndImport(): void
    {
        $root = $this->createLearningRoot();
        $id = $this->createFinding($root, 'finding.2026-12-03.a00002', LearningClassification::UPDATE_SKILL);

        $next = $this->prepareJson($root, [$id]);

        self::assertSame('prepared', $next['status']);
        self::assertSame(['status' => 'not_supplied', 'count' => 0], $next['guidance_context']);
        self::assertSame('author_consolidation_result', $next['next_action']['kind']);
        self::assertSame('agent-skill-promotion', $next['next_action']['required_skill']);
        self::assertSame('candidate_proposal', $next['next_action']['expected_artifact']);
        self::assertStringContainsString('target_type skill', $next['next_action']['instruction']);
        self::assertStringNotContainsString('or constraint', $next['next_action']['instruction']);
        self::assertTrue($next['next_action']['approval_required_for_activation']);
        self::assertStringContainsString('proposal-import', $next['next_action']['commands'][0]);

        $prompt = (string) file_get_contents($next['input_path']);
        self::assertStringContainsString('## Required result schema', $prompt);
        self::assertStringContainsString('## Guidance context', $prompt);
        self::assertStringContainsString('not evidence of missing overlap', $prompt);
        self::assertStringContainsString('## Next step', $prompt);
        self::assertStringContainsString('`agent-skill-promotion`', $prompt);
    }

    public function testLearningNoteClassificationRoutesToTheNoteOwner(): void
    {
        $root = $this->createLearningRoot();
        $id = $this->createFinding($root, 'finding.2026-12-03.a00003', LearningClassification::ADD_LEARNING_NOTE);

        $next = $this->prepareJson($root, [$id]);

        self::assertSame('author_learning_note', $next['next_action']['kind']);
        self::assertSame('agent-learning-note', $next['next_action']['required_skill']);
        self::assertStringContainsString('agent-learning-note prepare', $next['next_action']['commands'][0]);
        self::assertStringNotContainsString('proposal-import', implode("\n", $next['next_action']['commands']));
    }

    public function testMixedClassificationsSplitTheSelection(): void
    {
        $root = $this->createLearningRoot();
        $skill = $this->createFinding($root, 'finding.2026-12-03.a00004', LearningClassification::UPDATE_SKILL);
        $note = $this->createFinding($root, 'finding.2026-12-03.a00005', LearningClassification::ADD_LEARNING_NOTE);

        $next = $this->prepareJson($root, [$skill, $note]);

        self::assertSame('split_selection', $next['next_action']['kind']);
        self::assertSame(
            ['ADD_LEARNING_NOTE' => [$note], 'UPDATE_SKILL' => [$skill]],
            $next['next_action']['findings_by_classification'],
        );
        self::assertCount(2, $next['next_action']['commands']);
        self::assertStringContainsString('--output <consolidation-input.add_learning_note.md>', $next['next_action']['commands'][0]);
        self::assertStringContainsString('--output <consolidation-input.update_skill.md>', $next['next_action']['commands'][1]);
    }

    public function testCommandsCarryTheTaskIdPatternAndQuoteTheRoot(): void
    {
        $finding = (new FindingValidator())->validateFile($this->classifiedFindingFile(LearningClassification::UPDATE_SKILL));
        $unclassified = new \voku\AgentLearning\Finding(
            $finding->id, $finding->taskId, $finding->session, $finding->createdAt, $finding->createdBy, $finding->scope,
            $finding->observation, $finding->evidence, $finding->hypothesis, $finding->validatedConclusion,
            $finding->confidence, $finding->validationStatus, $finding->status, $finding->sensitivity, $finding->raw,
        );

        $next = ConsolidationNextStep::fromFindings([$unclassified], '/tmp/a>b', 'CUSTOM-[0-9]+');

        self::assertStringContainsString("--root '/tmp/a>b' --task-id-pattern 'CUSTOM-[0-9]+'", $next->commands[0]);
    }

    /**
     * The full path an agent takes, using only what prepare hands over: the
     * schema example from the prompt plus the printed import command.
     */
    public function testResultAuthoredFromThePromptAloneImportsAsCandidate(): void
    {
        $root = $this->createLearningRoot();
        $id = $this->createFinding($root, 'finding.2026-12-03.a00006', LearningClassification::UPDATE_SKILL);
        $this->prepareJson($root, [$id]);

        $result = ConsolidationResultContract::updateSkillExample([$id]);
        $result['scope'] = ['src/'];
        $input = $root . '/../result.json';
        file_put_contents($input, json_encode($result, JSON_THROW_ON_ERROR));

        [$exitCode, $output] = $this->runCli($root, ['proposal-import', '--input', $input]);

        self::assertSame(0, $exitCode, $output);
        self::assertStringContainsString('Imported proposal: proposal.', $output);
    }

    /**
     * @param list<string> $findingIds
     *
     * @return array{status: string, input_path: string, guidance_context: array{status: string, count: int}, next_action: array{kind: string, required_skill: ?string, commands: list<string>, expected_artifact: string, approval_required_for_activation: bool, instruction: string, findings_by_classification: array<string, list<string>>}}
     */
    private function prepareJson(string $root, array $findingIds): array
    {
        $arguments = ['prepare', '--format', 'json', '--output', $root . '/../consolidation-input.md'];
        foreach ($findingIds as $id) {
            $arguments[] = '--finding';
            $arguments[] = $id;
        }
        [$exitCode, $output] = $this->runCli($root, $arguments);
        self::assertSame(0, $exitCode, $output);

        /** @var array{status: string, input_path: string, guidance_context: array{status: string, count: int}, next_action: array{kind: string, required_skill: ?string, commands: list<string>, expected_artifact: string, approval_required_for_activation: bool, instruction: string, findings_by_classification: array<string, list<string>>}} $decoded */
        $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    private function classifiedFindingFile(LearningClassification $classification): string
    {
        $root = $this->createLearningRoot();
        $id = $this->createFinding($root, 'finding.2026-12-03.b00001', $classification);

        return $root . '/findings/validated/' . $id . '.json';
    }

    private function createLearningRoot(): string
    {
        $root = sys_get_temp_dir() . '/agent-learning-handoff-' . bin2hex(random_bytes(8)) . '/.agent-loop/learning';
        self::assertTrue(mkdir($root . '/findings', 0777, true));

        return $root;
    }

    private function createFinding(string $root, string $id, ?LearningClassification $classification = null): string
    {
        [$exitCode, $output] = $this->runCli($root, [
            'finding-create',
            '--id', $id,
            '--task', 'PROJECT-233',
            '--session', 'session_PROJECT-233',
            '--by', 'test',
            '--scope', 'src/',
            '--observation', 'Hand-written test DDL drifted from the real table schema.',
            '--hypothesis', 'A second hand-maintained schema copy drifts silently.',
            '--conclusion', 'Test tables must derive their DDL from one source.',
            '--confidence', 'high',
            '--sensitivity', 'public',
            '--evidence-json', json_encode([
                'type' => 'manual_verification',
                'summary' => 'Compared the real schema with the test copy.',
            ], JSON_THROW_ON_ERROR),
        ]);
        self::assertSame(0, $exitCode, $output);

        if ($classification !== null) {
            [$exitCode, $output] = $this->runCli($root, [
                'finding-classify',
                $id,
                $classification->value,
                '--pattern-key', 'testing.schema.single_ddl_source',
                '--given', 'A test shadows a real table.',
                '--when', 'The test creates its table.',
                '--then', 'The DDL comes from the real schema.',
            ]);
            self::assertSame(0, $exitCode, $output);
        }

        return $id;
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{0: int, 1: string}
     */
    private function runCli(string $root, array $arguments): array
    {
        $command = [PHP_BINARY, __DIR__ . '/../bin/agent-learning', ...$arguments, '--root', $root];
        $output = [];
        $exitCode = 0;
        exec(implode(' ', array_map(escapeshellarg(...), $command)) . ' 2>&1', $output, $exitCode);

        return [$exitCode, implode("\n", $output)];
    }
}
