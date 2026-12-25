# Agent Learning (`voku/agent-learning`)

[![Build Status](https://github.com/voku/agent-learning/actions/workflows/ci.yml/badge.svg)](https://github.com/voku/agent-learning/actions)
[![Latest Stable Version](https://poser.pugx.org/voku/agent-learning/v/stable)](https://packagist.org/packages/voku/agent-learning)
[![Total Downloads](https://poser.pugx.org/voku/agent-learning/downloads)](https://packagist.org/packages/voku/agent-learning)
[![Monthly Downloads](https://poser.pugx.org/voku/agent-learning/d/monthly)](https://packagist.org/packages/voku/agent-learning)
[![License](https://poser.pugx.org/voku/agent-learning/license)](https://packagist.org/packages/voku/agent-learning)
[![PHP Version Require](https://poser.pugx.org/voku/agent-learning/require/php)](https://packagist.org/packages/voku/agent-learning)
[![GitHub Stars](https://img.shields.io/github/stars/voku/agent-learning?style=flat-square)](https://github.com/voku/agent-learning/stargazers)
[![GitHub Forks](https://img.shields.io/github/forks/voku/agent-learning?style=flat-square)](https://github.com/voku/agent-learning/network/members)

**Your agent "learned" something last session, and now it sits in the prompt forever, unchecked. `agent-learning` makes every lesson earn its place: observation → validated Finding → human-approved Proposal → durable guidance.**

You get:

- **Confidence is never validation.** A Finding keeps observation, hypothesis and validated conclusion separate, and `validate` rejects records that blur them (identical hypothesis and observation, a `validated` status without a conclusion).
- **Nothing becomes durable guidance without a human.** Changes to `MEMORY.md`, skills or hard constraints need an approved Proposal and leave an append-only decision history; maintenance commands such as `dream` and `guidance-evaluate` only write candidates and never approve, apply, retire or rewrite guidance.
- **Deterministic and local.** Records are plain JSON/JSONL files in your repository; the `dream` report is byte-stable for equivalent inputs, and `backlog` exits non-zero while validated Findings wait for consolidation.

> Part of [Agent Loop](https://github.com/voku/agent-loop) — a deterministic, local-first workflow for coding agents: approved Contracts, explicit next actions, evidence before "done". This package owns durable Learning: Findings, LearningNotes, Proposals and human-decided guidance.

## Quickstart

Requires PHP `^8.3`; the only runtime package dependency is [`voku/agent-graph`](https://github.com/voku/agent-graph), used for the Learning lineage index.

```bash
composer require voku/agent-learning
```

Capture an observation, have a reviewer validate it, and build the consolidation input for an LLM or human reviewer. Without `--root`, the CLI discovers `.agent-loop/learning` from the current directory.

```bash
mkdir -p .agent-loop/learning/findings

# 1. Capture an unverified report as a candidate Finding
vendor/bin/agent-learning finding-capture \
  --id finding.2026-11-29.001 \
  --task DEMO-1 --by dev \
  --observation "CI failed because composer.lock was out of date." \
  --hypothesis "Running composer validate --strict before pushing catches a stale lock file." \
  --evidence "CI log of the failed run"

# 2. A reviewer validates it with an explicit conclusion
vendor/bin/agent-learning finding-transition finding.2026-11-29.001 validated \
  --by reviewer \
  --conclusion "composer validate --strict reports the stale lock file locally."

# 3. Check the root and see what still needs handling
vendor/bin/agent-learning validate
vendor/bin/agent-learning finding-queue

# 4. Build consolidation input (classification + Proposal) for the validated finding
vendor/bin/agent-learning prepare --task DEMO-1 --output consolidation-prompt.md
```

Output of steps 3 and 4 (paths shortened):

```text
Validated agent learning root: /path/to/project/.agent-loop/learning
Findings: 1
Proposals: 0
Recall selections: 0
Guidance outcomes: 0
Active constraints: 0
Findings needing handling: 1

finding.2026-11-29.001 [task DEMO-1] (0d old)
  conclusion: composer validate --strict reports the stale lock file locally.
  allowed: consolidated, superseded, archived
  signals: no_proposal
Selected findings: 1
- finding.2026-11-29.001 (DEMO-1)
Wrote consolidation input: consolidation-prompt.md
```


`finding-capture` and `finding-transition` print the record as JSON, including its `available_actions`. Nothing in this flow approves guidance: the consolidation result is imported with `proposal-import` (add `--probe MEMORY.md` to refuse an ADD that restates existing guidance) as a *candidate* Proposal and still needs `proposal-approve` / `proposal-reject` by a human.

Learning root somewhere else? Pass `--root` with the learning root itself (the directory holding `findings/`, `proposals/` and so on) or a project directory it can be resolved from; the [CLI reference](docs/cli.md) lists the discovery rules and every command, and `vendor/bin/agent-learning help` prints all options.

## How it works

```text
agent / human observation
   ↓ finding-capture              candidate Finding (unverified; confidence is not validation)
   ↓ finding-transition validated reviewer adds an explicit validated conclusion
   ↓ prepare → proposal-import    candidate Proposal (one bounded change, source Findings attached)
   ↓ proposal-approve / -reject   human decision, appended to history/
durable guidance (MEMORY.md, skill, hard constraint) or a LearningNote precedent
```

[`voku/agent-recall-compiler`](https://github.com/voku/agent-recall-compiler) reads approved guidance and LearningNotes as task context, and open validated Findings in a version that supports them; workflow hosts such as [`voku/agent-loop`](https://github.com/voku/agent-loop) decide when a Learning transition is requested. Details: [Concepts](docs/concepts.md).

## Documentation

| I want to… | Read |
| --- | --- |
| Understand Findings, LearningNotes, Proposals, evidence and decision history | [Concepts](docs/concepts.md) |
| Look up every `agent-learning` / `agent-learning-note` command | [CLI reference](docs/cli.md) |
| Know exactly what `validate` checks and see example JSON records | [Record formats and validation](docs/record-formats.md) |
| Run `dream`, re-anchor applied proofs or rebuild history projections | [Concepts: Dream maintenance cycle](docs/concepts.md#dream-maintenance-cycle) |
| Record and author reusable solved-case precedent | [LearningNotes](docs/learning-notes.md) · [authoring dogfood](docs/learning-note-authoring-dogfood.md) |
| Turn usage history into promotion or retirement candidates | [Guidance usage evaluation](docs/guidance-evaluation.md) · [fixture](examples/guidance-evaluation/README.md) |
| Prove applied guidance really exists in the repository | [Applied guidance proof](docs/applied-guidance-proof.md) · [maintenance evidence](docs/applied-guidance-maintenance.md) |
| Promote a validated Finding into a PHPStan/CS-Fixer/test/CI constraint | [Record formats: constraints](docs/record-formats.md#active-constraint-manifests) · [constraint examples](examples/constraints/README.md) |
| Use local agent history (ctx) as evidence | [ctx integration](docs/ctx-integration.md) |
| Embed it from PHP or find the shipped skills (`PackageResources::skillsRoot()`) | [PHP embedding](docs/php-embedding.md) · [API reference](docs/api-reference.md) |
| Give my agent a ready-made workflow skill (6 shipped) | [Shipped skills](docs/api-reference.md#shipped-skills-and-packageresources) · [`agent-learning-consumer`](resources/skills/agent-learning-consumer/SKILL.md) |
| Browse all docs | [Documentation index](docs/README.md) |
| See what changed or upgrade | [CHANGELOG](CHANGELOG.md) · [UPGRADING](UPGRADING.md) |

## Part of the Agent Loop toolchain

Each package owns one concern and can be used on its own. [`voku/agent-loop`](https://github.com/voku/agent-loop) composes them into one governed workflow.

| Package | Owns |
| --- | --- |
| [agent-loop](https://github.com/voku/agent-loop) | Task Contracts, lifecycle, next actions, validation and review gates |
| [agent-kanban](https://github.com/voku/agent-kanban) | Git-native Markdown board and card semantics |
| [agent-session](https://github.com/voku/agent-session) | Per-task working memory, decisions and checkpoints |
| [agent-map](https://github.com/voku/agent-map) | Read-only repository symbol maps and typed edit plans |
| [agent-edit](https://github.com/voku/agent-edit) | Transactional, verified application of edit plans |
| [agent-graph](https://github.com/voku/agent-graph) | Deterministic SQLite graph index and runtime |
| [agent-recall-compiler](https://github.com/voku/agent-recall-compiler) | Bounded task context (Recall) and prompt recipes |
| **[agent-learning](https://github.com/voku/agent-learning)** | Reviewable findings, proposals and durable guidance |
| [agent-skills](https://github.com/voku/agent-skills) | Portable engineering skills for coding agents |
| [agent-ui](https://github.com/voku/agent-ui) | Local server-rendered control plane for humans |
| [agent-decision](https://github.com/voku/agent-decision) | Experimental bounded, advisory-only decision helper |
| [agent-dotfiles](https://github.com/voku/agent-dotfiles) | Shell dotfiles for non-interactive agent shells |

## Development

```bash
composer ci
```

The full gate runs strict Composer validation, PHPUnit and PHPStan. Where to change what and the focused commands are in [docs/development.md](docs/development.md); contribution rules are in [CONTRIBUTING.md](CONTRIBUTING.md), and maintainers follow the [`agent-learning-maintainer`](resources/skills/agent-learning-maintainer/SKILL.md) skill.

## License

MIT. See [LICENSE](LICENSE).
