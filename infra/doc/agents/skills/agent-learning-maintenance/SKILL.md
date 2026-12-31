---
name: agent-learning-maintenance
description: Capture, validate, and transition package-specific findings and proposals for voku/agent-learning.
metadata:
  author: Lars Moelleken <lars@moelleken.org>
---

# Agent Learning Maintenance Skill

Use this skill to govern the learning lifecycle within the `voku/agent-learning` repository itself.

## Workflow

### 1. Capture Bounded Findings
When a bug, regression or validation gap is resolved in this repository, capture it as a candidate, with the failing PHPUnit test or PHPStan output as evidence:
```bash
php bin/agent-learning finding-capture --root infra/doc/agent-learning \
  --task <task-id> --by <actor> --scope <path> \
  --observation "<what happened>" --hypothesis "<why>" --evidence "<test or output>"
```

### 2. Transition Findings to Validated
Run the test or PHPStan check that proves the fix. A human validates the finding: show them the result, ask them to confirm the conclusion, then record what they said. Without that confirmation, leave it a candidate:
```bash
php bin/agent-learning finding-transition --root infra/doc/agent-learning \
  <finding-id> validated --by <human> --conclusion "<what they confirmed>"
```

### 3. Run Repository Validation
*   Always run validation after any transition or manual file edit:
    ```bash
    make agent_learning_validate
    ```
    This verifies ID formatting, lifecycle combinations, and referential integrity across findings and proposals.
