<?php

namespace App\Support;

use HTMLPurifier;
use HTMLPurifier_Config;

/**
 * Removes scripts, event handlers and unsafe links from rich text that is
 * shown on the storefront. HTML that contains only known-safe tags and
 * attributes is returned exactly as it was written; anything else is rebuilt
 * by HTMLPurifier.
 */
class SafeHtml
{
    private const TAGS = 'a|abbr|address|article|aside|b|bdi|bdo|big|blockquote|br|caption|center|cite|code|col|colgroup|dd|del|details|dfn|div|dl|dt|em|figcaption|figure|font|footer|h[1-6]|header|hr|i|iframe|img|ins|kbd|li|main|mark|nav|ol|p|picture|pre|q|s|samp|section|small|source|span|strike|strong|sub|summary|sup|table|tbody|td|tfoot|th|thead|time|tr|tt|u|ul|var|video|audio|wbr';

    private const ATTRIBUTES = 'abbr|align|allow|allowfullscreen|alt|aria-[a-z]+|autoplay|bgcolor|border|cellpadding|cellspacing|cite|class|color|cols|colspan|controls|datetime|dir|face|frameborder|headers|height|href|hspace|id|lang|loading|loop|media|muted|name|open|playsinline|poster|preload|referrerpolicy|rel|reversed|role|rowspan|scope|size|sizes|span|src|srcset|start|style|summary|tabindex|target|title|type|valign|value|vspace|width';

    private const URL_ATTRIBUTES = ['href', 'src', 'cite', 'poster'];

    private const FRAMES = '%\Ahttps://(www\.youtube(-nocookie)?\.com/embed/|player\.vimeo\.com/video/|www\.google\.com/maps/embed|maps\.google\.com/maps\?)%';

    private static ?HTMLPurifier $purifier = null;

    public static function clean(?string $html): ?string
    {
        if ($html === null || !str_contains($html, '<') || self::isSafe($html)) {
            return $html;
        }

        return self::purifier()->purify($html);
    }

    /** True only when every tag, attribute and link is on the lists above. */
    public static function isSafe(string $html): bool
    {
        if (!mb_check_encoding($html, 'UTF-8')) {
            return false;
        }
        $attribute = '\s+([a-zA-Z-]+)(?:\s*=\s*(?:"([^"<>]*)"|\'([^\'<>]*)\'))?';
        $found = preg_match_all('~<(/?)([a-zA-Z][a-zA-Z0-9]*)((?:' . $attribute . ')*+)\s*/?>~', $html, $tags, PREG_SET_ORDER);
        // Every "<" must belong to one of the tags just read.
        if ($found === false || $found !== substr_count($html, '<')) {
            return false;
        }

        foreach ($tags as $tag) {
            $name = strtolower($tag[2]);
            if (!preg_match('~\A(?:' . self::TAGS . ')\z~', $name)) {
                return false;
            }
            $source = null;
            preg_match_all('~' . $attribute . '~', $tag[3] ?? '', $attributes, PREG_SET_ORDER);
            foreach ($attributes as $match) {
                $key = strtolower($match[1]);
                $value = html_entity_decode(($match[2] ?? '') . ($match[3] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (!preg_match('~\A(?:' . self::ATTRIBUTES . ')\z~', $key)
                    || (in_array($key, self::URL_ATTRIBUTES, true) && !self::safeUrl($value, $name === 'img'))
                    || ($key === 'style' && !self::safeStyle($value))) {
                    return false;
                }
                if ($key === 'src') {
                    // A second src is ignored by browsers but not by this loop.
                    if ($source !== null) {
                        return false;
                    }
                    $source = $value;
                }
            }
            if ($name === 'iframe' && $source !== null && !preg_match(self::FRAMES, $source)) {
                return false;
            }
        }

        return true;
    }

    private static function safeUrl(string $url, bool $isImage): bool
    {
        // Browsers skip these characters inside a scheme ("java\nscript:").
        $url = preg_replace('/[\x00-\x20\x7F]+/', '', $url);
        if (!preg_match('~\A([^/?#:]*):~', $url, $scheme)) {
            return true;
        }

        return in_array(strtolower($scheme[1]), ['http', 'https', 'mailto', 'tel'], true)
            || ($isImage && preg_match('~\Adata:image/(png|jpe?g|gif|webp);base64,[A-Za-z0-9+/=]*\z~i', $url) === 1);
    }

    private static function safeStyle(string $style): bool
    {
        // Backslashes and comments can hide a keyword from this check.
        // url() is for images on the web or on this site only.
        return !preg_match('~\\\\|/\*|expression|url\s*\((?!\s*["\']?(https?://|/))|@import|behavior|binding|script:|position\s*:\s*(fixed|sticky)~i', $style);
    }

    private static function purifier(): HTMLPurifier
    {
        if (self::$purifier !== null) {
            return self::$purifier;
        }

        $config = HTMLPurifier_Config::createDefault();
        $config->set('Cache.DefinitionImpl', null);
        $config->set('HTML.DefinitionID', 'store-rich-text');
        $config->set('HTML.DefinitionRev', 1);
        $config->set('Attr.EnableID', true);
        $config->set('Attr.AllowedFrameTargets', ['_blank', '_self']);
        $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true, 'tel' => true, 'data' => true]);
        $config->set('HTML.SafeIframe', true);
        $config->set('URI.SafeIframeRegexp', self::FRAMES);
        $config->set('HTML.TargetNoopener', false);
        $config->set('HTML.TargetNoreferrer', false);

        $definition = $config->maybeGetRawHTMLDefinition();
        if ($definition) {
            foreach (['section', 'article', 'aside', 'header', 'footer', 'main', 'nav', 'figure', 'figcaption', 'details', 'summary'] as $block) {
                $definition->addElement($block, 'Block', 'Flow', 'Common');
            }
            $definition->addElement('mark', 'Inline', 'Inline', 'Common');
            $media = ['src' => 'URI', 'width' => 'Length', 'height' => 'Length', 'controls' => 'Bool', 'loop' => 'Bool', 'muted' => 'Bool', 'autoplay' => 'Bool', 'preload' => 'Enum#auto,metadata,none'];
            $definition->addElement('video', 'Block', 'Flow', 'Common', $media + ['poster' => 'URI', 'playsinline' => 'Bool']);
            $definition->addElement('audio', 'Block', 'Flow', 'Common', $media);
            $definition->addElement('source', 'Block', 'Empty', 'Common', ['src' => 'URI', 'type' => 'Text']);
            $definition->addAttribute('iframe', 'allowfullscreen', 'Bool');
            $definition->addAttribute('img', 'loading', 'Enum#lazy,eager');
        }

        return self::$purifier = new HTMLPurifier($config);
    }
}
