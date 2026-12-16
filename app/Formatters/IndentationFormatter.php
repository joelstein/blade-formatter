<?php

namespace BladeFormatter\Formatters;

class IndentationFormatter
{
    /** HTML void elements that never have closing tags */
    private const VOID_ELEMENTS = [
        'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input',
        'link', 'meta', 'param', 'source', 'track', 'wbr',
    ];

    /** Elements whose children are not indented */
    private const NO_INDENT_ELEMENTS = ['html'];

    /** Inline elements that don't affect indentation */
    private const INLINE_ELEMENTS = [
        'a', 'abbr', 'b', 'bdi', 'bdo', 'cite', 'code', 'data', 'dfn', 'em',
        'i', 'kbd', 'mark', 'q', 'rp', 'rt', 'ruby', 's', 'samp', 'small',
        'span', 'strong', 'sub', 'sup', 'time', 'u', 'var',
    ];

    /** Stands in for the name of a dynamic tag like <{{ $tag }}> */
    private const DYNAMIC_TAG = 'blade-dynamic-tag';

    /** Blade directives that open a block */
    private const OPENING_DIRECTIVES = [
        '@if', '@foreach', '@for', '@while', '@switch',
        '@section', '@push', '@pushOnce', '@pushIf', '@prepend', '@prependOnce',
        '@component', '@slot',
        '@auth', '@guest', '@can', '@cannot', '@canany',
        '@env', '@production', '@feature',
        '@error',
        '@unless', '@isset', '@empty', '@forelse',
        '@verbatim',
        '@once', '@persist', '@placeholder', '@island',
        '@fragment', '@teleport',
        '@assets', '@script', '@volt',
        '@session', '@context',
        '@hasSection', '@sectionMissing',
    ];

    /**
     * Opening directives whose closing directive isn't @end + the directive name.
     * Directive names are matched case-insensitively, as Blade does.
     */
    private const DIRECTIVE_CLOSINGS = [
        '@hasSection' => '@endif',
        '@sectionMissing' => '@endif',
    ];

    /** Blade directives that sit at the same indent as their opening directive */
    private const MIDBLOCK_DIRECTIVES = ['@else', '@elseif'];

    /** Directives that close a previous sibling block and open a new one */
    private const CASE_DIRECTIVES = ['@case', '@default'];

    /** Blocks whose content should be preserved exactly as-is */
    private const PRESERVE_BLOCKS = [
        ['open' => '/^@verbatim\b/', 'close' => '/^@endverbatim\b/'],
        ['open' => '/^<pre[\s>]/', 'close' => '/^<\/pre\s*>/'],
    ];

    /** Blocks whose content is re-indented to the current level but internal whitespace is preserved */
    private const INDENT_PRESERVE_BLOCKS = [
        ['open' => '/^@php\s*$/', 'close' => '/^@endphp\b/'],
    ];

    /** @var array<string, true> Lowercased closing directives, as keys for constant-time lookup */
    private array $closingDirectives;

    /** @var array<string, string> Lowercased opening directive => lowercased closing directive */
    private array $directivePairs;

    public function __construct()
    {
        $this->directivePairs = [];
        foreach (self::OPENING_DIRECTIVES as $d) {
            $closing = self::DIRECTIVE_CLOSINGS[$d] ?? '@end'.substr($d, 1);
            $this->directivePairs[strtolower($d)] = strtolower($closing);
        }

        $this->closingDirectives = array_fill_keys(array_values($this->directivePairs), true);
    }

    public function format(string $content, int $indentSize = 4): string
    {
        $indent = str_repeat(' ', $indentSize);
        $lines = explode("\n", $content);
        $result = [];
        $level = 0;
        $inMultiLineTag = false;
        $multiLineTagIsVoid = false;
        $multiLineTagIsSelfClosing = false;
        $multiLineTagName = '';
        $braceDepth = 0;
        $directiveDepth = 0;
        $tagBraceOffset = 0;
        $inMultiLineDirectiveCondition = false;
        $inMultiLineAttrValue = false;
        $ternaryDepth = 0;
        $inCaseBlock = false;
        /** @var list<int> */
        $directiveStack = [];
        /** @var list<string> Tag names of HTML elements opened inside closed directive blocks */
        $forgottenClosingTags = [];
        /** @var list<string> Stack of currently open HTML tag names for tracking crossed nesting */
        $htmlTagStack = [];
        // Open tags that added no level, and how deep in the tag stack each one sits
        /** @var list<array{name: string, depth: int}> */
        $inlineTags = [];
        // Cancels the level a directive opens while its own multi-line array is still
        // being written, which the array's bracket already indents
        $directiveArrayOffset = 0;
        $directiveArrayBraceDepth = 0;
        // Parens left open at the end of a line inside a tag, each as the paren depth it opened
        /** @var list<int> */
        $openParens = [];
        $parenDepth = 0;
        $preserveBlock = null;
        $indentPreserveBlock = null;
        $indentPreserveLevel = 0;
        $inMultiLineComment = false;

        $lineCount = count($lines);

        for ($lineIndex = 0; $lineIndex < $lineCount; $lineIndex++) {
            $rawLine = $lines[$lineIndex];
            $trimmed = trim($rawLine);

            // Preserve empty lines
            if ($trimmed === '') {
                $result[] = '';

                continue;
            }

            // --- Handle preserved blocks (@verbatim, <pre>) ---
            if ($preserveBlock !== null) {
                if (preg_match($preserveBlock['close'], $trimmed)) {
                    $closingAdjust = $this->countClosingAdjustments($trimmed);
                    $level = max(0, $level + $closingAdjust);
                    $preserveBlock = null;
                }

                // Leading whitespace on every line of the block — including the
                // closing line — is literal output: rendered inside <pre>, emitted
                // as-is by @verbatim. Re-indenting it would change what the browser
                // shows, so the raw line is kept.
                $result[] = $rawLine;

                continue;
            }

            // --- Handle indent-preserved blocks (@php) ---
            // Content is shifted to the current indent level but internal whitespace is preserved
            if ($indentPreserveBlock !== null) {
                if (preg_match($indentPreserveBlock['close'], $trimmed)) {
                    $closingAdjust = $this->countClosingAdjustments($trimmed);
                    $level = max(0, $level + $closingAdjust);
                    $result[] = str_repeat($indent, $level).$trimmed;
                    $indentPreserveBlock = null;
                } else {
                    // Prepend base indent, preserving the line's own relative whitespace from Pint
                    $result[] = str_repeat($indent, $indentPreserveLevel).$rawLine;
                }

                continue;
            }

            // --- Handle multi-line Blade comments ({{-- ... --}}) ---
            // Comment text is prose, not markup: a line that happens to start with a
            // directive or tag (e.g. "@island passes...") must not change the indent.
            if ($inMultiLineComment) {
                $result[] = str_repeat($indent, $level + $braceDepth).$trimmed;
                if (str_contains($trimmed, '--}}')) {
                    $inMultiLineComment = false;
                }

                continue;
            }

            if (! $inMultiLineTag && str_starts_with($trimmed, '{{--') && ! str_contains($trimmed, '--}}')) {
                $result[] = str_repeat($indent, $level + $braceDepth).$trimmed;
                $inMultiLineComment = true;

                continue;
            }

            // Check if this line opens a preserved block
            $preserveMatch = null;
            foreach (self::PRESERVE_BLOCKS as $block) {
                if (preg_match($block['open'], $trimmed)) {
                    $preserveMatch = $block;
                    break;
                }
            }

            if ($preserveMatch !== null) {
                $closingAdjust = $this->countClosingAdjustments($trimmed);
                $level = max(0, $level + $closingAdjust);
                $result[] = str_repeat($indent, $level).$trimmed;
                $level = max(0, $level + $this->countOpeningAdjustments($trimmed));

                // If the closing tag is on the same line, don't enter preserve mode
                $closePattern = $preserveMatch['close'];
                $closePatternInline = str_replace('^', '', substr($closePattern, 1, -1));
                $closesOnSameLine = preg_match($closePattern, $trimmed) || preg_match('/'.$closePatternInline.'/', $trimmed);

                if (! $closesOnSameLine) {
                    $preserveBlock = ['close' => $preserveMatch['close']];
                }

                continue;
            }

            // Check if this line opens an indent-preserved block
            $indentPreserveMatch = null;
            foreach (self::INDENT_PRESERVE_BLOCKS as $block) {
                if (preg_match($block['open'], $trimmed)) {
                    $indentPreserveMatch = $block;
                    break;
                }
            }

            if ($indentPreserveMatch !== null) {
                $closingAdjust = $this->countClosingAdjustments($trimmed);
                $level = max(0, $level + $closingAdjust);
                $result[] = str_repeat($indent, $level).$trimmed;
                $indentPreserveLevel = $level + 1;
                $indentPreserveBlock = ['close' => $indentPreserveMatch['close']];

                continue;
            }

            // --- Handle lines that are continuations of a multi-line tag ---
            if ($inMultiLineTag) {
                // The braces of a `{{ }}` echo are delimiters, not nesting, so an
                // attribute like `{{ $attributes->class([` opens one level, not three.
                // Quoted strings are blanked too, so ICU strings ending in `}}` count as
                // literal braces rather than as the end of an echo.
                $tagLine = $this->stripBladeDelimiters($trimmed);
                $openBraces = $this->countChar($tagLine, '{') + $this->countChar($tagLine, '[');
                $closeBraces = $this->countChar($tagLine, '}') + $this->countChar($tagLine, ']');

                // A paren left open at the end of a line nests like a brace, and is
                // closed by the line that brings the paren depth back below it.
                $parenDepth += $this->countChar($tagLine, '(') - $this->countChar($tagLine, ')');
                while ($openParens !== [] && $parenDepth < end($openParens)) {
                    array_pop($openParens);
                    $closeBraces++;
                }
                if (str_ends_with($trimmed, '(') && ! preg_match('/^@\w+\s*\($/', $trimmed)) {
                    $openParens[] = $parenDepth;
                    $openBraces++;
                }

                $priorTagBraceOffset = $tagBraceOffset;
                if ($closeBraces > $openBraces) {
                    $braceDepth = max(0, $braceDepth - ($closeBraces - $openBraces));
                    if ($braceDepth === 0) {
                        $tagBraceOffset = 0;
                    }
                }

                // Handle multiline attribute values (e.g. x-on:click="...\n...\n")
                if ($inMultiLineAttrValue) {
                    if ($trimmed === '"' || $trimmed === "'") {
                        // Closing quote — same indent as the attribute that opened it.
                        // A paren still open here was only text, so it nests nothing.
                        $braceDepth = max(0, $braceDepth - count($openParens));
                        $openParens = [];
                        $parenDepth = 0;
                        $result[] = str_repeat($indent, $level + 1 + $braceDepth + $directiveDepth + $tagBraceOffset).$trimmed;
                        $inMultiLineAttrValue = false;
                    } else {
                        // Lines starting with } or ] where opens >= closes (e.g. "} else {")
                        // need a leading-close adjustment since the pre-check only handles
                        // the case where closes > opens
                        $leadingClose = $braceDepth > 0
                            && (bool) preg_match('/^[}\])]/', $trimmed)
                            && $closeBraces > 0
                            && $openBraces >= $closeBraces ? 1 : 0;
                        if ($leadingClose) {
                            $braceDepth--;
                        }

                        // Content inside multiline attribute value — one extra indent
                        // Ternary operators track cumulative depth for nested ternaries
                        if (preg_match('/^\?(?:\s|$)/', $trimmed)) {
                            $ternaryDepth++;
                        } elseif (! preg_match('/^:(?:\s|$)/', $trimmed)) {
                            $ternaryDepth = 0;
                        }
                        $continuation = $ternaryDepth > 0 ? $ternaryDepth : (preg_match('/^\./', $trimmed) ? 1 : 0);
                        $result[] = str_repeat($indent, $level + 2 + $braceDepth + $directiveDepth + $tagBraceOffset + $continuation).$trimmed;

                        // Remaining opens after accounting for the leading close
                        if ($leadingClose && $openBraces > ($closeBraces - $leadingClose)) {
                            $braceDepth += $openBraces - ($closeBraces - $leadingClose);
                        } elseif (! $leadingClose && $openBraces > $closeBraces) {
                            $braceDepth += $openBraces - $closeBraces;
                        }
                    }

                    continue;
                }

                // Lines like "} else {" close a level before they are written
                $leadingClose = $braceDepth > 0
                    && (bool) preg_match('/^[}\])]/', $trimmed)
                    && $closeBraces > 0
                    && $openBraces >= $closeBraces ? 1 : 0;
                $braceDepth -= $leadingClose;

                // Detect Blade directives inside multi-line tags (e.g. @if/@endif for conditional attributes)
                $isDirectiveLine = (bool) preg_match('/^@(\w+)/', $trimmed, $tagDirectiveMatch);
                $tagDirective = $isDirectiveLine ? '@'.$tagDirectiveMatch[1] : '';

                if ($isDirectiveLine && $this->isClosingDirective($tagDirective)) {
                    $directiveDepth = max(0, $directiveDepth - 1);
                    $result[] = str_repeat($indent, $level + 1 + $braceDepth + $directiveDepth).$trimmed;
                } elseif ($isDirectiveLine && $this->isMidblockLine($trimmed)) {
                    $result[] = str_repeat($indent, $level + 1 + $braceDepth + max(0, $directiveDepth - 1)).$trimmed;
                } else {
                    $closesTag = ! $braceDepth && (str_ends_with($trimmed, '>') || str_ends_with($trimmed, '/>'));
                    $startsWithClosingBracket = (bool) preg_match('/^\/?>/', $trimmed);
                    $closesTagWithBraces = $closesTag && ! $startsWithClosingBracket && (str_contains($trimmed, ']') || str_contains($trimmed, '}'));

                    // Ternary operators track cumulative depth for nested ternaries
                    if (preg_match('/^\?(?:\s|$)/', $trimmed)) {
                        $ternaryDepth++;
                    } elseif (! preg_match('/^:(?:\s|$)/', $trimmed)) {
                        $ternaryDepth = 0;
                    }
                    $continuation = $ternaryDepth > 0 ? $ternaryDepth : (preg_match('/^\./', $trimmed) ? 1 : 0);

                    if ($closesTag && $startsWithClosingBracket) {
                        $result[] = str_repeat($indent, $level).$trimmed;
                    } elseif ($closesTagWithBraces) {
                        $result[] = str_repeat($indent, $level + 1 + $priorTagBraceOffset).$trimmed;
                    } else {
                        $result[] = str_repeat($indent, $level + 1 + $braceDepth + $directiveDepth + $tagBraceOffset + $continuation).$trimmed;
                    }
                }

                if ($isDirectiveLine && $this->isOpeningDirective($tagDirective) && ! $this->isForelseEmpty($trimmed)) {
                    $isSingleLine = $this->closesOnSameLine($tagDirective, $trimmed);
                    if (! $isSingleLine) {
                        $directiveDepth++;
                    }
                }

                // Detect multiline attribute value opening (e.g. x-on:click="\n)
                if (str_ends_with($trimmed, '="') || str_ends_with($trimmed, "='")) {
                    $ternaryDepth = 0;
                    $inMultiLineAttrValue = true;
                }

                if ($openBraces + $leadingClose > $closeBraces) {
                    $braceDepth += $openBraces + $leadingClose - $closeBraces;
                }

                $closesTag = ! $braceDepth && (str_ends_with($trimmed, '>') || str_ends_with($trimmed, '/>'));
                if ($closesTag && ! $isDirectiveLine) {
                    $multiLineTagIsSelfClosing = str_ends_with($trimmed, '/>');
                    $inMultiLineTag = false;
                    $braceDepth = 0;
                    $directiveDepth = 0;
                    $tagBraceOffset = 0;
                    $inMultiLineAttrValue = false;
                    $openParens = [];
                    $parenDepth = 0;

                    if (! $multiLineTagIsSelfClosing && ! $multiLineTagIsVoid) {
                        $level++;
                        $htmlTagStack[] = $multiLineTagName;
                    }

                    // Account for closing tags on the same line as the tag close
                    foreach ($this->unmatchedTags($trimmed)['closes'] as $tagName) {
                        if ($htmlTagStack !== [] && self::closesTag($tagName, end($htmlTagStack))) {
                            array_pop($htmlTagStack);
                            $level = max(0, $level - 1);
                        }
                    }
                }

                continue;
            }

            // --- Normal line processing ---

            // Look-ahead: comment before midblock or case directive — align with the directive
            if (preg_match('/^\{\{--.*--\}\}$/', $trimmed)) {
                $nextTrimmed = $this->findNextNonEmptyLine($lines, $lineIndex + 1);
                if ($nextTrimmed !== null) {
                    if ($this->isMidblockLine($nextTrimmed)) {
                        // @else/@elseif sit one level shallower than the body
                        $result[] = str_repeat($indent, max(0, $level - 1)).$trimmed;

                        continue;
                    }

                    if ($this->isCaseDirective($nextTrimmed)) {
                        // @case/@default sit at the level just inside @switch — same as the
                        // current level when the previous case has already closed (or none yet)
                        $caseLevel = $inCaseBlock ? max(0, $level - 1) : $level;
                        $result[] = str_repeat($indent, $caseLevel).$trimmed;

                        continue;
                    }
                }
            }

            // Track brace/bracket nesting
            $strippedLine = $this->stripBladeDelimiters($trimmed);
            $openBraces = $this->countChar($strippedLine, '{') + $this->countChar($strippedLine, '[');
            $closeBraces = $this->countChar($strippedLine, '}') + $this->countChar($strippedLine, ']');

            // Lines starting with } or ] close a brace level before the line is written,
            // even if the line also opens a new brace (e.g. "} else {")
            $leadingClose = $braceDepth > 0 && (bool) preg_match('/^[}\]]/', $trimmed) ? 1 : 0;
            if ($leadingClose) {
                $braceDepth--;
            }

            if ($braceDepth > 0 && ($closeBraces - $leadingClose) > $openBraces) {
                $braceDepth = max(0, $braceDepth - (($closeBraces - $leadingClose) - $openBraces));
            }

            // Handle @case/@default
            if ($this->isCaseDirective($trimmed)) {
                if ($inCaseBlock) {
                    $level = max(0, $level - 1);
                }
                $result[] = str_repeat($indent, $level + $braceDepth).$trimmed;
                $level++;
                $inCaseBlock = true;

                if ($openBraces > $closeBraces) {
                    $braceDepth += $openBraces - $closeBraces;
                }

                continue;
            }

            // Closing a switch while case block is open
            if ($inCaseBlock && preg_match('/^@endswitch/', $trimmed)) {
                $level = max(0, $level - 1);
                $inCaseBlock = false;
            }

            // @break closes the current case block
            if ($inCaseBlock && preg_match('/^@break/', $trimmed)) {
                $result[] = str_repeat($indent, $level + $braceDepth).$trimmed;
                $level = max(0, $level - 1);
                $inCaseBlock = false;

                if ($openBraces > $closeBraces) {
                    $braceDepth += $openBraces - $closeBraces;
                }

                continue;
            }

            // Calculate indent adjustments
            $closingAdjust = $this->countClosingAdjustments($trimmed);

            // Consume forgotten closing tags from crossed HTML/Blade nesting
            // (HTML tags opened inside a directive block that was closed by @endif)
            $closingTagName = $this->leadingClosingTag($trimmed);
            if ($forgottenClosingTags !== [] && $closingAdjust < 0 && $closingTagName !== null) {
                $forgottenIndex = array_search($closingTagName, $forgottenClosingTags);
                if ($forgottenIndex !== false) {
                    $closingAdjust = 0;
                    array_splice($forgottenClosingTags, $forgottenIndex, 1);
                }
            }

            // Nor does a tag that never added a level take one away
            if ($closingTagName !== null && $closingAdjust < 0 && $this->closeInlineTag($inlineTags, $closingTagName, count($htmlTagStack))) {
                $closingAdjust = 0;
            }

            $midblockAdjust = $this->isMidblockLine($trimmed) ? -1 : 0;

            $level = max(0, $level + $closingAdjust + $midblockAdjust);

            // Continuation lines (starting with . operator) get an extra indent
            $continuation = $braceDepth > 0 && preg_match('/^\.(?:\s|$)/', $trimmed) ? 1 : 0;

            // Closing paren of a multi-line directive condition — align with the directive
            $directiveConditionClose = false;
            if ($inMultiLineDirectiveCondition && preg_match('/^\)/', $trimmed)) {
                $directiveConditionClose = true;
                $inMultiLineDirectiveCondition = false;
            }

            // For closing/midblock Blade directives, align with their opening directive
            // using min(currentLevel, stackLevel) to handle crossed HTML/Blade nesting
            $writeLevel = $level;
            if ($closingAdjust < 0 && preg_match('/^@end\w+/', $trimmed) && $directiveStack !== []) {
                $stackLevel = array_pop($directiveStack);
                $writeLevel = min($level, $stackLevel);

                // When HTML tags inflated the level beyond the directive's scope,
                // restore the level and track the forgotten closing tags by name
                if ($level > $stackLevel) {
                    $excess = $level - $stackLevel;
                    for ($k = 0; $k < $excess && $htmlTagStack !== []; $k++) {
                        $forgottenClosingTags[] = array_pop($htmlTagStack);
                    }
                    $level = $stackLevel;
                    $writeLevel = $stackLevel;
                }
            } elseif ($midblockAdjust < 0 && $directiveStack !== []) {
                $stackLevel = end($directiveStack);
                $writeLevel = min($level, $stackLevel);
            } elseif ($directiveConditionClose) {
                $writeLevel = max(0, $level - 1);
            }

            $result[] = str_repeat($indent, max(0, $writeLevel + $braceDepth + $continuation + $directiveArrayOffset)).$trimmed;

            if ($braceDepth <= $directiveArrayBraceDepth) {
                $directiveArrayOffset = 0;
            }

            // Undo midblock adjustment
            if ($midblockAdjust < 0) {
                $level -= $midblockAdjust;
            }

            // Increase brace depth after writing (account for leading close already applied)
            $remainingOpens = $openBraces - ($closeBraces - $leadingClose);
            if ($remainingOpens > 0) {
                if ($this->opensArrayInDirectiveArguments($trimmed)) {
                    $directiveArrayOffset = -1;
                    $directiveArrayBraceDepth = $braceDepth;
                }

                $braceDepth += $remainingOpens;
            }

            // Check for multi-line tag opening (static tags like <div or dynamic tags like <{{ $var }})
            $isDynamicTag = preg_match('/^<\{\{/', $trimmed) && ! str_starts_with($trimmed, '</');
            $multiLineMatch = [];
            if (($isDynamicTag || preg_match('/^<([\w:.-]+)/', $trimmed, $multiLineMatch)) && ! str_starts_with($trimmed, '</')) {
                $withoutTag = $isDynamicTag
                    ? (string) preg_replace('/^<\{\{.*?\}\}/', '', $trimmed, 1)
                    : (string) preg_replace('/<[\w:.-]+/', '', $trimmed, 1);
                $cleanedWithoutTag = str_replace(['->', '=>', '>='], '  ', $withoutTag);
                $cleanedWithoutTag = $this->maskExpressionAngles($cleanedWithoutTag);
                $cleanedWithoutTag = (string) preg_replace('/\{\{.*?\}\}|\{!!.*?!!\}/', '', $cleanedWithoutTag);
                $cleanedWithoutTag = (string) preg_replace('/"[^"]*"|\'[^\']*\'/', '', $cleanedWithoutTag);
                $hasClosingBracket = (bool) preg_match('/\/?>/', $cleanedWithoutTag);

                if (! $hasClosingBracket) {
                    $inMultiLineTag = true;
                    if ($isDynamicTag) {
                        $multiLineTagIsVoid = false;
                        $multiLineTagName = self::DYNAMIC_TAG;
                    } else {
                        $tagName = strtolower($multiLineMatch[1]);
                        $baseTag = explode(':', $tagName)[0] ?: $tagName;
                        $multiLineTagIsVoid = in_array($tagName, self::VOID_ELEMENTS) || in_array($baseTag, self::VOID_ELEMENTS)
                            || in_array($tagName, self::NO_INDENT_ELEMENTS);
                        $multiLineTagName = $tagName;
                    }
                    $multiLineTagIsSelfClosing = false;

                    // When the tag-opening line itself opens braces (e.g. <div x-data="{
                    // or <div @class([), offset so content aligns at the tag level
                    if ($braceDepth > 0) {
                        $tagBraceOffset = -1;
                    }

                    continue;
                }
            }

            // Track HTML tag closes for the tag stack (closing tags at line start)
            if ($closingAdjust < 0 && $closingTagName !== null) {
                array_pop($htmlTagStack);
            }

            // Apply opening adjustments after writing
            // Lines starting with text content have inline tags that shouldn't affect indentation
            $preOpeningLevel = $level;
            $startsWithTag = str_starts_with($trimmed, '<');
            $openingAdjust = $this->countOpeningAdjustments($trimmed, $startsWithTag);
            $level = max(0, $level + $openingAdjust);

            $tags = $this->unmatchedTags($trimmed);

            // A tag opened on an earlier line can also close at the end of this one,
            // as in "last words of a paragraph.</p>"
            if ($braceDepth === 0 && ! str_starts_with($trimmed, '@')) {
                // One at the start of the line has been accounted for already
                foreach (array_slice($tags['closes'], $closingTagName !== null ? 1 : 0) as $tagName) {
                    $forgottenIndex = array_search($tagName, $forgottenClosingTags);

                    if ($forgottenIndex !== false) {
                        array_splice($forgottenClosingTags, $forgottenIndex, 1);
                    } elseif (! $this->closeInlineTag($inlineTags, $tagName, count($htmlTagStack))
                        && $htmlTagStack !== [] && self::closesTag($tagName, end($htmlTagStack))) {
                        array_pop($htmlTagStack);
                        $level = max(0, $level - 1);
                    }
                }
            }

            // Track HTML tag opens for the tag stack
            if ($startsWithTag) {
                array_push($htmlTagStack, ...$tags['opens']);
            }

            foreach ($startsWithTag ? $tags['inline'] : [...$tags['opens'], ...$tags['inline']] as $tagName) {
                $inlineTags[] = ['name' => $tagName, 'depth' => count($htmlTagStack)];
            }

            // Track opening directive write level for stack-based alignment
            if (preg_match('/^@(\w+)/', $trimmed, $directiveStackMatch)) {
                $directiveForStack = '@'.$directiveStackMatch[1];
                if ($this->isOpeningDirective($directiveForStack) && ! $this->isForelseEmpty($trimmed)) {
                    $isInlinePhp = $directiveStackMatch[1] === 'php' && preg_match('/^@php\s*\(/', $trimmed);
                    $isInlineSection = $directiveStackMatch[1] === 'section' && preg_match('/^@section\s*\([^)]*,/', $trimmed);
                    $isSingleLine = $this->closesOnSameLine($directiveForStack, $trimmed);

                    if (! $isInlinePhp && ! $isInlineSection && ! $isSingleLine) {
                        $directiveStack[] = $preOpeningLevel;
                    }
                }

                // Detect multi-line directive condition: @if (, @elseif (, @unless (, etc.
                if (str_ends_with($trimmed, '(')) {
                    $inMultiLineDirectiveCondition = true;
                }
            }
        }

        return implode("\n", $result);
    }

    private function countOpeningAdjustments(string $line, bool $countHtmlTags = true): int
    {
        $count = 0;

        // Blade opening directives
        if (preg_match('/^@(\w+)/', $line, $directiveMatch)) {
            $directive = '@'.$directiveMatch[1];
            if ($this->isOpeningDirective($directive) && ! $this->isForelseEmpty($line)) {
                // @php(...) is an inline expression, not a block — no indent change
                // @section('name', 'value') with two arguments is an inline section
                if ($directiveMatch[1] === 'php' && preg_match('/^@php\s*\(/', $line)) {
                    // skip — inline @php expression
                } elseif ($directiveMatch[1] === 'section' && preg_match('/^@section\s*\([^)]*,/', $line)) {
                    // skip — inline @section('name', 'value')
                } elseif (! $this->closesOnSameLine($directive, $line)) {
                    $count++;
                }
            }
        }

        // Skip HTML tag counting for text-content lines (tags mid-text are inline)
        if (! $countHtmlTags) {
            return $count;
        }

        return $count + count($this->unmatchedTags($line)['opens']);
    }

    /**
     * The tags a line opens without closing, and closes without opening.
     *
     * Opens that don't add a level, because text runs on after them, are listed as inline.
     *
     * @return array{opens: list<string>, inline: list<string>, closes: list<string>} Tag names, in the order they appear
     */
    private function unmatchedTags(string $line): array
    {
        if (! str_contains($line, '<')) {
            return ['opens' => [], 'inline' => [], 'closes' => []];
        }

        // Expressions may hold anything, including tags in strings, and none of it
        // is markup on this line. Dynamic tags keep a name of their own.
        $line = (string) preg_replace('/<(\/?)\{\{.*?\}\}/', '<$1'.self::DYNAMIC_TAG, $line);
        $line = (string) preg_replace_callback(
            '/\{\{.*?\}\}|\{!!.*?!!\}/',
            fn (array $match): string => str_repeat('x', strlen($match[0])),
            $line,
        );

        // Neutralize PHP operators containing `>` so they don't prematurely
        // terminate attribute content in the tag regex (e.g. `=>` inside @class).
        // A `>=` right after a tag name is the tag's end followed by an equals sign.
        $line = $this->maskExpressionAngles((string) preg_replace('/=>|->|(?<=\s)>=/', '  ', $line));

        // HTML/component tags. Quoted attribute values are consumed as part of the
        // opening tag, so a tag written inside one is never seen.
        // The attribute quantifiers are possessive. Each alternative starts with a
        // different character, so giving characters back can never produce a
        // match — but without them a tag this pattern rejects has its attributes
        // retried every possible way until PCRE's backtrack limit is hit and the
        // whole line is abandoned.
        preg_match_all(
            '/<(\/?)([\w:.-]+)(?:\s(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+)?\s*>/s',
            $line,
            $matches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE,
        );

        $opens = [];
        $closes = [];

        foreach ($matches as $match) {
            $tagName = strtolower($match[2][0]);
            $baseTag = explode(':', $tagName)[0] ?: $tagName;

            if (
                in_array($tagName, self::VOID_ELEMENTS) || in_array($baseTag, self::VOID_ELEMENTS)
                || in_array($tagName, self::NO_INDENT_ELEMENTS) || str_ends_with($match[0][0], '/>')
            ) {
                continue;
            }

            if ($match[1][0] === '/') {
                for ($i = count($opens) - 1; $i >= 0 && ! self::closesTag($tagName, $opens[$i]['name']); $i--);

                if ($i >= 0) {
                    array_splice($opens, $i);
                } else {
                    $closes[] = $tagName;
                }

                continue;
            }

            // Inline elements and components with text after them don't open a level
            $isInlineOrComponent = in_array($tagName, self::INLINE_ELEMENTS)
                || ($tagName !== self::DYNAMIC_TAG && str_contains($tagName, '-')) || str_contains($tagName, ':');
            $following = substr($line, $match[0][1] + strlen($match[0][0]));

            $opens[] = [
                'name' => $tagName,
                'indents' => ! $isInlineOrComponent || trim((string) preg_replace('/<[^>]*>/', '', $following)) === '',
            ];
        }

        return [
            'opens' => array_column(array_filter($opens, fn (array $open): bool => $open['indents']), 'name'),
            'inline' => array_column(array_filter($opens, fn (array $open): bool => ! $open['indents']), 'name'),
            'closes' => $closes,
        ];
    }

    /**
     * Whether a closing tag's name closes the given open tag. Blade ignores the
     * name on a component's closing tag, so it is often shortened:
     * <x-slot:title> is closed by </x-slot>, and <flux:icon.check> by </flux:icon>.
     */
    private static function closesTag(string $closing, string $open): bool
    {
        return $closing === $open
            || str_starts_with($open, $closing.':')
            || str_starts_with($open, $closing.'.');
    }

    /**
     * Close the innermost open tag that added no level, if the closing tag is for it.
     *
     * @param  list<array{name: string, depth: int}>  $inlineTags
     */
    private function closeInlineTag(array &$inlineTags, string $closing, int $depth): bool
    {
        // Anything left over from inside an element that has since closed is gone
        while ($inlineTags !== [] && end($inlineTags)['depth'] > $depth) {
            array_pop($inlineTags);
        }

        $last = end($inlineTags);

        if ($last === false || $last['depth'] !== $depth || ! self::closesTag($closing, $last['name'])) {
            return false;
        }

        array_pop($inlineTags);

        return true;
    }

    /** The name of the tag closed at the start of a line, if there is one */
    private function leadingClosingTag(string $line): ?string
    {
        if (! preg_match('/^<\/([\w:.-]+|\{\{.*?\}\})\s*>/', $line, $match)) {
            return null;
        }

        return str_starts_with($match[1], '{{') ? self::DYNAMIC_TAG : strtolower($match[1]);
    }

    /**
     * Whether a block directive's arguments continue past this line inside an
     * array or other bracket, as in `@foreach ([`.
     */
    private function opensArrayInDirectiveArguments(string $line): bool
    {
        if (! preg_match('/^(@\w+)\s*\(/', $line, $match)) {
            return false;
        }

        if (! $this->isMidblockLine($line) && $this->countOpeningAdjustments($line, false) === 0) {
            return false;
        }

        $line = $this->stripBladeDelimiters($line);

        return $this->countChar($line, '(') > $this->countChar($line, ')');
    }

    private function countClosingAdjustments(string $line): int
    {
        $count = 0;

        // Blade closing directives
        if (preg_match('/^@(\w+)/', $line, $directiveMatch)) {
            $directive = '@'.$directiveMatch[1];
            if ($this->isClosingDirective($directive)) {
                $count--;
            }
        }

        // HTML/component closing tags at the start (static or dynamic)
        if (preg_match('/^<\/([\w:.-]+|\{\{.*?\}\})\s*>/', $line, $closeMatch)) {
            $closingTagName = strtolower($closeMatch[1]);
            if (! in_array($closingTagName, self::NO_INDENT_ELEMENTS)) {
                $count--;
            }
        }

        return $count;
    }

    /**
     * Blank out angle brackets that belong to a PHP expression rather than an
     * HTML tag boundary: comparisons inside a Blade directive's arguments
     * (e.g. `@class(['text-red-600' => $invoice->due > 0])`) or inside a
     * `{{ }}` / `{!! !!}` expression. Left alone they end the tag regex early,
     * so the tag never opens an indent level.
     */
    private function maskExpressionAngles(string $line): string
    {
        // Angles are only blanked inside a directive's arguments or a Blade
        // expression, so a line with no angle, or with neither, is returned as-is
        // without the character-by-character scan.
        if (strpbrk($line, '<>') === false || (! str_contains($line, '@') && ! str_contains($line, '{{') && ! str_contains($line, '{!!'))) {
            return $line;
        }

        $length = strlen($line);
        $quote = null;
        $parenDepth = 0;
        $expressionEnd = 0;

        for ($i = 0; $i < $length; $i++) {
            $char = $line[$i];

            if ($quote !== null) {
                if ($char === '\\') {
                    $i++;
                } elseif ($char === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($char === '"' || $char === "'") {
                $quote = $char;

                continue;
            }

            if ($parenDepth > 0) {
                if ($char === '(') {
                    $parenDepth++;
                } elseif ($char === ')') {
                    $parenDepth--;
                } elseif ($char === '<' || $char === '>') {
                    $line[$i] = ' ';
                }

                continue;
            }

            if ($i < $expressionEnd) {
                if ($char === '<' || $char === '>') {
                    $line[$i] = ' ';
                }

                continue;
            }

            // A directive's arguments run to the matching closing paren
            if ($char === '@' && preg_match('/^@\w+\s*\(/', substr($line, $i), $directiveMatch)) {
                $parenDepth = 1;
                $i += strlen($directiveMatch[0]) - 1;

                continue;
            }

            if ($char === '{' && preg_match('/^\{\{.*?\}\}|^\{!!.*?!!\}/', substr($line, $i), $expressionMatch)) {
                $expressionEnd = $i + strlen($expressionMatch[0]);
            }
        }

        return $line;
    }

    private function isOpeningDirective(string $directive): bool
    {
        return isset($this->directivePairs[strtolower($directive)]);
    }

    private function isClosingDirective(string $directive): bool
    {
        return isset($this->closingDirectives[strtolower($directive)]);
    }

    /** Whether an opening directive's closing directive also appears on the same line */
    private function closesOnSameLine(string $directive, string $line): bool
    {
        $closing = $this->directivePairs[strtolower($directive)] ?? null;

        return $closing !== null && stripos($line, $closing) !== false;
    }

    private function isCaseDirective(string $line): bool
    {
        if (preg_match('/^@(\w+)/', $line, $match)) {
            return in_array('@'.$match[1], self::CASE_DIRECTIVES);
        }

        return false;
    }

    private function isMidblockLine(string $line): bool
    {
        if ($this->isForelseEmpty($line)) {
            return true;
        }

        if (preg_match('/^@(\w+)/', $line, $match)) {
            return in_array('@'.$match[1], self::MIDBLOCK_DIRECTIVES);
        }

        return false;
    }

    /**
     * A bare `@empty` is the @forelse separator (like @else); only
     * `@empty(...)` opens its own block closed by @endempty.
     */
    private function isForelseEmpty(string $line): bool
    {
        return (bool) preg_match('/^@empty\b(?!\s*\()/', $line);
    }

    /**
     * @param  list<string>  $lines
     */
    private function findNextNonEmptyLine(array $lines, int $startIndex): ?string
    {
        for ($i = $startIndex; $i < count($lines); $i++) {
            $trimmed = trim($lines[$i]);
            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        return null;
    }

    /**
     * Blank out the braces that delimit a Blade expression ({{ }}, {!! !!},
     * {{{ }}}, {{-- --}}) so they aren't mistaken for nesting.
     */
    private function stripBladeExpressionDelimiters(string $line): string
    {
        $line = str_replace('{{{', '   ', $line);
        $line = str_replace('}}}', '   ', $line);
        $line = (string) preg_replace_callback('/\{\{--.*?--\}\}/', fn (array $m): string => str_repeat(' ', strlen($m[0])), $line);
        $line = str_replace('{!!', '   ', $line);
        $line = str_replace('!!}', '   ', $line);
        $line = str_replace('{{', '  ', $line);
        $line = str_replace('}}', '  ', $line);

        return $line;
    }

    /**
     * Strip Blade expression delimiters and quoted string contents
     * so their braces don't affect depth counting.
     */
    private function stripBladeDelimiters(string $line): string
    {
        // The result is only used to count braces, brackets and parens, and stripping
        // never adds any, so a line without them needs no work.
        if (strpbrk($line, '{}[]()') === false) {
            return $line;
        }

        $line = $this->stripBladeExpressionDelimiters($line);

        // Strip content inside quoted strings so braces in string literals
        // (e.g. ICU format strings like '{count, plural, one {# hour}}')
        // don't affect brace depth counting
        $line = (string) preg_replace_callback(
            '/([\'"])(?:(?!\1).)*\1/',
            fn (array $m): string => $m[1].str_repeat(' ', max(0, strlen($m[0]) - 2)).$m[1],
            $line,
        );

        return $line;
    }

    private function countChar(string $line, string $char): int
    {
        return substr_count($line, $char);
    }
}
