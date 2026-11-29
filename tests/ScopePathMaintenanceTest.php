<?php

declare(strict_types=1);

namespace voku\AgentLearning\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use voku\AgentLearning\Action;
use voku\AgentLearning\DreamWarning;
use voku\AgentLearning\EvidenceQualityAuditor;
use voku\AgentLearning\GuidanceType;
use voku\AgentLearning\Proposal;
use voku\AgentLearning\ProposalStatus;
use voku\AgentLearning\ScopePathMaintenanceResolver;

/**
 * Stale guidance scope after a file move is a maintenance signal, not a reason
 * to retire the lesson (agent-learning#217).
 */
final class ScopePathMaintenanceTest extends TestCase
{
    private string $projectRoot;

    protected function setUp(): void
    {
        $this->projectRoot = sys_get_temp_dir() . '/scope-maintenance-' . bin2hex(random_bytes(8));
        mkdir($this->projectRoot, 0o777, true);
        $this->git('init', '-q');
        $this->write('src/Dogfood/Runner.php', "<?php\n// runner\n");
        $this->write('src/Dogfood/Probe.php', "<?php\n// probe\n");
        $this->write('docs/agents/dogfood/real-issue-acceptance.md', "# Acceptance\n\nReal issues only.\n");
        $this->write('src/Mixed/A.php', "<?php\n// a\n");
        $this->write('src/Mixed/B.php', "<?php\n// b\n");
        $this->write('src/Removed.php', "<?php\n// removed\n");
        $this->write('src/Kept/Service.php', "<?php\n// kept\n");
        $this->commit('initial');

        mkdir($this->projectRoot . '/tools', 0o777, true);
        mkdir($this->projectRoot . '/docs/dogfood', 0o777, true);
        mkdir($this->projectRoot . '/left', 0o777, true);
        mkdir($this->projectRoot . '/right', 0o777, true);
        $this->git('mv', 'src/Dogfood', 'tools/Dogfood');
        $this->git('mv', 'docs/agents/dogfood/real-issue-acceptance.md', 'docs/dogfood/real-issue-acceptance.md');
        $this->git('mv', 'src/Mixed/A.php', 'left/A.php');
        $this->git('mv', 'src/Mixed/B.php', 'right/B.php');
        $this->git('rm', '-q', 'src/Removed.php');
        $this->commit('move and delete');
        // A fresh checkout has no empty directory left behind by the moves.
        rmdir($this->projectRoot . '/src/Mixed');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->projectRoot));
    }

    public function testAMovedDirectoryOrFileGetsTheSingleCurrentPathAsARescopeCandidate(): void
    {
        $resolver = new ScopePathMaintenanceResolver();

        self::assertSame('tools/Dogfood', $resolver->resolve($this->projectRoot, 'src/Dogfood')['candidate'] ?? null);
        self::assertSame('docs/dogfood/real-issue-acceptance.md', $resolver->resolve($this->projectRoot, 'docs/agents/dogfood/real-issue-acceptance.md')['candidate'] ?? null);

        $warnings = $this->audit([$this->proposal('proposal.2026-08-14.d7d793', ['src/Dogfood', 'docs/agents/dogfood/real-issue-acceptance.md'])]);

        self::assertSame(['guidance_scope_rescope_candidate'], $this->codes($warnings));
        self::assertSame([
            'proposal.2026-08-14.d7d793:scope:docs/agents/dogfood/real-issue-acceptance.md -> docs/dogfood/real-issue-acceptance.md',
            'proposal.2026-08-14.d7d793:scope:src/Dogfood -> tools/Dogfood',
        ], $warnings[0]->evidenceIds);
    }

    public function testADeletedOrAmbiguousTargetGetsAnExplicitMaintenanceSignalAndNoInventedPath(): void
    {
        $resolver = new ScopePathMaintenanceResolver();
        $deleted = $resolver->resolve($this->projectRoot, 'src/Removed.php');
        $ambiguous = $resolver->resolve($this->projectRoot, 'src/Mixed');

        self::assertNotNull($deleted);
        self::assertNotNull($ambiguous);
        self::assertSame([ScopePathMaintenanceResolver::NO_RENAME_HISTORY, null], [$deleted['state'], $deleted['candidate']]);
        self::assertSame([ScopePathMaintenanceResolver::AMBIGUOUS, null, ['left', 'right']], [$ambiguous['state'], $ambiguous['candidate'], $ambiguous['candidates']]);

        $warnings = $this->audit([$this->proposal('proposal.2026-08-14.c969ec', ['src/Removed.php', 'src/Mixed'])]);

        self::assertSame(['guidance_scope_maintenance_required'], $this->codes($warnings));
        self::assertSame([
            'proposal.2026-08-14.c969ec:scope:src/Mixed (ambiguous: left, right)',
            'proposal.2026-08-14.c969ec:scope:src/Removed.php (no_rename_history)',
        ], $warnings[0]->evidenceIds);
    }

    public function testAnUnchangedValidScopeOrInactiveGuidanceGetsNoSignal(): void
    {
        self::assertNull((new ScopePathMaintenanceResolver())->resolve($this->projectRoot, 'src/Kept'));

        $warnings = $this->audit([
            $this->proposal('proposal.2026-08-14.aaa001', ['src/Kept', 'src/Kept/Service.php']),
            // Retired guidance is no longer active, so its stale scope needs no maintenance.
            $this->proposal('proposal.2026-08-20.c2a001', ['src/Dogfood'], ProposalStatus::RETIRED),
        ]);

        self::assertSame([], $this->codes($warnings));
    }

    public function testAProjectRootWithoutGitHistoryReportsMaintenanceInsteadOfGuessing(): void
    {
        $plain = sys_get_temp_dir() . '/scope-maintenance-plain-' . bin2hex(random_bytes(8));
        mkdir($plain, 0o777, true);
        try {
            $resolution = (new ScopePathMaintenanceResolver())->resolve($plain, 'src/Dogfood');

            self::assertNotNull($resolution);
            self::assertSame(ScopePathMaintenanceResolver::NO_RENAME_HISTORY, $resolution['state']);
            self::assertNull($resolution['candidate']);
        } finally {
            rmdir($plain);
        }
    }

    public function testANumericNameInARenameChainStaysAStringAndDoesNotAbortDream(): void
    {
        $this->write('notes', "lesson\n");
        $this->commit('notes');
        $this->git('mv', 'notes', '2024');
        $this->commit('numeric');
        $this->git('mv', '2024', 'final.md');
        $this->commit('final');

        $resolver = new ScopePathMaintenanceResolver();
        $chain = $resolver->resolve($this->projectRoot, 'notes');

        self::assertNotNull($chain);
        self::assertSame([ScopePathMaintenanceResolver::RESCOPE_CANDIDATE, 'final.md'], [$chain['state'], $chain['candidate']]);

        $this->git('mv', 'final.md', '2025');
        $this->commit('numeric again');
        $numeric = (new ScopePathMaintenanceResolver())->resolve($this->projectRoot, 'notes');
        self::assertNotNull($numeric);
        self::assertSame('2025', $numeric['candidate'], 'A numeric current name is still a string path.');
    }

    public function testAProjectRootInsideALargerRepositoryReadsPathsRelativeToItself(): void
    {
        $this->write('pkg/src/Old.php', "<?php\n// old\n");
        $this->commit('package');
        $this->git('mv', 'pkg/src/Old.php', 'pkg/src/New.php');
        $this->commit('rename inside package');

        $resolution = (new ScopePathMaintenanceResolver())->resolve($this->projectRoot . '/pkg', 'src/Old.php');

        self::assertNotNull($resolution);
        self::assertSame([ScopePathMaintenanceResolver::RESCOPE_CANDIDATE, 'src/New.php'], [$resolution['state'], $resolution['candidate']]);
    }

    public function testAnAbsoluteScopePathFollowsTheReviewQueueRule(): void
    {
        $resolver = new ScopePathMaintenanceResolver();

        self::assertNull($resolver->resolve($this->projectRoot, $this->projectRoot . '/src/Kept/Service.php'), 'An existing absolute path is not stale.');
        $missing = $resolver->resolve($this->projectRoot, $this->projectRoot . '/src/Removed.php');
        self::assertNotNull($missing);
        self::assertSame([ScopePathMaintenanceResolver::NO_RENAME_HISTORY, null], [$missing['state'], $missing['candidate']]);
    }

    /**
     * @param list<Proposal> $proposals
     * @return list<DreamWarning>
     */
    private function audit(array $proposals): array
    {
        $byId = [];
        foreach ($proposals as $proposal) {
            $byId[$proposal->id] = $proposal;
        }
        $warnings = (new EvidenceQualityAuditor())->audit([], $byId, [], [], $this->projectRoot, 30, new DateTimeImmutable('2026-11-29T00:00:00+00:00'));

        // Only the scope warnings are under test; lineage completeness is covered elsewhere.
        return array_values(array_filter($warnings, static fn (DreamWarning $warning): bool => str_starts_with($warning->code, 'guidance_scope_')));
    }

    /**
     * @param list<DreamWarning> $warnings
     * @return list<string>
     */
    private function codes(array $warnings): array
    {
        return array_map(static fn (DreamWarning $warning): string => $warning->code, $warnings);
    }

    /**
     * @param list<string> $scope
     */
    private function proposal(string $id, array $scope, ProposalStatus $status = ProposalStatus::APPROVED): Proposal
    {
        return new Proposal(
            $id,
            '2026-08-14T01:00:00+00:00',
            Action::ADD,
            GuidanceType::MEMORY->value,
            'memory.dogfood',
            $scope,
            ['finding.2026-08-14.001'],
            null,
            'Dogfood runners are orchestration only.',
            'Reason',
            'Boundary',
            ['phpunit'],
            $status,
            'tester',
            'reviewer',
            '2026-08-14T01:00:00+00:00',
            [],
            patternKey: 'dogfood.orchestration_only',
        );
    }

    private function write(string $path, string $contents): void
    {
        $absolute = $this->projectRoot . '/' . $path;
        if (!is_dir(dirname($absolute))) {
            mkdir(dirname($absolute), 0o777, true);
        }
        file_put_contents($absolute, $contents);
    }

    private function commit(string $message): void
    {
        $this->git('add', '-A');
        $this->git('-c', 'user.email=fixture@example.invalid', '-c', 'user.name=fixture', '-c', 'commit.gpgsign=false', 'commit', '-q', '-m', $message);
    }

    private function git(string ...$arguments): void
    {
        $command = 'git -C ' . escapeshellarg($this->projectRoot) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1';
        exec($command, $output, $exit);
        self::assertSame(0, $exit, $command . "\n" . implode("\n", $output));
    }
}
