<?php

declare(strict_types=1);

namespace MicroCms;

/**
 * Converts clean Markdown into a Payload/Lexical-compatible AST structure
 * so Astro's RichText.astro / lexicalToHtml.ts renders content with zero changes.
 */
final class MarkdownToLexical
{
    public static function convert(mixed $input): ?array
    {
        if ($input === null || $input === '') {
            return null;
        }

        // Preserve if caller already passed a valid Lexical AST
        if (is_array($input) && isset($input['root']['children']) && is_array($input['root']['children'])) {
            return $input;
        }

        $markdown = is_string($input) ? str_replace(["\r\n", "\r"], "\n", trim($input)) : '';
        if ($markdown === '') {
            return null;
        }

        $lines = explode("\n", $markdown);
        $children = [];
        $count = count($lines);
        $i = 0;

        while ($i < $count) {
            $line = $lines[$i];
            $trimmed = trim($line);

            if ($trimmed === '') {
                $i++;
                continue;
            }

            // Fenced code block
            if (str_starts_with($trimmed, '```')) {
                $i++;
                $codeLines = [];
                while ($i < $count && !str_starts_with(trim($lines[$i]), '```')) {
                    $codeLines[] = $lines[$i];
                    $i++;
                }
                if ($i < $count) {
                    $i++; // consume closing fence
                }
                $children[] = [
                    'type' => 'code',
                    'version' => 1,
                    'children' => [
                        ['type' => 'text', 'text' => implode("\n", $codeLines), 'format' => 0, 'version' => 1],
                    ],
                ];
                continue;
            }

            // Horizontal rule
            if (preg_match('/^(\*{3,}|-{3,}|_{3,})$/', $trimmed) === 1) {
                $children[] = ['type' => 'horizontalrule', 'version' => 1];
                $i++;
                continue;
            }

            // Heading (# to ######)
            if (preg_match('/^(#{1,6})\s+(.+)$/', $trimmed, $m) === 1) {
                $level = strlen($m[1]);
                $children[] = [
                    'type' => 'heading',
                    'tag' => "h{$level}",
                    'version' => 1,
                    'children' => self::parseInline(trim($m[2])),
                ];
                $i++;
                continue;
            }

            // Standalone image: ![alt](url "optional caption")
            if (preg_match('/^!\[([^\]]*)\]\(([^\s\)]+)(?:\s+"([^"]*)")?\)$/', $trimmed, $m) === 1) {
                $children[] = [
                    'type' => 'upload',
                    'version' => 1,
                    'value' => [
                        'alt' => $m[1],
                        'url' => $m[2],
                        'caption' => $m[3] ?? null,
                    ],
                ];
                $i++;
                continue;
            }

            // Blockquote
            if (str_starts_with($trimmed, '>')) {
                $quoteLines = [];
                while ($i < $count && str_starts_with(trim($lines[$i]), '>')) {
                    $quoteLines[] = ltrim(substr(trim($lines[$i]), 1));
                    $i++;
                }
                $children[] = [
                    'type' => 'quote',
                    'version' => 1,
                    'children' => self::parseInline(implode(' ', $quoteLines)),
                ];
                continue;
            }

            // Unordered list
            if (preg_match('/^[-*+]\s+(.+)$/', $trimmed) === 1) {
                $items = [];
                while ($i < $count && preg_match('/^[-*+]\s+(.+)$/', trim($lines[$i]), $m) === 1) {
                    $items[] = [
                        'type' => 'listitem',
                        'version' => 1,
                        'children' => self::parseInline(trim($m[1])),
                    ];
                    $i++;
                }
                $children[] = [
                    'type' => 'list',
                    'listType' => 'bullet',
                    'version' => 1,
                    'children' => $items,
                ];
                continue;
            }

            // Ordered list
            if (preg_match('/^\d+\.\s+(.+)$/', $trimmed) === 1) {
                $items = [];
                while ($i < $count && preg_match('/^\d+\.\s+(.+)$/', trim($lines[$i]), $m) === 1) {
                    $items[] = [
                        'type' => 'listitem',
                        'version' => 1,
                        'children' => self::parseInline(trim($m[1])),
                    ];
                    $i++;
                }
                $children[] = [
                    'type' => 'list',
                    'listType' => 'number',
                    'version' => 1,
                    'children' => $items,
                ];
                continue;
            }

            // Paragraph (collect consecutive plain lines)
            $paraLines = [];
            while ($i < $count) {
                $t = trim($lines[$i]);
                if (
                    $t === ''
                    || str_starts_with($t, '```')
                    || str_starts_with($t, '>')
                    || preg_match('/^(#{1,6})\s+/', $t) === 1
                    || preg_match('/^[-*+]\s+/', $t) === 1
                    || preg_match('/^\d+\.\s+/', $t) === 1
                    || preg_match('/^(\*{3,}|-{3,}|_{3,})$/', $t) === 1
                    || preg_match('/^!\[([^\]]*)\]\(([^\s\)]+)(?:\s+"([^"]*)")?\)$/', $t) === 1
                ) {
                    break;
                }
                $paraLines[] = $t;
                $i++;
            }

            $children[] = [
                'type' => 'paragraph',
                'version' => 1,
                'children' => self::parseInline(implode(' ', $paraLines)),
            ];
        }

        return [
            'root' => [
                'type' => 'root',
                'version' => 1,
                'direction' => 'ltr',
                'format' => '',
                'indent' => 0,
                'children' => $children,
            ],
        ];
    }

    /**
     * Inline parser supporting links, inline code, bold, italic, and strikethrough.
     * Lexical format bitmasks: 1=bold, 2=italic, 4=strikethrough, 8=underline, 16=code.
     */
    private static function parseInline(string $text): array
    {
        $pattern = '/(\[[^\]]+\]\([^\)]+\)|`[^`]+`|\*\*[^*]+\*\*|~~[^~]+~~|\*[^*]+\*)/';
        $parts = preg_split($pattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        if ($parts === false) {
            return [['type' => 'text', 'text' => $text, 'format' => 0, 'version' => 1]];
        }

        $nodes = [];
        foreach ($parts as $part) {
            if (preg_match('/^\[([^\]]+)\]\(([^\)]+)\)$/', $part, $m) === 1) {
                $url = trim($m[2]);
                $nodes[] = [
                    'type' => 'link',
                    'url' => $url,
                    'newTab' => str_starts_with($url, 'http://') || str_starts_with($url, 'https://'),
                    'version' => 1,
                    'children' => self::parseInline($m[1]),
                ];
            } elseif (strlen($part) >= 2 && str_starts_with($part, '`') && str_ends_with($part, '`')) {
                $nodes[] = [
                    'type' => 'text',
                    'text' => substr($part, 1, -1),
                    'format' => 16,
                    'version' => 1,
                ];
            } elseif (strlen($part) >= 4 && str_starts_with($part, '**') && str_ends_with($part, '**')) {
                $nodes[] = [
                    'type' => 'text',
                    'text' => substr($part, 2, -2),
                    'format' => 1,
                    'version' => 1,
                ];
            } elseif (strlen($part) >= 4 && str_starts_with($part, '~~') && str_ends_with($part, '~~')) {
                $nodes[] = [
                    'type' => 'text',
                    'text' => substr($part, 2, -2),
                    'format' => 4,
                    'version' => 1,
                ];
            } elseif (strlen($part) >= 2 && str_starts_with($part, '*') && str_ends_with($part, '*')) {
                $nodes[] = [
                    'type' => 'text',
                    'text' => substr($part, 1, -1),
                    'format' => 2,
                    'version' => 1,
                ];
            } else {
                $nodes[] = [
                    'type' => 'text',
                    'text' => $part,
                    'format' => 0,
                    'version' => 1,
                ];
            }
        }

        return $nodes;
    }
}
