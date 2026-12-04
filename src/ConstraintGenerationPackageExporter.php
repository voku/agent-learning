<?php

declare(strict_types=1);

namespace voku\AgentLearning;

final class ConstraintGenerationPackageExporter
{
    /**
     * Bounded package examples used only when the consuming project has no
     * readable rule/fixer precedent of its own. They are implementation aids,
     * not additional constraint semantics.
     *
     * @var array<string, list<string>>
     */
    private const array SHIPPED_PRECEDENT_PATHS = [
        ConstraintEngine::PHPSTAN->value => [
            'phpstan/rules/NoHardcodedHostPathRule.php',
            'phpstan/registration/phpstan.neon.dist',
            'phpstan/fixtures/valid.php',
            'phpstan/fixtures/invalid.php',
            'phpstan/fixtures/boundary.php',
            'phpstan/fixtures/false-positive.php',
        ],
        ConstraintEngine::PHP_CS_FIXER->value => [
            'php-cs-fixer/fixers/ForbiddenNativeStringFunctionFixer.php',
            'php-cs-fixer/registration/.php-cs-fixer.dist.php',
            'php-cs-fixer/fixtures/before.php',
            'php-cs-fixer/fixtures/after.php',
            'php-cs-fixer/fixtures/boundary.php',
            'php-cs-fixer/fixtures/false-positive.php',
            'php-cs-fixer/tests/FixerTestCase.php',
        ],
    ];

    /**
     * @param array<string, Finding> $findingsById
     */
    public function export(
        string $root,
        string $proposalPath,
        string $outputDir,
        array $findingsById,
        ?string $projectRoot = null,
        ?string $taskIdPattern = null,
    ): ConstraintNextStep {
        $proposal = (new ProposalValidator())->validateFile($proposalPath, $findingsById);
        if ($proposal->targetType !== GuidanceType::CONSTRAINT->value || $proposal->constraint === null) {
            throw new ValidationException($proposalPath, null, $proposal->id, 'generation package export requires a constraint proposal');
        }

        (new ConstraintPromotionValidator())->validate($proposal, $proposalPath, null, $findingsById);

        if (!is_dir($outputDir) && !mkdir($outputDir, 0777, true) && !is_dir($outputDir)) {
            throw new ValidationException($outputDir, null, $proposal->id, 'cannot create generation package directory');
        }

        $resolvedProjectRoot = (new LearningProjectPaths())->projectRootForLearningRoot($root, $projectRoot);
        $adoptExisting = $this->canAdoptExistingConstraint($resolvedProjectRoot, $proposal->constraint);

        $sourceFindings = [];
        foreach ($proposal->sourceFindings as $findingId) {
            $finding = $findingsById[$findingId] ?? null;
            if ($finding === null) {
                throw new ValidationException($proposalPath, null, $proposal->id, 'source finding does not exist: ' . $findingId);
            }
            $sourceFindings[] = $finding->raw;
        }

        $this->writeJson($outputDir . '/specification.json', [
            'schema_version' => '1.0',
            'mode' => $adoptExisting ? 'adopt_existing' : 'generate',
            'proposal_id' => $proposal->id,
            'constraint' => $proposal->constraint->toArray(),
        ]);
        $this->writeJson($outputDir . '/source-findings.json', [
            'schema_version' => '1.0',
            'findings' => $sourceFindings,
        ]);
        $this->writeJson($outputDir . '/source-proposals.json', [
            'schema_version' => '1.0',
            'proposal' => $proposal->raw,
        ]);
        $this->writeJson($outputDir . '/examples.json', [
            'schema_version' => '1.0',
            'examples' => $this->loadExamples(
                $root,
                $proposal->constraint->exampleRulePaths,
                $proposal->constraint->engine,
                $projectRoot,
            ),
        ]);
        $this->writeJson($outputDir . '/validation-plan.json', [
            'schema_version' => '1.0',
            'mode' => $adoptExisting ? 'adopt_existing' : 'generate',
            'commands' => $proposal->constraint->validationCommands,
            'expected_fixtures' => $adoptExisting ? [] : ['valid.php', 'invalid.php', 'boundary.php', 'false-positive.php'],
        ]);
        $nextStep = ConstraintNextStep::fromProposal($proposal, $root, $outputDir, $taskIdPattern, $projectRoot);
        $this->writeText(
            $outputDir . '/generation-prompt.md',
            ($adoptExisting ? $this->buildAdoptionPrompt($proposal) : $this->buildGenerationPrompt($proposal)) . "\n" . $nextStep->render(),
        );

        return $nextStep;
    }

    private function canAdoptExistingConstraint(string $projectRoot, ConstraintSpecification $constraint): bool
    {
        if (!is_file($projectRoot . '/' . ltrim($constraint->targetRulePath, '/'))) {
            return false;
        }

        foreach ($constraint->registrationFiles as $registrationFile) {
            if (!is_file($projectRoot . '/' . ltrim($registrationFile, '/'))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string> $examplePaths
     * @return list<array{path: string, content: string}>
     */
    private function loadExamples(
        string $root,
        array $examplePaths,
        ConstraintEngine $engine,
        ?string $configuredProjectRoot,
    ): array
    {
        $examples = [];
        $projectRoot = (new LearningProjectPaths())->projectRootForLearningRoot($root, $configuredProjectRoot);
        foreach ($examplePaths as $path) {
            $absolute = $projectRoot . '/' . ltrim($path, '/');
            $realRoot = realpath($projectRoot);
            $realAbsolute = realpath($absolute);
            if (
                $realRoot === false
                || $realAbsolute === false
                || !str_starts_with($realAbsolute, rtrim($realRoot, '/\\') . DIRECTORY_SEPARATOR)
                || !is_file($realAbsolute)
            ) {
                $examples[] = ['path' => $path, 'content' => ''];
                continue;
            }
            $content = file_get_contents($realAbsolute);
            $examples[] = ['path' => $path, 'content' => $content === false ? '' : $content];
        }

        foreach ($examples as $example) {
            if ($example['content'] !== '') {
                return $examples;
            }
        }

        return $this->loadShippedExamples($engine);
    }

    /**
     * @return list<array{path: string, content: string}>
     */
    private function loadShippedExamples(ConstraintEngine $engine): array
    {
        $relativePaths = self::SHIPPED_PRECEDENT_PATHS[$engine->value] ?? [];
        if ($relativePaths === []) {
            return [];
        }

        $root = PackageResources::constraintPrecedentsRoot();
        $examples = [];
        foreach ($relativePaths as $relativePath) {
            $absolutePath = $root . '/' . $relativePath;
            $content = file_get_contents($absolutePath);
            if ($content === false || $content === '') {
                throw new ValidationException(
                    $absolutePath,
                    null,
                    null,
                    'shipped constraint precedent is missing or unreadable: ' . $relativePath,
                );
            }
            $examples[] = [
                'path' => 'voku/agent-learning/' . PackageResources::CONSTRAINT_PRECEDENTS . '/' . $relativePath,
                'content' => $content,
            ];
        }

        return $examples;
    }

    private function buildAdoptionPrompt(Proposal $proposal): string
    {
        $constraint = $proposal->constraint;
        \assert($constraint instanceof ConstraintSpecification);

        return sprintf(
            "# Constraint Adoption Prompt\n\n"
            . "The repository already contains the configured %s enforcement for `%s`.\n\n"
            . "Existing target path: `%s`\n\n"
            . "Existing registration files:\n%s\n\n"
            . "Do not generate a duplicate rule or synthetic PHP fixtures. Validate the existing enforcement against the approved constraint semantics and historical bad/good states using:\n%s\n\n"
            . "If that validation passes, record the reviewed lineage manifest with the command under \"Next step\". Do not activate the constraint without human approval.\n",
            $constraint->engine->value,
            $constraint->ruleId,
            $constraint->targetRulePath,
            $this->bulletList($constraint->registrationFiles),
            $this->bulletList($constraint->validationCommands),
        );
    }

    private function buildGenerationPrompt(Proposal $proposal): string
    {
        $constraint = $proposal->constraint;
        \assert($constraint instanceof ConstraintSpecification);

        $engineInspectionPrecedent = match ($constraint->engine) {
            ConstraintEngine::PHP_CS_FIXER => 'PHP-CS-Fixer token stream traversal, candidate detection (isCandidate), and safe token mutation',
            ConstraintEngine::PHPCS => 'PHPCS token listener registration (register) and stack pointer navigation (process)',
            ConstraintEngine::CI => 'CI validation logic, exit code semantics, and deterministic failure reporting',
            ConstraintEngine::TEST => 'Test assertion structure, scenario setup, and fixture isolation',
            default => 'PHPStan node selection (getNodeType), AST traversal, and type resolving',
        };

        return sprintf(
            "# Constraint Generation Prompt\n\n"
            . "Generate a repository-local %s rule for `%s`.\n\n"
            . "Rule class: `%s`\n\n"
            . "Target path: `%s`\n\n"
            . "Violation: %s\n\n"
            . "Scope:\n%s\n\n"
            . "Allowed boundaries:\n%s\n\n"
            . "Validation commands:\n%s\n\n"
            . "The candidate must include valid, invalid, boundary, and false-positive fixtures. Do not activate the rule without human approval.\n\n"
            . "## Existing examples and precedent\n\n"
            . "Before implementing the rule, inspect `examples.json`.\n\n"
            . "Use the examples as structural precedent for:\n"
            . "- %s\n"
            . "- Rule/fixer interface, generics, and return types\n"
            . "- Rule error identifiers, error builder usage, and clear violation messaging\n"
            . "- Scope handling, AST inspection, and type resolving\n"
            . "- False-positive avoidance and allowed boundary checks\n"
            . "- Configuration and registration files\n"
            . "- Fixture and test structure (valid, invalid, boundary, and false-positive)\n\n"
            . "Reuse established repository patterns where applicable.\n\n"
            . "Do not blindly copy behavior from an example: the approved ConstraintSpecification remains authoritative. Examples demonstrate implementation patterns, not requirements. Ensure fixtures prove that divergence from examples is intentional and properly tested.\n",
            $constraint->engine->value,
            $constraint->ruleId,
            $constraint->ruleClassName,
            $constraint->targetRulePath,
            $constraint->violation,
            $this->bulletList($constraint->scope),
            $this->bulletList($constraint->allowedBoundaries),
            $this->bulletList($constraint->validationCommands),
            $engineInspectionPrecedent,
        );
    }

    /**
     * @param list<string> $items
     */
    private function bulletList(array $items): string
    {
        if ($items === []) {
            return "- none";
        }

        return implode("\n", array_map(static fn(string $item): string => '- ' . $item, $items));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function writeJson(string $path, array $data): void
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->writeText($path, $json . "\n");
    }

    private function writeText(string $path, string $content): void
    {
        $written = file_put_contents($path, $content);
        if ($written === false) {
            throw new ValidationException($path, null, null, 'cannot write generation package file');
        }
    }
}
