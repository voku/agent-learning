<?php

declare(strict_types=1);

namespace voku\AgentLearning;

/**
 * One recall compilation stored as one `recall-selections.jsonl` line (schema 2.0).
 *
 * It holds what every event of the compilation shares once (compilation, task, time, task files) and
 * the excluded guidance grouped by exclusion reason and guidance type, each guidance ID with its event
 * ID. Expanding it gives back the schema 1.0 event records, so every reader sees the same events in
 * either shape. Event IDs stay, because proposals cite them and their decision keys digest them.
 */
final class RecallCompilationRecord
{
    public const string SCHEMA_VERSION = '2.0';
    public const string RECORD_TYPE = 'recall-compilation';

    /** Keys of a schema 1.0 event, in the order the writer emits them. */
    private const array EVENT_KEYS = [
        'schema_version', 'id', 'compilation_id', 'task_id', 'guidance_id', 'guidance_type', 'eligible', 'selected',
        'selection_reason', 'exclusion_reason', 'task_files', 'recorded_at',
    ];
    private const string WITHHELD_KEY = 'outcome_withheld_reason';
    private const array RECORD_KEYS = ['schema_version', 'record_type', 'compilation_id', 'task_id', 'recorded_at', 'task_files', 'selections', 'excluded'];
    private const array ENTRY_KEYS = ['id', 'guidance_id', 'guidance_type', 'eligible', 'selected', 'selection_reason', 'exclusion_reason', 'task_files', 'recorded_at', self::WITHHELD_KEY];

    /** @param array<string, mixed> $record */
    public static function isCompilation(array $record): bool
    {
        return ($record['schema_version'] ?? null) === self::SCHEMA_VERSION;
    }

    /**
     * The schema 1.0 event records a compilation record stands for, in the writer's key order.
     *
     * @param array<string, mixed> $record
     * @return list<array<string, mixed>>
     */
    public static function expand(array $record, string $file, ?int $line): array
    {
        if (($record['record_type'] ?? null) !== self::RECORD_TYPE) {
            throw new ValidationException($file, $line, null, 'recall selection schema 2.0 requires record_type ' . self::RECORD_TYPE);
        }
        $unknown = array_diff(array_map('strval', array_keys($record)), self::RECORD_KEYS);
        if ($unknown !== []) {
            throw new ValidationException($file, $line, null, 'unknown recall compilation field: ' . implode(', ', $unknown));
        }
        $shared = [
            'compilation_id' => $record['compilation_id'] ?? null,
            'task_id' => $record['task_id'] ?? null,
            'recorded_at' => $record['recorded_at'] ?? null,
            'task_files' => $record['task_files'] ?? null,
        ];
        foreach (['compilation_id', 'task_id', 'recorded_at'] as $key) {
            if (!is_string($shared[$key])) {
                throw new ValidationException($file, $line, null, 'recall compilation requires string field: ' . $key);
            }
        }
        if (!is_array($shared['task_files'])) {
            throw new ValidationException($file, $line, null, 'recall compilation requires list field: task_files');
        }

        $events = [];
        $selections = $record['selections'] ?? [];
        if (!is_array($selections) || !array_is_list($selections)) {
            throw new ValidationException($file, $line, null, 'recall compilation selections must be a list');
        }
        foreach ($selections as $entry) {
            if (!is_array($entry)) {
                throw new ValidationException($file, $line, null, 'recall compilation selection must be an object');
            }
            $unknown = array_diff(array_map('strval', array_keys($entry)), self::ENTRY_KEYS);
            if ($unknown !== []) {
                throw new ValidationException($file, $line, null, 'unknown recall compilation selection field: ' . implode(', ', $unknown));
            }
            $events[] = self::event($shared, $entry);
        }

        $excluded = $record['excluded'] ?? [];
        if (!is_array($excluded)) {
            throw new ValidationException($file, $line, null, 'recall compilation excluded must be an object');
        }
        foreach ($excluded as $reason => $types) {
            if (!is_array($types)) {
                throw new ValidationException($file, $line, null, 'recall compilation excluded reason must map guidance types');
            }
            foreach ($types as $type => $guidance) {
                if (!is_array($guidance) || $guidance === []) {
                    throw new ValidationException($file, $line, null, 'recall compilation excluded type must map guidance IDs to event IDs');
                }
                foreach ($guidance as $guidanceId => $eventId) {
                    $events[] = self::event($shared, [
                        'id' => $eventId,
                        'guidance_id' => (string) $guidanceId,
                        'guidance_type' => (string) $type,
                        'eligible' => false,
                        'selected' => false,
                        'selection_reason' => null,
                        'exclusion_reason' => (string) $reason,
                    ]);
                }
            }
        }
        if ($events === []) {
            throw new ValidationException($file, $line, null, 'recall compilation must hold at least one selection or excluded guidance');
        }

        return $events;
    }

    /**
     * Whether a schema 1.0 event record can join a compilation record and come back unchanged.
     *
     * @param array<string, mixed> $event
     */
    public static function canHold(array $event): bool
    {
        $keys = array_keys($event);
        $expected = array_key_exists(self::WITHHELD_KEY, $event) ? [...self::EVENT_KEYS, self::WITHHELD_KEY] : self::EVENT_KEYS;
        sort($keys);
        sort($expected);

        return $keys === $expected
            && ($event['schema_version'] ?? null) === '1.0'
            && is_string($event['id']) && is_string($event['compilation_id']) && is_string($event['task_id'])
            && is_string($event['guidance_id']) && is_string($event['guidance_type']) && is_string($event['recorded_at'])
            && is_bool($event['eligible']) && is_bool($event['selected'])
            && (is_string($event['selection_reason']) || $event['selection_reason'] === null)
            && (is_string($event['exclusion_reason']) || $event['exclusion_reason'] === null)
            && (!array_key_exists(self::WITHHELD_KEY, $event) || is_string($event[self::WITHHELD_KEY]))
            && is_array($event['task_files']) && array_is_list($event['task_files']);
    }

    /**
     * One compilation record for schema 1.0 events of one compilation and task, each accepted by canHold().
     *
     * @param non-empty-list<array<string, mixed>> $events
     * @return array<string, mixed>
     */
    public static function fromEvents(array $events): array
    {
        $first = $events[0];
        $recordedAt = self::mostCommon(array_map(static fn (array $event): string => $event['recorded_at'], $events));
        $taskFiles = self::mostCommon(array_map(static fn (array $event): string => json_encode($event['task_files'], JSON_THROW_ON_ERROR), $events));
        $selections = [];
        $excluded = [];
        foreach ($events as $event) {
            $ownFiles = json_encode($event['task_files'], JSON_THROW_ON_ERROR) !== $taskFiles;
            $ownTime = $event['recorded_at'] !== $recordedAt;
            if (
                !$event['eligible'] && !$event['selected'] && $event['selection_reason'] === null
                && is_string($event['exclusion_reason']) && !array_key_exists(self::WITHHELD_KEY, $event)
                && !$ownFiles && !$ownTime && !ctype_digit($event['guidance_id'])
            ) {
                $excluded[$event['exclusion_reason']][$event['guidance_type']][$event['guidance_id']] = $event['id'];
                continue;
            }
            $entry = [];
            foreach (['id', 'guidance_id', 'guidance_type', 'eligible', 'selected', 'selection_reason', 'exclusion_reason'] as $key) {
                $entry[$key] = $event[$key];
            }
            if ($ownFiles) {
                $entry['task_files'] = $event['task_files'];
            }
            if ($ownTime) {
                $entry['recorded_at'] = $event['recorded_at'];
            }
            if (array_key_exists(self::WITHHELD_KEY, $event)) {
                $entry[self::WITHHELD_KEY] = $event[self::WITHHELD_KEY];
            }
            $selections[] = $entry;
        }
        ksort($excluded, SORT_STRING);
        foreach ($excluded as &$types) {
            ksort($types, SORT_STRING);
            foreach ($types as &$guidance) {
                ksort($guidance, SORT_STRING);
            }
            unset($guidance);
        }
        unset($types);

        $record = [
            'schema_version' => self::SCHEMA_VERSION,
            'record_type' => self::RECORD_TYPE,
            'compilation_id' => $first['compilation_id'],
            'task_id' => $first['task_id'],
            'recorded_at' => $recordedAt,
            'task_files' => json_decode($taskFiles, true, 512, JSON_THROW_ON_ERROR),
            'selections' => $selections,
        ];
        if ($excluded !== []) {
            $record['excluded'] = $excluded;
        }

        return $record;
    }

    /**
     * @param array{compilation_id: string, task_id: string, recorded_at: string, task_files: array<mixed>} $shared
     * @param array<array-key, mixed> $entry
     * @return array<string, mixed>
     */
    private static function event(array $shared, array $entry): array
    {
        $event = [
            'schema_version' => '1.0',
            'id' => $entry['id'] ?? null,
            'compilation_id' => $shared['compilation_id'],
            'task_id' => $shared['task_id'],
            'guidance_id' => $entry['guidance_id'] ?? null,
            'guidance_type' => $entry['guidance_type'] ?? null,
            'eligible' => $entry['eligible'] ?? null,
            'selected' => $entry['selected'] ?? null,
            'selection_reason' => $entry['selection_reason'] ?? null,
            'exclusion_reason' => $entry['exclusion_reason'] ?? null,
            'task_files' => array_key_exists('task_files', $entry) ? $entry['task_files'] : $shared['task_files'],
            'recorded_at' => array_key_exists('recorded_at', $entry) ? $entry['recorded_at'] : $shared['recorded_at'],
        ];
        if (array_key_exists(self::WITHHELD_KEY, $entry)) {
            $event[self::WITHHELD_KEY] = $entry[self::WITHHELD_KEY];
        }

        return $event;
    }

    /**
     * @param non-empty-list<string> $values
     */
    private static function mostCommon(array $values): string
    {
        $counts = array_count_values($values);
        $best = $values[0];
        foreach ($values as $value) {
            if ($counts[$value] > $counts[$best]) {
                $best = $value;
            }
        }

        return $best;
    }
}
