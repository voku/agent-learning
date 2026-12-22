<?php

declare(strict_types=1);

namespace voku\AgentLearning;

final class RedactionGuard
{
    private const string KEYWORDS = 'password|token|api[_-]?key|ms-Mcs-AdmPwd';

    /** The end of an environment variable's name, in upper case only: `csrf_token: string` is a type, not a secret. */
    private const string VARIABLE_ENDING = '(?-i:_(?:PASSWORD|TOKEN|SECRET|API_?KEY|SECRET_KEY|ACCESS_KEY))';

    /**
     * Three forms in a text: `password = x`, `DB_PASSWORD=x` and `"token":"x"`. The last two need a literal value, one
     * that starts with a letter or a digit, so an empty value, a reference (`$TOKEN`) and a placeholder (`<token>`,
     * `...`) pass. The quantifiers are possessive, so that a long run of spaces cannot exhaust PCRE.
     *
     * `%s` is the space allowed after a keyword. In a record that is no line break, because `? $token` with `: null` on
     * the next line is ordinary code.
     */
    private const string SECRET_PATTERN = '/(?<![a-z0-9_])(?:' . self::KEYWORDS . ')%s*+[=:]\s*+\S'
        . '|' . self::VARIABLE_ENDING . '\h*+[=:]\h*+(?:\\\\*+["\'])?[a-z0-9]'
        . '|(?:"(?:' . self::KEYWORDS . ')|' . self::VARIABLE_ENDING . ')\\\\*+"\s*+:\s*+\\\\*+"[a-z0-9]/i';

    private const string FIELD_NAME_PATTERN = '/(?:\A(?:' . self::KEYWORDS . ')|' . self::VARIABLE_ENDING . ')\z/i';

    /**
     * @param array<string, mixed>|string $value
     */
    public function assertSafeValue(array|string $value, string $file, ?int $line = null, ?string $recordId = null): void
    {
        if (is_string($value) ? $this->hasSecret($value, '\s') : $this->hasSecretField($this->asStored($value))) {
            throw new ValidationException($file, $line, $recordId, 'sensitive-data match');
        }
    }

    private function hasSecret(string $text, string $space = '\h'): bool
    {
        // Not `=== 1`: a text that PCRE cannot check is not safe.
        return preg_match(sprintf(self::SECRET_PATTERN, $space), $text) !== 0;
    }

    /** @param array<array-key, mixed> $fields */
    private function hasSecretField(array $fields): bool
    {
        foreach ($fields as $name => $field) {
            // With the quote that ends it in JSON, which counts as a value: `password=` at the end of a field is refused.
            if ($this->hasSecret($name . '"')) {
                return true;
            }
            if (is_array($field) && $this->hasSecretField($field)) {
                return true;
            }
            if (
                is_string($field)
                && ($this->hasSecret($field . '"')
                    || (preg_match(self::FIELD_NAME_PATTERN, (string) $name) === 1 && preg_match('/\A[a-z0-9]/i', $field) === 1))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The names and texts of the record as they are in its JSON file.
     *
     * @param array<string, mixed> $record
     *
     * @return array<array-key, mixed>
     */
    private function asStored(array $record): array
    {
        $stored = json_decode(json_encode($record, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        return is_array($stored) ? $stored : [];
    }
}
