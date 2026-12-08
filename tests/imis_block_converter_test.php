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
 * Unit tests for the iMIS Smart Blogs block-to-HTML converter.
 *
 * @package    local_imageblog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_imageblog\imis;

/**
 * Tests the pure block-conversion logic (no iMIS calls, no database).
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_imageblog\imis\block_converter::class)]
final class imis_block_converter_test extends \advanced_testcase {

    /** @var string A fixed iMIS base URL used to resolve site-relative addresses. */
    private const BASE = 'https://members.example.org';

    /**
     * A converter bound to the test base URL.
     *
     * @return block_converter
     */
    private function converter(): block_converter {
        return new block_converter(self::BASE);
    }

    /**
     * A single Text block becomes an escaped paragraph.
     *
     * @return void
     */
    public function test_text_block_is_escaped_paragraph(): void {
        $this->resetAfterTest();
        $out = $this->converter()->convert([
            'content' => [
                ['type' => 'Text', 'props' => ['text' => 'Hello <b>there</b>']],
            ],
        ]);
        $this->assertSame('<p>Hello &lt;b&gt;there&lt;/b&gt;</p>', $out['body']);
        $this->assertSame('', $out['intro']);
        $this->assertSame('', $out['solution']);
    }

    /**
     * An image before the first dividing line is taken as the header, not body content.
     *
     * @return void
     */
    public function test_leading_image_becomes_header(): void {
        $this->resetAfterTest();
        $out = $this->converter()->convert([
            'content' => [
                ['type' => 'Image', 'props' => ['imageSrc' => '/img/a.jpg', 'alt' => 'A']],
                ['type' => 'Text', 'props' => ['text' => 'Body text']],
            ],
        ]);
        $this->assertSame(self::BASE . '/img/a.jpg', $out['header']);
        $this->assertSame('<p>Body text</p>', $out['body']);
    }

    /**
     * An image after a dividing line stays in the body as a figure, with its address absolutised.
     *
     * @return void
     */
    public function test_image_after_separator_is_body_figure(): void {
        $this->resetAfterTest();
        $out = $this->converter()->convert([
            'content' => [
                ['type' => 'Separator', 'props' => []],
                ['type' => 'Image', 'props' => ['imageSrc' => '/x.png', 'alt' => 'cap']],
            ],
        ]);
        $this->assertSame('', $out['header']);
        $expected = '<figure class="figure local-imageblog-image">'
            . '<img class="img-fluid" src="' . self::BASE . '/x.png" alt="cap" /></figure>';
        $this->assertSame($expected, $out['body']);
    }

    /**
     * A Conclusion block provides the solution text and its reveal time.
     *
     * @return void
     */
    public function test_conclusion_gives_solution_and_reveal(): void {
        $this->resetAfterTest();
        $out = $this->converter()->convert([
            'content' => [
                [
                    'type'  => 'Conclusion',
                    'props' => [
                        'items'    => [['type' => 'Text', 'props' => ['text' => 'The answer.']]],
                        'revealAt' => '2025-06-01T00:00:00+00:00',
                    ],
                ],
            ],
        ]);
        $this->assertSame('<p>The answer.</p>', $out['solution']);
        $this->assertSame(1748736000, $out['reveal']);
        $this->assertSame('', $out['body']);
    }

    /**
     * Blocks flagged visible to non-members form the public intro as well as the body.
     *
     * @return void
     */
    public function test_visible_block_forms_intro(): void {
        $this->resetAfterTest();
        $out = $this->converter()->convert([
            'content' => [
                ['type' => 'Text', 'visibleWhenRestricted' => 'visible', 'props' => ['text' => 'Teaser.']],
                ['type' => 'Text', 'props' => ['text' => 'Secret.']],
            ],
        ]);
        $this->assertSame('<p>Teaser.</p>', $out['intro']);
        $this->assertSame("<p>Teaser.</p>\n\n<p>Secret.</p>", $out['body']);
    }

    /**
     * Page-furniture blocks are dropped and unrecognised block types are recorded.
     *
     * @return void
     */
    public function test_furniture_dropped_and_unknown_recorded(): void {
        $this->resetAfterTest();
        $out = $this->converter()->convert([
            'content' => [
                ['type' => 'Title', 'props' => ['text' => 'ignored']],
                ['type' => 'WeirdBlock', 'props' => []],
            ],
        ]);
        $this->assertSame('', $out['body']);
        $this->assertSame(['WeirdBlock'], $out['unknown']);
    }

    /**
     * Leading and trailing dividing lines are trimmed from each part.
     *
     * @return void
     */
    public function test_edge_separators_are_trimmed(): void {
        $this->resetAfterTest();
        $out = $this->converter()->convert([
            'content' => [
                ['type' => 'Separator', 'props' => []],
                ['type' => 'Text', 'props' => ['text' => 'Mid']],
                ['type' => 'Separator', 'props' => []],
            ],
        ]);
        $this->assertSame('<p>Mid</p>', $out['body']);
    }

    /**
     * A poll renders its question and options with the template wording stripped.
     *
     * @return void
     */
    public function test_poll_strips_template_wording(): void {
        $this->resetAfterTest();
        $out = $this->converter()->convert([
            'content' => [
                [
                    'type'  => 'Poll',
                    'props' => [
                        'question' => 'Your question Diagnosis?',
                        'options'  => [['text' => 'Option 1 Melanoma'], ['text' => 'Option 2 Nevus']],
                    ],
                ],
            ],
        ]);
        $this->assertStringContainsString('Diagnosis?', $out['body']);
        $this->assertStringContainsString('Melanoma', $out['body']);
        $this->assertStringContainsString('Nevus', $out['body']);
        $this->assertStringContainsString(get_string('imis_poll_heading', 'local_imageblog'), $out['body']);
    }

    /**
     * Legacy HTML is cleaned: scripts removed, page headings demoted.
     *
     * @return void
     */
    public function test_legacy_html_is_cleaned(): void {
        $this->resetAfterTest();
        $out = $this->converter()->convert([
            'content' => [
                ['type' => 'LegacyHtml', 'props' => ['html' => '<h1>Big</h1><p>Hi</p><script>evil()</script>']],
            ],
        ]);
        $this->assertStringContainsString('<h2>', $out['body']);
        $this->assertStringContainsString('Hi', $out['body']);
        $this->assertStringNotContainsString('evil', $out['body']);
        $this->assertTrue($out['legacy']);
    }

    /**
     * unplaceholder() drops untouched template text but keeps real text.
     *
     * @return void
     */
    public function test_unplaceholder(): void {
        $this->assertSame('', block_converter::unplaceholder('Text'));
        $this->assertSame('', block_converter::unplaceholder('Lorem ipsum dolor sit amet'));
        $this->assertSame('Real content', block_converter::unplaceholder('Real content'));
    }

    /**
     * reveal_time() parses an explicit-offset timestamp and treats empties/bad input as none.
     *
     * @return void
     */
    public function test_reveal_time(): void {
        $this->assertSame(0, block_converter::reveal_time(''));
        $this->assertSame(0, block_converter::reveal_time('not a date'));
        $this->assertSame(1748736000, block_converter::reveal_time('2025-06-01T00:00:00+00:00'));
        $this->assertSame(1748736000, block_converter::reveal_time('2025-06-01T10:00:00+10:00[Australia/Brisbane]'));
    }

    /**
     * block_ids() gathers unique ids, descending into container items.
     *
     * @return void
     */
    public function test_block_ids_are_unique_and_nested(): void {
        $ids = block_converter::block_ids([
            ['props' => ['id' => 'a', 'items' => [['props' => ['id' => 'b']]]]],
            ['props' => ['id' => 'a']],
        ]);
        $this->assertSame(['a', 'b'], $ids);
    }

    /**
     * Single-quoted iMIS site links and $/ paths in legacy HTML are absolutised, not just
     * double-quoted ones (the rewrite runs before clean_text() normalises quotes).
     *
     * @return void
     */
    public function test_legacy_single_quoted_urls_absolutised(): void {
        $this->resetAfterTest();
        $html = "<p><a href='/page'>link</a> <img src='\$/img/b.jpg' alt='b' /></p>";
        $out = $this->converter()->convert([
            'content' => [
                ['type' => 'LegacyHtml', 'props' => ['html' => $html]],
            ],
        ]);
        $this->assertStringContainsString(self::BASE . '/page', $out['body']);
        $this->assertStringContainsString(self::BASE . '/img/b.jpg', $out['body']);
    }

    /**
     * unique_ids() keeps only each template's distinguishing ids, and template_for() picks the
     * best match, falling back to Legacy/Other.
     *
     * @return void
     */
    public function test_template_matching(): void {
        $templates = block_converter::unique_ids([
            'Case' => ['a', 'b', 'shared'],
            'News' => ['c', 'shared'],
        ]);
        $this->assertSame(['a', 'b'], $templates['Case']);
        $this->assertSame(['c'], $templates['News']);
        $this->assertSame('Case', block_converter::template_for(['b', 'shared', 'x'], false, $templates));
        $this->assertSame('Legacy', block_converter::template_for(['z'], true, $templates));
        $this->assertSame('Other', block_converter::template_for(['z'], false, $templates));
    }
}
