<?php

declare(strict_types=1);

namespace voku\AgentLearning\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLearning\RecallSelectionEventParser;
use voku\AgentLearning\RecallSelectionEventRepository;
use voku\AgentLearning\ValidationException;

final class RecallCompilationRecordTest extends TestCase
{
    public function testACompilationRecordStandsForEachOfItsEvents(): void
    {
        $events = (new RecallSelectionEventParser())->parseLine(self::validRecord(), 'history/recall-selections.jsonl', 1);

        self::assertSame(['recall-selection.2026-06-01.001', 'recall-selection.2026-06-01.002'], array_map(static fn ($event) => $event->id, $events));
        self::assertTrue($events[0]->selected);
        self::assertSame(['src/A.php'], $events[0]->taskFiles);
        self::assertSame('proposal.b', $events[1]->guidanceId);
        self::assertFalse($events[1]->eligible);
        self::assertSame('no_scope_overlap', $events[1]->exclusionReason);
        self::assertSame('compilation.A', $events[1]->compilationId);
        self::assertSame('2026-06-01T10:00:00+00:00', $events[1]->recordedAt);
        self::assertSame('1.0', $events[1]->raw['schema_version'], 'A reader sees the event as the writer once wrote it.');
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidRecords(): iterable
    {
        $record = self::validRecord();
        yield 'missing record type' => [array_diff_key($record, ['record_type' => true]), 'requires record_type'];
        yield 'unknown field' => [$record + ['note' => 'x'], 'unknown recall compilation field: note'];
        yield 'unknown entry field' => [['selections' => [$record['selections'][0] + ['note' => 'x']]] + $record, 'unknown recall compilation selection field: note'];
        yield 'no events' => [['selections' => [], 'excluded' => []] + $record, 'at least one selection or excluded guidance'];
        yield 'bad excluded guidance type' => [['excluded' => ['no_scope_overlap' => ['nonsense' => ['proposal.b' => 'recall-selection.2026-06-01.002']]]] + $record, 'unknown guidance type: nonsense'];
        yield 'bad excluded event id' => [['excluded' => ['no_scope_overlap' => ['memory' => ['proposal.b' => 'b']]]] + $record, 'recall selection id must match'];
        yield 'selected but not eligible' => [['selections' => [['eligible' => false] + $record['selections'][0]]] + $record, 'selected recall selection must be eligible'];
    }

    /** @param array<string, mixed> $record */
    #[DataProvider('invalidRecords')]
    public function testAnInvalidCompilationRecordIsRefused(array $record, string $reason): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage($reason);

        (new RecallSelectionEventParser())->parseLine($record, 'history/recall-selections.jsonl', 1);
    }

    public function testAnEventIdMayStandOnlyOnceAcrossBothShapes(): void
    {
        $path = sys_get_temp_dir() . '/recall-compilation-' . bin2hex(random_bytes(8)) . '.jsonl';
        $single = self::validRecord()['selections'][0] + [
            'schema_version' => '1.0',
            'compilation_id' => 'compilation.Z',
            'task_id' => 'TASK-Z',
            'task_files' => [],
            'recorded_at' => '2026-06-01T10:00:00+00:00',
        ];
        file_put_contents($path, json_encode(self::validRecord(), JSON_THROW_ON_ERROR) . "\n" . json_encode($single, JSON_THROW_ON_ERROR) . "\n");

        try {
            $this->expectException(ValidationException::class);
            $this->expectExceptionMessage('duplicate recall selection event ID');
            (new RecallSelectionEventRepository())->load(sys_get_temp_dir(), $path);
        } finally {
            unlink($path);
        }
    }

    /** @return array<string, mixed> */
    private static function validRecord(): array
    {
        return [
            'schema_version' => '2.0',
            'record_type' => 'recall-compilation',
            'compilation_id' => 'compilation.A',
            'task_id' => 'TASK-A',
            'recorded_at' => '2026-06-01T10:00:00+00:00',
            'task_files' => ['src/A.php'],
            'selections' => [[
                'id' => 'recall-selection.2026-06-01.001',
                'guidance_id' => 'proposal.a',
                'guidance_type' => 'memory',
                'eligible' => true,
                'selected' => true,
                'selection_reason' => 'scope_overlap',
                'exclusion_reason' => null,
            ]],
            'excluded' => ['no_scope_overlap' => ['memory' => ['proposal.b' => 'recall-selection.2026-06-01.002']]],
        ];
    }
}
