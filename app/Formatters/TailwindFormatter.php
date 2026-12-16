<?php

namespace BladeFormatter\Formatters;

use RuntimeException;
use Symfony\Component\Process\Process;

class TailwindFormatter
{
    /**
     * Pattern to match Blade directives and expressions inside class attribute values.
     *
     * Only treats `@word` as a Blade directive when it is:
     *   - a known control-flow keyword (e.g. @if, @endif, @else), OR
     *   - any `@word(...)` form with parentheses (e.g. @if($x), @can('foo')).
     *
     * Bare `@word` tokens not in the allow-list are left as class text so Tailwind
     * container-query variants like `@sm:flex`, `@container/sidebar`, and `@max-md:hidden`
     * pass through to the Tailwind sorter intact.
     */
    private const BLADE_IN_CLASS_PATTERN = '/(@\w+\((?:[^()]*|\((?:[^()]*|\([^()]*\))*\))*\)|@(?:if|elseif|else|endif|unless|endunless|isset|endisset|empty|endempty|auth|endauth|guest|endguest|hasSection|sectionMissing|can|cannot|canany|elsecan|elsecannot|endcan|endcannot|endcanany|error|enderror|production|endproduction|env|endenv|once|endonce|feature|endfeature|switch|case|break|default|endswitch|verbatim|endverbatim)\b|\{\{.*?\}\}|\{!!.*?!!\})/';

    /** Pattern to match @class([...]) directives and $var->class([...]) method calls */
    private const CLASS_ARRAY_CALL_PATTERN = '/(?:@class|\$\w+->class)\(\[[\s\S]*?\]\)/';

    /** Pattern to match $attributes->merge([...]) calls, whose 'class' entry holds classes */
    private const MERGE_CALL_PATTERN = '/\$attributes\b[^;{}]*?->merge\(\[[\s\S]*?\]\)/';

    /** Pattern to match :class="..." and x-bind:class="..." bindings */
    private const BOUND_CLASS_PATTERN = '/(?<=:class="|x-bind:class=")[^"]*(?=")/';

    private const STRING_PATTERN = '([\'"])((?:(?!\1).)*)\1';

    /**
     * Class strings written to each file handed to Prettier. Its HTML printer
     * slows down sharply as one document grows, so a large batch is spread
     * over many small files rather than written as a single huge one.
     */
    private const CLASS_STRINGS_PER_FILE = 500;

    /** Class strings handled by each Prettier process before another is started */
    private const CLASS_STRINGS_PER_PROCESS = 5000;

    private const MAX_PRETTIER_PROCESSES = 4;

    /**
     * @param  string|null  $stylesheet  Path to the Tailwind CSS entry point, so theme classes sort as utilities
     */
    public function __construct(private ?string $stylesheet = null) {}

    /**
     * The absolute path to a project's Tailwind CSS entry point.
     *
     * Without it, Tailwind doesn't know the classes a project's theme defines
     * and sorts them all to the front. Laravel's default location is used when
     * it holds a Tailwind v4 stylesheet; configuring `false` turns that off.
     *
     * @param  mixed  $configured  The `tailwind_stylesheet` setting
     */
    public static function resolveStylesheet(mixed $configured, string $directory): ?string
    {
        if ($configured === false) {
            return null;
        }

        if (is_string($configured)) {
            return str_starts_with($configured, '/') ? $configured : $directory.'/'.$configured;
        }

        $default = $directory.'/resources/css/app.css';

        if (! is_file($default) || ! preg_match('/@import\s+(?:url\()?["\']tailwindcss["\'\/]/', (string) file_get_contents($default))) {
            return null;
        }

        return $default;
    }

    public function format(string $content, string $prettierPath = 'node_modules/.bin/prettier'): string
    {
        $classStrings = $this->extractClassStrings($content);
        $sorted = $this->sortClassStringsBatch($prettierPath, $classStrings);

        return $sorted === null ? $content : $this->applySortedClasses($content, array_combine($classStrings, $sorted));
    }

    /**
     * Extract every sortable run of classes from content.
     *
     * @return list<string>
     */
    public function extractClassStrings(string $content): array
    {
        $classStrings = [];

        $this->rewriteClasses($content, function (string $classes) use (&$classStrings): string {
            // Sorting runs through a double-quoted HTML attribute, so a value
            // holding a double quote can't make the round trip.
            if (! str_contains($classes, '"')) {
                $classStrings[] = $classes;
            }

            return $classes;
        });

        return array_values(array_unique($classStrings));
    }

    /**
     * Sort a batch of class strings in one Prettier call.
     *
     * @param  list<string>  $classStrings
     * @return list<string>|null Sorted class strings, or null on failure
     */
    public function sortClassStringsBatch(string $prettierPath, array $classStrings): ?array
    {
        return $this->finishSort($this->startSort($prettierPath, $classStrings));
    }

    /**
     * Apply pre-sorted class strings back to content.
     *
     * @param  array<string, string>  $sortMap  Original → sorted class string
     */
    public function applySortedClasses(string $content, array $sortMap): string
    {
        return $this->rewriteClasses($content, fn (string $classes): string => $sortMap[$classes] ?? $classes);
    }

    /**
     * Pass every sortable run of classes in the content through a callback.
     * Extracting and applying both go through here, so they always agree on
     * what counts as a run.
     *
     * @param  \Closure(string $classes): string  $sort
     */
    private function rewriteClasses(string $content, \Closure $sort): string
    {
        // class="..." attributes
        $content = preg_replace_callback(
            '/(?<!:)\bclass="([^"]*)"/',
            fn (array $match): string => 'class="'.$this->rewriteClassAttribute($match[1], $sort).'"',
            $content,
        ) ?? $content;

        // @class([...]) directives and $attributes->class([...]) method calls
        $content = preg_replace_callback(
            self::CLASS_ARRAY_CALL_PATTERN,
            fn (array $match): string => $this->rewriteStrings($match[0], '/'.self::STRING_PATTERN.'/', $sort),
            $content,
        ) ?? $content;

        // The 'class' entry of $attributes->merge([...]) method calls
        $content = preg_replace_callback(
            self::MERGE_CALL_PATTERN,
            fn (array $match): string => $this->rewriteStrings($match[0], '/(?:\'class\'|"class")\s*=>\s*\K'.self::STRING_PATTERN.'/', $sort),
            $content,
        ) ?? $content;

        // :class="..." and x-bind:class="..." bindings (only class values, not JS comparison values)
        return preg_replace_callback(
            self::BOUND_CLASS_PATTERN,
            fn (array $match): string => $this->rewriteStrings($match[0], '/[?:{,]\s*\K'.self::STRING_PATTERN.'/', $sort),
            $content,
        ) ?? $content;
    }

    /**
     * Rewrite the value of a class="..." attribute, sorting only the runs of
     * plain classes between Blade directives and expressions.
     *
     * @param  \Closure(string $classes): string  $sort
     */
    private function rewriteClassAttribute(string $value, \Closure $sort): string
    {
        $parts = preg_split(self::BLADE_IN_CLASS_PATTERN, $value, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$value];

        if (count($parts) === 1) {
            return $sort($value);
        }

        $last = count($parts) - 1;

        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $parts[$i] = $this->rewriteRun($part, $i > 0, $i < $last, $sort);
            }
        }

        return implode('', $parts);
    }

    /**
     * Rewrite the class strings a pattern finds in a PHP or JavaScript expression.
     *
     * @param  \Closure(string $classes): string  $sort
     */
    private function rewriteStrings(string $code, string $pattern, \Closure $sort): string
    {
        // Blank out string contents so punctuation inside them isn't read as code
        $masked = (string) preg_replace_callback(
            '/'.self::STRING_PATTERN.'/',
            fn (array $match): string => str_repeat('_', strlen($match[0])),
            $code,
        );

        preg_match_all($pattern, $code, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        // Replace back to front so earlier offsets stay valid
        foreach (array_reverse($matches) as $match) {
            [$string, $offset] = $match[0];
            $classes = $match[2][0];
            $before = substr($masked, 0, $offset);
            $after = substr($masked, $offset + strlen($string));

            // A string being compared is a value, not a list of classes
            if (trim($classes) === '' || preg_match('/[=!]=\s*$/', $before) || preg_match('/^\s*[=!]=/', $after)) {
                continue;
            }

            $joinedBefore = $this->isConcatenated(strrev($before), '([{', ')]}');
            $joinedAfter = $this->isConcatenated($after, ')]}', '([{');
            $quote = $match[1][0];

            $code = substr_replace(
                $code,
                $quote.$this->rewriteRun($classes, $joinedBefore, $joinedAfter, $sort).$quote,
                $offset,
                strlen($string),
            );
        }

        return $code;
    }

    /**
     * Whether a string is concatenated with what surrounds it, either directly
     * or through the parentheses it sits in, as in `'text-'.($big ? 'lg' : 'sm')`.
     *
     * @param  string  $code  The code reading away from the string
     * @param  string  $outward  Brackets that leave the enclosing group in that direction
     * @param  string  $inward  Brackets that enter a nested group in that direction
     */
    private function isConcatenated(string $code, string $outward, string $inward): bool
    {
        if (preg_match('/^\s*[.+]/', $code)) {
            return true;
        }

        $depth = 0;

        for ($i = 0, $length = strlen($code); $i < $length; $i++) {
            if (str_contains($inward, $code[$i])) {
                $depth++;
            } elseif (str_contains($outward, $code[$i])) {
                if ($depth > 0) {
                    $depth--;
                } elseif ($code[$i] !== '(' && $code[$i] !== ')') {
                    return false;
                } elseif (preg_match('/^\s*[.+]/', substr($code, $i + 1))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Sort one run of classes, taking care not to change what it joins up with.
     *
     * Where something else is output right against the run, as in
     * `text-{{ $color }}-500`, the class touching it is only part of a name. It
     * stays put, and so does any space that keeps the two apart.
     *
     * @param  \Closure(string $classes): string  $sort
     */
    private function rewriteRun(string $run, bool $joinedBefore, bool $joinedAfter, \Closure $sort): string
    {
        // Part of a Blade expression whose own quotes cut the string short
        if (preg_match('/\{\{|\}\}|\{!!|!!\}/', $run)) {
            return $run;
        }

        $classes = preg_split('/\s+/', $run, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($classes === []) {
            return $run !== '' && $joinedBefore && $joinedAfter ? ' ' : '';
        }

        $prefix = '';
        $suffix = '';

        if ($joinedBefore) {
            if (ctype_space($run[0])) {
                $prefix = ' ';
            } else {
                $prefix = array_shift($classes).($classes === [] ? '' : ' ');
            }
        }

        if ($joinedAfter) {
            if (ctype_space($run[-1])) {
                $suffix = ' ';
            } elseif ($classes !== []) {
                $suffix = array_pop($classes);
                $suffix = ($classes === [] ? '' : ' ').$suffix;
            }
        }

        return $prefix.($classes === [] ? '' : $sort(implode(' ', $classes))).$suffix;
    }

    /**
     * Start sorting class strings with Prettier without waiting for it, so it
     * can overlap with other subprocesses. Pass the result to finishSort().
     *
     * @param  list<string>  $classStrings
     * @return array{processes: list<Process>, dir: string, files: list<array{path: string, count: int}>}|null Null when there is nothing to sort
     */
    public function startSort(string $prettierPath, array $classStrings): ?array
    {
        if ($classStrings === []) {
            return null;
        }

        $tmpDir = sys_get_temp_dir().'/blade-fmt-tw-'.uniqid();
        mkdir($tmpDir);

        $files = [];
        $processes = [];

        try {
            foreach (array_chunk($classStrings, self::CLASS_STRINGS_PER_FILE) as $index => $chunk) {
                $lines = array_map(
                    fn (string $cs, int $i): string => '<div id="cs'.$i.'" class="'.$cs.'"></div>',
                    $chunk,
                    array_keys($chunk)
                );

                $path = $tmpDir.'/template'.$index.'.html';
                file_put_contents($path, implode("\n", $lines));
                $files[] = ['path' => $path, 'count' => count($chunk)];
            }

            $processCount = min(
                self::MAX_PRETTIER_PROCESSES,
                (int) ceil(count($classStrings) / self::CLASS_STRINGS_PER_PROCESS),
            );
            $paths = array_column($files, 'path');

            foreach (array_chunk($paths, max(1, (int) ceil(count($paths) / $processCount))) as $group) {
                $process = new Process(self::buildPrettierCommand($prettierPath, $group, $this->stylesheet));
                $process->setTimeout(30);
                $process->start();
                $processes[] = $process;
            }
        } catch (\Throwable $e) {
            foreach ($processes as $process) {
                $process->stop(0);
            }
            self::removeTmpDir($tmpDir);

            throw $e;
        }

        return ['processes' => $processes, 'dir' => $tmpDir, 'files' => $files];
    }

    /**
     * Wait for a sort started by startSort() and collect its results.
     *
     * @param  array{processes: list<Process>, dir: string, files: list<array{path: string, count: int}>}|null  $pending
     * @return list<string>|null Sorted class strings in the order they were given, or null if Prettier's output could not be matched back to them
     */
    public function finishSort(?array $pending): ?array
    {
        if ($pending === null) {
            return [];
        }

        try {
            foreach ($pending['processes'] as $process) {
                $process->wait();

                if (! $process->isSuccessful()) {
                    throw new RuntimeException('Prettier failed: '.($process->getErrorOutput() ?: $process->getOutput()));
                }
            }

            $sorted = [];
            foreach ($pending['files'] as $file) {
                preg_match_all('/class="([^"]*)"/', (string) file_get_contents($file['path']), $extractMatches);

                if (count($extractMatches[1]) !== $file['count']) {
                    return null;
                }

                foreach ($extractMatches[1] as $classString) {
                    $sorted[] = $classString;
                }
            }

            return $sorted;
        } finally {
            foreach ($pending['processes'] as $process) {
                $process->stop(0);
            }
            self::removeTmpDir($pending['dir']);
        }
    }

    private static function removeTmpDir(string $tmpDir): void
    {
        foreach (glob($tmpDir.'/*.html') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($tmpDir);
    }

    /**
     * Build the Prettier command array.
     *
     * @param  string|list<string>  $filePaths
     * @return list<string>
     */
    public static function buildPrettierCommand(string $prettierPath, string|array $filePaths, ?string $stylesheet = null): array
    {
        $commonArgs = [...(array) $filePaths, '--write', '--plugin', 'prettier-plugin-tailwindcss', '--print-width', '9999'];

        if ($stylesheet !== null) {
            $commonArgs[] = '--tailwind-stylesheet='.$stylesheet;
        }

        if ($prettierPath !== 'npx') {
            return [$prettierPath, ...$commonArgs];
        }

        return ['npx', 'prettier', ...$commonArgs];
    }
}
