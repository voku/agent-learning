<?php

declare(strict_types=1);

namespace voku\AgentLearning;

/**
 * The consolidation result contract, shared by the validator that enforces it
 * and the prompt that asks a model to author it.
 *
 * Keeping both on one definition means an agent never has to read old Proposal
 * files or the validator source to learn which fields a result may carry.
 */
final class ConsolidationResultContract
{
    /** Lifecycle fields the owner assigns; a result must never supply them. */
    public const FORBIDDEN_KEYS = ['id', 'status', 'proposed_by', 'approved_by', 'approved_at', 'created_at'];

    public const COMMON_KEYS = ['action', 'source_findings', 'reason', 'remaining_uncertainty', 'learning_decision', 'pattern_key', 'validation_case'];

    public const NO_DURABLE_KEYS = [...self::COMMON_KEYS, 'existing_guidance_id'];

    public const DURABLE_KEYS = [
        ...self::COMMON_KEYS,
        'target_type',
        'target',
        'scope',
        'old',
        'new',
        'boundary',
        'validation',
        'constraint',
        'critical_incident',
        'critical_incident_justification',
        'false_positive_risk_justification',
        'overlap_check',
    ];

    public const CREATE_SKILL_MAX_OVERLAP_PERCENT = 50;

    public const PATTERN_KEY_REGEX = '/^[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)+$/';

    /**
     * @return list<string>
     */
    public static function allowedKeys(Action $action): array
    {
        return $action === Action::NO_DURABLE_LEARNING ? self::NO_DURABLE_KEYS : self::DURABLE_KEYS;
    }

    /**
     * Learning decisions a NO_DURABLE_LEARNING result may carry.
     *
     * @return list<LearningClassification>
     */
    public static function noDurableDecisions(): array
    {
        return [
            LearningClassification::IGNORE,
            LearningClassification::NO_DURABLE_LEARNING,
            LearningClassification::ADD_LEARNING_NOTE,
        ];
    }

    /**
     * Markdown section describing the result contract for the consolidation prompt.
     */
    public static function render(): string
    {
        $values = static fn (array $cases): string => implode(', ', array_map(
            static fn (\BackedEnum $case): string => '`' . $case->value . '`',
            $cases,
        ));
        $keys = static fn (array $keys): string => implode(', ', array_map(static fn (string $key): string => '`' . $key . '`', $keys));

        $lines = [
            '## Required result schema',
            '',
            'Write the result as one JSON object in a file outside the Learning root. The owner validates it on import.',
            '',
            '- `action` (required): one of ' . $values(Action::cases()) . '.',
            '- `source_findings` (required): non-empty list of Finding IDs from the data below.',
            '- `reason` (required): non-empty string grounded in the evidence.',
            '- `remaining_uncertainty`: list of strings; say honestly what one manifestation does not prove.',
            '- `learning_decision`: one of ' . $values(LearningClassification::cases()) . '.',
            '- `pattern_key`: stable dot-separated lowercase segments, for example `testing.schema.single_ddl_source`.',
            '- `validation_case`: `{"given":"...","when":"...","then":"..."}`.',
            '- Allowed keys for `NO_DURABLE_LEARNING`: ' . $keys(self::NO_DURABLE_KEYS) . '.',
            '- Allowed keys for every other action: ' . $keys(self::DURABLE_KEYS) . '.',
            '- Never supply owner-assigned fields: ' . $keys(self::FORBIDDEN_KEYS) . '.',
            '',
            'Conditional rules:',
            '',
            '- Every `learning_decision` except `IGNORE` requires `pattern_key` and `validation_case`.',
            '- `NO_DURABLE_LEARNING` action allows only ' . $values(self::noDurableDecisions()) . ' as `learning_decision`, plus optional `existing_guidance_id`.',
            '- `IGNORE` and `NO_DURABLE_LEARNING` decisions require `action: NO_DURABLE_LEARNING`.',
            '- Durable actions require `target_type` (one of ' . $values(GuidanceType::cases()) . '), non-empty `target` and non-empty `scope`. `old`, `new` and `boundary` are strings; `validation` is a list of commands.',
            '- `UPDATE_SKILL` requires `target_type: skill`.',
            '- `CREATE_SKILL` requires `action: ADD`, `target_type: skill` and `overlap_check` with non-empty `inspected`, numeric `max_overlap_percent` <= ' . self::CREATE_SKILL_MAX_OVERLAP_PERCENT . ' and a non-empty `decision`.',
            '- `target_type: constraint` requires a `constraint` object; `target`, `scope`, `boundary` and `validation` may then be derived from it.',
            '- A `scope` outside the source Findings\' scope needs the justification in `reason`.',
            '',
            'Example (UPDATE_SKILL):',
            '',
            '```json',
            json_encode(self::updateSkillExample(['finding.YYYY-MM-DD.xxxxxx']), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            '```',
        ];

        return implode("\n", $lines);
    }

    /**
     * Minimal valid UPDATE_SKILL result; tests prove it passes the validator.
     *
     * @param list<string> $sourceFindings
     *
     * @return array<string, mixed>
     */
    public static function updateSkillExample(array $sourceFindings): array
    {
        return [
            'action' => Action::ADD->value,
            'source_findings' => $sourceFindings,
            'reason' => 'Why the evidence supports this exact guidance change.',
            'remaining_uncertainty' => ['What one measured manifestation does not prove.'],
            'learning_decision' => LearningClassification::UPDATE_SKILL->value,
            'pattern_key' => 'area.topic.rule',
            'validation_case' => ['given' => '...', 'when' => '...', 'then' => '...'],
            'target_type' => GuidanceType::SKILL->value,
            'target' => 'existing-skill-name',
            'scope' => ['path/from/the/finding'],
            'old' => null,
            'new' => 'The exact guidance text to add.',
            'boundary' => 'Where the guidance does not apply.',
            'validation' => ['command that proves the guidance'],
        ];
    }
}
