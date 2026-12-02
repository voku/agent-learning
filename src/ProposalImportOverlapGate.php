<?php

declare(strict_types=1);

namespace voku\AgentLearning;

/**
 * Refuses to import an ADD proposal whose new wording already exists in an operator-named probe file
 * (for example a repository-root MEMORY.md), measured with the same WordingOverlap the review queue
 * reports. It is a heuristic prefilter for restatements, not a semantic judge: the operator chooses
 * the probe files and the threshold, and omits the probes to import a deliberate deepening anyway.
 */
final readonly class ProposalImportOverlapGate
{
    /**
     * @param array<string, string> $probes probe label (as given by the operator) => file content
     * @param int                   $maxPercent refuse at this share of the wording's 4-word phrases or more
     */
    public function __construct(
        private array $probes,
        private int $maxPercent = 50,
    ) {
        if ($maxPercent < 1 || $maxPercent > 100) {
            throw new ValidationException('', null, null, 'overlap threshold must be between 1 and 100');
        }
    }

    /**
     * Read the probe files; a missing or unreadable probe fails closed because the operator asked for it.
     *
     * @param list<string> $probeFiles relative to the project root, or absolute
     */
    public static function fromFiles(string $projectRoot, array $probeFiles, int $maxPercent = 50): self
    {
        $probes = [];
        foreach ($probeFiles as $probeFile) {
            $path = self::isAbsolute($probeFile) ? $probeFile : rtrim($projectRoot, '/\\') . '/' . $probeFile;
            $content = is_file($path) ? file_get_contents($path) : false;
            if ($content === false) {
                throw new ValidationException($path, null, null, 'overlap probe file not found or unreadable');
            }
            $probes[$probeFile] = $content;
        }

        return new self($probes, $maxPercent);
    }

    /** A POSIX root, a Windows drive (C:/ or C:\\), or a UNC or rooted backslash path. */
    public static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || (strlen($path) >= 3 && ctype_alpha($path[0]) && $path[1] === ':' && ($path[2] === '/' || $path[2] === '\\'));
    }

    /** @param string $source the consolidation result being imported, for the error message */
    public function assertNotRestated(Proposal $proposal, string $source = ''): void
    {
        if ($proposal->action !== Action::ADD || $proposal->new === null || trim($proposal->new) === '') {
            return;
        }

        $overlapping = [];
        $overlap = new WordingOverlap();
        foreach ($this->probes as $file => $content) {
            $match = $overlap->match($file, $proposal->new, $content);
            if ($match->exact || $match->containmentPercent >= $this->maxPercent) {
                $overlapping[] = $file . ' (' . ($match->exact ? 'exact' : $match->containmentPercent . '%') . ')';
            }
        }

        if ($overlapping !== []) {
            throw new ValidationException(
                $source,
                null,
                $proposal->id,
                'proposed wording already exists in ' . implode(', ', $overlapping)
                . '; refine the result, or import without --probe if it is a deliberate deepening',
            );
        }
    }
}
