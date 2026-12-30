<?php

declare(strict_types=1);

namespace voku\AgentLearning;

use JsonException;

final class LearningRootResolver
{
    private const string DEFAULT_LEARNING_ROOT = '.agent-loop/learning';

    public function resolve(?string $root = null, ?string $startDirectory = null): LearningRootConfig
    {
        return $this->resolveWithOverrides(new CliOverrides(root: $root), $startDirectory);
    }

    public function resolveWithOverrides(CliOverrides $overrides, ?string $startDirectory = null): LearningRootConfig
    {
        $learningRoot = $overrides->root !== null && trim($overrides->root) !== ''
            ? $this->resolveExplicit($overrides->root)
            : $this->discover($startDirectory);
        $config = $this->loadConfig($learningRoot);

        return new LearningRootConfig(
            $learningRoot,
            $this->projectRoot($learningRoot, $overrides->projectRoot, $config),
            $this->configuredPath($learningRoot, $overrides->constraintGenerationDirectory, $config, 'constraint_generation_dir', 'constraint-generation'),
            $this->configuredPath($learningRoot, $overrides->activeConstraintsDirectory, $config, 'active_constraints_dir', 'constraints/active'),
        );
    }

    /**
     * Every directory whose `*.json` files voku/agent-recall-compiler selects as active
     * constraint manifests: the configured (or overridden) directory, `constraints/active`
     * and `constraints`. Resolving them never requires the project root to exist, so
     * retirement can deactivate a constraint whose project was moved or removed.
     *
     * @return list<string>
     */
    public function activeConstraintDirectories(string $root, ?string $override = null): array
    {
        $learningRoot = $this->resolveExplicit($root);
        $config = $this->loadConfig($learningRoot);
        $directories = [
            $this->configuredPath($learningRoot, $override, $config, 'active_constraints_dir', 'constraints/active'),
            $learningRoot . '/constraints/active',
            $learningRoot . '/constraints',
        ];

        return array_values(array_unique($directories));
    }

    /**
     * The learning root of a project that has recorded nothing yet: its place is missing or empty, while the project
     * already has an `.agent-loop` directory. Null when a root was found, or when nothing says that this is a project:
     * a path without records is then more likely a wrong path, so it stays an error.
     */
    public function unusedLearningRoot(?string $root = null, ?string $startDirectory = null): ?string
    {
        if ($root !== null && trim($root) !== '') {
            $path = rtrim(str_replace('\\', '/', $root), '/');
            if (str_ends_with('/' . $path, '/' . self::DEFAULT_LEARNING_ROOT) && is_dir(dirname($path)) && $this->isEmptyPlace($path)) {
                return $path;
            }

            return is_dir($path) && $this->locate($path) === null ? $this->unusedIn($path) : null;
        }
        if ($this->search($startDirectory) !== null) {
            return null;
        }
        foreach ($this->directoriesUpwards($startDirectory) as $directory) {
            $unused = $this->unusedIn($directory);
            if ($unused !== null) {
                return $unused;
            }
        }

        return null;
    }

    private function unusedIn(string $projectDirectory): ?string
    {
        if (!is_dir($projectDirectory . '/.agent-loop')) {
            return null;
        }
        $path = $this->configuredLearningRootFromInitJson($projectDirectory) ?? $projectDirectory . '/' . self::DEFAULT_LEARNING_ROOT;

        return $this->isEmptyPlace($path) ? $path : null;
    }

    private function isEmptyPlace(string $path): bool
    {
        return !file_exists($path) || (is_dir($path) && array_diff((array) scandir($path), ['.', '..', '.derived']) === []);
    }

    private function discover(?string $startDirectory): string
    {
        return $this->search($startDirectory)
            ?? throw new ValidationException($startDirectory ?? (string) getcwd(), null, null, 'cannot find .agent-loop/learning root; pass --root for an explicit learning root');
    }

    /** The learning root of the nearest project at or above the start directory. */
    private function search(?string $startDirectory): ?string
    {
        foreach ($this->directoriesUpwards($startDirectory) as $directory) {
            $found = $this->projectLearningRoot($directory);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /** @return list<string> */
    private function directoriesUpwards(?string $startDirectory): array
    {
        $start = $startDirectory ?? getcwd();
        if ($start === false || $start === '') {
            throw new ValidationException('.', null, null, 'cannot determine current working directory');
        }
        $directory = $this->normalizeExistingDirectory($start);
        $directories = [$directory];
        while (dirname($directory) !== $directory) {
            $directory = dirname($directory);
            $directories[] = $directory;
        }

        return $directories;
    }

    private function resolveExplicit(string $root): string
    {
        return $this->locate($root) ?? throw new ValidationException($root, null, null, 'directory is not an agent-learning root');
    }

    /** A learning root itself, or the one of a project directory. */
    private function locate(string $root): ?string
    {
        $directory = $this->normalizeExistingDirectory($root);

        return $this->isLearningRoot($directory) ? $directory : $this->projectLearningRoot($directory);
    }

    private function projectLearningRoot(string $projectDirectory): ?string
    {
        foreach ([$this->configuredLearningRootFromInitJson($projectDirectory), $projectDirectory . '/' . self::DEFAULT_LEARNING_ROOT] as $path) {
            if ($path !== null && is_dir($path) && $this->isLearningRoot($path)) {
                return $this->normalizeExistingDirectory($path);
            }
        }

        return null;
    }

    private function configuredLearningRootFromInitJson(string $projectDirectory): ?string
    {
        $initJsonPath = $projectDirectory . '/.agent-loop/init.json';
        if (!is_file($initJsonPath)) {
            return null;
        }

        $content = @file_get_contents($initJsonPath);
        if (!is_string($content)) {
            return null;
        }

        $decoded = json_decode($content, true);
        if (!is_array($decoded)) {
            return null;
        }

        $configured = $decoded['paths']['learning_root'] ?? null;
        if (!is_string($configured) || trim($configured) === '') {
            return null;
        }

        return $this->resolvePath($projectDirectory, $configured);
    }

    /** @param array<string, mixed> $config */
    private function projectRoot(string $root, ?string $override, array $config): string
    {
        if ($override !== null && trim($override) !== '') {
            // An explicit override (CLI --project-root or PHP API argument) follows the usual
            // path convention: a relative path is resolved against the current working directory,
            // never silently against the learning root.
            $cwd = getcwd();
            if ($cwd === false) {
                throw new ValidationException($override, null, null, 'cannot determine current working directory to resolve --project-root');
            }
            $realPath = realpath($this->resolvePath(rtrim(str_replace('\\', '/', $cwd), '/'), $override));
            if ($realPath === false || !is_dir($realPath)) {
                throw new ValidationException($override, null, null, '--project-root directory does not exist (relative paths resolve against the current working directory ' . $cwd . '): ' . $override);
            }
            return rtrim(str_replace('\\', '/', $realPath), '/');
        }
        $configured = $this->configuredString($root, $config, 'project_root');
        if ($configured !== null) {
            $resolved = $this->resolvePath($root, $configured);
            $realPath = realpath($resolved);
            if ($realPath === false || !is_dir($realPath)) {
                throw new ValidationException($root . '/config.json', null, null, 'configured directory does not exist for project_root: ' . $configured);
            }
            return rtrim(str_replace('\\', '/', $realPath), '/');
        }
        if (str_ends_with($root, '/' . self::DEFAULT_LEARNING_ROOT)) {
            return substr($root, 0, -strlen('/' . self::DEFAULT_LEARNING_ROOT));
        }
        return $root;
    }

    /** @param array<string, mixed> $config */
    private function configuredPath(string $root, ?string $override, array $config, string $key, string $default): string
    {
        return $this->resolvePath($root, $override ?? $this->configuredString($root, $config, $key) ?? $default);
    }

    /** @param array<string, mixed> $config */
    private function configuredString(string $root, array $config, string $key): ?string
    {
        $value = $config[$key] ?? null;
        if ($value === null) return null;
        if (!is_string($value) || trim($value) === '') {
            throw new ValidationException($root . '/config.json', null, null, 'invalid path configuration field: ' . $key);
        }
        return $value;
    }

    /** @return array<string, mixed> */
    private function loadConfig(string $root): array
    {
        $path = $root . '/config.json';
        if (!is_file($path)) return [];
        $content = file_get_contents($path);
        if ($content === false) throw new ValidationException($path, null, null, 'cannot read path configuration');
        try { $config = json_decode($content, true, 512, JSON_THROW_ON_ERROR); } catch (JsonException $e) { throw new ValidationException($path, null, null, 'malformed path configuration JSON: ' . $e->getMessage()); }
        if (!is_array($config)) throw new ValidationException($path, null, null, 'path configuration must be a JSON object');
        return $config;
    }

    private function normalizeExistingDirectory(string $path): string
    {
        $realPath = realpath($path);
        if ($realPath === false || !is_dir($realPath)) throw new ValidationException($path, null, null, 'directory does not exist');
        return rtrim(str_replace('\\', '/', $realPath), '/');
    }

    private function resolvePath(string $root, string $path): string
    {
        $path = trim($path);
        if ($path === '') throw new ValidationException($root . '/config.json', null, null, 'configured path must not be empty');
        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\\/]/', $path) === 1) return rtrim(str_replace('\\', '/', $path), '/');
        return rtrim(str_replace('\\', '/', $root . '/' . $path), '/');
    }

    private function isLearningRoot(string $path): bool
    {
        return is_dir($path . '/findings') || is_dir($path . '/proposals') || is_dir($path . '/history') || is_dir($path . '/templates');
    }
}
