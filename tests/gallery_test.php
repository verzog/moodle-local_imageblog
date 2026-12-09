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
 * Unit tests for display-time picture grouping.
 *
 * @package    local_imageblog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_imageblog;

/**
 * Unit tests for the gallery model: loose pictures grouped side by side, others left alone.
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_imageblog\gallery::class)]
final class gallery_test extends \advanced_testcase {
    /**
     * A loose picture as the iMIS import writes it.
     *
     * @param string $src The image file name.
     * @return string
     */
    private function figure(string $src): string {
        return '<figure class="figure local-imageblog-image">'
            . '<img class="img-fluid" src="https://example.org/' . $src . '" alt="" /></figure>';
    }

    /**
     * Two or four pictures go in pairs; everything else in threes.
     *
     * @return void
     */
    public function test_columns(): void {
        $this->assertSame(2, gallery::columns(2));
        $this->assertSame(3, gallery::columns(3));
        $this->assertSame(2, gallery::columns(4));
        $this->assertSame(3, gallery::columns(5));
    }

    /**
     * Runs of two or more loose pictures are grouped; a single picture, pictures with text between
     * and pictures already in a row or grid are not; a paragraph of only pictures counts as its
     * pictures and is removed once emptied.
     *
     * @return void
     */
    public function test_group(): void {
        $html = '<p>Caf&eacute; &ndash; one</p>' . "\n" . $this->figure('a.jpg') . "\n<p>Text</p>\n"
            . $this->figure('b.jpg') . "\n" . $this->figure('c.jpg') . "\n<p>Q</p>\n"
            . '<p><img src="https://example.org/d.jpg"><br>'
            . '<img src="https://example.org/e.jpg"> <img src="https://example.org/f.jpg"></p>'
            . '<div class="row local-imageblog-row"><div class="col-md">' . $this->figure('g.jpg')
            . '</div><div class="col-md">' . $this->figure('h.jpg') . '</div></div>';
        $out = gallery::group($html);

        // Two separate galleries are created: the b/c pair and the d/e/f paragraph.
        $this->assertSame(2, substr_count($out, 'local-imageblog-gallery'));
        $this->assertMatchesRegularExpression(
            '#local-imageblog-grid--cols-2 local-imageblog-gallery">'
                . '<div class="local-imageblog-grid__item"><figure[^>]*><img[^>]*b\.jpg#',
            $out
        );
        $this->assertMatchesRegularExpression(
            '#local-imageblog-grid--cols-3 local-imageblog-gallery">'
                . '<div class="local-imageblog-grid__item"><img[^>]*d\.jpg#',
            $out
        );
        // Prose and single pictures are left as they were.
        $this->assertMatchesRegularExpression('#<p>Text</p>#', $out);
        $this->assertDoesNotMatchRegularExpression(
            '#local-imageblog-grid__item"><figure[^>]*><img[^>]*a\.jpg#',
            $out,
            'One picture alone stays.'
        );
        $this->assertStringNotContainsString('<p></p>', $out, 'The paragraph that held pictures is gone.');
        // A row the import already built stays a row.
        $this->assertStringContainsString(
            '<div class="col-md"><figure class="figure local-imageblog-image">'
                . '<img class="img-fluid" src="https://example.org/g.jpg"',
            $out,
            'A row is left untouched.'
        );
    }

    /**
     * A body with nothing to group (or fewer than two pictures) is returned unchanged.
     *
     * @return void
     */
    public function test_nothing_to_group_is_unchanged(): void {
        $alone = '<p>x</p>' . $this->figure('a.jpg') . '<p>y</p>' . $this->figure('b.jpg');
        $this->assertSame($alone, gallery::group($alone));

        $single = '<p>Intro</p>' . $this->figure('only.jpg');
        $this->assertSame($single, gallery::group($single));

        $noimages = '<p>Just words.</p><p>More words.</p>';
        $this->assertSame($noimages, gallery::group($noimages));
    }

    /**
     * A paragraph that mixes text and inline images is left intact: no block gallery is inserted
     * inside it (which would break the paragraph and strand its text and formatting).
     *
     * @return void
     */
    public function test_mixed_paragraph_left_intact(): void {
        $mixed = '<p style="text-align: center">Before '
            . '<img src="https://example.org/a.jpg"><img src="https://example.org/b.jpg"> After</p>';
        $out = gallery::group($mixed);
        $this->assertSame($mixed, $out);
        $this->assertStringNotContainsString('local-imageblog-gallery', $out);
    }

    /**
     * maybe_group() groups by default and when enabled, but returns the input untouched when an
     * administrator has turned grouping off.
     *
     * @return void
     */
    public function test_maybe_group_respects_setting(): void {
        $this->resetAfterTest();
        $two = $this->figure('a.jpg') . $this->figure('b.jpg');

        // Unset (fresh install): grouping is on by default.
        $this->assertStringContainsString('local-imageblog-gallery', gallery::maybe_group($two));

        // Explicitly enabled: still groups.
        set_config('gallery_grouping_enabled', 1, 'local_imageblog');
        $this->assertStringContainsString('local-imageblog-gallery', gallery::maybe_group($two));

        // Explicitly disabled: returns the input unchanged.
        set_config('gallery_grouping_enabled', 0, 'local_imageblog');
        $this->assertSame($two, gallery::maybe_group($two));
    }

    /**
     * A grid the import already built is not grouped again.
     *
     * @return void
     */
    public function test_existing_grid_left_alone(): void {
        $grid = '<div class="local-imageblog-grid local-imageblog-grid--cols-2">'
            . '<div class="local-imageblog-grid__item">' . $this->figure('a.jpg') . '</div>'
            . '<div class="local-imageblog-grid__item">' . $this->figure('b.jpg') . '</div></div>';
        $out = gallery::group($grid);
        $this->assertSame(0, substr_count($out, 'local-imageblog-gallery'));
        $this->assertSame(1, substr_count($out, 'local-imageblog-grid--cols-2'));
    }
}
