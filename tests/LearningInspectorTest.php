<?php

declare(strict_types=1);

namespace voku\AgentLearning\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLearning\Action;
use voku\AgentLearning\FindingStatus;
use voku\AgentLearning\FindingTransitionManager;
use voku\AgentLearning\LearningInspector;
use voku\AgentLearning\LearningRootResolver;
use voku\AgentLearning\ProposalStatus;
use voku\AgentLearning\ProposalTransitionManager;
use voku\AgentLearning\RecordAction;
use voku\AgentLearning\ValidationException;

final class LearningInspectorTest extends TestCase
{
    private const string FINDING = 'finding.2026-06-08.001';

    private const string REPORT = 'finding.2026-06-09.001';

    private const string PROPOSAL = 'proposal.2026-06-08.001';

    private const string NOTHING = 'proposal.2026-06-10.001';

    private const string NOTE = 'learning-note.2026-06-11.aaaaaa';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/learning-inspector-' . bin2hex(random_bytes(8));
        foreach (['findings/validated', 'findings/candidate', 'proposals/candidate', 'notes/active', 'history', 'src'] as $directory) {
            mkdir($this->root . '/' . $directory, 0777, true);
        }
        $finding = $this->fixture('findings/' . self::FINDING);
        $this->write('findings/validated/' . self::FINDING, $finding);
        $this->write('findings/candidate/' . self::REPORT, [
            ...$finding,
            'id' => self::REPORT,
            'task_id' => 'PROJECT-77',
            'created_at' => '2026-06-09T10:00:00+00:00',
            'validated_conclusion' => null,
            'validation_status' => 'unverified',
            'status' => 'candidate',
            'confidence' => 'low',
        ]);
        $proposal = [...$this->fixture('proposals/' . self::PROPOSAL), 'status' => 'candidate', 'approved_by' => null, 'approved_at' => null];
        $this->write('proposals/candidate/' . self::PROPOSAL, $proposal);
        $this->write('proposals/candidate/' . self::NOTHING, [
            ...$proposal,
            'id' => self::NOTHING,
            'created_at' => '2026-06-10T12:00:00+00:00',
            'action' => 'NO_DURABLE_LEARNING',
            'target_type' => null,
            'target' => null,
            'scope' => [],
            'old' => null,
            'new' => null,
            'boundary' => null,
            'validation' => [],
        ]);
        file_put_contents($this->root . '/src/proof.php', "<?php\n");
        $this->write('notes/active/' . self::NOTE, [
            'schema_version' => '1.0',
            'id' => self::NOTE,
            'pattern_key' => 'test.bootstrap',
            'status' => 'active',
            'scope' => ['src/'],
            'tags' => [],
            'source_findings' => [self::FINDING],
            'source_proposals' => [],
            'validation_case' => ['given' => 'a package', 'when' => 'it is installed', 'then' => 'its CLI starts'],
            'repository_evidence' => [['source_ref' => 'src/proof.php', 'sha256' => hash('sha256', "<?php\n")]],
            'content' => [
                'title' => 'Start from either vendor directory',
                'context' => 'A Composer package with a CLI.',
                'guidance' => 'Look for both autoloaders.',
                'why_it_works' => 'One of the two always exists.',
                'when_to_apply' => 'When a package ships a bin file.',
                'when_not_to_apply' => 'When it ships none.',
                'verification' => 'Run the CLI in both places.',
                'symptoms' => null,
                'failed_approaches' => [],
                'root_cause' => null,
                'examples' => [],
            ],
            'created_at' => '2026-06-11T10:00:00+00:00',
            'updated_at' => '2026-06-11T10:00:00+00:00',
            'retired_reason' => null,
        ]);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testTheOverviewListsEveryRecordNewestFirstAndSaysWhatItWaitsFor(): void
    {
        $overview = $this->inspector()->overview();

        self::assertSame('1.0', $overview['schema_version']);
        self::assertSame(
            [self::NOTE => null, self::NOTHING => 'decision', self::REPORT => 'check', self::PROPOSAL => 'decision', self::FINDING => null],
            array_column($overview['records'], 'waiting_for', 'id'),
        );
        self::assertSame(1, $overview['counts']['findings']['candidate']);
        self::assertSame(2, $overview['counts']['proposals']['candidate']);
        self::assertSame(['active' => 1, 'retired' => 0], $overview['counts']['notes']);
        self::assertSame(['PROJECT-1234'], array_column($overview['records'], 'tasks', 'id')[self::NOTE]);
    }

    public function testAConfirmedFindingWaitsUntilANoteTakesItUp(): void
    {
        unlink($this->root . '/notes/active/' . self::NOTE . '.json');

        self::assertSame('handling', array_column($this->inspector()->overview()['records'], 'waiting_for', 'id')[self::FINDING]);
        self::assertSame('handling', $this->show(self::FINDING)['waiting_for']);
    }

    public function testANoteWhoseProofChangedWaitsForNewEvidence(): void
    {
        self::assertSame(['evidence_current:src/proof.php'], $this->show(self::NOTE)['signals']);

        file_put_contents($this->root . '/src/proof.php', "<?php // changed\n");

        $note = $this->show(self::NOTE);
        self::assertSame('evidence', $note['waiting_for']);
        self::assertSame(['evidence_review_needed:src/proof.php'], $note['signals']);
        self::assertSame([], $note['actions']);
    }

    public function testAFindingIsShownWithEverythingThatWasMadeFromIt(): void
    {
        $finding = $this->show(self::FINDING);

        self::assertSame('finding', $finding['kind']);
        self::assertSame(
            [['proposal', self::PROPOSAL, 'candidate'], ['proposal', self::NOTHING, 'candidate'], ['note', self::NOTE, 'active']],
            array_map(static fn (array $related): array => [$related['relation'], $related['id'], $related['status']], $finding['related']),
        );
        self::assertSame('agent_alpha', $finding['record']['created_by']);
        self::assertStringStartsWith('A Composer bin script', self::text($finding['record']['hypothesis']));
    }

    public function testAProposalIsShownWithItsSourceAndTheFactsOfTheQueue(): void
    {
        $proposal = $this->show(self::PROPOSAL);

        self::assertSame([['relation' => 'source', 'kind' => 'finding', 'id' => self::FINDING, 'status' => 'validated']], array_map(
            static fn (array $related): array => array_diff_key($related, ['title' => true]),
            $proposal['related'],
        ));
        self::assertSame(['target_source_unresolved:agent-learning-cli'], $proposal['signals']);
        self::assertSame(['proposal-approve', 'proposal-reject'], array_column($proposal['actions'], 'command'));
        self::assertSame(['proposal-reject', 'proposal-acknowledge'], array_column($this->show(self::NOTHING)['actions'], 'command'));
    }

    public function testAnUnknownIdHasNoRecord(): void
    {
        self::assertNull($this->inspector()->show('finding.2026-01-01.999'));
        [$exit, , $error] = $this->cli('show', 'finding.2026-01-01.999');
        self::assertSame(1, $exit);
        self::assertStringContainsString('no Finding, Proposal or LearningNote has this ID', $error);
    }

    public function testBothCommandsPrintJsonAndText(): void
    {
        [$exit, $json] = $this->cli('overview', '--format', 'json');
        self::assertSame(0, $exit);
        self::assertJsonStringEqualsJsonString(json_encode($this->inspector()->overview(), JSON_THROW_ON_ERROR), $json);

        [$exit, $json] = $this->cli('show', self::PROPOSAL, '--format', 'json');
        self::assertSame(0, $exit);
        self::assertJsonStringEqualsJsonString(json_encode($this->show(self::PROPOSAL), JSON_THROW_ON_ERROR), $json);

        self::assertStringContainsString(self::REPORT . ' [candidate, waits for check]', $this->cli('overview')[1]);
        self::assertStringContainsString('possible: proposal-approve -> approved (needs actor)', $this->cli('show', self::PROPOSAL)[1]);
        self::assertSame(1, $this->cli('overview', '--format', 'xml')[0]);
    }

    /** @return iterable<string, array{0: Action}> */
    public static function actionValues(): iterable
    {
        foreach (Action::cases() as $action) {
            yield $action->value => [$action];
        }
    }

    #[DataProvider('actionValues')]
    public function testApprovalIsOfferedExactlyWhereTheOwnerDoesNotAlwaysRefuseIt(Action $action): void
    {
        $offered = array_map(static fn (RecordAction $possible): string => $possible->command, RecordAction::forProposal(ProposalStatus::CANDIDATE, $action));

        self::assertSame($action->canBeApproved(), in_array('proposal-approve', $offered, true));
        self::assertSame($action === Action::NO_DURABLE_LEARNING, in_array('proposal-acknowledge', $offered, true));
    }

    public function testAReportNeedsAConclusionOnlyToBeConfirmed(): void
    {
        self::assertSame(
            ['validated' => ['actor', 'conclusion'], 'invalidated' => ['actor'], 'rejected' => ['actor']],
            array_column($this->show(self::REPORT)['actions'], 'requires', 'status'),
        );
    }

    /** @return iterable<string, array{0: list<string>, 1: string}> */
    public static function decisions(): iterable
    {
        yield 'approve' => [['proposal-approve', self::PROPOSAL, '--by', 'Ada'], 'proposals/approved/' . self::PROPOSAL];
        yield 'reject' => [['proposal-reject', self::PROPOSAL, '--by', 'Ada', '--reason', 'Not needed.'], 'proposals/rejected/' . self::PROPOSAL];
        yield 'acknowledge' => [['proposal-acknowledge', self::NOTHING, '--by', 'Ada', '--reason', 'Agreed.'], 'proposals/acknowledged/' . self::NOTHING];
        yield 'confirm a report' => [['finding-transition', self::REPORT, 'validated', '--by', 'Ada', '--conclusion', 'It is so.'], 'findings/validated/' . self::REPORT];
    }

    /** @param list<string> $command */
    #[DataProvider('decisions')]
    public function testADecisionIsTakenAboutTheRecordThatWasShown(array $command, string $result): void
    {
        $revision = $this->show($command[1])['revision'];
        $file = $this->root . '/' . (str_starts_with($command[1], 'finding') ? 'findings' : 'proposals') . '/candidate/' . $command[1] . '.json';
        $shown = (string) file_get_contents($file);
        file_put_contents($file, $shown . "\n");

        [$exit, , $error] = $this->cli(...$command, ...['--revision', $revision]);
        self::assertSame(1, $exit);
        self::assertStringContainsString('the record changed after it was shown', $error);
        self::assertSame($shown . "\n", file_get_contents($file));

        file_put_contents($file, $shown);
        [$exit, , $error] = $this->cli(...$command, ...['--revision', $revision]);
        self::assertSame(0, $exit, $error);
        self::assertFileExists($this->root . '/' . $result . '.json');
    }

    /** @return iterable<string, array{0: list<string>, 1: string}> */
    public static function waitingDecisions(): iterable
    {
        yield 'approve' => [['proposal-approve', self::PROPOSAL], 'proposals/candidate/' . self::PROPOSAL];
        yield 'reject a report' => [['finding-transition', self::REPORT, 'rejected'], 'findings/candidate/' . self::REPORT];
    }

    /** @param list<string> $command */
    #[DataProvider('waitingDecisions')]
    public function testAChangeMadeWhileTheDecisionWaitsForItsTurnIsNotOverwritten(array $command, string $file): void
    {
        if (!is_dir('/proc/self/fd')) {
            self::markTestSkipped('Needs /proc to see that the other process waits for the lock.');
        }
        $revision = $this->show($command[1])['revision'];
        $lock = fopen($this->root . '/history/.transition.lock', 'c');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX));
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/agent-learning', ...$command, '--by', 'Ada', '--revision', $revision, '--root', $this->root],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $pid = proc_get_status($process)['pid'];
        // The process inherits the handle of this one, so it waits once it has a second one.
        $handles = 0;
        for ($i = 0; $i < 500 && $handles < 2; ++$i) {
            usleep(10_000);
            $handles = count(array_filter(
                glob('/proc/' . $pid . '/fd/*') ?: [],
                static fn (string $descriptor): bool => str_ends_with((string) @readlink($descriptor), '/.transition.lock'),
            ));
        }
        self::assertSame(2, $handles);
        $changed = [...$this->read($file), 'proposed_by' => 'another program', 'created_by' => 'another program'];
        $this->write($file, $changed);
        flock($lock, LOCK_UN);
        $error = (string) stream_get_contents($pipes[2]);

        self::assertSame(1, proc_close($process));
        self::assertStringContainsString('the record changed after it was shown', $error);
        self::assertSame($changed, $this->read($file));
    }

    public function testAHostGetsTheSameRefusal(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('read it again before you decide');
        (new FindingTransitionManager())->transition($this->root, self::REPORT, FindingStatus::REJECTED, 'Ada', revision: str_repeat('0', 64));
    }

    public function testADecidedProposalKeepsWhyItWasProposed(): void
    {
        (new ProposalTransitionManager())->reject($this->root, self::PROPOSAL, 'Ada', 'Covered by a check.');

        $proposal = $this->show(self::PROPOSAL);
        self::assertNull($proposal['waiting_for']);
        self::assertSame('Covered by a check.', $proposal['record']['reason']);
        self::assertSame('The package should stay usable in any Composer project.', $proposal['record']['proposal_reason']);
        self::assertSame('Ada', $proposal['record']['rejected_by']);
        self::assertSame([], $proposal['actions']);
    }

    public function testAProjectThatRecordedNothingYetHasAnEmptyOverview(): void
    {
        $learning = $this->root . '/fresh/.agent-loop/learning';
        mkdir(dirname($learning), 0777, true);
        [$missing, $json] = $this->cli('overview', '--root', $learning, '--format', 'json');
        mkdir($learning);
        [$empty, $sameJson] = $this->cli('overview', '--root', $learning, '--format', 'json');

        self::assertSame([0, 0], [$missing, $empty]);
        self::assertSame($json, $sameJson);
        self::assertSame([], json_decode($json, true, 512, JSON_THROW_ON_ERROR)['records'] ?? null);

        file_put_contents($learning . '/something.txt', '');
        self::assertSame(1, $this->cli('overview', '--root', $learning)[0], 'a directory with other files is no learning root');
        self::assertSame(1, $this->cli('overview', '--root', $this->root . '/fresh')[0]);
        self::assertSame(1, $this->cli('overview', '--root', $this->root . '/fresh/typo')[0]);
    }

    public function testAFreshProjectIsFoundFromItsDirectoryToo(): void
    {
        $project = $this->root . '/fresh';
        mkdir($project . '/.agent-loop', 0777, true);
        mkdir($project . '/src/deep', 0777, true);
        $json = $this->cli('overview', '--root', $project . '/.agent-loop/learning', '--format', 'json')[1];
        $resolver = new LearningRootResolver();

        self::assertSame([0, $json, ''], $this->cli('overview', '--root', $project, '--format', 'json'));
        self::assertSame(realpath($project) . '/.agent-loop/learning', $resolver->unusedLearningRoot(startDirectory: $project . '/src/deep'));

        file_put_contents($project . '/.agent-loop/init.json', '{"paths":{"learning_root":"docs/learning"}}');
        self::assertSame($project . '/docs/learning', $resolver->unusedLearningRoot($project));
        mkdir($project . '/docs/learning/findings', 0777, true);
        self::assertNull($resolver->unusedLearningRoot($project));
        self::assertNull($resolver->unusedLearningRoot(startDirectory: $project . '/src/deep'));
    }

    public function testTheTextListNamesRecordsThatWaitForNothingToo(): void
    {
        $text = $this->cli('overview')[1];

        foreach ([self::NOTE . ' [active]', self::NOTHING . ' [candidate, waits for decision]', self::REPORT . ' [candidate, waits for check]', self::PROPOSAL . ' [candidate, waits for decision]', self::FINDING . ' [validated]'] as $line) {
            self::assertStringContainsString("\n" . $line . "\n", $text);
        }
    }

    public function testNewestFirstComparesMomentsAndNotTheirWriting(): void
    {
        $file = 'findings/candidate/' . self::REPORT;
        // 23:30 in New York is later than 02:00 UTC of the next day.
        $this->write($file, [...$this->read($file), 'created_at' => '2026-06-07T23:30:00-04:00']);
        $file = 'findings/validated/' . self::FINDING;
        $this->write($file, [...$this->read($file), 'created_at' => '2026-06-08T02:00:00+00:00']);

        self::assertSame([self::REPORT, self::FINDING], array_slice(array_column($this->inspector()->overview()['records'], 'id'), -2));
    }

    public function testAProposalIsShownWithTheWordingItReplaces(): void
    {
        $record = $this->show(self::PROPOSAL)['record'];

        self::assertSame('Call a consuming-project-only script directly.', $record['current_wording']);
        self::assertStringStartsWith('Call the packaged Composer bin entrypoint', self::text($record['proposed_change']));
        self::assertNull($record['constraint']);
    }

    public function testAConstraintIsShownInFull(): void
    {
        $constraint = [
            'rule_id' => 'app.no_direct_query', 'engine' => 'phpstan', 'rule_class_name' => 'App\\NoDirectQueryRule',
            'target_rule_path' => 'tools/PHPStan/NoDirectQueryRule.php', 'registration_files' => ['phpstan.neon'], 'scope' => ['src/'],
            'violation' => 'A query outside a repository.', 'allowed_boundaries' => ['src/Repository/'], 'detectability' => 'syntax_local',
            'false_positive_risk' => 'low', 'validation_commands' => ['composer phpstan'], 'example_rule_paths' => [],
        ];
        $file = 'proposals/candidate/' . self::PROPOSAL;
        $this->write($file, [...$this->read($file), 'action' => 'ADD', 'target_type' => 'constraint', 'target' => null, 'old' => null, 'critical_incident' => true, 'constraint' => $constraint]);

        self::assertSame($constraint, $this->show(self::PROPOSAL)['record']['constraint']);
    }

    public function testAFindingNamesTheRecordsItReplacesAndContradicts(): void
    {
        $file = 'findings/candidate/' . self::REPORT;
        $this->write($file, [...$this->read($file), 'supersedes_findings' => [self::FINDING], 'conflicts_with' => [self::FINDING], 'contradicts_proposal_id' => self::PROPOSAL]);

        $finding = $this->show(self::REPORT);
        self::assertSame(
            [['supersedes', self::FINDING], ['conflicts_with', self::FINDING], ['contradicts', self::PROPOSAL]],
            array_map(static fn (array $related): array => [$related['relation'], $related['id']], $finding['related']),
        );
        self::assertSame('unverified', $finding['record']['validation_status']);
    }

    public function testABlankConclusionStillHasToBeWritten(): void
    {
        $file = 'findings/candidate/' . self::REPORT;
        $this->write($file, [...$this->read($file), 'validated_conclusion' => '  ']);

        self::assertSame(['actor', 'conclusion'], $this->show(self::REPORT)['actions'][0]['requires']);
    }

    public function testARecordBelowItsStatusDirectoryIsShownAndDecided(): void
    {
        mkdir($this->root . '/proposals/candidate/2026');
        $nested = $this->root . '/proposals/candidate/2026/cli.json';
        rename($this->root . '/proposals/candidate/' . self::PROPOSAL . '.json', $nested);

        $revision = $this->show(self::PROPOSAL)['revision'];
        self::assertSame(hash_file('sha256', $nested), $revision);
        self::assertSame(0, $this->cli('proposal-approve', self::PROPOSAL, '--by', 'Ada', '--revision', $revision)[0]);
        self::assertFileDoesNotExist($nested);
        self::assertFileExists($this->root . '/proposals/approved/' . self::PROPOSAL . '.json');
    }

    public function testAnotherTaskIdPatternIsUsedForEveryRecord(): void
    {
        $file = 'findings/validated/' . self::FINDING;
        $this->write($file, [...$this->read($file), 'task_id' => 'ticket #7']);
        $inspector = new LearningInspector($this->root, $this->root, '/^(ticket #|PROJECT-)\d+$/');

        foreach ([self::FINDING, self::PROPOSAL, self::NOTE] as $id) {
            self::assertSame($id, $inspector->show($id)['id'] ?? null);
        }
    }

    public function testAnApprovedProposalCanMakeRoomForAConstraint(): void
    {
        $actions = array_map(static fn (RecordAction $action): array => $action->toArray(), RecordAction::forProposal(ProposalStatus::APPROVED, Action::ADD));

        self::assertSame(['proposal-mark-applied', 'proposal-retire'], array_column($actions, 'command'));
        self::assertSame(['actor', 'reason', 'superseded_by'], $actions[1]['requires']);
    }

    /** @param list<string> $command */
    #[DataProvider('decisions')]
    public function testAnEmptyRevisionDoesNotTurnTheCheckOff(array $command, string $result): void
    {
        foreach ([['--revision'], ['--revision='], ['--revision', '']] as $empty) {
            [$exit, , $error] = $this->cli(...$command, ...$empty);
            self::assertSame(1, $exit);
            self::assertStringContainsString('--revision requires the revision', $error);
        }
        self::assertFileDoesNotExist($this->root . '/' . $result . '.json');
    }

    private function inspector(): LearningInspector
    {
        return new LearningInspector($this->root, $this->root);
    }

    /**
     * @return array{kind: string, waiting_for: ?string, revision: string, record: array<string, mixed>, related: list<array{relation: string, kind: string, id: string, status: ?string, title: string}>, signals: list<string>, actions: list<array{command: string, status: string, requires: list<string>, accepts: list<string>}>, ...}
     */
    private function show(string $id): array
    {
        $shown = $this->inspector()->show($id);
        self::assertNotNull($shown);

        return $shown;
    }

    /** @return array{0: int, 1: string, 2: string} */
    private function cli(string ...$arguments): array
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/agent-learning', ...array_values($arguments), ...match (true) {
                in_array('--root', $arguments, true) => [],
                in_array($arguments[0], ['overview', 'show'], true) => ['--root', $this->root, '--project-root', $this->root],
                default => ['--root', $this->root],
            }],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $error = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $output, $error];
    }

    private static function text(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    /** @return array<mixed> */
    private function fixture(string $name): array
    {
        return self::decode(__DIR__ . '/fixtures/' . $name . '.json');
    }

    /** @return array<mixed> */
    private function read(string $name): array
    {
        return self::decode($this->root . '/' . $name . '.json');
    }

    /** @return array<mixed> */
    private static function decode(string $file): array
    {
        $data = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    /** @param array<mixed> $data */
    private function write(string $name, array $data): void
    {
        file_put_contents($this->root . '/' . $name . '.json', json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function removeDirectory(string $directory): void
    {
        foreach (array_diff(scandir($directory) ?: [], ['.', '..']) as $file) {
            $path = $directory . '/' . $file;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($directory);
    }
}
