<?php

declare(strict_types=1);

namespace voku\AgentLearning\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CliSubcommandHelpTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function commandsAskedForHelp(): iterable
    {
        foreach (['validate', 'proposal-reanchor', 'finding-create'] as $command) {
            foreach (['--help', '-h'] as $flag) {
                yield $command . ' ' . $flag => [$command, $flag];
            }
        }
    }

    #[DataProvider('commandsAskedForHelp')]
    public function testAKnownCommandAskedForHelpPrintsTheUsageAndSucceeds(string $command, string $flag): void
    {
        [$exitCode, $output] = $this->runCli([$command, $flag]);

        self::assertSame(0, $exitCode, $output);
        self::assertStringStartsWith('Usage: agent-learning', $output);
    }

    public function testValidateAskedForHelpRunsNoValidation(): void
    {
        $root = sys_get_temp_dir() . '/agent-learning-subcommand-help-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($root . '/findings/validated', 0777, true));
        self::assertNotFalse(file_put_contents($root . '/findings/validated/broken.json', '{not json'));

        [$failingExit] = $this->runCli(['validate', '--root', $root]);
        self::assertSame(1, $failingExit, 'the fixture root fails validation');

        [$exitCode, $output] = $this->runCli(['validate', '--root', $root, '--help']);

        self::assertSame(0, $exitCode, $output);
        self::assertStringStartsWith('Usage: agent-learning', $output);
        self::assertStringNotContainsString('broken.json', $output);
    }

    public function testTheGlobalHelpAndAnUnknownCommandBehaveAsBefore(): void
    {
        foreach ([[], ['help'], ['--help'], ['-h']] as $arguments) {
            [$exitCode, $output] = $this->runCli($arguments);
            self::assertSame(0, $exitCode, $output);
            self::assertStringStartsWith('Usage: agent-learning', $output);
        }

        foreach ([['no-such-command'], ['no-such-command', '--help']] as $arguments) {
            [$exitCode, $output] = $this->runCli($arguments);
            self::assertSame(1, $exitCode, $output);
            self::assertStringStartsWith('Unknown command: no-such-command', $output);
        }
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string}
     */
    private function runCli(array $arguments): array
    {
        $output = [];
        $exitCode = 0;
        exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, __DIR__ . '/../bin/agent-learning', ...$arguments])) . ' 2>&1', $output, $exitCode);

        return [$exitCode, implode("\n", $output)];
    }
}
