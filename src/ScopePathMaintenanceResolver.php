<?php

declare(strict_types=1);

namespace voku\AgentLearning;

/**
 * Classifies a guidance scope path that no longer exists under the project root.
 *
 * A file move or rename does not make a lesson wrong; only its scope goes
 * stale (agent-learning#217). This resolver is read-only evidence: it reads the
 * project's Git rename history and proposes the one current location a stale
 * path moved to. It never edits guidance, never invents a path, and reports an
 * explicit maintenance case when the history is missing or ambiguous.
 */
final class ScopePathMaintenanceResolver
{
    public const string RESCOPE_CANDIDATE = 'rescope_candidate';
    public const string NO_RENAME_HISTORY = 'no_rename_history';
    public const string AMBIGUOUS = 'ambiguous';

    private const int MAX_RENAME_HOPS = 5;

    /** @var array<string, list<array{0: string, 1: string}>> */
    private array $renamesByRoot = [];

    /**
     * Null when the path still exists. Otherwise the classification and, for a
     * re-scope candidate, the single current path it moved to.
     *
     * @return array{state: string, path: string, candidate: string|null, candidates: list<string>}|null
     */
    public function resolve(string $projectRoot, string $scopePath): ?array
    {
        $path = trim(str_replace('\\', '/', $scopePath), '/');
        if ($path === '' || file_exists($this->absolute($projectRoot, $path))) {
            return null;
        }

        $current = [$path];
        for ($hop = 0; $hop < self::MAX_RENAME_HOPS; ++$hop) {
            $next = [];
            foreach ($current as $candidate) {
                foreach ($this->renamedTargets($projectRoot, $candidate) as $target) {
                    $next[$target] = true;
                }
            }
            if ($next === []) {
                break;
            }
            $current = array_keys($next);
            $existing = array_values(array_filter(
                $current,
                fn (string $candidate): bool => file_exists($this->absolute($projectRoot, $candidate)),
            ));
            if ($existing !== []) {
                sort($existing);

                return count($existing) === 1
                    ? ['state' => self::RESCOPE_CANDIDATE, 'path' => $path, 'candidate' => $existing[0], 'candidates' => $existing]
                    : ['state' => self::AMBIGUOUS, 'path' => $path, 'candidate' => null, 'candidates' => $existing];
            }
        }

        return ['state' => self::NO_RENAME_HISTORY, 'path' => $path, 'candidate' => null, 'candidates' => []];
    }

    /**
     * Where Git recorded $path (a file, or every file below a directory) as renamed to.
     *
     * @return list<string>
     */
    private function renamedTargets(string $projectRoot, string $path): array
    {
        $targets = [];
        foreach ($this->renames($projectRoot) as [$from, $to]) {
            if ($from === $path) {
                $targets[$to] = true;
                continue;
            }
            if (!str_starts_with($from, $path . '/')) {
                continue;
            }
            // A file below a moved directory: keep its tail, so src/Dogfood/A.php
            // -> tools/Dogfood/A.php proposes the directory tools/Dogfood.
            $tail = substr($from, strlen($path));
            if (str_ends_with($to, $tail) && strlen($to) > strlen($tail)) {
                $targets[substr($to, 0, -strlen($tail))] = true;
            }
        }
        $targets = array_keys($targets);
        sort($targets);

        return $targets;
    }

    /**
     * Every rename Git records in the project history, oldest name first.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function renames(string $projectRoot): array
    {
        if (array_key_exists($projectRoot, $this->renamesByRoot)) {
            return $this->renamesByRoot[$projectRoot];
        }
        $renames = [];
        $output = $this->git($projectRoot, ['log', '--format=', '--name-status', '-M', '--diff-filter=R', '-z', 'HEAD']);
        if ($output !== null) {
            // -z output is "R<score>\0<old>\0<new>\0" per rename; commits may be
            // separated by a blank field, so scan for status fields.
            $fields = explode("\0", $output);
            $count = count($fields);
            for ($index = 0; $index + 2 < $count; ++$index) {
                if (preg_match('/^R\d*$/', trim($fields[$index])) !== 1) {
                    continue;
                }
                $renames[] = [$fields[$index + 1], $fields[$index + 2]];
                $index += 2;
            }
        }

        return $this->renamesByRoot[$projectRoot] = $renames;
    }

    /**
     * @param list<string> $arguments
     */
    private function git(string $projectRoot, array $arguments): ?string
    {
        if (!is_dir($projectRoot)) {
            return null;
        }
        $process = @proc_open(
            ['git', '-C', $projectRoot, ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            return null;
        }
        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        return proc_close($process) === 0 && is_string($stdout) ? $stdout : null;
    }

    private function absolute(string $projectRoot, string $path): string
    {
        return rtrim($projectRoot, '/') . '/' . ltrim($path, '/');
    }
}
