# Changelog

## [Unreleased]

## [0.28.1] - 2026-12-30

### Added

- `agent-learning overview` lists every Finding, Proposal and LearningNote of a root with its status and what it waits for: a check, handling, a decision, the application of an approved change, or new evidence. `agent-learning show <id>` prints one record in full with the records it is linked to, the review facts, the decisions the owner accepts for its status and its revision. A Proposal is shown with the wording it replaces and the whole constraint it asks for, a Finding with the records it replaces or contradicts. Both are read-only, take `--format json` and never recommend a decision. In a project that has recorded nothing yet, `overview` prints an empty list instead of an error. PHP hosts use `LearningInspector`.
- `proposal-approve`, `proposal-reject`, `proposal-acknowledge` and `finding-transition` take `--revision` with the revision that `show` printed. They refuse a record that changed after a person read it, and an empty `--revision`.
- `FindingProjection` holds the hypothesis, the author, the classification, the result of the check and why the status changed. `ProposalProjection` holds the current wording, the constraint, who rejected a Proposal, and why it was proposed after a decision replaced `reason`.

### Fixed

- `proposal-queue` no longer offers `proposal-approve` for a Proposal that changes nothing (`NO_DURABLE_LEARNING`, `REJECT`). The command always refused it.
- Deciding about, applying or retiring a Proposal no longer overwrites a change that another program wrote to it at the same moment. The command now refuses and changes nothing. A Finding is read, changed and written under the same lock.
- The transition commands find a record that lies in a directory below its status directory. The lists already showed it.
- `proposal-queue` also names `proposal-retire` for an approved Proposal; it needs `--superseded-by`.
- `proposal-queue` and `finding-queue` take `--task-id-pattern`.

## [0.28.0] - 2026-12-30

### Added

- `agent-learning migrate` moves the `outcome.*` session summaries of earlier versions unchanged out of `history/outcomes.jsonl` into `history/outcome-summaries.jsonl`. `--check` only says what would change and exits 1 if anything would; `--format json` is for hosts, as is `OutcomeHistoryMigration`.

### Changed

- **Breaking:** `history/outcomes.jsonl` holds `guidance-outcome.*` events only. A summary of an earlier version is refused by an error that names `migrate`, instead of being validated and then left out of every statistic with a warning. `OutcomeRepository::loadAll()` takes only the root; `GuidanceOutcomeEventRepository::countLegacyRecords()` is removed. See [UPGRADING.md](UPGRADING.md#session-summaries-leave-the-outcome-history).

### Fixed

- `prepare` shows the recorded outcomes of the supplied guidance and of rejected proposals again. It still looked for the fields of the old session summary, so no current event ever reached the prompt.

## [0.27.6] - 2026-12-29

### Fixed

- Dream and guidance evaluation no longer propose new memory from only archived, consolidated or already cited Findings with an evidence-backed active LearningNote. A new confirmed Finding can use the history of the same explicit pattern, but wording comes from the open Finding; a shared file path alone does not establish a recurrence of settled work. Review candidates ask whether a deterministic check or design change can prevent the problem before adding memory. Archived evidence remains available for audit.

## [0.27.5] - 2026-12-28

### Fixed

- Publishing a LearningNote without `repository_evidence` no longer hides its lesson from later tasks. Recall does not deliver such a note, and `LearningCatalog::openValidatedFindings()` left out its Findings as well. They now stay open until the note records a file that proves the lesson or is retired, unless something else settles them, such as a decided Proposal; this also applies to notes that already exist. The `agent-learning-note` skill and the output of `prepare` say so. If agent-loop installed the skill in your project, it reports the copy as stale until you run `agent-loop setup install-assets --agent=<agent>`.

## [0.27.4] - 2026-12-28

### Changed

- The `agent-learning-note` skill lets an agent retire a note in the change that makes it unnecessary. It requires evidence: a check that fails when the mistake is put back, or proof that the cause is gone. It no longer forbids retiring a note because stronger guidance exists, and it asks for no separate approval. If agent-loop installed the skill in your project, it reports the copy as stale until you run `agent-loop setup install-assets --agent=<agent>`.
- `dream` checks active LearningNotes. The new warning `learning_note_usefulness_review` names notes whose evidence changed or is missing, for whose Finding other guidance was applied, or that nobody changed within the review horizon. It never retires a note.

### Fixed

- Retiring a LearningNote no longer creates new work. `finding-queue`, `backlog` and `LearningCatalog::overview()` listed the Findings of a retired note as unhandled, and `dream` and `guidance-evaluate` suggested them for promotion again. A confirmed Finding recorded after the retirement with the same `pattern_key` is still listed, and `dream` then suggests the pattern again.
- `dream` and `guidance-evaluate` no longer count unconfirmed, rejected, invalidated or superseded Findings as validated evidence for a promotion.
- A rejected or acknowledged suggestion no longer hides the same problem for good. It is offered again when it cites a Finding that the reviewer did not see.

  **Please note:** a damaged file in `notes/retired/` now stops `finding-queue`, `backlog`, `dream` and `guidance-evaluate` with an error that names the file.

## [0.27.3] - 2026-12-25

### Added

- `LearningCatalog::openValidatedFindings()` returns the validated Findings that are still open, so that a consumer can offer them to a later task. It leaves out Findings that a LearningNote (active or retired) or a decided Proposal cites, that a confirmed Finding supersedes, that are classified `IGNORE` or `NO_DURABLE_LEARNING`, or that are about another package. It reads Proposals through the new `ProposalRepository::loadRecorded()`, which does not prove applied targets again, so an edited guidance file does not stop it. `Catalog\FindingProjection` gained `confidence`, `validatedAt` and `toArray()`. Recall 0.31.5 does not read open Findings yet; a newer version does.

### Changed

- The `agent-learning-consumer` skill and the `scope_names_only_files` message of `finding-create` say which tasks get a LearningNote and which get an open Finding. If agent-loop installed the skill in your project, it reports the copy as stale until you run `agent-loop setup install-assets --agent=<agent>`.

### Fixed

- `precedentsForTask()` finds the LearningNotes on paths inside a directory that the task names. A task planned for `src/Workflow` got a note scoped to `src/` or `src/Workflow`, but not one scoped to `src/Workflow/Gate.php`, although the task may change that file. Such notes only use the places that the other matches leave below the limit of the call (`$maximumRelatedIdentities`). Recall prints such a note with a version newer than 0.31.5.

  **Please note:** a note inside the directory whose evidence file is missing now blocks a Recall compile for that directory, as it already did for a task that names the file. `agent-learning-note status` lists such notes as `source_missing`, and `agent-learning-note review <note-id>` names the file. If the file only moved and is unchanged, `reanchor` the note to its new path. Otherwise publish new evidence for the note and then remove the old path with `drop-evidence`. Retire the note only when its lesson no longer applies: after that, neither the note nor its Finding reaches a task.

## [0.27.2] - 2026-12-23

### Fixed

- `proposal-import` no longer refuses a consolidation result as "malformed JSON" because one of its strings contains a code fence, as guidance wording often does. A reply that is JSON is read as it is, and a reply in a Markdown code fence is read up to its own closing fence, also when that fence has more than three backticks.
- `proposal-import` refuses a consolidation result that has the same key twice in one object, at any level. Before, the last value won silently, so `"action": "NO_DURABLE_LEARNING"` followed by `"action": "ADD"` was imported as an ADD.
- The redaction guard also refuses environment variables such as `DB_PASSWORD=x` and `OPENAI_API_KEY: "x"`, JSON fields such as `{"token": "x"}`, including the fields of a record itself, and an assignment such as `password=x` at the start of a later line in a record's text or after a character such as `„`. These passed before. In a record, a tab before or after `=` or `:` no longer hides an assignment. The guard also runs on existing records, so `validate` now refuses a stored record with such a value. An empty value, a reference such as `$KEY` or `${{ github.token }}`, a placeholder such as `<key>` or `...`, and a JSON number such as `{"token": 5}` still pass in these forms, but not after a plain `password=` or `token:`, as before.

### Documentation

- `docs/record-formats.md` lists exactly what the redaction guard refuses and says that it is not a secret scanner.
- `SECURITY.md` no longer says that findings and proposals enforce sensitivity levels. The `sensitivity` of a finding is a label that no code checks, and proposals have none.

## [0.27.1] - 2026-12-22

### Fixed

- `agent-learning-consumer` no longer contradicts the agent-loop skills that a host installs next to it (voku/agent-loop#1868). It told agents to create validated Findings themselves, while agent-loop forbids an agent to validate a Finding. The skill now captures a candidate and records the validation a human confirmed; `finding-create` is for a conclusion a human has already confirmed.
- `agent-learning-consumer` and `agent-hard-constraint-author` no longer pass `--root infra/doc/agent-learning` in their commands. Without `--root` the CLI finds the configured learning root or `.agent-loop/learning`, so an agent no longer looks for, or creates, a second root.

## [0.27.0] - 2026-12-18

### Added

- `history/recall-selections.jsonl` may hold one schema 2.0 `recall-compilation` record per Recall compilation instead of one line per selection event (#260). The record stores the compilation's shared data once, its selected guidance in full, and its excluded guidance as guidance ID to event ID, grouped by exclusion reason and guidance type. Readers expand it into the schema 1.0 events it stands for, so schema 1.0 lines still read as before, both shapes may share one file, and every event ID stays citable.
- `agent-learning history-compact [--dry-run]` rewrites existing per-event lines into compilation records (#260). It moves only events dated before yesterday (UTC), writes only when every event and the guidance usage projection stay identical, takes the event history lock, replaces the file atomically, and changes nothing on a second run. Run `history-rebuild` afterwards; `history-status` reports the compact projections stale until then.

## [0.26.5] - 2026-12-18

### Changed

- The Composer dist archive no longer ships development-only files: `.claude/`, `.release/`, `AGENTS.md`, `MEMORY.md`, `CODE_OF_CONDUCT.md`, `CONTRIBUTING.md`, `SECURITY.md`, `Makefile`, `renovate.json`, `docs/`, `infra/`, and the `examples/agent-learning/`, `examples/agents/` and `examples/guidance-evaluation/` examples. `src/`, `bin/`, `resources/`, `examples/constraints/` (read at runtime as shipped constraint precedents), `README.md`, `CHANGELOG.md`, `UPGRADING.md` and `LICENSE` still ship. No command, state or schema changes.

## [0.26.4] - 2026-12-18

### Fixed

- `agent-learning <command> --help` (or `-h`) for a known command now prints the usage and exits 0 without running the command (#255). Before, `proposal-reanchor --help` and `finding-create --help` failed with exit 1, and `validate --help` ran the validation. `help`, `--help`, `-h` and unknown commands behave as before.
- Validation reports every target whose applied proposals carry a stale `target_content_hash` once, with how many proposals on it are stale and its `proposal-reanchor <target> --auto` repair, instead of stopping at the first stale proposal (#254). A single stale proposal keeps the existing message.

## [0.26.3] - 2026-12-16

### Changed

- `agent-learning-note` (Drift handling) and `docs/learning-notes.md` state when an agent may re-ground a `review_needed` note without a named human confirming: only when the lesson stays unchanged and exact `path:line` evidence shows the cited claim still holds, through a normal reviewable PR. If the claim no longer holds or the lesson would need rewording, a new Finding or retirement stays with a human (voku/agent-loop#1868, decision 6). No command, state or schema changes.

## [0.26.2] - 2026-12-14

### Changed

- Skill guidance that a consuming project had kept in its own copies moves into the package skills. No command, state or schema changes.
  - `agent-learning-consumer` gains "When to record, measure and repair": when to skip Learning (a new manifestation of an already covered lesson still keeps its lineage as `NO_DURABLE_LEARNING`), measuring a history-mined claim (count, date range, real example) before promoting it, treating a vanished scope path as scope maintenance rather than proof of a stale lesson, covering the whole backlog instead of the newest Findings, keeping reproductions inert, and handling concurrent writes and package defects.
  - `agent-learning-ctx-evidence` says how many independent sessions corroborate a pattern, and that they never replace repository evidence.
  - `agent-skill-promotion` says a project overlay keeps only project facts and drops a restated rule when the package changes it, and asks for an adversarial re-read of new wording before import.

## [0.26.1] - 2026-12-13

### Changed

- The `agent-learning-note` skill now asks whether a recurring problem can be removed before a note teaches a workaround for it (#249). A new "Root cause before precedent" step says to fix or track a removable cause, such as duplicate state or a needless coupling, and to skip or narrow the note instead; a precedent stays useful while the cause is not understood or a fix is unsafe. Drift handling now decides between still applicable, uncertain and verified obsolete, and proposes retirement of obsolete guidance through `agent-learning-note retire` when the maintainer decides it. The validation checklist gains the root-cause check. No command, state or schema changes.

## [0.26.0] - 2026-12-12

### Added

- `agent-learning-note drop-evidence --root PATH LEARNING_NOTE_ID --source-ref PATH` and `LearningNoteService::dropEvidence()` remove one recorded repository-evidence source from an active note (#246). `publish` merges evidence and never removes a source, so a note that had recorded the file its own guidance tells agents to edit could not be corrected after 0.25.1's authoring rule: it stayed `review_needed`, and withheld from Recall, after every correct application.
  - **Fails closed:** it refuses an inactive or unknown note, a source the note does not record, and the note's last recorded source (publish a revised note or retire it instead). A refused call writes nothing.
  - **Scope:** it removes provenance only. Content, scope, lineage and the remaining sources' hashes are unchanged. The lineage index is rebuilt as after `reanchor`.
  - The `agent-learning-note` skill and `docs/learning-notes.md` say when to use it, and not to use it to hide drift in a source that proves the lesson.

## [0.25.1] - 2026-12-12

### Changed

- `agent-learning-note` authoring guidance and the `prepare` candidate contract now say to record in `repository_evidence` only sources that prove the lesson, such as the test or code that enforces it, and never a file the guidance tells an agent to edit (#246). The owner marks a note `review_needed` when any recorded file's bytes change. A note that recorded its own subject file therefore went stale, and was withheld from Recall, every time its lesson was applied correctly. This was observed with voku/agent-loop's release-set coupling note after voku/agent-loop#1731. Evidence states and hashing are unchanged.

## [0.25.0] - 2026-12-04

### Added

- `agent-learning-note prepare` hands over how to continue (#236). Previously its output named neither `publish` nor the candidate shape, and the required/optional `content` split existed only in `LearningNoteContent`.
  - **Contract:** the output has a `candidate_contract`: the accepted top-level fields (`source_findings` and `content` required; `id`, `source_proposals`, `tags`, `repository_evidence` optional), the required and optional `content` keys, the `repository_evidence` entry keys, and the owner-derived fields a candidate must not set. It is projected from `LearningNoteCandidateContract::CANDIDATE_FIELDS` and `LearningNoteContent::REQUIRED_KEYS`/`OPTIONAL_KEYS`, the same definitions `publish` validates, and a test pins each required key to a `publish` rejection.
  - **Next step:** the output has a `next_action` with the `publish --input {CANDIDATE_JSON}` command template, its declared placeholder, the authoring skill and the completion condition. The template is shared with the `ADD_LEARNING_NOTE` step that `agent-learning prepare` prints.
- `agent-learning-note prepare` and `publish` accept `--task-id-pattern`, consistent with `agent-learning prepare`. Findings that match only a custom pattern can now go through the note owner, including the lineage rebuild after `publish`. The `ADD_LEARNING_NOTE` step of `agent-learning prepare --task-id-pattern` passes the pattern on, so it runs as printed.
- `constraint-export` hands over how to continue (#235). Previously it printed only the package directory, and the generated prompts never named `constraint-loop` or `constraint-activate`, so an agent learned about the candidate precondition only when the command failed.
  - **Next step:** the export output and both generated prompts (generate and adopt_existing) end with a "Next step" section from `ConstraintNextStep`. A candidate or approved Proposal gets the `constraint-loop` template with its `{ACTOR}`, `{COMMIT}` and `{VALIDATION_JSON}` placeholders declared. An applied Proposal gets `constraint-activate`, runnable as printed. Any other state gets no constraint step.
  - **Preconditions:** the section states the approval state (a candidate needs `proposal-approve` or `--approve-candidate` from a named human), the required `--validation` report fields, the target rule and registration files, and the manifest that must not already exist. They come from the same definitions the checks use: `ConstraintManifestActivator::ACTIVATABLE_STATUSES` (now also used by `ConstraintLoopRunner`) and the `ProposalTransitionManager::CONSTRAINT_VALIDATION_*` fields. A test pins each named report field to an `apply` rejection.
  - **Owner and completion:** the section names `agent-hard-constraint-author` and the active manifest path the command writes.
  - The step never adds `--approve-candidate`. Approval semantics and approval authority are unchanged.

### Changed

- `agent-learning-note` names the accepted top-level fields, including `id`, the required and optional `content` keys, and `--task-id-pattern`.
- `agent-hard-constraint-author` states the candidate precondition, the validation report fields, `constraint-activate` for an applied Proposal, and the completion condition.

## [0.24.1] - 2026-12-03

### Fixed

- Consolidation import rejects a `constraint` value other than `null`, including an empty object, on a result whose `target_type` is not `constraint` (#238). 0.24.0 discarded it without notice, so the candidate Proposal did not carry what the author wrote. The stored-Proposal validator already rejected this combination with the same message.

## [0.24.0] - 2026-12-03

### Added

- `prepare` hands over how to continue (#233). Previously the prompt asked for "the required result schema" without containing it, and `prepare` printed only the input path. An agent rebuilt the format from older Proposal files and the validator source.
  - **Schema:** the prompt has a "Required result schema" section rendered from `ConsolidationResultContract`. It holds the keys and enum values the validators accept, the `constraint` object, and every conditional rule, including the per-action import rules (`ADD` needs `new`, `DELETE` needs `old`, `REPLACE` both, non-constraint results need `boundary` and a `validation` list). A test pins each rendered rule to the import rejection it describes.
  - **Example:** when the selection has one classification and one pattern key, the prompt adds an example that cites the selected Findings. Its values carry a `{{FILL: ...}}` marker.
  - **Next step:** a "Next step" section depends on the selection:
    - unclassified → `finding-classify`, then the same selection again;
    - several classifications or unrelated pattern keys → one `prepare` per group, each with its own output file and the original `--guidance` and `--task-id-pattern`;
    - `ADD_LEARNING_NOTE` → the `agent-learning-note` prepare/publish owner, without the consolidation schema;
    - `UPDATE_SKILL`/`CREATE_SKILL` → `agent-skill-promotion` and `proposal-import`;
    - `NO_DURABLE_LEARNING`/`IGNORE` → `proposal-import`.
  - **Output:** the CLI prints the step. `prepare --format=json` returns it as `next_action` and adds `guidance_context` (`status`, `paths`, `record_count`). In `next_action`, executable `commands` are kept apart from `command_templates`, whose `{PLACEHOLDER}`s are declared. Each command entry has a shell string and an `argv`, and `run_order` says which list comes first.
- `proposal-import --task-id-pattern` validates source Findings under the same pattern `prepare` used. Before this, Findings that matched only a custom pattern could be prepared but not imported.

### Changed

- A consolidation result whose values still contain the example marker `{{FILL:` is rejected on import, so an unedited example cannot become a candidate Proposal.
- The prompt says what guidance context it actually used. An empty `active_guidance` is no longer readable as "no overlapping guidance".
- `agent-learning-consumer` no longer tells agents to copy an existing result as the format source. `agent-skill-promotion` defers to the step `prepare` printed when that step is not skill authoring.

## [0.23.6] - 2026-12-02

### Added

- `proposal-import --probe PATH` (repeatable) refuses an ADD proposal whose `new` wording already exists in a named file, such as a repository-root `MEMORY.md`. It uses the same `WordingOverlap` that `proposal-queue --probe` reports: an exact match, or a share of the wording's 4-word phrases at or above `--max-overlap` (default 50). Nothing is written when the gate refuses, and a missing probe file fails closed. The check is opt-in: without `--probe`, import behaves as before, so a deliberate deepening of existing guidance is still possible. `ProposalImporter::import()` takes an optional `ProposalImportOverlapGate`. Consumers kept repository-local duplicate checks in front of import for this.

## [0.23.5] - 2026-12-02

### Added

- `LearningCatalog::snapshot()` returns a catalog that answers every query from one validation of the Learning root. Each query of the live catalog re-validates the whole repository, including every Recall-selection and guidance-outcome history line. agent-ui's Knowledge page asks 40+ questions per render, so it spent minutes on a downstream root with 12,000 history lines and hit PHP's execution limit; with a snapshot it renders in under half a second. The snapshot keeps its moment: a later change is seen by the next snapshot or by the live catalog, never by this one. Existing callers are unchanged.

## [0.23.4] - 2026-11-30

### Fixed

- Dream no longer offers an accepted decision for review again. `GuidanceCandidateProposalWriter` suppressed only decisions found in `proposals/candidate/`, `rejected/` and `acknowledged/`, so a promotion that a human approved and applied came back on every Dream run as "Review decisions: 1", with the same source findings and wording (seen downstream in IT-Portal after `proposal.2026-11-30.ae8520` was applied). `approved/`, `applied/` and `retired/` now suppress a decision too, but only by its exact `decision_key`, which covers source findings, evidence and wording. A new recurrence or different evidence for the same guidance changes the key and stays reviewable; the broader guidance match used for open and declined decisions is not applied to accepted ones, which is why they were left out in the first place.

## [0.23.3] - 2026-11-30

### Fixed

- `LearningLineageService::rebuild()` writes `<learning-root>/.derived/.gitignore` containing `*`, so the derived lineage graph (`.derived/lineage/graph.sqlite`) and anything later placed under `.derived/` is never committed by a consumer whose own ignore rules do not cover it (voku/agent-loop#1142; seen in a consumer on agent-loop 0.21.2, where the graph showed up untracked and not ignored). The file is created only when it is missing; an existing file, for example one the user edited, is left byte-identical. If it cannot be written, the rebuild fails before the graph is written, with a `RuntimeException` naming the path. Observing reads (`repairProjection: false`) still write nothing, and a root without Learning records still gets no `.derived` directory.

### Validation

- A regression test pins how `RunLearningDecisionStore` recovers an unbound legacy decision signed by the reserved `standing:` pseudo-actor. A named decision at a complete evidence boundary replaces it and archives the legacy record. Every Loop caller records such a decision. An unbound replacement stays refused, because it has no boundary to replace the record at. No behaviour changed; this answers voku/agent-loop#1350 item 3, which assumed such an artifact would be refused.

## [0.23.2] - 2026-11-29

### Added

- Dream reports stale scope paths of active guidance (#217). For an approved or applied proposal whose `scope` names a path that no longer exists under the project root, the new read-only `ScopePathMaintenanceResolver` reads the project's Git rename history. One current location becomes a `guidance_scope_rescope_candidate` warning (`<proposal>:scope:<old> -> <new>`; a moved directory is recognised from the moves of the files below it, and rename chains are followed). A deleted path, a path without rename history (or outside a Git work tree), or a path that moved to several places becomes `guidance_scope_maintenance_required`, with the candidates listed and no path invented. The lesson is never rewritten, re-scoped or retired automatically, and nothing blocks: re-scoping stays a reviewed proposal update. Retired guidance and scopes that still exist get no signal. Paths are read relative to the project root (also when it is a subdirectory of a larger repository), an absolute scope follows the review queues' rule, and an inherited `GIT_DIR`/`GIT_WORK_TREE` is ignored. Renames are matched by path regardless of when they happened, so a reused name can still point at its old target; the signal is review-only.

## [0.23.1] - 2026-11-29

### Fixed

- `agent-learning-note publish` no longer leaves an invalid note in `notes/active/` when the note fails validation (#213). `LearningNoteRepository::publish()` now checks the record with the same rules as reading it back before the atomic write, so a rejected note is never written. `prepare` (and therefore `publish`) rejects a new note whose source Findings all have an empty `scope`, and says to add a validated Finding for the same `pattern_key` whose scope names the lesson's home. Before, `prepare` returned `"scope": []`, `publish` wrote the file, and every later `prepare`, `publish` or `validate` on the root failed on it until it was removed by hand. Updating an existing note whose stored scope is non-empty is unchanged.

## [0.23.0] - 2026-11-21

### Fixed

- Retiring an applied constraint proposal now deactivates its active manifest (#206). `proposal-retire` removes every manifest whose `source_proposal` is the retired proposal from each directory voku/agent-recall-compiler selects manifests from: the configured `active_constraints_dir` (or `--active-constraints-dir`), `constraints/active` and `constraints`. Finding them does not require the project root to exist. The removal runs under the transition root lock together with the proposal move and history append, and is restored if the transition fails; `constraint-activate` does not take that lock, so a manifest rewritten after the ownership check aborts the retirement instead of being deleted. A newer manifest that shares the rule identity but names another proposal is kept. An unreadable manifest in those directories blocks constraint retirement, naming the file, until it is fixed or removed. Before, the manifest stayed in place and Recall kept selecting a retired, possibly deleted rule as a hard constraint. Approval, application and retirement history are unchanged. Rerunning `proposal-retire` on an already retired constraint proposal removes a manifest left behind by an earlier version or an interrupted run, without recording a second retirement.
- `validate` (CLI) fails closed for an active constraint manifest, in the same directories, that no longer describes enforceable guidance (#207): an unknown, retired, rejected, candidate or acknowledged source proposal, a `rule_identifier` that differs from the proposal's `rule_id`, or a declared target rule or registration file missing under the project root. The message names the manifest and the missing path and points to `proposal-retire`. A project root that cannot be resolved is reported as that, not as a missing file. `validate` now accepts `--project-root` and `--active-constraints-dir` and reports the number of active constraints. This is a stricter gate: a learning root outside `<project>/.agent-loop/learning` without `project_root` in `config.json` falls back to the learning root as project root, so pass `--project-root` or configure `project_root` there. The check runs in the `validate` CLI only; `LearningRepositoryValidator` (used by voku/agent-loop's verifier) and the post-write validation inside transitions are unchanged, so a stale manifest never blocks the retirement that repairs it.
- A relative `--project-root` resolves against the current working directory, as a relative `--root` does (#208). It was resolved against the learning root, so `constraint-activate --project-root .` reported an existing rule file as missing. A missing directory now names the base it used. Relative `project_root` values in `config.json` are still resolved from the learning root. A PHP caller that passed a project root relative to the learning root must pass it relative to the working directory, or absolute.

## [0.22.0] - 2026-11-21

### Changed

- The default Finding task-id pattern (`FindingValidator::DEFAULT_TASK_ID_PATTERN`, now public) accepts every id a governed agent-loop task can carry, in any letter case: one letter or digit followed by letters, digits, `.`, `_` or `-`, plus `TODO@<ref>`. Before, two-segment ids such as `OBS-5E1F07`, `PROBE-POINTER` or `some-task` and single words were rejected as "missing task references". A Run learned this only at its final Learning decision, after the whole pipeline (voku/agent-loop#1123). A task id exists to keep records from parallel branches apart, so the default now rejects only what cannot be a reference: an empty id, whitespace, a leading separator, or a path separator in a governed task id (`TODO@<ref>` references keep their `/`). An explicit `--task-id-pattern` still narrows it.

## [0.21.0] - 2026-11-20

### Added

- `finding-create` reports a non-blocking `scope_advisories` entry (`scope_names_only_files`) when every `--scope` entry is a single file. A LearningNote inherits its Findings' scope, so a lesson scoped only to the incident's files cannot reach the next change to the same decision in a sibling file (#203). The record is still created, and existing output is unchanged when the scope names a directory, pattern or nothing. The `agent-learning-consumer` and `agent-learning-note` skills now say to scope a lesson to its decision's home.

## [0.20.1] - 2026-11-19

### Fixed

- `proposal-mark-applied` works from a fresh clone. The committed Proposal is now the canonical record of its approval and `history/decisions.jsonl` a supplementary journal that may be absent (consumers such as voku/agent-loop keep `history/` out of version control). Before, applying required a prior `approved` line in that local journal, so an approval made on another machine could never be applied. History that exists must agree with the committed Proposal: an `approved` or `applied` line whose approver or approval time differs, or a rejection line for a Proposal that is not rejected, is refused.
- Applying no longer manufactures an approval: the `applied` history line used to fall back to the applying actor and the current time when the Proposal had no approval metadata. It now copies `approved_by`/`approved_at` from the Proposal and refuses to apply without them. The shared test fixture recorded exactly that fallback (approval time = apply time) and is corrected.
- Rejecting, acknowledging or retiring a Proposal no longer erases why it was proposed: the closing reason still replaces `reason`, and the original rationale moves once to `proposal_reason`. A rejection also records `rejected_by` and `rejected_at` on the Proposal and in its history record, as approval, acknowledgement and retirement already did. The committed Proposal file is now a complete audit record even where `history/` is not version-controlled.

## [0.20.0] - 2026-11-19

### Added

- `finding-classify <finding> --from-proposal <proposal>` copies `learning_decision`, `pattern_key` and `validation_case` from a candidate Proposal that cites the Finding. Consolidation already records that triage on the Proposal, while `agent-learning-note prepare` reads it from the Finding, so `ADD_LEARNING_NOTE` candidates could only reach a LearningNote after a reviewer retyped the same three values. The command refuses non-candidate Proposals, uncited Findings, a disagreeing explicit classification and mixed manual triage options, and never transitions the Proposal.

### Fixed

- The tag workflow no longer reports a present changelog section as missing. Under `pipefail`, `git show <target>:CHANGELOG.md | grep -Fq` failed with SIGPIPE (141) once `grep` matched the newest section and exited early on a CHANGELOG larger than the pipe buffer (75 KB here), which would have blocked this release. The target CHANGELOG is now captured once and matched in-shell, as voku/agent-loop already does (finding `2026-09-19.95209d`). `tests/ReleaseTagWorkflowTest.php` runs the real workflow script against a real repository with a local bare `origin`.

## [0.19.0] - 2026-11-09

### Added

- Add automated proof re-anchoring via `proposal-reanchor --auto` (#192). Automatically discovers matching applied guidance targets across files and re-anchors occurrences when target file content is proven equivalent.
- Partition Dream consolidation metrics by provenance (#191).

### Security

- Enforce fail-closed verification for automated re-anchoring (#192). Pre-proof policy records created before policy enforcement cutoff strictly refuse automatic re-anchoring and require manual review. Malformed or non-existent target paths fail closed.

### Validation

- Full PHPUnit test suite passing across PHP 8.3/8.4/8.5 with 524 tests and 2,043 assertions. PHPStan clean.

## [0.18.39] - 2026-11-02

### Fixed

- Allow a named Learning decision to replace and archive a legacy reserved-actor decision at the same complete evidence binding, while preserving same-binding immutability for named decisions and the Contract-revision lock (#188).

## [0.18.38] - 2026-11-02

### Security

- Reject caller-supplied `standing:` actors in `RunLearningDecisionStore::record` before writing or archiving a Learning decision.

## [0.18.37] - 2026-10-24

### Fixed

- `proposal-queue` no longer treats a semantic skill target as a filesystem path. It resolves wording checks through a unique scoped `SKILL.md` and reports an unresolved mapping when that file cannot be identified.

### Added

- Regression coverage for semantic skill targets and unresolved scoped skill-file mappings.

## [0.18.36] - 2026-10-24

### Security

- Validate rule IDs, contain example-rule paths within the Learning root, and refuse history writes through symlinked destinations.

## [0.18.35] - 2026-10-20

### Fixed

- Require a previously approved or applied REPLACE with the exact proposal identity, target and guidance type before a reanchor supersession can retire applied guidance. Reject candidate and mismatched approvals, preserve transactional rollback, and align the consumer recovery instructions with approval before target edits and supersession (#177, superseding #176).

## [0.18.34] - 2026-10-19

### Fixed

- Finding validation now accepts numeric governed workflow task ids such as `805`, so Learning Findings can retain exact lineage to numeric Loop Runs.

- `corpus-analyze` derived its terminal Proposal counts and retirement reasons only from `history/*.jsonl`. A root whose `history/` is local-only (agent-loop gitignores it) therefore reported 0 acknowledged Proposals when 9 existed and classified a superseded retirement as `UNKNOWN_LEGACY_REASON`. Counts now come from the committed Proposal state, and the record's own `superseded_by`/`retired_at`/`acknowledged_at`/`reason` fill in when history is absent. History still takes precedence when present.

### Changed

- `agent-learning-note publish` now rejects a candidate that carries fields the owner does not accept (for example `scope`, `pattern_key`, `validation_case`) instead of silently ignoring them. A note's scope, pattern key and validation case are derived from its source Findings; an ignored author-supplied `scope` produced a note that did not match the files the author intended.

- `validate` now fails when approved or applied guidance names a project-local `php|bash|sh <script>` validation entry point that no longer exists. Recall already blocks compilation for any task selecting such guidance, so the break now surfaces in the change that removed or renamed the script instead of at the next `enter`.

## [0.18.33] - 2026-10-11

### Added

- Expose `AppliedGuidanceMaintenanceInspector::inspect(beforeRoot, afterRoot, targetSourceRef)` and immutable `AppliedGuidanceMaintenanceEvidence`. The owner validates both independent Learning roots, rechecked target hashes and every applied proposal's preserved approval/application fields before projecting recorded reanchor attribution. Neither the hash nor `reanchored_by` is a semantic or human-review verdict. Focused PHPUnit/PHPStan regression coverage includes the real frozen `agent-loop#758` acceptance (two applied proposals), wrong existing targets, altered approval, wording/hash drift and legitimate same-second reanchors.
- Document the finding-to-approved-and-applied-guidance runbook in the installed `agent-learning-consumer` skill.

## [0.18.32] - 2026-10-08

### Changed

- Accept `voku/agent-graph` `^0.2.3 || ^0.3.0`, so installs can resolve agent-map 0.22.0 (which requires agent-graph 0.3). The suite and PHPStan pass against agent-graph 0.3.0.

## [0.18.31] - 2026-10-08

### Added

- `agent-learning finding-transition <id> <status> --by ACTOR [--reason TEXT]` records why a finding changed status. A non-blank reason is stored on the finding as `status_reason`, with `status_changed_by` and `status_changed_at`; without one no status-reason metadata is stored, including metadata from a previous transition, and existing callers remain compatible. Archiving or superseding without a reason prints a note on stderr (exit code unchanged), because that is exactly where the answer to "why did this leave the backlog" used to live only in a commit message. `FindingTransitionManager::transition()` takes the reason as a trailing optional argument.

- `agent-learning guidance-consistency --source GLOB... [--project-root PATH] [--format text|markdown|json] [--limit N]` and `GuidanceConsistencyAudit`: a read-only list of two kinds of fact in written guidance (AGENTS.md, MEMORY.md, skills, ADRs): a repository path named in an inline code span that does not exist (git-ignored paths, placeholders, globs, URLs, `Class::method` and code fences are skipped), and a long paragraph or table row whose wording largely repeats in another file. `--format markdown` renders the review table with empty Proposal and Decision columns. It reports no verdicts: whether two statements contradict each other needs judgement and stays with the reviewer.

### Fixed

- Guidance-consistency glob expansion guards the platform-dependent `GLOB_BRACE` constant; ordinary globs remain available where brace expansion is unsupported.

- The consumer instruction fragment that `agent-loop init sync-instructions` copies into a host's `AGENTS.md` named a fixed `.agent-loop/learning/`, which is wrong for every host that sets `paths.learning_root` (IT-Portal keeps it in `infra/doc/agent-learning/` and its `AGENTS.md` therefore contradicted itself). The fragment now says `{{learning_root}}/`. Requires an `agent-loop` that resolves this placeholder (`FirstPartyPackageCatalog::resolveProjectPlaceholders()`); an older one would print it literally.

### Validation

- Nine tests in `GuidanceConsistencyAuditTest` plus one CLI test. Mutants (same-file duplicates counted, code fences scanned) fail them.
- Five new tests in `FindingTransitionTest`: the reason, actor and time are recorded and trimmed, a blank reason writes no fields, and the CLI (run out of process) stores a given reason without the note and notes an archive without one. Removing the recording block fails two of them; the later-transition regression verifies that a missing or blank reason clears previous status metadata while retaining validation provenance. `composer ci` (459 tests, 1721 assertions, PHPStan clean).

## [0.18.30] - 2026-10-07

### Fixed

- A validated finding whose proposals all reached a terminal decision (applied, rejected, acknowledged, retired) no longer counts as open work. `LearningCatalog::overview()` leaves it out of `findingAttentionIds`, so `backlog` and the SessionStart hint stop counting decided findings. On a mature root, 19 of 56 backlog findings were already decided and only looked pending, because the last bookkeeping step was manual and easy to forget. A finding with no proposal, or one a candidate/approved proposal still waits on, stays in the backlog.
- `ProposalTransitionManager::reject()`, `acknowledge()` and `apply()` now move the proposal's still-validated source findings to `consolidated` (only when no other proposal still waits on them), through the new `FindingConsolidationService`. The proposal transition is not undone if that step fails; the error names the repair (`finding-reconcile`).
- `FindingTransitionManager` no longer overwrites `validated_by` and `validated_at` when consolidating a finding; they still record who validated it and when. Validating a candidate behaves as before.
- `backlog` looks findings up with one `findings()` call instead of `finding()` per id, which revalidated the whole root each time.

### Added

- `agent-learning finding-reconcile --by ACTOR [--dry-run]`: consolidates validated findings whose proposals are all terminal, for roots decided before the transitions did it themselves. `backlog` points at it when such findings exist.
- `agent-learning finding-queue [--probe PATH]... [--format text|json]` and `FindingReviewQueue`: a read-only list of backlog findings with deterministic facts (proposals citing the finding, scope paths that no longer resolve, how much of the conclusion already exists in probe files, the transitions the lifecycle accepts). Like `proposal-queue`, it never recommends a bucket, owner or transition; that judgement stays with a named human.
- `WordingOverlap`, the exact/4-gram overlap measure, now shared by `proposal-queue` and `finding-queue`.

### Validation

- `composer ci` (444 tests, 1670 assertions, PHPStan clean). New `FindingConsolidationTest` (7 tests); disabling the transition hook fails two of them. `LearningCatalogTest` now expects a finding cited only by a rejected proposal to be bookkeeping, not attention. Against the IT-Portal root, `finding-reconcile --dry-run` listed exactly the 19 findings decided by hand and `finding-queue` listed the 37 real backlog findings.

## [0.18.29] - 2026-10-07

### Added

- `agent-learning proposal-queue [--probe PATH]... [--format text|json]` and `ProposalReviewQueue`: a read-only list of the proposals still waiting for a human decision (candidate) or for application (approved). Each row carries only deterministic facts: age, source-finding count, the transitions the lifecycle accepts for that status and action, lineage (`corrects`, `corrected_by`, `supersedes`, `conflicts_with`), other proposals on the same target with their status, scope and target paths that no longer resolve, and how much of the proposed wording (share of its word 4-grams, or an exact whitespace-normalised match) already exists in the target skill file and in any `--probe` file. It never recommends approve, reject or acknowledge; that judgement stays with a named human. Motivation: a reviewer judging a queue by hand called two proposals duplicates from memory instead of from the repository, and missed that three approved memory proposals were already present in `MEMORY.md`.

### Changed

- Document on `LearningCatalog::finding()`, `proposal()` and `guidance()` that every call validates the whole Learning root again. A host that looked up 56 attention findings one by one paid about 12 seconds per session start on a mature root; `findings()` and `proposals()` validate once and are the batch path. No behavior change: the catalog still caches nothing, so a long-lived host never reads a stale snapshot.

## [0.18.28] - 2026-10-03

### Added

- `LearningLineageService::lineage()` and `precedentsForTask()` take a trailing `bool $repairProjection = true`. With `false`, an absent, empty or stale derived graph throws the existing `LearningLineageProjectionUnavailable` instead of being rebuilt, and the database is opened through `GraphStore::openReadOnly()`, so nothing under the Learning root is created or modified - including a zero-byte or half-built file at the projection path, which `GraphStore`'s ordinary constructor would have completed with a full schema just by being opened. A non-empty database whose schema this reader cannot use is refused with a `RuntimeException` (fail closed), not repaired. The default is unchanged: command-line consumers keep the self-healing read introduced in 0.18.6. This is for consumers that answer an HTTP `GET`, which must not write into Learning's derived cache or rescan every source record per page view, and that would rather show "projection stale" than repair it (#144).
- Requires `voku/agent-graph` `^0.2.3` (was `^0.2.0`), the release that added `GraphStore::openReadOnly()`.
- Every other lineage failure is unchanged in both modes: invalid durable data, Learning state moving mid-read and a corrupt database still fail closed, and `verifyCurrent()` still reports staleness.

### Validation

- New `LearningLineageObservingReadTest` (11 tests): an absent and a stale projection are reported for both `lineage()` and `precedentsForTask()`, and a before/after snapshot of every path under the root (hash, mtime, size, directories) is identical; a current projection answers identically in both modes and is not touched; a root with no records still answers empty with no `.derived` directory; the default still repairs; a corrupt database still raises `PDOException`; a zero-byte file stays zero bytes and a database with only `graph_meta` is not completed (both failed against the writable open, which grew the latter from 12,288 to 45,056 bytes). Seven mutants (repair always on, either method dropping the flag, default flipped, writable open, no empty-file guard, observing never read-only) each fail the suite.
- Local `composer ci` (428 tests, 1590 assertions) clean.

## [0.18.27] - 2026-09-26

### Fixed

- Daily event sequences may grow past 999. `recall-selection.*`, `guidance-outcome.*` and the read-compatibility `outcome.*` ids now accept a zero-padded sequence of **at least** three digits (`.1000`, `.1001`, …) instead of exactly three. The writers (`voku/agent-recall-compiler` `EventHistoryWriter::nextEventId()` / `OutcomeLogger`) already parse the previous maximum numerically and format with `%03d`, so after `.999` they emit `.1000` - which `RecallSelectionEventParser` then rejected, and `agent-loop verify` failed for the rest of the day once a busy learning root crossed 999 selections (observed: 1023 selections on 2026-09-26 in one consuming project). No id is rewritten; every existing three-digit id stays valid.
- `RecallSelectionEventRepository` and `GuidanceOutcomeEventRepository` order events with `strnatcmp` instead of `strcmp`, so `.1000` sorts after `.999`. Three-digit ids keep their order.

### Validation

- New tests: a four-digit sequence is accepted by both event parsers, a two-digit one is still rejected, and the repository orders `.002`, `.999`, `.1000` numerically. Against the previous source the new tests fail (3 errors); with the new parser but the old `strcmp` the ordering test fails on its own.
- Local `composer test` (417 tests, 1559 assertions) and `composer phpstan` clean.

## [0.18.26] - 2026-09-24

### Added

- `ProposalProjection` exposes the lifecycle moments `ProposalTransitionManager` already writes into the proposal record: `$acknowledgedAt`/`$acknowledgedBy`, `$appliedAt`/`$appliedBy` and `$retiredAt`/`$retiredBy`. Each pair is `null` exactly when that transition has not happened. Until now the projection stopped at `$approvedAt`, so a consumer that wanted to date anything after approval had to read `$proposal->raw` - which this package's own `AppliedGuidanceTargetValidator`, `DreamingEvaluator` and `CorpusAnalyticsService` do, and which a presentation-layer consumer must not (#140).
- `GuidanceProjection::$appliedAt`: when the guidance became durable, taken from its source proposal's `applied_at`. `null` while the proposal is approved but not yet applied.

No stored field is added or changed: these values are already in every record written by the corresponding transition, and a record that predates it projects `null`. All new constructor parameters are trailing and optional, so positional construction against the earlier shape keeps compiling.

Not in scope, noted for a follow-up: `reject()` records no time at all, so there is no `rejectedAt` to project, although `DreamingEvaluator` already reads a `rejected_at` that nothing writes.

### Validation

- The new fields are asserted inside the existing tests that drive each real transition (`acknowledge`, `apply`, `retire`), equal to the value the writer persisted, not to a hand-written fixture. Six mutations - each mapping nulled, one pointed at the wrong key, and the guidance mapping nulled - are each killed.
- Local `composer ci`: 413 tests, 1554 assertions, PHPStan clean; exact-head PR CI is the release gate.

## [0.18.25] - 2026-09-24

### Added

- `DreamService::run(DreamRequest): DreamOutcome`, the typed entry point for a Dream run. It owns the validator → evolution → suppression → evaluation composition that previously lived only inside `agent-learning dream`, so embedding owners (agent-loop, and through it agent-ui) can run Dream and read its `DreamRunResult`, history projection and written candidate ids without rebuilding that sequence or parsing CLI output. A run is read-only unless `writeCandidates` is set, and even then only writes candidate Proposals; nothing becomes active guidance without the existing human review path.

### Changed

- `agent-learning dream` delegates to `DreamService`; its text and JSON reports are unchanged.

### Validation

- Local `composer ci`: 413 tests passed; exact-head PR CI is the release gate.

## [0.18.24] - 2026-09-23

### Changed

- `RunLearningDecision::$reason` is optional (`non-empty-string|null`); `RunLearningDecisionStore::record()` accepts no reason, and a blank one is stored as `null`. The decision, Finding ids, and follow-up reference are the evidence. Existing records with a reason stay readable. Typed consumers must accept a `null` reason.
- Dream no longer emits `outcome_missing` for selected-but-unjudged guidance: an unjudged selection is neutral. The judged/selected metric remains and is now labelled "Outcome coverage".

### Validation

- Local `composer ci` passed (409 tests, PHPStan clean); exact-head PR CI is the release gate.

## [0.18.23] - 2026-09-23

### Added

- Record optional decision-time `attribution` on guidance outcome events (`seen_before_decision`, `also_prescribed_by`) and expose unconfounded helpful outcomes as `GuidanceUsageSummary::$attributableHelpfulEventIds`, the candidate set for a causal behavioral-value audit (#137).

### Validation

- Local `composer ci` passed with 407 tests, 1,505 assertions, and PHPStan clean; PR #137 exact-head CI is the release gate.

## [0.18.22] - 2026-09-20

### Added

- Add the Learning-owned `agent-skill-promotion` consumer skill for shaping bounded `UPDATE_SKILL` and `CREATE_SKILL` candidates through the existing `prepare` and `proposal-import` owner paths while preserving human Proposal authority (#135).

### Validation

- PR #135 passed exact-head CI on PHP 8.3, 8.4, and 8.5 plus the installed-skill consumer; local `composer ci` passed with 394 tests, 1,478 assertions, and PHPStan clean.

## [0.18.21] - 2026-09-19

### Added

- Add a typed, read-only human Finding intake projection that reports current status, validation state, classification, and owner-supported `available_actions` after capture, review transitions, and classification (#131, #132).
- Expose reviewer choices without fabricating a mandatory `next_action`, keeping validation and classification under explicit human/owner semantics (#131, #132).

### Fixed

- Reject `finding-classify` unless the Finding is already `validated`, preventing classification from bypassing the released human-review boundary (#131, #132).
- Make `FindingLifecycle::allowedTransitions()` the single transition-policy source used by mutation and intake projection (#131, #132).

### Validation

- PR #132 passed exact-head CI on PHP 8.3, 8.4, and 8.5 plus the installed-skill consumer (390 tests, 1,453 assertions; PHPStan clean).

## [0.18.20] - 2026-09-19

### Added

- Add `agent-learning finding-capture` for developers, product owners, and testers to record plain evidence-backed reports as unverified candidate Findings without a Session or caller-shaped evidence JSON (#128).
- Require an explicit reviewer conclusion when an unverified candidate transitions to `validated`, recording the validator and timestamp while retaining the original report lineage (#128).

### Validation

- PR #128 passed PHP 8.3, 8.4, and 8.5 CI, the clean installed-skill consumer, and local `composer ci` (388 tests, 1,430 assertions; PHPStan clean).

## [0.18.19] - 2026-09-19

### Fixed

- Make Learning attention/backlog semantics LearningNote-aware: validated Findings already represented by a current LearningNote remain validated for future recurrence evidence but are no longer mislabeled as immediate downstream Learning work (#124, #125).
- Route `learn backlog` through the typed `LearningCatalog::overview()` attention projection while preserving the historical validated-only backlog gate.

### Validation

- PR #125 passed exact-head CI on PHP 8.3, 8.4 and 8.5 plus the clean installed-skill consumer.

## [0.18.18] - 2026-09-18

### Added

- Add typed, read-only LearningNote repository-evidence review through `LearningNoteService::reviewEvidence()` and `agent-learning-note review`, exposing exact recorded/current hashes and per-source evidence state without mutating or re-anchoring the note (#121, #122).
- Route the packaged LearningNote authoring skill through the owner-backed review when repository evidence drifts, while keeping semantic review and explicit publish/retire authority separate (#121, #122).

### Validation

- `composer ci` passed with 382 tests, 1391 assertions, and PHPStan clean on PHP 8.4; the exact PR head also passed PHP 8.3 and 8.5 plus the installed-skill consumer and lineage rebuild benchmark.

## [0.18.17] - 2026-09-17

### Fixed

- Discover configured `learning_root` from `.agent-loop/init.json` in `LearningRootResolver::discover()` and `resolveExplicit()`. When a consumer project configures a custom learning root in `.agent-loop/init.json` (such as `infra/doc/agent-learning`), CLI commands without an explicit `--root` automatically resolve that location instead of falling back to default `.agent-loop/learning`.

### Validation

- `composer ci` passed with 381 tests, 1362 assertions, and PHPStan clean level 8.

## [0.18.16] - 2026-09-15

### Validation

- `composer ci` passed with 380 tests, 1360 assertions, and PHPStan clean level max.

### Fixed

- Let `proposal-reanchor` repair a shared target whose proofs block each other: `--supersede <drifted-id>=<replacement-id>` retires a semantically drifted applied proof (with `superseded_by`, actor, reason and a retirement history record) in the same transaction that re-pins the remaining proofs, and validates the root once. The replacement must exist, be active and name the same target; it is not approved or applied. Previously a drifted proof and a stale proof on one file made every transition roll back.

## [0.18.15] - 2026-09-14

### Fixed

- Report `null` / `N/A` for cohort latencies when no terminal transitions exist, rather than emitting a misleading `0.0d` (#115).
- Tolerate sub-day clock skew or timezone offsets when calculating finding-to-proposal durations.

### Validation

- `composer ci` passed with 374 tests, 1332 assertions, and PHPStan clean level max.

## [0.18.14] - 2026-09-14

### Fixed

- Distinguish semantic guidance drift from stale shared-target proof drift for applied memory/skill guidance: validate the reviewed `ADD`/`REPLACE`/`DELETE` effect before treating a whole-file hash mismatch as repairable, and surface the existing target-scoped `proposal-reanchor <target> --by ACTOR --reason TEXT` recovery only when the guidance still matches (#118, #119).
- Align the packaged `agent-learning-consumer` skill and applied-guidance proof documentation with that owner recovery, while keeping re-anchoring explicit, attributed, transactional, and fail-closed when semantic guidance is missing or changed.

### Validation

- PR #119 passed exact-head CI on PHP 8.3, 8.4 and 8.5 plus the clean installed-skill consumer; post-merge `main` CI passed on the merged commit.

## [0.18.13] - 2026-09-14

### Fixed

- Restore `0.18.8` changelog entry so release marker validation passes in release-tag workflow.
- Replace substring heuristics in `CorpusAnalyticsService` with strict owner-evidence (active constraint manifests in `constraints/active/`, structural `superseded_by`, canonical phrases) and expose explicit `RATIONALE_CORRECTED`, `OTHER_AUDITED_REASON`, and `UNKNOWN_LEGACY_REASON` buckets (#116).
- Remove invented 35% cohort threshold and arbitrary `HISTORICAL_ONLY`/`CURRENT_EVALUATION` classification from consolidation analysis (#117).

### Validation

- `composer ci` passed with 374 tests, 1330 assertions, and PHPStan clean level max.

## [0.18.12] - 2026-09-14

### Added

- Add `CorpusAnalyticsService` and `bin/agent-learning corpus-analyze` command to compute workflow evolution by monthly cohorts (#115), proposal terminal lifecycle breakdown (#116), and consolidation distributions (#117).
- Expose `corpusAnalytics(): CorpusAnalysisResult` on `LearningCatalog` for typed, read-only UI and agent integration.

### Validation

- `composer ci` passed with 374 tests, 1330 assertions, and PHPStan clean level max.

## [0.18.11] - 2026-09-14

### Added

- Add `LearningClassification::NO_DURABLE_LEARNING` to preserve pattern key and validation case lineage for validated Findings without creating promotion-ready soft guidance or Dream memory candidates when deterministic enforcement already owns the pattern (#112).
- Align package-owned consumer skills (`agent-learning-consumer`) and guidance tests with the `NO_DURABLE_LEARNING` classification (#114).

### Validation

- `composer ci` passed with 372 tests, 1303 assertions, and PHPStan clean level max.

## [0.18.10] - 2026-09-13

### Added

- Constraint generation now falls back to a bounded, engine-specific package
  precedent bundle only when a consuming project has no readable local example.
  PHPStan bundles a rule, registration, and valid/invalid/boundary/false-positive
  fixtures; PHP-CS-Fixer bundles a fixer, registration, before/after/boundary/
  false-positive fixtures, and a test shape. Project-local examples remain the
  first choice, and engines without shipped precedents receive none rather than
  unrelated generated guidance.

### Validation

- `composer ci` passed with regressions proving PHPStan and PHP-CS-Fixer fallback
  exports, local-example preservation, and the typed package resource boundary.

## [0.18.9] - 2026-09-13

### Added

- Typed consumer and maintainer resource scoping in `PackageResources`: `consumerSkills()` exposes consumer-facing skills (`agent-learning-consumer`, `agent-learning-note`, `agent-hard-constraint-author`, `agent-learning-ctx-evidence`), `maintainerSkills()` exposes `agent-learning-maintainer`, and `consumerInstructionFragment()` provides a concise AGENTS.md instruction fragment for consumer repositories.

## [0.18.8] - 2026-09-13

### Added

- `proposal-retire --superseded-by <proposal-id>` can retire an approved
  memory/skill guidance record only when the named replacement is an applied
  constraint with an active manifest and covers every source Finding from the
  guidance it replaces. The retirement retains both approvals and adds exact
  supersession lineage, so mechanically enforced rules can leave Recall's
  prompt pool without an unreviewed deletion or a fabricated legacy proof.
- Provide a comprehensive constraint precedent suite under `examples/constraints/`
  covering real-world PHPStan rules (custom rules, dynamic return type extensions,
  type specifying extensions) and PHP-CS-Fixer fixers, complete with configuration
  examples, test cases, and fixture structures (valid, invalid, boundary, and false-positive).
- Add `examples.json` few-shot usage and structural precedent guidance to
  `ConstraintGenerationPackageExporter`: constraint generation packages now
  instruct models to inspect structural precedents (rule/fixer interfaces, error builder
  usage, AST traversal, type resolving, false-positive avoidance, registration, and fixture
  isolation) tailored to the target constraint engine.
- Add `project-phpstan-precision` skill and update `agent-hard-constraint-author` to
  guide deterministic AST/type analysis and robust rule authoring.

### Changed

- `ConstraintPromotionValidator` now uses case-insensitive path segment matching for
  `sniffs` and `fixer` target rule paths.

### Validation

- `composer ci` passed with regression coverage for successful constrained
  supersession, refusal without the required active applied constraint, generation
  package prompt export with precedent guidance, and path segment validation.

## [0.18.7] - 2026-09-12

### Added

- Add explicit post-capture Finding classification through `FindingClassifier` and the `finding-classify` CLI command. Raw observation capture remains separate from reusable-learning triage, while supported tooling can now provide classification, pattern identity, and a validation case so `LearningNoteService::promotionReadiness()` can become satisfiable without schema edits or private-file mutation.

### Fixed

- `LearningLineageService::precedentsForTask()` can now accept task files and tags and applies that coarse relevance to active-note top-up candidates before the bounded capacity cut. Exact lineage precedents remain intact, legacy callers without task context keep their existing behavior, and expensive owner projection remains limited to selected candidates. This fixes the scale failure from #87 where lexicographically earlier unrelated note IDs consumed the entire top-up window and Recall never saw cross-task precedents that actually matched the task.

### Validation

- PR #103 passed exact-head PHP 8.3, 8.4 and 8.5 `composer ci` plus the installed-skill consumer for the supported Finding classification path.
- PR #104 passed exact-head PHP 8.3, 8.4 and 8.5 `composer ci`, PHPStan, the bounded file/tag relevance regression, and the installed-skill consumer.

## [0.18.6] - 2026-09-10

### Changed

- `lineage()` and `precedentsForTask()` reconstruct a missing or stale derived lineage graph instead of refusing. The graph is a Learning-owned projection of findings, proposals and active notes and holds no fact that cannot be recomputed, so refusing a read asked the caller to repair this package's own cache. The refusal also surfaced far from its cause: `FindingCreator::createValidated()` publishes a Finding and returns, so the command that failed was the next unrelated one that happened to consume lineage - in `voku/agent-loop` an edit-replay test that reports only `Failed asserting that 1 is identical to 0` and never mentions lineage. `LearningNoteService::publish()` and `retire()` already rebuilt after changing durable state; this closes the same loop for the writers that do not. Repair is confined to the two recomputable states, named by `LearningLineageProjectionUnavailable`: an absent database, and one whose stored revision no longer matches durable state. Unreadable records, invalid durable data, a corrupt projection file and Learning state moving mid-rebuild all still fail closed, and `verifyCurrent()` deliberately keeps refusing so the diagnostic that exists to detect staleness can still detect it. Reported as `voku/agent-loop#425`.

### Validation

- PR #100 passed exact-head CI for the owner-side self-healing read boundary. Dogfood against `voku/agent-loop` wrote a durable Finding and immediately ran the previously failing edit-replay and `enter` paths without a manual lineage rebuild.

## [0.18.5] - 2026-09-10

### Fixed

- `LearningLineageResult::toArray()` now exposes lossless `identity_depths` entries with the identity carried as a string value instead of only as a PHP array key. Numeric-looking task identities such as `403` therefore remain strings across the public owner boundary instead of being coerced to integer keys by PHP. The existing `depth_by_identity_id` projection remains temporarily for released-consumer compatibility while consumers move to the lossless form.

### Validation

- PR #96 passed exact-head PHP 8.3, 8.4 and 8.5 `composer ci`, the numeric-task-id regression through `LearningLineageService::precedentsForTask()`, and the clean installed-skill consumer.

## [0.18.4] - 2026-09-09

### Added

- `LearningNoteService::promotionReadiness()` and `candidatePromotionReadiness()` answer, read-only, whether a validated Finding could become a LearningNote and which required inputs are absent. `prepare()` already enforced the rule, but only by throwing on the first thing it disliked, which tells a caller that has decided to promote what to fix and tells a caller asking "is any of this reusable yet" nothing at all. A Learning root can accumulate validated Findings for months while every one of them is unpromotable; without a read-only answer that store looks like durable knowledge and behaves like a write-only log. Blockers are reported together rather than one at a time, because a Finding missing three fields is a different amount of work from one missing a classification. `prepare()` now derives its refusals from the same evaluator, so the two cannot drift, and its exception messages are unchanged.

## [0.18.3] - 2026-09-09

### Fixed

- `LearningLineageService::precedentsForTask()` now bounds active-note top-up work before projection: it deterministically enumerates active note identities, excludes lineage-selected notes, and decodes/evidence-checks only the remaining capacity instead of projecting the complete active-note corpus and discarding the excess afterwards.
- `LearningTaskPrecedentResult` now exposes `precedents_truncated` separately from lineage traversal truncation, so a capped active-note top-up cannot be mistaken for a complete owner observation when `lineage.truncated` is false.

### Validation

- PR #85 passed exact-head PHP 8.3, 8.4 and 8.5 `composer ci` plus the clean installed-skill consumer.
- Regression coverage proves a note beyond the requested cap is not projected even when projecting it would fail repository-evidence validation, while deterministic ordering, source-generation checks, and explicit truncation remain intact.

## [0.18.2] - 2026-09-07

### Fixed

- `LearningLineageService::precedentsForTask()` now returns active notes as candidate precedents up to `maximumRelatedIdentities` when a task has no direct findings or has remaining capacity, ensuring that new tasks receive relevant repository precedents without transient session memory.
- `LearningLineageService::precedentsForTask()` returns a bounded empty result when the given Learning root directory does not exist yet.
- `LearningNoteRepository::loadActive()` now reads only from the `notes/active` storage directory instead of scanning all statuses, preventing unreferenced or malformed retired notes from breaking active note loading.
- `LearningNoteService::publish()` and `retire()` now automatically rebuild the derived lineage graph so the lineage database remains current with published notes.
- `bin/agent-learning` and `bin/agent-learning-note` now resolve and require Composer's `vendor/autoload.php` before CLI execution to ensure external dependencies (such as `voku/agent-graph`) are properly autoloaded.

### Added

- Add `lineage-rebuild` CLI command to `agent-learning` for explicitly rebuilding the derived lineage graph.

### Validation

- PHPUnit passing on PHP 8.4 with 333 tests and 1124 assertions.
- PHPStan Level Max static analysis passing with zero errors.

## [0.18.1] - 2026-09-07

### Fixed

- `LearningLineageService::precedentsForTask()` now treats a genuinely empty Learning root as an explicit bounded empty result when no derived lineage database exists. Hosts that install `agent-learning` therefore do not become broken merely because they have no Learning records yet.
- Preserve fail-closed behavior when Learning source records exist but the derived lineage graph is missing or stale; the empty-state fix does not turn missing derived state into silent absence.

### Validation

- PR #82 passed the package compatibility gate and clean installed-consumer proof for the owner-first empty-state distinction required by `voku/agent-recall-compiler#159`.
- The separate `agent-learning#73` real-hundreds scale gate remains open and is not claimed by this patch release.


## [0.18.0] - 2026-09-07

### Added

- Add the exact persisted `finding_from_task` lineage relation and `LearningLineageService::precedentsForTask()` so consumers can seed bounded precedent lookup from one task id without scanning the full Learning corpus. Task anchors are traversed only by the task-precedent API; ordinary `lineage()` stays record-focused and does not fan out through sibling Findings from the same task.
- Add `LearningTaskPrecedentResult`, which keeps the bounded lineage identities, relations, limits, and truncation state visible alongside selected active LearningNote projections.
- Add `LearningNoteRepository::findActive()` as a true point read for `notes/active/<id>.json`; task-precedent lookup decodes only LearningNote ids returned by bounded lineage and re-checks the Learning source generation after those reads.

### Changed

- Include lineage projection version `2` in the derived graph revision and fingerprint identity. Graphs built before the task-anchor relation therefore fail stale after upgrade instead of silently returning an incomplete task-precedent result.

### Validation

- PR #79 passed exact-head PHP 8.3, 8.4 and 8.5 `composer ci` plus the clean installed-skill consumer. Regression coverage proves exact task anchoring, preserves ordinary record-lineage boundaries, surfaces truncation, and demonstrates that a malformed unrelated retired LearningNote is not decoded by the task-precedent path.
- The separate `agent-learning#73` hundreds-of-real-records acceptance remains open; this release adds the bounded owner API required for Recall dogfood and does not claim that external scale evidence.

## [0.17.0] - 2026-09-07

### Added

- Add the Learning-owned lineage projection over released `voku/agent-graph:^0.2.0`, limited to six mechanically encoded relation kinds across Findings, Proposals, and active LearningNotes. Projection is deterministic and deduplicated; no inferred similarity or generic graph mutation surface is introduced.
- Add `LearningLineageService` as the bounded typed owner API for rebuilding and querying the private derived lineage graph. Ordinary `lineage()` reads use a cheap Learning-source generation revision and expose only Learning identities, depths, and relations, while `verifyCurrent()` performs the deeper source-byte fingerprint and SQLite integrity verification.
- Bound lineage traversal to depth 8 and 500 related identities, preserve owner relation direction and kind in results, terminate cycles, and report truncation instead of allowing unbounded neighbourhood expansion.

### Validation

- PR #74 passed exact-head PHP 8.3, 8.4 and 8.5 package CI plus the clean installed-skill consumer for the typed six-kind projection and released `agent-graph 0.2.x` dependency.
- PR #76 passed exact-head PHP 8.3, 8.4 and 8.5 `composer ci` plus the clean installed-skill consumer for deterministic rebuild/query parity, stale-generation rejection, cyclic boundedness/truncation, and explicit deep verification.
- The real committed `agent-loop` Learning root currently contains 72 projected durable records (53 Findings and 19 Proposals), so the separate `agent-learning#73` hundreds-of-real-records scale acceptance remains open and is not claimed by this release.

## [0.16.1] - 2026-09-05

### Added

- Allow `FindingCreator::createValidated()` to publish optional typed `classification`, `pattern_key`, and `validation_case` metadata through the Learning owner boundary, so hosts can create an `ADD_LEARNING_NOTE` Finding that is immediately consumable by `LearningNoteService::prepare()` without hand-writing Learning-private storage.

### Validation

- PR #70 passed exact-head PHP 8.3, 8.4 and 8.5 package CI plus the clean installed-skill consumer before merge.

## [0.16.0] - 2026-09-04

### Changed

- Move package-owned skills from root `skills/` to `resources/skills/` following the shared repository layout convention. Introduce `PackageResources` as the single owner of package-shipped asset paths.

### Fixed

- Every transition now allocates its history id and writes under one root-scoped exclusive lock. `approve`, `reject`, `retire`, `acknowledge`, `apply` and `reanchor` each allocated their next id by scanning the log they were about to append to, so two runs that both read before either appended agreed on the same sequence number and wrote duplicate audit ids - into immutable history, the one place this package cannot repair. The lock file is `history/.transition.lock`, beside the logs it guards, so a project that already ignores `history/` ignores it too.

## [0.15.0] - 2026-09-04

### Added

- `proposal-reanchor <target>` repairs the applied `memory`/`skill` proofs pinned to one target file after it legitimately changed. `applied_validation.target_content_hash` pins the whole target, so a shared guidance home such as `MEMORY.md` could not be edited again - not even to repair an evidence path a directory move invalidated - without every applied record on that file reporting drift it did not cause; retiring answered a curation question nobody asked and re-applying is closed to an applied record. The repair is scoped to the target rather than one proposal because the drift belongs to the file: repairing one of several proofs would leave the root invalid and could never commit. It re-pins the hash in one transaction and only while each proposal's own guidance wording is still present, keeps approval/application/validation evidence unchanged, and requires an explicit actor and reason recorded per proposal in `history/reanchored-proposals.jsonl`.
- `history/reanchored-proposals.jsonl` is validated like the other transition logs: every record must name a known proposal, a reason, who re-anchored it and when, plus the target it re-pinned and that target's sha256 - the proof is the whole content of the record, so an entry missing it cannot be checked against the repository it describes.

### Changed

- The five dated transition-id generators share one scan, so a new transition cannot disagree with the existing ones about what "next" is.

### Fixed

- `proposal-reanchor` matches proofs by the file they resolve to rather than by how they spell it. `AppliedGuidanceTargetValidator` accepts `MEMORY.md` and `./MEMORY.md` as the same in-root target, so a root whose proofs used both forms repaired only one subset and then rolled the whole transaction back citing a proposal the caller had no way to name.

## [0.14.2] - 2026-09-01

### Fixed

- Accept multi-segment governed workflow task IDs as default Finding task references, so a Run can record a Finding for its own work without bypassing Learning validation. Ticket keys and explicit `TODO@...` references remain valid; ambiguous two-segment and malformed IDs remain rejected.

### Validation

- Focused Finding validator regression coverage accepts governed workflow IDs and preserves the invalid-ID boundary.

## [0.14.1] - 2026-09-01

### Added

- Expose complete read-only Finding and Proposal lists through `LearningCatalog`, with optional owner-status filtering and deterministic newest-first ordering, so consumers can browse Learning state without private storage scans.

### Validation

- Exact-head PHP 8.3, 8.4 and 8.5 package CI and the clean installed-skill consumer pass on the owner API follow-up.

## [0.14.0] - 2026-09-01

### Added

- Add first-class evidence-backed `LearningNote` precedents for `ADD_LEARNING_NOTE`, with a typed Learning-owned prepare/publish/read/status/retire boundary, stable `pattern_key` ownership, exact Finding/Proposal lineage, redaction, source-drift states, and compact read projections. LearningNotes are durable solved-case precedent, not active guidance or mutation authority.
- Add the package-owned `agent-learning-note` authoring skill and standalone CLI. The flow grounds current facts separately from validated historical Findings and synthesis, preserves human promotion authority, and ships with clean copied Composer consumer proof plus real bug-shaped and architecture/workflow-shaped dogfood.

### Fixed

- Make `finding-create` failures report the accepted evidence types and missing requirements together so a caller can repair an invalid Finding in one round trip.
- Expose `outcome_withheld_reason` through the typed `RecallSelectionEvent` owner API so downstream consumers do not need to inspect raw Learning JSONL history.
- Retire writes of the unversioned legacy outcome shape while keeping existing historical records readable, so new Learning state uses the versioned owner format without rewriting history.
- Make the installed `agent-learning-note` binary resolve Composer/package autoloading through the same supported path as the primary CLI instead of assuming a package-local `vendor/autoload.php`.

### Validation

- PR #57 established the durable typed LearningNote owner contract and passed exact-head package CI on PHP 8.3, 8.4 and 8.5.
- PR #59 passed exact-head package CI on PHP 8.3, 8.4 and 8.5, the focused LearningNote authoring regressions, two real-case dogfood fixtures, and the clean copied Composer installed-skill consumer.

## [0.13.6] - 2026-08-26

### Fixed

- Keep inactive and historical Learning records discoverable through the typed bounded overview by exposing deterministic recent finding and proposal IDs. Rejected, superseded, retired and other non-attention states remain browsable without downstream storage scans, while overview lists stay capped at 20 records.

## [0.13.5] - 2026-08-26

### Added

- Add the typed read-only `LearningCatalog` query boundary with bounded overview, finding, proposal, durable-guidance and task-scoped projections. The catalog preserves owner lifecycle states, finding/proposal/task lineage, guidance usage outcomes, rejected/history visibility and explicit attention candidates without exposing Learning's directory layout to consumers.

## [0.13.4] - 2026-08-25

### Fixed

- Preserve applied guidance records created before the 2026-08-09 physical-target-proof policy as immutable legacy history. Historical generic `file` targets and proof-less pre-policy `memory`/`skill` records remain readable, while new applications continue to require a modern `memory`, `skill`, or `constraint` target and current physical proof.

## [0.13.3] - 2026-08-20

### Fixed

- Make Constraint generation-package export adoption-aware. When the configured target rule and every registration file already exist, export now records `mode: adopt_existing`, keeps the validation commands and lineage evidence, omits synthetic PHP fixture expectations, and emits an adoption prompt instead of instructing the caller to generate duplicate enforcement.
- Keep incomplete enforcement in `mode: generate`: a missing target rule or any missing registration file preserves the existing generation package and four fixture expectations.
- Align the packaged hard-constraint author skill with the same generate-versus-adopt boundary while preserving explicit human activation authority.

### Validation

- PR #36 passed `composer ci` on PHP 8.3 and 8.4 on the exact final head. Focused regressions cover existing enforcement adoption, missing-target fallback, and missing-registration fallback; CodeRabbit's only review finding requested the missing-registration regression and was addressed before merge.
## [0.13.2] - 2026-08-20

### Fixed

- Match a PHPStan constraint's `target_rule_path` per path segment, case-insensitively and with backslashes normalised, instead of requiring the literal substring `/PHPStan/`. The previous check compared a filesystem path against a namespace-shaped fragment and rejected two legitimate layouts: a lowercase rule directory such as `phpstan/Rules/`, and any path whose first segment is the rule directory, which has no leading slash. Paths that merely contain the word, such as `rules/phpstanish/`, are still rejected.
- Name `constraint` as a durable target in the consolidation prompt, which previously offered only skill and learning-note outcomes while the result schema, promotion validator, generation exporter, activator and `constraint-*` commands all supported constraints. The prompt now requires deterministic enforceability, asks for the cheapest reliable owner, and states that proposing a constraint neither approves nor activates anything.

### Validation

- PR #32 passed CI on its exact head before merge, covering both regressions plus the package's own static analysis at level 8.

## [0.13.1] - 2026-08-18

### Added

- Add `FindingCreator::createValidated()` as the typed owner-level operation for creating one schema-valid validated Finding, including optional ID allocation, target-directory creation, duplicate protection, validation-before-publication, and atomic publication.
- Add standalone `finding-create` support over the same owner behavior for human and script callers.

### Documentation

- Document `FindingCreator` as the PHP lifecycle-host boundary so orchestrators do not need `finding-id` plus hand-written JSON or knowledge of the `findings/validated` storage layout.
- Keep the judgment boundary explicit: callers provide evidence-backed content and decide whether a Finding is warranted; Learning owns record validity, not the conclusion itself.

### Validation

- PR #28 passed CI on its exact head before merge for the owner-level Finding creation path.
- PR #29 passed CI run #240 for the PHP embedding and consumer-skill documentation.

## [0.13.0] - 2026-08-16

### Added

- Findings can optionally identify an external Composer package with
  `target_package` and the tested package identity with `tested_ref`, allowing
  host repositories to keep dogfood friction in the normal validated Finding
  lifecycle instead of a parallel feedback document.
- `FindingExporter` emits deterministic, read-only JSON for one exact target
  package. It preserves the raw Finding record and projects current source Run
  IDs through the existing `RunLearningDecision.finding_ids` relation rather
  than copying `run_id` onto Findings.

### Validation

- Existing Findings without an external target remain valid unchanged.
- PHP 8.3 and 8.4 CI is green, including PHPUnit and PHPStan level 8 over
  `src` and `tests`.

## [0.12.0] - 2026-08-15

### Changed

- **Breaking:** a governed Run Learning decision may bind to the exact Contract
  revision, implementation snapshot, validation evidence digest, and review
  evidence digest it describes. A later complete evidence boundary for the
  same Run can replace the stale close-out instead of leaving old Learning
  authoritative forever.
- The four evidence-binding fields are all-or-none and remain opaque to
  `agent-learning`; repository snapshot semantics stay owned by the workflow
  orchestrator.

## [0.11.1] - 2026-08-14

### Changed

- `dream` text output now prints selected-versus-judged guidance outcome
  completeness and warns with the exact selections still missing a judgement.
  Placeholder `unknown` rows therefore cannot make a human-facing report look
  complete merely because every selected item has a draft row.

### Validation

- PHP 8.3/8.4/8.5 CI is green on the merged change, including the deterministic
  Dream report regression for one judged selection out of two selected items.


## [0.11.0] - 2026-08-14

### Added

- `RecordIdGenerator` and `agent-learning finding-id`: record IDs are now
  allocated rather than guessed. Findings never had an allocator at all, and
  `ProposalIdGenerator` derived the next number by scanning the local
  directory for the highest one - unique only for a writer who can see every
  other writer. In a system built for several agents on several branches, two
  branches each saw `.004`, each allocated `.005`, and each passed its own
  validation because neither could load the other's file. The duplicate only
  appeared at the merge, where renumbering is most expensive.

### Changed

- **Breaking:** `ProposalIdGenerator` is replaced by `RecordIdGenerator`.
  Allocated IDs now carry a random suffix (`proposal.2026-08-14.a3f2c1`)
  instead of a per-day sequence. The date prefix is unchanged, so a record set
  still reads as a timeline.
- Finding and proposal ID validation accepts both the legacy sequential suffix
  and the new random one. **Existing IDs are not migrated**: they are published
  in changelogs, memory rows and proposal citations, and rewriting them would
  break every reference to buy nothing.

### Fixed

- `GuidanceCandidateProposalWriter` now refuses to write over an existing
  candidate. The free filename used to be guaranteed by the sequential
  allocator's construction; an allocated suffix does not provide it, so the
  guarantee is asserted rather than assumed.

### Validation

- 239 tests and PHPStan level 8, plus the change applied against agent-loop's
  live store: 27 findings and 14 proposals carrying legacy sequential IDs all
  still validate, and `learn backlog` stays clear.
- The collision test injects its entropy source instead of sampling real
  randomness. Drawing a thousand suffixes and demanding no repeat carries a
  2.94% failure probability per run - roughly one CI run in thirty-four - and
  measures `random_bytes` rather than this package.

## [0.10.0] - 2026-08-12

### Added

- `RunLearningDecision`, `RunLearningDecisionStatus` and
  `RunLearningDecisionStore`: agent-learning now owns the durable Learning
  close-out for a governed Run, keyed by `run_id`. Previously this lived in
  `agent-session`, where pruning working memory destroyed the record that
  explained why a Run had been allowed to close. A decision recorded here
  outlives the Session it was reached in.

### Changed

- **Breaking:** the canonical learning root is `.agent-loop/learning`, and
  historical discovery of older locations is removed. A repository that kept
  learning state elsewhere must migrate it or configure the root explicitly;
  nothing is copied, symlinked or dual-read. See `UPGRADING.md`.

## [0.9.0] - 2026-08-09

### Changed

- **Breaking:** `APPLIED` Memory/Skill guidance must now prove that the reviewed
  mutation physically exists in a concrete canonical target under the configured
  project root. `applied_validation` requires `target_source_ref` and a SHA-256
  `target_content_hash`; repository validation checks the real file and the
  action postcondition before accepting the applied state.
- `ADD` requires the new wording to be present, `REPLACE` requires the new wording
  to be present and the old wording absent, and `DELETE` requires the old wording
  to be absent. A semantic proposal target alone is no longer sufficient proof
  that application happened.
- Application proof and authority handoff remain separate. A physically changed
  Skill or Memory file is evidence that the mutation landed; it does not by itself
  prove a downstream recall consumer selects that canonical source.

### Fixed

- `ProposalTransitionManager::apply()` now fails repository re-validation and
  rolls back to `approved` when Memory/Skill application evidence is missing,
  points outside the configured project root, references a missing file, carries
  the wrong content hash, or does not satisfy the proposed mutation.
- Successful application history is not appended when the physical target proof
  fails.

### Documentation

- Added `docs/applied-guidance-proof.md` describing the physical-proof contract,
  the distinction between semantic target identity and repository source
  evidence, and why canonical-source activation/retirement remain separate.

## [0.8.12] - 2026-08-03

### Changed

- Replaced host-project-specific release notes with repository-neutral wording.
- Migrated PHPUnit data providers to attributes, removing PHPUnit 12
  deprecation warnings from the release suite.

## [0.8.11] - 2026-08-02

### Added

- Add explicit `history-rebuild` and `history-status` commands. They produce
  deterministic `active-guidance.snapshot.json`, `chronicle.jsonl`, and a
  source-digest manifest from immutable learning evidence, and fail clearly
  when a compact projection is missing, corrupted, or stale.
- Include compact-history inventory metrics in the schema-versioned Dream
  report: active/archived records, files and bytes read, projection size, and
  compression ratio. Runtime remains opt-in so standard reports stay byte-stable.

### Fixed

- Calculate outcome completeness from unique selected
  `(compilation_id, guidance_id)` identities, report no rate for an empty
  selection history, count producer decision overlap before deduplication, and
  use the reviewable decision population for the stale-candidate rate.

## [0.8.10] - 2026-07-31

### Added

- Extend Agent Dreaming replacement detection with explicit newer-finding lineage,
  harmful-outcome corrected successors, and scope narrowing; extend conflict
  detection with contradicted guidance lineage and exact cross-tier duplicates.
- Validate the optional explicit lineage fields used by those policies and add
  outcome-completeness and stale-candidate rates to the deterministic report.

### Changed

- Document the DreamRunResult contract and the explicit human review/forgetting
  flow without creating another documentation tree.

All notable changes to `voku/agent-learning` will be documented in this file.

The format follows Keep a Changelog, and this project uses semantic versioning where practical.

## [0.8.9] - 2026-07-31

### Fixed

- Include the Dreaming value objects, evaluator, evidence-quality auditor, and
  replacement/conflict policies in the package archive. Version 0.8.8 wired
  the CLI to those classes but omitted the newly added source files, causing
  `agent-loop learn dream` to fail at runtime with a missing-class error.

## [0.8.8] - 2026-07-31

### Added

- `dream`: a deterministic, human-reviewed guidance-maintenance command. It
  rebuilds its result from immutable recall-selection and guidance-outcome
  histories; audits missing versus unknown outcomes, unresolved file evidence,
  and aged findings; reports compact machine-readable or text output; and
  writes no durable guidance unless `--write-candidates` is explicitly passed.
  Reports deliberately omit generated timestamps so equal inputs produce
  byte-stable output.
- Conservative `REPLACEMENT_CANDIDATE` production for exact, explicit applied
  guidance successors, plus report-only `CONFLICT` records. A conflict needs
  explicit `conflicts_with` lineage; unrelated wording under one pattern key is
  not guessed to be contradictory.
- Stable evolution decision keys. Candidate, rejected, and acknowledged review
  records now suppress only an unchanged decision key, allowing materially new
  evidence to create a new review candidate without replaying a rejected one.

## [0.8.7] - 2026-07-28

### Fixed

- `guidance-evaluate --write-candidates` regenerated a proposal a reviewer had
  already declined. `GuidanceCandidateProposalWriter::findExistingCandidate()`
  only scanned `proposals/candidate/`, so once a candidate was rejected (and
  therefore moved to `proposals/rejected/`) the next run no longer saw it and
  wrote an identical decision under a fresh proposal ID. Rejecting five
  auto-generated candidates and re-running the command immediately recreated
  all five. The lookup now also scans `proposals/rejected/` and
  `proposals/acknowledged/`, so a terminal human decision suppresses
  regeneration of the same guidance_id + decision_type + source_tier +
  target_tier combination. `approved`/`applied` are deliberately not included:
  those describe a change that landed, not a decision to stop proposing.

## [0.8.6] - 2026-07-28

### Added

- `ConstraintEngine::PHPCS` (`phpcs`). Repositories that enforce constraints with
  PHP_CodeSniffer sniffs previously had no honest way to express that: the enum
  offered only `phpstan`, `php_cs_fixer`, `test`, and `ci`, and `php_cs_fixer`
  is a different tool (php-cs-fixer) with a different rule location and command,
  so reusing it would have mislabeled the constraint. Discovered downstream in
  a downstream repository, where a `*_UnitCest.php` constraint had to be a phpcs
  sniff because `phpstan.neon` excludes `*Cest.php` from analysis entirely,
  making an equivalent PHPStan rule unable to ever fire. `ConstraintPromotionValidator`
  now applies the matching symmetry checks for the new engine: a `phpcs`
  constraint requires a phpcs/codesniffer validation command and a
  `target_rule_path` pointing at a `/Sniffs/` location.

## [0.8.5] - 2026-07-28

### Fixed

- `SkillStalenessPolicy`, `MemoryToSkillPromotionPolicy`, and
  `SkillToConstraintPromotionPolicy` did not propagate an approved proposal's
  `scope_justification` into the generated candidate's `proposalExtras`, unlike
  `MemoryStalenessPolicy` (fixed in 0.8.4/d436428 for the memory tier only).
  A `guidance-evaluate --write-candidates` run for a skill-tier STALE_CANDIDATE
  or a memory-to-skill / skill-to-constraint PROMOTION_CANDIDATE whose source
  proposal's scope was legitimately broader than any single cited finding
  (and had a `scope_justification` explaining why) would hit
  `ProposalValidator`'s "proposal scope is broader than source finding
  evidence without justification" check and abort the entire
  `write-candidates` batch, including every other pending candidate. All three
  policies now build `proposalExtras['scope_justification']` from the source
  proposal the same way `MemoryStalenessPolicy` does.

## [0.8.4] - 2026-07-15

### Added

- `guidance-evaluate` now warns when `history/outcomes.jsonl` contains records
  in the older "outcome.*" session-summary shape (helpful/irrelevant/harmful
  as proposal-ID arrays, predating the per-guidance-item "guidance-outcome.*"
  shape). `OutcomeRepository::loadAll()` already validated both shapes without
  error, but `GuidanceOutcomeEventRepository::load()` -- and therefore every
  `GuidanceUsageProjector` statistic and promotion/staleness decision -- has
  always silently skipped anything that is not `guidance-outcome.*`. A
  guidance item whose only recorded usage was in the older shape was
  indistinguishable from one that was never used at all, with no signal that
  older data was excluded. New `GuidanceOutcomeEventRepository::countLegacyRecords()`
  makes that count explicit; `guidance-evaluate` now prints it before its
  usual summary/decision output when the count is non-zero. This does not
  migrate old records into the new shape (that would require fabricating
  matching recall-selection linkage that never existed for them) -- it only
  makes the existing exclusion visible instead of silent.

## [0.8.3] - 2026-07-15

### Fixed

- `constraint-export`, `constraint-activate`, and `proposal-validate` failed with
  "proposal file does not exist" when given a bare proposal ID (e.g.
  `proposal.2026-06-14.001`) instead of a full file path, because they resolved
  `--proposal` via `Cli::resolveProposalPath()`, which concatenates the raw
  argument onto each status directory without appending `.json` and without
  falling back to `ProposalTransitionManager::resolveProposalPath()`.
  `constraint-loop` and `proposal-approve`/`proposal-reject` already handled bare
  IDs correctly via `resolveProposalPathOrId()` -- the three affected commands now
  use the same resolver, so all proposal-referencing commands accept either a
  bare ID or a full path consistently.

## [0.8.2] - 2026-07-15

### Added

- New `proposal-acknowledge` command and `ProposalTransitionManager::acknowledge()`,
  plus a new `ProposalStatus::ACKNOWLEDGED` status and `proposals/acknowledged/`
  directory. Closing a candidate `NO_DURABLE_LEARNING` proposal previously required
  `proposal-reject`, which is semantically wrong: `NO_DURABLE_LEARNING` already
  represents a correct, considered conclusion ("nothing durable to change here"),
  not a decision a maintainer disagreed with. `approve()` was already (correctly)
  refusing `NO_DURABLE_LEARNING`, leaving `reject()` as the only available terminal
  transition and producing an audit trail that reads as disapproval for what is
  actually acceptance. `acknowledge()` only accepts proposals whose `action` is
  `NO_DURABLE_LEARNING`; every other action must still go through `approve()` or
  `reject()`.

## [0.8.1] - 2026-07-15

### Fixed

- Preserve an approved memory proposal's non-empty `scope_justification` when
  `guidance-evaluate --write-candidates` creates a stale-review candidate. This
  keeps a valid broader scope reviewable instead of failing candidate validation
  after the justification was dropped during projection.

## [0.8.0] - 2026-07-06

### Added

- add docs about https://github.com/ctxrs/ctx and how to use it for findings existing learnings from your coding agents
- New `backlog` CLI command that lists validated findings not yet consolidated into a proposal and
  exits non-zero while any remain. This is a deterministic gate for the recurring "only the recent
  findings were processed" failure: a learning-loop pass can no longer be reported as done while a
  backlog of unconsolidated findings exists. `--allow-nonempty` makes the listing informational
  (exit 0) for reporting without gating. Backed by `BacklogCommandTest`.

## [0.7.0] - 2026-06-23

### Added

- Added a `retired` `ProposalStatus`, reachable only from `applied` via the new
  `ProposalTransitionManager::retire()` / `proposal-retire` CLI command. Once a proposal's durable
  change is fully captured in its target skill/doc/memory home, retiring it moves the file to
  `proposals/retired/` and appends an immutable record to the new `history/retired-proposals.jsonl`
  (validated by `DecisionHistoryValidator`). Consuming projects do not need any change in
  `voku/agent-recall-compiler`: its `RecallRepository::loadActiveGuidance()` already only scans
  `proposals/approved/` and `proposals/applied/`, so a retired proposal is simply never read into the
  active recall guidance pool again, instead of accumulating there forever.
- `ProposalValidator`'s source-finding check now also accepts findings with
  `FindingStatus::ARCHIVED` (previously only `VALIDATED`/`CONSOLIDATED`), and
  `ProposalTransitionManager::approve()`'s inline check was widened to match, so a finding can be
  archived after its proposal already cited it as evidence without breaking that proposal's
  validation on a later `validate`/`approve`/`retire` run.

## [0.6.1] - 2026-06-20

### Fixed

- `Cli::parseOptions()` used `foreach ($tokens as $index => $token)` with a manual `$index++` to skip
  a consumed option value. `foreach` ignores manual mutation of the loop variable, so the consumed
  value was re-read on the next iteration and pushed onto `$arguments` as a bogus leading positional
  argument. Any command that reads its primary ID from `$arguments[0]` (`proposal-approve`,
  `proposal-reject`, `proposal-mark-applied`, `finding-transition`, and `constraint-export`/
  `constraint-activate`/`constraint-loop` when given a bare ID) silently operated on the wrong record
  whenever at least one `--option value` pair preceded it. Switched to an explicit indexed `for` loop
  (matching the already-correct pattern in the sibling `voku/agent-recall-compiler` package) and added
  a regression test that exercises `proposal-approve` through `Cli::run()` with space-separated options.

## [0.6.0] - 2026-06-19

### Added

- Add validating recall history in learning root checks

### Refactored

- Consolidate learning root resolution

## [0.5.0] - 2026-06-18

### Added

- Add strict recall-selection and per-guidance outcome event models, parsers, and JSONL repositories.
- Add deterministic `GuidanceUsageProjector` summaries for eligibility, selection, application, explicit outcomes, distinct tasks, timestamps, and evidence event IDs.
- Add typed evolution decisions for promotion, staleness, replacement, conflict, and no-action review results.
- Add separate conservative policies for finding-to-memory, memory-to-skill, skill-to-constraint, memory staleness, skill staleness, and constraint review.
- Add `guidance-evaluate` CLI to validate event histories, print deterministic usage summaries and decisions, and optionally write reviewable candidate proposals.
- Add idempotent candidate proposal writing with preserved event provenance under `evolution_decision`.
- Add guidance-evaluation schema documentation and a complete fixture showing findings to memory to recalled outcomes to skill-promotion candidate.
- Add regression coverage for deterministic projection, malformed and duplicate events, selected/applied/helpful separation, promotion gates, harmful blockers, stale review behavior, constraint inactivity, candidate provenance, and idempotent writes.

### Changed

- Allow `OutcomeRepository` validation to read new `guidance-outcome.*` event rows alongside legacy aggregate outcome records.
- Update README and bundled skills to document immutable event projection, candidate-only writes, and the human approval gate.

## [0.4.0] - 2026-06-18

### Added

- Add typed learning triage with `LearningClassification` values for `CREATE_SKILL`, `UPDATE_SKILL`, `ADD_LEARNING_NOTE`, and `IGNORE`.
- Add `ValidationCase` support so findings, consolidation results, and proposals can carry concrete `given` / `when` / `then` behavior checks.
- Add optional `classification`, `pattern_key`, and `validation_case` fields to findings.
- Add optional `learning_decision`, `pattern_key`, `validation_case`, and `overlap_check` fields to consolidation results and proposals.

### Changed

- Update consolidation prompts to default useful raw lessons to `ADD_LEARNING_NOTE`, prefer `UPDATE_SKILL` over duplicate skill creation, and reject praise, self-justification, or generic advice.
- Require `CREATE_SKILL` proposals to prove existing skill overlap was inspected and that maximum overlap is not above 50%.
- Preserve learning triage metadata when importing consolidation results into candidate proposals.

## [0.3.0] - 2026-06-15

### Added

- Add `constraint-activate` to write active constraint manifests from approved or applied constraint proposals.
- Add `constraint-loop` to export, apply, and activate generated constraints with one explicit tooling command.
- Add learning-root `config.json` path settings for `project_root`, `constraint_generation_dir`, and `active_constraints_dir`.

### Changed

- Resolve constraint example, generation-package, and active-manifest paths from CLI options, learning-root configuration, or legacy project-root inference.

## [0.2.0] - 2026-06-14

### Added

- Add typed constraint promotion models (`ConstraintSpecification`, `ConstraintEngine`, `Detectability`, `FalsePositiveRisk`) for hard-constraint candidates.
- Add promotion-gate validation for confirmed findings, scope, boundaries, detectability, validation commands, false-positive risk, and engine-compatible target paths.
- Add `constraint-export` to write generation packages containing specifications, source findings/proposals, examples, validation plans, and generation prompts.
- Add generated-rule outcome result types such as `violation_detected`, `false_positive`, `rule_suppressed`, and `rule_disabled`.

### Changed

- Require generated files, registration file, commit, tests, validation result, and content hashes when applying constraint proposals.

## [0.1.0] - 2026-06-12

### Added

- Add Active Guidance modeling and repository to parse/load active guidance files.
- Add Rejection filtering via a repository and selector to skip proposing previously rejected items.
- Add structured JSON-based consolidation input prompt formatting inside fenced JSON blocks for secure LLM parsing.
- Add consolidation result parsing and schema validation supporting concrete result types (`ADD`, `DELETE`, `REPLACE`, `REJECT`, `NO_DURABLE_LEARNING`).
- Add proposal importer to atomically write candidate proposals.
- Add transition managers for atomic finding and proposal lifecycle operations (approvals, rejections, application states) with rollback support.
- Add outcome logging and repository to track applied proposal outcomes.
- Integrated all new operations into the CLI tool (`proposal-import`, `finding-transition`, `proposal-approve`, `proposal-reject`, `proposal-mark-applied`).

## [0.0.2] - 2026-06-11

### Added

- Add deterministic multi-selector consolidation preparation with repeatable `--finding`, `--task`, `--ticket`, and `--scope` selectors plus `--since` and `--until` date filters.
- Print selected findings before writing consolidation input.
- Append `templates/consolidation-prompt.md` from the learning root during `prepare`.
- Add proposal lifecycle directory validation through `ProposalLifecycle`.
- Add `FindingSelection` for explicit consolidation input selection.

### Changed

- Replace the project-specific default task ID pattern with a generic default that accepts IDs like `PROJECT-123`, `GH-123`, and `TODO@path`.
- Rename `DecisionRecorder` to `DecisionHistoryValidator` because the class validates history and does not record decisions yet.
- Document the difference between proposal actions and proposal lifecycle status.
- Remove host-project-specific examples and local filesystem links from package documentation and fixtures.

### Fixed

- Reject invalid finding status and `validation_status` combinations.
- Reject invalid proposal action and status combinations, such as `REJECT` with `approved`.
- Reject proposal files whose embedded status does not match their `proposals/<status>/` directory.
- Validate `approved_at` timestamps on proposals when approval metadata is present.

## [0.0.1] - 2026-06-09

### Added

- Initial CLI for validating findings, proposals, and decision history.
- Initial consolidation prompt generation for one task selector.
- Append `templates/consolidation-prompt.md` from the learning root during `prepare`.
- Finding, proposal, evidence, JSONL, redaction, and path validation primitives.
