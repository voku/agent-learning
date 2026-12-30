<?php

declare(strict_types=1);

namespace voku\AgentLearning\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLearning\GuidanceOutcomeEventRepository;
use voku\AgentLearning\OutcomeHistoryMigration;
use voku\AgentLearning\OutcomeRepository;
use voku\AgentLearning\ValidationException;

final class OutcomeHistoryMigrationTest extends TestCase
{
    // The spaces show that a line is moved as it is, not decoded and written again.
    private const string SUMMARY = '{"id": "outcome.2026-06-20.001", "task_id": "PROJECT-1", "guidance_used": ["skill.a"], "helpful": ["skill.a"], "result": "successful"}';
    private const string EVENT = '{"schema_version":"1.0","id":"guidance-outcome.2026-06-20.002","compilation_id":"compilation.PROJECT-1.001","task_id":"PROJECT-1","guidance_id":"skill.a","outcome":"helpful","applied":true,"comment":"ok","commit":"abc","recorded_by":"lars","recorded_at":"2026-06-20T12:00:00+00:00"}';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-learning-migration-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/history', 0o777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testBothRepositoriesRefuseASummaryAndNameTheCommand(): void
    {
        $this->history(self::EVENT, self::SUMMARY);

        foreach ([new OutcomeRepository(), new GuidanceOutcomeEventRepository()] as $repository) {
            try {
                $repository instanceof OutcomeRepository ? $repository->loadAll($this->root) : $repository->load($this->root);
                self::fail('A summary must not be left out silently.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('agent-learning migrate', $exception->getMessage());
            }
        }
    }

    public function testSummariesMoveUnchangedAndEventsStay(): void
    {
        $this->history(self::SUMMARY, self::EVENT);
        $migration = new OutcomeHistoryMigration();
        $before = file_get_contents($this->root . '/history/outcomes.jsonl');

        self::assertSame('move-records', $migration->plan($this->root)[0]['kind'] ?? null);
        self::assertSame($before, file_get_contents($this->root . '/history/outcomes.jsonl'), 'A plan writes nothing.');

        $migration->apply($this->root);

        self::assertSame(self::EVENT . "\n", file_get_contents($this->root . '/history/outcomes.jsonl'));
        self::assertSame(self::SUMMARY . "\n", file_get_contents($this->root . '/history/outcome-summaries.jsonl'));
        self::assertCount(1, (new OutcomeRepository())->loadAll($this->root));
        self::assertSame([], $migration->plan($this->root));
        self::assertSame([], $migration->apply($this->root), 'A second run has nothing to do.');
    }

    public function testGuidanceThatASummaryCalledHarmfulIsNamed(): void
    {
        $this->history(str_replace('"helpful"', '"harmful"', self::SUMMARY), self::SUMMARY);

        self::assertSame(
            '2 session summaries of an earlier version; they called this guidance harmful, review it: skill.a',
            (new OutcomeHistoryMigration())->plan($this->root)[0]['reason'] ?? null,
        );
    }

    public function testAnInterruptedRunIsFinishedWithoutArchivingALineTwice(): void
    {
        $second = str_replace('.001"', '.003"', self::SUMMARY);
        $this->history(self::SUMMARY, $second);
        file_put_contents($this->root . '/history/outcome-summaries.jsonl', self::SUMMARY . "\n");

        (new OutcomeHistoryMigration())->apply($this->root);

        self::assertSame(self::SUMMARY . "\n" . $second . "\n", file_get_contents($this->root . '/history/outcome-summaries.jsonl'));
        self::assertSame('', file_get_contents($this->root . '/history/outcomes.jsonl'));
    }

    public function testAnotherHistoryFileIsMigratedWithTheCommandThatTheErrorNames(): void
    {
        $path = $this->root . '/history/custom.jsonl';
        file_put_contents($path, self::SUMMARY . "\n" . self::EVENT . "\n");

        try {
            (new GuidanceOutcomeEventRepository())->load($this->root, $path);
            self::fail('A summary must not be left out silently.');
        } catch (ValidationException $exception) {
            self::assertStringContainsString('agent-learning migrate --outcome-history ' . $path, $exception->getMessage());
        }

        self::assertSame([], (new OutcomeHistoryMigration())->plan($this->root));
        [$exit, $applied] = $this->migrate('--outcome-history', 'history/custom.jsonl');

        self::assertSame([0, true], [$exit, $applied['applied']]);
        self::assertCount(1, (new GuidanceOutcomeEventRepository())->load($this->root, $path));
        self::assertSame(self::SUMMARY . "\n", file_get_contents($this->root . '/history/outcome-summaries.jsonl'));
    }

    public function testTheArchiveIsNoMoreReadableThanTheHistory(): void
    {
        $this->history(self::SUMMARY);
        chmod($this->root . '/history/outcomes.jsonl', 0o600);

        (new OutcomeHistoryMigration())->apply($this->root);

        clearstatcache();
        self::assertSame(0o600, fileperms($this->root . '/history/outcome-summaries.jsonl') & 0o777);
        self::assertSame(0o600, fileperms($this->root . '/history/outcomes.jsonl') & 0o777);
    }

    public function testNothingIsNeededWithoutAHistory(): void
    {
        self::assertSame([], (new OutcomeHistoryMigration())->apply($this->root));
        self::assertDirectoryIsReadable($this->root . '/history');
        self::assertSame(['.', '..'], scandir($this->root . '/history'));
    }

    public function testTheCommandChecksThenMigrates(): void
    {
        $this->history(self::SUMMARY);

        [$exit, $check] = $this->migrate('--check');
        self::assertSame(1, $exit);
        self::assertSame('learning-migration', $check['type']);
        self::assertSame([true, false], [$check['needed'], $check['applied']]);

        [$exit, $applied] = $this->migrate();
        self::assertSame([0, true], [$exit, $applied['applied']]);

        [$exit, $again] = $this->migrate('--check');
        self::assertSame([0, false], [$exit, $again['needed']]);
    }

    /** @return array{int, array<mixed>} */
    private function migrate(string ...$options): array
    {
        $command = [PHP_BINARY, __DIR__ . '/../bin/agent-learning', 'migrate', '--root', $this->root, '--format', 'json', ...$options];
        exec(implode(' ', array_map(escapeshellarg(...), $command)), $output, $exit);
        $decoded = json_decode(implode("\n", $output), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return [$exit, $decoded];
    }

    private function history(string ...$lines): void
    {
        file_put_contents($this->root . '/history/outcomes.jsonl', implode("\n", $lines) . "\n");
    }
}
