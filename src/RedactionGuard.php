<?php

declare(strict_types=1);

namespace voku\AgentLearning;

final class RedactionGuard
{
    /** `\u201e` would end in a letter or digit and hide the keyword after it, so characters stay as they are. */
    private const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS;

    private const string KEYWORDS = 'password|token|api[_-]?key|ms-Mcs-AdmPwd';

    /** The end of an environment variable's name, in upper case only: `csrf_token: string` is a type, not a secret. */
    private const string VARIABLE_ENDING = '(?-i:_(?:PASSWORD|TOKEN|SECRET|API_?KEY|SECRET_KEY|ACCESS_KEY))';

    /**
     * Three forms: `password = x`, `DB_PASSWORD=x` and `"token":"x"`. An array is matched as JSON, where a line in a
     * string starts after `\n`. The last two forms need a literal value, one that starts with a letter or a digit, so
     * an empty value, a reference (`$TOKEN`) and a placeholder (`<token>`, `...`) pass.
     */
    private const string SECRET_PATTERN = '/(?:(?<![a-z0-9_])|(?<=\\\\(?-i:[fnrt])))(?:' . self::KEYWORDS . ')\s*[=:]\s*\S'
        . '|' . self::VARIABLE_ENDING . '\s*[=:]\h*+(?:\\\\*["\'])?[a-z0-9]'
        . '|(?:"(?:' . self::KEYWORDS . ')|' . self::VARIABLE_ENDING . ')\\\\*"\s*:\s*\\\\*"[a-z0-9]/i';

    /**
     * @param array<string, mixed>|string $value
     */
    public function assertSafeValue(array|string $value, string $file, ?int $line = null, ?string $recordId = null): void
    {
        $text = is_array($value) ? json_encode($value, self::JSON_FLAGS) : $value;
        if (preg_match(self::SECRET_PATTERN, $text) === 1) {
            throw new ValidationException($file, $line, $recordId, 'sensitive-data match');
        }
    }
}
