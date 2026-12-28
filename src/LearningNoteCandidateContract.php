<?php

declare(strict_types=1);

namespace voku\AgentLearning;

/**
 * The `agent-learning-note publish` candidate contract, shared by the CLI that
 * enforces it and the `prepare` output that hands it over.
 *
 * Keeping both on one definition means a host does not have to guess the
 * candidate shape or load the skill to learn which content keys are required.
 * Tests pin it to what publish accepts and rejects.
 */
final class LearningNoteCandidateContract
{
    /** Public authoring input of `publish`; everything else is owner-derived. */
    public const array CANDIDATE_FIELDS = ['id', 'source_findings', 'source_proposals', 'tags', 'repository_evidence', 'content'];

    public const array REQUIRED_FIELDS = ['source_findings', 'content'];

    /** Keys of one `repository_evidence` entry, as LearningNoteRepositoryEvidence reads them. */
    public const array REPOSITORY_EVIDENCE_KEYS = ['source_ref', 'sha256'];

    /** Derived from the source Findings and the owner; publish rejects them as candidate fields. */
    public const array OWNER_DERIVED = ['pattern_key', 'validation_case', 'scope', 'status', 'created_at', 'updated_at'];

    /**
     * @return array<string, mixed>
     */
    public static function toArray(): array
    {
        return [
            'fields' => [
                'required' => self::REQUIRED_FIELDS,
                'optional' => array_values(array_diff(self::CANDIDATE_FIELDS, self::REQUIRED_FIELDS)),
            ],
            'content' => [
                'required' => LearningNoteContent::REQUIRED_KEYS,
                'optional' => LearningNoteContent::OPTIONAL_KEYS,
            ],
            'repository_evidence_keys' => self::REPOSITORY_EVIDENCE_KEYS,
            'owner_derived' => self::OWNER_DERIVED,
            'rules' => [
                'source_findings: non-empty list of the validated Finding IDs passed to prepare.',
                'content: required keys are non-empty strings; symptoms and root_cause are optional strings; failed_approaches and examples are optional lists of strings.',
                'id: optional. Omit it to let the owner assign one. When existing_note is set, publish updates that note, and an id must equal existing_note.id.',
                'source_proposals, tags: optional lists of non-empty strings. repository_evidence: optional list of {source_ref (project-relative path), sha256 (lowercase hex of that file)}.',
                'repository_evidence records only sources that prove the lesson (the test, code or configuration enforcing it), never a file the guidance tells an agent to edit: any byte change of a recorded file marks the note review_needed, which withholds it from Recall.',
                'Without such a source, omit repository_evidence. Recall does not deliver a note without it; the note does not settle its source Findings, so Recall can still offer them.',
                'Write the candidate outside the Learning-private notes/ directory; publish rejects any top-level field not listed in fields.',
            ],
        ];
    }

    /**
     * The step after `agent-learning-note prepare`.
     *
     * @return array<string, mixed>
     */
    public static function nextAction(string $root, ?string $taskIdPattern, ?string $projectRoot): array
    {
        return [
            'kind' => 'publish_learning_note',
            'required_skill' => 'agent-learning-note',
            'run_order' => ConsolidationNextStep::RUN_TEMPLATES_ONLY,
            'commands' => [],
            'command_templates' => [ConsolidationNextStep::notePublishTemplate($root, $taskIdPattern, $projectRoot)],
            'expected_artifact' => 'learning_note',
            'complete_when' => 'publish prints the LearningNote projection with its id. It is precedent, not active guidance.',
        ];
    }
}
