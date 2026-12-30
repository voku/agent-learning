<?php

declare(strict_types=1);

namespace voku\AgentLearning;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use Throwable;

final class Cli
{
    public function __construct(
        private readonly PathResolver $pathResolver = new PathResolver(),
        private readonly FindingLifecycle $findingLifecycle = new FindingLifecycle(),
        private readonly FindingIntakeProjector $findingIntakeProjector = new FindingIntakeProjector(),
    ) {
    }

    /**
     * @param list<string> $argv
     */
    public function run(array $argv): int
    {
        $tokens = $argv;
        array_shift($tokens);
        $command = array_shift($tokens) ?? 'help';

        $handler = match ($command) {
            'validate' => $this->validateCommand(...),
            'prepare' => $this->prepareCommand(...),
            'proposal-validate' => $this->proposalValidateCommand(...),
            'proposal-import' => $this->proposalImportCommand(...),
            'constraint-export' => $this->constraintExportCommand(...),
            'constraint-activate' => $this->constraintActivateCommand(...),
            'constraint-loop' => $this->constraintLoopCommand(...),
            'guidance-evaluate' => $this->guidanceEvaluateCommand(...),
            'dream' => $this->dreamCommand(...),
            'guidance-consistency' => $this->guidanceConsistencyCommand(...),
            'history-rebuild' => $this->historyRebuildCommand(...),
            'history-status' => $this->historyStatusCommand(...),
            'history-compact' => $this->historyCompactCommand(...),
            'migrate' => $this->migrateCommand(...),
            'lineage-rebuild' => $this->lineageRebuildCommand(...),
            'backlog' => $this->backlogCommand(...),
            'overview' => $this->overviewCommand(...),
            'show' => $this->showCommand(...),
            'proposal-queue' => $this->proposalQueueCommand(...),
            'finding-queue' => $this->findingQueueCommand(...),
            'finding-reconcile' => $this->findingReconcileCommand(...),
            'finding-create' => $this->findingCreateCommand(...),
            'finding-capture' => $this->findingCaptureCommand(...),
            'finding-classify' => $this->findingClassifyCommand(...),
            'finding-id' => $this->findingIdCommand(...),
            'finding-transition' => $this->findingTransitionCommand(...),
            'proposal-approve' => $this->proposalApproveCommand(...),
            'proposal-reject' => $this->proposalRejectCommand(...),
            'proposal-acknowledge' => $this->proposalAcknowledgeCommand(...),
            'proposal-mark-applied' => $this->proposalMarkAppliedCommand(...),
            'proposal-retire' => $this->proposalRetireCommand(...),
            'proposal-reanchor' => $this->proposalReanchorCommand(...),
            'corpus-analyze' => $this->corpusAnalyzeCommand(...),
            default => null,
        };
        // A known command asked for help prints the usage instead of running (#255).
        if (in_array($command, ['help', '--help', '-h'], true) || ($handler !== null && array_intersect(['--help', '-h'], $tokens) !== [])) {
            return $this->helpCommand();
        }
        if ($handler === null) {
            return $this->unknownCommand($command);
        }

        try {
            return $handler($tokens);
        } catch (Throwable $throwable) {
            $this->writeError($throwable->getMessage() . "\n");

            return 1;
        }
    }

    /**
     * @param list<string> $tokens
     */
    private function guidanceEvaluateCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        $selectionHistory = $this->resolveHistoryPath($root, $this->stringOption($parsed['options'], 'selection-history') ?? 'history/recall-selections.jsonl');
        $outcomeHistory = $this->resolveHistoryPath($root, $this->stringOption($parsed['options'], 'outcome-history') ?? 'history/outcomes.jsonl');

        $findingsById = $this->validateFindings($root, $this->stringOption($parsed['options'], 'task-id-pattern'));
        $proposalsById = (new ProposalRepository())->loadAll($root, $findingsById);
        (new DecisionHistoryValidator())->validateHistory($root, $proposalsById);
        (new OutcomeRepository())->loadAll($root);

        $selectionEvents = (new RecallSelectionEventRepository())->load($root, $selectionHistory);
        $outcomeEvents = (new GuidanceOutcomeEventRepository())->load($root, $outcomeHistory);
        $result = (new GuidanceEvolutionEvaluator())->evaluate(
            $findingsById,
            $proposalsById,
            $selectionEvents,
            $outcomeEvents,
            (new LearningNoteRepository())->loadAll($root),
        );

        $this->write("Guidance usage summaries:\n");
        foreach ($result->summaries as $summary) {
            $this->write(sprintf(
                "- %s (%s): eligible=%d selected=%d applied=%d helpful=%d irrelevant=%d harmful=%d not_used=%d unknown=%d tasks=%d\n",
                $summary->guidanceId,
                $summary->guidanceType->value,
                $summary->eligibleCount,
                $summary->selectedCount,
                $summary->appliedCount,
                $summary->helpfulCount,
                $summary->irrelevantCount,
                $summary->harmfulCount,
                $summary->notUsedCount,
                $summary->unknownCount,
                $summary->distinctTaskCount,
            ));
        }

        $this->write("Candidate decisions:\n");
        foreach ($result->decisions as $decision) {
            $this->write(sprintf(
                "- %s %s: %s -> %s; reason=%s; uncertainty=%s\n",
                $decision->type->value,
                $decision->guidanceId,
                $decision->sourceTier->value,
                $decision->targetTier instanceof GuidanceType ? $decision->targetTier->value : 'review',
                $decision->reason,
                $decision->remainingUncertainty,
            ));
        }

        if ($this->boolOption($parsed['options'], 'write-candidates')) {
            $proposalIds = (new GuidanceCandidateProposalWriter())->write($root, $result->decisions, $findingsById);
            $this->write('Candidate proposals written: ' . count($proposalIds) . "\n");
            foreach ($proposalIds as $proposalId) {
                $this->write('- ' . $proposalId . "\n");
            }
        }

        return 0;
    }

    /**
     * List consistency candidates in written guidance as facts for a human review table; never a verdict.
     *
     * @param list<string> $tokens
     */
    private function guidanceConsistencyCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $format = $this->stringOption($parsed['options'], 'format') ?? 'text';
        if (!in_array($format, ['text', 'markdown', 'json'], true)) {
            throw new ValidationException('', null, null, 'guidance-consistency --format must be text, markdown or json');
        }
        $sources = $this->stringOptions($parsed['options'], 'source');
        if ($sources === []) {
            throw new ValidationException('', null, null, 'guidance-consistency requires at least one --source GLOB (relative to the project root)');
        }
        $projectRoot = $this->stringOption($parsed['options'], 'project-root') ?? (string)getcwd();
        $limit = $this->positiveIntOption($parsed['options'], 'limit', 200);

        $all = (new GuidanceConsistencyAudit())->audit($projectRoot, $sources);
        $shown = array_slice($all, 0, $limit);

        if ($format === 'json') {
            $this->write(json_encode([
                'total' => count($all),
                'shown' => count($shown),
                'candidates' => array_map(static fn (GuidanceConsistencyCandidate $c): array => [
                    'kind' => $c->kind,
                    'source_a' => $c->sourceA,
                    'source_b' => $c->sourceB,
                    'evidence' => $c->evidence,
                ], $shown),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

            return 0;
        }

        $out = $format === 'markdown' ? "| # | Kind | Source A | Source B | Evidence | Proposal | Decision |\n| --- | --- | --- | --- | --- | --- | --- |\n" : '';
        foreach ($shown as $number => $c) {
            $cells = [(string)($number + 1), $c->kind, $c->sourceA, $c->sourceB ?? '-', $c->evidence];
            $out .= $format === 'markdown'
                ? '| ' . implode(' | ', array_map(static fn (string $cell): string => str_replace('|', '\\|', $cell), $cells)) . " |  |  |\n"
                : implode("\t", $cells) . "\n";
        }
        $out .= sprintf("%d candidate(s), %d shown. Candidates are facts, not contradictions: a human judges each row.\n", count($all), count($shown));
        $this->write($out);

        return 0;
    }

    /**
     * Deterministically consolidate immutable learning evidence into a small review queue.
     *
     * @param list<string> $tokens
     */
    private function dreamCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        $format = $this->stringOption($parsed['options'], 'format') ?? 'text';
        if (!in_array($format, ['text', 'json'], true)) {
            throw new ValidationException($root, null, null, 'dream --format must be text or json');
        }
        $writeCandidates = $this->boolOption($parsed['options'], 'write-candidates') && !$this->boolOption($parsed['options'], 'dry-run');
        $outcome = (new DreamService($this->findingLifecycle))->run(new DreamRequest(
            learningRoot: $root,
            projectRoot: $this->stringOption($parsed['options'], 'project-root'),
            taskIdPattern: $this->stringOption($parsed['options'], 'task-id-pattern'),
            reviewHorizonDays: $this->positiveIntOption($parsed['options'], 'review-horizon-days', 90),
            writeCandidates: $writeCandidates,
        ));
        $result = $outcome->result;
        $projection = $outcome->projection;
        $report = $this->dreamReport(
            $result,
            $projection,
            $this->boolOption($parsed['options'], 'include-runtime') ? $outcome->projectionRuntimeMilliseconds : null,
        );
        $reportPath = $this->stringOption($parsed['options'], 'report');
        if ($reportPath !== null) {
            $this->writeDreamReport($reportPath, $report);
        }

        $written = $outcome->writtenCandidateIds;
        if ($format === 'json') {
            $this->write($report);
        } else {
            $this->write($this->dreamTextReport($result, $projection, $reportPath, $written, $this->boolOption($parsed['options'], 'dry-run')));
        }

        return 0;
    }

    /**
     * Explicitly write compact active and historical projections from immutable evidence.
     *
     * @param list<string> $tokens
     */
    private function historyRebuildCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        $validation = (new LearningRepositoryValidator($this->findingLifecycle))->validate(
            $root,
            $this->stringOption($parsed['options'], 'task-id-pattern'),
        );
        $startedAt = hrtime(true);
        $projection = (new HistoryProjectionBuilder())->build($root, $validation->findingsById, $validation->proposalsById);
        $runtimeMilliseconds = intdiv(hrtime(true) - $startedAt, 1_000_000);
        if (!$this->boolOption($parsed['options'], 'dry-run')) {
            (new HistoryProjectionBuilder())->write($root, $projection);
        }

        $this->write(sprintf(
            "History projection %s: active=%d archived=%d source_files=%d source_bytes=%d projection_bytes=%d compression_ratio=%s rebuild_ms=%d source_digest=%s\n",
            $this->boolOption($parsed['options'], 'dry-run') ? 'previewed' : 'rebuilt',
            $projection->activeGuidanceRecordCount,
            $projection->archivedRecordCount,
            count($projection->sourceFiles),
            $projection->sourceBytes,
            $projection->projectionBytes(),
            $projection->compressionRatio() === null ? 'n/a' : number_format($projection->compressionRatio(), 3, '.', ''),
            $runtimeMilliseconds,
            $projection->inputDigest,
        ));

        return 0;
    }

    /**
     * Explicitly rebuild the derived private lineage SQLite graph.
     *
     * @param list<string> $tokens
     */
    private function lineageRebuildCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        $projectRoot = $this->stringOption($parsed['options'], 'project-root');
        (new LearningLineageService())->rebuild($root, $projectRoot);

        $this->write(sprintf("Derived Learning lineage graph rebuilt for %s\n", $root));

        return 0;
    }

    /**
     * Fail clearly if a compact history view no longer matches immutable evidence.
     *
     * @param list<string> $tokens
     */
    private function historyStatusCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        $validation = (new LearningRepositoryValidator($this->findingLifecycle))->validate(
            $root,
            $this->stringOption($parsed['options'], 'task-id-pattern'),
        );
        $projection = (new HistoryProjectionBuilder())->assertFresh($root, $validation->findingsById, $validation->proposalsById);
        $this->write(sprintf(
            "History projection is fresh: active=%d archived=%d source_files=%d source_bytes=%d projection_bytes=%d compression_ratio=%s source_digest=%s\n",
            $projection->activeGuidanceRecordCount,
            $projection->archivedRecordCount,
            count($projection->sourceFiles),
            $projection->sourceBytes,
            $projection->projectionBytes(),
            $projection->compressionRatio() === null ? 'n/a' : number_format($projection->compressionRatio(), 3, '.', ''),
            $projection->inputDigest,
        ));

        return 0;
    }

    /**
     * Rewrite the recall selection history into one record per compilation (#260).
     *
     * Explicit only: no recall or writer does this on its own. Nothing is written unless the
     * compacted file gives back every event and the same guidance usage projection.
     *
     * @param list<string> $tokens
     */
    private function migrateCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        $check = $this->boolOption($parsed['options'], 'check');
        $format = $this->stringOption($parsed['options'], 'format') ?? 'text';
        if (!in_array($format, ['text', 'json'], true)) {
            throw new ValidationException($root, null, null, 'migrate supports --format text or json');
        }
        $migration = new OutcomeHistoryMigration();
        $history = $this->stringOption($parsed['options'], 'outcome-history') ?? OutcomeHistoryMigration::HISTORY;
        $steps = $check ? $migration->plan($root, $history) : $migration->apply($root, $history);
        if ($format === 'json') {
            $this->write(json_encode([
                'schema_version' => '1.0',
                'type' => 'learning-migration',
                'needed' => $steps !== [],
                'applied' => !$check && $steps !== [],
                'steps' => $steps,
                'conflicts' => [],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        } else {
            foreach ($steps as $step) {
                $this->write(sprintf("%s: %s -> %s (%s)\n", $step['kind'], $step['path'], $step['to'] ?? '', $step['reason']));
            }
            $this->write(match (true) {
                $steps === [] => "The learning records are current; nothing to migrate.\n",
                $check => "Nothing was changed. Run the command without --check to migrate the records.\n",
                default => "The records were migrated. Run history-rebuild if this root has history projections.\n",
            });
        }

        return $check && $steps !== [] ? 1 : 0;
    }

    /**
     * @param list<string> $tokens
     */
    private function historyCompactCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        $dryRun = $this->boolOption($parsed['options'], 'dry-run');
        $result = (new SelectionHistoryCompactor())->compact($root, !$dryRun);

        if (!$result->changed()) {
            $this->write(sprintf(
                "Selection history unchanged: nothing to compact (events=%d lines=%d bytes=%d).\n",
                $result->events,
                $result->linesBefore,
                $result->bytesBefore,
            ));

            return 0;
        }
        $this->write(sprintf(
            "Selection history %s: compilations=%d events=%d/%d lines=%d->%d bytes=%d->%d saved=%d (%s%%). Every event and the guidance usage projection are unchanged.\n",
            $dryRun ? 'previewed, nothing written' : 'compacted',
            $result->compilations,
            $result->compactedEvents,
            $result->events,
            $result->linesBefore,
            $result->linesAfter,
            $result->bytesBefore,
            $result->bytesAfter,
            $result->savedBytes(),
            number_format(100 * $result->savedBytes() / max(1, $result->bytesBefore), 1, '.', ''),
        ));
        if (!$dryRun) {
            $this->write("Run history-rebuild to refresh the compact projections; history-status reports them stale until then.\n");
        }

        return 0;
    }

    /**
     * Report validated findings that have not yet been consolidated into a proposal.
     *
     * This is the deterministic guard for the recurring "I only processed the
     * recent findings" failure: it exits non-zero while any validated finding is
     * still unconsolidated, so the learning loop cannot be declared done while a
     * backlog remains. Pass --allow-nonempty for a non-gating, informational listing.
     *
     * @param list<string> $tokens
     */
    private function backlogCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));

        $catalog = new LearningCatalog($root);
        $overview = $catalog->overview();
        // One validation for all findings: finding() would revalidate the whole root per id.
        $validatedById = [];
        foreach ($catalog->findings(FindingStatus::VALIDATED->value) as $validated) {
            $validatedById[$validated->id] = $validated;
        }
        $pending = [];
        foreach ($overview->findingAttentionIds as $findingId) {
            $finding = $validatedById[$findingId] ?? null;
            if ($finding === null) {
                continue;
            }
            $pending[] = $finding;
        }

        $decided = (new FindingConsolidationService())->decidedFindingIds($root);
        if ($decided !== []) {
            $this->writeError(count($decided) . " validated finding(s) only cite proposals that already reached a terminal decision; record that with finding-reconcile --by ACTOR.\n");
        }

        $this->write('Findings needing downstream Learning handling: ' . count($pending) . "\n");
        foreach ($pending as $finding) {
            $this->write(sprintf("- %s (task %s): %s\n", $finding->id, $finding->taskId, $finding->observation));
        }

        if ($pending === []) {
            $this->write("Backlog is clear.\n");

            return 0;
        }

        if ($this->boolOption($parsed['options'], 'allow-nonempty')) {
            return 0;
        }

        $this->writeError(
            'Learning backlog is not empty: ' . count($pending)
            . " validated finding(s) still need downstream Learning handling. "
            . "Capture the appropriate Learning product, or pass --allow-nonempty for an informational listing.\n"
        );

        return 1;
    }

    /**
     * Every record of the root in one list, for a user interface.
     *
     * @param list<string> $tokens
     */
    private function overviewCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->stringOption($parsed['options'], 'root');
        // Without a record there is nothing to look up in the project, so its directory does not matter here.
        $unused = (new LearningRootResolver())->unusedLearningRoot($root);
        $overview = ($unused === null ? $this->inspector($parsed['options'], 'overview') : new LearningInspector($unused, $unused))->overview();
        if ($this->stringOption($parsed['options'], 'format') === 'json') {
            $this->writeJson($overview);

            return 0;
        }

        foreach ($overview['counts'] as $kind => $counts) {
            $this->write(ucfirst($kind) . ': ' . implode(', ', array_map(static fn (string $status, int $count): string => $count . ' ' . $status, array_keys($counts), $counts)) . "\n");
        }
        foreach ($overview['records'] as $record) {
            $this->write(sprintf("\n%s [%s%s]\n  %s\n", $record['id'], $record['status'], $record['waiting_for'] === null ? '' : ', waits for ' . $record['waiting_for'], $record['title']));
        }

        return 0;
    }

    /**
     * One Finding, Proposal or LearningNote in full.
     *
     * @param list<string> $tokens
     */
    private function showCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $id = trim($parsed['arguments'][0] ?? '');
        if ($id === '') {
            throw new ValidationException('', null, null, 'show requires the ID of a Finding, Proposal or LearningNote');
        }
        $shown = $this->inspector($parsed['options'], 'show')->show($id);
        if ($shown === null) {
            throw new ValidationException('', null, $id, 'no Finding, Proposal or LearningNote has this ID');
        }
        if ($this->stringOption($parsed['options'], 'format') === 'json') {
            $this->writeJson($shown);

            return 0;
        }

        $this->write(sprintf("%s %s [%s%s]\n", ucfirst($shown['kind']), $shown['id'], $shown['status'], $shown['waiting_for'] === null ? '' : ', waits for ' . $shown['waiting_for']));
        $this->write(json_encode($shown['record'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
        foreach ($shown['related'] as $related) {
            $this->write(sprintf("%s: %s [%s] %s\n", $related['relation'], $related['id'], $related['status'] ?? 'missing', $related['title']));
        }
        if ($shown['signals'] !== []) {
            $this->write('signals: ' . implode('; ', $shown['signals']) . "\n");
        }
        foreach ($shown['actions'] as $action) {
            $this->write(sprintf("possible: %s -> %s (needs %s)\n", $action['command'], $action['status'], implode(', ', $action['requires'])));
        }
        $this->write('revision: ' . $shown['revision'] . "\n");

        return 0;
    }

    /** @param array<string, bool|string|list<string>> $options */
    private function inspector(array $options, string $command): LearningInspector
    {
        $root = $this->pathResolver->resolve($this->stringOption($options, 'root'));
        if (!in_array($this->stringOption($options, 'format') ?? 'text', ['text', 'json'], true)) {
            throw new ValidationException($root, null, null, $command . ' --format must be text or json');
        }
        $config = (new LearningRootResolver())->resolveWithOverrides(new CliOverrides(
            root: $root,
            projectRoot: $this->stringOption($options, 'project-root'),
        ));

        return new LearningInspector($root, $config->projectRoot, $this->stringOption($options, 'task-id-pattern'));
    }

    /** @param array<string, mixed> $value */
    private function writeJson(array $value): void
    {
        $this->write(json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
    }

    /**
     * Read-only review queue: candidate and approved proposals with deterministic facts
     * (lineage, same-target proposals, wording already present, missing paths). It never
     * recommends a transition; the decision stays with a named human.
     *
     * @param list<string> $tokens
     */
    private function proposalQueueCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        $format = $this->stringOption($parsed['options'], 'format') ?? 'text';
        if (!in_array($format, ['text', 'json'], true)) {
            throw new ValidationException($root, null, null, 'proposal-queue --format must be text or json');
        }
        $projectRoot = (new LearningRootResolver())->resolveWithOverrides(new CliOverrides(
            root: $root,
            projectRoot: $this->stringOption($parsed['options'], 'project-root'),
        ))->projectRoot;

        $rows = (new ProposalReviewQueue($this->stringOption($parsed['options'], 'task-id-pattern')))->build($root, $projectRoot, $this->stringOptions($parsed['options'], 'probe'));

        if ($format === 'json') {
            $this->write(json_encode(array_map(static fn (ProposalReviewRow $row): array => [
                'id' => $row->id,
                'status' => $row->status,
                'action' => $row->action,
                'target_type' => $row->targetType,
                'target' => $row->target,
                'age_days' => $row->ageDays,
                'source_finding_count' => $row->sourceFindingCount,
                'reason_excerpt' => $row->reasonExcerpt,
                'allowed_transitions' => $row->allowedTransitions,
                'signals' => $row->signals,
                'wording_matches' => array_map(static fn (ProposalWordingMatch $match): array => [
                    'file' => $match->file,
                    'containment_percent' => $match->containmentPercent,
                    'exact' => $match->exact,
                ], $row->wordingMatches),
            ], $rows), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");

            return 0;
        }

        $this->write('Pending proposals: ' . count($rows) . "\n");
        foreach ($rows as $row) {
            $this->write(sprintf(
                "\n%s [%s %s] %s (%dd old, %d finding%s)\n  reason: %s\n  allowed: %s\n",
                $row->id,
                $row->status,
                $row->action,
                $row->target ?? '-',
                $row->ageDays,
                $row->sourceFindingCount,
                $row->sourceFindingCount === 1 ? '' : 's',
                $row->reasonExcerpt,
                implode(', ', $row->allowedTransitions),
            ));
            if ($row->signals !== []) {
                $this->write('  signals: ' . implode('; ', $row->signals) . "\n");
            }
            foreach ($row->wordingMatches as $match) {
                $this->write(sprintf("  wording in %s: %s\n", $match->file, $match->exact ? 'exact' : $match->containmentPercent . '% of 4-word phrases'));
            }
        }

        return 0;
    }

    /**
     * Read-only review queue for backlog findings: proposals citing them, unresolved scope paths,
     * and wording already present in probe files. It never recommends a bucket or owner.
     *
     * @param list<string> $tokens
     */
    private function findingQueueCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        $format = $this->stringOption($parsed['options'], 'format') ?? 'text';
        if (!in_array($format, ['text', 'json'], true)) {
            throw new ValidationException($root, null, null, 'finding-queue --format must be text or json');
        }
        $projectRoot = (new LearningRootResolver())->resolveWithOverrides(new CliOverrides(
            root: $root,
            projectRoot: $this->stringOption($parsed['options'], 'project-root'),
        ))->projectRoot;

        $rows = (new FindingReviewQueue(taskIdPattern: $this->stringOption($parsed['options'], 'task-id-pattern')))->build($root, $projectRoot, $this->stringOptions($parsed['options'], 'probe'));

        if ($format === 'json') {
            $this->write(json_encode(array_map(static fn (FindingReviewRow $row): array => [
                'id' => $row->id,
                'task_id' => $row->taskId,
                'age_days' => $row->ageDays,
                'conclusion_excerpt' => $row->conclusionExcerpt,
                'allowed_transitions' => $row->allowedTransitions,
                'proposals' => $row->proposals,
                'signals' => $row->signals,
                'wording_matches' => array_map(static fn (ProposalWordingMatch $match): array => [
                    'file' => $match->file,
                    'containment_percent' => $match->containmentPercent,
                    'exact' => $match->exact,
                ], $row->wordingMatches),
            ], $rows), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");

            return 0;
        }

        $this->write('Findings needing handling: ' . count($rows) . "\n");
        foreach ($rows as $row) {
            $this->write(sprintf(
                "\n%s [task %s] (%dd old)\n  conclusion: %s\n  allowed: %s\n",
                $row->id,
                $row->taskId,
                $row->ageDays,
                $row->conclusionExcerpt,
                implode(', ', $row->allowedTransitions),
            ));
            if ($row->proposals !== []) {
                $this->write('  proposals: ' . implode(', ', $row->proposals) . "\n");
            }
            if ($row->signals !== []) {
                $this->write('  signals: ' . implode('; ', $row->signals) . "\n");
            }
            foreach ($row->wordingMatches as $match) {
                $this->write(sprintf("  wording in %s: %s\n", $match->file, $match->exact ? 'exact' : $match->containmentPercent . '% of 4-word phrases'));
            }
        }

        return 0;
    }

    /**
     * Move validated findings whose proposals all reached a terminal decision to "consolidated".
     * Repairs roots decided before the proposal transitions did this themselves.
     *
     * @param list<string> $tokens
     */
    private function findingReconcileCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        $service = new FindingConsolidationService();

        if ($this->boolOption($parsed['options'], 'dry-run')) {
            $ids = $service->decidedFindingIds($root);
            $this->write('Would consolidate ' . count($ids) . " finding(s):\n");
            foreach ($ids as $id) {
                $this->write('- ' . $id . "\n");
            }

            return 0;
        }

        $actor = $this->stringOption($parsed['options'], 'by');
        if ($actor === null || trim($actor) === '') {
            throw new ValidationException($root, null, null, 'finding-reconcile requires --by actor option (or --dry-run)');
        }
        $ids = $service->consolidate($root, $actor);
        $this->write('Consolidated ' . count($ids) . " finding(s):\n");
        foreach ($ids as $id) {
            $this->write('- ' . $id . "\n");
        }

        return 0;
    }

    /**
     * @param list<string> $tokens
     */
    private function validateCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        $taskIdPattern = $this->stringOption($parsed['options'], 'task-id-pattern');

        $result = (new LearningRepositoryValidator($this->findingLifecycle))->validate($root, $taskIdPattern);
        (new GuidanceValidationEntryPointValidator())->validate($root, $result->proposalsById);
        $activeConstraints = (new ActiveConstraintManifestValidator())->validate(
            $root,
            $result->proposalsById,
            $this->stringOption($parsed['options'], 'project-root'),
            $this->stringOption($parsed['options'], 'active-constraints-dir'),
        );

        $this->write(
            'Validated agent learning root: ' . $result->root . "\n"
            . 'Findings: ' . count($result->findingsById) . "\n"
            . 'Proposals: ' . count($result->proposalsById) . "\n"
            . 'Recall selections: ' . count($result->recallSelectionEvents) . "\n"
            . 'Guidance outcomes: ' . count($result->guidanceOutcomeEvents) . "\n"
            . 'Active constraints: ' . $activeConstraints . "\n"
        );

        return 0;
    }

    /**
     * @param list<string> $tokens
     */
    private function constraintLoopCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        $proposal = $this->stringOption($parsed['options'], 'proposal') ?? $parsed['arguments'][0] ?? null;
        if ($proposal === null || trim($proposal) === '') {
            throw new ValidationException($root, null, null, 'constraint-loop requires --proposal or a proposal ID/path argument');
        }

        $actor = $this->stringOption($parsed['options'], 'by');
        if ($actor === null || trim($actor) === '') {
            throw new ValidationException($root, null, null, 'constraint-loop requires --by actor option');
        }

        $commit = $this->stringOption($parsed['options'], 'commit');
        if ($commit === null || trim($commit) === '') {
            throw new ValidationException($root, null, null, 'constraint-loop requires --commit option');
        }

        $validation = $this->stringOption($parsed['options'], 'validation');
        if ($validation === null || trim($validation) === '') {
            throw new ValidationException($root, null, null, 'constraint-loop requires --validation file option');
        }

        $proposalPath = $this->resolveProposalPathOrId($proposal, $root);
        $findingsById = $this->validateFindings($root, $this->stringOption($parsed['options'], 'task-id-pattern'));
        $result = (new ConstraintLoopRunner())->run(
            $root,
            $proposalPath,
            $actor,
            $commit,
            $validation,
            $this->stringOption($parsed['options'], 'output-dir') ?? $this->stringOption($parsed['options'], 'output'),
            $this->stringOption($parsed['options'], 'manifest') ?? $this->stringOption($parsed['options'], 'manifest-path'),
            $findingsById,
            $this->boolOption($parsed['options'], 'approve-candidate'),
            $this->boolOption($parsed['options'], 'overwrite'),
            $this->stringOption($parsed['options'], 'project-root'),
            $this->stringOption($parsed['options'], 'constraint-generation-dir'),
            $this->stringOption($parsed['options'], 'active-constraints-dir'),
        );

        if ($result->approvedCandidate) {
            $this->write('Approved proposal: ' . $result->proposalId . "\n");
        }
        $this->write('Exported constraint generation package: ' . $result->generationPackageDir . "\n");
        if ($result->markedApplied) {
            $this->write('Marked proposal applied: ' . $result->proposalId . "\n");
        }
        $this->write('Activated constraint manifest: ' . $result->manifestPath . "\n");

        return 0;
    }

    /**
     * @param list<string> $tokens
     */
    private function prepareCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        $format = $this->stringOption($parsed['options'], 'format') ?? 'text';
        if ($format !== 'text' && $format !== 'json') {
            throw new ValidationException($root, null, null, 'prepare --format must be text or json');
        }
        $selection = $this->findingSelection($parsed['options'], $parsed['arguments'], $root);
        if (!$selection->hasSelectors()) {
            throw new ValidationException($root, null, null, 'prepare requires --finding, --task, --ticket, --scope, --since, or a task id argument');
        }

        $findings = $this->selectFindings(
            $this->validateFindings($root, $this->stringOption($parsed['options'], 'task-id-pattern')),
            $selection,
        );
        if ($findings === [] && $this->boolOption($parsed['options'], 'allow-empty') === false) {
            throw new ValidationException($root, null, null, 'prepare selection matched no validated findings');
        }

        // Load active guidance files
        $guidancePaths = $this->stringOptions($parsed['options'], 'guidance');
        $activeGuidance = (new ActiveGuidanceRepository())->loadAll($root, $guidancePaths);

        // Load and filter rejected proposals
        $allRejected = (new RejectedGuidanceRepository())->loadAll($root);
        $findingIds = array_map(static fn(Finding $f) => $f->id, $findings);
        $rejectedGuidance = (new RejectedGuidanceSelector())->select($allRejected, $selection->scopes, $findingIds);

        // Query relevant outcomes
        $allOutcomes = (new OutcomeRepository())->loadAll($root);
        $activeGuidanceIds = array_map(static fn(ActiveGuidance $g) => $g->id, $activeGuidance);
        $rejectedProposalIds = array_map(static fn(RejectedGuidance $rg) => $rg->proposal->id, $rejectedGuidance);
        
        $relevantOutcomes = array_values(array_filter(
            $allOutcomes,
            static fn (array $outcome): bool => in_array($outcome['guidance_id'], [...$activeGuidanceIds, ...$rejectedProposalIds], true),
        ));

        $input = new ConsolidationInput($selection, $findings, $activeGuidance, $rejectedGuidance, $relevantOutcomes);
        $output = $this->stringOption($parsed['options'], 'output') ?? $root . '/consolidation-input.md';
        $nextStep = ConsolidationNextStep::fromFindings($findings, new ConsolidationPrepareContext(
            $root,
            $this->stringOption($parsed['options'], 'task-id-pattern'),
            $guidancePaths,
            $this->stringOption($parsed['options'], 'output'),
            $this->selectorArguments($selection),
        ));

        $prompt = $this->appendConsolidationAddendum(
            (new ConsolidationPromptBuilder())->build($input, $nextStep),
            $root,
        );
        $written = file_put_contents($output, $prompt);
        if ($written === false) {
            throw new ValidationException($output, null, null, 'cannot write consolidation input');
        }

        if ($format === 'json') {
            $this->write(json_encode([
                'status' => 'prepared',
                'input_path' => $output,
                'source_findings' => array_map(static fn (Finding $finding): string => $finding->id, $findings),
                'guidance_context' => [
                    // Only --guidance paths are read; nothing else in the repository was inspected.
                    'status' => $guidancePaths === [] ? 'not_supplied' : 'supplied',
                    'paths' => $guidancePaths,
                    'record_count' => count($activeGuidance),
                ],
                'next_action' => $nextStep->toArray(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");

            return 0;
        }

        $this->write('Selected findings: ' . count($findings) . "\n");
        foreach ($findings as $finding) {
            $this->write('- ' . $finding->id . ' (' . $finding->taskId . ")\n");
        }
        $this->write('Wrote consolidation input: ' . $output . "\n");
        $this->write('Next (' . $nextStep->kind . '): ' . $nextStep->instruction . "\n");
        if ($nextStep->requiredSkill !== null) {
            $this->write('Authoring skill: ' . $nextStep->requiredSkill . "\n");
        }
        foreach ($nextStep->commands as $command) {
            $this->write('  run: ' . $command['command'] . "\n");
        }
        foreach ($nextStep->commandTemplates as $template) {
            $this->write('  fill in {' . implode('}, {', array_keys($template['placeholders'])) . '}, then run: ' . $template['command'] . "\n");
        }

        return 0;
    }

    /**
     * @param list<string> $tokens
     */
    private function proposalValidateCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        $proposalPath = $this->stringOption($parsed['options'], 'proposal') ?? $parsed['arguments'][0] ?? null;
        if ($proposalPath === null || trim($proposalPath) === '') {
            throw new ValidationException($root, null, null, 'proposal-validate requires --proposal or a proposal path argument');
        }

        $proposalPath = $this->resolveProposalPathOrId($proposalPath, $root);
        $findingsById = $this->validateFindings($root, $this->stringOption($parsed['options'], 'task-id-pattern'));
        $proposal = (new ProposalValidator())->validateFile($proposalPath, $findingsById);
        (new ProposalLifecycle())->assertPathMatchesStatus($proposal, $proposalPath, $root);
        $this->write('Validated proposal: ' . $proposal->id . "\n");

        return 0;
    }

    /**
     * @param list<string> $tokens
     */
    private function proposalImportCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        $input = $this->stringOption($parsed['options'], 'input');
        if ($input === null) {
            throw new ValidationException($root, null, null, 'proposal-import requires --input path');
        }

        // A valueless --probe (alone, as --probe=, or after a valid one, which the parser then drops)
        // must not silently import without the check the operator asked for.
        $rawProbes = $parsed['options']['probe'] ?? null;
        foreach ($rawProbes === null ? [] : (is_array($rawProbes) ? $rawProbes : [$rawProbes]) as $rawProbe) {
            if (!is_string($rawProbe) || trim($rawProbe) === '') {
                throw new ValidationException($root, null, null, 'proposal-import --probe requires a file path');
            }
        }
        $probes = $this->stringOptions($parsed['options'], 'probe');
        $overlapGate = null;
        if ($probes !== []) {
            $maxOverlap = $this->stringOption($parsed['options'], 'max-overlap') ?? '50';
            if (preg_match('/\A[1-9][0-9]{0,2}\z/', $maxOverlap) !== 1) {
                throw new ValidationException($root, null, null, 'proposal-import --max-overlap must be a percentage between 1 and 100');
            }
            $projectRoot = (new LearningRootResolver())->resolveWithOverrides(new CliOverrides(
                root: $root,
                projectRoot: $this->stringOption($parsed['options'], 'project-root'),
            ))->projectRoot;
            $overlapGate = ProposalImportOverlapGate::fromFiles($projectRoot, $probes, (int) $maxOverlap);
        }

        $proposalId = (new ProposalImporter())->import($root, $input, $overlapGate, $this->stringOption($parsed['options'], 'task-id-pattern'));
        $this->write("Imported proposal: " . $proposalId . "\n");

        return 0;
    }

    /**
     * @param list<string> $tokens
     */
    private function constraintExportCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        $proposalPath = $this->stringOption($parsed['options'], 'proposal') ?? $parsed['arguments'][0] ?? null;
        $outputDir = $this->stringOption($parsed['options'], 'output-dir') ?? $this->stringOption($parsed['options'], 'output');
        if ($proposalPath === null || trim($proposalPath) === '') {
            throw new ValidationException($root, null, null, 'constraint-export requires --proposal or a proposal path argument');
        }

        $proposalPath = $this->resolveProposalPathOrId($proposalPath, $root);
        $findingsById = $this->validateFindings($root, $this->stringOption($parsed['options'], 'task-id-pattern'));
        if ($outputDir === null || trim($outputDir) === '') {
            $proposal = (new ProposalValidator())->validateFile($proposalPath, $findingsById);
            $outputDir = (new LearningProjectPaths())->constraintGenerationDirectory(
                $root,
                $this->stringOption($parsed['options'], 'constraint-generation-dir'),
            ) . '/' . $proposal->id;
        }
        $nextStep = (new ConstraintGenerationPackageExporter())->export(
            $root,
            $proposalPath,
            $outputDir,
            $findingsById,
            $this->stringOption($parsed['options'], 'project-root'),
            $this->stringOption($parsed['options'], 'task-id-pattern'),
        );
        $this->write('Exported constraint generation package: ' . $outputDir . "\n\n" . $nextStep->render());

        return 0;
    }

    /**
     * @param list<string> $tokens
     */
    private function constraintActivateCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        $proposalPath = $this->stringOption($parsed['options'], 'proposal') ?? $parsed['arguments'][0] ?? null;
        $outputPath = $this->stringOption($parsed['options'], 'output') ?? $this->stringOption($parsed['options'], 'output-file');
        if ($proposalPath === null || trim($proposalPath) === '') {
            throw new ValidationException($root, null, null, 'constraint-activate requires --proposal or a proposal path argument');
        }

        $proposalPath = $this->resolveProposalPathOrId($proposalPath, $root);
        $findingsById = $this->validateFindings($root, $this->stringOption($parsed['options'], 'task-id-pattern'));
        $manifestPath = (new ConstraintManifestActivator())->activate(
            $root,
            $proposalPath,
            $outputPath,
            $findingsById,
            $this->boolOption($parsed['options'], 'overwrite'),
            $this->stringOption($parsed['options'], 'project-root'),
            $this->stringOption($parsed['options'], 'active-constraints-dir'),
        );
        $this->write('Activated constraint manifest: ' . $manifestPath . "\n");

        return 0;
    }

    /**
     * Create one schema-valid validated Finding through the package owner.
     *
     * @param list<string> $tokens
     */
    private function findingCreateCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        if ($parsed['arguments'] !== []) {
            throw new ValidationException($root, null, null, 'finding-create takes no positional arguments');
        }

        $missingOptions = [];
        foreach ([
            'task' => '--task',
            'session' => '--session',
            'by' => '--by',
            'observation' => '--observation',
            'hypothesis' => '--hypothesis',
            'conclusion' => '--conclusion',
            'confidence' => '--confidence',
            'sensitivity' => '--sensitivity',
        ] as $name => $label) {
            if ($this->stringOption($parsed['options'], $name) === null) {
                $missingOptions[] = $label;
            }
        }
        if ($this->stringOptions($parsed['options'], 'evidence-json') === []) {
            $missingOptions[] = '--evidence-json';
        }
        if ($missingOptions !== []) {
            throw new ValidationException(
                $root,
                null,
                null,
                'finding-create missing required options: ' . implode(', ', $missingOptions),
            );
        }

        $taskId = $this->stringOption($parsed['options'], 'task');
        if ($taskId === null) {
            throw new ValidationException($root, null, null, 'finding-create requires --task option');
        }
        $session = $this->stringOption($parsed['options'], 'session');
        if ($session === null) {
            throw new ValidationException($root, null, null, 'finding-create requires --session option');
        }
        $actor = $this->stringOption($parsed['options'], 'by');
        if ($actor === null) {
            throw new ValidationException($root, null, null, 'finding-create requires --by actor option');
        }
        $observation = $this->stringOption($parsed['options'], 'observation');
        if ($observation === null) {
            throw new ValidationException($root, null, null, 'finding-create requires --observation option');
        }
        $hypothesis = $this->stringOption($parsed['options'], 'hypothesis');
        if ($hypothesis === null) {
            throw new ValidationException($root, null, null, 'finding-create requires --hypothesis option');
        }
        $conclusion = $this->stringOption($parsed['options'], 'conclusion');
        if ($conclusion === null) {
            throw new ValidationException($root, null, null, 'finding-create requires --conclusion option');
        }
        $confidence = $this->stringOption($parsed['options'], 'confidence');
        if ($confidence === null) {
            throw new ValidationException($root, null, null, 'finding-create requires --confidence option');
        }
        $sensitivity = $this->stringOption($parsed['options'], 'sensitivity');
        if ($sensitivity === null) {
            throw new ValidationException($root, null, null, 'finding-create requires --sensitivity option');
        }

        $result = (new FindingCreator())->createValidated(
            root: $root,
            taskId: $taskId,
            session: $session,
            createdBy: $actor,
            scope: $this->uniqueStrings($this->stringOptions($parsed['options'], 'scope')),
            observation: $observation,
            evidence: $this->findingEvidence($parsed['options'], $root),
            hypothesis: $hypothesis,
            validatedConclusion: $conclusion,
            confidence: $confidence,
            sensitivity: $sensitivity,
            id: $this->stringOption($parsed['options'], 'id'),
            taskIdPattern: $this->stringOption($parsed['options'], 'task-id-pattern'),
        );

        $output = ['id' => $result->finding->id, 'path' => $result->path];
        $advisories = (new FindingScopeAdvisor())->advise(
            $result->finding->scope,
            (new LearningProjectPaths())->projectRootForLearningRoot($root),
        );
        if ($advisories !== []) {
            $output['scope_advisories'] = $advisories;
        }
        $this->write(json_encode(
            $output,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ) . "\n");

        return 0;
    }

    /**
     * Capture an unverified human report without requiring a governed Session
     * or caller-shaped evidence JSON.
     *
     * @param list<string> $tokens
     */
    private function findingCaptureCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        if ($parsed['arguments'] !== []) {
            throw new ValidationException($root, null, null, 'finding-capture takes no positional arguments');
        }

        $missingOptions = [];
        foreach ([
            'task' => '--task',
            'by' => '--by',
            'observation' => '--observation',
            'hypothesis' => '--hypothesis',
            'evidence' => '--evidence',
        ] as $name => $label) {
            if ($this->stringOption($parsed['options'], $name) === null) {
                $missingOptions[] = $label;
            }
        }
        if ($missingOptions !== []) {
            throw new ValidationException(
                $root,
                null,
                null,
                'finding-capture missing required options: ' . implode(', ', $missingOptions),
            );
        }

        $taskId = $this->stringOption($parsed['options'], 'task');
        $actor = $this->stringOption($parsed['options'], 'by');
        $observation = $this->stringOption($parsed['options'], 'observation');
        $hypothesis = $this->stringOption($parsed['options'], 'hypothesis');
        $evidence = $this->stringOption($parsed['options'], 'evidence');
        if ($taskId === null || $actor === null || $observation === null || $hypothesis === null || $evidence === null) {
            throw new ValidationException($root, null, null, 'finding-capture input is incomplete');
        }

        $id = $this->stringOption($parsed['options'], 'id') ?? (new RecordIdGenerator())->generate('finding');
        $result = (new FindingCreator())->createCandidate(
            root: $root,
            taskId: $taskId,
            session: $this->stringOption($parsed['options'], 'session') ?? 'manual:' . $id,
            createdBy: $actor,
            scope: $this->uniqueStrings($this->stringOptions($parsed['options'], 'scope')),
            observation: $observation,
            evidence: [['type' => 'human_report', 'summary' => $evidence]],
            hypothesis: $hypothesis,
            confidence: $this->stringOption($parsed['options'], 'confidence') ?? 'low',
            sensitivity: $this->stringOption($parsed['options'], 'sensitivity') ?? 'internal',
            id: $id,
            taskIdPattern: $this->stringOption($parsed['options'], 'task-id-pattern'),
        );

        $this->write(json_encode(
            $this->findingIntakeResult($result->finding, $result->path),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ) . "\n");

        return 0;
    }

    /**
     * Apply explicit reusable-learning triage after raw Finding capture.
     *
     * @param list<string> $tokens
     */
    private function findingClassifyCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        $findingId = $parsed['arguments'][0] ?? null;
        $classificationValue = $parsed['arguments'][1] ?? null;

        if ($findingId === null || trim($findingId) === '') {
            throw new ValidationException($root, null, null, 'finding-classify requires finding ID argument');
        }
        if (count($parsed['arguments']) > 2) {
            throw new ValidationException($root, null, $findingId, 'finding-classify takes finding ID and learning classification arguments only');
        }

        // Decide by presence, not by parsed value: a bare or empty `--from-proposal` must not fall
        // back to ordinary classification, which for IGNORE would drop existing triage.
        if (array_key_exists('from-proposal', $parsed['options'])) {
            $fromProposal = $this->stringOption($parsed['options'], 'from-proposal');
            if ($fromProposal === null) {
                throw new ValidationException($root, null, $findingId, 'finding-classify --from-proposal requires a proposal ID');
            }
            foreach (['pattern-key', 'given', 'when', 'then'] as $option) {
                if (array_key_exists($option, $parsed['options'])) {
                    throw new ValidationException(
                        $root,
                        null,
                        $findingId,
                        'finding-classify --from-proposal takes triage from the proposal; do not combine it with --' . $option,
                    );
                }
            }
            $expected = null;
            if ($classificationValue !== null && trim($classificationValue) !== '') {
                $expected = LearningClassification::tryFrom($classificationValue);
                if (!$expected instanceof LearningClassification) {
                    throw new ValidationException($root, null, $findingId, 'unsupported learning classification: ' . $classificationValue);
                }
            }

            $finding = (new FindingClassifier())->classifyFromProposal(
                root: $root,
                findingId: $findingId,
                proposalId: $fromProposal,
                expected: $expected,
                taskIdPattern: $this->stringOption($parsed['options'], 'task-id-pattern'),
            );
            $this->write(json_encode(
                $this->findingIntakeResult($finding),
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            ) . "\n");

            return 0;
        }

        if ($classificationValue === null || trim($classificationValue) === '') {
            throw new ValidationException($root, null, $findingId, 'finding-classify requires learning classification argument');
        }

        $classification = LearningClassification::tryFrom($classificationValue);
        if (!$classification instanceof LearningClassification) {
            throw new ValidationException($root, null, $findingId, 'unsupported learning classification: ' . $classificationValue);
        }

        $patternKey = null;
        $validationCase = null;
        if ($classification !== LearningClassification::IGNORE) {
            $patternKey = $this->stringOption($parsed['options'], 'pattern-key');
            $given = $this->stringOption($parsed['options'], 'given');
            $when = $this->stringOption($parsed['options'], 'when');
            $then = $this->stringOption($parsed['options'], 'then');
            $missingOptions = [];
            foreach ([
                '--pattern-key' => $patternKey,
                '--given' => $given,
                '--when' => $when,
                '--then' => $then,
            ] as $label => $value) {
                if ($value === null) {
                    $missingOptions[] = $label;
                }
            }
            if ($missingOptions !== []) {
                throw new ValidationException(
                    $root,
                    null,
                    $findingId,
                    'finding-classify missing required options: ' . implode(', ', $missingOptions),
                );
            }
            if ($patternKey === null || $given === null || $when === null || $then === null) {
                throw new ValidationException($root, null, $findingId, 'finding-classify promotion metadata is incomplete');
            }

            $validationCase = new ValidationCase($given, $when, $then);
        }

        $finding = (new FindingClassifier())->classify(
            root: $root,
            findingId: $findingId,
            classification: $classification,
            patternKey: $patternKey,
            validationCase: $validationCase,
            taskIdPattern: $this->stringOption($parsed['options'], 'task-id-pattern'),
        );

        $this->write(json_encode(
            $this->findingIntakeResult($finding),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ) . "\n");

        return 0;
    }

    /**
     * Allocate a fresh finding ID.
     *
     * Findings never had an allocator: every writer read the directory it could
     * see and picked the next number, which is unique only for a writer who can
     * see every other writer. Printing an ID is the smallest primitive that
     * removes the guess, so nothing has to hand-pick a suffix again.
     *
     * @param list<string> $tokens
     */
    private function findingIdCommand(array $tokens): int
    {
        // Deliberately no root lookup: allocating an ID needs no learning
        // repository, and requiring one would make the command unusable in the
        // moment it is most useful - before the first finding exists.
        $parsed = $this->parseOptions($tokens);
        if ($parsed['arguments'] !== []) {
            throw new InvalidArgumentException('finding-id takes no arguments');
        }

        $this->write((new RecordIdGenerator())->generate('finding') . "\n");

        return 0;
    }

    /**
     * @param list<string> $tokens
     */
    private function findingTransitionCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        $findingId = $parsed['arguments'][0] ?? null;
        $statusVal = $parsed['arguments'][1] ?? null;
        $actor = $this->stringOption($parsed['options'], 'by');

        if ($findingId === null || trim($findingId) === '') {
            throw new ValidationException($root, null, null, 'finding-transition requires finding ID argument');
        }
        if ($statusVal === null || trim($statusVal) === '') {
            throw new ValidationException($root, null, null, 'finding-transition requires target status argument');
        }
        if ($actor === null || trim($actor) === '') {
            throw new ValidationException($root, null, null, 'finding-transition requires --by actor option');
        }

        $status = FindingStatus::tryFrom($statusVal);
        if ($status === null) {
            throw new ValidationException($root, null, null, 'unsupported status: ' . $statusVal);
        }

        $reason = $this->stringOption($parsed['options'], 'reason');
        if (($reason === null || trim($reason) === '') && in_array($status, [FindingStatus::ARCHIVED, FindingStatus::SUPERSEDED], true)) {
            $this->writeError('Note: ' . $status->value . ' without --reason; the record will not say why the finding left the backlog.' . "\n");
        }

        $manager = new FindingTransitionManager();
        $taskIdPattern = $this->stringOption($parsed['options'], 'task-id-pattern');
        $manager->transition(
            $root,
            $findingId,
            $status,
            $actor,
            $this->stringOption($parsed['options'], 'conclusion'),
            $reason,
            $taskIdPattern,
            $this->revisionOption($parsed['options'], $root),
        );

        $path = $manager->resolveFindingPath($findingId, $root);
        $validator = $taskIdPattern === null
            ? new FindingValidator()
            : new FindingValidator(taskIdPattern: $taskIdPattern);
        $finding = $validator->validateFile($path);
        $this->write(json_encode(
            $this->findingIntakeResult($finding),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ) . "\n");

        return 0;
    }

    /**
     * @return array{
     *     id: string,
     *     path?: string,
     *     status: string,
     *     validation_status: string,
     *     classification: ?string,
     *     available_actions: list<array{id: non-empty-string, requires: list<non-empty-string>}>
     * }
     */
    private function findingIntakeResult(Finding $finding, ?string $path = null): array
    {
        $result = ['id' => $finding->id];
        if ($path !== null) {
            $result['path'] = $path;
        }

        return [
            ...$result,
            ...$this->findingIntakeProjector->project($finding)->toArray(),
        ];
    }

    /**
     * @param list<string> $tokens
     */
    private function proposalApproveCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        $proposalId = $parsed['arguments'][0] ?? null;
        $actor = $this->stringOption($parsed['options'], 'by');

        if ($proposalId === null || trim($proposalId) === '') {
            throw new ValidationException($root, null, null, 'proposal-approve requires proposal ID argument');
        }
        if ($actor === null || trim($actor) === '') {
            throw new ValidationException($root, null, null, 'proposal-approve requires --by actor option');
        }

        (new ProposalTransitionManager())->approve($root, $proposalId, $actor, $this->revisionOption($parsed['options'], $root));
        $this->write(sprintf("Approved proposal: %s\n", $proposalId));

        return 0;
    }

    /**
     * @param list<string> $tokens
     */
    private function proposalRejectCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        $proposalId = $parsed['arguments'][0] ?? null;
        $actor = $this->stringOption($parsed['options'], 'by');
        $reason = $this->stringOption($parsed['options'], 'reason');

        if ($proposalId === null || trim($proposalId) === '') {
            throw new ValidationException($root, null, null, 'proposal-reject requires proposal ID argument');
        }
        if ($actor === null || trim($actor) === '') {
            throw new ValidationException($root, null, null, 'proposal-reject requires --by actor option');
        }
        if ($reason === null || trim($reason) === '') {
            throw new ValidationException($root, null, null, 'proposal-reject requires --reason option');
        }

        (new ProposalTransitionManager())->reject($root, $proposalId, $actor, $reason, $this->revisionOption($parsed['options'], $root));
        $this->write(sprintf("Rejected proposal: %s\n", $proposalId));

        return 0;
    }

    /**
     * @param list<string> $tokens
     */
    private function proposalAcknowledgeCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        $proposalId = $parsed['arguments'][0] ?? null;
        $actor = $this->stringOption($parsed['options'], 'by');
        $reason = $this->stringOption($parsed['options'], 'reason');

        if ($proposalId === null || trim($proposalId) === '') {
            throw new ValidationException($root, null, null, 'proposal-acknowledge requires proposal ID argument');
        }
        if ($actor === null || trim($actor) === '') {
            throw new ValidationException($root, null, null, 'proposal-acknowledge requires --by actor option');
        }
        if ($reason === null || trim($reason) === '') {
            throw new ValidationException($root, null, null, 'proposal-acknowledge requires --reason option');
        }

        (new ProposalTransitionManager())->acknowledge($root, $proposalId, $actor, $reason, $this->revisionOption($parsed['options'], $root));
        $this->write(sprintf("Acknowledged proposal: %s\n", $proposalId));

        return 0;
    }

    /**
     * @param list<string> $tokens
     */
    private function proposalMarkAppliedCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        $proposalId = $parsed['arguments'][0] ?? null;
        $actor = $this->stringOption($parsed['options'], 'by');
        $commit = $this->stringOption($parsed['options'], 'commit');
        $validation = $this->stringOption($parsed['options'], 'validation');

        if ($proposalId === null || trim($proposalId) === '') {
            throw new ValidationException($root, null, null, 'proposal-mark-applied requires proposal ID argument');
        }
        if ($actor === null || trim($actor) === '') {
            throw new ValidationException($root, null, null, 'proposal-mark-applied requires --by actor option');
        }
        if ($commit === null || trim($commit) === '') {
            throw new ValidationException($root, null, null, 'proposal-mark-applied requires --commit option');
        }
        if ($validation === null || trim($validation) === '') {
            throw new ValidationException($root, null, null, 'proposal-mark-applied requires --validation file option');
        }

        (new ProposalTransitionManager())->apply($root, $proposalId, $actor, $commit, $validation);
        $this->write(sprintf("Marked proposal applied: %s\n", $proposalId));

        return 0;
    }

    /**
     * @param list<string> $tokens
     */
    private function proposalRetireCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        $proposalId = $parsed['arguments'][0] ?? null;
        $actor = $this->stringOption($parsed['options'], 'by');
        $reason = $this->stringOption($parsed['options'], 'reason');
        $supersededBy = $this->stringOption($parsed['options'], 'superseded-by');

        if ($proposalId === null || trim($proposalId) === '') {
            throw new ValidationException($root, null, null, 'proposal-retire requires proposal ID argument');
        }
        if ($actor === null || trim($actor) === '') {
            throw new ValidationException($root, null, null, 'proposal-retire requires --by actor option');
        }
        if ($reason === null || trim($reason) === '') {
            throw new ValidationException($root, null, null, 'proposal-retire requires --reason option');
        }

        $deactivated = (new ProposalTransitionManager())->retire(
            $root,
            $proposalId,
            $actor,
            $reason,
            $supersededBy,
            $this->stringOption($parsed['options'], 'active-constraints-dir'),
        );
        $this->write(sprintf("Retired proposal: %s\n", $proposalId));
        foreach ($deactivated as $manifestPath) {
            $this->write(sprintf("Deactivated constraint manifest: %s\n", $manifestPath));
        }

        return 0;
    }

    /**
     * @param list<string> $tokens
     */
    private function proposalReanchorCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        $sourceRef = $parsed['arguments'][0] ?? $this->stringOption($parsed['options'], 'target');
        $actor = $this->stringOption($parsed['options'], 'by');
        $reason = $this->stringOption($parsed['options'], 'reason');
        $autoRaw = $parsed['options']['auto'] ?? false;
        $isAuto = $autoRaw === true || (is_string($autoRaw) && trim($autoRaw) !== '');
        if (is_string($autoRaw) && trim($autoRaw) !== '' && $sourceRef === null) {
            $sourceRef = trim($autoRaw);
        }

        if ($isAuto) {
            $actor ??= 'auto-reanchor';
            $reason ??= 'Automated re-anchor: target file changed, anchored guidance content demonstrably identical';

            $repaired = (new ProposalTransitionManager())->autoReanchor($root, $sourceRef, $actor, $reason);
            if ($repaired === []) {
                $this->write(sprintf(
                    "All applied guidance proofs are already up to date%s.\n",
                    $sourceRef !== null ? ' for ' . $sourceRef : '',
                ));
            } else {
                $this->write(sprintf(
                    "Automatically re-anchored %d applied guidance proof(s)%s: %s\n",
                    count($repaired),
                    $sourceRef !== null ? ' for ' . $sourceRef : '',
                    implode(', ', $repaired),
                ));
            }

            return 0;
        }

        if ($sourceRef === null || trim($sourceRef) === '') {
            throw new ValidationException($root, null, null, 'proposal-reanchor requires the target source ref argument (or use --auto)');
        }
        if ($actor === null || trim($actor) === '') {
            throw new ValidationException($root, null, null, 'proposal-reanchor requires --by actor option');
        }
        if ($reason === null || trim($reason) === '') {
            throw new ValidationException($root, null, null, 'proposal-reanchor requires --reason option');
        }

        $supersessions = [];
        foreach ($this->stringOptions($parsed['options'], 'supersede') as $pair) {
            $parts = explode('=', $pair, 2);
            if (count($parts) !== 2 || trim($parts[0]) === '' || trim($parts[1]) === '') {
                throw new ValidationException($root, null, null, 'proposal-reanchor --supersede expects <superseded-proposal-id>=<replacement-proposal-id>');
            }
            $supersessions[trim($parts[0])] = trim($parts[1]);
        }

        $repaired = (new ProposalTransitionManager())->reanchorTarget($root, $sourceRef, $actor, $reason, $supersessions);
        $this->write(sprintf(
            "Re-anchored applied guidance proofs for %s: %s\n",
            $sourceRef,
            $repaired === [] ? 'none' : implode(', ', $repaired),
        ));
        foreach ($supersessions as $supersededId => $replacementId) {
            $this->write(sprintf("Retired superseded proof %s in favour of %s\n", $supersededId, $replacementId));
        }

        return 0;
    }

    /**
     * Analyze workflow evolution, proposal lifecycle outcomes, and consolidation metrics.
     *
     * @param list<string> $tokens
     */
    private function corpusAnalyzeCommand(array $tokens): int
    {
        $parsed = $this->parseOptions($tokens);
        $root = $this->pathResolver->resolve($this->stringOption($parsed['options'], 'root'));
        $format = $this->stringOption($parsed['options'], 'format') ?? 'text';

        $result = (new CorpusAnalyticsService())->analyze($root);

        if ($format === 'json') {
            $this->write(json_encode($result->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        } else {
            $this->write($result->toText() . "\n");
        }

        return 0;
    }

    private function helpCommand(): int
    {
        $this->write(
            "Usage: agent-learning <command> [options]\n\n"
            . "Commands:\n"
            . "  validate             Validate findings, proposals, and decision history.\n"
            . "  prepare              Build consolidation input for selected validated findings and print the owner-backed next step.\n"
            . "  proposal-validate    Validate one proposal against known findings.\n"
            . "  proposal-import      Import a consolidation result file as a candidate proposal.\n"
            . "  constraint-export    Export generation package files for a constraint proposal and print the owner-backed next step.\n"
            . "  constraint-activate  Write an active constraint manifest from an approved/applied proposal.\n"
            . "  constraint-loop      Export, apply, and activate a generated constraint proposal.\n"
            . "  guidance-evaluate    Project recall usage events and create reviewable candidate proposals.\n"
            . "  guidance-consistency Read-only: list missing paths and duplicated wording in guidance files (--source GLOB repeatable, --project-root, --format text|markdown|json, --limit N).\n"
            . "  dream                Audit immutable evidence and render a deterministic guidance-maintenance review queue.\n"
            . "  history-rebuild      Explicitly write compact active-guidance and chronicle projections.\n"
            . "  history-status       Fail when compact history projections are missing, corrupt, or stale.\n"
            . "  history-compact      Store history/recall-selections.jsonl as one record per compilation, without losing an event (--dry-run previews).\n"
            . "  migrate              Bring the records of an earlier version to the current format (--check only says what would change, and exits 1).\n"
            . "  overview             List every finding, proposal and LearningNote with what it waits for; read-only.\n"
            . "  show                 Show one finding, proposal or LearningNote in full: links, facts, possible decisions and its revision; read-only.\n"
            . "  backlog              List validated findings not yet consolidated; exits non-zero while any remain.\n"
            . "  proposal-queue       List candidate/approved proposals with deterministic review facts; read-only, never recommends.\n"
            . "  finding-queue        List backlog findings with deterministic review facts; read-only, never recommends.\n"
            . "  finding-reconcile    Consolidate validated findings whose proposals all reached a terminal decision (--dry-run to preview).\n"
            . "  finding-create       Create one validated Finding through the owner schema.\n"
            . "  finding-capture      Capture an unverified human report as a candidate Finding.\n"
            . "  finding-classify     Classify a captured Finding for reusable-learning promotion.\n"
            . "  finding-id           Allocate a collision-resistant finding ID.\n"
            . "  finding-transition   Transition a finding to a new state.\n"
            . "  proposal-approve     Approve a candidate proposal.\n"
            . "  proposal-reject      Reject a candidate proposal.\n"
            . "  proposal-acknowledge Formally close a candidate NO_DURABLE_LEARNING proposal without approving or rejecting it.\n"
            . "  proposal-mark-applied Mark an approved proposal as applied externally.\n"
            . "  proposal-retire      Retire an applied proposal once its target fully captures the change; also deactivates the constraint manifest it sourced (rerun on a retired proposal to remove a stale one).\n"
            . "  proposal-reanchor    Re-pin every applied memory/skill proof on target file(s) after legitimate changes (--auto for automated verification of unchanged guidance).\n"
            . "  corpus-analyze       Analyze workflow evolution, proposal lifecycle outcomes, and consolidation metrics.\n\n"
            . "Options:\n"
            . "  --auto                   Automatically verify semantic satisfaction and re-anchor without manual supersession.\n"
            . "  --root PATH              Learning root or project root. Defaults to auto-discovery.\n"
            . "  --task-id-pattern REGEX  Override finding task id validation.\n"
            . "  --finding ID             Finding id selector for prepare. Repeatable.\n"
            . "  --id ID                  Optional explicit ID for finding-create or finding-capture.\n"
            . "  --task ID                Task id for finding-create/finding-capture or selector for prepare. Repeatable.\n"
            . "  --ticket ID              Alias for --task when selecting findings.\n"
            . "  --session ID             Source session for finding-create; optional capture linkage.\n"
            . "  --scope PATH             Finding scope or prepare selector. Repeatable.\n"
            . "  --observation TEXT       Observed fact for finding-create or finding-capture.\n"
            . "  --hypothesis TEXT        Inferred explanation for finding-create or finding-capture.\n"
            . "  --evidence TEXT          Plain-text source summary for finding-capture.\n"
            . "  --conclusion TEXT        Validated conclusion for finding-create or candidate validation.\n"
            . "  --confidence LEVEL       low, medium, or high; capture defaults to low.\n"
            . "  --sensitivity VALUE      Explicit sensitivity; capture defaults to internal.\n"
            . "  --evidence-json JSON     Evidence object for finding-create. Repeatable.\n"
            . "  --pattern-key KEY        Reusable pattern identity for finding-classify.\n"
            . "  --from-proposal ID       For finding-classify: copy learning_decision, pattern_key and validation_case from a candidate proposal citing the finding.\n"
            . "  --given TEXT             Validation precondition for finding-classify.\n"
            . "  --when TEXT              Validation action for finding-classify.\n"
            . "  --then TEXT              Validation expectation for finding-classify.\n"
            . "  --guidance PATH          Path to an active guidance file. Repeatable.\n"
            . "  --since YYYY-MM-DD       Include findings created on or after this date.\n"
            . "  --until YYYY-MM-DD       Include findings created on or before this date.\n"
            . "  --allow-empty            Allow prepare to write a prompt with no selected findings.\n"
            . "  --probe PATH             For proposal-queue/finding-queue: measure proposed wording or conclusion against this file (repeatable, relative to the project root).\n"
            . "                           For proposal-import: refuse an ADD whose new wording already exists in this file.\n"
            . "  --max-overlap PERCENT    For proposal-import --probe: refuse at this share of 4-word phrases or more (default 50).\n"
            . "  --allow-nonempty         Make backlog informational (exit 0) instead of gating on a non-empty backlog.\n"
            . "  --proposal PATH          Proposal path for proposal-validate.\n"
            . "  --input PATH             Input file for proposal-import.\n"
            . "  --output PATH            Output file for prepare.\n"
            . "  --output-dir PATH        Output directory for constraint-export or constraint-loop.\n"
            . "  --project-root PATH      Project root used for constraint file checks and examples.\n"
            . "  --constraint-generation-dir PATH Base directory for generated constraint packages.\n"
            . "  --active-constraints-dir PATH Directory for active constraint manifests.\n"
            . "  --selection-history PATH Recall selection JSONL path for guidance-evaluate.\n"
            . "  --outcome-history PATH Guidance outcome JSONL path for guidance-evaluate and migrate.\n"
            . "  --write-candidates       Write only candidate proposal files from eligible decisions.\n"
            . "  --dry-run                For dream: render the review queue without writing candidate proposals.\n"
            . "  --report PATH            For dream: write the deterministic JSON report to PATH.\n"
            . "  --format text|json       For dream and prepare: select human or machine-readable output.\n"
            . "  --project-root PATH      For dream: resolve file-reference evidence against this project root.\n"
            . "  --review-horizon-days N  For dream: warn about candidate/validated findings older than N days (default 90).\n"
            . "  --include-runtime    For dream: include a volatile projection rebuild measurement in the JSON report.\n"
            . "  --overwrite              Allow constraint-activate to replace an existing manifest.\n"
            . "  --approve-candidate      Allow constraint-loop to approve a candidate proposal before applying.\n"
            . "  --manifest PATH          Manifest output path for constraint-loop or constraint-activate.\n"
            . "  --by ACTOR               Actor performing the operation.\n"
            . "  --revision SHA256        For proposal-approve, -reject, -acknowledge and finding-transition: refuse when the record is no longer the one \`show\` printed.\n"
            . "  --reason REASON          Reason for proposal rejection, retirement or acknowledgement, and for a finding-transition (recorded on the finding).\n"
            . "  --superseded-by ID       Applied active constraint that can retire approved duplicate guidance.\n"
            . "  --commit COMMIT          Commit hash or pull request reference.\n"
            . "  --validation PATH        Path to validation evidence JSON file.\n"
        );

        return 0;
    }

    private function unknownCommand(string $command): int
    {
        $this->writeError('Unknown command: ' . $command . "\n");
        $this->helpCommand();

        return 1;
    }

    /**
     * @return array<string, Finding>
     */
    private function validateFindings(string $root, ?string $taskIdPattern): array
    {
        return (new LearningRepositoryValidator($this->findingLifecycle))->validateFindings($root, $taskIdPattern);
    }

    private function resolveProposalPath(string $proposalPath, string $root): string
    {
        if (is_file($proposalPath)) {
            return $proposalPath;
        }

        foreach (['candidate', 'approved', 'rejected', 'applied'] as $statusDirectory) {
            $candidate = $root . '/proposals/' . $statusDirectory . '/' . $proposalPath;
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        throw new ValidationException($proposalPath, null, null, 'proposal file does not exist');
    }

    private function resolveProposalPathOrId(string $proposal, string $root): string
    {
        if (is_file($proposal) || str_ends_with($proposal, '.json')) {
            return $this->resolveProposalPath($proposal, $root);
        }

        return (new ProposalTransitionManager())->resolveProposalPath($proposal, $root);
    }

    private function resolveHistoryPath(string $root, string $path): string
    {
        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\\/]/', $path) === 1) {
            return $path;
        }

        return $root . '/' . ltrim($path, '/');
    }

    /**
     * @param list<string> $tokens
     *
     * @return array{options: array<string, bool|string|list<string>>, arguments: list<string>}
     */
    private function parseOptions(array $tokens): array
    {
        $options = [];
        $arguments = [];
        $count = count($tokens);
        for ($index = 0; $index < $count; $index++) {
            $token = $tokens[$index];
            if (!str_starts_with($token, '--')) {
                $arguments[] = $token;
                continue;
            }

            $option = substr($token, 2);
            $equalsPosition = strpos($option, '=');
            if ($equalsPosition !== false) {
                $this->addOption($options, substr($option, 0, $equalsPosition), substr($option, $equalsPosition + 1));
                continue;
            }

            $next = $tokens[$index + 1] ?? null;
            if ($next !== null && !str_starts_with($next, '--')) {
                $this->addOption($options, $option, $next);
                $index++;
                continue;
            }

            $this->addOption($options, $option, true);
        }

        return ['options' => $options, 'arguments' => $arguments];
    }

    /**
     * The revision a decision is bound to. An empty one, for example from an unset shell variable, must not turn the
     * check off.
     *
     * @param array<string, bool|string|list<string>> $options
     */
    private function revisionOption(array $options, string $root): ?string
    {
        $revision = $this->stringOption($options, 'revision');
        if ($revision === null && array_key_exists('revision', $options)) {
            throw new ValidationException($root, null, null, '--revision requires the revision that show printed');
        }

        return $revision;
    }

    /**
     * @param array<string, bool|string|list<string>> $options
     */
    private function stringOption(array $options, string $name): ?string
    {
        $value = $options[$name] ?? null;
        if (is_array($value)) {
            $value = $value[count($value) - 1] ?? null;
        }
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        return $value;
    }

    /**
     * @param array<string, bool|string|list<string>> $options
     */
    private function positiveIntOption(array $options, string $name, int $default): int
    {
        $value = $this->stringOption($options, $name);
        if ($value === null) {
            return $default;
        }
        if (preg_match('/^[1-9][0-9]*$/', $value) !== 1) {
            throw new ValidationException('', null, null, '--' . $name . ' requires a positive integer');
        }

        return (int)$value;
    }

    /**
     * @param array<string, bool|string|list<string>> $options
     *
     * @return list<string>
     */
    private function stringOptions(array $options, string $name): array
    {
        $value = $options[$name] ?? null;
        if ($value === null || $value === true) {
            return [];
        }
        if (is_string($value)) {
            return trim($value) === '' ? [] : [$value];
        }
        if (!is_array($value)) {
            return [];
        }

        $values = [];
        foreach ($value as $item) {
            if (trim($item) !== '') {
                $values[] = $item;
            }
        }

        return $values;
    }

    /**
     * @param array<string, bool|string|list<string>> $options
     *
     * @return list<array<string, mixed>>
     */
    private function findingEvidence(array $options, string $root): array
    {
        $evidence = [];
        foreach ($this->stringOptions($options, 'evidence-json') as $index => $encoded) {
            try {
                $decoded = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                throw new ValidationException(
                    $root,
                    null,
                    null,
                    'finding-create --evidence-json #' . ($index + 1) . ' is malformed JSON: ' . $exception->getMessage(),
                );
            }
            if (!is_array($decoded) || array_is_list($decoded)) {
                throw new ValidationException(
                    $root,
                    null,
                    null,
                    'finding-create --evidence-json #' . ($index + 1) . ' must be a JSON object',
                );
            }
            foreach (array_keys($decoded) as $key) {
                if (!is_string($key)) {
                    throw new ValidationException(
                        $root,
                        null,
                        null,
                        'finding-create --evidence-json #' . ($index + 1) . ' must use string object keys',
                    );
                }
            }

            /** @var array<string, mixed> $decoded */
            $evidence[] = $decoded;
        }

        return $evidence;
    }

    /**
     * @param array<string, bool|string|list<string>> $options
     */
    private function boolOption(array $options, string $name): bool
    {
        return ($options[$name] ?? false) === true;
    }

    /**
     * @param array<string, bool|string|list<string>> $options
     * @param bool|string                             $value
     */
    private function addOption(array &$options, string $name, bool|string $value): void
    {
        $existing = $options[$name] ?? null;
        if ($existing === null) {
            $options[$name] = $value;

            return;
        }

        $values = [];
        if (is_array($existing)) {
            $values = $existing;
        } elseif (is_string($existing)) {
            $values[] = $existing;
        }

        if (is_string($value)) {
            $values[] = $value;
            $options[$name] = $values;

            return;
        }

        $options[$name] = true;
    }

    /**
     * The selection as prepare arguments, so a printed re-prepare selects the same Findings.
     *
     * @return list<string>
     */
    private function selectorArguments(FindingSelection $selection): array
    {
        $arguments = [];
        foreach ($selection->findingIds as $findingId) {
            $arguments = [...$arguments, '--finding', $findingId];
        }
        foreach ($selection->taskIds as $taskId) {
            $arguments = [...$arguments, '--task', $taskId];
        }
        foreach ($selection->scopes as $scope) {
            $arguments = [...$arguments, '--scope', $scope];
        }
        if ($selection->since instanceof DateTimeImmutable) {
            $arguments = [...$arguments, '--since', $selection->since->format('Y-m-d')];
        }
        if ($selection->until instanceof DateTimeImmutable) {
            $arguments = [...$arguments, '--until', $selection->until->format('Y-m-d')];
        }

        return $arguments;
    }

    /**
     * @param array<string, bool|string|list<string>> $options
     * @param list<string>                            $arguments
     */
    private function findingSelection(array $options, array $arguments, string $root): FindingSelection
    {
        $taskIds = $this->uniqueStrings([
            ...$this->stringOptions($options, 'task'),
            ...$this->stringOptions($options, 'ticket'),
        ]);
        if ($taskIds === [] && isset($arguments[0]) && trim($arguments[0]) !== '') {
            $taskIds[] = $arguments[0];
        }

        return new FindingSelection(
            $this->uniqueStrings($this->stringOptions($options, 'finding')),
            $taskIds,
            $this->uniqueStrings($this->stringOptions($options, 'scope')),
            $this->dateOption($options, 'since', $root),
            $this->dateOption($options, 'until', $root),
        );
    }

    /**
     * @param list<string> $values
     *
     * @return list<non-empty-string>
     */
    private function uniqueStrings(array $values): array
    {
        $seen = [];
        $unique = [];
        foreach ($values as $value) {
            $value = trim($value);
            if ($value === '' || isset($seen[$value])) {
                continue;
            }
            $seen[$value] = true;
            $unique[] = $value;
        }

        return $unique;
    }

    /**
     * @param array<string, bool|string|list<string>> $options
     */
    private function dateOption(array $options, string $name, string $root): ?DateTimeImmutable
    {
        $value = $this->stringOption($options, $name);
        if ($value === null) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date instanceof DateTimeImmutable) {
            throw new ValidationException($root, null, null, 'malformed date option --' . $name . ': ' . $value);
        }

        return $date;
    }

    /**
     * @param array<string, Finding> $findingsById
     *
     * @return list<Finding>
     */
    private function selectFindings(array $findingsById, FindingSelection $selection): array
    {
        ksort($findingsById);
        $selected = [];
        foreach ($findingsById as $finding) {
            if ($finding->status !== FindingStatus::VALIDATED || $finding->validationStatus !== 'validated') {
                continue;
            }
            if (!$this->matchesSelection($finding, $selection)) {
                continue;
            }
            $selected[$finding->id] = $finding;
        }

        return array_values($selected);
    }

    private function matchesSelection(Finding $finding, FindingSelection $selection): bool
    {
        $hasIdentitySelector = $selection->findingIds !== [] || $selection->taskIds !== [] || $selection->scopes !== [];
        $matchesIdentitySelector = !$hasIdentitySelector
            || in_array($finding->id, $selection->findingIds, true)
            || in_array($finding->taskId, $selection->taskIds, true)
            || $this->scopeMatches($finding->scope, $selection->scopes);
        if (!$matchesIdentitySelector) {
            return false;
        }

        $createdAt = DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $finding->createdAt);
        if (!$createdAt instanceof DateTimeImmutable) {
            return false;
        }
        if ($selection->since instanceof DateTimeImmutable && $createdAt < $selection->since) {
            return false;
        }
        if ($selection->until instanceof DateTimeImmutable && $createdAt > $selection->until->setTime(23, 59, 59)) {
            return false;
        }

        return true;
    }

    /**
     * @param list<string> $findingScopes
     * @param list<string> $selectedScopes
     */
    private function scopeMatches(array $findingScopes, array $selectedScopes): bool
    {
        foreach ($selectedScopes as $selectedScope) {
            foreach ($findingScopes as $findingScope) {
                if ($findingScope === $selectedScope || str_starts_with($findingScope, rtrim($selectedScope, '/') . '/')) {
                    return true;
                }
            }
        }

        return false;
    }

    private function appendConsolidationAddendum(string $prompt, string $root): string
    {
        $templatePath = $root . '/templates/consolidation-prompt.md';
        if (!is_file($templatePath) || filesize($templatePath) === 0) {
            return $prompt;
        }

        $addendum = file_get_contents($templatePath);
        if ($addendum === false) {
            throw new ValidationException($templatePath, null, null, 'cannot read consolidation prompt addendum');
        }

        return rtrim($prompt) . "\n\n---\n\n" . trim($addendum) . "\n";
    }

    private function dreamReport(DreamRunResult $result, HistoryProjection $projection, ?int $projectionRuntimeMilliseconds): string
    {
        $report = new \stdClass();
        $report->schema_version = '1.0';
        $report->report_type = 'agent-learning-dream';
        $report->evaluated_guidance_count = $result->evaluatedGuidanceCount;
        $report->warnings = array_map(static function (DreamWarning $warning): \stdClass {
            $item = new \stdClass();
            $item->code = $warning->code;
            $item->message = $warning->message;
            $item->evidence_ids = $warning->evidenceIds;
            $item->remediation = $warning->remediation;

            return $item;
        }, $result->warnings);
        $report->decisions = array_map(fn (EvolutionDecision $decision): \stdClass => $this->dreamDecision($decision), $result->decisions);
        $report->suppressed_decisions = array_map(fn (EvolutionDecision $decision): \stdClass => $this->dreamDecision($decision), $result->suppressedDecisions);
        $metrics = new \stdClass();
        $metrics->selected_guidance_count = $result->metrics->selectedGuidanceCount;
        $metrics->explicit_outcome_count = $result->metrics->explicitOutcomeCount;
        $metrics->outcome_completeness_rate = $result->metrics->outcomeCompletenessRate;
        $metrics->candidate_queue_count = $result->metrics->candidateQueueCount;
        $metrics->oldest_candidate_age_days = $result->metrics->oldestCandidateAgeDays;
        $metrics->stale_candidate_count = $result->metrics->staleCandidateCount;
        $metrics->stale_candidate_rate = $result->metrics->staleCandidateRate;
        $metrics->suppressed_decision_count = $result->metrics->suppressedDecisionCount;
        $metrics->duplicate_decision_count = $result->metrics->duplicateDecisionCount;
        $metrics->reviewable_decision_count = $result->metrics->reviewableDecisionCount;
        $metrics->median_finding_to_decision_hours = $result->metrics->medianFindingToDecisionHours;
        $metrics->active_guidance_by_tier = $result->metrics->activeGuidanceByTier;
        $metrics->outcome_signals = $result->metrics->outcomeSignals;
        $report->metrics = $metrics;
        $historyProjection = new \stdClass();
        $historyProjection->schema_version = '1.0';
        $historyProjection->source_digest = $projection->inputDigest;
        $historyProjection->active_guidance_record_count = $projection->activeGuidanceRecordCount;
        $historyProjection->archived_record_count = $projection->archivedRecordCount;
        $historyProjection->files_read = count($projection->sourceFiles);
        $historyProjection->bytes_read = $projection->sourceBytes;
        $historyProjection->projection_bytes = $projection->projectionBytes();
        $historyProjection->compression_ratio = $projection->compressionRatio();
        $historyProjection->rebuild_runtime_milliseconds = $projectionRuntimeMilliseconds;
        $report->history_projection = $historyProjection;
        $report->remaining_uncertainty = $result->remainingUncertainty;

        return json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }

    private function dreamDecision(EvolutionDecision $decision): \stdClass
    {
        $item = new \stdClass();
        $item->decision_key = $decision->stableKey();
        $item->type = $decision->type->value;
        $item->guidance_id = $decision->guidanceId;
        $item->source_tier = $decision->sourceTier->value;
        $item->target_tier = $decision->targetTier?->value;
        $item->evidence_event_count = count($decision->evidenceEventIds);
        $item->evidence_event_ids = $this->boundedStrings($decision->evidenceEventIds);
        $item->independent_task_count = count($decision->independentTaskIds);
        $item->independent_task_ids = $this->boundedStrings($decision->independentTaskIds);
        $item->reason = $decision->reason;
        $item->remaining_uncertainty = $decision->remainingUncertainty;
        $item->source_finding_count = count($decision->sourceFindings);
        $item->source_findings = $this->boundedStrings($decision->sourceFindings);
        $item->proposal_action = $decision->proposalAction?->value;
        $item->old_text = $decision->oldText;
        $item->new_text = $decision->newText;

        return $item;
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private function boundedStrings(array $values): array
    {
        sort($values);

        return array_slice($values, 0, 20);
    }

    private function writeDreamReport(string $path, string $report): void
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new ValidationException($path, null, null, 'cannot create dream report directory');
        }
        if (file_put_contents($path, $report) === false) {
            throw new ValidationException($path, null, null, 'cannot write dream report');
        }
    }

    /**
     * @param list<string> $written
     */
    private function dreamTextReport(DreamRunResult $result, HistoryProjection $projection, ?string $reportPath, array $written, bool $dryRun): string
    {
        $lines = [
            'Dream maintenance review',
            'Evaluated guidance: ' . $result->evaluatedGuidanceCount,
            'Warnings: ' . count($result->warnings),
            'Review decisions: ' . count($result->decisions),
            'Suppressed unchanged decisions: ' . count($result->suppressedDecisions),
            // Coverage, not completeness: judgements are sparse by design and an
            // unjudged selection is neutral. Printed so a reader can still tell a
            // repository with real usefulness evidence from one with none.
            'Outcome coverage: ' . $result->metrics->explicitOutcomeCount . '/' . $result->metrics->selectedGuidanceCount
                . ' selected guidance judged'
                . ($result->metrics->selectedGuidanceCount === 0 ? '' : ' (' . round(($result->metrics->outcomeCompletenessRate ?? 0.0) * 100) . '%)'),
            'History projection: active=' . $projection->activeGuidanceRecordCount . ' archived=' . $projection->archivedRecordCount . ' files=' . count($projection->sourceFiles) . ' bytes=' . $projection->sourceBytes,
        ];
        foreach ($result->warnings as $warning) {
            $evidenceIds = array_slice($warning->evidenceIds, 0, 5);
            $suffix = count($warning->evidenceIds) > count($evidenceIds) ? ', …' : '';
            $lines[] = '- warning ' . $warning->code . ': ' . $warning->message . ' [' . implode(', ', $evidenceIds) . $suffix . ']';
        }
        foreach ($result->decisions as $decision) {
            $lines[] = '- ' . $decision->type->value . ' ' . $decision->guidanceId . ': ' . $decision->reason;
        }
        if ($reportPath !== null) {
            $lines[] = 'Report: ' . $reportPath;
        }
        if ($dryRun) {
            $lines[] = 'Dry run: no candidate proposals were written.';
        } elseif ($written !== []) {
            $lines[] = 'Candidate proposals written: ' . implode(', ', $written);
        }
        $lines[] = 'Uncertainty: ' . $result->remainingUncertainty;

        return implode("\n", $lines) . "\n";
    }

    private function write(string $message): void
    {
        fwrite(STDOUT, $message);
    }

    private function writeError(string $message): void
    {
        fwrite(STDERR, $message);
    }
}
