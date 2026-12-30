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

    public const string HISTORY = 'history/outcomes.jsonl';

    private const string ARCHIVE = 'history/outcome-summaries.jsonl';
    private const string LOCK = 'history/.event-history.lock';

    public static function isSummaryId(mixed $id): bool
    {
        return is_string($id) && str_starts_with($id, 'outcome.');
    }

    /** The command that migrates the history in $file, for the message that refuses it. */
    public static function hint(string $file): string
    {
        return basename($file) === basename(self::HISTORY)
            ? self::HINT
            : 'Run "agent-learning migrate --outcome-history ' . $file . '".';
    }

    /**
     * @param string $history a path below the root, or an absolute one
     *
     * @return list<array{kind: string, path: string, to: string|null, reason: string}> what a migration changes; empty when nothing is needed
     *
     * @phpstan-impure it reads the file, which another run may have changed
     */
    public function plan(string $root, string $history = self::HISTORY): array
    {
        [$summaries] = $this->split($this->absolute($root, $history));
        $harmful = [];
        foreach ($summaries as $line) {
            $record = json_decode($line, true);
            $ids = is_array($record) ? $record['harmful'] ?? null : null;
            array_push($harmful, ...array_filter(is_array($ids) ? array_values($ids) : [], is_string(...)));
        }
        $harmful = array_values(array_unique($harmful));

        return $summaries === [] ? [] : [[
            'kind' => 'move-records',
            'path' => $history,
            'to' => self::ARCHIVE,
            'reason' => count($summaries) . ' session summaries of an earlier version'
                . ($harmful === [] ? '' : '; they called this guidance harmful, review it: ' . implode(', ', $harmful)),
        ]];
    }

    /**
     * @param string $history a path below the root, or an absolute one
     *
     * @return list<array{kind: string, path: string, to: string|null, reason: string}> what was changed
     */
    public function apply(string $root, string $history = self::HISTORY): array
    {
        $root = rtrim($root, '/');
        if ($this->plan($root, $history) === []) {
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
            // Again, now under the lock: another run may have finished in between, and then there is nothing to rewrite.
            $steps = $this->plan($root, $history);
            if ($steps === []) {
                return [];
            }
            $path = $this->absolute($root, $history);
            [$summaries, $events] = $this->split($path);

            // The archive first: a run that was interrupted leaves the lines in both files, and the next one, which
            // skips what the archive already has, finishes it.
            $archive = $root . '/' . self::ARCHIVE;
            $archived = is_file($archive) ? $this->lines($archive) : [];
            $this->replace($archive, [...$archived, ...array_diff($summaries, $archived)], $path);
            $this->replace($path, $events, $path);

            return $steps;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array{list<string>, list<string>} the summary lines and all others, each unchanged and in order */
    private function split(string $path): array
    {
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

    private function absolute(string $root, string $history): string
    {
        return str_starts_with($history, '/') || preg_match('~^[A-Za-z]:[\\\\/]~', $history) === 1 ? $history : rtrim($root, '/') . '/' . $history;
    }

    /**
     * @param list<string> $lines
     * @param string $source where the lines are from: a new file gets the permissions of that one, never wider ones
     */
    private function replace(string $path, array $lines, string $source): void
    {
        $content = $lines === [] ? '' : implode("\n", $lines) . "\n";
        $temporary = $path . '.migrate-' . bin2hex(random_bytes(6));
        $permissions = fileperms(is_file($path) ? $path : $source);
        try {
            // The permissions first, so that no other user can read the content in between.
            if ($permissions === false
                || !touch($temporary)
                || !chmod($temporary, $permissions & 0o777)
                || file_put_contents($temporary, $content) !== strlen($content)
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
