<?php

declare(strict_types=1);

namespace voku\AgentLearning\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use voku\AgentLearning\Catalog\FindingProjection;
use voku\AgentLearning\GuidanceType;
use voku\AgentLearning\LearningCatalog;
use voku\AgentLearning\LearningNoteContent;
use voku\AgentLearning\LearningNoteDraft;
use voku\AgentLearning\LearningNoteEvidenceState;
use voku\AgentLearning\LearningNoteRepositoryEvidence;
use voku\AgentLearning\LearningNoteService;
use voku\AgentLearning\ProposalStatus;
use voku\AgentLearning\ValidationException;

final class LearningCatalogTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = __DIR__ . '/fixtures/project';
    }

    public function testOverviewUsesOwnerStatusesAndKeepsHistoricalProposalState(): void
    {
        $overview = (new LearningCatalog($this->root))->overview();

        self::assertSame(2, $overview->findingCounts['validated']);
        self::assertSame(1, $overview->proposalCounts['approved']);
        self::assertSame(1, $overview->proposalCounts['rejected']);
        self::assertSame(1, $overview->guidanceCounts[GuidanceType::SKILL->value]);
        self::assertSame(0, $overview->guidanceCounts[GuidanceType::MEMORY->value]);
        // 001 is cited by an approved proposal that is not applied yet; 002 only by a rejected one, which is a
        // terminal decision, so it is bookkeeping and no longer open work.
        self::assertSame(
            ['finding.2026-06-08.001'],
            $overview->findingAttentionIds,
        );
        self::assertSame([], $overview->proposalAttentionIds);
        self::assertSame(['proposal.2026-06-08.001'], $overview->recentDurableGuidanceIds);
        self::assertCount(2, $overview->recentFindingIds);
        self::assertContains('finding.2026-06-08.001', $overview->recentFindingIds);
        self::assertContains('finding.2026-06-08.002', $overview->recentFindingIds);
        self::assertCount(2, $overview->recentProposalIds);
        self::assertContains('proposal.2026-06-08.001', $overview->recentProposalIds);
        self::assertContains('proposal.2026-06-08.002', $overview->recentProposalIds);
    }

    public function testOverviewDoesNotFlagCurrentLearningNoteSourceForImmediateAttention(): void
    {
        $base = sys_get_temp_dir() . '/learning-catalog-note-' . bin2hex(random_bytes(6));
        $root = $base . '/learning';
        $projectRoot = $base . '/project';
        mkdir($root . '/findings/validated', 0777, true);
        mkdir($projectRoot, 0777, true);
        file_put_contents(
            $root . '/config.json',
            json_encode([
                'schema_version' => '1.0',
                'project_root' => '../project',
                'constraint_generation_dir' => 'constraint-generation',
                'active_constraints_dir' => 'constraints/active',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        );

        $findingId = 'finding.2026-09-19.001';
        file_put_contents(
            $root . '/findings/validated/' . $findingId . '.json',
            json_encode([
                'id' => $findingId,
                'task_id' => 'GH-124',
                'session' => 'session_GH-124',
                'created_at' => '2026-09-19T03:00:00+00:00',
                'created_by' => 'test',
                'scope' => ['src/'],
                'observation' => 'A solved case should remain precedent.',
                'evidence' => [['type' => 'manual_verification', 'summary' => 'Reproduced.']],
                'hypothesis' => 'Precedent should not be immediate Proposal work.',
                'validated_conclusion' => 'The Finding is reusable precedent.',
                'confidence' => 'high',
                'validation_status' => 'validated',
                'status' => 'validated',
                'sensitivity' => 'public',
                'classification' => 'ADD_LEARNING_NOTE',
                'pattern_key' => 'workflow.precedent',
                'validation_case' => [
                    'given' => 'A later related task.',
                    'when' => 'The precedent applies.',
                    'then' => 'Reuse it without treating it as active guidance.',
                ],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        );

        (new LearningNoteService())->publish(
            $root,
            new LearningNoteDraft(
                sourceFindings: [$findingId],
                sourceProposals: [],
                tags: ['workflow'],
                repositoryEvidence: [],
                content: new LearningNoteContent(
                    title: 'Precedent',
                    context: 'A solved case exists.',
                    guidance: 'Reuse the solved case when relevant.',
                    whyItWorks: 'It preserves bounded prior evidence.',
                    whenToApply: 'On related work.',
                    whenNotToApply: 'When current evidence conflicts.',
                    verification: 'Inspect current evidence and source lineage.',
                ),
            ),
            $projectRoot,
        );

        $overview = (new LearningCatalog($root))->overview();

        self::assertSame(1, $overview->findingCounts['validated']);
        self::assertSame([], $overview->findingAttentionIds);

        // A snapshot captures the active notes too: retiring the note later does not change its answer.
        $snapshot = (new LearningCatalog($root))->snapshot();
        foreach (glob($root . '/notes/active/*.json') ?: [] as $note) {
            unlink($note);
        }
        self::assertSame([], $snapshot->overview()->findingAttentionIds);
        self::assertSame([$findingId], (new LearningCatalog($root))->overview()->findingAttentionIds);

        $this->removeDirectory($base);
    }

    public function testCompleteListQueriesPreserveOwnerProjectionAndStatusFiltering(): void
    {
        $catalog = new LearningCatalog($this->root);

        $findings = $catalog->findings();
        self::assertCount(2, $findings);
        self::assertSame(
            ['finding.2026-06-08.002', 'finding.2026-06-08.001'],
            array_map(static fn ($finding): string => $finding->id, $findings),
        );
        self::assertSame(
            ['finding.2026-06-08.002', 'finding.2026-06-08.001'],
            array_map(static fn ($finding): string => $finding->id, $catalog->findings('validated')),
        );
        self::assertSame([], $catalog->findings('rejected'));

        $proposals = $catalog->proposals();
        self::assertCount(2, $proposals);
        self::assertSame(
            ['proposal.2026-06-08.002', 'proposal.2026-06-08.001'],
            array_map(static fn ($proposal): string => $proposal->id, $proposals),
        );
        self::assertSame(['proposal.2026-06-08.001'], array_map(
            static fn ($proposal): string => $proposal->id,
            $catalog->proposals('approved'),
        ));
        self::assertSame(['proposal.2026-06-08.002'], array_map(
            static fn ($proposal): string => $proposal->id,
            $catalog->proposals('rejected'),
        ));
    }

    public function testDetailQueriesPreserveFindingProposalGuidanceLineage(): void
    {
        $catalog = new LearningCatalog($this->root);

        $finding = $catalog->finding('finding.2026-06-08.001');
        self::assertNotNull($finding);
        self::assertSame('PROJECT-1234', $finding->taskId);
        self::assertSame(['proposal.2026-06-08.001'], $finding->proposalIds);

        $proposal = $catalog->proposal('proposal.2026-06-08.001');
        self::assertNotNull($proposal);
        self::assertSame('approved', $proposal->status);
        self::assertSame(['finding.2026-06-08.001'], $proposal->sourceFindingIds);
        self::assertSame(['PROJECT-1234'], $proposal->sourceTaskIds);
        self::assertSame('maintainer', $proposal->approvedBy);

        $guidance = $catalog->guidance('proposal.2026-06-08.001');
        self::assertNotNull($guidance);
        self::assertSame(GuidanceType::SKILL, $guidance->type);
        self::assertSame('approved', $guidance->status);
        self::assertSame('proposal.2026-06-08.001', $guidance->sourceProposalId);
        self::assertSame(['finding.2026-06-08.001'], $guidance->sourceFindingIds);

        $rejected = $catalog->guidance('proposal.2026-06-08.002');
        self::assertNotNull($rejected);
        self::assertSame(GuidanceType::MEMORY, $rejected->type);
        self::assertSame('rejected', $rejected->status);
    }

    public function testTaskProjectionUsesRecordedFindingLineageOnly(): void
    {
        $catalog = new LearningCatalog($this->root);
        $task = $catalog->forTask('PROJECT-1234');

        self::assertCount(1, $task->findings);
        self::assertSame('finding.2026-06-08.001', $task->findings[0]->id);
        self::assertCount(1, $task->proposals);
        self::assertSame('proposal.2026-06-08.001', $task->proposals[0]->id);
        self::assertCount(1, $task->guidance);
        self::assertSame([], $task->outcomeIds);

        $unknown = $catalog->forTask('NOT-RECORDED');
        self::assertSame([], $unknown->findings);
        self::assertSame([], $unknown->proposals);
        self::assertSame([], $unknown->guidance);
    }

    public function testFindingsAndProposalsListQueriesSupportFiltering(): void
    {
        $catalog = new LearningCatalog($this->root);

        $allFindings = $catalog->findings();
        self::assertCount(2, $allFindings);

        $validatedFindings = $catalog->findings('validated');
        self::assertCount(2, $validatedFindings);

        $candidateFindings = $catalog->findings('candidate');
        self::assertSame([], $candidateFindings);

        $allProposals = $catalog->proposals();
        self::assertCount(2, $allProposals);

        $approvedProposals = $catalog->proposals('approved');
        self::assertCount(1, $approvedProposals);
        self::assertSame('proposal.2026-06-08.001', $approvedProposals[0]->id);

        $rejectedProposals = $catalog->proposals('rejected');
        self::assertCount(1, $rejectedProposals);
        self::assertSame('proposal.2026-06-08.002', $rejectedProposals[0]->id);

        $candidateProposals = $catalog->proposals('candidate');
        self::assertSame([], $candidateProposals);
    }

    public function testOpenValidatedFindingsLeavesOutLessonsThatWereAlreadySettled(): void
    {
        $base = sys_get_temp_dir() . '/learning-catalog-open-' . bin2hex(random_bytes(6));
        $root = $base . '/learning';

        try {
            $this->writeFinding($root, 1, 'open');
            $this->writeFinding($root, 2, 'noted');
            $this->writeFinding($root, 3, 'retired_note');
            $this->writeFinding($root, 4, 'not_validated', 'candidate');
            $this->writeFinding($root, 5, 'ignored', changes: ['classification' => 'IGNORE']);
            $this->writeFinding($root, 6, 'nothing_durable', changes: ['classification' => 'NO_DURABLE_LEARNING']);
            $this->writeFinding($root, 7, 'other_package', changes: ['target_package' => 'voku/other']);
            $this->writeFinding($root, 8, 'superseded');
            $this->writeFinding($root, 9, 'correction', changes: ['supersedes_findings' => ['finding.2026-09-19.008'], 'validated_at' => '2026-09-21T03:00:00+00:00']);
            $notes = new LearningNoteService();
            file_put_contents($base . '/ProofTest.php', "<?php\n");
            $proof = new LearningNoteRepositoryEvidence('ProofTest.php', (string) hash_file('sha256', $base . '/ProofTest.php'));
            $notes->publish($root, $this->draft('finding.2026-09-19.002', [$proof]), $base);
            $retired = $notes->publish($root, $this->draft('finding.2026-09-19.003'), $base);
            $notes->retire($root, $retired->id, 'The cause was removed.');
            foreach (ProposalStatus::cases() as $index => $status) {
                $this->writeFinding($root, 20 + $index, 'proposal_' . $status->value);
                $this->writeProposal($root, sprintf('%03d', 20 + $index), sprintf('finding.2026-09-19.%03d', 20 + $index), $status->value);
            }

            $open = (new LearningCatalog($root))->openValidatedFindings();

            self::assertSame(ProposalStatus::CANDIDATE, ProposalStatus::cases()[0]);
            self::assertSame(
                ['finding.2026-09-19.001', 'finding.2026-09-19.009', 'finding.2026-09-19.020'],
                array_map(static fn (FindingProjection $finding): string => $finding->id, $open),
            );
            self::assertSame(['proposal.2026-09-19.020'], $open[2]->proposalIds);
            self::assertSame('2026-09-21T03:00:00+00:00', $open[1]->validatedAt);
            $data = $open[0]->toArray();
            self::assertSame('Conclusion open.', $data['validated_conclusion']);
            self::assertSame('Observed open.', $data['observation']);
            self::assertSame('2026-09-19T03:00:00+00:00', $data['created_at']);
            self::assertSame('2026-09-19T03:00:00+00:00', $data['validated_at']);
            self::assertSame('validated', $data['status']);
            self::assertSame('high', $data['confidence']);
            self::assertSame(['src/'], $data['scope']);
            self::assertSame('GH-124', $data['task_id']);
        } finally {
            $this->removeDirectory($base);
        }
    }

    /** Recall withholds a note without repository evidence, so its Finding is the only way the lesson reaches a task. */
    public function testAFindingStaysOpenWhileItsActiveNoteHasNoRepositoryEvidence(): void
    {
        $base = sys_get_temp_dir() . '/learning-catalog-open-' . bin2hex(random_bytes(6));
        $root = $base . '/learning';
        $catalog = new LearningCatalog($root);
        $openIds = static fn (): array => array_map(static fn (FindingProjection $finding): string => $finding->id, $catalog->openValidatedFindings());

        try {
            mkdir($base . '/tests', 0777, true);
            file_put_contents($base . '/tests/ProofTest.php', "<?php\n");
            $proof = new LearningNoteRepositoryEvidence('tests/ProofTest.php', (string) hash_file('sha256', $base . '/tests/ProofTest.php'));
            $this->writeFinding($root, 1, 'noted');
            $notes = new LearningNoteService();

            $note = $notes->publish($root, $this->draft('finding.2026-09-19.001'), $base);
            self::assertSame(LearningNoteEvidenceState::NO_HASHABLE_REPOSITORY_EVIDENCE, $note->evidenceState);
            self::assertSame(['finding.2026-09-19.001'], $openIds(), 'Neither the note nor its Finding would reach a task.');
            self::assertSame([], $catalog->overview()->findingAttentionIds, 'The Finding is offered to tasks; it is no new work.');

            // Another note that Recall delivers carries the lesson, whatever the order of the notes is.
            $file = $root . '/notes/active/' . $note->id . '.json';
            $record = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            foreach (['learning-note.2000-01-01.aaaaaa', 'learning-note.2099-01-01.aaaaaa'] as $id) {
                $other = $root . '/notes/active/' . $id . '.json';
                $this->writeJson($other, [...$record, 'id' => $id, 'pattern_key' => 'workflow.other', 'repository_evidence' => [$proof->toArray()]]);
                self::assertSame([], $openIds(), $id);
                unlink($other);
            }
            self::assertSame(['finding.2026-09-19.001'], $openIds());

            $updated = $notes->publish($root, $this->draft('finding.2026-09-19.001', [$proof]), $base);
            self::assertSame($note->id, $updated->id);
            self::assertSame([], $openIds(), 'The note is delivered now.');

            file_put_contents($base . '/tests/ProofTest.php', "<?php // changed\n");
            self::assertSame(LearningNoteEvidenceState::REVIEW_NEEDED, $notes->activeProjections($root, $base)[0]->evidenceState);
            self::assertSame([], $openIds(), 'The lesson is in doubt while its evidence needs a review.');
        } finally {
            $this->removeDirectory($base);
        }
    }

    public function testARetiredNoteWithoutRepositoryEvidenceStillSettlesItsFinding(): void
    {
        $base = sys_get_temp_dir() . '/learning-catalog-open-' . bin2hex(random_bytes(6));
        $root = $base . '/learning';

        try {
            $this->writeFinding($root, 1, 'noted');
            $notes = new LearningNoteService();
            $notes->retire($root, $notes->publish($root, $this->draft('finding.2026-09-19.001'), $base)->id, 'The cause was removed.');

            self::assertSame([], (new LearningCatalog($root))->openValidatedFindings());
        } finally {
            $this->removeDirectory($base);
        }
    }

    #[DataProvider('statesOfACorrection')]
    public function testAConfirmedCorrectionKeepsTheOldFindingClosed(string $status, string $validationStatus, bool $closesTheOldOne): void
    {
        $base = sys_get_temp_dir() . '/learning-catalog-open-' . bin2hex(random_bytes(6));
        $root = $base . '/learning';

        try {
            $this->writeFinding($root, 1, 'wrong');
            $this->writeFinding($root, 2, 'right', $status, [
                'supersedes_findings' => ['finding.2026-09-19.001'],
                'validation_status' => $validationStatus,
                'validated_conclusion' => $validationStatus === 'validated' ? 'Conclusion right.' : null,
            ]);

            $open = array_map(static fn (FindingProjection $finding): string => $finding->id, (new LearningCatalog($root))->openValidatedFindings());

            self::assertSame(!$closesTheOldOne, in_array('finding.2026-09-19.001', $open, true));
            self::assertSame($status === 'validated', in_array('finding.2026-09-19.002', $open, true));
        } finally {
            $this->removeDirectory($base);
        }
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function statesOfACorrection(): iterable
    {
        yield 'validated' => ['validated', 'validated', true];
        yield 'consolidated' => ['consolidated', 'validated', true];
        yield 'archived after it was confirmed' => ['archived', 'validated', true];
        yield 'superseded after it was confirmed' => ['superseded', 'validated', true];
        yield 'candidate' => ['candidate', 'unverified', false];
        yield 'archived without a confirmation' => ['archived', 'unverified', false];
        yield 'superseded after it was refuted' => ['superseded', 'invalidated', false];
        yield 'invalidated' => ['invalidated', 'invalidated', false];
        yield 'rejected' => ['rejected', 'validated', false];
    }

    public function testNeitherHistoryNorAnEditedGuidanceFileStopsOpenValidatedFindings(): void
    {
        $base = sys_get_temp_dir() . '/learning-catalog-open-' . bin2hex(random_bytes(6));
        $root = $base . '/learning';

        try {
            $this->writeFinding($root, 1, 'open', changes: ['task_id' => '#124']);
            // Its target MEMORY.md does not exist, as after any change to a guidance file.
            $this->writeFinding($root, 2, 'applied', changes: ['task_id' => '#124']);
            $this->writeProposal($root, '002', 'finding.2026-09-19.002', 'applied');
            mkdir($root . '/history', 0777, true);
            file_put_contents($root . '/history/recall-selections.jsonl', "not json\n");

            $open = (new LearningCatalog($root, taskIdPattern: '/^#\d+$/D'))->openValidatedFindings();

            self::assertSame(['finding.2026-09-19.001'], array_map(static fn (FindingProjection $finding): string => $finding->id, $open));
        } finally {
            $this->removeDirectory($base);
        }
    }

    public function testAProposalWhoseStatusOrIdIsAmbiguousIsRefused(): void
    {
        $base = sys_get_temp_dir() . '/learning-catalog-open-' . bin2hex(random_bytes(6));
        $root = $base . '/learning';

        try {
            $this->writeFinding($root, 1, 'open');
            $this->writeProposal($root, '001', 'finding.2026-09-19.001', 'candidate');
            $file = $root . '/proposals/candidate/proposal.2026-09-19.001.json';
            copy($file, $root . '/proposals/candidate/copy.json');
            $messages = [];
            foreach (['duplicate', 'wrong directory'] as $case) {
                try {
                    (new LearningCatalog($root))->openValidatedFindings();
                } catch (ValidationException $exception) {
                    $messages[$case] = $exception->getMessage();
                }
                unlink($root . '/proposals/candidate/copy.json');
                if ($case === 'duplicate') {
                    mkdir($root . '/proposals/applied', 0777, true);
                    rename($file, $root . '/proposals/applied/proposal.2026-09-19.001.json');
                    touch($root . '/proposals/candidate/copy.json');
                }
            }

            self::assertStringContainsString('duplicate proposal ID', $messages['duplicate'] ?? '');
            self::assertStringContainsString('status', $messages['wrong directory'] ?? '');
        } finally {
            $this->removeDirectory($base);
        }
    }

    public function testADamagedRetiredNoteOnlyStopsTheReadThatNeedsIt(): void
    {
        $base = sys_get_temp_dir() . '/learning-catalog-open-' . bin2hex(random_bytes(6));
        $root = $base . '/learning';

        try {
            $this->writeFinding($root, 1, 'open');
            mkdir($root . '/notes/retired', 0777, true);
            file_put_contents($root . '/notes/retired/learning-note.2026-09-19.aaaaaa.json', '{');

            $snapshot = (new LearningCatalog($root))->snapshot();
            self::assertCount(1, $snapshot->findings());

            $this->expectException(ValidationException::class);
            $snapshot->openValidatedFindings();
        } finally {
            $this->removeDirectory($base);
        }
    }

    public function testCatalogReadsDoNotMutateLearningRoot(): void
    {
        $before = $this->snapshot($this->root);
        $catalog = new LearningCatalog($this->root);

        $catalog->overview();
        $catalog->findings();
        $catalog->proposals();
        $catalog->finding('finding.2026-06-08.001');
        $catalog->proposal('proposal.2026-06-08.002');
        $catalog->guidance('proposal.2026-06-08.001');
        $catalog->forTask('PROJECT-1234');

        self::assertSame($before, $this->snapshot($this->root));
    }

    public function testSnapshotAnswersLikeTheLiveCatalog(): void
    {
        $live = new LearningCatalog($this->root);
        $snapshot = $live->snapshot();

        self::assertEquals($live->overview(), $snapshot->overview());
        self::assertEquals($live->findings(), $snapshot->findings());
        self::assertEquals($live->proposals('approved'), $snapshot->proposals('approved'));
        self::assertEquals($live->finding('finding.2026-06-08.001'), $snapshot->finding('finding.2026-06-08.001'));
        self::assertEquals($live->proposal('proposal.2026-06-08.001'), $snapshot->proposal('proposal.2026-06-08.001'));
        self::assertEquals($live->guidance('proposal.2026-06-08.001'), $snapshot->guidance('proposal.2026-06-08.001'));
    }

    public function testSnapshotKeepsItsMomentWhileTheLiveCatalogSeesChanges(): void
    {
        $copy = sys_get_temp_dir() . '/learning-catalog-snapshot-' . bin2hex(random_bytes(6));
        exec('cp -R ' . escapeshellarg($this->root) . ' ' . escapeshellarg($copy), $output, $exitCode);
        self::assertSame(0, $exitCode);
        try {
            $live = new LearningCatalog($copy);
            $snapshot = $live->snapshot();
            $before = $snapshot->overview();
            self::assertNotNull($snapshot->finding('finding.2026-06-08.002'));

            $this->removeDirectory($copy);

            self::assertEquals($before, $snapshot->overview());
            self::assertNotNull($snapshot->finding('finding.2026-06-08.002'));
            self::assertNull($live->snapshot()->finding('finding.2026-06-08.002'));
        } finally {
            if (is_dir($copy)) {
                $this->removeDirectory($copy);
            }
        }
    }

    public function testCorpusAnalyticsReturnsAggregatedResult(): void
    {
        $catalog = new LearningCatalog($this->root);
        $analytics = $catalog->corpusAnalytics();

        self::assertGreaterThanOrEqual(2, $analytics->summary['total_findings']);
        self::assertGreaterThanOrEqual(2, $analytics->summary['total_proposals']);
        self::assertNotEmpty($analytics->cohorts);
        self::assertArrayHasKey('terminal_proposals', $analytics->lifecycleBreakdown);
        self::assertArrayHasKey('findings_per_proposal_distribution', $analytics->consolidation);
    }

    /** @param array<string, mixed> $changes */
    private function writeFinding(string $root, int $number, string $name, string $status = 'validated', array $changes = []): void
    {
        $id = sprintf('finding.2026-09-19.%03d', $number);
        $this->writeJson($root . '/findings/' . $status . '/' . $id . '.json', [
            'id' => $id,
            'task_id' => 'GH-124',
            'session' => 'session_GH-124',
            'created_at' => '2026-09-19T03:00:00+00:00',
            'created_by' => 'test',
            'scope' => ['src/'],
            'observation' => 'Observed ' . $name . '.',
            'evidence' => [['type' => 'manual_verification', 'summary' => 'Reproduced.']],
            'hypothesis' => 'Cause ' . $name . '.',
            'validated_conclusion' => $status === 'validated' ? 'Conclusion ' . $name . '.' : null,
            'confidence' => 'high',
            'validation_status' => $status === 'validated' ? 'validated' : 'unverified',
            'status' => $status,
            'sensitivity' => 'public',
            'classification' => 'ADD_LEARNING_NOTE',
            'pattern_key' => 'workflow.' . $name,
            'validation_case' => ['given' => 'A task.', 'when' => 'It matters.', 'then' => 'Use it.'],
            ...$changes,
        ]);
    }

    private function writeProposal(string $root, string $suffix, string $findingId, string $status): void
    {
        $id = 'proposal.2026-09-19.' . $suffix;
        $this->writeJson($root . '/proposals/' . $status . '/' . $id . '.json', [
            'id' => $id,
            'created_at' => '2026-09-19T12:00:00+00:00',
            'action' => $status === 'rejected' ? 'REJECT' : 'ADD',
            'target_type' => 'memory',
            'target' => 'MEMORY.md',
            'scope' => ['src/'],
            'source_findings' => [$findingId],
            'old' => $status === 'rejected' ? 'Too broad rule ' . $suffix . '.' : null,
            'new' => $status === 'rejected' ? null : 'Rule ' . $suffix . '.',
            'reason' => 'Reason ' . $suffix . '.',
            'boundary' => 'Only this case.',
            'validation' => ['Run the package PHPUnit suite.'],
            'status' => $status,
            'proposed_by' => 'agent_alpha',
            'approved_by' => $status === 'approved' ? 'maintainer' : null,
            'approved_at' => $status === 'approved' ? '2026-09-19T13:00:00+00:00' : null,
        ]);
    }

    /** @param array<string, mixed> $data */
    private function writeJson(string $file, array $data): void
    {
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    }

    /** @param list<LearningNoteRepositoryEvidence> $repositoryEvidence */
    private function draft(string $findingId, array $repositoryEvidence = []): LearningNoteDraft
    {
        return new LearningNoteDraft(
            sourceFindings: [$findingId],
            sourceProposals: [],
            tags: ['workflow'],
            repositoryEvidence: $repositoryEvidence,
            content: new LearningNoteContent(
                title: 'Precedent',
                context: 'A solved case exists.',
                guidance: 'Reuse the solved case when relevant.',
                whyItWorks: 'It preserves bounded prior evidence.',
                whenToApply: 'On related work.',
                whenNotToApply: 'When current evidence conflicts.',
                verification: 'Inspect current evidence and source lineage.',
            ),
        );
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . '/' . $file;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }

    /** @return array<string, string> */
    private function snapshot(string $root): array
    {
        $snapshot = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile()) {
                continue;
            }
            $path = $file->getPathname();
            $contents = file_get_contents($path);
            self::assertIsString($contents);
            $snapshot[substr($path, strlen($root) + 1)] = hash('sha256', $contents);
        }
        ksort($snapshot, SORT_STRING);

        return $snapshot;
    }
}
