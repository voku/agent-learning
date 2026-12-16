# LearningNotes

`LearningNote` is the durable solved-case / precedent product for findings classified as `ADD_LEARNING_NOTE`.

It preserves useful context around a verified case without claiming that the case is already a generally applicable instruction, Skill, ADR, Memory rule, or executable Constraint.

## Authority boundary

A LearningNote is durable Learning-owned knowledge, but it is **not active guidance by existence alone**.

The intended flow is:

```text
validated Finding(s)
  -> ADD_LEARNING_NOTE classification
  -> LearningNote
  -> later task may consume it as precedent

repeated/generalized evidence
  -> existing Proposal review flow
  -> Memory / Skill / Constraint when explicitly approved
```

Creating, updating, reading, checking, or retiring a LearningNote never approves or applies a Proposal.

## Typed owner API

Use `LearningNoteService` instead of parsing or writing `notes/**` directly.

The supported owner operations are:

- `prepare()` — validate source Findings and produce a bounded authoring package;
- `publish()` — validate lineage/redaction/pattern ownership and atomically publish or update one active note;
- `activeProjections()` — return compact typed read projections for sibling consumers;
- `evidenceState()` — distinguish current evidence, changed evidence, missing sources, and notes without hashable repository evidence;
- `reviewEvidence()` — return exact recorded/current repository-evidence hashes for a drifted active note without mutating it;
- `reanchorEvidence()` — replace one explicit repository-evidence path only after an in-root target proves byte-identical to the recorded SHA-256;
- `dropEvidence()` — remove one explicit repository-evidence source from an active note; the last source cannot be removed;
- `retire()` — explicitly retire a note while preserving lineage and reason.

One active `LearningNote` owns one stable `pattern_key`. Later validated Findings with the same pattern update that note and accumulate source lineage, scope, tags, and repository evidence rather than creating competing active precedents.

## Standalone CLI

The package exposes a thin operator/script projection over the same owner service:

```bash
vendor/bin/agent-learning-note prepare \
  --root .agent-loop/learning \
  --finding finding.2026-08-31.001

vendor/bin/agent-learning-note publish \
  --root .agent-loop/learning \
  --input learning-note-candidate.json

vendor/bin/agent-learning-note status \
  --root .agent-loop/learning

vendor/bin/agent-learning-note review \
  --root .agent-loop/learning \
  learning-note.2026-08-31.abcdef

vendor/bin/agent-learning-note retire \
  --root .agent-loop/learning \
  learning-note.2026-08-31.abcdef \
  --reason "Superseded by narrower evidence."
```

`publish` accepts an authoring candidate, not the private persisted storage schema. Callers provide source Finding IDs, optional source Proposal IDs, tags, repository evidence, and structured solved-case content; Learning derives the stable pattern, validation case, lifecycle fields, timestamps, and durable storage representation.

## Repository evidence and drift

Repository evidence is project-relative and SHA-256 bound. Absolute paths and `..` traversal are rejected. When a referenced source changes, the note remains durable historical precedent but is reported as `review_needed`; drift alone never silently rewrites or retires the note.

Use `agent-learning-note review` (or `LearningNoteService::reviewEvidence()`) to inspect each evidence source's recorded hash, current hash when present, and current/review-needed/source-missing state. The review is read-only. A changed hash still requires semantic inspection before the existing explicit `publish` or `retire` path is used; byte drift is never automatic permission to re-anchor. An agent may re-ground a drifted note without a named human confirming only when the lesson stays unchanged and exact `path:line` evidence shows the cited claim still holds, through a normal reviewable change; if the claim no longer holds or the lesson would need rewording, a new Finding or retirement stays with a human.

When an inspected source was moved without changing a byte, the narrow explicit re-anchor operation can replace one recorded path. It verifies that the target is an in-root regular file whose SHA-256 is **exactly** the recorded digest; a missing target, changed content, path traversal, symlink escape, duplicate evidence source, or same-path request fails without writing the note:

```bash
vendor/bin/agent-learning-note reanchor \
  --root .agent-loop/learning \
  learning-note.2026-08-31.abcdef \
  --from shell/modules/context.sh \
  --to .redpill/modules/context.sh
```

This only repairs physical provenance. It does not establish semantic equivalence for changed bytes, approve guidance, or retire a note.

`publish` merges repository evidence into an existing note and never removes a recorded source. A note should record only sources that prove its lesson, such as the test or code that enforces it, and never a file its guidance tells an agent to edit: such a file changes on every correct application and keeps the note `review_needed` (#246). To take one recorded source out of an active note, name it explicitly:

```bash
vendor/bin/agent-learning-note drop-evidence \
  --root .agent-loop/learning \
  learning-note.2026-08-31.abcdef \
  --source-ref docs/architecture/supported-release-set.md
```

It fails without writing when the source is not recorded on the active note or is its last recorded source (publish a revised note or retire it instead). It removes provenance only: it does not re-check the remaining sources, change the note's content, or approve the lesson. Do not use it to silence drift in a source that proves the lesson.

Configured durable state with an unsupported LearningNote schema fails explicitly. Derived consumers may rebuild their own context, but they must not reinterpret Learning-private storage.

## Content shape

A note supports structured case fields rather than forcing every learning into a bug template:

- title;
- context;
- guidance;
- why it works;
- when to apply;
- when not to apply;
- verification;
- optional symptoms;
- optional failed approaches;
- optional root cause;
- optional examples.

Bug-shaped learnings may use symptoms/root cause. Architecture, convention, tooling, and workflow precedents may omit them.
