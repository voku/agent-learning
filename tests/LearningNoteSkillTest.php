<?php

declare(strict_types=1);

namespace voku\AgentLearning\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLearning\PackageResources;

final class LearningNoteSkillTest extends TestCase
{
    public function testPackageResourcesResolvesShippedSkillsRoot(): void
    {
        self::assertSame('resources/skills', PackageResources::SKILLS);
        self::assertDirectoryExists(PackageResources::skillsRoot());
        self::assertFileExists(PackageResources::skillsRoot() . '/agent-learning-note/SKILL.md');
        self::assertFileExists(PackageResources::skillsRoot() . '/agent-learning-consumer/SKILL.md');
    }

    public function testPackagedSkillUsesTypedOwnerBoundariesAndPreservesAuthority(): void
    {
        $path = __DIR__ . '/../resources/skills/agent-learning-note/SKILL.md';
        self::assertFileExists($path);
        $skill = (string) file_get_contents($path);

        self::assertStringContainsString('name: agent-learning-note', $skill);
        self::assertStringContainsString('agent-learning-note prepare', $skill);
        self::assertStringContainsString('agent-learning-note publish', $skill);
        self::assertStringContainsString('one stable `pattern_key`', $skill);
        self::assertStringContainsString('LearningNote preserves useful prior experience', $skill);
        self::assertStringContainsString('not active guidance', $skill);
        self::assertStringContainsString('Verified current fact', $skill);
        self::assertStringContainsString('Validated historical finding', $skill);
        self::assertStringContainsString('Synthesis', $skill);
        self::assertStringContainsString('Unknown / changed', $skill);
        self::assertStringContainsString('LEARNING_NOTE_COMPLETE', $skill);
        self::assertStringContainsString('LEARNING_NOTE_SKIPPED', $skill);
        self::assertStringContainsString('LEARNING_NOTE_BLOCKED', $skill);
        self::assertStringContainsString('Do not perform whole-repository semantic similarity search', $skill);
        self::assertStringContainsString('must never:', $skill);
        self::assertStringContainsString('approve or apply a Proposal', $skill);
        self::assertStringContainsString('create or activate a Constraint automatically', $skill);
        self::assertStringContainsString('rewrite MEMORY.md', $skill);
        self::assertStringContainsString('Do not persist raw chat/session transcripts', $skill);
    }

    public function testSkillRecordsOnlyProofSourcesAsRepositoryEvidence(): void
    {
        // #246: a recorded file the guidance tells the agent to edit makes the note stale on every correct application.
        $skill = (string) file_get_contents(__DIR__ . '/../resources/skills/agent-learning-note/SKILL.md');

        self::assertStringContainsString('Record in `repository_evidence` only sources that **prove** the lesson', $skill);
        self::assertStringContainsString("Never record a file the note's guidance tells a later agent to edit.", $skill);
        self::assertStringContainsString('record the check that enforces the coupling, not A or B', $skill);
        self::assertStringContainsString('agent-learning-note drop-evidence', $skill);
        self::assertStringContainsString('Never use it to hide drift in a file that proves the lesson.', $skill);
    }

    public function testSkillChecksForARemovableRootCauseBeforeTeachingAWorkaround(): void
    {
        // #249: remove duplicate state or a needless coupling instead of teaching every later agent to work around it.
        $skill = (string) file_get_contents(__DIR__ . '/../resources/skills/agent-learning-note/SKILL.md');

        self::assertStringContainsString('## Root cause before precedent', $skill);
        self::assertStringContainsString('ask whether the problem the Findings record can be removed instead of remembered', $skill);
        self::assertStringContainsString('return `LEARNING_NOTE_SKIPPED` instead of publishing the workaround', $skill);
        self::assertStringContainsString('Recurrence justifies investigation, not automatic promotion.', $skill);
        self::assertStringContainsString('**verified obsolete**', $skill);
        self::assertStringContainsString('show that it fails when the mistake is put back', $skill);
        self::assertStringContainsString('the normal review of the change is enough', $skill);
        self::assertStringNotContainsString('because stronger guidance exists', $skill);
        self::assertStringContainsString('the root cause was checked for removal first', $skill);
    }

    public function testSkillNeverInstructsDirectLearningNoteStorageMutation(): void
    {
        $skill = (string) file_get_contents(__DIR__ . '/../resources/skills/agent-learning-note/SKILL.md');

        self::assertStringNotContainsString('mkdir notes/', $skill);
        self::assertStringNotContainsString('file_put_contents', $skill);
        self::assertStringNotContainsString('cat > notes/', $skill);
        self::assertStringContainsString('Never infer source Findings from chat history or scan `notes/**` directly.', $skill);
        self::assertStringContainsString('do not edit `notes/active/*.json` or `notes/retired/*.json` directly', $skill);
    }

    public function testConsumerSkillRoutesAddLearningNoteToTheDedicatedSkill(): void
    {
        $consumer = (string) file_get_contents(__DIR__ . '/../resources/skills/agent-learning-consumer/SKILL.md');

        self::assertStringContainsString('package-owned `agent-learning-note` skill', $consumer);
        self::assertStringContainsString('agent-learning-note prepare', $consumer);
        self::assertStringContainsString('agent-learning-note publish', $consumer);
        self::assertStringContainsString('never write `notes/**` directly', $consumer);
        self::assertStringContainsString('never required proof that the software task itself is complete', $consumer);
    }

    public function testConsumerSkillExplainsNoDurableLearningLineageSemantics(): void
    {
        $consumer = (string) file_get_contents(__DIR__ . '/../resources/skills/agent-learning-consumer/SKILL.md');

        self::assertStringContainsString('`NO_DURABLE_LEARNING` preserves a real reusable `pattern_key` + `validation_case` lineage', $consumer);
        self::assertStringContainsString('`IGNORE` remains for praise, vague reflection, and one-off noise', $consumer);
        self::assertStringContainsString('finding-classify', $consumer);
        self::assertStringContainsString('Preserve lineage without creating new soft guidance.', $consumer);
    }

    public function testConsumerSkillRoutesStaleAppliedProofsToTheOwnerRecovery(): void
    {
        $consumer = (string) file_get_contents(__DIR__ . '/../resources/skills/agent-learning-consumer/SKILL.md');

        self::assertStringContainsString('Applied guidance proof recovery', $consumer);
        self::assertStringContainsString('proposal-reanchor MEMORY.md', $consumer);
        self::assertStringContainsString('do not edit the Proposal JSON or hash by hand', $consumer);
        self::assertStringContainsString('fails closed if any applied guidance on the file is missing', $consumer);
        self::assertStringContainsString('If the reviewed guidance itself changed or disappeared, do **not** re-anchor it', $consumer);
    }

    public function testConsumerSkillRequiresApprovalBeforeSupersessionReanchor(): void
    {
        $consumer = (string) file_get_contents(__DIR__ . '/../resources/skills/agent-learning-consumer/SKILL.md');

        self::assertStringContainsString("obtain a named human's approval **before editing or committing the target**", $consumer);
        self::assertStringContainsString('Apply the already approved replacement only after reanchoring', $consumer);
        self::assertStringNotContainsString('approve and apply the replacement afterwards', $consumer);

        $recovery = strstr($consumer, 'When that drifted proof and stale proofs share one target');
        self::assertIsString($recovery);
        $paragraph = explode("\n", $recovery)[0];
        $approval = strpos($paragraph, "obtain a named human's approval");
        $reanchor = strpos($paragraph, 'After committing the approved final target text, run `proposal-reanchor');
        $apply = strpos($paragraph, '`proposal-mark-applied`');
        self::assertIsInt($approval);
        self::assertIsInt($reanchor);
        self::assertIsInt($apply);
        self::assertLessThan($reanchor, $approval, 'Approval must precede the reanchor instruction.');
        self::assertLessThan($apply, $reanchor, 'Reanchor must precede proposal-mark-applied.');
    }
}
