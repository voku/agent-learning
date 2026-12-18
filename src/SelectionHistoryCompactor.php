<?php

declare(strict_types=1);

namespace voku\AgentLearning;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use RuntimeException;

/**
 * Rewrites `history/recall-selections.jsonl` into one schema 2.0 record per compilation, without losing an event.
 *
 * The events stay what they are: the rewritten file must give back every event field for field, and the
 * same guidance usage projection, or nothing is written. Only events dated before yesterday (UTC) are
 * moved, so a writer that still scans for today's per-event IDs never misses one. A compilation whose
 * lines another line interrupts keeps its lines, so the events keep their order. It takes the event
 * history lock the writer takes, replaces the file atomically, and leaves an already compact file as it is.
 */
final class SelectionHistoryCompactor
{
    private const string FILE = 'history/recall-selections.jsonl';
    private const string LOCK = 'history/.event-history.lock';

    public function __construct(
        private readonly RecallSelectionEventRepository $selections = new RecallSelectionEventRepository(),
        private readonly GuidanceOutcomeEventRepository $outcomes = new GuidanceOutcomeEventRepository(),
        private readonly GuidanceUsageProjector $projector = new GuidanceUsageProjector(),
    ) {
    }

    public function compact(string $root, bool $write, ?DateTimeImmutable $now = null): SelectionHistoryCompaction
    {
        $root = rtrim($root, '/');
        $path = $root . '/' . self::FILE;
        if (!is_file($path)) {
            return new SelectionHistoryCompaction(0, 0, 0, 0, 0, 0, 0, false);
        }
        $cutoff = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'))
            ->modify('-1 day')
            ->format('Y-m-d');

        $lock = fopen($root . '/' . self::LOCK, 'c');
        if ($lock === false) {
            throw new RuntimeException('cannot open the event history lock: ' . self::LOCK);
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('the event history is being written; nothing was compacted, try again');
            }

            return $this->compactLocked($root, $path, $cutoff, $write);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function compactLocked(string $root, string $path, string $cutoff, bool $write): SelectionHistoryCompaction
    {
        $content = file_get_contents($path);
        if ($content === false) {
            throw new ValidationException($path, null, null, 'file is not readable');
        }
        $before = $this->selections->load($root, $path);

        $lines = explode("\n", $content);
        if (end($lines) === '') {
            array_pop($lines);
        }
        $groups = [];
        $ordinals = [];
        $nonEmpty = 0;
        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                continue;
            }
            $ordinals[$index] = $nonEmpty++;
            try {
                $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                continue;
            }
            if (!is_array($record) || !RecallCompilationRecord::canHold($record)) {
                continue;
            }
            /** @var array<string, mixed> $record */
            if (preg_match('/^recall-selection\.(\d{4}-\d{2}-\d{2})\.\d{3,}$/', (string) $record['id'], $match) !== 1 || $match[1] >= $cutoff) {
                continue;
            }
            $groups[$record['compilation_id'] . "\0" . $record['task_id']][$index] = $record;
        }

        $replace = [];
        $compactedEvents = 0;
        $compactedCompilations = 0;
        foreach ($groups as $group) {
            $indexes = array_keys($group);
            if ($ordinals[end($indexes)] - $ordinals[$indexes[0]] + 1 !== count($indexes)) {
                // Another line sits between the compilation's events: one record would reorder them.
                continue;
            }
            $compact = json_encode(RecallCompilationRecord::fromEvents(array_values($group)), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $original = array_sum(array_map(static fn (int $index): int => strlen($lines[$index]) + 1, array_keys($group)));
            if (strlen($compact) + 1 >= $original) {
                continue;
            }
            $replace[$indexes[0]] = $compact;
            foreach (array_slice($indexes, 1) as $index) {
                $replace[$index] = null;
            }
            $compactedEvents += count($group);
            $compactedCompilations++;
        }
        if ($replace === []) {
            return new SelectionHistoryCompaction(strlen($content), strlen($content), $nonEmpty, $nonEmpty, 0, 0, count($before), false);
        }

        $output = [];
        foreach ($lines as $index => $line) {
            if (!array_key_exists($index, $replace)) {
                $output[] = $line;
            } elseif ($replace[$index] !== null) {
                $output[] = $replace[$index];
            }
        }
        $compacted = implode("\n", $output) . "\n";

        $temporary = $path . '.compact-' . bin2hex(random_bytes(6));
        try {
            if (file_put_contents($temporary, $compacted, LOCK_EX) !== strlen($compacted)) {
                throw new RuntimeException('cannot write the compacted history next to ' . self::FILE);
            }
            $this->assertSameHistory($root, $before, $this->selections->load($root, $temporary));
            if ($write) {
                $permissions = fileperms($path);
                if ($permissions !== false) {
                    chmod($temporary, $permissions & 0o777);
                }
                if (!rename($temporary, $path)) {
                    throw new RuntimeException('cannot replace ' . self::FILE . ' with its compacted copy');
                }
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }

        return new SelectionHistoryCompaction(
            strlen($content),
            strlen($compacted),
            $nonEmpty,
            count($output),
            $compactedCompilations,
            $compactedEvents,
            count($before),
            $write,
        );
    }

    /**
     * @param list<RecallSelectionEvent> $before
     * @param list<RecallSelectionEvent> $after
     */
    private function assertSameHistory(string $root, array $before, array $after): void
    {
        if (array_map(self::event(...), $before) !== array_map(self::event(...), $after)) {
            throw new RuntimeException('the compacted history would not give back every recall selection event unchanged; nothing was written');
        }
        $outcomes = $this->outcomes->load($root);
        if (serialize($this->projector->project($before, $outcomes)) !== serialize($this->projector->project($after, $outcomes))) {
            throw new RuntimeException('the compacted history would change the guidance usage projection; nothing was written');
        }
    }

    /** @return array<string, mixed> */
    private static function event(RecallSelectionEvent $event): array
    {
        $raw = $event->raw;
        ksort($raw);

        return [
            'id' => $event->id,
            'compilation_id' => $event->compilationId,
            'task_id' => $event->taskId,
            'guidance_id' => $event->guidanceId,
            'guidance_type' => $event->guidanceType->value,
            'eligible' => $event->eligible,
            'selected' => $event->selected,
            'selection_reason' => $event->selectionReason,
            'exclusion_reason' => $event->exclusionReason,
            'task_files' => $event->taskFiles,
            'recorded_at' => $event->recordedAt,
            'outcome_withheld_reason' => $event->outcomeWithheldReason,
            'raw' => $raw,
        ];
    }
}
