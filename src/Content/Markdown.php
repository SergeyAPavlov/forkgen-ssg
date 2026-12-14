<?php

declare(strict_types=1);

namespace ForkGen\Content;

use ForkGen\Exceptions\ForkGenException;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\MarkdownConverter;

/**
 * Markdown rendering with the GFM set of docs/spec.md, section 6.3, plus fenced div
 * extraction of section 6.4.
 *
 * A fenced div ("::: note" ... ":::") is rendered as "<div class=\"note\">...</div>"
 * inside the document and is also returned separately, so "{{ note }}" gets the
 * content without the wrapper.
 */
final class Markdown
{
    private readonly MarkdownConverter $converter;

    public function __construct()
    {
        $environment = new Environment([
            'html_input' => 'allow',
            'allow_unsafe_links' => true,
        ]);

        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new TableExtension());
        $environment->addExtension(new StrikethroughExtension());
        $environment->addExtension(new AutolinkExtension());

        $this->converter = new MarkdownConverter($environment);
    }

    /**
     * @return array{html: string, divs: list<array{name: string, html: string}>}
     *
     * @throws ForkGenException on malformed fenced divs
     */
    public function render(string $markdown, string $file): array
    {
        $html = '';
        $divs = [];

        foreach (self::segments(explode("\n", self::normalize($markdown)), $file) as $segment) {
            $inner = $this->convert($segment['lines']);

            if ($segment['div'] === null) {
                $html .= $inner;
                continue;
            }

            $divs[] = ['name' => $segment['div'], 'html' => $inner];
            $html .= '<div class="' . $segment['div'] . '">' . "\n" . $inner . '</div>' . "\n";
        }

        return ['html' => $html, 'divs' => $divs];
    }

    /**
     * Fenced div names of a document in order, without rendering: the validation phase
     * reports a broken div before any page is forked (docs/spec.md, sections 6.4 and 12.1).
     *
     * @return list<string>
     *
     * @throws ForkGenException on malformed fenced divs
     */
    public static function divNames(string $markdown, string $file): array
    {
        $names = [];

        foreach (self::segments(explode("\n", self::normalize($markdown)), $file) as $segment) {
            if ($segment['div'] !== null) {
                $names[] = $segment['div'];
            }
        }

        return $names;
    }

    /**
     * Normalizes line endings and strips a UTF-8 BOM (docs/spec.md, section 3.2).
     */
    public static function normalize(string $text): string
    {
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }

        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    /**
     * Splits a document into top-level segments: plain Markdown lines and fenced divs
     * (docs/spec.md, section 6.4). Rendering and validation share this single parser, so a
     * div that renders is a div that validation has already seen.
     *
     * @param list<string> $lines
     *
     * @return \Generator<int, array{div: string|null, lines: list<string>}>
     *
     * @throws ForkGenException on malformed fenced divs
     */
    private static function segments(array $lines, string $file): \Generator
    {
        $buffer = [];
        $count = count($lines);
        $fence = null;

        for ($index = 0; $index < $count; $index++) {
            $line = $lines[$index];

            if ($fence !== null) {
                $buffer[] = $line;

                if (preg_match('/^ {0,3}' . preg_quote($fence, '/') . '{3,}\s*$/u', $line) === 1) {
                    $fence = null;
                }

                continue;
            }

            if (preg_match('/^ {0,3}(`{3,}|~{3,})/u', $line, $match) === 1) {
                $fence = $match[1][0];
                $buffer[] = $line;
                continue;
            }

            if (!str_starts_with($line, ':::')) {
                $buffer[] = $line;
                continue;
            }

            if ($buffer !== []) {
                yield ['div' => null, 'lines' => $buffer];
                $buffer = [];
            }

            yield self::fencedDiv($lines, $index, $file);
        }

        if ($buffer !== []) {
            yield ['div' => null, 'lines' => $buffer];
        }
    }

    /**
     * Reads the fenced div that opens at $index and leaves $index on its closing line.
     *
     * @param list<string> $lines
     *
     * @return array{div: string, lines: list<string>}
     *
     * @throws ForkGenException on malformed fenced divs
     */
    private static function fencedDiv(array $lines, int &$index, string $file): array
    {
        $line = $lines[$index];

        if (preg_match('/^:::\s*$/u', $line) === 1) {
            throw new ForkGenException(sprintf(
                '":::" requires a name in "%s" (line %d).',
                $file,
                $index + 1,
            ));
        }

        if (preg_match('/^::: (.+)$/u', $line, $match) !== 1) {
            throw new ForkGenException(sprintf(
                'Malformed fenced div "%s" in "%s" (line %d).',
                trim($line),
                $file,
                $index + 1,
            ));
        }

        $name = trim($match[1]);

        if (!FieldNames::isValid($name)) {
            throw new ForkGenException(sprintf(
                'Invalid fenced div name "%s" in "%s" (line %d).',
                $name,
                $file,
                $index + 1,
            ));
        }

        $content = [];
        $fence = null;
        $opening = $index + 1;
        $count = count($lines);

        for ($index++; $index < $count; $index++) {
            $line = $lines[$index];

            if ($fence !== null) {
                $content[] = $line;

                if (preg_match('/^ {0,3}' . preg_quote($fence, '/') . '{3,}\s*$/u', $line) === 1) {
                    $fence = null;
                }

                continue;
            }

            if (preg_match('/^ {0,3}(`{3,}|~{3,})/u', $line, $match) === 1) {
                $fence = $match[1][0];
                $content[] = $line;
                continue;
            }

            if (preg_match('/^:::\s*$/u', $line) === 1) {
                return ['div' => $name, 'lines' => $content];
            }

            if (str_starts_with($line, ':::')) {
                throw new ForkGenException(sprintf(
                    'Nested ":::" is not allowed in "%s" (line %d).',
                    $file,
                    $index + 1,
                ));
            }

            $content[] = $line;
        }

        throw new ForkGenException(sprintf(
            'Unclosed fenced div "%s" in "%s" (line %d).',
            $name,
            $file,
            $opening,
        ));
    }

    /**
     * @param list<string> $lines
     */
    private function convert(array $lines): string
    {
        $text = implode("\n", $lines);

        if (trim($text) === '') {
            return '';
        }

        return $this->converter->convert($text)->getContent();
    }
}
