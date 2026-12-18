<?php

declare(strict_types=1);

namespace voku\AgentLearning;

/** What history-compact did, or would do, to history/recall-selections.jsonl. */
final readonly class SelectionHistoryCompaction
{
    public function __construct(
        public int $bytesBefore,
        public int $bytesAfter,
        public int $linesBefore,
        public int $linesAfter,
        public int $compilations,
        public int $compactedEvents,
        public int $events,
        public bool $written,
    ) {
    }

    public function changed(): bool
    {
        return $this->bytesAfter !== $this->bytesBefore;
    }

    public function savedBytes(): int
    {
        return $this->bytesBefore - $this->bytesAfter;
    }
}
