# Guidance Usage Evaluation

`guidance-evaluate` consumes immutable event histories from `voku/agent-recall-compiler` and rebuilds usage summaries deterministically.
It never edits `MEMORY.md`, skills, active constraints, PHPStan configuration, or CI.
With `--write-candidates`, it may write only reviewable proposal files under `proposals/candidate/`.

```bash
vendor/bin/agent-learning guidance-evaluate \
  --root infra/doc/agent-learning \
  --selection-history history/recall-selections.jsonl \
  --outcome-history history/outcomes.jsonl
```

The evaluator rejects unknown schema versions, malformed timestamps, duplicate event IDs, duplicate `compilation_id + guidance_id` pairs, unknown guidance types, unknown outcome values, empty task IDs, and outcome events without a corresponding selection event.
All records pass through `RedactionGuard`.

Projection is rebuilt from JSONL every run and does not persist counters.
It separates eligibility, selection, application, explicit feedback, distinct tasks, evidence event IDs, and last relevant timestamps.
Selection means the guidance was selected into a closed session; it does not prove model attention, application, or usefulness.

## Compact selection history

`history/recall-selections.jsonl` holds one line per selection event (schema `1.0`). Since 0.27.0 a line may instead hold one whole Recall compilation (schema `2.0`, `record_type: recall-compilation`). The compilation stores once what its events share, its selected guidance in full, and the excluded guidance grouped by exclusion reason and guidance type:

```json
{
  "schema_version": "2.0",
  "record_type": "recall-compilation",
  "compilation_id": "compilation.2026-06-01.ab12",
  "task_id": "GH-42",
  "recorded_at": "2026-06-01T10:00:00+00:00",
  "task_files": ["src/Auth/Login.php"],
  "selections": [
    {
      "id": "recall-selection.2026-06-01.001",
      "guidance_id": "proposal.2026-05-20.003",
      "guidance_type": "memory",
      "eligible": true,
      "selected": true,
      "selection_reason": "scope_match",
      "exclusion_reason": null
    }
  ],
  "excluded": {
    "no_scope_overlap": {
      "memory": {"proposal.2026-05-21.001": "recall-selection.2026-06-01.002"},
      "skill": {"proposal.2026-05-22.004": "recall-selection.2026-06-01.003"}
    }
  }
}
```

- An excluded entry maps a guidance ID to its event ID. It stands for an event that was not eligible, not selected, had no selection reason and shares the compilation's `task_files` and `recorded_at`. Any other event is a `selections` entry; an entry may override `task_files` and `recorded_at` and carry `outcome_withheld_reason`.
- How many entries were excluded, and for which reason, follows from the lists; no count is stored.
- Event IDs stay, also for excluded guidance: usage summaries list them as evidence, and proposals and their `decision_key` cite them.
- Readers expand a compilation into the schema `1.0` events it stands for, so both shapes may stand in one file and every consumer sees the same events. Duplicate event IDs and duplicate `compilation_id + guidance_id` pairs are rejected across both shapes. An unknown field fails closed.

`history-compact` rewrites existing per-event lines into compilation records:

```bash
vendor/bin/agent-learning history-compact --root infra/doc/agent-learning --dry-run
vendor/bin/agent-learning history-compact --root infra/doc/agent-learning
```

- `--dry-run` prints the lines, bytes and events before and after, and the saving, and writes nothing.
- It replaces a compilation's lines only when the record is shorter. Every other line stays byte for byte, and an already compact file is left as it is, so a second run changes nothing.
- It moves only events dated before yesterday (UTC). A Recall writer that still numbers today's events by scanning per-event lines never reuses an ID.
- It writes the new file to a temporary file and checks it before anything is replaced: every event, field for field, and the guidance usage projection over the selection and outcome histories must stay identical. Then it replaces the file atomically. On any difference, nothing is written.
- It takes the event history lock (`history/.event-history.lock`) that the Recall writer takes, and refuses while another process holds it.
- It never runs on its own, and it keeps no backup: the history's content does not change, only how it is stored.
- The compact projections hash their source files, so `history-status` reports them stale after a compaction until `history-rebuild` runs.

## Decision-time attribution

A `guidance-outcome` event may carry an optional `attribution` object:

```json
"attribution": {
  "seen_before_decision": true,
  "also_prescribed_by": ["skill"]
}
```

- `seen_before_decision`: the session read the selected guidance before making the decision it credits.
- `also_prescribed_by`: every other source that already prescribed that decision. Allowed values are `task_prompt`, `contract`, `skill`, `template`, `constraint`, and `repository_docs`; an empty list states that no other source did.

A plain `helpful` judgement cannot distinguish "this changed my choice" from "this matches what I did anyway". Real history showed both confounds: guidance first read after the credited fix, and decisions already prescribed by an always-loaded skill, template, or Constraint.

`GuidanceUsageSummary::$attributableHelpfulEventIds` lists the `helpful` events whose attribution is unconfounded (read first, prescribed nowhere else). That list is the candidate set for a causal behavioral-value audit, not proof: the attribution is still a self-report and must be checked against the session evidence before any value is claimed. Records without `attribution` remain valid and are counted as before, but never enter that set. Malformed attribution fails closed.

Decisions are `NO_ACTION`, `PROMOTION_CANDIDATE`, `STALE_CANDIDATE`, `REPLACEMENT_CANDIDATE`, or `CONFLICT`.
Each decision carries guidance ID, source tier, target tier when applicable, evidence event IDs, independent task IDs, reason, uncertainty, proposed scope, validation requirements, and source findings when available.

Promotion policies are separate and conservative:

- Finding to memory requires at least two validated findings across two task IDs, explicit scope, and no automatic mutation.
- Memory to skill requires at least three selected closed sessions, two helpful sessions, zero harmful outcomes, two independent task IDs, a recurring procedure, and validated source findings.
- Skill to constraint requires repeated selected/applied/helpful use, zero harmful outcomes, objective detectability, low or justified false-positive risk, validation commands, local examples or fixtures, repetitive manual-review cost, and a reviewable `constraint_candidate` specification.

Memory and skill inactivity can only create reviewable stale candidates.
Hard constraints never become stale from inactivity; concrete negative evidence such as harmful or false-positive feedback is required for review.

`--write-candidates` writes candidate proposals only.
It does not approve, apply, activate, delete, or edit target guidance.
Candidate proposals retain event provenance under `evolution_decision`.
Repeated runs are idempotent for the same decision key.
