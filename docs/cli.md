# CLI reference

`agent-learning` ships two CLIs: `vendor/bin/agent-learning` (Findings, Proposals, constraints, maintenance) and `vendor/bin/agent-learning-note` (LearningNote authoring). Run `vendor/bin/agent-learning help` for every command and option. This page holds the command overview that used to live in the top-level README; concepts behind the commands are in [Concepts](concepts.md).

Examples below pass an explicit `--root`; omit it to use the discovered root. `--root` may name the learning root itself, or a project directory whose `.agent-loop/init.json` sets `paths.learning_root` or that contains `.agent-loop/learning`. Without `--root`, the CLI looks for the same two locations from the current directory upward.

Review queues and maintenance:

```bash
# Validate findings, proposals, and decision history
vendor/bin/agent-learning validate --root=infra/doc/agent-learning

# List every Finding, Proposal and LearningNote with what it waits for (--format json for a user interface)
vendor/bin/agent-learning overview --root=infra/doc/agent-learning

# Show one record in full: links, review facts, possible decisions and its revision
vendor/bin/agent-learning show finding.2026-06-08.001 --root=infra/doc/agent-learning

# Decide about exactly the record that was shown; a changed record is refused
vendor/bin/agent-learning proposal-reject proposal.2026-06-08.001 --by=NAME --reason=TEXT --revision=SHA256 --root=infra/doc/agent-learning

# List candidate/approved proposals with deterministic review facts (read-only, never recommends)
vendor/bin/agent-learning proposal-queue --root=infra/doc/agent-learning --probe=MEMORY.md

# List backlog findings with deterministic review facts (read-only, never recommends)
vendor/bin/agent-learning finding-queue --root=infra/doc/agent-learning --probe=MEMORY.md

# Consolidate validated findings whose proposals are all decided (preview first)
vendor/bin/agent-learning finding-reconcile --root=infra/doc/agent-learning --dry-run

# Check validated findings backlog waiting for consolidation (exits non-zero while any remain)
vendor/bin/agent-learning backlog --root=infra/doc/agent-learning

# Run the deterministic maintenance audit (Dream report)
vendor/bin/agent-learning dream --root=infra/doc/agent-learning --report=.agent-loop/dream/latest.json --dry-run

# Rebuild compact history projections (active-guidance and chronicle)
vendor/bin/agent-learning history-rebuild --root=infra/doc/agent-learning
vendor/bin/agent-learning history-status --root=infra/doc/agent-learning

# Store the selection history as one record per Recall compilation (preview the saving first)
vendor/bin/agent-learning history-compact --root=infra/doc/agent-learning --dry-run

# After an update: does this root hold records of an earlier version? (--check changes nothing and exits 1 if so)
vendor/bin/agent-learning migrate --root=infra/doc/agent-learning --check
vendor/bin/agent-learning migrate --root=infra/doc/agent-learning
```

`history-compact` keeps every selection event and its ID; see [Compact selection history](guidance-evaluation.md#compact-selection-history).

Consolidation, constraints and usage evaluation:

```bash
vendor/bin/agent-learning prepare --root infra/doc/agent-learning --task PROJECT-1234 --task GH-158
vendor/bin/agent-learning prepare --root infra/doc/agent-learning --finding finding.2026-06-08.001 --scope src/Auth --since 2026-06-01
vendor/bin/agent-learning proposal-validate --root infra/doc/agent-learning --proposal proposal.2026-06-08.001.json
vendor/bin/agent-learning constraint-export --root infra/doc/agent-learning --proposal proposal.2026-06-08.001.json
vendor/bin/agent-learning constraint-activate --root infra/doc/agent-learning --proposal proposal.2026-06-08.001.json
vendor/bin/agent-learning constraint-loop --root infra/doc/agent-learning proposal.2026-06-08.001 --by lars --commit working-tree --validation infra/doc/agent-learning/validation-results/proposal.2026-06-08.001.json --approve-candidate
vendor/bin/agent-learning guidance-evaluate --root infra/doc/agent-learning --selection-history history/recall-selections.jsonl --outcome-history history/outcomes.jsonl
```

LearningNotes:

```bash
vendor/bin/agent-learning-note prepare --root infra/doc/agent-learning --finding finding.2026-06-08.001 --project-root .
vendor/bin/agent-learning-note publish --root infra/doc/agent-learning --input learning-note-candidate.json --project-root .
vendor/bin/agent-learning-note status --root infra/doc/agent-learning --project-root .
vendor/bin/agent-learning-note retire --root infra/doc/agent-learning learning-note.tests.add-before-change --reason "AddBeforeChangeTest fails when the old order is put back."
```

`agent-learning-note prepare` emits only owner-validated authoring inputs. `publish` revalidates source Finding lineage, redaction, duplicate pattern ownership, schema, and repository evidence before atomically writing a durable note. `status` exposes typed currentness without making callers parse private storage.

`prepare` prints the selected finding IDs before writing the prompt. Empty selections fail unless `--allow-empty` is passed. If `templates/consolidation-prompt.md` exists under the learning root, its content is appended to the generated consolidation input as a project-specific prompt addendum.

Zero-byte `.json` files are treated as extraction placeholders and skipped. Non-empty finding, proposal, and history records are validated strictly.
