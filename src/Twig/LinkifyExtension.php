<?php

namespace App\Twig;

use Twig\Attribute\AsTwigFilter;

class LinkifyExtension
{
    /**
     * Turns http(s):// and www. addresses in already-escaped text into links that open in a new tab.
     * Twig escapes the text first (preEscape), so nothing the author typed can become markup.
     */
    #[AsTwigFilter('linkify', isSafe: ['html'], preEscape: 'html')]
    public function linkify(string $escaped): string
    {
        return preg_replace_callback(
            '~\b(?:https?://|www\.)(?:(?!&quot;|&#0?39;|&lt;|&gt;)\S)+~i',
            static function (array $match): string {
                [$url, $trail] = self::splitTrailingPunctuation($match[0]);

                return \sprintf('<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>%s', self::withScheme($url), $url, $trail);
            },
            $escaped,
        ) ?? $escaped;
    }

    /** The first web address written in plain text, ready to open; null when there is none. */
    #[AsTwigFilter('first_link')]
    public function firstLink(string $text): ?string
    {
        if (!preg_match('~\b(?:https?://|www\.)[^\s<>"\']+~i', $text, $match)) {
            return null;
        }
        [$url] = self::splitTrailingPunctuation($match[0]);

        return '' === $url ? null : self::withScheme($url);
    }

    /** Sentence punctuation after an address belongs to the sentence, not the link. */
    private static function splitTrailingPunctuation(string $url): array
    {
        $trail = '';
        while ('' !== $url && (str_contains('.,;:!?', $url[-1]) || (')' === $url[-1] && !str_contains($url, '(')))) {
            $trail = $url[-1].$trail;
            $url = substr($url, 0, -1);
        }

        return [$url, $trail];
    }

    private static function withScheme(string $url): string
    {
        return 0 === stripos($url, 'www.') ? 'https://'.$url : $url;
    }
}
