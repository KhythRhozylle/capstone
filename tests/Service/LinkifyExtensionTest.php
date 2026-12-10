<?php

namespace App\Tests\Service;

use App\Twig\LinkifyExtension;
use PHPUnit\Framework\TestCase;

class LinkifyExtensionTest extends TestCase
{
    private function linkify(string $text): string
    {
        // The filter receives text Twig has already HTML-escaped (preEscape: 'html').
        return (new LinkifyExtension())->linkify(htmlspecialchars($text, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8'));
    }

    public function testWebAddressesBecomeLinksThatOpenInANewTab(): void
    {
        self::assertSame(
            'Apply at <a href="https://forms.gle/abc123" target="_blank" rel="noopener noreferrer">https://forms.gle/abc123</a> today.',
            $this->linkify('Apply at https://forms.gle/abc123 today.'),
        );
    }

    public function testWwwAddressesGetHttps(): void
    {
        self::assertStringContainsString('<a href="https://www.norsu.edu.ph/sas"', $this->linkify('See www.norsu.edu.ph/sas for more.'));
    }

    public function testSentencePunctuationStaysOutsideTheLink(): void
    {
        self::assertSame(
            'Go to <a href="https://norsu.edu.ph" target="_blank" rel="noopener noreferrer">https://norsu.edu.ph</a>.',
            $this->linkify('Go to https://norsu.edu.ph.'),
        );
        self::assertStringContainsString('href="https://example.test/a?b=1&amp;c=2"', $this->linkify('(https://example.test/a?b=1&c=2)'));
        self::assertStringEndsWith('</a>)', $this->linkify('(https://example.test/a?b=1&c=2)'));
    }

    public function testMarkupAndScriptLinksAreNeverTrusted(): void
    {
        $html = $this->linkify('<script>alert(1)</script> javascript:alert(1) "https://x.test/"onmouseover="alert(1)"');
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('href="javascript', $html);
        self::assertStringNotContainsString(' onmouseover=', $html);
    }

    public function testFirstLinkIsTheFirstAddressWrittenInTheGuide(): void
    {
        $extension = new LinkifyExtension();
        self::assertSame('https://forms.gle/abc123', $extension->firstLink("Step 1. Fill out https://forms.gle/abc123.
Step 2. See https://norsu.edu.ph"));
        self::assertSame('https://www.norsu.edu.ph/sas', $extension->firstLink('Details on www.norsu.edu.ph/sas, thanks'));
        self::assertSame('https://example.test/a?b=1&c=2', $extension->firstLink('(https://example.test/a?b=1&c=2)'));
        self::assertNull($extension->firstLink('No address here, just javascript:alert(1)'));
    }

    public function testTextWithoutAddressesIsUnchanged(): void
    {
        self::assertSame('Bring your ID &amp; form 137.', $this->linkify('Bring your ID & form 137.'));
    }
}
