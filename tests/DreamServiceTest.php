<?php

declare(strict_types=1);

namespace voku\AgentLearning\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use voku\AgentLearning\Cli;
use voku\AgentLearning\DreamRequest;
use voku\AgentLearning\DreamService;
use voku\AgentLearning\EvolutionDecisionType;
use voku\AgentLearning\FindingRepository;
use voku\AgentLearning\FindingStatus;
use voku\AgentLearning\FindingTransitionManager;
use voku\AgentLearning\LearningCatalog;
use voku\AgentLearning\ProposalTransitionManager;

final class DreamServiceTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/dream-service-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/findings/validated', 0777, true);
        mkdir($this->root . '/history', 0777, true);
        mkdir($this->root . '/src', 0777, true);
        file_put_contents($this->root . '/src/Example.php', "<?php\n");
        // The same validated lesson on two independent tasks: the smallest
        // corpus Dream turns into a reviewable memory promotion candidate.
        $this->writeFinding('finding.2026-06-01.001', 'TASK-1');
        $this->writeFinding('finding.2026-06-02.001', 'TASK-2');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testReadOnlyRunReturnsTypedDecisionsAndWritesNothing(): void
    {
        $outcome = (new DreamService())->run(new DreamRequest($this->root, $this->root));

        self::assertFalse($outcome->candidatesWritten);
        self::assertSame([], $outcome->writtenCandidateIds);
        self::assertSame([], glob($this->root . '/proposals/candidate/*.json') ?: []);
        self::assertContains(
            EvolutionDecisionType::PROMOTION_CANDIDATE,
            array_map(static fn ($decision) => $decision->type, $outcome->result->decisions),
        );
        self::assertNotSame('', $outcome->projection->inputDigest);
    }

    public function testWritingCandidatesCreatesOnlyCandidateProposalsAndSuppressesTheRepeat(): void
    {
        $service = new DreamService();

        $first = $service->run(new DreamRequest($this->root, $this->root, writeCandidates: true));
        self::assertTrue($first->candidatesWritten);
        self::assertNotSame([], $first->writtenCandidateIds);
        self::assertCount(count($first->writtenCandidateIds), glob($this->root . '/proposals/candidate/*.json') ?: []);
        self::assertSame([], glob($this->root . '/proposals/approved/*.json') ?: [], 'Dream never approves guidance');

        // A decision already written as a candidate is suppressed, not duplicated.
        $second = $service->run(new DreamRequest($this->root, $this->root, writeCandidates: true));
        self::assertSame([], $second->writtenCandidateIds);
        self::assertNotSame([], $second->result->suppressedDecisions);
    }

    public function testAnAppliedDecisionIsNotReviewedAgainUntilItsEvidenceChanges(): void
    {
        $service = new DreamService();
        $first = $service->run(new DreamRequest($this->root, $this->root, writeCandidates: true));
        self::assertCount(1, $first->writtenCandidateIds);

        // A human approves the candidate and its wording lands in the memory file.
        $candidateId = $first->writtenCandidateIds[0];
        $record = json_decode((string) file_get_contents($this->root . '/proposals/candidate/' . $candidateId . '.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($record);
        $transitions = new ProposalTransitionManager();
        $transitions->approve($this->root, $candidateId, 'maintainer');
        file_put_contents($this->root . '/MEMORY.md', '| lesson | ' . $record['new'] . " |\n");
        file_put_contents($this->root . '/validation.json', json_encode([
            'tests_passed' => true,
            'target_source_ref' => 'MEMORY.md',
            'target_content_hash' => hash_file('sha256', $this->root . '/MEMORY.md'),
        ], JSON_THROW_ON_ERROR));
        $transitions->apply($this->root, $candidateId, 'maintainer', 'commit123', $this->root . '/validation.json');
        self::assertFileExists($this->root . '/proposals/applied/' . $candidateId . '.json');

        // Applying the proposal consolidates its Findings, so there is no new review work.
        $second = $service->run(new DreamRequest($this->root, $this->root));
        self::assertNotContains(EvolutionDecisionType::PROMOTION_CANDIDATE, array_map(static fn ($decision) => $decision->type, $second->result->decisions));
        self::assertSame([], $second->result->suppressedDecisions);

        // A new recurrence changes the evidence, so the group is reviewable again.
        $this->writeFinding('finding.2026-06-03.001', 'TASK-3');
        $third = $service->run(new DreamRequest($this->root, $this->root));
        self::assertContains(EvolutionDecisionType::PROMOTION_CANDIDATE, array_map(static fn ($decision) => $decision->type, $third->result->decisions));
    }

    public function testArchivedFindingsRemainEvidenceButDoNotGenerateNewWork(): void
    {
        $service = new DreamService();
        $request = new DreamRequest($this->root, $this->root, writeCandidates: false);
        self::assertCount(1, $service->run($request)->result->decisions);
        $transitions = new FindingTransitionManager();
        foreach (['finding.2026-06-01.001', 'finding.2026-06-02.001'] as $id) {
            $transitions->transition($this->root, $id, FindingStatus::ARCHIVED, 'maintainer', reason: 'Regression check covers it.');
        }

        self::assertSame([], (new LearningCatalog($this->root))->openValidatedFindings());
        $history = (new FindingRepository())->loadAll($this->root);
        self::assertCount(2, $history);
        foreach ($history as $finding) {
            self::assertTrue($finding->isValidatedEvidence());
            self::assertSame('Regression check covers it.', $finding->raw['status_reason']);
        }
        self::assertSame([], $service->run($request)->result->decisions);
        $write = $service->run(new DreamRequest($this->root, $this->root, writeCandidates: true));
        self::assertSame([], $write->writtenCandidateIds);
        self::assertSame([], glob($this->root . '/proposals/candidate/*.json') ?: []);

        // A confirmed recurrence of the explicit pattern can use the history, but not its old wording.
        $this->writeFinding('finding.2026-06-03.001', 'TASK-3', conclusion: 'The regression check missed a case.');
        $decisions = (new DreamService())->run($request)->result->decisions;
        self::assertCount(1, $decisions);
        self::assertSame(['finding.2026-06-01.001', 'finding.2026-06-02.001', 'finding.2026-06-03.001'], $decisions[0]->sourceFindings);
        self::assertStringContainsString('The regression check missed a case.', (string) $decisions[0]->newText);
        self::assertStringContainsString('deterministic', $decisions[0]->reason);
        self::assertStringContainsString('deterministic', $decisions[0]->remainingUncertainty);
    }

    public function testScopeAloneDoesNotMakeAnArchivedFindingEvidenceOfANewRecurrence(): void
    {
        foreach (['finding.2026-06-01.001', 'finding.2026-06-02.001'] as $id) {
            $this->writeFinding($id, $id === 'finding.2026-06-01.001' ? 'TASK-1' : 'TASK-2', patternKey: null);
        }
        (new FindingTransitionManager())->transition($this->root, 'finding.2026-06-01.001', FindingStatus::ARCHIVED, 'maintainer', reason: 'Fixed.');
        self::assertSame([], (new DreamService())->run(new DreamRequest($this->root, $this->root))->result->decisions);
    }

    public function testConsolidatedHistoryAloneDoesNotGenerateMemory(): void
    {
        foreach (['finding.2026-06-01.001', 'finding.2026-06-02.001'] as $id) {
            (new FindingTransitionManager())->transition($this->root, $id, FindingStatus::CONSOLIDATED, 'maintainer');
        }
        self::assertSame([], (new DreamService())->run(new DreamRequest($this->root, $this->root))->result->decisions);
    }

    public function testTheCliReportsWhatTheServiceDecides(): void
    {
        $outcome = (new DreamService())->run(new DreamRequest($this->root, $this->root));

        $reportPath = $this->root . '/dream-report.json';
        $exit = (new Cli())->run(['agent-learning', 'dream', '--root', $this->root, '--project-root', $this->root, '--report', $reportPath, '--format', 'text', '--dry-run']);
        $json = (string) file_get_contents($reportPath);

        self::assertSame(0, $exit);
        $report = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        self::assertSame($outcome->result->evaluatedGuidanceCount, $report['evaluated_guidance_count']);
        self::assertCount(count($outcome->result->decisions), $report['decisions']);
    }

    public function testRequestRejectsAnEmptyRootAndANonPositiveHorizon(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DreamRequest($this->root, reviewHorizonDays: 0);
    }

    private function writeFinding(string $id, string $taskId, string $conclusion = 'Conclusion is validated.', ?string $patternKey = 'dream.service'): void
    {
        file_put_contents($this->root . '/findings/validated/' . $id . '.json', json_encode([
            'id' => $id,
            'task_id' => $taskId,
            'session' => 'session.' . $taskId,
            'created_at' => '2026-06-01T00:00:00+00:00',
            'created_by' => 'tester',
            'scope' => ['src'],
            'observation' => 'Observation is concrete.',
            'evidence' => [['type' => 'file_reference', 'path' => 'src/Example.php', 'line' => 1]],
            'hypothesis' => 'Hypothesis is distinct.',
            'validated_conclusion' => $conclusion,
            'confidence' => 'high',
            'validation_status' => 'validated',
            'status' => 'validated',
            'sensitivity' => 'public',
            'pattern_key' => $patternKey,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $path . '/' . $entry;
            is_dir($full) ? $this->removeDirectory($full) : unlink($full);
        }
        rmdir($path);
    }
}
