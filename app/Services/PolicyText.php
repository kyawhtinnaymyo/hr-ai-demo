<?php

namespace App\Services;

/** Policy text is kept as one editable text with "<!-- page N -->" markers between the pages. */
final class PolicyText
{
    /** Split the text into pages. No markers means one page. Empty text means no pages. */
    public static function pages(string $text): array
    {
        $parts = preg_split('/<!--\s*page\s*(\d+)[^>]*-->/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return [];
        }
        if (count($parts) === 1) {
            return trim($text) === '' ? [] : [['page' => 1, 'text' => $text]];
        }

        $pages = [];
        for ($i = 1; $i < count($parts); $i += 2) {
            $body = $parts[$i + 1] ?? '';
            if (trim($body) !== '') {
                $pages[] = ['page' => (int) $parts[$i], 'text' => $body];
            }
        }
        if (trim($parts[0]) !== '') { // text before the first marker belongs to page 1
            array_unshift($pages, ['page' => 1, 'text' => $parts[0]]);
        }

        return $pages;
    }

    public static function fromPages(array $pages): string
    {
        return implode("\n\n", array_map(
            fn ($p) => "<!-- page {$p['page']} -->\n" . trim($p['text']),
            $pages,
        ));
    }
}
