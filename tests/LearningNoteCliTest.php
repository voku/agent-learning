<?php

declare(strict_types=1);

namespace voku\AgentLearning\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLearning\LearningNoteCandidateContract;
use voku\AgentLearning\LearningNoteContent;
use voku\AgentLearning\ValidationException;

final class LearningNoteCliTest extends TestCase
{
    public function testPreparePublishStatusAndReviewUseOwnerContract(): void
    {
        ['base' => $base, 'root' => $root, 'projectRoot' => $projectRoot] = $this->seedLearningRoot();

        $prepare = $this->executeCli($root, ['prepare', '--finding', 'finding.2026-08-31.001']);
        self::assertSame(0, $prepare['exit_code'], $prepare['output']);
        $prepared = json_decode($prepare['output'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('workflow.owner_boundary', $prepared['pattern_key']);
        self::assertSame('finding.2026-08-31.001', $prepared['findings'][0]['id']);

        $candidate = $base . '/candidate.json';
        file_put_contents($candidate, json_encode([
            'source_findings' => ['finding.2026-08-31.001'],
            'source_proposals' => [],
            'tags' => ['workflow'],
            'repository_evidence' => [[
                'source_ref' => 'src/Example.php',
                'sha256' => hash_file('sha256', $projectRoot . '/src/Example.php'),
            ]],
            'content' => [
                'title' => 'Owner boundary precedent',
                'context' => 'A consumer needed owner-controlled state.',
                'guidance' => 'Use the typed owner boundary.',
                'why_it_works' => 'The consumer no longer reconstructs private state.',
                'when_to_apply' => 'When sibling packages need Learning-owned facts.',
                'when_not_to_apply' => 'When the caller owns the data itself.',
                'verification' => 'Run the owner and installed-consumer regressions.',
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

        $publish = $this->executeCli($root, ['publish', '--input', $candidate]);
        self::assertSame(0, $publish['exit_code'], $publish['output']);
        $published = json_decode($publish['output'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('workflow.owner_boundary', $published['pattern_key']);
        self::assertSame('current', $published['evidence_state']);
        self::assertSame('Use the typed owner boundary.', $published['content']['guidance']);

        $status = $this->executeCli($root, ['status']);
        self::assertSame(0, $status['exit_code'], $status['output']);
        $statusData = json_decode($status['output'], true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(1, $statusData['notes']);
        self::assertSame($published['id'], $statusData['notes'][0]['id']);

        $notePath = $root . '/notes/active/' . $published['id'] . '.json';
        $beforeReview = file_get_contents($notePath);
        self::assertIsString($beforeReview);
        file_put_contents($projectRoot . '/src/Example.php', "<?php\n// changed\n");

        $review = $this->executeCli($root, ['review', $published['id']]);
        self::assertSame(0, $review['exit_code'], $review['output']);
        $reviewData = json_decode($review['output'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($published['id'], $reviewData['note_id']);
        self::assertSame('review_needed', $reviewData['evidence_state']);
        self::assertSame('src/Example.php', $reviewData['repository_evidence'][0]['source_ref']);
        self::assertNotSame(
            $reviewData['repository_evidence'][0]['recorded_sha256'],
            $reviewData['repository_evidence'][0]['current_sha256'],
        );
        self::assertSame('review_needed', $reviewData['repository_evidence'][0]['state']);
        self::assertSame($beforeReview, file_get_contents($notePath));

        file_put_contents($projectRoot . '/src/Example.php', "<?php\n");
        mkdir($projectRoot . '/moved');
        self::assertTrue(rename($projectRoot . '/src/Example.php', $projectRoot . '/moved/Example.php'));
        $reanchor = $this->executeCli($root, [
            'reanchor',
            $published['id'],
            '--from',
            'src/Example.php',
            '--to',
            'moved/Example.php',
        ]);
        self::assertSame(0, $reanchor['exit_code'], $reanchor['output']);
        $reanchored = json_decode($reanchor['output'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('current', $reanchored['evidence_state']);

        $invalidReanchor = $this->executeCli($root, [
            'reanchor',
            $published['id'],
            '--from',
            'moved/Example.php',
            '--to',
            'moved/Missing.php',
        ]);
        self::assertSame(1, $invalidReanchor['exit_code']);
        self::assertStringContainsString('target source is missing', $invalidReanchor['output']);
    }

    /**
     * #246: publish only adds evidence, so a recorded subject file (one the note's guidance tells
     * agents to edit) could not be taken out, and the note went review_needed on every correct
     * application. drop-evidence removes exactly one named source and fails closed otherwise.
     */
    public function testDropEvidenceRemovesOneRecordedSourceAndFailsClosed(): void
    {
        ['base' => $base, 'root' => $root, 'projectRoot' => $projectRoot] = $this->seedLearningRoot();
        file_put_contents($projectRoot . '/src/ExampleTest.php', "<?php\n// enforces the rule\n");
        $candidate = $base . '/candidate.json';
        file_put_contents($candidate, json_encode([
            'source_findings' => ['finding.2026-08-31.001'],
            'repository_evidence' => [
                ['source_ref' => 'src/Example.php', 'sha256' => hash_file('sha256', $projectRoot . '/src/Example.php')],
                ['source_ref' => 'src/ExampleTest.php', 'sha256' => hash_file('sha256', $projectRoot . '/src/ExampleTest.php')],
            ],
            'content' => [
                'title' => 'Coupled files',
                'context' => 'c',
                'guidance' => 'When changing A, also edit src/Example.php.',
                'why_it_works' => 'w',
                'when_to_apply' => 'a',
                'when_not_to_apply' => 'n',
                'verification' => 'v',
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $publish = $this->executeCli($root, ['publish', '--input', $candidate]);
        self::assertSame(0, $publish['exit_code'], $publish['output']);
        $id = json_decode($publish['output'], true, 512, JSON_THROW_ON_ERROR)['id'];
        $notePath = $root . '/notes/active/' . $id . '.json';

        // Applying the lesson edits the subject file, which makes the note stale.
        file_put_contents($projectRoot . '/src/Example.php', "<?php\n// edited as the note says\n");
        $stale = json_decode($this->executeCli($root, ['review', $id])['output'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('review_needed', $stale['evidence_state']);

        $unknown = $this->executeCli($root, ['drop-evidence', $id, '--source-ref', 'src/Missing.php']);
        self::assertSame(1, $unknown['exit_code']);
        self::assertStringContainsString('not recorded on the active note', $unknown['output']);
        $missingOption = $this->executeCli($root, ['drop-evidence', $id]);
        self::assertSame(1, $missingOption['exit_code']);
        self::assertStringContainsString('requires --source-ref PATH', $missingOption['output']);

        $drop = $this->executeCli($root, ['drop-evidence', $id, '--source-ref', 'src/Example.php']);
        self::assertSame(0, $drop['exit_code'], $drop['output']);
        $dropped = json_decode($drop['output'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('current', $dropped['evidence_state']);
        $stored = json_decode((string) file_get_contents($notePath), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['src/ExampleTest.php'], array_column($stored['repository_evidence'], 'source_ref'));
        self::assertSame('When changing A, also edit src/Example.php.', $stored['content']['guidance']);

        $before = file_get_contents($notePath);
        $last = $this->executeCli($root, ['drop-evidence', $id, '--source-ref', 'src/ExampleTest.php']);
        self::assertSame(1, $last['exit_code']);
        self::assertStringContainsString('would remove the last recorded source', $last['output']);
        self::assertSame($before, file_get_contents($notePath));
    }

    public function testPublishRejectsCandidateFieldsTheOwnerWouldIgnore(): void
    {
        ['base' => $base, 'root' => $root] = $this->seedLearningRoot();
        $candidate = $base . '/candidate.json';
        file_put_contents($candidate, json_encode([
            'source_findings' => ['finding.2026-08-31.001'],
            'scope' => ['src/Elsewhere.php'],
            'pattern_key' => 'author.chosen.key',
            'content' => [
                'title' => 'Owner boundary precedent',
                'context' => 'c',
                'guidance' => 'g',
                'why_it_works' => 'w',
                'when_to_apply' => 'a',
                'when_not_to_apply' => 'n',
                'verification' => 'v',
            ],
        ], JSON_THROW_ON_ERROR));

        $publish = $this->executeCli($root, ['publish', '--input', $candidate]);

        self::assertNotSame(0, $publish['exit_code'], $publish['output']);
        self::assertStringContainsString('pattern_key, scope', $publish['output']);
        self::assertStringContainsString('derived from the source Findings', $publish['output']);
        self::assertSame([], glob($root . '/notes/active/*.json') ?: []);
    }

    /**
     * prepare hands over the candidate contract and the publish step, so a host
     * that did not load the skill can author a candidate without guessing
     * (voku/agent-learning#236).
     */
    public function testPrepareHandsOverTheCandidateContractAndThePublishStep(): void
    {
        ['base' => $base, 'root' => $root] = $this->seedLearningRoot();

        $prepare = $this->executeCli($root, ['prepare', '--finding', 'finding.2026-08-31.001']);
        self::assertSame(0, $prepare['exit_code'], $prepare['output']);
        $prepared = json_decode($prepare['output'], true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(LearningNoteCandidateContract::toArray(), $prepared['candidate_contract']);
        // #246: the handed-over contract says which sources may be recorded, not only their shape.
        self::assertContains(
            'repository_evidence records only sources that prove the lesson (the test, code or configuration enforcing it), never a file the guidance tells an agent to edit: any byte change of a recorded file marks the note review_needed, which withholds it from Recall.',
            $prepared['candidate_contract']['rules'],
        );
        self::assertSame('publish_learning_note', $prepared['next_action']['kind']);
        self::assertSame('agent-learning-note', $prepared['next_action']['required_skill']);
        self::assertSame('learning_note', $prepared['next_action']['expected_artifact']);
        self::assertStringContainsString('LearningNote', $prepared['next_action']['complete_when']);
        $template = $prepared['next_action']['command_templates'][0];
        self::assertSame(['vendor/bin/agent-learning-note', 'publish', '--root', $root, '--input', '{CANDIDATE_JSON}'], $template['argv']);
        self::assertSame(['CANDIDATE_JSON'], array_keys($template['placeholders']));

        // A candidate built from the handed-over contract alone publishes through the printed argv.
        $candidate = ['source_findings' => ['finding.2026-08-31.001'], 'content' => []];
        foreach ($prepared['candidate_contract']['content']['required'] as $key) {
            $candidate['content'][$key] = 'Value for ' . $key . '.';
        }
        $input = $base . '/candidate.json';
        file_put_contents($input, json_encode($candidate, JSON_THROW_ON_ERROR));
        $argv = array_map(static fn (string $argument): string => $argument === '{CANDIDATE_JSON}' ? $input : $argument, $template['argv']);
        $publish = $this->executeCli($root, array_slice($argv, 1), withRoot: false);
        self::assertSame(0, $publish['exit_code'], $publish['output']);
        self::assertStringStartsWith('learning-note.', json_decode($publish['output'], true, 512, JSON_THROW_ON_ERROR)['id']);
    }

    /** The contract prepare hands over is the one publish enforces. */
    public function testCandidateContractIsPinnedToWhatPublishValidates(): void
    {
        $contract = LearningNoteCandidateContract::toArray();
        $fields = [...$contract['fields']['required'], ...$contract['fields']['optional']];
        sort($fields);
        $accepted = LearningNoteCandidateContract::CANDIDATE_FIELDS;
        sort($accepted);
        self::assertSame($accepted, $fields);
        self::assertContains('id', $contract['fields']['optional']);
        self::assertSame([], array_intersect(LearningNoteCandidateContract::OWNER_DERIVED, LearningNoteCandidateContract::CANDIDATE_FIELDS));

        $content = [];
        foreach (LearningNoteContent::REQUIRED_KEYS as $key) {
            $content[$key] = 'text';
        }
        $full = [...$content, 'symptoms' => 's', 'failed_approaches' => ['f'], 'root_cause' => 'r', 'examples' => ['e']];
        self::assertSame(
            [...LearningNoteContent::REQUIRED_KEYS, ...LearningNoteContent::OPTIONAL_KEYS],
            array_keys(LearningNoteContent::fromArray($full, 'candidate.json')->toArray()),
        );
        LearningNoteContent::fromArray($content, 'candidate.json');

        foreach (LearningNoteContent::REQUIRED_KEYS as $key) {
            $missing = $content;
            unset($missing[$key]);
            try {
                LearningNoteContent::fromArray($missing, 'candidate.json');
                self::fail('content.' . $key . ' is listed as required but publish accepts a candidate without it');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('content.' . $key . ' ', $exception->getMessage());
            }
        }

        ['base' => $base, 'root' => $root] = $this->seedLearningRoot();
        foreach (LearningNoteCandidateContract::REQUIRED_FIELDS as $field) {
            $candidate = ['source_findings' => ['finding.2026-08-31.001'], 'content' => $content];
            unset($candidate[$field]);
            $input = $base . '/without-' . $field . '.json';
            file_put_contents($input, json_encode($candidate, JSON_THROW_ON_ERROR));
            $publish = $this->executeCli($root, ['publish', '--input', $input]);
            self::assertNotSame(0, $publish['exit_code'], $field . ' is listed as required but publish accepted a candidate without it');
            self::assertStringContainsString($field, $publish['output']);
        }
    }

    /**
     * Findings selected by `agent-learning prepare --task-id-pattern` can be
     * prepared and published by the note owner under the same pattern.
     */
    public function testPrepareAndPublishAcceptTheTaskIdPattern(): void
    {
        ['base' => $base, 'root' => $root] = $this->seedLearningRoot('custom:54');
        $pattern = '/^custom:\d+$/';

        $default = $this->executeCli($root, ['prepare', '--finding', 'finding.2026-08-31.001']);
        self::assertNotSame(0, $default['exit_code'], $default['output']);

        $prepare = $this->executeCli($root, ['prepare', '--finding', 'finding.2026-08-31.001', '--task-id-pattern', $pattern]);
        self::assertSame(0, $prepare['exit_code'], $prepare['output']);
        $prepared = json_decode($prepare['output'], true, 512, JSON_THROW_ON_ERROR);
        $argv = $prepared['next_action']['command_templates'][0]['argv'];
        self::assertSame(['--task-id-pattern', $pattern], array_slice($argv, 4, 2));

        $input = $base . '/candidate.json';
        file_put_contents($input, json_encode([
            'source_findings' => ['finding.2026-08-31.001'],
            'content' => array_fill_keys(LearningNoteContent::REQUIRED_KEYS, 'text'),
        ], JSON_THROW_ON_ERROR));
        $argv = array_map(static fn (string $argument): string => $argument === '{CANDIDATE_JSON}' ? $input : $argument, $argv);
        $publish = $this->executeCli($root, array_values(array_slice($argv, 1)), withRoot: false);
        self::assertSame(0, $publish['exit_code'], $publish['output']);
    }

    /**
     * @return array{base: string, root: string, projectRoot: string}
     */
    private function seedLearningRoot(string $taskId = 'TEST-54'): array
    {
        $base = sys_get_temp_dir() . '/learning-note-cli-' . bin2hex(random_bytes(6));
        $root = $base . '/learning';
        $projectRoot = $base . '/project';
        mkdir($root . '/findings/validated', 0777, true);
        mkdir($projectRoot . '/src', 0777, true);
        file_put_contents($projectRoot . '/src/Example.php', "<?php\n");
        file_put_contents($root . '/config.json', json_encode([
            'schema_version' => '1.0',
            'project_root' => '../project',
            'constraint_generation_dir' => 'constraint-generation',
            'active_constraints_dir' => 'constraints/active',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        file_put_contents($root . '/findings/validated/finding.2026-08-31.001.json', json_encode([
            'id' => 'finding.2026-08-31.001',
            'task_id' => $taskId,
            'session' => 'session_TEST-54',
            'created_at' => '2026-08-31T20:00:00+00:00',
            'created_by' => 'test',
            'scope' => ['src/'],
            'observation' => 'A consumer reconstructed owner behavior.',
            'evidence' => [['type' => 'manual_verification', 'summary' => 'Reproduced in the fixture.']],
            'hypothesis' => 'The missing owner boundary causes drift.',
            'validated_conclusion' => 'The owner boundary must remain explicit.',
            'confidence' => 'high',
            'validation_status' => 'validated',
            'status' => 'validated',
            'sensitivity' => 'public',
            'classification' => 'ADD_LEARNING_NOTE',
            'pattern_key' => 'workflow.owner_boundary',
            'validation_case' => [
                'given' => 'A later related task.',
                'when' => 'The same owner boundary applies.',
                'then' => 'The prior case is available as precedent.',
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

        return ['base' => $base, 'root' => $root, 'projectRoot' => $projectRoot];
    }

    /**
     * @param list<string> $arguments
     * @return array{exit_code: int, output: string}
     */
    private function executeCli(string $root, array $arguments, bool $withRoot = true): array
    {
        $parts = [
            escapeshellarg(PHP_BINARY),
            escapeshellarg(__DIR__ . '/../bin/agent-learning-note'),
        ];
        foreach ($arguments as $argument) {
            $parts[] = escapeshellarg($argument);
        }
        if ($withRoot) {
            $parts[] = '--root';
            $parts[] = escapeshellarg($root);
        }
        $parts[] = '2>&1';

        exec(implode(' ', $parts), $output, $exitCode);

        return [
            'exit_code' => $exitCode,
            'output' => implode("\n", $output),
        ];
    }
}
