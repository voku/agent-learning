<?php

declare(strict_types=1);

namespace voku\AgentLearning\Catalog;

use voku\AgentLearning\Finding;

final readonly class FindingProjection
{
    /**
     * @param list<string> $scope
     * @param list<array<string, mixed>> $evidence
     * @param list<string> $proposalIds
     */
    public function __construct(
        public string $id,
        public string $status,
        public string $taskId,
        public string $session,
        public string $createdAt,
        public string $observation,
        public ?string $validatedConclusion,
        public array $scope,
        public array $evidence,
        public array $proposalIds,
        public string $confidence = '',
        /**
         * The recorded validated_at, else the creation time, because `finding-create` records a confirmed conclusion.
         * For a validated Finding that is when it was confirmed; consolidating one without validated_at records that
         * moment instead. Null without a conclusion.
         */
        public ?string $validatedAt = null,
    ) {
    }

    /** @param list<string> $proposalIds */
    public static function fromFinding(Finding $finding, array $proposalIds): self
    {
        sort($proposalIds, SORT_STRING);

        return new self(
            $finding->id,
            $finding->status->value,
            $finding->taskId,
            $finding->session,
            $finding->createdAt,
            $finding->observation,
            $finding->validatedConclusion,
            $finding->scope,
            $finding->evidence,
            $proposalIds,
            $finding->confidence,
            $finding->validatedConclusion === null
                ? null
                : (is_string($finding->raw['validated_at'] ?? null) ? $finding->raw['validated_at'] : $finding->createdAt),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'task_id' => $this->taskId,
            'session' => $this->session,
            'created_at' => $this->createdAt,
            'observation' => $this->observation,
            'validated_conclusion' => $this->validatedConclusion,
            'validated_at' => $this->validatedAt,
            'confidence' => $this->confidence,
            'scope' => $this->scope,
            'evidence' => $this->evidence,
            'proposal_ids' => $this->proposalIds,
        ];
    }
}
