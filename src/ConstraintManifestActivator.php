<?php

declare(strict_types=1);

namespace voku\AgentLearning;

final class ConstraintManifestActivator
{
    /** Proposal states activation accepts. */
    public const array ACTIVATABLE_STATUSES = [ProposalStatus::APPROVED, ProposalStatus::APPLIED];

    /**
     * @param array<string, Finding> $findingsById
     */
    public function activate(
        string $root,
        string $proposalPath,
        ?string $outputPath,
        array $findingsById,
        bool $overwrite = false,
        ?string $projectRoot = null,
        ?string $activeConstraintsDir = null,
    ): string {
        $proposal = (new ProposalValidator())->validateFile($proposalPath, $findingsById);
        if ($proposal->targetType !== GuidanceType::CONSTRAINT->value || $proposal->constraint === null) {
            throw new ValidationException($proposalPath, null, $proposal->id, 'constraint activation requires a constraint proposal');
        }

        if (!in_array($proposal->status, self::ACTIVATABLE_STATUSES, true)) {
            throw new ValidationException($proposalPath, null, $proposal->id, 'constraint activation requires an approved or applied proposal');
        }

        (new ConstraintPromotionValidator())->validate($proposal, $proposalPath, null, $findingsById);

        $paths = new LearningProjectPaths();
        $resolvedProjectRoot = $paths->projectRootForLearningRoot($root, $projectRoot);
        $this->assertProjectFileExists($resolvedProjectRoot, $proposal->constraint->targetRulePath, $proposalPath, $proposal->id, 'target rule file');
        foreach ($proposal->constraint->registrationFiles as $registrationFile) {
            $this->assertProjectFileExists($resolvedProjectRoot, $registrationFile, $proposalPath, $proposal->id, 'registration file');
        }

        $manifestPath = $outputPath;
        if ($manifestPath === null || trim($manifestPath) === '') {
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $proposal->constraint->ruleId) !== 1 || str_contains($proposal->constraint->ruleId, '..')) {
                throw new ValidationException($proposalPath, null, $proposal->id, 'constraint rule_id may only contain letters, digits, dots, underscores and hyphens');
            }
            $manifestPath = self::defaultManifestPath($root, $proposal->constraint->ruleId, $activeConstraintsDir);
        }

        if (is_file($manifestPath) && !$overwrite) {
            throw new ValidationException($manifestPath, null, $proposal->id, 'constraint manifest already exists; pass --overwrite to replace it');
        }

        if (!is_dir(dirname($manifestPath)) && !mkdir(dirname($manifestPath), 0777, true) && !is_dir(dirname($manifestPath))) {
            throw new ValidationException($manifestPath, null, $proposal->id, 'cannot create constraint manifest directory');
        }

        $manifest = [
            'schema_version' => '1.0',
            'id' => 'constraint.' . $proposal->constraint->ruleId,
            'engine' => $proposal->constraint->engine->value,
            'rule_identifier' => $proposal->constraint->ruleId,
            'scope' => $proposal->constraint->scope,
            'validation_commands' => $proposal->constraint->validationCommands,
            'source_proposal' => $proposal->id,
            'status' => 'active',
        ];

        $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $written = file_put_contents($manifestPath, $json . "\n");
        if ($written === false) {
            throw new ValidationException($manifestPath, null, $proposal->id, 'cannot write constraint manifest');
        }

        return $manifestPath;
    }

    /** Where activation writes the manifest when no output path is given. */
    public static function defaultManifestPath(string $root, string $ruleId, ?string $activeConstraintsDir = null): string
    {
        return (new LearningProjectPaths())->activeConstraintsDirectory($root, $activeConstraintsDir) . '/constraint.' . $ruleId . '.json';
    }

    private function assertProjectFileExists(
        string $projectRoot,
        string $relativePath,
        string $proposalPath,
        string $proposalId,
        string $label,
    ): void {
        $path = $projectRoot . '/' . ltrim($relativePath, '/');
        if (!is_file($path)) {
            throw new ValidationException($proposalPath, null, $proposalId, $label . ' does not exist: ' . $relativePath);
        }
    }
}
