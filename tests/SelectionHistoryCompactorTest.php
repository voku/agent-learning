<?php

declare(strict_types=1);

namespace voku\AgentLearning\Tests;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLearning\GuidanceOutcomeEventRepository;
use voku\AgentLearning\GuidanceUsageProjector;
use voku\AgentLearning\RecallSelectionEvent;
use voku\AgentLearning\RecallSelectionEventRepository;
use voku\AgentLearning\SelectionHistoryCompactor;
use voku\AgentLearning\ValidationException;

final class SelectionHistoryCompactorTest extends TestCase
{
    private string $root;
    private string $path;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/selection-compact-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/history', 0o777, true);
        $this->path = $this->root . '/history/recall-selections.jsonl';
        $this->now = new DateTimeImmutable('2026-06-10T12:00:00+00:00', new DateTimeZone('UTC'));
        $files = ['src/Auth/UserService.php', 'src/Auth/LoginService.php'];
        $lines = [
            // Compilation A: selected, eligible but not selected, excluded for two reasons and two types.
            $this->event('2026-06-01.001', 'compilation.A', 'TASK-A', 'proposal.a', 'memory', true, true, 'scope_overlap', null, $files, ['outcome_withheld_reason' => 'not judged in this task']),
            $this->event('2026-06-01.002', 'compilation.A', 'TASK-A', 'proposal.b', 'skill', true, false, null, 'budget', $files),
            $this->event('2026-06-01.003', 'compilation.A', 'TASK-A', 'proposal.c', 'memory', false, false, null, 'no_scope_overlap', $files),
            $this->event('2026-06-01.004', 'compilation.A', 'TASK-A', 'proposal.d', 'skill', false, false, null, 'no_scope_overlap', $files),
            $this->event('2026-06-01.005', 'compilation.A', 'TASK-A', 'proposal.e', 'memory', false, false, null, 'no_scope_overlap', $files),
            $this->event('2026-06-01.006', 'compilation.A', 'TASK-A', 'proposal.f', 'memory', false, false, null, 'stale', $files),
            // Excluded, but with task files of its own: it stays a full entry.
            $this->event('2026-06-01.007', 'compilation.A', 'TASK-A', 'proposal.g', 'memory', false, false, null, 'no_scope_overlap', ['README.md']),
            // Compilation B: only excluded guidance.
            $this->event('2026-06-02.001', 'compilation.B', 'TASK-B', 'proposal.c', 'memory', false, false, null, 'no_scope_overlap', $files),
            $this->event('2026-06-02.002', 'compilation.B', 'TASK-B', 'proposal.d', 'skill', false, false, null, 'no_scope_overlap', $files),
            // An event with a field this version does not know: kept as it is.
            $this->event('2026-06-02.003', 'compilation.C', 'TASK-C', 'proposal.c', 'memory', false, false, null, 'no_scope_overlap', $files, ['note' => 'kept verbatim']),
            $this->event('2026-06-02.004', 'compilation.C', 'TASK-C', 'proposal.d', 'memory', false, false, null, 'no_scope_overlap', $files),
            // Yesterday and today: a writer may still be numbering these days, so they stay per event.
            $this->event('2026-06-09.001', 'compilation.D', 'TASK-D', 'proposal.c', 'memory', false, false, null, 'no_scope_overlap', $files),
            $this->event('2026-06-09.002', 'compilation.D', 'TASK-D', 'proposal.d', 'memory', false, false, null, 'no_scope_overlap', $files),
        ];
        file_put_contents($this->path, implode("\n", $lines) . "\n");
        file_put_contents($this->root . '/history/outcomes.jsonl', json_encode([
            'schema_version' => '1.0',
            'id' => 'guidance-outcome.2026-06-01.001',
            'compilation_id' => 'compilation.A',
            'task_id' => 'TASK-A',
            'guidance_id' => 'proposal.a',
            'outcome' => 'helpful',
            'applied' => true,
            'comment' => 'Used it.',
            'commit' => 'abc1234',
            'recorded_by' => 'agent',
            'recorded_at' => '2026-06-01T12:00:00+00:00',
        ], JSON_THROW_ON_ERROR) . "\n");
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/history/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($this->root . '/history');
        rmdir($this->root);
    }

    public function testCompactionKeepsEveryEventAndTheProjection(): void
    {
        $before = $this->events();
        $projection = $this->projection();

        $result = (new SelectionHistoryCompactor())->compact($this->root, true, $this->now);

        self::assertTrue($result->written);
        self::assertSame(3, $result->compilations, 'A, B and the one plain event of C; D is recent.');
        self::assertSame(10, $result->compactedEvents);
        self::assertSame(13, $result->events);
        self::assertSame(13, $result->linesBefore);
        self::assertSame(6, $result->linesAfter);
        self::assertSame((int) filesize($this->path), $result->bytesAfter);
        self::assertLessThan($result->bytesBefore, $result->bytesAfter);
        self::assertSame($before, $this->events(), 'Every event comes back field for field, its raw record included.');
        self::assertSame($projection, $this->projection());
        self::assertSame([], glob($this->root . '/history/*.compact-*'), 'No temporary file is left behind.');
    }

    public function testACompilationWhoseLinesAnotherLineInterruptsKeepsItsLines(): void
    {
        $files = ['src/Auth/UserService.php'];
        $interrupted = [
            $this->event('2026-06-03.001', 'compilation.E', 'TASK-E', 'proposal.c', 'memory', false, false, null, 'no_scope_overlap', $files),
            $this->event('2026-06-03.003', 'compilation.E', 'TASK-E', 'proposal.d', 'memory', false, false, null, 'no_scope_overlap', $files),
        ];
        file_put_contents($this->path, implode("\n", [
            $interrupted[0],
            $this->event('2026-06-03.002', 'compilation.F', 'TASK-F', 'proposal.c', 'memory', false, false, null, 'no_scope_overlap', $files),
            $interrupted[1],
        ]) . "\n", FILE_APPEND);
        $before = $this->events();

        $result = (new SelectionHistoryCompactor())->compact($this->root, true, $this->now);

        self::assertTrue($result->written);
        self::assertSame(4, $result->compilations, 'A, B, C and F; E is interrupted by F.');
        self::assertSame($before, $this->events(), 'The events keep their order.');
        $lines = explode("\n", (string) file_get_contents($this->path));
        foreach ($interrupted as $line) {
            self::assertContains($line, $lines);
        }
    }

    public function testACompilationRecordGroupsExcludedGuidanceByReasonAndTypeWithTheirEventIds(): void
    {
        (new SelectionHistoryCompactor())->compact($this->root, true, $this->now);

        $lines = file($this->path, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);
        $record = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('2.0', $record['schema_version']);
        self::assertSame('recall-compilation', $record['record_type']);
        self::assertSame('compilation.A', $record['compilation_id']);
        self::assertSame(['src/Auth/UserService.php', 'src/Auth/LoginService.php'], $record['task_files']);
        self::assertSame([
            'no_scope_overlap' => [
                'memory' => ['proposal.c' => 'recall-selection.2026-06-01.003', 'proposal.e' => 'recall-selection.2026-06-01.005'],
                'skill' => ['proposal.d' => 'recall-selection.2026-06-01.004'],
            ],
            'stale' => ['memory' => ['proposal.f' => 'recall-selection.2026-06-01.006']],
        ], $record['excluded']);
        self::assertSame(
            ['recall-selection.2026-06-01.001', 'recall-selection.2026-06-01.002', 'recall-selection.2026-06-01.007'],
            array_column($record['selections'], 'id'),
        );
        self::assertSame(['README.md'], $record['selections'][2]['task_files']);
        self::assertSame('not judged in this task', $record['selections'][0]['outcome_withheld_reason']);
        self::assertStringContainsString('"note":"kept verbatim"', $lines[2]);
        self::assertStringContainsString('recall-selection.2026-06-09.001', $lines[4]);
    }

    public function testDryRunWritesNothing(): void
    {
        $content = file_get_contents($this->path);

        $result = (new SelectionHistoryCompactor())->compact($this->root, false, $this->now);

        self::assertFalse($result->written);
        self::assertTrue($result->changed());
        self::assertGreaterThan(0, $result->savedBytes());
        self::assertSame($content, file_get_contents($this->path));
        self::assertSame([], glob($this->root . '/history/*.compact-*'));
    }

    public function testASecondCompactionChangesNothing(): void
    {
        (new SelectionHistoryCompactor())->compact($this->root, true, $this->now);
        $content = file_get_contents($this->path);

        $again = (new SelectionHistoryCompactor())->compact($this->root, true, $this->now);

        self::assertFalse($again->changed());
        self::assertSame(0, $again->compilations);
        self::assertSame($content, file_get_contents($this->path));
    }

    public function testCompactionRefusesWhileTheWriterHoldsTheHistoryLock(): void
    {
        $content = file_get_contents($this->path);
        $lock = fopen($this->root . '/history/.event-history.lock', 'c');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX));

        try {
            (new SelectionHistoryCompactor())->compact($this->root, true, $this->now);
            self::fail('Compaction must not run while the history is being written.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('being written', $exception->getMessage());
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        self::assertSame($content, file_get_contents($this->path));
    }

    public function testAnInvalidHistoryIsNotCompacted(): void
    {
        file_put_contents($this->path, $this->event('2026-06-01.001', 'compilation.A', 'TASK-A', 'proposal.a', 'nonsense', false, false, null, 'no_scope_overlap', []) . "\n", FILE_APPEND);
        $content = file_get_contents($this->path);

        try {
            (new SelectionHistoryCompactor())->compact($this->root, true, $this->now);
            self::fail('An invalid history must not be rewritten.');
        } catch (ValidationException) {
        }
        self::assertSame($content, file_get_contents($this->path));
    }

    public function testTheCliPreviewsAndCompacts(): void
    {
        $preview = $this->cli(['history-compact', '--root=' . $this->root, '--dry-run']);
        self::assertSame(0, $preview['exit'], $preview['stderr']);
        self::assertStringContainsString('Selection history previewed, nothing written:', $preview['stdout']);
        self::assertStringContainsString('lines=13->', $preview['stdout']);

        $run = $this->cli(['history-compact', '--root=' . $this->root]);
        self::assertSame(0, $run['exit'], $run['stderr']);
        self::assertStringContainsString('Selection history compacted:', $run['stdout']);
        self::assertStringContainsString('Run history-rebuild', $run['stdout']);

        $again = $this->cli(['history-compact', '--root=' . $this->root]);
        self::assertStringContainsString('Selection history unchanged', $again['stdout']);
    }

    /**
     * @param list<string> $files
     * @param array<string, string> $extra
     */
    private function event(
        string $sequence,
        string $compilation,
        string $task,
        string $guidance,
        string $type,
        bool $eligible,
        bool $selected,
        ?string $selectionReason,
        ?string $exclusionReason,
        array $files,
        array $extra = [],
    ): string {
        $day = substr($sequence, 0, 10);

        return json_encode([
            'schema_version' => '1.0',
            'id' => 'recall-selection.' . $sequence,
            'compilation_id' => $compilation,
            'task_id' => $task,
            'guidance_id' => $guidance,
            'guidance_type' => $type,
            'eligible' => $eligible,
            'selected' => $selected,
            'selection_reason' => $selectionReason,
            'exclusion_reason' => $exclusionReason,
            'task_files' => $files,
            'recorded_at' => $day . 'T10:00:00+00:00',
        ] + $extra, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /** @return list<array<string, mixed>> */
    private function events(): array
    {
        return array_map(static function (RecallSelectionEvent $event): array {
            $raw = $event->raw;
            ksort($raw);

            return ['raw' => $raw] + get_object_vars($event);
        }, (new RecallSelectionEventRepository())->load($this->root));
    }

    private function projection(): string
    {
        return serialize((new GuidanceUsageProjector())->project(
            (new RecallSelectionEventRepository())->load($this->root),
            (new GuidanceOutcomeEventRepository())->load($this->root),
        ));
    }

    /**
     * @param list<string> $arguments
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function cli(array $arguments): array
    {
        $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/agent-learning', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
