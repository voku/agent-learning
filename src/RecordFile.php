<?php

declare(strict_types=1);

namespace voku\AgentLearning;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The file of one Finding or Proposal, read once.
 *
 * What is shown, parsed and compared comes from the same bytes, so a decision is bound to what a person saw and not
 * to what another program wrote a moment later. The revision is the SHA-256 of these bytes.
 */
final readonly class RecordFile
{
    private function __construct(
        public string $path,
        public string $recordId,
        public string $content,
        public string $revision,
    ) {
    }

    /** @throws ValidationException when the file cannot be read */
    public static function read(string $path, string $recordId): self
    {
        $content = is_file($path) ? file_get_contents($path) : false;
        if ($content === false) {
            throw new ValidationException($path, null, $recordId, 'cannot read the record');
        }

        return new self($path, $recordId, $content, hash('sha256', $content));
    }

    /** The path of a Finding, or null when the root has none with this ID. */
    public static function findingPath(string $root, string $findingId): ?string
    {
        return self::locate($root . '/findings', (new FindingLifecycle())->directories(), $findingId);
    }

    /** The path of a Proposal, or null when the root has none with this ID. */
    public static function proposalPath(string $root, string $proposalId): ?string
    {
        return self::locate($root . '/proposals', (new ProposalLifecycle())->directories(), $proposalId);
    }

    /** @throws ValidationException when this is no longer the record that was shown */
    public function assertShown(?string $revision): self
    {
        if ($revision !== null && !hash_equals($this->revision, $revision)) {
            throw new ValidationException($this->path, null, $this->recordId, 'the record changed after it was shown; read it again before you decide');
        }

        return $this;
    }

    /** @throws ValidationException when the file was written, moved or removed since it was read */
    public function assertUnchanged(): void
    {
        self::read($this->path, $this->recordId)->assertShown($this->revision);
    }

    public function finding(): Finding
    {
        $finding = (new FindingParser())->parseRecord((new Json())->decodeObject($this->content, $this->path), $this->path);
        if ($finding->id !== $this->recordId) {
            throw new ValidationException($this->path, null, $this->recordId, 'finding file does not carry the requested ID');
        }

        return $finding;
    }

    public function proposal(): Proposal
    {
        $proposal = (new ProposalParser())->parseRecord((new Json())->decodeObject($this->content, $this->path), $this->path);
        if ($proposal->id !== $this->recordId) {
            throw new ValidationException($this->path, null, $this->recordId, 'proposal file does not carry the requested ID');
        }

        return $proposal;
    }

    /**
     * A record is normally `<status>/<id>.json`. The repositories also read files below that directory and under other
     * names, so a record they list is found there too.
     *
     * @param list<string> $directories
     */
    private static function locate(string $base, array $directories, string $id): ?string
    {
        foreach ($directories as $directory) {
            $path = $base . '/' . $directory . '/' . $id . '.json';
            if (is_file($path)) {
                return $path;
            }
        }
        foreach ($directories as $directory) {
            if (!is_dir($base . '/' . $directory)) {
                continue;
            }
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base . '/' . $directory)) as $file) {
                if (!$file instanceof \SplFileInfo || !$file->isFile() || $file->getExtension() !== 'json') {
                    continue;
                }
                $record = json_decode((string) file_get_contents($file->getPathname()), true);
                if (is_array($record) && ($record['id'] ?? null) === $id) {
                    return $file->getPathname();
                }
            }
        }

        return null;
    }
}
