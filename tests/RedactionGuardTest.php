<?php

declare(strict_types=1);

namespace voku\AgentLearning\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLearning\RedactionGuard;
use voku\AgentLearning\ValidationException;

final class RedactionGuardTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>|string}> */
    public static function secrets(): iterable
    {
        $texts = [
            'password = s',
            'token: a unit',
            'API-KEY:abc',
            'ms-Mcs-AdmPwd = x',
            'token=...',
            'OPENAI_API_KEY=sk-abc',
            'export DB_PASSWORD="hunter2"',
            "MYSQL_ROOT_PASSWORD: 'hunter2'",
            'GITHUB_TOKEN = ghp_abc',
            'STRIPE_SECRET_KEY=sk_live_abc',
            'AWS_SECRET_ACCESS_KEY=abc/def',
            'OAUTH_CLIENT_SECRET=0815',
            '{"token":"abc"}',
            '{"api_key": "abc"}',
            '{"env":{"OPENAI_API_KEY": "sk-abc"}}',
            '„password=x“',
            "\u{2028}token=x",
            "\fapi_key=x",
            "DB_PASSWORD=\tx",
            "{\"token\":\t\"x\"}",
        ];
        foreach ($texts as $text) {
            yield 'text ' . $text => [$text];
            yield 'record text ' . $text => [['note' => $text]];
            yield 'record text on its second line ' . $text => [['note' => "first\n" . $text]];
        }
        yield 'record key' => [['note' => 'x', 'token' => 'abc']];
        yield 'after very long white space' => ['A_TOKEN=' . str_repeat(' ', 1_500_000) . '$ password=x'];
        yield 'after a very long word' => [['note' => str_repeat('a', 1_100_000), 'other' => 'password=x']];
        yield 'text at the end of a field' => [['note' => 'password=']];
        yield 'record name' => [['password=x' => 1]];
        yield 'nested record key' => [['env' => [['DB_PASSWORD' => 'abc']]]];
    }

    /** @param array<string, mixed>|string $value */
    #[DataProvider('secrets')]
    public function testRejectsASecretAssignment(array|string $value): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('sensitive-data match');
        (new RedactionGuard())->assertSafeValue($value, 'record.json');
    }

    /** @return iterable<string, array{array<string, mixed>|string}> */
    public static function harmlessValues(): iterable
    {
        $texts = [
            'tokens = 5',
            'csrf_token: string',
            '$next_token = $page->next();',
            'GITHUB_TOKEN: ${{ github.token }}',
            'OPENAI_API_KEY=$KEY composer test',
            'OPENAI_API_KEY=<key> or OPENAI_API_KEY=... or OPENAI_API_KEY="…"',
            "OPENAI_API_KEY: ''",
            '${GITHUB_TOKEN:-unset}',
            "secrets:\n  NPM_TOKEN:\n    required: true",
            'self::DB_PASSWORD => 1',
            'App\Auth\RToken: a value object',
            'rg "\bpassword=" src',
            'rg "\npassword=" src',
            'CACHE_KEY=abc',
            "return \$valid\n    ? self::API_TOKEN\n    : null;",
            '{"token": "..."}',
            '{"token": 5, "password": null, "api_key": {"type": "string"}}',
        ];
        foreach ($texts as $text) {
            yield 'text ' . $text => [$text];
            yield 'record text ' . $text => [['note' => "first\n" . $text]];
        }
        yield 'record text with a keyword at the end of a line' => [['note' => "return \$valid\n    ? \$token\n    : null;\n\nReset a password\n================"]];
        yield 'record key without a literal text' => [['token' => 5, 'password' => null, 'api_key' => '']];
    }

    /** @param array<string, mixed>|string $value */
    #[DataProvider('harmlessValues')]
    public function testAcceptsNamesReferencesAndPlaceholders(array|string $value): void
    {
        (new RedactionGuard())->assertSafeValue($value, 'record.json');
        $this->addToAssertionCount(1);
    }

    /** Known gaps, listed in agent-learning's docs/record-formats.md: the guard is no secret scanner. */
    #[DataProvider('secretsInOtherForms')]
    public function testDoesNotRecognizeASecretInAnotherForm(string $value): void
    {
        (new RedactionGuard())->assertSafeValue($value, 'record.json');
        $this->addToAssertionCount(1);
    }

    /** @return iterable<array{string}> */
    public static function secretsInOtherForms(): iterable
    {
        yield ['secret=abc'];
        yield ['client_secret: abc'];
        yield ['{"access_token":"abc"}'];
        yield ['Authorization: Bearer abcdef0123456789'];
        yield ['ghp_abcdefghijklmnopqrstuvwxyz0123456789'];
        yield ['-----BEGIN PRIVATE KEY-----'];
        yield ['https://user:hunter2@example.org/'];
        yield ["'password' => 'abc'"];
    }
}
