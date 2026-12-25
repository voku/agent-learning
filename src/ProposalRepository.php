<?php

declare(strict_types=1);

namespace voku\AgentLearning;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class ProposalRepository
{
    public function __construct(
        private readonly ProposalValidator $validator = new ProposalValidator(),
        private readonly ProposalLifecycle $lifecycle = new ProposalLifecycle(),
        private readonly AppliedGuidanceTargetValidator $appliedGuidanceTargetValidator = new AppliedGuidanceTargetValidator(),
        private readonly ProposalParser $parser = new ProposalParser(),
    ) {
    }

    /**
     * @param array<string, Finding> $findingsById
     *
     * @return array<string, Proposal>
     */
    public function loadAll(string $root, array $findingsById): array
    {
        $proposals = [];
        // A stale target proof is reported once, after every proposal is read, with each target and its count (#254).
        $staleByTarget = [];
        $firstStale = null;
        foreach ($this->lifecycle->directories() as $statusDirectory) {
            foreach ($this->jsonFiles($root . '/proposals/' . $statusDirectory) as $file) {
                $proposal = $this->validator->validateFile($file, $findingsById);
                $this->lifecycle->assertPathMatchesStatus($proposal, $file, $root);
                $staleTarget = $this->appliedGuidanceTargetValidator->staleTarget($proposal, $root, $file);
                if ($staleTarget !== null) {
                    $staleByTarget[$staleTarget] = ($staleByTarget[$staleTarget] ?? 0) + 1;
                    $firstStale ??= [$file, $proposal->id];
                }
                if (isset($proposals[$proposal->id])) {
                    throw new ValidationException($file, null, $proposal->id, 'duplicate proposal ID');
                }
                $proposals[$proposal->id] = $proposal;
            }
        }
        if ($firstStale !== null) {
            throw new ValidationException($firstStale[0], null, $firstStale[1], AppliedGuidanceTargetValidator::staleTargetReason($staleByTarget));
        }

        return $proposals;
    }

    /**
     * Reads every Proposal as it is recorded, without proving its content, its source Findings or its applied
     * target again. For a reader that only needs status and lineage: an edited guidance file must not stop it.
     *
     * @return array<string, Proposal>
     */
    public function loadRecorded(string $root): array
    {
        $proposals = [];
        foreach ($this->lifecycle->directories() as $statusDirectory) {
            foreach ($this->jsonFiles($root . '/proposals/' . $statusDirectory) as $file) {
                $proposal = $this->parser->parseFile($file);
                $this->lifecycle->assertPathMatchesStatus($proposal, $file, $root);
                if (isset($proposals[$proposal->id])) {
                    throw new ValidationException($file, null, $proposal->id, 'duplicate proposal ID');
                }
                $proposals[$proposal->id] = $proposal;
            }
        }

        return $proposals;
    }

    /**
     * @return list<string>
     */
    private function jsonFiles(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory));
        foreach ($iterator as $fileInfo) {
            if (!$fileInfo->isFile() || $fileInfo->getExtension() !== 'json' || $fileInfo->getSize() === 0) {
                continue;
            }
            $files[] = $fileInfo->getPathname();
        }
        sort($files);

        return $files;
    }
}
