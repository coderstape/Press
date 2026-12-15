<?php

namespace coderstape\Press\Images;

/**
 * The pure half of press:images-to-imagin: finds the old-style photos in
 * an authored source (an `img:` head and raw <img> tags) and swaps them
 * for what a post written today carries (no `img:` head, and
 * @imagin(...) shortcodes). No database, no network, no Imagin.
 */
class PostImages
{
    /**
     * Matches the source the way PressFileParser splits it.
     */
    protected const SPLIT = '/^(\-{3}.*?\-{3})(.*)$/s';

    protected const TAG = '/<img\b[^>]*>/i';

    /**
     * The `img:` head. The value stops before a closing --- written on
     * the same line (real posts have 'img: photo.jpg---'), and never
     * runs on to the next line when the head is empty.
     */
    protected const COVER = '/^[ \t]*img[ \t]*:[ \t]*(?=\S)((?:(?!-{3}$)[^\r\n])+)/m';

    /**
     * The cover named by the `img:` head, or null.
     */
    public static function cover(string $source): ?string
    {
        if (! preg_match(static::SPLIT, $source, $parts)
            || ! preg_match(static::COVER, $parts[1], $match)) {
            return null;
        }

        return static::url($match[1]);
    }

    /**
     * Every <img> tag in the body, in order, verbatim duplicates included.
     *
     * @return array<int, array{tag: string, url: string, alt: string, class: string}>
     */
    public static function tags(string $source): array
    {
        $body = preg_match(static::SPLIT, $source, $parts) ? $parts[2] : $source;

        preg_match_all(static::TAG, $body, $matches);

        return array_map(fn ($tag) => [
            'tag' => $tag,
            'url' => static::url(static::attribute($tag, 'src')),
            'alt' => trim(html_entity_decode(static::attribute($tag, 'alt'), ENT_QUOTES | ENT_HTML5)),
            'class' => trim(preg_replace('/\s+/', ' ', static::attribute($tag, 'class'))),
        ], $matches[0]);
    }

    /**
     * An authored address, repaired: stray whitespace and line breaks
     * inside the quotes, and the one-slash 'https:/www.' typo that made
     * browsers read it as a path on the current page.
     */
    public static function url(string $value): string
    {
        $value = preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $value) ?? trim($value);

        return preg_replace('#^(https?):/(?!/)#i', '$1://', $value);
    }

    /**
     * The library key inside an address Imagin's processor made, or null.
     * Some covers were pasted as the sized address of a photo that is
     * already in the library, on a CDN the site has since left.
     */
    public static function libraryKey(string $url): ?string
    {
        $payload = json_decode((string) base64_decode(basename((string) parse_url($url, PHP_URL_PATH)), true), true);

        return is_array($payload) && is_string($payload['key'] ?? null) ? ltrim($payload['key'], '/') : null;
    }

    /**
     * The shortcode a post written today would carry. ImaginShortcode
     * accepts single-quoted literals with no quote inside them, so a
     * value that cannot be written that way is dropped rather than
     * producing a directive that prints as text.
     */
    public static function shortcode(string $location, int $width, int $height, string $class = ''): string
    {
        $pairs = ['location' => $location, 'width' => $width, 'height' => $height];

        if ($class !== '' && ! str_contains($class, "'")) {
            $pairs['class'] = $class;
        }

        return '@imagin(' . implode(', ', array_map(
            fn ($key, $value) => "'{$key}' => '{$value}'",
            array_keys($pairs),
            $pairs
        )) . ')';
    }

    /**
     * Replace tags by POSITION (the index tags() returned), so the same
     * photo used twice in one post gets two locations.
     *
     * @param  array<int, string>  $shortcodes  tag index => shortcode
     * @return string|null  null when $html does not carry the same tags
     *                      in the same order -- never guess which is which
     */
    public static function swap(string $html, array $tags, array $shortcodes): ?string
    {
        $head = '';

        if (preg_match(static::SPLIT, $html, $parts)) {
            [, $head, $html] = $parts;
        }

        preg_match_all(static::TAG, $html, $found);

        // Line endings aside: the markdown parser turns the \r\n some
        // writers have INSIDE a tag into \n.
        $plain = fn ($tags) => preg_replace('/\r\n?/', "\n", $tags);

        if ($plain($found[0]) !== $plain(array_column($tags, 'tag'))) {
            return null;
        }

        $index = -1;

        return $head . preg_replace_callback(static::TAG, function ($match) use (&$index, $shortcodes) {
            $index++;

            return $shortcodes[$index] ?? $match[0];
        }, $html);
    }

    /**
     * Drop the `img:` head. The template shows the Imagin cover only when
     * the post has no `img`.
     */
    public static function withoutCover(string $source): string
    {
        return preg_replace_callback(static::SPLIT, fn ($parts) => preg_replace(
            substr(static::COVER, 0, -2) . '\R?/m', '', $parts[1], 1
        ) . $parts[2], $source, 1);
    }

    /**
     * Rendered HTML with every photo reduced to one token, so two
     * renderings can be compared for a change in anything BUT the photos.
     */
    public static function skeleton(string $html): string
    {
        $html = preg_replace([static::TAG, "/@imagin\((?:[^()']|'[^']*')*\)/"], '[photo]', $html);
        $html = preg_replace('#<p>\s*\[photo\]\s*</p>#', '[photo]', $html);

        return trim(preg_replace('/\s+/', ' ', $html));
    }

    protected static function attribute(string $tag, string $name): string
    {
        return preg_match('/\s' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $tag, $match)
            ? ($match[1] !== '' ? $match[1] : ($match[2] ?? ''))
            : '';
    }
}
