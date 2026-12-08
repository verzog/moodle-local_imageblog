<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Convert iMIS Smart Blogs "blocks" into Image blog post HTML.
 *
 * Ported from the verzog WordPress bridge `wormiss` (Wormiss_Blog_Import), which
 * is GPLv3+ like this plugin; the WordPress escaping/HTML helpers are replaced
 * with their Moodle equivalents (s(), clean_text(), clean_param(), get_string()).
 *
 * @package    local_imageblog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_imageblog\imis;

/**
 * Turns a decoded Smart Blogs post document (its "content" array of blocks) into
 * the body HTML, the public intro, the Conclusion (solution) and its reveal time,
 * and the header picture. Pure transformation: it reads no iMIS data itself and
 * writes nothing. Image and link addresses are resolved against the iMIS base URL
 * passed to the constructor.
 */
class block_converter {
    /** @var string[] Block types that are page furniture, never shown as body. */
    const SKIPPED = ['Category', 'Title', 'AuthorName', 'DatePublished', 'CommentCount', 'NoAccess'];

    /** @var string A text block left at the template's placeholder label. */
    const PLACEHOLDER = 'Text';

    /** @var string The opening of the template's placeholder prose. */
    const PLACEHOLDER_START = 'Lorem ipsum dolor';

    /** @var string The iMIS site base URL (no trailing slash), for absolute addresses. */
    private string $baseurl;

    /**
     * Build a converter bound to an iMIS base URL.
     *
     * @param string $baseurl The iMIS site base URL (e.g. https://members.example.org),
     *                        normally {@see client::base_url()}. Empty drops site-relative links.
     */
    public function __construct(string $baseurl = '') {
        $this->baseurl = rtrim(trim($baseurl), '/');
    }

    /**
     * A Smart Blogs post's blocks as HTML.
     *
     * @param array $data The decoded BlogPostData (expects a 'content' array of blocks).
     * @return array Keys: body (string), intro (string), solution (string), reveal (int Unix time),
     *               header (string image address), unknown (string[] unrecognised block types),
     *               ids (string[] every block id), legacy (bool, an old LegacyHtml post).
     */
    public function convert(array $data): array {
        $out = [
            'body'     => [],
            'intro'    => [],
            'solution' => [],
            'reveal'   => 0,
            'header'   => '',
            'unknown'  => [],
            'ids'      => self::block_ids((array)($data['content'] ?? [])),
            'legacy'   => false,
        ];
        $divided = false;
        $legacy  = false;
        foreach ((array)($data['content'] ?? []) as $block) {
            if (!is_array($block)) {
                continue;
            }
            $type  = (string)($block['type'] ?? '');
            $props = is_array($block['props'] ?? null) ? $block['props'] : [];
            $legacy = $legacy || $type === 'LegacyHtml';
            if ($type === 'Conclusion') {
                foreach ((array)($props['items'] ?? []) as $item) {
                    $html = is_array($item) ? $this->block_html($item, $out['unknown']) : '';
                    if ($html !== '') {
                        $out['solution'][] = $html;
                    }
                }
                $out['reveal'] = self::reveal_time((string)($props['revealAt'] ?? ''));
                continue;
            }
            if ($type === 'Separator' && ($props['orientation'] ?? '') !== 'vertical') {
                $divided = true;
            }
            if ($type === 'Image' && !$divided && $out['header'] === '') {
                $out['header'] = $this->address((string)($props['imageSrc'] ?? ($props['src'] ?? '')));
                continue;
            }
            $html = $this->block_html($block, $out['unknown']);
            if ($html === '') {
                continue;
            }
            $out['body'][] = $html;
            if (($block['visibleWhenRestricted'] ?? '') === 'visible') {
                $out['intro'][] = $html;
            }
        }
        // A leading or trailing dividing line is just decoration.
        foreach (['body', 'intro', 'solution'] as $part) {
            while ($out[$part] && reset($out[$part]) === '<hr />') {
                array_shift($out[$part]);
            }
            while ($out[$part] && end($out[$part]) === '<hr />') {
                array_pop($out[$part]);
            }
            $out[$part] = implode("\n\n", $out[$part]);
        }
        // Old posts (LegacyHtml) mark no intro: take their first paragraph with words in it
        // (pictures left out). A new-style post with no visible blocks has no public intro.
        if ($legacy && $out['intro'] === '' && preg_match_all('#<p\b[^>]*>.*?</p>#s', $out['body'], $found)) {
            foreach ($found[0] as $paragraph) {
                $paragraph = (string)preg_replace('#<a\b[^>]*>\s*<img\b[^>]*>\s*</a>|<img\b[^>]*>#i', '', $paragraph);
                $words = trim(html_entity_decode(strip_tags($paragraph), ENT_QUOTES | ENT_HTML5, 'UTF-8'), " \t\n\r\0\x0B\xc2\xa0");
                if ($words !== '') {
                    $out['intro'] = $paragraph;
                    break;
                }
            }
        }
        $out['unknown'] = array_values(array_unique($out['unknown']));
        $out['legacy']  = $legacy;
        return $out;
    }

    /**
     * One block as HTML ('' for furniture or nothing to show).
     *
     * @param array    $block   The block.
     * @param string[] $unknown Block types not understood, added to by reference.
     * @return string
     */
    private function block_html(array $block, array &$unknown): string {
        $type  = (string)($block['type'] ?? '');
        $props = is_array($block['props'] ?? null) ? $block['props'] : [];
        if (in_array($type, self::SKIPPED, true)) {
            return '';
        }
        switch ($type) {
            case 'LegacyHtml':
                $html = (string)($props['html'] ?? '');
                $html = (string)preg_replace('#</?(?:html|head|body)\b[^>]*>#i', '', $html);
                return $this->clean($this->site_paths($html));
            case 'Text':
                return self::text_html(
                    self::unplaceholder((string)($props['text'] ?? '')),
                    (string)($props['align'] ?? ''),
                    !empty($props['bold'])
                );
            case 'Poll':
                return self::poll_html($props);
            case 'Grid':
                return $this->grid_html((array)($props['items'] ?? []), (int)($props['numColumns'] ?? 2), $unknown);
            case 'ImageShowcase':
                return $this->showcase_html((array)($props['images'] ?? []), (int)($props['columns'] ?? 3));
            case 'Image':
                $src = $this->address((string)($props['imageSrc'] ?? ($props['src'] ?? '')));
                if ($src === '') {
                    return '';
                }
                return '<figure class="figure local-imageblog-image">'
                    . '<img class="img-fluid" src="' . s($src) . '"'
                    . ' alt="' . s((string)($props['alt'] ?? '')) . '" /></figure>';
            case 'Separator':
                return ($props['orientation'] ?? '') === 'vertical' ? '' : '<hr />';
        }
        // Containers (e.g. Flex): their items, in order; side by side (a Bootstrap-style row of
        // columns, stacked on phones) when the container lays out a row of two or more.
        if (is_array($props['items'] ?? null)) {
            $parts = [];
            foreach ($props['items'] as $item) {
                $html = is_array($item) ? $this->block_html($item, $unknown) : '';
                if ($html !== '') {
                    $parts[] = $html;
                }
            }
            // Dividing lines are not columns; stacked, they stay between the blocks they divide.
            $content = array_values(array_filter($parts, static fn(string $part): bool => $part !== '<hr />'));
            if (!$content) {
                return '';
            }
            if (count($content) > 1 && ($props['direction'] ?? '') !== 'column') {
                $cols = array_map(
                    static fn(string $part): string => '<div class="col-md">' . "\n" . $part . "\n</div>",
                    $content
                );
                return '<div class="row local-imageblog-row">' . "\n" . implode("\n", $cols) . "\n</div>";
            }
            return implode("\n\n", $parts);
        }
        if (isset($props['html']) && is_string($props['html'])) {
            return $this->clean($this->site_paths($props['html']));
        }
        if (isset($props['text']) && is_string($props['text'])) {
            return self::text_html($props['text'], (string)($props['align'] ?? ''), !empty($props['bold']));
        }
        if ($type !== '') {
            $unknown[] = $type;
        }
        return '';
    }

    /**
     * Text with template placeholders taken out ('' when it was only a placeholder).
     *
     * @param string $text The text.
     * @return string
     */
    public static function unplaceholder(string $text): string {
        $trimmed = trim($text);
        if ($trimmed === self::PLACEHOLDER || strpos($trimmed, self::PLACEHOLDER_START) === 0) {
            return '';
        }
        return $text;
    }

    /**
     * A poll as its question and choices (votes are not in iMIS's blog data). The template's
     * "Your question" and "Option 1" wording is taken out; an untouched poll shows nothing.
     *
     * @param array $props Poll properties.
     * @return string
     */
    public static function poll_html(array $props): string {
        $question = trim((string)preg_replace('/^\s*Your question\s*/i', '', (string)($props['question'] ?? '')));
        $choices  = [];
        foreach ((array)($props['options'] ?? []) as $option) {
            $text = is_array($option)
                ? trim((string)preg_replace('/^\s*Option\s*\d+\s*/i', '', (string)($option['text'] ?? '')))
                : '';
            if ($text !== '') {
                $choices[] = '<li>' . s((string)preg_replace('/\s+/', ' ', $text)) . '</li>';
            }
        }
        if ($question === '' && !$choices) {
            return '';
        }
        $heading = s(get_string('imis_poll_heading', 'local_imageblog'));
        $prompt  = s(get_string('imis_poll_prompt', 'local_imageblog'));
        $qhtml = $question !== ''
            ? '<p class="local-imageblog-poll__question">' . s((string)preg_replace('/\s+/', ' ', $question)) . '</p>'
            : '';
        $chtml = $choices ? '<ul class="local-imageblog-poll__choices">' . implode('', $choices) . '</ul>' : '';
        return '<div class="card local-imageblog-poll"><div class="card-header"><h2 class="h5 mb-0">' . $heading . '</h2></div>'
            . '<div class="card-body">' . $qhtml . $chtml
            . '<p class="small text-muted">' . $prompt . '</p></div></div>';
    }

    /**
     * A grid of blocks in its number of columns (one column on phones); dividing lines and
     * empty blocks are not cells.
     *
     * @param array    $items   The items.
     * @param int      $columns The column count.
     * @param string[] $unknown Block types not understood, added to by reference.
     * @return string
     */
    private function grid_html(array $items, int $columns, array &$unknown): string {
        $cells = [];
        foreach ($items as $item) {
            $html = is_array($item) ? $this->block_html($item, $unknown) : '';
            if ($html !== '' && $html !== '<hr />') {
                $cells[] = '<div class="local-imageblog-grid__item">' . "\n" . $html . "\n</div>";
            }
        }
        if (!$cells) {
            return '';
        }
        if (count($cells) === 1) {
            return (string)preg_replace('#^<div class="local-imageblog-grid__item">\n|\n</div>$#', '', $cells[0]);
        }
        $columns = min(4, max(1, $columns));
        return '<div class="local-imageblog-grid local-imageblog-grid--cols-' . $columns . '">' . "\n"
            . implode("\n", $cells) . "\n</div>";
    }

    /**
     * An image showcase (gallery) as a grid of pictures with their captions.
     *
     * @param array $images  The images.
     * @param int   $columns The column count.
     * @return string
     */
    private function showcase_html(array $images, int $columns): string {
        $cells = [];
        foreach ($images as $image) {
            if (is_string($image)) {
                $image = ['src' => $image];
            }
            if (!is_array($image)) {
                continue;
            }
            $src = $this->address((string)($image['imageSrc'] ?? $image['src'] ?? $image['url'] ?? ''));
            if ($src === '') {
                continue;
            }
            $caption = trim((string)($image['caption'] ?? $image['title'] ?? ''));
            $caphtml = $caption !== '' ? '<figcaption class="figure-caption">' . s($caption) . '</figcaption>' : '';
            $cells[] = '<figure class="figure local-imageblog-image">'
                . '<img class="img-fluid" src="' . s($src) . '"'
                . ' alt="' . s((string)($image['alt'] ?? $caption)) . '" />' . $caphtml . '</figure>';
        }
        if (!$cells) {
            return '';
        }
        $columns = min(4, max(1, $columns));
        $wrapped = array_map(
            static fn(string $cell): string => '<div class="local-imageblog-grid__item">' . $cell . '</div>',
            $cells
        );
        return '<div class="local-imageblog-grid local-imageblog-grid--cols-' . $columns . ' local-imageblog-showcase">'
            . "\n" . implode("\n", $wrapped) . "\n</div>";
    }

    /**
     * Every block id in some blocks, items within containers included.
     *
     * @param array $blocks The blocks.
     * @return string[]
     */
    public static function block_ids(array $blocks): array {
        $ids = [];
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            $props = is_array($block['props'] ?? null) ? $block['props'] : [];
            if (isset($props['id']) && is_string($props['id']) && $props['id'] !== '') {
                $ids[] = $props['id'];
            }
            if (is_array($props['items'] ?? null)) {
                $ids = array_merge($ids, self::block_ids($props['items']));
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * Each template's block ids that no other template has — the ids that actually distinguish
     * it, since templates copied from one another share most of their blocks.
     *
     * @param array[] $all Template name => its block ids.
     * @return array[] Template name => its distinguishing block ids.
     */
    public static function unique_ids(array $all): array {
        $counts = $all ? array_count_values(array_merge(...array_values($all))) : [];
        $unique = [];
        foreach ($all as $name => $ids) {
            $unique[$name] = array_values(array_filter($ids, static fn(string $id): bool => ($counts[$id] ?? 0) === 1));
        }
        return $unique;
    }

    /**
     * The template a post was made from: the one whose own (distinguishing) blocks it shares most;
     * "Legacy" for an old HTML post; "Other" when none matches.
     *
     * @param string[] $ids       The post's block ids.
     * @param bool     $legacy    Whether it is an old LegacyHtml post.
     * @param array[]  $templates Template name => its distinguishing block ids (from unique_ids()).
     * @return string
     */
    public static function template_for(array $ids, bool $legacy, array $templates): string {
        $best  = '';
        $score = 0;
        foreach ($templates as $name => $own) {
            $shared = count(array_intersect((array)$own, $ids));
            if ($shared > $score) {
                $best  = (string)$name;
                $score = $shared;
            }
        }
        if ($best !== '') {
            return $best;
        }
        return $legacy ? 'Legacy' : 'Other';
    }

    /**
     * Plain text as paragraphs (a blank line between paragraphs, single line breaks kept).
     *
     * @param string $text  The text.
     * @param string $align left, center or right.
     * @param bool   $bold  Whether to embolden.
     * @return string
     */
    public static function text_html(string $text, string $align = '', bool $bold = false): string {
        $text = trim(str_replace("\r", '', $text));
        if ($text === '') {
            return '';
        }
        $aligns = [
            'center' => 'text-center',
            'right'  => 'text-end',
        ];
        $class = isset($aligns[$align]) ? ' class="' . $aligns[$align] . '"' : '';
        $out = [];
        foreach (preg_split("/\n\s*\n/", $text) as $paragraph) {
            $html = nl2br(s(trim($paragraph)), false);
            $html = $bold ? '<strong>' . $html . '</strong>' : $html;
            $out[] = '<p' . $class . '>' . $html . '</p>';
        }
        return implode("\n", $out);
    }

    /**
     * Sanitise and tidy old posts' HTML: demote page headings, resolve iMIS site links to
     * absolute addresses, run it through Moodle's HTML cleaner (which balances and whitelists
     * tags), and collapse runs of line breaks used as spacing.
     *
     * @param string $html The raw HTML.
     * @return string
     */
    private function clean(string $html): string {
        // Remove style and script blocks whole (tag and contents): the cleaner would otherwise
        // leave embedded CSS or script code on the page as visible text.
        $html = (string)preg_replace('#<(style|script)\b[^>]*>.*?</\1>#is', '', $html);
        // A post body should not carry page-level h1s.
        $html = (string)preg_replace('#<(/?)h1\b[^>]*>#i', '<$1h2>', $html);
        // Links to iMIS's own pages are written as [@]path or [~]path (the site root). Both quote
        // styles are handled: iMIS legacy HTML can use single or double quotes, and rewriting
        // happens before clean_text() normalises them.
        $html = (string)preg_replace('#\b(href|src)=(["\'])\[[@~]\]/?#i', '$1=$2/', $html);
        // Resolve site-root and ~/ links to absolute iMIS URLs (either quote style).
        $html = (string)preg_replace_callback(
            '#\b(href|src)=(["\'])(/[^/"\'][^"\']*|~/[^"\']*)\2#i',
            function (array $m): string {
                $url = $this->absolute_url(html_entity_decode($m[3], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                return $url === '' ? $m[0] : $m[1] . '=' . $m[2] . s($url) . $m[2];
            },
            $html
        );
        // Whitelist and balance tags via Moodle's cleaner.
        $html = clean_text($html, FORMAT_HTML);
        // Spacing done with breaks: at most two in a row.
        $html = (string)preg_replace('#(?:<br\s*/?>\s*){3,}#i', '<br /><br />', $html);
        return trim($html);
    }

    /**
     * Old HTML's $/ addresses rewritten as site-root addresses (clean() then absolutises them).
     *
     * @param string $html The HTML.
     * @return string
     */
    private static function site_paths(string $html): string {
        return (string)preg_replace('#\b(href|src)=(["\'])\$/#i', '$1=$2/', $html);
    }

    /**
     * An image or page address from Smart Blogs as a full address on the iMIS site
     * ($/x and ~/x are the site root).
     *
     * @param string $src The address.
     * @return string
     */
    public function address(string $src): string {
        $src = trim($src);
        if (strpos($src, '$/') === 0) {
            $src = substr($src, 1);
        }
        return $src === '' ? '' : $this->absolute_url($src);
    }

    /**
     * A site-relative address made absolute against the iMIS base URL, then validated. An
     * already-absolute address is validated as-is; a site-relative one with no base URL is dropped.
     *
     * @param string $url The address.
     * @return string The validated absolute URL, or '' if it cannot be formed.
     */
    public function absolute_url(string $url): string {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (strpos($url, '~/') === 0) {
            $url = substr($url, 1);
        }
        if (strpos($url, '/') === 0 && strpos($url, '//') !== 0) {
            if ($this->baseurl === '') {
                return '';
            }
            $url = $this->baseurl . $url;
        }
        return (string)clean_param($url, PARAM_URL);
    }

    /**
     * A reveal time (2025-01-01, or 2026-06-19T21:00:00+10:00[Australia/Brisbane]) as Unix time
     * (0 for none). A time with no zone is read in the server's time zone.
     *
     * @param string $value The value.
     * @return int
     */
    public static function reveal_time(string $value): int {
        $value = trim((string)preg_replace('/\[[^\]]*\]$/', '', trim($value)));
        if ($value === '') {
            return 0;
        }
        try {
            return (new \DateTimeImmutable($value, \core_date::get_server_timezone_object()))->getTimestamp();
        } catch (\Throwable $e) {
            return 0; // Not a date: treated as no reveal time set.
        }
    }
}
