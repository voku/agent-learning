<?php

declare(strict_types=1);

namespace voku\AgentLearning\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use voku\AgentLearning\Cli;
use voku\AgentLearning\DreamRequest;
use voku\AgentLearning\DreamService;
use voku\AgentLearning\DreamWarning;
use voku\AgentLearning\EvolutionDecision;
use voku\AgentLearning\EvolutionDecisionType;
use voku\AgentLearning\FindingRepository;
use voku\AgentLearning\FindingStatus;
use voku\AgentLearning\LearningCatalog;
use voku\AgentLearning\LearningNoteContent;
use voku\AgentLearning\LearningNoteDraft;
use voku\AgentLearning\LearningNoteRepositoryEvidence;
use voku\AgentLearning\LearningNoteService;
use voku\AgentLearning\ProposalTransitionManager;
use voku\AgentLearning\ValidationException;

/**
 * A LearningNote is retired when the project no longer needs its text. Its Findings stay true, and the same problem
 * has to become visible again when it comes back.
 */
final class RetiredLearningNoteTest extends TestCase
{
    private const string PATTERN = 'release.docs.coupled';

    private const string FIRST = 'finding.2026-06-01.001';

    private const string SECOND = 'finding.2026-06-02.001';

    private const string RECURRENCE = 'finding.2099-01-01.001';

    private string $base;

    private string $root;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/retired-note-' . bin2hex(random_bytes(8));
        $this->root = $this->base . '/.agent-loop/learning';
        mkdir($this->root . '/findings/validated', 0777, true);
        mkdir($this->base . '/src', 0777, true);
        mkdir($this->base . '/tests', 0777, true);
        file_put_contents($this->base . '/src/Example.php', "<?php\n");
        file_put_contents($this->base . '/tests/ExampleTest.php', "<?php\n");
        $this->writeFinding(self::FIRST, 'TASK-1');
        $this->writeFinding(self::SECOND, 'TASK-2');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->base);
    }

    public function testARetiredNoteIsNeitherDeliveredNorOpenWorkAndItsFindingsStayValid(): void
    {
        $noteId = $this->publish([self::FIRST, self::SECOND]);
        $catalog = new LearningCatalog($this->root);
        self::assertSame([], $catalog->overview()->findingAttentionIds);

        $this->retire($noteId);

        self::assertSame([], (new LearningNoteService())->activeProjections($this->root, $this->base));
        self::assertSame([], $catalog->openValidatedFindings(), 'Recall offers the open Findings to later tasks.');
        self::assertSame([], $catalog->overview()->findingAttentionIds, 'A retirement is no new work.');
        self::assertSame([], $catalog->snapshot()->overview()->findingAttentionIds);
        foreach ((new FindingRepository())->loadAll($this->root) as $finding) {
            self::assertSame(FindingStatus::VALIDATED, $finding->status);
            self::assertSame('validated', $finding->validationStatus);
        }
    }

    public function testRepeatedDreamRunsDoNotOfferARetiredLessonAgain(): void
    {
        self::assertCount(1, $this->promotions(), 'The two Findings are enough for a promotion candidate.');
        $this->retire($this->publish([self::FIRST, self::SECOND]));

        for ($run = 1; $run <= 3; ++$run) {
            $outcome = (new DreamService())->run(new DreamRequest($this->root, $this->base, writeCandidates: true));
            self::assertSame([], $outcome->result->decisions, 'run ' . $run);
            self::assertSame([], $outcome->writtenCandidateIds, 'run ' . $run);
        }
        self::assertSame(0, $this->guidanceEvaluateWritingCandidates());
        self::assertSame([], glob($this->root . '/proposals/candidate/*.json') ?: []);
    }

    public function testAFindingFromBeforeTheRetirementIsNoNewEvidenceEvenWhenTheNoteDoesNotCiteIt(): void
    {
        $this->retire($this->publish([self::FIRST]));

        self::assertSame([], $this->promotions());
        self::assertSame(
            [self::SECOND],
            array_map(static fn ($finding): string => $finding->id, (new LearningCatalog($this->root))->openValidatedFindings()),
            'Nobody settled it, so it stays open.',
        );
    }

    public function testARecurrenceAfterTheRetirementIsOpenWorkAndIsOfferedAgain(): void
    {
        $noteId = $this->publish([self::FIRST]);
        unlink($this->root . '/findings/validated/' . self::SECOND . '.json');
        $this->retire($noteId);
        self::assertSame([], $this->promotions());

        $this->writeFinding(self::RECURRENCE, 'TASK-3', conclusion: 'The check missed the second document.');

        $catalog = new LearningCatalog($this->root);
        self::assertSame([self::RECURRENCE], $catalog->overview()->findingAttentionIds);
        self::assertSame([self::RECURRENCE], array_map(static fn ($finding): string => $finding->id, $catalog->openValidatedFindings()));

        $promotions = $this->promotions();
        self::assertCount(1, $promotions, 'One recurrence is enough: the earlier Finding still counts as history.');
        self::assertSame([self::FIRST, self::RECURRENCE], $promotions[0]->sourceFindings);
        self::assertStringContainsString('occurred again', $promotions[0]->reason);
        self::assertStringContainsString($noteId, $promotions[0]->remainingUncertainty);
        self::assertStringContainsString('The check missed the second document.', (string) $promotions[0]->newText);
        self::assertStringNotContainsString('Update the document.', (string) $promotions[0]->newText, 'The retired advice does not come back.');
    }

    public function testADamagedRetiredNoteIsNamedInsteadOfListingItsFindingsAsOpen(): void
    {
        $noteId = $this->publish([self::FIRST, self::SECOND]);
        $this->retire($noteId);
        file_put_contents($this->root . '/notes/retired/' . $noteId . '.json', '{');
        $snapshot = (new LearningCatalog($this->root))->snapshot();
        self::assertCount(2, $snapshot->findings());

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage($noteId . '.json');
        $snapshot->overview();
    }

    public function testASnapshotKeepsTheDamagedNoteItSawWhenTheFileChangesLater(): void
    {
        $noteId = $this->publish([self::FIRST, self::SECOND]);
        $this->retire($noteId);
        $path = $this->root . '/notes/retired/' . $noteId . '.json';
        $healthy = (string) file_get_contents($path);
        file_put_contents($path, '{');
        $catalog = new LearningCatalog($this->root);
        $snapshot = $catalog->snapshot();

        file_put_contents($path, $healthy);
        self::assertStringContainsString($noteId . '.json', $this->overviewError($snapshot), 'repaired');
        self::assertStringContainsString($noteId . '.json', $this->overviewError($snapshot->snapshot()), 'snapshot of the snapshot');
        self::assertSame([], $catalog->snapshot()->overview()->findingAttentionIds, 'A new snapshot sees the repair.');

        unlink($path);
        self::assertStringContainsString($noteId . '.json', $this->overviewError($snapshot), 'removed');
        self::assertCount(2, $snapshot->findings());
    }

    public function testAnUnconfirmedReportIsNoRecurrenceYet(): void
    {
        $this->retire($this->publish([self::FIRST, self::SECOND]));
        $this->writeFinding(self::RECURRENCE, 'TASK-3', status: 'candidate');

        self::assertSame([], $this->promotions(), 'Only a confirmed Finding is new evidence.');
        self::assertSame([self::RECURRENCE], (new LearningCatalog($this->root))->overview()->findingAttentionIds, 'It still waits for a review.');
    }

    public function testARecurrenceIsOfferedAlthoughAnEarlierSuggestionWasRejected(): void
    {
        $written = (new DreamService())->run(new DreamRequest($this->root, $this->base, writeCandidates: true))->writtenCandidateIds;
        self::assertCount(1, $written);
        (new ProposalTransitionManager())->reject($this->root, $written[0], 'maintainer', 'A check covers it.');
        self::assertSame([], $this->promotions(), 'The same evidence stays rejected.');

        $this->writeFinding(self::RECURRENCE, 'TASK-3');

        self::assertCount(1, $this->promotions());
    }

    #[TestWith(['composer.json'])]
    #[TestWith(['phpstan.neon'])]
    public function testARetiredPatternKeyIsNotMistakenForAPathWithTheSameName(string $name): void
    {
        $this->writeFinding(self::FIRST, 'TASK-1', patternKey: $name);
        unlink($this->root . '/findings/validated/' . self::SECOND . '.json');
        $this->retire($this->publish([self::FIRST]));

        // Findings without a pattern key are grouped by their path, here the same word as the retired pattern key.
        $this->writeFinding(self::RECURRENCE, 'TASK-3', patternKey: null, scope: $name);
        self::assertSame([], $this->promotions(), 'One Finding about the path is no recurrence of the retired pattern.');

        $this->writeFinding(self::SECOND, 'TASK-2', patternKey: null, scope: $name);
        $promotions = $this->promotions();
        self::assertCount(1, $promotions, 'The retired pattern does not hide the Findings about the path.');
        self::assertSame([self::SECOND, self::RECURRENCE], $promotions[0]->sourceFindings);
        self::assertStringNotContainsString('retired', $promotions[0]->reason);
    }

    public function testAMovedLessonIsNotTreatedAsRetired(): void
    {
        $this->retire($this->publish([self::FIRST, self::SECOND]));
        $this->publish([self::SECOND]);

        self::assertCount(1, $this->promotions(), 'An active note for the same pattern keeps the lesson alive.');
    }

    public function testPublishedNoteWithEvidenceDoesNotGenerateAnotherMemoryCandidate(): void
    {
        $this->publish([self::FIRST, self::SECOND], 'tests/ExampleTest.php');
        self::assertSame([], $this->promotions());

        $this->writeFinding(self::RECURRENCE, 'TASK-3', conclusion: 'The current check missed another document.');
        $promotions = $this->promotions();
        self::assertCount(1, $promotions);
        self::assertStringContainsString('The current check missed another document.', (string) $promotions[0]->newText);
    }

    public function testDreamAsksWhetherAnActiveNoteIsStillNeeded(): void
    {
        $noteId = $this->publish([self::FIRST, self::SECOND], 'tests/ExampleTest.php');
        self::assertNull($this->usefulnessWarning(), 'A fresh note with unchanged evidence gives no reason to ask.');

        file_put_contents($this->base . '/tests/ExampleTest.php', "<?php // now checks both documents\n");
        $warning = $this->usefulnessWarning();
        self::assertInstanceOf(DreamWarning::class, $warning);
        self::assertSame([$noteId . ':evidence_review_needed'], $warning->evidenceIds);
        self::assertStringContainsString('put the mistake back', $warning->remediation);

        unlink($this->base . '/tests/ExampleTest.php');
        self::assertSame([$noteId . ':evidence_source_missing'], $this->usefulnessWarning()?->evidenceIds);

        $this->retire($noteId);
        self::assertNull($this->usefulnessWarning(), 'A retired note is answered.');
    }

    public function testEvidenceOutsideTheProjectIsReportedAndDoesNotStopDream(): void
    {
        $noteId = $this->publish([self::FIRST], 'tests/ExampleTest.php');
        unlink($this->base . '/tests/ExampleTest.php');
        self::assertTrue(symlink(__FILE__, $this->base . '/tests/ExampleTest.php'));

        self::assertSame([$noteId . ':evidence_unreadable'], $this->usefulnessWarning()?->evidenceIds);
        self::assertCount(1, $this->promotions(), 'The other results are still reported.');
    }

    public function testDreamAsksAgainWhenANoteWasNotTouchedForTheReviewHorizon(): void
    {
        $noteId = $this->publish([self::FIRST, self::SECOND], 'tests/ExampleTest.php');
        $path = $this->root . '/notes/active/' . $noteId . '.json';
        $record = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($record);
        $record['created_at'] = $record['updated_at'] = '2026-01-01T00:00:00+00:00';
        file_put_contents($path, json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        self::assertSame([$noteId . ':review_horizon_exceeded'], $this->usefulnessWarning()?->evidenceIds);
    }

    public function testDreamNamesAppliedGuidanceThatComesFromTheSameFinding(): void
    {
        $candidate = (new DreamService())->run(new DreamRequest($this->root, $this->base, writeCandidates: true))->writtenCandidateIds[0];
        $noteId = $this->publish([self::FIRST]);
        $record = json_decode((string) file_get_contents($this->root . '/proposals/candidate/' . $candidate . '.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($record);
        self::assertIsString($record['new']);
        $transitions = new ProposalTransitionManager();
        $transitions->approve($this->root, $candidate, 'maintainer');
        file_put_contents($this->base . '/MEMORY.md', '| lesson | ' . $record['new'] . " |\n");
        file_put_contents($this->base . '/validation.json', json_encode([
            'tests_passed' => true,
            'target_source_ref' => 'MEMORY.md',
            'target_content_hash' => hash_file('sha256', $this->base . '/MEMORY.md'),
        ], JSON_THROW_ON_ERROR));
        $transitions->apply($this->root, $candidate, 'maintainer', 'commit123', $this->base . '/validation.json');

        self::assertSame([$noteId . ':applied_guidance:' . $candidate], $this->usefulnessWarning()?->evidenceIds);
    }

    private function overviewError(LearningCatalog $catalog): string
    {
        try {
            $catalog->overview();
        } catch (ValidationException $exception) {
            return $exception->getMessage();
        }

        return '';
    }

    /** @return list<EvolutionDecision> */
    private function promotions(): array
    {
        return array_values(array_filter(
            (new DreamService())->run(new DreamRequest($this->root, $this->base))->result->decisions,
            static fn (EvolutionDecision $decision): bool => $decision->type === EvolutionDecisionType::PROMOTION_CANDIDATE,
        ));
    }

    /** @phpstan-impure every call runs Dream again */
    private function usefulnessWarning(): ?DreamWarning
    {
        foreach ((new DreamService())->run(new DreamRequest($this->root, $this->base))->result->warnings as $warning) {
            if ($warning->code === 'learning_note_usefulness_review') {
                return $warning;
            }
        }

        return null;
    }

    private function guidanceEvaluateWritingCandidates(): int
    {
        ob_start();
        try {
            return (new Cli())->run(['agent-learning', 'guidance-evaluate', '--root', $this->root, '--write-candidates']);
        } finally {
            ob_end_clean();
        }
    }

    /** @param list<string> $findingIds */
    private function publish(array $findingIds, ?string $evidence = null): string
    {
        return (new LearningNoteService())->publish(
            $this->root,
            new LearningNoteDraft(
                sourceFindings: $findingIds,
                sourceProposals: [],
                tags: [],
                repositoryEvidence: $evidence === null
                    ? []
                    : [new LearningNoteRepositoryEvidence($evidence, (string) hash_file('sha256', $this->base . '/' . $evidence))],
                content: new LearningNoteContent(
                    title: 'Coupled document',
                    context: 'A document repeats a version.',
                    guidance: 'Update the document.',
                    whyItWorks: 'Both places agree.',
                    whenToApply: 'After a version change.',
                    whenNotToApply: 'When nothing repeats the version.',
                    verification: 'Compare both places.',
                ),
            ),
            $this->base,
        )->id;
    }

    private function retire(string $noteId): void
    {
        (new LearningNoteService())->retire($this->root, $noteId, 'ExampleTest fails when the document is not updated.');
    }

    private function writeFinding(
        string $id,
        string $taskId,
        string $conclusion = 'Update the document.',
        string $status = 'validated',
        ?string $patternKey = self::PATTERN,
        string $scope = 'src',
    ): void {
        $directory = $this->root . '/findings/' . $status;
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        file_put_contents($directory . '/' . $id . '.json', json_encode([
            'id' => $id,
            'task_id' => $taskId,
            'session' => 'session.' . $taskId,
            'created_at' => substr($id, 8, 10) . 'T00:00:00+00:00',
            'created_by' => 'tester',
            'scope' => [$scope],
            'observation' => 'The document was not updated.',
            'evidence' => [['type' => 'file_reference', 'path' => 'src/Example.php', 'line' => 1]],
            'hypothesis' => 'The version is repeated by hand.',
            'validated_conclusion' => $status === 'validated' ? $conclusion : null,
            'confidence' => 'high',
            'validation_status' => $status === 'validated' ? 'validated' : 'unverified',
            'status' => $status,
            'sensitivity' => 'public',
            'classification' => $patternKey === null ? null : 'ADD_LEARNING_NOTE',
            'pattern_key' => $patternKey,
            'validation_case' => $patternKey === null ? null : ['given' => 'A version change.', 'when' => 'The document repeats it.', 'then' => 'Both agree.'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function removeDirectory(string $path): void
    {
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $path . '/' . $entry;
            is_dir($full) && !is_link($full) ? $this->removeDirectory($full) : unlink($full);
        }
        rmdir($path);
    }
}
