<?php

namespace Tests\Unit;

use BladeFormatter\Formatters\TailwindFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class TailwindFormatterTest extends TestCase
{
    private TailwindFormatter $formatter;

    private static bool $hasPrettier = false;

    public static function setUpBeforeClass(): void
    {
        // Check if prettier and the tailwind plugin are available
        exec('npx prettier --version 2>/dev/null', $output, $exitCode);
        self::$hasPrettier = $exitCode === 0;
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (! self::$hasPrettier) {
            $this->markTestSkipped('Prettier with prettier-plugin-tailwindcss is not installed.');
        }

        $this->formatter = new TailwindFormatter;
    }

    #[Test]
    public function it_sorts_standard_class_attributes(): void
    {
        $input = '<div class="font-bold text-red-500 flex"></div>';
        $result = $this->formatter->format($input);

        $this->assertStringContainsString('class="flex font-bold text-red-500"', $result);
    }

    #[Test]
    public function it_sorts_classes_inside_at_class_directives(): void
    {
        $input = <<<'BLADE'
        <div @class([
            'font-bold text-red-500 flex',
            'mt-4 block p-2' => $active,
        ])></div>
        BLADE;

        $result = $this->formatter->format($input);

        $this->assertStringContainsString("'flex font-bold text-red-500'", $result);
        // Prettier keeps Tailwind's canonical order for these utility classes
        $this->assertStringContainsString('=> $active', $result);
    }

    #[Test]
    public function it_handles_single_line_at_class_directives(): void
    {
        $input = "<div @class(['font-bold text-red-500 flex'])></div>";
        $result = $this->formatter->format($input);

        $this->assertStringContainsString("'flex font-bold text-red-500'", $result);
    }

    #[Test]
    public function it_preserves_non_class_content_around_at_class_directives(): void
    {
        $input = <<<'BLADE'
        <div
            @class(['font-bold text-red-500 flex'])
            x-data="{ open: false }"
        ></div>
        BLADE;

        $result = $this->formatter->format($input);

        $this->assertStringContainsString("'flex font-bold text-red-500'", $result);
        $this->assertStringContainsString('x-data="{ open: false }"', $result);
    }

    #[Test]
    public function it_handles_at_class_with_double_quotes(): void
    {
        $input = '<div @class(["font-bold text-red-500 flex"])></div>';
        $result = $this->formatter->format($input);

        $this->assertStringContainsString('"flex font-bold text-red-500"', $result);
    }

    #[Test]
    public function it_preserves_blade_directives_inside_class_attributes(): void
    {
        $input = '<body class="font-bold text-red-500 flex @if(request()->is(\'admin/*\')) bg-gray-100 lg:bg-gray-200 dark:bg-gray-900 dark:lg:bg-gray-950 @endif">';
        $result = $this->formatter->format($input);

        // Blade directives are preserved
        $this->assertStringContainsString("@if(request()->is('admin/*'))", $result);
        $this->assertStringContainsString('@endif', $result);
        // Base classes are sorted
        $this->assertStringContainsString('flex font-bold text-red-500', $result);
    }

    #[Test]
    public function it_sorts_class_segments_around_blade_expressions(): void
    {
        $input = '<div class="font-bold flex {{ $extra }} text-red-500 mt-4">';
        $result = $this->formatter->format($input);

        $this->assertStringContainsString('{{ $extra }}', $result);
        $this->assertStringContainsString('flex font-bold', $result);
    }

    #[Test]
    public function it_sorts_class_strings_inside_bound_class_attributes(): void
    {
        $input = "<button :class=\"tab === 'home' ? 'font-bold text-red-500 flex' : 'mt-4 block p-2'\" class=\"font-bold flex\">";
        $result = $this->formatter->format($input);

        // Quoted class strings inside :class should be sorted
        $this->assertStringContainsString("'flex font-bold text-red-500'", $result);
        // Regular class should still be sorted
        $this->assertStringContainsString('class="flex font-bold"', $result);
        // :class structure should be preserved
        $this->assertStringContainsString(":class=\"tab === 'home'", $result);
    }

    #[Test]
    public function it_leaves_already_sorted_at_class_directives_unchanged(): void
    {
        $input = "<div @class(['flex font-bold text-red-500'])></div>";
        $result = $this->formatter->format($input);

        $this->assertStringContainsString("'flex font-bold text-red-500'", $result);
    }

    #[Test]
    public function it_sorts_classes_inside_attributes_class_method_calls(): void
    {
        $input = <<<'BLADE'
        <div {{ $attributes->class([
            'font-bold text-red-500 flex',
            'mt-4 block p-2' => $active,
        ]) }}></div>
        BLADE;

        $result = $this->formatter->format($input);

        $this->assertStringContainsString("'flex font-bold text-red-500'", $result);
        $this->assertStringContainsString('=> $active', $result);
    }

    #[Test]
    public function it_sorts_classes_in_attributes_class_with_double_quotes(): void
    {
        $input = '<div {{ $attributes->class(["font-bold text-red-500 flex"]) }}></div>';
        $result = $this->formatter->format($input);

        $this->assertStringContainsString('"flex font-bold text-red-500"', $result);
    }

    #[Test]
    public function it_preserves_tailwind_container_query_variants(): void
    {
        $input = '<div class="text-red-500 @sm:flex bg-blue-500 @md:hidden">';
        $result = $this->formatter->format($input);

        $this->assertStringContainsString('@sm:flex', $result);
        $this->assertStringContainsString('@md:hidden', $result);
        $this->assertStringNotContainsString('@sm :flex', $result);
        $this->assertStringNotContainsString('@md :hidden', $result);
    }

    #[Test]
    public function it_preserves_bare_container_marker_and_named_containers(): void
    {
        $input = '<div class="@container bg-white"><div class="@container/sidebar p-4"></div></div>';
        $result = $this->formatter->format($input);

        $this->assertStringContainsString('@container', $result);
        $this->assertStringContainsString('@container/sidebar', $result);
    }

    #[Test]
    public function it_preserves_hyphenated_container_variants(): void
    {
        $input = '<div class="p-4 @max-sm:flex @min-md:hidden text-red-500">';
        $result = $this->formatter->format($input);

        $this->assertStringContainsString('@max-sm:flex', $result);
        $this->assertStringContainsString('@min-md:hidden', $result);
        $this->assertStringNotContainsString('@max :', $result);
        $this->assertStringNotContainsString('@min :', $result);
    }

    #[Test]
    public function it_preserves_arbitrary_container_breakpoints(): void
    {
        $input = '<div class="text-red-500 @[400px]:p-4 bg-white">';
        $result = $this->formatter->format($input);

        $this->assertStringContainsString('@[400px]:p-4', $result);
    }

    #[Test]
    public function it_preserves_container_queries_alongside_blade_directives(): void
    {
        $input = '<div class="@sm:flex text-red-500 @if($x) @md:hidden bg-gray-100 @endif">';
        $result = $this->formatter->format($input);

        $this->assertStringContainsString('@sm:flex', $result);
        $this->assertStringContainsString('@md:hidden', $result);
        $this->assertStringContainsString('@if($x)', $result);
        $this->assertStringContainsString('@endif', $result);
    }

    #[Test]
    public function it_sorts_a_batch_too_large_for_one_prettier_file(): void
    {
        // Enough distinct class strings to be spread over several files and
        // more than one Prettier process.
        $classStrings = [];
        $expected = [];
        for ($i = 1; $i <= 5200; $i++) {
            $classStrings[] = 'p-['.$i.'px] flex';
            $expected[] = 'flex p-['.$i.'px]';
        }

        $sorted = $this->formatter->sortClassStringsBatch('node_modules/.bin/prettier', $classStrings);

        $this->assertSame($expected, $sorted);
    }

    #[Test]
    public function it_cleans_up_its_temp_files_after_sorting(): void
    {
        $before = glob(sys_get_temp_dir().'/blade-fmt-tw-*') ?: [];

        $this->formatter->sortClassStringsBatch('node_modules/.bin/prettier', ['font-bold flex']);

        $this->assertSame($before, glob(sys_get_temp_dir().'/blade-fmt-tw-*') ?: []);
    }

    /** @return array<string, array{string, string}> */
    public static function joinedClassesProvider(): array
    {
        return [
            'expression inside a class name' => [
                '<div class="p-4 flex text-{{ $color }}-500 mt-2 block"></div>',
                '<div class="flex p-4 text-{{ $color }}-500 mt-2 block"></div>',
            ],
            'expression right before a class' => [
                '<div class="p-4 {{ $prefix }}flex"></div>',
                '<div class="p-4 {{ $prefix }}flex"></div>',
            ],
            'adjacent expressions' => [
                '<div class="p-4 flex {{ $a }}{{ $b }} {{ $c }}"></div>',
                '<div class="flex p-4 {{ $a }}{{ $b }} {{ $c }}"></div>',
            ],
            'concatenation after a space' => [
                "<div @class(['p-4 flex '.\$extra])></div>",
                "<div @class(['flex p-4 '.\$extra])></div>",
            ],
            'concatenation inside a class name' => [
                "<div @class(['p-4 flex text-'.\$size])></div>",
                "<div @class(['flex p-4 text-'.\$size])></div>",
            ],
            'concatenation before the string' => [
                "<div {{ \$attributes->class([\$size.'-lg p-4 flex']) }}></div>",
                "<div {{ \$attributes->class([\$size.'-lg flex p-4']) }}></div>",
            ],
            'concatenation around parentheses' => [
                "<div @class(['text-'.(\$big ? 'lg p-4 flex' : 'sm')])></div>",
                "<div @class(['text-'.(\$big ? 'lg flex p-4' : 'sm')])></div>",
            ],
            'concatenation in a bound attribute' => [
                '<div :class="open ? \'p-4 flex \' + extra : \'\'"></div>',
                '<div :class="open ? \'flex p-4 \' + extra : \'\'"></div>',
            ],
            'string cut short by an expression' => [
                '<div :class="open ? \'p-4 flex{{ $big ? \' text-lg mt-2\' : \'\' }}\' : \'\'"></div>',
                '<div :class="open ? \'p-4 flex{{ $big ? \' text-lg mt-2\' : \'\' }}\' : \'\'"></div>',
            ],
            'compared value' => [
                "<div @class(['p-4 flex' => \$value === 'p-4 flex'])></div>",
                "<div @class(['flex p-4' => \$value === 'p-4 flex'])></div>",
            ],
        ];
    }

    #[Test]
    #[DataProvider('joinedClassesProvider')]
    public function it_never_changes_what_a_class_joins_up_with(string $input, string $expected): void
    {
        $this->assertSame($expected, $this->formatter->format($input));
    }

    #[Test]
    public function it_sorts_the_class_entry_of_attributes_merge_calls(): void
    {
        $input = "<div {{ \$attributes->merge(['type' => 'p-4 flex', 'class' => 'p-4 flex '.\$extra]) }}></div>";

        $this->assertSame(
            "<div {{ \$attributes->merge(['type' => 'p-4 flex', 'class' => 'flex p-4 '.\$extra]) }}></div>",
            $this->formatter->format($input),
        );
    }

    #[Test]
    public function it_leaves_the_class_entry_of_other_merge_calls_alone(): void
    {
        $input = "{{ \$options->merge(['class' => 'p-4 flex']) }}";

        $this->assertSame($input, $this->formatter->format($input));
    }

    #[Test]
    public function it_still_sorts_the_rest_when_a_class_holds_a_double_quote(): void
    {
        $input = "<div @class(['p-4 before:content-[\"x\"] flex'])></div>\n<p class=\"p-4 flex\"></p>";

        $this->assertSame(
            "<div @class(['p-4 before:content-[\"x\"] flex'])></div>\n<p class=\"flex p-4\"></p>",
            $this->formatter->format($input),
        );
    }

    #[Test]
    public function it_passes_the_stylesheet_to_prettier(): void
    {
        $this->assertContains(
            '--tailwind-stylesheet=/project/app.css',
            TailwindFormatter::buildPrettierCommand('prettier', 'a.html', '/project/app.css'),
        );
        $this->assertStringNotContainsString(
            'stylesheet',
            implode(' ', TailwindFormatter::buildPrettierCommand('prettier', 'a.html')),
        );
    }

    #[Test]
    public function it_finds_the_projects_stylesheet(): void
    {
        $dir = sys_get_temp_dir().'/blade-fmt-css-'.uniqid();
        $default = $dir.'/resources/css/app.css';
        mkdir(dirname($default), 0755, true);

        try {
            $this->assertNull(TailwindFormatter::resolveStylesheet(null, $dir));

            // A Tailwind v3 stylesheet has no theme to load.
            file_put_contents($default, '@tailwind base;');
            $this->assertNull(TailwindFormatter::resolveStylesheet(null, $dir));

            file_put_contents($default, "@import 'tailwindcss';");
            $this->assertSame($default, TailwindFormatter::resolveStylesheet(null, $dir));
            $this->assertNull(TailwindFormatter::resolveStylesheet(false, $dir));
            $this->assertSame($dir.'/css/site.css', TailwindFormatter::resolveStylesheet('css/site.css', $dir));
            $this->assertSame('/css/site.css', TailwindFormatter::resolveStylesheet('/css/site.css', $dir));
        } finally {
            unlink($default);
            rmdir($dir.'/resources/css');
            rmdir($dir.'/resources');
            rmdir($dir);
        }
    }
}
