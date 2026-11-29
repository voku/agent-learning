# Development

How to work on `voku/agent-learning` itself. Contribution rules are in [CONTRIBUTING.md](../CONTRIBUTING.md); agent rules are in [AGENTS.md](../AGENTS.md).

## Where to work in this repository

Learning records outlive a working Session, but they do not authorize workflow actions. For a change, start with the narrowest record owner and its validation:

| Concern | Source of truth |
| --- | --- |
| Finding intake and validation | [`src/Finding.php`](../src/Finding.php), [`src/FindingRepository.php`](../src/FindingRepository.php) and [`src/FindingValidator.php`](../src/FindingValidator.php) |
| Durable case precedent | [`src/LearningNote.php`](../src/LearningNote.php) and [`src/LearningNoteRepository.php`](../src/LearningNoteRepository.php) |
| Reviewed guidance changes | [`src/Proposal.php`](../src/Proposal.php), [`src/ProposalRepository.php`](../src/ProposalRepository.php) and [`src/ConstraintPromotionValidator.php`](../src/ConstraintPromotionValidator.php) |
| Maintenance and usage signals | [`src/DreamService.php`](../src/DreamService.php), [`src/GuidanceUsageProjector.php`](../src/GuidanceUsageProjector.php) and [guidance evaluation](guidance-evaluation.md) |
| Real behavior and fixtures | [`tests/`](../tests/) and [`examples/`](../examples/) |

Treat generated candidates and usage counts as evidence for review, never as automatically approved project policy.

## Running checks

The full repository gate runs strict Composer validation, PHPUnit and PHPStan:

```bash
composer ci
```

Focused commands (also available as `make test` and `make phpstan`):

```bash
composer test
composer phpstan
```

Maintainers changing this package should follow the [`agent-learning-maintainer`](../resources/skills/agent-learning-maintainer/SKILL.md) skill.
