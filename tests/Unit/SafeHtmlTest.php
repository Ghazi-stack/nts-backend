<?php

namespace Tests\Unit;

use App\Support\SafeHtml;
use PHPUnit\Framework\TestCase;

class SafeHtmlTest extends TestCase
{
    /** @dataProvider safe */
    public function test_safe_html_is_kept_exactly(string $html): void
    {
        $this->assertSame($html, SafeHtml::clean($html));
    }

    public static function safe(): array
    {
        return array_map(fn ($html) => [$html], [
            'Plain text & more',
            '<h2 style="text-align: center;">Dell PSU</h2><p>750W<br>80+ <strong>Gold</strong></p>',
            '<ul class="specs"><li>One</li><li>Two</li></ul>',
            '<table border="1" cellpadding="4"><tbody><tr><td colspan="2">12 &gt; 10</td></tr></tbody></table>',
            '<a href="https://example.com/a?b=1&amp;c=2" target="_blank" rel="noopener">Link</a> <a href="/shop">Shop</a>',
            '<div style="background-image: url(\'https://cdn.example.com/bg.png\')">x</div>',
            '<img src="https://cdn.example.com/a.webp" alt="A" width="300" loading="lazy" />',
            '<iframe src="https://www.youtube.com/embed/abc123" width="560" height="315" allowfullscreen></iframe>',
        ]);
    }

    /** @dataProvider attacks */
    public function test_scripts_are_removed(string $html): void
    {
        $clean = SafeHtml::clean("<p>Before</p>{$html}<p>After</p>");
        $this->assertStringContainsString('<p>Before</p>', $clean);
        $this->assertDoesNotMatchRegularExpression('~<script|<svg|<style|<object|<form|<base|\son\w+\s*=|javascript:|evil\.example~i', html_entity_decode($clean));
        $this->assertTrue(SafeHtml::isSafe($clean), $clean);
    }

    public static function attacks(): array
    {
        return array_map(fn ($html) => [$html], [
            '<script>alert(1)</script>',
            '<SCRIPT SRC="https://evil.example/x.js"></SCRIPT>',
            '<img src="x" onerror="alert(1)">',
            '<img src=x onerror=alert(1)>',
            '<img/src="x"/onerror="alert(1)">',
            '<a href="javascript:alert(1)">x</a>',
            '<a href="java&#115;cript:alert(1)">x</a>',
            "<a href=\"java\nscript:alert(1)\">x</a>",
            '<svg><script>alert(1)</script></svg>',
            '<svg onload="alert(1)"></svg>',
            '<iframe src="https://evil.example/"></iframe>',
            '<iframe src="https://www.youtube.com/embed/a" src="https://evil.example/"></iframe>',
            '<iframe srcdoc="<script>alert(1)</script>"></iframe>',
            '<style>@import "https://evil.example/a.css";</style>',
            '<div style="background:url(javascript:alert(1))">x</div>',
            '<object data="https://evil.example/a.swf"></object>',
            '<form action="https://evil.example/"><input name="card"></form>',
            '<base href="https://evil.example/">',
        ]);
    }

    public function test_the_formatting_around_a_removed_script_stays(): void
    {
        $this->assertSame(
            '<h2 style="text-align:center;">Dell</h2><section><p class="a">Text</p></section>',
            SafeHtml::clean('<h2 style="text-align:center;">Dell</h2><section><p class="a" onclick="x()">Text</p></section>')
        );
        $this->assertNull(SafeHtml::clean(null));
    }
}
