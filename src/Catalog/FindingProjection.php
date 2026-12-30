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
        public string $hypothesis = '',
        public string $createdBy = '',
        public ?string $validatedBy = null,
        public ?string $classification = null,
        // Why, by whom and when the Finding got its status, when a transition stated a reason.
        public ?string $statusReason = null,
        public ?string $statusChangedBy = null,
        public ?string $statusChangedAt = null,
        /** What the check of the evidence said: unverified, validated or invalidated. */
        public string $validationStatus = '',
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
            self::recordedString($finding, 'hypothesis') ?? '',
            self::recordedString($finding, 'created_by') ?? '',
            self::recordedString($finding, 'validated_by'),
            $finding->classification?->value,
            self::recordedString($finding, 'status_reason'),
            self::recordedString($finding, 'status_changed_by'),
            self::recordedString($finding, 'status_changed_at'),
            $finding->validationStatus,
        );
    }

    /** A recorded field, or null when the record carries none. */
    private static function recordedString(Finding $finding, string $key): ?string
    {
        $value = $finding->raw[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? $value : null;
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
            'created_by' => $this->createdBy,
            'observation' => $this->observation,
            'hypothesis' => $this->hypothesis,
            'validated_conclusion' => $this->validatedConclusion,
            'validated_at' => $this->validatedAt,
            'validated_by' => $this->validatedBy,
            'validation_status' => $this->validationStatus,
            'classification' => $this->classification,
            'status_reason' => $this->statusReason,
            'status_changed_by' => $this->statusChangedBy,
            'status_changed_at' => $this->statusChangedAt,
            'confidence' => $this->confidence,
            'scope' => $this->scope,
            'evidence' => $this->evidence,
            'proposal_ids' => $this->proposalIds,
        ];
    }
}
