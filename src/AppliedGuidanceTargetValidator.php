<?php

declare(strict_types=1);

namespace voku\AgentLearning;

use RuntimeException;

final readonly class AppliedGuidanceTargetValidator
{
    private const PHYSICAL_TARGET_PROOF_REQUIRED_FROM = '2026-08-09T00:00:00+00:00';

    public function __construct(private LearningRootResolver $rootResolver = new LearningRootResolver())
    {
    }

    public function validate(Proposal $proposal, string $root, string $proposalFile): void
    {
        $staleTarget = $this->staleTarget($proposal, $root, $proposalFile);
        if ($staleTarget !== null) {
            throw new ValidationException($proposalFile, null, $proposal->id, self::staleTargetReason([$staleTarget => 1]));
        }
    }

    /**
     * Like validate(), but a target whose only defect is a stale target_content_hash is returned instead of thrown,
     * so a caller that loads every proposal can report each stale target once with its count (#254).
     *
     * @return string|null the stale target's source ref; null when the proposal is valid
     */
    public function staleTarget(Proposal $proposal, string $root, string $proposalFile): ?string
    {
        if (
            $proposal->status !== ProposalStatus::APPLIED
            || $proposal->targetType === GuidanceType::CONSTRAINT->value
        ) {
            return null;
        }

        // `file` was the generic target type before canonical guidance homes and
        // physical target proofs existed. These records are immutable historical
        // evidence: allow them to remain readable, but do not treat them as a
        // modern applied guidance shape. ProposalTransitionManager rejects new
        // applications with this legacy target type.
        if ($proposal->targetType === 'file') {
            return null;
        }

        // The physical-target proof policy started on 2026-08-09. Applied
        // memory/skill records from before that date remain immutable history,
        // not malformed modern records. New transitions receive their current
        // timestamp and therefore still fail closed when their proof is absent.
        if ($this->isPreProofPolicyRecord($proposal)) {
            return null;
        }

        if (!in_array($proposal->targetType, [GuidanceType::MEMORY->value, GuidanceType::SKILL->value], true)) {
            throw new ValidationException($proposalFile, null, $proposal->id, 'applied guidance has unsupported target_type: ' . (string) $proposal->targetType);
        }

        $validation = $proposal->raw['applied_validation'] ?? null;
        if (!is_array($validation)) {
            throw new ValidationException($proposalFile, null, $proposal->id, 'applied memory/skill proposal requires applied_validation evidence');
        }

        $sourceRef = $validation['target_source_ref'] ?? null;
        if (!is_string($sourceRef) || trim($sourceRef) === '') {
            throw new ValidationException($proposalFile, null, $proposal->id, 'applied memory/skill proposal requires target_source_ref');
        }
        $sourceRef = str_replace('\\', '/', trim($sourceRef));
        if (
            str_starts_with($sourceRef, '/')
            || preg_match('/^[A-Za-z]:\//', $sourceRef) === 1
            || in_array('..', explode('/', $sourceRef), true)
        ) {
            throw new ValidationException($proposalFile, null, $proposal->id, 'target_source_ref must stay inside the configured project root');
        }

        $expectedHash = $validation['target_content_hash'] ?? null;
        if (!is_string($expectedHash) || preg_match('/^[a-f0-9]{64}$/', strtolower(trim($expectedHash))) !== 1) {
            throw new ValidationException($proposalFile, null, $proposal->id, 'applied memory/skill proposal requires target_content_hash as sha256 hex');
        }
        $expectedHash = strtolower(trim($expectedHash));

        try {
            $projectRoot = $this->rootResolver->resolve($root)->projectRoot;
        } catch (RuntimeException $exception) {
            throw new ValidationException($proposalFile, null, $proposal->id, 'cannot resolve project root for applied guidance: ' . $exception->getMessage());
        }

        $targetPath = rtrim($projectRoot, '/\\') . '/' . ltrim($sourceRef, '/');
        $realProjectRoot = realpath($projectRoot);
        $realTargetPath = realpath($targetPath);
        if ($realProjectRoot === false || $realTargetPath === false || !is_file($realTargetPath)) {
            throw new ValidationException($proposalFile, null, $proposal->id, 'applied guidance target does not exist: ' . $sourceRef);
        }

        $projectPrefix = rtrim(str_replace('\\', '/', $realProjectRoot), '/') . '/';
        $normalizedTargetPath = str_replace('\\', '/', $realTargetPath);
        if (!str_starts_with($normalizedTargetPath, $projectPrefix)) {
            throw new ValidationException($proposalFile, null, $proposal->id, 'applied guidance target resolves outside configured project root: ' . $sourceRef);
        }

        $content = file_get_contents($realTargetPath);
        if ($content === false) {
            throw new ValidationException($proposalFile, null, $proposal->id, 'cannot read applied guidance target: ' . $sourceRef);
        }

        // Prove the semantic handoff before treating a whole-file hash mismatch as
        // proof drift. If the reviewed guidance itself changed or disappeared, that
        // is a real semantic mismatch and re-anchoring must not be advertised as the
        // recovery.
        if ($proposal->action === Action::ADD) {
            $this->assertContains($proposal, $proposalFile, $sourceRef, $content, $proposal->new, 'added guidance wording is not present');
        } elseif ($proposal->action === Action::REPLACE) {
            $this->assertContains($proposal, $proposalFile, $sourceRef, $content, $proposal->new, 'replacement guidance wording is not present');
            if ($proposal->old !== null && str_contains($content, $proposal->old)) {
                throw new ValidationException($proposalFile, null, $proposal->id, 'replaced guidance wording is still present in target: ' . $sourceRef);
            }
        } elseif ($proposal->action === Action::DELETE) {
            if ($proposal->old !== null && str_contains($content, $proposal->old)) {
                throw new ValidationException($proposalFile, null, $proposal->id, 'deleted guidance wording is still present in target: ' . $sourceRef);
            }
        } else {
            throw new ValidationException($proposalFile, null, $proposal->id, 'unsupported applied guidance action: ' . $proposal->action->value);
        }

        $actualHash = hash_file('sha256', $realTargetPath);
        if ($actualHash === false) {
            throw new ValidationException($proposalFile, null, $proposal->id, 'cannot hash applied guidance target: ' . $sourceRef);
        }
        return hash_equals($expectedHash, strtolower($actualHash)) ? null : $sourceRef;
    }

    /**
     * The reason a stale target proof fails validation, with each target's repair command; more than one stale
     * proposal names every target and how many applied proposals on it are stale.
     *
     * @param array<string, int> $countsByTarget
     */
    public static function staleTargetReason(array $countsByTarget): string
    {
        if (count($countsByTarget) === 1 && reset($countsByTarget) === 1) {
            $sourceRef = (string) key($countsByTarget);

            return 'applied guidance target_content_hash does not match target file: ' . $sourceRef
                . '; the target still satisfies this proposal\'s applied guidance. If the file changed legitimately, repair the stale target proof with '
                . 'proposal-reanchor ' . $sourceRef . ' --auto (or proposal-reanchor ' . $sourceRef . ' --by ACTOR --reason TEXT). The target-scoped repair fails closed if any applied guidance on that file is missing.';
        }

        $targets = [];
        $repairs = [];
        foreach ($countsByTarget as $sourceRef => $count) {
            $targets[] = $sourceRef . ' (' . $count . ')';
            $repairs[] = 'proposal-reanchor ' . $sourceRef . ' --auto';
        }

        return 'applied guidance target_content_hash does not match target file for ' . array_sum($countsByTarget) . ' applied proposals on '
            . count($countsByTarget) . ' target(s): ' . implode(', ', $targets)
            . '; each target still satisfies its proposals\' applied guidance. If the files changed legitimately, repair each stale target proof with '
            . implode('; ', $repairs) . ' (or --by ACTOR --reason TEXT instead of --auto). The target-scoped repair fails closed if any applied guidance on that file is missing.';
    }

    public function isPreProofPolicyRecord(Proposal $proposal): bool
    {
        $appliedAt = $proposal->raw['applied_at'] ?? null;
        if (!is_string($appliedAt) || trim($appliedAt) === '') {
            return false;
        }

        try {
            return new \DateTimeImmutable($appliedAt) < new \DateTimeImmutable(self::PHYSICAL_TARGET_PROOF_REQUIRED_FROM);
        } catch (\Exception) {
            return false;
        }
    }

    private function assertContains(
        Proposal $proposal,
        string $proposalFile,
        string $sourceRef,
        string $content,
        ?string $wording,
        string $message,
    ): void {
        if ($wording === null || $wording === '' || !str_contains($content, $wording)) {
            throw new ValidationException($proposalFile, null, $proposal->id, $message . ' in target: ' . $sourceRef);
        }
    }
}
