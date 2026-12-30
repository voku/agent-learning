<?php

declare(strict_types=1);

namespace voku\AgentLearning;

/**
 * One decision the owner accepts for a record in its current status.
 *
 * It names the command, the status the record gets, what the person must state and what they may add.
 * It is never a recommendation. A command can still refuse, for example when a source Finding is missing.
 */
final readonly class RecordAction
{
    /**
     * @param list<non-empty-string> $requires
     * @param list<non-empty-string> $accepts
     */
    public function __construct(
        public string $command,
        public string $status,
        public array $requires,
        public array $accepts = [],
    ) {
    }

    /** @return list<self> */
    public static function forProposal(ProposalStatus $status, Action $action): array
    {
        return match ($status) {
            ProposalStatus::CANDIDATE => array_values(array_filter([
                $action->canBeApproved() ? new self('proposal-approve', ProposalStatus::APPROVED->value, ['actor']) : null,
                new self('proposal-reject', ProposalStatus::REJECTED->value, ['actor', 'reason']),
                $action === Action::NO_DURABLE_LEARNING ? new self('proposal-acknowledge', ProposalStatus::ACKNOWLEDGED->value, ['actor', 'reason']) : null,
            ])),
            ProposalStatus::APPROVED => [
                new self('proposal-mark-applied', ProposalStatus::APPLIED->value, ['actor', 'commit', 'validation']),
                // Only an applied constraint from the same Findings can take the place of an approved change.
                new self('proposal-retire', ProposalStatus::RETIRED->value, ['actor', 'reason', 'superseded_by']),
            ],
            ProposalStatus::APPLIED => [new self('proposal-retire', ProposalStatus::RETIRED->value, ['actor', 'reason'], ['superseded_by'])],
            ProposalStatus::REJECTED, ProposalStatus::RETIRED, ProposalStatus::ACKNOWLEDGED => [],
        };
    }

    /** @return list<self> */
    public static function forFinding(FindingStatus $status, bool $hasConclusion): array
    {
        return array_map(
            static fn (FindingStatus $target): self => match (true) {
                $target !== FindingStatus::VALIDATED && $target !== FindingStatus::CONSOLIDATED => new self('finding-transition', $target->value, ['actor'], ['reason']),
                $hasConclusion => new self('finding-transition', $target->value, ['actor'], ['conclusion', 'reason']),
                default => new self('finding-transition', $target->value, ['actor', 'conclusion'], ['reason']),
            },
            (new FindingLifecycle())->allowedTransitions($status),
        );
    }

    /** @return array{command: string, status: string, requires: list<string>, accepts: list<string>} */
    public function toArray(): array
    {
        return ['command' => $this->command, 'status' => $this->status, 'requires' => $this->requires, 'accepts' => $this->accepts];
    }
}
