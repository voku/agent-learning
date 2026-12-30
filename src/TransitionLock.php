<?php

declare(strict_types=1);

namespace voku\AgentLearning;

use Closure;

/**
 * Runs one change of a Learning root under a single root-scoped exclusive lock.
 *
 * A transition compares the record with what was read, allocates the next history id by scanning the log it is about
 * to append to, writes and validates the root. That has to be one critical section: two runs that both read before
 * either writes agree on the same sequence number, or overwrite each other's record. The lock is per learning root
 * because that, not the individual file, is the unit transitions validate as a whole.
 *
 * The lock file lives beside the logs it guards, so a project that already ignores `history/` ignores it too.
 * It is not reentrant: never run a second change inside the operation.
 */
final class TransitionLock
{
    /**
     * @template T
     *
     * @param Closure(): T $operation
     *
     * @return T
     *
     * @throws ValidationException when the lock cannot be taken
     */
    public static function run(string $root, Closure $operation): mixed
    {
        $lockDirectory = $root . '/history';
        if (!is_dir($lockDirectory) && !mkdir($lockDirectory, 0777, true) && !is_dir($lockDirectory)) {
            throw new ValidationException($lockDirectory, null, null, 'failed to create the transition lock directory');
        }

        $lockPath = $lockDirectory . '/.transition.lock';
        $handle = fopen($lockPath, 'c');
        if ($handle === false) {
            throw new ValidationException($lockPath, null, null, 'cannot open the transition lock');
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new ValidationException($lockPath, null, null, 'cannot acquire the transition lock');
            }

            try {
                return $operation();
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }
}
