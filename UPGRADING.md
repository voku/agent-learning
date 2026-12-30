# Upgrading

## Session summaries leave the outcome history

Earlier versions wrote a session summary (`outcome.*`) into `history/outcomes.jsonl`. It names no Recall compilation, so no statistic or promotion decision could use it. It is no longer read: every command that loads the history stops with an error that names the migration.

```bash
vendor/bin/agent-learning migrate --check   # says what would change
vendor/bin/agent-learning migrate
```

In an Agent Loop project, `vendor/bin/agent-loop setup migrate` does it together with everything else that needs migrating. The lines move unchanged to `history/outcome-summaries.jsonl`, which nothing reads, so the evidence is kept. The output names guidance that a summary called harmful: Recall derived a warning from that, which it no longer shows, so review that guidance now. A history that you keep in another file (`guidance-evaluate --outcome-history PATH`) needs `agent-learning migrate --outcome-history PATH`. Run `history-rebuild` afterwards if you use the history projections, and commit the result.

PHP API: `OutcomeRepository::loadAll()` takes only the root, and `GuidanceOutcomeEventRepository::countLegacyRecords()` is gone.

## Selection history lines may hold a whole compilation (0.27.0)

A line of `history/recall-selections.jsonl` may now be a schema `2.0` `recall-compilation` record that stands for every selection event of one Recall compilation. `RecallSelectionEventRepository::load()` expands it, so code that loads events through it needs no change.

Code that reads the file line by line must expand such a line before use:

```php
- $event = (new RecallSelectionEventParser())->parse($record, $file, $line);
+ $events = (new RecallSelectionEventParser())->parseLine($record, $file, $line);
```

`parse()` still takes one schema `1.0` event and rejects a compilation record. Nothing is rewritten on upgrade: only `history-compact` writes compilation records, and only when you run it. Releases of `voku/agent-recall-compiler` that require `voku/agent-learning ^0.26` cannot be installed with 0.27.0, so the Recall writer in the same project always understands the compact lines.

## Packaged skills move to `resources/skills/`

Skills shipped by this package have moved from the repository root `skills/` to `resources/skills/`:

```text
skills/ -> resources/skills/
```

Runtime code can use `PackageResources::skillsRoot()` or `PackageResources::SKILLS` rather than hardcoding the path.

## Record IDs are allocated, not guessed

`ProposalIdGenerator` is replaced by `RecordIdGenerator`. If you constructed it
directly, swap the class and pass the record kind:

```php
- (new ProposalIdGenerator())->generate($root);
+ (new RecordIdGenerator())->generate('proposal');
```

Allocated IDs now end in a random suffix instead of a per-day sequence. Nothing
needs migrating: validation still accepts every existing `NNN` ID, and the date
prefix is unchanged.

For findings, stop hand-picking the next number and ask for one:

```bash
vendor/bin/agent-learning finding-id
# finding.2026-08-14.a3f2c1
```

This matters when more than one agent or branch writes findings: the old scheme
could only see the local directory, so two branches reliably allocated the same
ID and the duplicate surfaced at the merge.

## Default learning root moves below `.agent-loop/`

This is a breaking default-path change.

The canonical repository-local learning root is now:

```text
.agent-loop/learning/
```

Older installations commonly used:

```text
infra/doc/agent-learning/
.agent-learning/
docs/agent-learning/
agent-learning/
```

Those historical locations are no longer auto-discovered. If a repository still
needs one temporarily, select it explicitly with `--root`; otherwise migrate the
state once. There is deliberately no compatibility fallback or second source of
truth.

For the common agent-loop layout, migrate once:

```text
infra/doc/agent-learning/ -> .agent-loop/learning/
```

Then run `agent-learning validate` against the new root. There is no automatic
copy, symlink, merge, or dual-write. Explicit `--root` and configured project
paths remain authoritative.
