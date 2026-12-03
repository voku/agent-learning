<?php

declare(strict_types=1);

namespace voku\AgentLearning;

/**
 * The consolidation result contract, shared by the validator that enforces it
 * and the prompt that asks a model to author it.
 *
 * Keeping both on one definition means an agent never has to read old Proposal
 * files or the validator source to learn which fields a result may carry.
 * Tests pin every rendered conditional rule to a validator rejection, and every
 * rendered example to a successful import.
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

    /** Keys of the `constraint` object, as ConstraintSpecificationParser reads them. */
    public const CONSTRAINT_KEYS = [
        'rule_id',
        'engine',
        'rule_class_name',
        'target_rule_path',
        'registration_files',
        'scope',
        'violation',
        'allowed_boundaries',
        'detectability',
        'false_positive_risk',
        'validation_commands',
        'example_rule_paths',
    ];

    public const CREATE_SKILL_MAX_OVERLAP_PERCENT = 50;

    public const SCOPE_JUSTIFICATION_MIN_LENGTH = 15;

    /** Marks example values an author must replace; import rejects any value that still contains it. */
    public const PLACEHOLDER_MARKER = '{{FILL:';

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
     * The conditional rules, in the wording the prompt renders.
     *
     * @return array<string, string> rule id => rendered rule
     */
    public static function conditionalRules(): array
    {
        $values = self::enumValues(...);

        return [
            'decision_needs_pattern' => 'Every `learning_decision` except `IGNORE` requires `pattern_key` and `validation_case`.',
            'no_durable_decisions' => '`action: NO_DURABLE_LEARNING` allows only ' . $values(self::noDurableDecisions()) . ' as `learning_decision`, plus an optional non-empty `existing_guidance_id`.',
            'ignore_needs_no_durable' => '`learning_decision` `IGNORE` or `NO_DURABLE_LEARNING` requires `action: NO_DURABLE_LEARNING`.',
            'durable_target' => 'Every other action requires `target_type` (one of ' . $values(GuidanceType::cases()) . '), a non-empty `target` and a non-empty `scope` list.',
            'durable_wording' => '`old` and `new` are each a string or null, but `ADD` needs a non-empty `new` (unless it carries a `constraint`), `DELETE` a non-empty `old`, and `REPLACE` both.',
            'durable_boundary' => 'Every durable result without a `constraint` needs a non-empty `boundary` string, and every durable result needs a non-empty `validation` list of command strings.',
            'update_skill_target' => '`UPDATE_SKILL` requires `target_type: skill`.',
            'create_skill' => '`CREATE_SKILL` requires `action: ADD`, `target_type: skill` and `overlap_check` with a non-empty `inspected` list, a numeric `max_overlap_percent` of at most ' . self::CREATE_SKILL_MAX_OVERLAP_PERCENT . ' and a non-empty `decision`.',
            'constraint_object' => '`target_type: constraint` requires a `constraint` object (with any other `target_type` a `constraint` object is rejected). It has ' . self::keyList(self::CONSTRAINT_KEYS) . '. `engine` is one of ' . $values(ConstraintEngine::cases()) . ', `detectability` one of ' . $values(Detectability::cases()) . ', `false_positive_risk` one of ' . $values(FalsePositiveRisk::cases()) . '. `target`, `scope`, `boundary` and `validation` default from it.',
            'constraint_promotion' => 'A constraint result also needs `action: ADD`; two or more source Findings, or `critical_incident: true`, or a non-empty `critical_incident_justification`; a non-empty `false_positive_risk_justification` when `false_positive_risk` is `high`; and for `phpstan`, `phpcs` and `php_cs_fixer` a validation command naming that tool plus a `target_rule_path` with a `phpstan`, `Sniffs` or `fixer` path segment. Constraint results usually omit `learning_decision` and import like any other result; generating and activating the rule afterwards belongs to `agent-hard-constraint-author`.',
            'no_placeholders' => 'No value may still contain the example placeholder marker `' . self::PLACEHOLDER_MARKER . ' ...}}`.',
            'scope_justification' => 'A `scope` entry outside the source Findings\' scope needs its justification in `reason`, at least ' . self::SCOPE_JUSTIFICATION_MIN_LENGTH . ' characters long.',
        ];
    }

    /**
     * Markdown section describing the result contract for the consolidation prompt.
     *
     * @param list<Finding> $findings the selected Findings; the example cites them
     */
    public static function render(array $findings = []): string
    {
        $values = self::enumValues(...);

        $lines = [
            '## Required result schema',
            '',
            'Write the result as one JSON object in a file outside the Learning root. The owner validates it on import.',
            '',
            '- `action` (required): one of ' . $values(Action::cases()) . '.',
            '- `source_findings` (required): non-empty list of Finding IDs from the data below.',
            '- `reason` (required): non-empty string grounded in the evidence.',
            '- `remaining_uncertainty`: list of strings; say honestly what the evidence does not prove.',
            '- `learning_decision`: one of ' . $values(LearningClassification::cases()) . ', or omitted.',
            '- `pattern_key`: stable dot-separated lowercase segments, for example `testing.schema.single_ddl_source`.',
            '- `validation_case`: `{"given":"...","when":"...","then":"..."}` with three non-empty strings.',
            '- Allowed keys for `action: NO_DURABLE_LEARNING`: ' . self::keyList(self::NO_DURABLE_KEYS) . '.',
            '- Allowed keys for every other action: ' . self::keyList(self::DURABLE_KEYS) . '.',
            '- Never supply owner-assigned fields: ' . self::keyList(self::FORBIDDEN_KEYS) . '.',
            '',
            'Conditional rules:',
            '',
        ];
        foreach (self::conditionalRules() as $rule) {
            $lines[] = '- ' . $rule;
        }

        $example = self::exampleFor($findings);
        if ($example !== null) {
            $lines[] = '';
            $lines[] = 'Example for this selection. Replace every `' . self::PLACEHOLDER_MARKER . ' ...}}` value; import rejects any value that still contains one:';
            $lines[] = '';
            $lines[] = '```json';
            $lines[] = json_encode($example, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $lines[] = '```';
        }

        return implode("\n", $lines);
    }

    /**
     * A valid result for the selection's single classification, or null when
     * the selection is not ready for a consolidation result (unclassified,
     * mixed, or owned by the LearningNote workflow).
     *
     * @param list<Finding> $findings
     *
     * @return array<string, mixed>|null
     */
    public static function exampleFor(array $findings): ?array
    {
        if ($findings === []) {
            return null;
        }
        $classifications = [];
        $scope = [];
        foreach ($findings as $finding) {
            if (!$finding->classification instanceof LearningClassification) {
                return null;
            }
            $classifications[$finding->classification->value] = $finding->classification;
            $scope = [...$scope, ...$finding->scope];
        }
        $patternKeys = array_unique(array_map(static fn (Finding $finding): string => $finding->patternKey ?? '', $findings));
        if (count($classifications) !== 1 || count($patternKeys) !== 1) {
            return null;
        }
        $classification = reset($classifications);
        $ids = array_map(static fn (Finding $finding): string => $finding->id, $findings);
        $first = $findings[0];
        $common = [
            'source_findings' => $ids,
            'reason' => self::fill('reason grounded in the evidence below'),
            'remaining_uncertainty' => [self::fill('what the evidence does not prove')],
            'learning_decision' => $classification->value,
        ];
        if ($classification !== LearningClassification::IGNORE) {
            $common['pattern_key'] = $first->patternKey ?? 'area.topic.rule';
            $common['validation_case'] = $first->validationCase instanceof ValidationCase
                ? $first->validationCase->toArray()
                : ['given' => self::fill('precondition'), 'when' => self::fill('action'), 'then' => self::fill('expectation')];
        }

        return match ($classification) {
            LearningClassification::ADD_LEARNING_NOTE => null,
            LearningClassification::IGNORE, LearningClassification::NO_DURABLE_LEARNING => ['action' => Action::NO_DURABLE_LEARNING->value, ...$common],
            LearningClassification::UPDATE_SKILL, LearningClassification::CREATE_SKILL => [
                'action' => Action::ADD->value,
                ...$common,
                'target_type' => GuidanceType::SKILL->value,
                'target' => self::fill('name of the existing skill that owns this behavior'),
                'scope' => array_values(array_unique($scope)),
                'old' => null,
                'new' => self::fill('the exact guidance text to add'),
                'boundary' => self::fill('where the guidance does not apply'),
                'validation' => [self::fill('command that proves the guidance')],
                ...($classification === LearningClassification::CREATE_SKILL ? [
                    'overlap_check' => [
                        'inspected' => [self::fill('skills you inspected for overlap')],
                        'max_overlap_percent' => 0,
                        'decision' => self::fill('why no inspected skill owns this behavior'),
                    ],
                ] : []),
            ],
        };
    }

    private static function fill(string $what): string
    {
        return self::PLACEHOLDER_MARKER . ' ' . $what . '}}';
    }

    /**
     * The first JSON path whose string value still carries the example placeholder marker.
     */
    public static function unfilledPlaceholder(mixed $value, string $path = ''): ?string
    {
        if (is_string($value)) {
            return str_contains($value, self::PLACEHOLDER_MARKER) ? ($path === '' ? '(root)' : $path) : null;
        }
        if (!is_array($value)) {
            return null;
        }
        foreach ($value as $key => $item) {
            $found = self::unfilledPlaceholder($item, $path === '' ? (string) $key : $path . '.' . $key);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @param list<\BackedEnum> $cases
     */
    private static function enumValues(array $cases): string
    {
        return implode(', ', array_map(static fn (\BackedEnum $case): string => '`' . $case->value . '`', $cases));
    }

    /**
     * @param list<string> $keys
     */
    private static function keyList(array $keys): string
    {
        return implode(', ', array_map(static fn (string $key): string => '`' . $key . '`', $keys));
    }
}
