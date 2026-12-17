<?php

declare(strict_types=1);

namespace voku\AgentLearning\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLearning\ProposalRepository;
use voku\AgentLearning\ValidationException;

/** Validation names every target whose applied proposals carry a stale target proof, once, with its count (#254). */
final class AppliedGuidanceStaleHashCountTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/applied-guidance-stale-count-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/proposals/applied', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testEveryStaleTargetIsNamedOnceWithItsCountAndItsRepair(): void
    {
        $memoryRules = ['First memory rule.', 'Second memory rule.', 'Third memory rule.'];
        $this->writeTarget('MEMORY.md', ...$memoryRules);
        $this->writeTarget('AGENTS.md', 'The agents rule.');
        foreach ($memoryRules as $index => $rule) {
            $this->writeAppliedProposal('proposal.2026-06-08.00' . ($index + 1), $rule, 'MEMORY.md');
        }
        $this->writeAppliedProposal('proposal.2026-06-08.004', 'The agents rule.', 'AGENTS.md');

        $this->writeTarget('MEMORY.md', ...[...$memoryRules, 'An unrelated row changed later.']);
        $this->writeTarget('AGENTS.md', 'The agents rule.', 'Another unrelated row.');

        $message = $this->validationFailure();

        self::assertStringContainsString('for 4 applied proposals on 2 target(s): MEMORY.md (3), AGENTS.md (1)', $message);
        self::assertStringContainsString('proposal-reanchor AGENTS.md --auto', $message);
        self::assertStringContainsString('proposal-reanchor MEMORY.md --auto', $message);
        self::assertSame(1, substr_count($message, 'proposal-reanchor MEMORY.md --auto'));
    }

    public function testASingleStaleProposalKeepsTheExistingHint(): void
    {
        $this->writeTarget('MEMORY.md', 'First memory rule.');
        $this->writeAppliedProposal('proposal.2026-06-08.001', 'First memory rule.', 'MEMORY.md');
        $this->writeTarget('MEMORY.md', 'First memory rule.', 'An unrelated row changed later.');

        $message = $this->validationFailure();

        self::assertStringContainsString('record proposal.2026-06-08.001: applied guidance target_content_hash does not match target file: MEMORY.md; the target still satisfies this proposal\'s applied guidance.', $message);
        self::assertStringContainsString('proposal-reanchor MEMORY.md --auto (or proposal-reanchor MEMORY.md --by ACTOR --reason TEXT)', $message);
    }

    public function testCurrentProofsStillLoad(): void
    {
        $this->writeTarget('MEMORY.md', 'First memory rule.');
        $this->writeAppliedProposal('proposal.2026-06-08.001', 'First memory rule.', 'MEMORY.md');

        self::assertArrayHasKey('proposal.2026-06-08.001', (new ProposalRepository())->loadAll($this->root, []));
    }

    private function validationFailure(): string
    {
        try {
            (new ProposalRepository())->loadAll($this->root, []);
        } catch (ValidationException $exception) {
            return $exception->getMessage();
        }
        self::fail('a stale target proof must fail validation.');
    }

    private function writeTarget(string $sourceRef, string ...$rows): void
    {
        file_put_contents($this->root . '/' . $sourceRef, "# Guidance\n\n" . implode("\n\n", $rows) . "\n");
    }

    private function writeAppliedProposal(string $proposalId, string $rule, string $sourceRef): void
    {
        /** @var array<string, mixed> $proposal */
        $proposal = json_decode(
            (string) file_get_contents(__DIR__ . '/fixtures/proposals/proposal.2026-06-08.001.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $proposal['id'] = $proposalId;
        $proposal['action'] = 'ADD';
        $proposal['old'] = null;
        $proposal['new'] = $rule;
        $proposal['target_type'] = 'memory';
        $proposal['target'] = $rule;
        $proposal['status'] = 'applied';
        $proposal['applied_by'] = 'maintainer';
        $proposal['applied_at'] = '2026-08-20T14:00:00+00:00';
        $proposal['commit'] = 'commit123';
        $proposal['applied_validation'] = [
            'command' => 'composer ci',
            'status' => 'passed',
            'exit_code' => 0,
            'commit' => 'commit123',
            'target_source_ref' => $sourceRef,
            'target_content_hash' => (string) hash_file('sha256', $this->root . '/' . $sourceRef),
            'summary' => 'Fixture application evidence.',
        ];

        file_put_contents(
            $this->root . '/proposals/applied/' . $proposalId . '.json',
            json_encode($proposal, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
        );
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
            $child = $path . '/' . $entry;
            is_dir($child) ? $this->removeDirectory($child) : unlink($child);
        }

        rmdir($path);
    }
}
