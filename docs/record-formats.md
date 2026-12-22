# Record formats and validation

The validation rules every Finding, Proposal and constraint manifest must satisfy, plus example JSON records. `vendor/bin/agent-learning validate` enforces these rules.

## Validation specifications

### Finding Validation
1. **Finding ID**: Must match `finding.YYYY-MM-DD.<suffix>`, where the suffix is six lowercase hex characters (what [RecordIdGenerator](../src/RecordIdGenerator.php) generates) or a legacy three-digit `NNN`.
2. **Created At**: Must be a valid ISO 8601/Atom timestamp string.
3. **Task ID**: Must match the configured task ID pattern (passed via `$taskIdPattern` to the [FindingValidator](../src/FindingValidator.php) constructor; defaults to `FindingValidator::DEFAULT_TASK_ID_PATTERN`: any id that starts with a letter or digit and continues with letters, digits, `.`, `_` or `-`, in any letter case, plus `TODO@<ref>`).
4. **Observation/Hypothesis Separation**: Both must be non-empty strings and cannot be identical.
5. **Confidence**: Must be one of `low`, `medium`, or `high`.
6. **Validation Status**: Must be one of `unverified`, `validated`, or `invalidated`.
7. **Lifecycle Enforcements**:
   - `candidate` requires `validation_status=unverified`.
   - `validated` and `consolidated` require `validation_status=validated`.
   - `invalidated` requires `validation_status=invalidated`.
   - `superseded` and `rejected` require `validation_status=validated` or `validation_status=invalidated`.
   - `archived` preserves the prior validation state and may use any supported `validation_status`.
   - A `validation_status=validated` finding requires a non-empty `validated_conclusion`.
   - The `validated_conclusion` must not be identical to the hypothesis.
8. **Evidence**: The `evidence` list must be non-empty, and each item must use a supported type with that type's required fields (for example `file_reference` needs `path` and a positive integer `line`; `test_result` and `phpstan_result` need `command` and `summary`), as enforced by [EvidenceValidator](../src/EvidenceValidator.php).

### Proposal Validation
1. **Proposal ID**: Must match `proposal.YYYY-MM-DD.<suffix>`, with the same six-hex or legacy three-digit suffix as Finding IDs.
2. **Created At**: Must be a valid ISO 8601/Atom timestamp string.
3. **Mutations Constraint**: Fields `mutations`, `changes`, or `targets` must contain at most 1 item to prevent overly broad proposals.
4. **Source Findings**: Must have at least 1 referenced source finding.
5. **Action-Specific Constraints**:
   - If not a `NO_DURABLE_LEARNING` action: requires `target_type`, `target`, `scope` (non-empty list), `boundary` (non-empty), and `validation` checklist.
   - `ADD` action requires `new` wording.
   - A proposal with a `constraint` specification (`target_type=constraint`) may omit top-level `boundary` and `new`; when `target`, `scope` or `validation` are omitted they are taken from the constraint's rule identifier, scope and validation commands.
   - `DELETE` action requires `old` wording.
   - `REPLACE` action requires both `old` and `new` wording.
6. **Status Constraints**:
   - Proposal `action` describes the requested durable change (`ADD`, `DELETE`, `REPLACE`, `REJECT`, `NO_DURABLE_LEARNING`).
   - Proposal `status` describes the human lifecycle decision (`candidate`, `approved`, `rejected`, `applied`, `retired`, `acknowledged`).
   - Durable actions (`ADD`, `DELETE`, `REPLACE`) may be `candidate`, `approved`, `rejected`, `applied`, or `retired`.
   - `NO_DURABLE_LEARNING` may only be `candidate`, `rejected` or `acknowledged`.
   - `REJECT` may only be `candidate` or `rejected`.
   - `APPROVED`, `APPLIED`, or `RETIRED` proposal requires `approved_by` and `approved_at` timestamp.
   - `REJECTED` proposal or a `REJECT` action requires a non-empty `reason`.
   - `RETIRED` proposal requires a non-empty `reason`. Retirement only applies to a previously `APPLIED` proposal whose durable change is now fully captured in its target skill/doc/memory home; `voku/agent-recall-compiler`'s `loadActiveGuidance()` only scans `proposals/approved/` and `proposals/applied/`, so a retired proposal stops being read into every future active recall guidance pool without needing any change in that package.
7. **Lifecycle Directory Check**: Proposal files under `proposals/<status>/` must embed the same `status` value.
8. **Scope Broader Check**: If proposal `scope` includes entries not present in the referenced findings, a `scope_justification` must be provided.
9. **Constraint Promotion Gates**: Constraint proposals require confirmed source findings, several independent findings or a critical-incident justification, explicit scope, explicit allowed boundaries, objective detectability, validation commands, declared false-positive risk, local example rule references where available, and engine-compatible target paths/commands.
10. **Learning Triage Gates**: When present, `learning_decision` must align with the proposal:
   - `IGNORE` requires `NO_DURABLE_LEARNING`.
   - `ADD_LEARNING_NOTE` preserves the raw learning without pretending it is ready for skill promotion.
   - `UPDATE_SKILL` requires `target_type=skill`.
   - `CREATE_SKILL` requires `ADD`, `target_type=skill`, `pattern_key`, `validation_case`, and an `overlap_check` with inspected skills and `max_overlap_percent <= 50`.

### Applied Constraint Metadata
When a constraint proposal is marked `applied`, its validation JSON must include `generated_files`, `registration_file`, `commit`, `tests`, `validation_result`, and `content_hashes`. This preserves lineage from finding to proposal, generated rule, registration, commit, validation, and later outcome.

### Active Constraint Manifests
After a generated constraint is approved and implemented, run `constraint-activate` to create `constraints/active/constraint.<rule_id>.json`. The command validates the proposal, checks the target rule file and registration files exist relative to the project root, and writes the exact engine, rule identifier, scope, validation commands, and source proposal that `voku/agent-recall-compiler` selects later.

`validate` checks every active manifest (in the configured `active_constraints_dir`, `constraints/active` and `constraints`, the directories Recall reads) against its source proposal: it fails when the proposal is unknown, retired or no longer approved/applied, when the rule identifier disagrees, or when the declared target rule file or a registration file is missing under the project root. To take a constraint out of service, `proposal-retire` its applied proposal: retirement removes the manifest(s) in those directories whose `source_proposal` is that proposal, under the transition lock (restored if the transition rolls back), and leaves a newer manifest for the same rule identity alone. Running `proposal-retire` again on an already retired constraint proposal removes a stale manifest left by an earlier version without recording a second retirement.

Learning roots may define `config.json` to avoid hard-coding one repository layout:

```json
{
  "schema_version": "1.0",
  "project_root": "../../..",
  "constraint_generation_dir": "constraint-generation",
  "active_constraints_dir": "constraints/active"
}
```

Relative paths in `config.json` are resolved from the learning root. CLI options `--project-root`, `--constraint-generation-dir`, and `--active-constraints-dir` override `config.json` for one run. A relative `--project-root` (like a relative `--root`) is resolved from the current working directory, so `--project-root .` from the project directory names that directory; a missing directory is reported as such. `--constraint-generation-dir` and `--active-constraints-dir` remain relative to the learning root. Without `project_root` configuration, the project root is the directory above `.agent-loop/learning` when the learning root has that name, and the learning root itself otherwise; a root such as `infra/doc/agent-learning` therefore needs `"project_root": "../../.."` as shown above.

### Redaction Constraints
[RedactionGuard](../src/RedactionGuard.php) refuses a value with a validation exception; it never changes or masks one. It checks Findings, Proposals, decision history and guidance events whenever they are validated, so also those already stored, a LearningNote when it is written, the consolidation result, the guidance files given to `prepare`, and the prompt `prepare` builds. It looks for three forms in a text, or in every name and text of a record:

- A credential keyword (`password`, `token`, `api_key`/`api-key`/`apikey`, `ms-Mcs-AdmPwd`, in any case, but not directly after or before a letter, a digit or an underscore, as in `tokens` or `csrf_token`), then `=` or `:`, in a record on the same line, and any value, a placeholder too: `password = x`, `token: ...`.
- An environment variable, recognized by a name that ends in upper-case `_PASSWORD`, `_TOKEN`, `_SECRET`, `_API_KEY`/`_APIKEY`, `_SECRET_KEY` or `_ACCESS_KEY`, then `=` or `:` and a literal value on the same line: `DB_PASSWORD=x`, `OPENAI_API_KEY: "x"`.
- A JSON field whose whole key is such a keyword or variable, with a literal string value: `{"token": "x"}`. This covers the fields of the record itself and JSON inside a text.

A literal value starts with an ASCII letter or a digit, so the last two forms let through an empty value, a reference (`GITHUB_TOKEN: ${{ github.token }}`, `OPENAI_API_KEY=$KEY`), a placeholder (`OPENAI_API_KEY=<key>`, `...`), a JSON number and also a secret that starts with another character (`DB_PASSWORD=!x`). Write examples that way: the guard cannot tell a sample such as `DB_PASSWORD=example` from a secret, and it also refuses prose such as `token: a unit`.

The guard is not a secret scanner. Everything else passes and needs separate review: other names (`secret=x`, `client_secret: x`, `{"access_token": "x"}`), an `Authorization` header, a password in a URL, a private key block, a bare key such as `ghp_...`, `'password' => 'x'`, and `password=x` after an escaped line break in JSON or code inside a text (`{"stdout": "host=db\npassword=x"}`).

## JSON structure formats

### Example Finding
```json
{
  "id": "finding.2026-06-08.001",
  "task_id": "PROJECT-1234",
  "session": "session_abc123",
  "created_at": "2026-06-08T10:00:00+00:00",
  "created_by": "agent_alpha",
  "scope": [
    "lib/framework/forms"
  ],
  "observation": "FormElement validation fails when checking numeric bounds if string decimals are passed.",
  "evidence": [
    {
      "type": "file_reference",
      "path": "lib/framework/forms/FormElement.php",
      "line": 42
    },
    {
      "type": "test_result",
      "command": "make test_unit_file FILE=tests/FormElement_UnitCest.php",
      "summary": "Failed asserting that false is true on DecimalBound test"
    }
  ],
  "hypothesis": "String decimal inputs should be normalized to float/int before calling range checks in FormElement.",
  "validated_conclusion": "Normalizing value to float in range validation resolves bounds failures without side-effects.",
  "confidence": "high",
  "validation_status": "validated",
  "status": "validated",
  "sensitivity": "public"
}
```

With learning triage:

```json
{
  "classification": "ADD_LEARNING_NOTE",
  "pattern_key": "tests.add_before_change",
  "validation_case": {
    "given": "a task modifies behavior covered by existing tests",
    "when": "the agent prepares the implementation plan",
    "then": "it identifies relevant tests before editing production code"
  }
}
```

### Example Proposal
```json
{
  "id": "proposal.2026-06-08.001",
  "created_at": "2026-06-08T11:30:00+00:00",
  "action": "REPLACE",
  "target_type": "skill",
  "target": "form-validation",
  "scope": [
    "lib/framework/forms"
  ],
  "source_findings": [
    "finding.2026-06-08.001"
  ],
  "old": "Validate range bounds directly using the raw inputs.",
  "new": "Ensure numeric inputs are cast/normalized to numeric values before validating range bounds.",
  "reason": "Prevents float/string type comparisons from failing bounds checks.",
  "boundary": "Only run numeric bounds normalization on Decimal and Float FormElement subclasses.",
  "validation": [
    "Ensure unit tests verify decimal string normalization."
  ],
  "status": "candidate",
  "proposed_by": "agent_alpha",
  "approved_by": null,
  "approved_at": null
}
```
