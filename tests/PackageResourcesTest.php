<?php

declare(strict_types=1);

namespace voku\AgentLearning\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLearning\PackageResources;

/** @internal */
final class PackageResourcesTest extends TestCase
{
    public function testSkillsRootExists(): void
    {
        self::assertDirectoryExists(PackageResources::skillsRoot());
    }

    public function testConsumerSkillsExistAndHaveSkillMd(): void
    {
        $skills = PackageResources::consumerSkills();
        self::assertNotEmpty($skills);
        self::assertArrayHasKey('agent-learning-consumer', $skills);
        self::assertArrayHasKey('agent-learning-note', $skills);
        self::assertArrayHasKey('agent-skill-promotion', $skills);
        self::assertArrayHasKey('agent-hard-constraint-author', $skills);
        self::assertArrayHasKey('agent-learning-ctx-evidence', $skills);
        self::assertArrayNotHasKey('agent-learning-maintainer', $skills);

        foreach ($skills as $id => $path) {
            self::assertDirectoryExists($path, "Skill directory for {$id} must exist.");
            self::assertFileExists($path . '/SKILL.md', "SKILL.md for {$id} must exist.");
        }
    }

    /** A host installs these skills next to its own: neither may name a second root or let an agent validate its own Finding. */
    public function testConsumerSkillsLeaveTheRootToTheCliAndValidationToAHuman(): void
    {
        foreach (PackageResources::consumerSkills() as $id => $path) {
            $skill = file_get_contents($path . '/SKILL.md');
            self::assertIsString($skill);
            self::assertStringNotContainsString('infra/doc/agent-learning', $skill, $id);
        }

        $consumer = (string) file_get_contents(PackageResources::consumerSkills()['agent-learning-consumer'] . '/SKILL.md');
        self::assertStringContainsString('Never validate your own Finding.', $consumer);
        self::assertStringContainsString('never create a second one', $consumer);
    }

    public function testMaintainerSkillsExistAndHaveSkillMd(): void
    {
        $skills = PackageResources::maintainerSkills();
        self::assertArrayHasKey('agent-learning-maintainer', $skills);
        self::assertArrayNotHasKey('agent-learning-consumer', $skills);

        foreach ($skills as $id => $path) {
            self::assertDirectoryExists($path, "Skill directory for {$id} must exist.");
            self::assertFileExists($path . '/SKILL.md', "SKILL.md for {$id} must exist.");
        }
    }

    public function testConsumerInstructionFragmentExists(): void
    {
        $fragment = PackageResources::consumerInstructionFragment();
        self::assertNotNull($fragment);
        self::assertFileExists($fragment);
        $content = file_get_contents($fragment);
        self::assertIsString($content);
        self::assertStringContainsString('Agent Learning', $content);
        // The host knows where its Learning root is (init.json learning_root); a literal path here is wrong for every host that moved it.
        self::assertStringContainsString('{{learning_root}}', $content);
        self::assertStringNotContainsString('.agent-loop/learning', $content);
    }

    public function testConstraintPrecedentsRootExists(): void
    {
        self::assertSame('examples/constraints', PackageResources::CONSTRAINT_PRECEDENTS);
        self::assertDirectoryExists(PackageResources::constraintPrecedentsRoot());
        self::assertFileExists(PackageResources::constraintPrecedentsRoot() . '/phpstan/rules/NoHardcodedHostPathRule.php');
        self::assertFileExists(PackageResources::constraintPrecedentsRoot() . '/php-cs-fixer/fixers/ForbiddenNativeStringFunctionFixer.php');
    }
}
