<?php

namespace BladeFormatter\Commands;

use BladeFormatter\BatchFormatter;
use BladeFormatter\Formatters\TailwindFormatter;
use LaravelZero\Framework\Commands\Command;
use Symfony\Component\Console\Terminal;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\Iterator\PathFilterIterator;
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\Process\Process;

use function Laravel\Prompts\info;
use function Laravel\Prompts\warning;

class DefaultCommand extends Command
{
    private const EXCLUDE_DEFAULTS = [
        'flux/icon',
        'vendor/mail',
        'vendor/notifications',
    ];

    /**
     * Blade files that are never formatted, because reformatting them would
     * change what they do rather than just how they look. Envoy tasks are
     * shell scripts where indentation is passed through to the shell, and
     * Boost guidelines are whitespace-sensitive Markdown.
     */
    private const IGNORED_BASENAMES = [
        'Envoy.blade.php',
        'envoy.blade.php',
    ];

    private const IGNORED_PATH_FRAGMENTS = [
        'resources/boost/guidelines/',
    ];

    protected $signature = 'default
                            {path?* : Files or directories to format}
                            {--test : Check formatting without making changes}
                            {--bail : Stop on first file that would change (implies --test)}
                            {--repair : Fix files but exit with a failure status if anything changed}
                            {--diff= : Only format files changed since a branch (defaults to main)}
                            {--dirty : Only format files with uncommitted changes}
                            {--config= : Path to blade-formatter.json config file}';

    protected $description = 'Format Blade templates and Livewire SFCs';

    public function handle(): int
    {
        $startTime = microtime(true);

        $config = $this->loadConfig();

        $indentSize = $config['indent_size'] ?? 4;
        $pintConfigPath = $config['pint_config_path'] ?? null;
        $prettierPath = $config['prettier_path'] ?? 'node_modules/.bin/prettier';

        $formatter = new BatchFormatter(
            enablePint: (bool) ($config['enable_pint'] ?? true),
            enableTailwindSort: (bool) ($config['enable_tailwind_sort'] ?? true),
            enableIndentation: (bool) ($config['enable_indentation'] ?? true),
            indentSize: is_int($indentSize) ? $indentSize : 4,
            pintConfigPath: is_string($pintConfigPath) ? $pintConfigPath : null,
            prettierPath: is_string($prettierPath) ? $prettierPath : 'node_modules/.bin/prettier',
            tailwindStylesheet: TailwindFormatter::resolveStylesheet($config['tailwind_stylesheet'] ?? null, (string) getcwd()),
        );

        $files = $this->resolveFiles($config);

        if ($files === []) {
            info('No Blade files found.');

            return self::SUCCESS;
        }

        // Read all file contents
        $fileContents = [];
        foreach ($files as $file) {
            $fileContents[$file] = (string) file_get_contents($file);
        }

        $changed = [];
        $unchanged = 0;
        $isTest = (bool) $this->option('test') || (bool) $this->option('bail');
        $isBail = (bool) $this->option('bail');
        $isRepair = (bool) $this->option('repair');
        $warnings = [];
        $bailed = false;

        // Progress dots (Pint-style)
        $symbolsPerLine = (new Terminal)->getWidth() - 4;
        $processed = 0;

        $this->newLine();
        $this->output->write('  ');

        $formatter->formatBatch($fileContents, function (string $path, string $formatted) use ($fileContents, $isTest, $isBail, $formatter, &$changed, &$unchanged, &$warnings, &$processed, &$bailed, $symbolsPerLine) {
            if ($bailed) {
                return;
            }

            if ($processed > 0 && $processed % $symbolsPerLine === 0) {
                $this->newLine();
                $this->output->write('  ');
            }

            foreach ($formatter->getWarnings($path) as $warn) {
                $warnings[] = $warn;
            }

            if ($fileContents[$path] === $formatted) {
                $this->output->write('<fg=gray>.</>');
                $unchanged++;
            } else {
                if (! $isTest) {
                    file_put_contents($path, $formatted);
                }

                if ($isTest) {
                    $this->output->write('<fg=yellow;options=bold>⨯</>');
                } else {
                    $this->output->write('<fg=green;options=bold>✓</>');
                }

                $changed[] = $path;

                if ($isBail) {
                    $bailed = true;
                }
            }

            $processed++;
        });

        $this->newLine(2);

        // Changed file list
        foreach ($changed as $file) {
            $relativePath = $this->relativePath($file);

            if ($isTest) {
                $this->components->twoColumnDetail($relativePath, '<fg=yellow;options=bold>WOULD CHANGE</>');
            } else {
                $this->components->twoColumnDetail($relativePath, '<fg=green;options=bold>FIXED</>');
            }
        }

        // Warnings
        foreach ($warnings as $warn) {
            warning($warn);
        }

        $elapsed = round((microtime(true) - $startTime) * 1000);
        $changedCount = count($changed);

        $this->newLine();

        if ($changedCount === 0) {
            info("All files already formatted. ({$elapsed}ms)");

            return self::SUCCESS;
        }

        $verb = $isTest ? 'would be formatted' : 'formatted';
        info("{$changedCount} file(s) {$verb}, {$unchanged} already formatted. ({$elapsed}ms)");

        // --repair writes the fixes but still fails the build, so CI surfaces
        // that the committed files were not formatted.
        return $isTest || $isRepair ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadConfig(): array
    {
        /** @var string|null $configPath */
        $configPath = $this->option('config');

        if ($configPath === null) {
            $configPath = getcwd().'/blade-formatter.json';
            if (! file_exists($configPath)) {
                return [];
            }
        }

        if (! file_exists($configPath)) {
            $this->components->error("Config file not found: {$configPath}");

            return [];
        }

        $json = file_get_contents($configPath);
        if ($json === false) {
            $this->components->error("Could not read config file: {$configPath}");

            return [];
        }

        $config = json_decode($json, true);
        if (! is_array($config)) {
            $this->components->error("Invalid JSON in config file: {$configPath}");

            return [];
        }

        /** @var array<string, mixed> $config */
        return $config;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    private function resolveFiles(array $config): array
    {
        $files = array_values(array_filter(
            $this->discoverFiles($config),
            fn (string $path): bool => ! $this->isIgnored($path),
        ));

        return $this->applyExclusions($files, $this->excludePatterns($config));
    }

    /**
     * The exclude patterns in effect: the built-in defaults plus any from config.
     *
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    private function excludePatterns(array $config): array
    {
        /** @var list<string> $userExclude */
        $userExclude = $config['exclude'] ?? [];

        return array_values(array_unique(array_merge(self::EXCLUDE_DEFAULTS, $userExclude)));
    }

    /**
     * Drop the files matching an exclude pattern.
     *
     * Applied to the resolved file list rather than to directory discovery, so
     * an excluded file stays excluded however it was selected — turning up in a
     * `--diff` or `--dirty` run, or named on the command line.
     *
     * Finder's own matching is reused so a pattern means the same thing here as
     * it does there: a plain substring, or a PCRE pattern if it is delimited.
     * Paths are matched relative to the working directory, so a pattern is
     * written against the path as the project sees it.
     *
     * @param  list<string>  $files
     * @param  list<string>  $exclude
     * @return list<string>
     */
    private function applyExclusions(array $files, array $exclude): array
    {
        if ($files === [] || $exclude === []) {
            return $files;
        }

        $entries = [];
        foreach ($files as $path) {
            $relative = str_replace('\\', '/', $this->relativePath($path));
            $entries[$path] = new SplFileInfo($path, dirname($relative), $relative);
        }

        $kept = [];
        foreach (new PathFilterIterator(new \ArrayIterator($entries), [], $exclude) as $file) {
            $kept[] = $file->getPathname();
        }

        return $kept;
    }

    /**
     * Whether a file is excluded from formatting by convention, regardless of
     * how it was selected — including when named explicitly on the command line.
     */
    private function isIgnored(string $path): bool
    {
        if (in_array(basename($path), self::IGNORED_BASENAMES, true)) {
            return true;
        }

        $normalized = str_replace('\\', '/', $path);

        foreach (self::IGNORED_PATH_FRAGMENTS as $fragment) {
            if (str_contains($normalized, $fragment)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    private function discoverFiles(array $config): array
    {
        if ((bool) $this->option('dirty')) {
            return $this->getDirtyFiles();
        }

        /** @var string|null $diff */
        $diff = $this->option('diff');
        if ($diff !== null) {
            return $this->getChangedFiles($diff ?: 'main');
        }

        /** @var list<string> $paths */
        $paths = $this->argument('path');

        if (! empty($paths)) {
            return $this->resolvePathsToFiles($paths);
        }

        // Default: scan configured paths
        /** @var list<string> $defaultPaths */
        $defaultPaths = $config['paths'] ?? ['resources/views'];
        $cwd = (string) getcwd();
        $absolutePaths = array_map(
            fn (string $p): string => is_dir($p) ? $p : $cwd.'/'.$p,
            $defaultPaths,
        );
        $absolutePaths = array_values(array_filter($absolutePaths, 'is_dir'));

        if (empty($absolutePaths)) {
            return [];
        }

        return $this->findBladeFiles($absolutePaths);
    }

    /**
     * @param  list<string>  $paths
     * @return list<string>
     */
    private function resolvePathsToFiles(array $paths): array
    {
        $files = [];
        $dirs = [];

        foreach ($paths as $path) {
            $absolute = file_exists($path) ? realpath($path) : getcwd().'/'.$path;
            if ($absolute === false) {
                continue;
            }

            if (is_file($absolute) && str_ends_with($absolute, '.blade.php')) {
                $files[] = $absolute;
            } elseif (is_dir($absolute)) {
                $dirs[] = $absolute;
            }
        }

        if (! empty($dirs)) {
            $files = array_merge($files, $this->findBladeFiles($dirs));
        }

        sort($files);

        return array_values(array_unique($files));
    }

    /**
     * Discovery only — exclusions are applied to the resolved list in
     * {@see self::applyExclusions()}, so every run mode honors them.
     *
     * @param  list<string>  $directories
     * @return list<string>
     */
    private function findBladeFiles(array $directories): array
    {
        $finder = Finder::create()
            ->files()
            ->name('*.blade.php')
            ->in($directories);

        $files = [];
        foreach ($finder as $file) {
            $files[] = (string) $file->getRealPath();
        }

        sort($files);

        return $files;
    }

    /**
     * Get Blade files changed relative to a git ref.
     *
     * @return list<string>
     */
    private function getChangedFiles(string $ref): array
    {
        $paths = $this->gitPaths(['diff', '--name-only', '--diff-filter=ACMR', '-z', $ref, '--']);
        $root = $this->repositoryRoot();

        if ($paths === null || $root === null) {
            $this->components->error("Failed to get changed files from git ref: {$ref}");

            return [];
        }

        return $this->existingBladeFiles($root, $paths);
    }

    /**
     * Get Blade files with uncommitted changes, including untracked ones.
     *
     * @return list<string>
     */
    private function getDirtyFiles(): array
    {
        $entries = $this->gitPaths(['status', '--porcelain', '--untracked-files=all', '-z']);

        if ($entries === null) {
            $this->components->error('Failed to get uncommitted files from git.');

            return [];
        }

        $root = $this->repositoryRoot();

        if ($root === null) {
            $this->components->error('Failed to locate the git repository root.');

            return [];
        }

        $paths = [];
        for ($i = 0; $i < count($entries); $i++) {
            // Porcelain v1 format: two status characters, a space, then the path.
            $paths[] = substr($entries[$i], 3);

            // Renames and copies are followed by an entry holding only the old path.
            if (preg_match('/^(?:[RC]|.[RC])/', $entries[$i])) {
                $i++;
            }
        }

        return $this->existingBladeFiles($root, $paths);
    }

    /**
     * Run a git command that lists NUL-terminated entries.
     *
     * Git quotes and escapes any path with a character outside ASCII, which
     * covers every `⚡` Livewire component. With `-z` paths are left as they are.
     *
     * @param  list<string>  $arguments
     * @return list<string>|null Null if the command failed
     */
    private function gitPaths(array $arguments): ?array
    {
        $process = new Process(['git', ...$arguments]);
        $process->run();

        if (! $process->isSuccessful()) {
            return null;
        }

        return array_values(array_filter(explode("\0", $process->getOutput()), fn (string $entry): bool => $entry !== ''));
    }

    /**
     * @param  list<string>  $paths  Relative to the repository root, as git reports them
     * @return list<string>
     */
    private function existingBladeFiles(string $root, array $paths): array
    {
        $files = [];
        foreach ($paths as $path) {
            // Deleted and renamed-away paths no longer exist on disk.
            if (str_ends_with($path, '.blade.php') && is_file($root.'/'.$path)) {
                $files[] = $root.'/'.$path;
            }
        }

        sort($files);

        return array_values(array_unique($files));
    }

    /**
     * The absolute path to the root of the current git repository.
     */
    private function repositoryRoot(): ?string
    {
        exec('git rev-parse --show-toplevel 2>/dev/null', $output, $exitCode);

        if ($exitCode !== 0 || $output === []) {
            return null;
        }

        return rtrim(trim((string) end($output)), '/') ?: null;
    }

    private function relativePath(string $path): string
    {
        $cwd = (string) getcwd();

        return str_starts_with($path, $cwd.'/')
            ? substr($path, strlen($cwd) + 1)
            : $path;
    }
}
