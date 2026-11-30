<?php

declare(strict_types=1);

namespace voku\AgentLearning\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use voku\AgentLearning\LearningLineageProjectionUnavailable;
use voku\AgentLearning\LearningLineageService;
use voku\AgentLearning\LearningNote;
use voku\AgentLearning\LearningNoteContent;
use voku\AgentLearning\LearningNoteRepository;
use voku\AgentLearning\LearningNoteStatus;
use voku\AgentLearning\Lineage\LearningLineageProjector;
use voku\AgentLearning\ValidationCase;

final class LearningLineageServiceTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-learning-lineage-' . bin2hex(random_bytes(6));
        $this->copyDirectory(__DIR__ . '/fixtures/project', $this->root);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testRebuildAndQueryAreDeterministicOwnerProjections(): void
    {
        $service = new LearningLineageService();
        $service->rebuild($this->root);
        $service->verifyCurrent($this->root);

        $first = $service->lineage($this->root, 'proposal.2026-06-08.001');
        self::assertSame(['finding.2026-06-08.001'], $first->identityIds);
        self::assertSame(
            [
                'proposal.2026-06-08.001' => 0,
                'finding.2026-06-08.001' => 1,
            ],
            $first->depthByIdentityId,
        );
        self::assertCount(1, $first->relations);
        self::assertSame(LearningLineageProjector::PROPOSAL_FROM_FINDING, $first->relations[0]->kind);
        self::assertSame('finding.2026-06-08.001', $first->relations[0]->sourceId);
        self::assertSame('proposal.2026-06-08.001', $first->relations[0]->targetId);
        self::assertFalse($first->truncated);

        $service->rebuild($this->root);
        $service->verifyCurrent($this->root);
        self::assertSame(
            $first->toArray(),
            $service->lineage($this->root, 'proposal.2026-06-08.001')->toArray(),
        );
    }

    public function testTaskPrecedentsUseBoundedLineageAndPointReadOnlySelectedActiveNotes(): void
    {
        $note = new LearningNote(
            id: 'learning-note.2026-09-07.abcdef',
            patternKey: 'project.cli_bootstrap',
            status: LearningNoteStatus::ACTIVE,
            scope: ['src/'],
            tags: ['packaging'],
            sourceFindings: ['finding.2026-06-08.001'],
            sourceProposals: [],
            validationCase: new ValidationCase('Given.', 'When.', 'Then.'),
            repositoryEvidence: [],
            content: new LearningNoteContent(
                title: 'Keep installed CLI bootstrap portable',
                context: 'Composer-installed consumers need a supported bootstrap path.',
                guidance: 'Resolve package and consumer autoloaders through the supported owner path.',
                whyItWorks: 'The package remains usable both standalone and when installed.',
                whenToApply: 'When changing an installed CLI entrypoint.',
                whenNotToApply: 'When no packaged executable is involved.',
                verification: 'Run the clean installed consumer.',
            ),
            createdAt: '2026-09-07T00:00:00+00:00',
            updatedAt: '2026-09-07T00:00:00+00:00',
        );
        (new LearningNoteRepository())->publish($this->root, $note);

        $service = new LearningLineageService();
        $service->rebuild($this->root, $this->root);

        $retiredDirectory = $this->root . '/notes/retired';
        self::assertTrue(is_dir($retiredDirectory) || mkdir($retiredDirectory, 0o775, true));
        self::assertNotFalse(file_put_contents($retiredDirectory . '/malformed.json', '{not-json'));

        $result = $service->precedentsForTask(
            $this->root,
            'PROJECT-1234',
            projectRoot: $this->root,
            maximumRelatedIdentities: 10,
        );

        self::assertSame('PROJECT-1234', $result->taskId);
        self::assertCount(1, $result->precedents);
        self::assertSame($note->id, $result->precedents[0]->id);
        self::assertSame('no_hashable_repository_evidence', $result->precedents[0]->evidenceState->value);
        self::assertContains('finding.2026-06-08.001', $result->lineage->identityIds);
        self::assertContains($note->id, $result->lineage->identityIds);
        self::assertContains(
            LearningLineageProjector::FINDING_FROM_TASK,
            array_map(static fn ($relation): string => $relation->kind, $result->lineage->relations),
        );
        self::assertFalse($result->lineage->truncated);
    }

    public function testTaskPrecedentsIncludeActiveNotesWhenTaskHasNoDirectLineage(): void
    {
        $note = new LearningNote(
            id: 'learning-note.2026-09-07.abcdef',
            patternKey: 'project.cli_bootstrap',
            status: LearningNoteStatus::ACTIVE,
            scope: ['src/'],
            tags: ['packaging'],
            sourceFindings: ['finding.2026-06-08.001'],
            sourceProposals: [],
            validationCase: new ValidationCase('Given.', 'When.', 'Then.'),
            repositoryEvidence: [],
            content: new LearningNoteContent(
                title: 'Keep installed CLI bootstrap portable',
                context: 'Composer-installed consumers need a supported bootstrap path.',
                guidance: 'Resolve package and consumer autoloaders through the supported owner path.',
                whyItWorks: 'The package remains usable both standalone and when installed.',
                whenToApply: 'When changing an installed CLI entrypoint.',
                whenNotToApply: 'When no packaged executable is involved.',
                verification: 'Run the clean installed consumer.',
            ),
            createdAt: '2026-09-07T00:00:00+00:00',
            updatedAt: '2026-09-07T00:00:00+00:00',
        );
        (new LearningNoteRepository())->publish($this->root, $note);

        $service = new LearningLineageService();
        $service->rebuild($this->root, $this->root);

        $result = $service->precedentsForTask(
            $this->root,
            'NEW-TASK-999',
            projectRoot: $this->root,
            maximumRelatedIdentities: 10,
        );

        self::assertSame('NEW-TASK-999', $result->taskId);
        self::assertCount(1, $result->precedents);
        self::assertSame($note->id, $result->precedents[0]->id);
        self::assertSame([], $result->lineage->identityIds);
        self::assertSame(['NEW-TASK-999' => 0], $result->lineage->depthByIdentityId);
        self::assertSame([], $result->lineage->relations);
        self::assertFalse($result->lineage->truncated);
    }

    public function testTaskPrecedentQueryReturnsBoundedEmptyObservationWithoutLineageSources(): void
    {
        $root = sys_get_temp_dir() . '/agent-learning-lineage-empty-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($root, 0o775, true));

        try {
            $result = (new LearningLineageService())->precedentsForTask(
                $root,
                'EMPTY-123',
                maximumRelatedIdentities: 10,
            );

            self::assertSame('EMPTY-123', $result->taskId);
            self::assertSame([], $result->precedents);
            self::assertSame('EMPTY-123', $result->lineage->identityId);
            self::assertSame([], $result->lineage->identityIds);
            self::assertSame(['EMPTY-123' => 0], $result->lineage->depthByIdentityId);
            self::assertSame([], $result->lineage->relations);
            self::assertSame(3, $result->lineage->maximumDepth);
            self::assertSame(10, $result->lineage->maximumResults);
            self::assertFalse($result->lineage->truncated);
            self::assertFileDoesNotExist($root . '/.derived/lineage/graph.sqlite');
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testTaskPrecedentQueryReturnsBoundedEmptyObservationWhenRootDirectoryDoesNotExist(): void
    {
        $root = sys_get_temp_dir() . '/agent-learning-lineage-nonexistent-' . bin2hex(random_bytes(6));
        self::assertDirectoryDoesNotExist($root);

        $result = (new LearningLineageService())->precedentsForTask(
            $root,
            'EMPTY-456',
            maximumRelatedIdentities: 10,
        );

        self::assertSame('EMPTY-456', $result->taskId);
        self::assertSame([], $result->precedents);
        self::assertSame('EMPTY-456', $result->lineage->identityId);
        self::assertSame([], $result->lineage->identityIds);
        self::assertSame(['EMPTY-456' => 0], $result->lineage->depthByIdentityId);
        self::assertSame([], $result->lineage->relations);
        self::assertSame(3, $result->lineage->maximumDepth);
        self::assertSame(10, $result->lineage->maximumResults);
        self::assertFalse($result->lineage->truncated);
        self::assertDirectoryDoesNotExist($root);
    }

    /**
     * Was: a missing graph failed the read.
     *
     * The graph is a projection of durable Learning records, so a read can rebuild it
     * rather than asking the caller to repair this package's own cache.
     * `verifyCurrent()` keeps refusing - see
     * LearningLineageSelfHealingReadTest::testVerifyCurrentStillReportsStalenessInsteadOfRepairingIt.
     */
    public function testAMissingGraphIsRebuiltByTheReadThatNeedsIt(): void
    {
        $result = (new LearningLineageService())->precedentsForTask($this->root, 'PROJECT-1234');

        self::assertSame('PROJECT-1234', $result->taskId);
    }

    public function testChangedOwnerStateIsRebuiltByTheReadRatherThanRejected(): void
    {
        $service = new LearningLineageService();
        $service->rebuild($this->root);

        $path = $this->root . '/findings/validated/finding.2026-06-08.001.json';
        $content = file_get_contents($path);
        self::assertIsString($content);
        self::assertNotFalse(file_put_contents($path, $content . "\n"));

        $result = $service->lineage($this->root, 'proposal.2026-06-08.001');

        self::assertSame(['finding.2026-06-08.001'], $result->identityIds);
        // The rebuild the read performed is a real one, not a revision stamp.
        $service->verifyCurrent($this->root);
    }

    public function testCyclicOwnerRelationsRemainBoundedAndReportTruncation(): void
    {
        $this->addConflict(
            $this->root . '/proposals/approved/proposal.2026-06-08.001.json',
            'proposal.2026-06-08.002',
        );
        $this->addConflict(
            $this->root . '/proposals/rejected/proposal.2026-06-08.002.json',
            'proposal.2026-06-08.001',
        );

        $service = new LearningLineageService();
        $service->rebuild($this->root);

        $complete = $service->lineage(
            $this->root,
            'proposal.2026-06-08.001',
            maximumDepth: 8,
            maximumResults: 10,
        );
        self::assertContains('proposal.2026-06-08.002', $complete->identityIds);
        self::assertContains('finding.2026-06-08.001', $complete->identityIds);
        self::assertContains('finding.2026-06-08.002', $complete->identityIds);
        self::assertCount(3, $complete->identityIds);
        self::assertFalse($complete->truncated);

        $limited = $service->lineage(
            $this->root,
            'proposal.2026-06-08.001',
            maximumDepth: 8,
            maximumResults: 1,
        );
        self::assertCount(1, $limited->identityIds);
        self::assertTrue($limited->truncated);
    }

    public function testLineageLimitsAreExplicitlyBounded(): void
    {
        $service = new LearningLineageService();
        $service->rebuild($this->root);

        try {
            $service->lineage($this->root, 'proposal.2026-06-08.001', maximumDepth: 9);
            self::fail('Expected an explicit maximum-depth refusal.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('between 1 and 8', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('between 1 and 500');
        $service->lineage($this->root, 'proposal.2026-06-08.001', maximumResults: 501);
    }

    public function testRebuildWritesADerivedIgnoreFileThatIgnoresEverythingBelowIt(): void
    {
        $service = new LearningLineageService();
        $service->rebuild($this->root);

        $ignore = $this->root . '/.derived/.gitignore';
        self::assertSame("*\n", file_get_contents($ignore));

        $service->rebuild($this->root);

        self::assertSame("*\n", file_get_contents($ignore));
        self::assertSame(['.gitignore', 'lineage'], $this->directoryEntries($this->root . '/.derived'));
    }

    public function testRebuildKeepsAnExistingDerivedIgnoreFileByteIdentical(): void
    {
        $ignore = $this->root . '/.derived/.gitignore';
        self::assertTrue(mkdir(dirname($ignore), 0o775, true));
        $userContent = "# kept by the user\ngraph.sqlite\n!keep.txt";
        self::assertNotFalse(file_put_contents($ignore, $userContent));

        (new LearningLineageService())->rebuild($this->root);

        self::assertSame($userContent, file_get_contents($ignore));
        self::assertFileExists($this->root . '/.derived/lineage/graph.sqlite');
    }

    public function testRebuildFailsClosedWhenTheDerivedIgnoreFileCannotBeWritten(): void
    {
        // A directory at the path blocks the write even for a privileged test user.
        $ignore = $this->root . '/.derived/.gitignore';
        self::assertTrue(mkdir($ignore, 0o775, true));

        try {
            (new LearningLineageService())->rebuild($this->root);
            self::fail('Expected rebuild() to refuse when the derived ignore file cannot be written.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'Unable to write Learning derived ignore file: ' . realpath($this->root) . '/.derived/.gitignore',
                $exception->getMessage(),
            );
        }

        self::assertFileDoesNotExist($this->root . '/.derived/lineage/graph.sqlite');
        self::assertSame(['.gitignore', 'lineage'], $this->directoryEntries($this->root . '/.derived'));
        self::assertSame([], $this->directoryEntries($this->root . '/.derived/lineage'));
    }

    public function testObservingReadsDoNotCreateTheDerivedDirectory(): void
    {
        $service = new LearningLineageService();

        try {
            $service->lineage($this->root, 'proposal.2026-06-08.001', repairProjection: false);
            self::fail('Expected an absent projection to be reported.');
        } catch (LearningLineageProjectionUnavailable) {
        }
        try {
            $service->precedentsForTask($this->root, 'PROJECT-1234', repairProjection: false);
            self::fail('Expected an absent projection to be reported.');
        } catch (LearningLineageProjectionUnavailable) {
        }

        self::assertDirectoryDoesNotExist($this->root . '/.derived');
    }

    public function testGitReportsNothingBelowTheDerivedDirectoryAfterARebuild(): void
    {
        $this->git('init', '--quiet');

        (new LearningLineageService())->rebuild($this->root);

        $status = $this->git('status', '--porcelain', '--untracked-files=all');
        self::assertStringContainsString('findings/', $status, 'The fixture records must stay visible to Git.');
        self::assertStringNotContainsString('.derived', $status);
    }

    private function git(string ...$arguments): string
    {
        $command = ['git', '-C', $this->root, ...array_values($arguments)];
        $environment = getenv();
        foreach (['GIT_DIR', 'GIT_WORK_TREE', 'GIT_INDEX_FILE'] as $name) {
            unset($environment[$name]);
        }
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), 'git ' . implode(' ', $arguments) . ' failed: ' . $error);
        self::assertIsString($output);

        return $output;
    }

    /** @return list<string> */
    private function directoryEntries(string $directory): array
    {
        $entries = scandir($directory);
        self::assertIsArray($entries);

        return array_values(array_diff($entries, ['.', '..']));
    }

    private function addConflict(string $path, string $proposalId): void
    {
        $raw = file_get_contents($path);
        self::assertIsString($raw);
        $record = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($record);
        $record['conflicts_with'] = [$proposalId];
        $encoded = json_encode(
            $record,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
        self::assertNotFalse(file_put_contents($path, $encoded . "\n"));
    }

    private function copyDirectory(string $source, string $target): void
    {
        if (!is_dir($target) && !mkdir($target, 0o775, true) && !is_dir($target)) {
            self::fail('Unable to create test directory: ' . $target);
        }

        $entries = scandir($source);
        if ($entries === false) {
            self::fail('Unable to scan fixture directory: ' . $source);
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $sourcePath = $source . '/' . $entry;
            $targetPath = $target . '/' . $entry;
            if (is_dir($sourcePath)) {
                $this->copyDirectory($sourcePath, $targetPath);
                continue;
            }

            self::assertTrue(copy($sourcePath, $targetPath), 'Unable to copy fixture: ' . $sourcePath);
        }
    }

    private function removeDirectory(string $root): void
    {
        if (!is_dir($root)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo) {
                continue;
            }
            if ($file->isDir()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($root);
    }
}
