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
 * Group a post's loose body pictures into side-by-side galleries at display time.
 *
 * @package    local_imageblog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_imageblog;

/**
 * Many imported posts place their pictures one after another rather than in a row, so they stack
 * down the page at full width. This groups two or more consecutive pictures — with nothing but
 * whitespace between them — into a grid so they sit side by side: two as a pair, three across,
 * four as two pairs, more in threes. Pictures already laid out in a grid or a Bootstrap row are
 * left untouched. The grouping is applied as a post is rendered (it rewrites only the HTML the
 * reader is shown), so it needs no re-import and changes nothing stored.
 */
class gallery {
    /** @var string The id of the wrapper the HTML is parsed inside. */
    const ROOT = 'local-imageblog-gallery-root';

    /** @var string The grid class that already carries the column layout in styles.css. */
    const GRID_CLASS = 'local-imageblog-grid';

    /** @var string The admin setting that enables display-time grouping. */
    const SETTING_ENABLED = 'gallery_grouping_enabled';

    /**
     * Group the pictures unless an administrator has turned the feature off. Grouping is on by
     * default, so only an explicit "off" setting skips it; this is the entry point the post view
     * uses.
     *
     * @param string $html The post body HTML (already passed through format_text()).
     * @return string The grouped HTML, or the input unchanged when grouping is off or there was
     *                nothing to group.
     */
    public static function maybe_group(string $html): string {
        if ((string)get_config('local_imageblog', self::SETTING_ENABLED) === '0') {
            return $html;
        }
        return self::group($html);
    }

    /**
     * How many columns a group of the given size is laid out in: two or four pictures as pairs,
     * everything else in threes.
     *
     * @param int $count Number of pictures in the group.
     * @return int Column count (2 or 3).
     */
    public static function columns(int $count): int {
        return ($count === 2 || $count === 4) ? 2 : 3;
    }

    /**
     * Put runs of consecutive loose pictures side by side.
     *
     * @param string $html The post body HTML (already passed through format_text()).
     * @return string The grouped HTML, or the input unchanged when there was nothing to group.
     */
    public static function group(string $html): string {
        if (substr_count(strtolower($html), '<img') < 2 || !class_exists('DOMDocument')) {
            return $html;
        }
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $dom->loadHTML(
            '<?xml encoding="UTF-8"><div id="' . self::ROOT . '">' . $html . '</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $root = $loaded ? $dom->getElementById(self::ROOT) : null;
        if (!$root instanceof \DOMElement) {
            return $html;
        }
        if (!self::group_children($dom, $root)) {
            return $html;
        }
        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $dom->saveHTML($child);
        }
        return $out;
    }

    /**
     * Group runs of pictures among an element's children, descending into non-picture children in
     * turn.
     *
     * @param \DOMDocument $dom     The owning document.
     * @param \DOMElement  $element The element whose children are scanned.
     * @return bool Whether anything was grouped.
     */
    private static function group_children(\DOMDocument $dom, \DOMElement $element): bool {
        // Pictures already side by side (a display grid or a Bootstrap row) are left as they are.
        if (self::has_class($element, self::GRID_CLASS) || self::has_class($element, 'row')) {
            return false;
        }
        // Only group within an element that accepts block children. Inserting a block gallery
        // inside a paragraph or other phrasing-content element would, once the browser reparses
        // the HTML, implicitly close that element and strand the text around it (losing, for
        // example, a paragraph's alignment). A paragraph made up only of pictures is still handled
        // whole by its parent, so this does not stop those from grouping.
        if (!self::accepts_blocks($element)) {
            return false;
        }
        $changed = false;
        $run = [];
        foreach (iterator_to_array($element->childNodes) as $child) {
            if ($child instanceof \DOMText && trim(str_replace("\xc2\xa0", ' ', $child->nodeValue)) === '') {
                // Whitespace between pictures does not end a run.
                continue;
            }
            $pictures = $child instanceof \DOMElement ? self::pictures($child) : [];
            if ($pictures) {
                $run[] = [$child, $pictures];
                continue;
            }
            $changed = self::wrap($dom, $element, $run) || $changed;
            $run = [];
            if ($child instanceof \DOMElement) {
                $changed = self::group_children($dom, $child) || $changed;
            }
        }
        return self::wrap($dom, $element, $run) || $changed;
    }

    /**
     * The pictures a child stands for, when it holds nothing but pictures: a bare image, a figure
     * with a single image, a link wrapping a single image with no text, or a paragraph containing
     * only such pictures (and whitespace or line breaks).
     *
     * @param \DOMElement $node The child to inspect.
     * @return \DOMElement[] One node per picture to place, or an empty array when it is not a
     *                       picture-only child.
     */
    private static function pictures(\DOMElement $node): array {
        $tag = strtolower($node->tagName);
        if ($tag === 'img') {
            return [$node];
        }
        if ($tag === 'figure') {
            return ($node->getElementsByTagName('img')->length === 1 && !self::has_class($node, self::GRID_CLASS))
                ? [$node]
                : [];
        }
        if ($tag === 'a') {
            return ($node->getElementsByTagName('img')->length === 1
                && trim(str_replace("\xc2\xa0", ' ', $node->textContent)) === '')
                ? [$node]
                : [];
        }
        if ($tag !== 'p') {
            return [];
        }
        $out = [];
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                if (trim(str_replace("\xc2\xa0", ' ', $child->nodeValue)) !== '') {
                    return [];
                }
                continue;
            }
            if (!$child instanceof \DOMElement) {
                continue;
            }
            $childtag = strtolower($child->tagName);
            if ($childtag === 'br') {
                continue;
            }
            $inner = ($childtag === 'a' || $childtag === 'img') ? self::pictures($child) : [];
            if (!$inner) {
                return [];
            }
            $out = array_merge($out, $inner);
        }
        return $out;
    }

    /**
     * Put a run of two or more pictures in a grid where the run's first child was, removing any
     * paragraph left empty once its pictures have moved.
     *
     * @param \DOMDocument $dom    The owning document.
     * @param \DOMElement  $holder The run's parent element.
     * @param array        $run    Pairs of [child node, pictures it holds] making up the run.
     * @return bool Whether a grid was created.
     */
    private static function wrap(\DOMDocument $dom, \DOMElement $holder, array $run): bool {
        $count = 0;
        foreach ($run as $entry) {
            $count += count($entry[1]);
        }
        if ($count < 2) {
            return false;
        }
        $grid = $dom->createElement('div');
        $grid->setAttribute(
            'class',
            self::GRID_CLASS . ' ' . self::GRID_CLASS . '--cols-' . self::columns($count) . ' local-imageblog-gallery'
        );
        $holder->insertBefore($grid, $run[0][0]);
        foreach ($run as $entry) {
            foreach ($entry[1] as $picture) {
                $item = $dom->createElement('div');
                $item->setAttribute('class', self::GRID_CLASS . '__item');
                $item->appendChild($picture);
                $grid->appendChild($item);
            }
            // A paragraph that held the pictures is now empty; drop it.
            if ($entry[0]->parentNode === $holder) {
                $holder->removeChild($entry[0]);
            }
        }
        return true;
    }

    /**
     * Whether an element accepts block-level children, so a gallery div may be inserted among
     * them. Phrasing-content elements — a paragraph, a heading, a link, inline formatting — do
     * not, and grouping must not descend into them.
     *
     * @param \DOMElement $node The element to check.
     * @return bool
     */
    private static function accepts_blocks(\DOMElement $node): bool {
        $phrasing = [
            'p', 'a', 'span', 'em', 'strong', 'b', 'i', 'u', 's', 'small', 'sub', 'sup', 'mark',
            'cite', 'q', 'abbr', 'code', 'time', 'label', 'button', 'figcaption',
            'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        ];
        return !in_array(strtolower($node->tagName), $phrasing, true);
    }

    /**
     * Whether an element carries a given space-separated class.
     *
     * @param \DOMElement $node The element to check.
     * @param string      $name The class name to look for.
     * @return bool
     */
    private static function has_class(\DOMElement $node, string $name): bool {
        return in_array($name, preg_split('/\s+/', (string)$node->getAttribute('class')), true);
    }
}
