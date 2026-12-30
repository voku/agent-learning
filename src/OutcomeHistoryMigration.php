<?php

declare(strict_types=1);

namespace voku\AgentLearning;

use JsonException;
use RuntimeException;

/**
 * Moves the `outcome.*` session summaries of earlier versions out of `history/outcomes.jsonl`.
 *
 * A summary names no compilation, so it cannot become a `guidance-outcome.*` event: that needs the recall selection it
 * answers. The lines go unchanged into `history/outcome-summaries.jsonl`, which nothing reads: the evidence stays, and
 * the history holds one kind of record. Guidance that a summary called harmful is named, because Recall warned about it.
 *
 * This is the only code that knows the old format. {@see GuidanceOutcomeEventParser} refuses it and names the command.
 */
final class OutcomeHistoryMigration
{
    public const string HINT = 'Run "agent-learning migrate", or "agent-loop setup migrate" in an Agent Loop project. '
        . 'With --check either one only says what it would change.';

    private const string HISTORY = 'history/outcomes.jsonl';
    private const string ARCHIVE = 'history/outcome-summaries.jsonl';
    private const string LOCK = 'history/.event-history.lock';

    public static function isSummaryId(mixed $id): bool
    {
        return is_string($id) && str_starts_with($id, 'outcome.');
    }

    /** @return list<array{kind: string, path: string, to: string|null, reason: string}> what a migration changes; empty when nothing is needed */
    public function plan(string $root): array
    {
        [$summaries] = $this->split($root);
        $harmful = [];
        foreach ($summaries as $line) {
            $record = json_decode($line, true);
            $ids = is_array($record) ? $record['harmful'] ?? null : null;
            array_push($harmful, ...array_filter(is_array($ids) ? array_values($ids) : [], is_string(...)));
        }
        $harmful = array_values(array_unique($harmful));

        return $summaries === [] ? [] : [[
            'kind' => 'move-records',
            'path' => self::HISTORY,
            'to' => self::ARCHIVE,
            'reason' => count($summaries) . ' session summaries of an earlier version'
                . ($harmful === [] ? '' : '; they called this guidance harmful, review it: ' . implode(', ', $harmful)),
        ]];
    }

    /** @return list<array{kind: string, path: string, to: string|null, reason: string}> what was changed */
    public function apply(string $root): array
    {
        $root = rtrim($root, '/');
        if ($this->plan($root) === []) {
            return [];
        }
        $lock = fopen($root . '/' . self::LOCK, 'c');
        if ($lock === false) {
            throw new RuntimeException('cannot open the event history lock: ' . self::LOCK);
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('the event history is being written; nothing was migrated, try again');
            }
            $steps = $this->plan($root);
            [$summaries, $events] = $this->split($root);

            // The archive first: a run that was interrupted leaves the lines in both files, and the next one, which
            // skips what the archive already has, finishes it.
            $archive = $root . '/' . self::ARCHIVE;
            $archived = is_file($archive) ? $this->lines($archive) : [];
            $this->replace($archive, [...$archived, ...array_diff($summaries, $archived)]);
            $this->replace($root . '/' . self::HISTORY, $events);

            return $steps;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array{list<string>, list<string>} the summary lines and all others, each unchanged and in order */
    private function split(string $root): array
    {
        $path = rtrim($root, '/') . '/' . self::HISTORY;
        $summaries = [];
        $others = [];
        foreach (is_file($path) ? $this->lines($path) : [] as $line) {
            try {
                $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $record = null;
            }
            if (is_array($record) && self::isSummaryId($record['id'] ?? null)) {
                $summaries[] = $line;
            } else {
                $others[] = $line;
            }
        }

        return [$summaries, $others];
    }

    /** @return list<string> */
    private function lines(string $path): array
    {
        $lines = file($path, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            throw new ValidationException($path, null, null, 'file is not readable');
        }

        return $lines;
    }

    /** @param list<string> $lines */
    private function replace(string $path, array $lines): void
    {
        $content = $lines === [] ? '' : implode("\n", $lines) . "\n";
        $temporary = $path . '.migrate-' . bin2hex(random_bytes(6));
        $permissions = is_file($path) ? fileperms($path) : false;
        try {
            if (file_put_contents($temporary, $content) !== strlen($content)
                || ($permissions !== false && !chmod($temporary, $permissions & 0o777))
                || !rename($temporary, $path)
            ) {
                throw new RuntimeException('cannot write ' . $path);
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
