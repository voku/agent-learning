<?php

declare(strict_types=1);

namespace voku\AgentLearning;

/** The SHA-256 of a record's file: what a person saw when they decided about it. */
final class RecordRevision
{
    public static function ofFile(string $file, string $recordId): string
    {
        $revision = is_file($file) ? hash_file('sha256', $file) : false;
        if ($revision === false) {
            throw new ValidationException($file, null, $recordId, 'cannot read the record');
        }

        return $revision;
    }

    /** @throws ValidationException when the record is no longer the one that was shown */
    public static function assertShown(string $file, string $recordId, ?string $shown): void
    {
        if ($shown !== null && !hash_equals(self::ofFile($file, $recordId), $shown)) {
            throw new ValidationException($file, null, $recordId, 'the record changed after it was shown; read it again before you decide');
        }
    }
}
