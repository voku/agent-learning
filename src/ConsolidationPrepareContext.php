<?php

declare(strict_types=1);

namespace voku\AgentLearning;

/**
 * What a `prepare` run was given, so the commands it prints can repeat it.
 */
final readonly class ConsolidationPrepareContext
{
    /**
     * @param list<string> $selectorArgs  the original selection as CLI arguments (--finding, --task, --scope, --since, --until)
     * @param list<string> $guidancePaths the --guidance paths, as given
     */
    public function __construct(
        public string $root,
        public ?string $taskIdPattern = null,
        public array $guidancePaths = [],
        public ?string $outputPath = null,
        public array $selectorArgs = [],
    ) {
    }
}
