# Documentation index

The top-level [README](../README.md) is the quickstart. These pages hold the reference material.

## Start here

- [Concepts](concepts.md) — Findings, LearningNotes, Proposals, constraint specifications, evidence, decision history, Dream maintenance, consistency audit, history projections, usage evaluation, and what this package does not own.
- [CLI reference](cli.md) — review queues, maintenance, consolidation, constraints, usage evaluation, and LearningNote commands, plus `--root` discovery.
- [Record formats and validation](record-formats.md) — Finding/Proposal validation rules, applied and active constraint manifests, `config.json`, redaction, and example JSON records.

## Durable guidance and precedent

- [LearningNotes](learning-notes.md) — the durable solved-case precedent product.
- [LearningNote authoring dogfood](learning-note-authoring-dogfood.md) — authoring against real historical learnings.
- [Guidance usage evaluation](guidance-evaluation.md) — schema, policy gates and duplicate behavior of `guidance-evaluate`.
- [Applied Memory/Skill guidance must exist in the repository](applied-guidance-proof.md) — why `APPLIED` is stronger than `APPROVED`.
- [Read-only applied-guidance maintenance evidence](applied-guidance-maintenance.md) — comparing two owner-validated Learning snapshots.
- [ctx integration](ctx-integration.md) — local agent history as bounded evidence.

## Integration

- [PHP embedding](php-embedding.md) — typed owner APIs for lifecycle hosts.
- [API reference](api-reference.md) — shipped skills, `PackageResources`, and the core classes.

## Working on this package

- [Development](development.md) — where to work in this repository and the supported checks.
- [Hard constraint precedents and examples](../examples/constraints/README.md) and the [guidance evaluation fixture](../examples/guidance-evaluation/README.md).
- [CHANGELOG](../CHANGELOG.md) and [UPGRADING](../UPGRADING.md).
