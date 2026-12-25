# API reference

Shipped skills, `PackageResources`, and the classes under the `voku\AgentLearning` namespace. Host integration examples are in [PHP embedding](php-embedding.md).

## Shipped skills and PackageResources

The package ships 6 first-party workflow skills under `resources/skills/`:

| Skill | Use it for |
| --- | --- |
| [`agent-hard-constraint-author`](../resources/skills/agent-hard-constraint-author/SKILL.md) | End users promoting validated findings into executable PHPStan, PHP-CS-Fixer, test, or CI constraints. |
| [`agent-learning-consumer`](../resources/skills/agent-learning-consumer/SKILL.md) | End users setting up a learning root, capturing findings, validating proposals, and preparing consolidation input. |
| [`agent-learning-ctx-evidence`](../resources/skills/agent-learning-ctx-evidence/SKILL.md) | Using ctx-backed local agent-history search as bounded evidence references without importing raw transcripts. |
| [`agent-learning-maintainer`](../resources/skills/agent-learning-maintainer/SKILL.md) | Maintainers changing `voku/agent-learning` source, tests, docs, or local vendor syncs. |
| [`agent-learning-note`](../resources/skills/agent-learning-note/SKILL.md) | Authoring or updating one evidence-grounded LearningNote from explicit validated Finding IDs through `LearningNoteService`/CLI owner boundaries; it never promotes the note into active guidance. |
| [`agent-skill-promotion`](../resources/skills/agent-skill-promotion/SKILL.md) | Shaping a bounded `UPDATE_SKILL` or `CREATE_SKILL` candidate from validated Learning evidence while preserving semantic ownership, discovery quality, progressive disclosure, and human Proposal authority. |

Consumers and tool integrations can resolve them programmatically without hard-coding filesystem paths:

```php
use voku\AgentLearning\PackageResources;

$skillsRoot = PackageResources::skillsRoot();
// returns /path/to/vendor/voku/agent-learning/resources/skills
```

## Core classes and APIs

The package codebase is organized under the `voku\AgentLearning` namespace in the following structure:

### Value Objects & Enums
* [Finding](../src/Finding.php): Read-only entity representing a captured session finding.
* [FindingStatus](../src/FindingStatus.php): Enum defining finding lifecycles (`candidate`, `validated`, `invalidated`, `rejected`, `superseded`, `consolidated`, `archived`).
* [LearningNote](../src/LearningNote.php): Read-only durable solved-case precedent with stable pattern identity and exact source lineage.
* [LearningNoteStatus](../src/LearningNoteStatus.php): Enum defining LearningNote lifecycle (`active`, `retired`).
* [LearningNoteProjection](../src/LearningNoteProjection.php): Compact read-only sibling/Recall projection that hides private storage layout.
* [Proposal](../src/Proposal.php): Read-only entity representing a proposed modification to guidelines.
* [ProposalStatus](../src/ProposalStatus.php): Enum defining proposal states (`candidate`, `approved`, `rejected`, `applied`, `retired`).
* [Action](../src/Action.php): Enum representing actions (`NO_DURABLE_LEARNING`, `ADD`, `DELETE`, `REPLACE`, `REJECT`).
* [ConstraintSpecification](../src/ConstraintSpecification.php): Read-only model for hard-constraint promotion candidates.
* [GuidanceUsageSummary](../src/GuidanceUsageSummary.php): Read-only projection of recall eligibility, selection, application, explicit outcomes, task spread, timestamps, and evidence event IDs.
* [ConstraintEngine](../src/ConstraintEngine.php): Enum defining supported hard-constraint engines (`phpstan`, `php_cs_fixer`, `test`, `ci`).
* [Detectability](../src/Detectability.php): Enum describing whether the violation is statically, syntax-locally, runtime, or cross-file detectable.
* [FalsePositiveRisk](../src/FalsePositiveRisk.php): Enum declaring expected false-positive risk (`low`, `medium`, `high`, `unknown`).

### Parsers & Repositories
* [FindingParser](../src/FindingParser.php): Parses a finding JSON record or file.
* [ProposalParser](../src/ProposalParser.php): Parses a proposal JSON record or file.
* [FindingRepository](../src/FindingRepository.php): Loads validated findings from root directories.
* [LearningNoteRepository](../src/LearningNoteRepository.php): Owns private LearningNote persistence and active/retired state; consumers should prefer the service/projection boundary.
* [ProposalRepository](../src/ProposalRepository.php): Loads proposals under different lifecycle folders.
* [RecallSelectionEventRepository](../src/RecallSelectionEventRepository.php): Loads immutable recall-selection JSONL events produced by `voku/agent-recall-compiler`, expanding schema 2.0 compilation records into their events.
* [RecallCompilationRecord](../src/RecallCompilationRecord.php): Builds and expands the schema 2.0 record that stores one Recall compilation on one line.
* [SelectionHistoryCompactor](../src/SelectionHistoryCompactor.php): Rewrites the selection history into compilation records under the event history lock, atomically and only when every event and the usage projection stay identical; returns a [SelectionHistoryCompaction](../src/SelectionHistoryCompaction.php).
* [GuidanceOutcomeEventRepository](../src/GuidanceOutcomeEventRepository.php): Loads immutable per-guidance outcome JSONL events.

### Read-only projections
* [LearningCatalog](../src/LearningCatalog.php): Typed queries over one Learning root. `openValidatedFindings()` returns the validated Findings that are still open (see [Findings](concepts.md#findings)), for consumers that offer earlier observations to a later task.

### Validators
* [FindingValidator](../src/FindingValidator.php): Enforces structure, format, and lifecycle consistency for findings.
* [ProposalValidator](../src/ProposalValidator.php): Validates proposal mutations, targets, actions, and references.
* [EvidenceValidator](../src/EvidenceValidator.php): Inspects list of evidence objects to ensure required fields for each type exist.
* [JsonlValidator](../src/JsonlValidator.php): Parses and validates JSON Lines log formats.
* [RedactionGuard](../src/RedactionGuard.php): Refuses a value that assigns a password, token or API key in one of the forms listed in [Record formats](record-formats.md#redaction-constraints). It is not a secret scanner.
* [DecisionHistoryValidator](../src/DecisionHistoryValidator.php): Validates log consistency of the decision history.
* [ConstraintPromotionValidator](../src/ConstraintPromotionValidator.php): Validates that constraint proposals come from confirmed findings and contain explicit promotion-gate evidence.
* [ConstraintManifestActivator](../src/ConstraintManifestActivator.php): Writes the active manifest consumed by recall tooling after an approved or applied constraint rule exists in the project.

### Utilities & Infrastructure
* [LearningNoteService](../src/LearningNoteService.php): Typed prepare/publish/read/status/retire owner boundary with lineage, redaction, duplicate-pattern and currentness validation.
* [ConsolidationPromptBuilder](../src/ConsolidationPromptBuilder.php): Assembles validated findings and rejected proposals history into a structured LLM consolidation prompt.
* [ConstraintGenerationPackageExporter](../src/ConstraintGenerationPackageExporter.php): Exports `specification.json`, source findings/proposals, examples, validation plan, and generation prompt for coding-agent rule generation.
* [ConstraintLoopRunner](../src/ConstraintLoopRunner.php): Drives the approved generated-rule close-out path by exporting, applying, and activating a hard constraint with one explicit command.
* [GuidanceUsageProjector](../src/GuidanceUsageProjector.php): Rebuilds deterministic usage summaries from immutable event histories without mutable counters.
* [GuidanceEvolutionEvaluator](../src/GuidanceEvolutionEvaluator.php): Applies conservative tier-specific promotion and review policies.
* [RecordAccess](../src/RecordAccess.php): Utility helper to extract strongly typed fields from raw array data.
* [Json](../src/Json.php): Helper for decoding files safely.
* [ValidationException](../src/ValidationException.php): Custom runtime exception with file name, line numbers, and record IDs context.

Host integration examples for the typed owner APIs live in [PHP embedding](php-embedding.md).
