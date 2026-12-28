# Concepts

The Learning record types, maintenance passes and ownership boundary of `voku/agent-learning`. Exact validation rules and JSON shapes are in [Record formats and validation](record-formats.md); commands are in the [CLI reference](cli.md).

## Findings
A **Finding** represents a single raw experience or observation captured from a task session. It stores:
* An observation and a hypothetical rule or pattern.
* A confidence level.
* Explicit validation metadata (`unverified`, `validated`, `invalidated`).
* A validated conclusion detailing why the pattern was verified or rejected.
* Optional learning triage metadata:
  * `classification`: `CREATE_SKILL`, `UPDATE_SKILL`, `ADD_LEARNING_NOTE`, or `IGNORE`.
  * `pattern_key`: stable dot-separated clustering key such as `tests.add_before_change`.
  * `validation_case`: concrete `given` / `when` / `then` behavior check.

`ADD_LEARNING_NOTE` is the default durable capture. `CREATE_SKILL` should be rare; prefer `UPDATE_SKILL` when an existing skill already owns the behavior. `IGNORE` is valid for praise, vague reflection, one-off details, and already-covered guidance.

A validated Finding is *open* until one of these is recorded:

* a LearningNote cites it, also a retired one. An active note without `repository_evidence` does not count, because Recall does not deliver it;
* a Proposal that cites it is decided, whatever the decision;
* it is classified `IGNORE` (`finding-classify <id> IGNORE`) or `NO_DURABLE_LEARNING`, which also needs a pattern key and a validation case;
* it leaves the status `validated`, for example with `finding-transition <id> superseded --by <name> --reason <text>` or the same with `archived`;
* a confirmed Finding names it in the record field `supersedes_findings`. No command writes that field, so use the transition above.

A Finding about another package (`target_package`) is never open here. `LearningCatalog::openValidatedFindings()` lists the open ones, and `voku/agent-recall-compiler` may offer those whose scope names the paths of a task as observations from the time they were confirmed. Nothing checks their conclusion against the current source again.

## LearningNotes
A **LearningNote** is a durable, evidence-backed solved-case precedent derived from validated Findings classified `ADD_LEARNING_NOTE`. It preserves useful context such as what happened, what failed, why the resolution worked, and when the lesson does or does not apply without promoting one case into active project guidance.

LearningNotes have stable `pattern_key` ownership, exact Finding/Proposal lineage, versioned schema, redaction, repository-evidence currentness, and explicit `active` / `retired` lifecycle state. The typed `LearningNoteService` owns prepare, publish, read/status, and retire operations; consumers use `LearningNoteProjection` instead of reconstructing `notes/**` paths.

A LearningNote is **precedent, not authority**. Its existence does not approve mutation, widen task scope, satisfy validation, apply a Proposal, or create/update a Skill or Constraint. `voku/agent-recall-compiler` may deterministically select current LearningNotes as bounded low-authority precedent, while reviewed active guidance remains stronger.

See [docs/learning-notes.md](learning-notes.md). Agentic authoring is provided by the package-owned [`agent-learning-note`](../resources/skills/agent-learning-note/SKILL.md) skill over the deterministic owner boundary.

## Proposals
A **Proposal** defines a potential durable mutation to the repository's guidelines or instructions (e.g., in `MEMORY.md` or dedicated agent skills). 
* Can represent actions like `ADD`, `DELETE`, `REPLACE`, `REJECT`, or `NO_DURABLE_LEARNING`.
* References one or more validated source findings that back it up.
* Contains metadata about target type, scope, proposed boundary, validation checklist, status, and approval.
* May carry the same `learning_decision`, `pattern_key`, and `validation_case` fields used by consolidation. `CREATE_SKILL` proposals additionally require an `overlap_check` proving existing skills were inspected and no overlapping skill owns more than 50% of the behavior.

## Constraint Specifications
A **ConstraintSpecification** is a typed, reviewable bridge from confirmed learning to executable validation. Constraint proposals describe the engine, rule identifier, scope, objective violation, allowed boundaries, false-positive risk, validation commands, local example rules, target rule path, and registration files. The package validates whether the learning is stable and precise enough for a later PHPStan, PHP-CS-Fixer, test, or CI generation step.

## Evidence
Findings must be backed by concrete, verifiable evidence. Supported types include:
* `file_reference`: References to specific files and line numbers.
* `commit`: Reference to a specific git commit.
* `test_result` / `phpstan_result`: Command execution command and summary.
* `review_comment`: Pull/merge request comments or reviews.
* `issue_reference`: Bounded issue or ticket tracker reference.
* `agent_history_reference`: Bounded reference to inspected local agent-history evidence discovered with ctx.
* Others (e.g., `schema_reference`, `runtime_observation`, `manual_verification`).

## Using ctx as historical evidence
`agent-learning` does not index agent history itself. If [ctx](https://github.com/ctxrs/ctx) is installed, use it before writing findings to discover relevant prior sessions, failed attempts, rejected approaches, and validation history.

ctx hits are evidence references, not durable memory. Record only bounded summaries and ctx IDs in findings. Durable learning still flows through validated findings, LearningNotes where appropriate, proposals, and reviewed decisions.

ctx helps find what happened before; agent-learning decides what deserves to survive.

See [docs/ctx-integration.md](ctx-integration.md) for the evidence schema and the local-history boundary. The related package skill is `agent-learning-ctx-evidence`; the ctx-side search skill is `ctx-agent-history-search`.

## Decision History
A persistent record of approved or rejected proposals stored in JSON Lines (`.jsonl`) format. 
* `decisions.jsonl` logs approved and applied mutations.
* `rejected-proposals.jsonl` logs rejected candidate proposals with detailed reasons.

## Dream maintenance cycle
`agent-learning dream` is a deterministic, read-mostly maintenance pass over immutable recall-selection and guidance-outcome histories. It validates the learning root, previews compact history projections, audits evidence coverage, evaluates promotion/staleness, and produces a byte-stable v1 review report (except explicitly volatile proposal creation timestamps).

The immutable `DreamRunResult` contains evaluated guidance, bounded evidence/outcome warnings, generated and suppressed decisions, metrics, and remaining uncertainty. Its stable keys include evidence, sources, scope, target tier, wording, and explicit lineage. Outcome completeness joins the selected `(compilation_id, guidance_id)` identities and is `null` when no guidance was selected; it never treats an empty history as 100% complete. The stale-candidate rate uses the reviewable decision population, and duplicate decisions measure producer overlap before deduplication.

The maintenance policies require bounded deterministic identity or explicit lineage:

* `REPLACEMENT_CANDIDATE` requires an approved/applied `REPLACE` successor for the same target, supported by exact old wording, explicit `supersedes_proposal_id`, harmful outcome plus `corrects_proposal_id`, newer validated `supersedes_findings`, or a strict scope narrowing.
* `CONFLICT` reports explicit `conflicts_with`, a later invalidated/superseded finding with `contradicts_proposal_id`, or exact normalized duplicate active wording with overlapping scope and source evidence across tiers. Different prose alone is never guessed to be contradictory.

A retired LearningNote is not offered again. Its Findings stay valid, but Dream suggests their pattern only when a confirmed Finding with the same `pattern_key` was recorded after the retirement, or when another active note owns the pattern. For active notes, the warning `learning_note_usefulness_review` names recorded reasons to check whether the note is still needed: its evidence changed, is missing or cannot be read, other guidance was applied for the same Finding, or the note is older than the review horizon.

The command never approves, applies, retires, deletes, archives, or rewrites guidance. `--write-candidates` writes review records only; conflict records use `NO_DURABLE_LEARNING`, so a reviewer can acknowledge or reject the report without an executable mutation. Existing candidate, rejected, and acknowledged records suppress a decision about the same guidance until it cites a Finding that the rejected or acknowledged record does not have.

Review a stale/replacement/conflict result by preserving the decision record first, then explicitly acknowledge/reject it or create/approve/apply a separately reviewed `REPLACE`/`DELETE` proposal. Retire previously applied guidance only with `proposal-retire` and an explicit reason; the proposal remains auditable in `proposals/retired/` and immutable history, but is excluded from active recall. Archive or supersede a finding through its lifecycle transition with a recorded reason; a replacement must retain validated source-finding lineage.

An applied `memory`/`skill` proposal proves it landed by pinning the whole target file in `applied_validation.target_content_hash`. A shared home such as `MEMORY.md` carries many rows, so an edit to any other row - a repository layout move repairing an evidence path, for example - makes every proof on that file report drift it did not cause. Repair them with `proposal-reanchor`, which takes the target, not one proposal, because the drift belongs to the file:

```bash
vendor/bin/agent-learning proposal-reanchor MEMORY.md \
  --by maintainer \
  --reason 'Repaired an unrelated MEMORY.md evidence path after a repository layout move.'
```

Every applied `memory`/`skill` proof on that target is re-pinned in one transaction, and only while each proposal's own guidance wording is still present - the same assertion the validator makes - so a target that lost a rule is refused and rolled back rather than re-pinned. Proofs are matched by the file they resolve to rather than by how they spell it, so `MEMORY.md` and `./MEMORY.md` are one target and no subset is left stale. Approval, application and validation evidence stay untouched; the repair adds the new hash, an explicit actor and an explicit reason, and one record per proposal in `history/reanchored-proposals.jsonl`.

Every transition - `approve`, `reject`, `retire`, `acknowledge`, `apply` and `reanchor` - allocates its history id and writes under one root-scoped exclusive lock held at `history/.transition.lock`, because each allocates that id by scanning the log it is about to append to. Concurrent runs would otherwise agree on the same sequence number and write duplicate ids into immutable history.

Re-anchoring is a proof repair, not a decision. It never makes a target that lost the rule look applied, and it is not a substitute for `proposal-retire` when the guidance itself should leave the active pool.

When one proof on a shared target drifted semantically - its reviewed wording was later refined - while the others only went stale, neither `proposal-retire` nor a plain `proposal-reanchor` can commit: each transition validates the whole root, so the drifted proof and the stale ones block each other. Name the drifted proof and the reviewed proposal that replaces it:

```bash
vendor/bin/agent-learning proposal-reanchor MEMORY.md \
  --supersede proposal.2026-06-08.001=proposal.2026-06-09.001 \
  --by maintainer \
  --reason 'The first row was refined; its REPLACE proposal is under review.'
```

The superseded proof is retired in the same transaction (with `superseded_by`, an explicit actor and reason, and a `history/retired-proposals.jsonl` record) instead of being re-pinned; every other proof on the target is re-pinned under the usual wording assertion, and the root is validated once. The replacement must exist, must not be retired or rejected, and must name the same `target`. It is not approved or applied by this command.

```bash
vendor/bin/agent-learning dream \
  --root infra/doc/agent-learning \
  --report .agent-loop/dream/latest.json \
  --dry-run
```

Use `--format=json` for CI. The report has no generated timestamp, so equivalent immutable inputs yield byte-stable output. It reports outcome completeness, active guidance by tier, candidate queue age, suppressed decisions, outcome signals, and median finding-to-human-decision time. `--project-root` is optional because the learning-root configuration and default layout determine it.

## Guidance consistency audit

To find places where written guidance disagrees with the repository or repeats itself, list the machine-checkable facts and review them as one table:

```bash
vendor/bin/agent-learning guidance-consistency --source AGENTS.md --source 'infra/doc/agents/skills/*/SKILL.md' --format markdown
```

Rows are candidates (a missing path, duplicated wording), never verdicts; contradictions between differently worded statements still need a human or model reading.

## Compact history projections

Raw findings, proposals, and event histories remain the audit source. Create compact, reproducible working views only with an explicit write command:

```bash
vendor/bin/agent-learning history-rebuild --root infra/doc/agent-learning
vendor/bin/agent-learning history-status --root infra/doc/agent-learning
```

`history-rebuild` writes `history/active-guidance.snapshot.json`, `history/chronicle.jsonl`, and `history/projection-manifest.json`. The snapshot contains only approved/applied guidance; the chronicle records bounded lifecycle summaries for retired, rejected, acknowledged, superseded, archived, invalidated, and consolidated material. Both retain source IDs and content digests. The manifest hashes every raw input, so `history-status` fails clearly after source or projection corruption; rebuild to recover from any complete immutable source history. Dream reports expose source files/bytes, projection size, compression ratio, and an opt-in rebuild measurement via `--include-runtime`.

## Guidance usage evaluation

`guidance-evaluate` consumes immutable event histories produced by `voku/agent-recall-compiler`, rebuilds deterministic usage summaries, and prints conservative decisions for finding-to-memory, memory-to-skill, skill-to-constraint, and stale/replacement review paths.

It does not edit `MEMORY.md`, skills, active constraints, PHPStan configuration, or CI. With `--write-candidates`, it may write only reviewable proposal files under `proposals/candidate/`; no proposal is approved, applied, or activated automatically.

Schema details, policy gates, and duplicate behavior are documented in [`docs/guidance-evaluation.md`](guidance-evaluation.md). A complete findings-to-memory-to-skill-promotion fixture is available under [`examples/guidance-evaluation`](../examples/guidance-evaluation).

## What this package does not own

| Not owned here | Owner |
| --- | --- |
| Workflow approval, lifecycle transitions, execution authority | [`voku/agent-loop`](https://github.com/voku/agent-loop) |
| Session working memory | [`voku/agent-session`](https://github.com/voku/agent-session) |
| Recall context selection and prompt rendering | [`voku/agent-recall-compiler`](https://github.com/voku/agent-recall-compiler) |
| Automatic mutation of project policy | Nobody: durable changes need a reviewed Proposal and a recorded human decision |

A Learning record never claims workflow authority, implementation completion, current test truth, or review acknowledgement just because it references those artifacts as evidence.
