<?php

declare(strict_types=1);

namespace voku\AgentLearning\Catalog;

use voku\AgentLearning\ConstraintSpecification;
use voku\AgentLearning\Proposal;

final readonly class ProposalProjection
{
    /**
     * @param list<string> $scope
     * @param list<string> $sourceFindingIds
     * @param list<string> $sourceTaskIds
     * @param list<string> $validation
     * @param list<string> $supersedesProposalIds
     * @param list<string> $conflictsWithProposalIds
     */
    public function __construct(
        public string $id,
        public string $status,
        public string $createdAt,
        public string $action,
        public ?string $targetType,
        public ?string $target,
        public array $scope,
        public array $sourceFindingIds,
        public array $sourceTaskIds,
        public ?string $proposedChange,
        public string $reason,
        public ?string $boundary,
        public array $validation,
        public string $proposedBy,
        public ?string $approvedBy,
        public ?string $approvedAt,
        public array $supersedesProposalIds,
        public array $conflictsWithProposalIds,
        public ?string $correctsProposalId,
        // The lifecycle moments ProposalTransitionManager already writes into
        // the record when a proposal is acknowledged, applied or retired. Each
        // pair is null exactly when that transition has not happened, which is
        // an absence and not a gap. Declared last and optional so positional
        // construction written against the earlier shape keeps compiling.
        public ?string $acknowledgedAt = null,
        public ?string $acknowledgedBy = null,
        public ?string $appliedAt = null,
        public ?string $appliedBy = null,
        public ?string $retiredAt = null,
        public ?string $retiredBy = null,
        public ?string $rejectedAt = null,
        public ?string $rejectedBy = null,
        // Why the proposal was made. `reason` holds the reason of the decision once one is recorded.
        public ?string $proposalReason = null,
        // The wording the change replaces, when it replaces some.
        public ?string $currentWording = null,
        // The rule a constraint Proposal asks for. Approving the Proposal approves all of it.
        public ?ConstraintSpecification $constraint = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'created_at' => $this->createdAt,
            'action' => $this->action,
            'target_type' => $this->targetType,
            'target' => $this->target,
            'scope' => $this->scope,
            'source_findings' => $this->sourceFindingIds,
            'source_tasks' => $this->sourceTaskIds,
            'current_wording' => $this->currentWording,
            'proposed_change' => $this->proposedChange,
            'constraint' => $this->constraint?->toArray(),
            'reason' => $this->reason,
            'proposal_reason' => $this->proposalReason,
            'boundary' => $this->boundary,
            'validation' => $this->validation,
            'proposed_by' => $this->proposedBy,
            'approved_by' => $this->approvedBy,
            'approved_at' => $this->approvedAt,
            'rejected_by' => $this->rejectedBy,
            'rejected_at' => $this->rejectedAt,
            'acknowledged_by' => $this->acknowledgedBy,
            'acknowledged_at' => $this->acknowledgedAt,
            'applied_by' => $this->appliedBy,
            'applied_at' => $this->appliedAt,
            'retired_by' => $this->retiredBy,
            'retired_at' => $this->retiredAt,
        ];
    }

    /** A recorded transition field, or null when the record carries none. */
    private static function recordedString(Proposal $proposal, string $key): ?string
    {
        $value = $proposal->raw[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /** @param list<string> $sourceTaskIds */
    public static function fromProposal(Proposal $proposal, array $sourceTaskIds): self
    {
        sort($sourceTaskIds, SORT_STRING);

        $supersedes = [];
        $rawSupersedes = $proposal->raw['supersedes_proposal_id'] ?? null;
        if (is_string($rawSupersedes) && $rawSupersedes !== '') {
            $supersedes[] = $rawSupersedes;
        }
        sort($supersedes, SORT_STRING);

        $conflicts = [];
        $rawConflicts = $proposal->raw['conflicts_with'] ?? [];
        if (is_array($rawConflicts)) {
            foreach ($rawConflicts as $reference) {
                if (is_string($reference) && $reference !== '') {
                    $conflicts[] = $reference;
                }
            }
        }
        $conflicts = array_values(array_unique($conflicts));
        sort($conflicts, SORT_STRING);

        $corrects = $proposal->raw['corrects_proposal_id'] ?? null;

        return new self(
            $proposal->id,
            $proposal->status->value,
            $proposal->createdAt,
            $proposal->action->value,
            $proposal->targetType,
            $proposal->target,
            $proposal->scope,
            $proposal->sourceFindings,
            $sourceTaskIds,
            $proposal->new,
            $proposal->reason,
            $proposal->boundary,
            $proposal->validation,
            $proposal->proposedBy,
            $proposal->approvedBy,
            $proposal->approvedAt,
            $supersedes,
            $conflicts,
            is_string($corrects) && $corrects !== '' ? $corrects : null,
            self::recordedString($proposal, 'acknowledged_at'),
            self::recordedString($proposal, 'acknowledged_by'),
            self::recordedString($proposal, 'applied_at'),
            self::recordedString($proposal, 'applied_by'),
            self::recordedString($proposal, 'retired_at'),
            self::recordedString($proposal, 'retired_by'),
            self::recordedString($proposal, 'rejected_at'),
            self::recordedString($proposal, 'rejected_by'),
            self::recordedString($proposal, 'proposal_reason'),
            $proposal->old,
            $proposal->constraint,
        );
    }
}
