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
        $lines = explode("\n", self::normalize($markdown));
        $count = count($lines);
        $html = '';
        $buffer = [];
        $divs = [];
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

            if (str_starts_with($line, ':::')) {
                $html .= $this->convert($buffer);
                $buffer = [];

                [$name, $content] = $this->fencedDiv($lines, $index, $file);
                $inner = $this->convert($content);
                $divs[] = ['name' => $name, 'html' => $inner];
                $html .= '<div class="' . $name . '">' . "\n" . $inner . '</div>' . "\n";
                continue;
            }

            $buffer[] = $line;
        }

        $html .= $this->convert($buffer);

        return ['html' => $html, 'divs' => $divs];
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
     * @param list<string> $lines
     *
     * @return array{0: string, 1: list<string>}
     */
    private function fencedDiv(array $lines, int &$index, string $file): array
    {
        $line = $lines[$index];

        if (preg_match('/^:::\s*$/u', $line) === 1) {
            throw new ForkGenException(sprintf(
                '":::" requires a name in "%s" (line %d).',
                $file,
                $index + 1
            ));
        }

        if (preg_match('/^::: (.+)$/u', $line, $match) !== 1) {
            throw new ForkGenException(sprintf(
                'Malformed fenced div "%s" in "%s" (line %d).',
                trim($line),
                $file,
                $index + 1
            ));
        }

        $name = trim($match[1]);

        if (!FieldNames::isValid($name)) {
            throw new ForkGenException(sprintf(
                'Invalid fenced div name "%s" in "%s" (line %d).',
                $name,
                $file,
                $index + 1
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
                return [$name, $content];
            }

            if (str_starts_with($line, ':::')) {
                throw new ForkGenException(sprintf(
                    'Nested ":::" is not allowed in "%s" (line %d).',
                    $file,
                    $index + 1
                ));
            }

            $content[] = $line;
        }

        throw new ForkGenException(sprintf(
            'Unclosed fenced div "%s" in "%s" (line %d).',
            $name,
            $file,
            $opening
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
