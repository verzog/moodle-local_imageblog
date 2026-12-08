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
 * Tests for the iMIS Smart Blogs picture localiser.
 *
 * @package    local_imageblog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_imageblog\imis;

use local_imageblog\post;

/**
 * Unit tests for {@see media}.
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_imageblog\imis\media::class)]
final class imis_media_test extends \advanced_testcase {
    /** @var string The iMIS base URL used throughout the tests. */
    private const BASE = 'https://members.example.org';

    /**
     * image_urls() finds only src/href addresses under the base with an image extension.
     *
     * @return void
     */
    public function test_image_urls(): void {
        $html = '<img src="' . self::BASE . '/img/case.jpg">'
            . '<a href="' . self::BASE . '/files/full.PNG?v=2">x</a>'
            . '<img src="https://other.example.com/x.png">'
            . '<img src="' . self::BASE . '/handler/GetImage?id=7">'
            . '<img src="' . self::BASE . '/img/case.jpg">';
        $urls = media::image_urls($html, self::BASE);
        $this->assertContains(self::BASE . '/img/case.jpg', $urls);
        $this->assertContains(self::BASE . '/files/full.PNG?v=2', $urls);
        // An extension-less iMIS handler in an <img> is localised too (its type is sniffed later).
        $this->assertContains(self::BASE . '/handler/GetImage?id=7', $urls);
        // Another host is left alone, and the duplicate appears only once.
        $this->assertNotContains('https://other.example.com/x.png', $urls);
        $this->assertCount(3, $urls);
    }

    /**
     * sniff_name() names a file from the URL stem and the real (sniffed) image type.
     *
     * @return void
     */
    public function test_sniff_name(): void {
        if (!function_exists('imagepng') || !function_exists('imagejpeg')) {
            $this->markTestSkipped('GD image functions are not available.');
        }
        // An extension-less iMIS handler URL still yields a usable name from the bytes.
        $this->assertSame('GetImage.png', media::sniff_name($this->image_bytes('png'), self::BASE . '/h/GetImage?id=7'));
        // A misleading extension is replaced by the real one.
        $this->assertSame('photo.jpg', media::sniff_name($this->image_bytes('jpeg'), self::BASE . '/img/photo.JPG'));
        // Not an image Moodle serves: no name.
        $this->assertNull(media::sniff_name('this is not an image', self::BASE . '/img/x.jpg'));
    }

    /**
     * unique_name() leaves a free name alone and suffixes a taken one.
     *
     * @return void
     */
    public function test_unique_name(): void {
        $this->assertSame('a.jpg', media::unique_name('a.jpg', []));
        $this->assertSame('a_2.jpg', media::unique_name('a.jpg', ['a.jpg' => true]));
        $this->assertSame('a_3.jpg', media::unique_name('a.jpg', ['a.jpg' => true, 'a_2.jpg' => true]));
        $this->assertSame('noext_2', media::unique_name('noext', ['noext' => true]));
    }

    /**
     * rewrite() swaps matched addresses for @@PLUGINFILE@@ references and leaves the rest alone.
     *
     * @return void
     */
    public function test_rewrite(): void {
        $html = '<img src="' . self::BASE . '/a.jpg"><a href="' . self::BASE . '/b.png">x</a>';
        $out = media::rewrite($html, [
            self::BASE . '/a.jpg' => 'a.jpg',
            self::BASE . '/b.png' => 'b.png',
        ]);
        $this->assertStringContainsString('src="@@PLUGINFILE@@/a.jpg"', $out);
        $this->assertStringContainsString('href="@@PLUGINFILE@@/b.png"', $out);
        $this->assertStringNotContainsString(self::BASE, $out);
        // No map leaves the HTML untouched.
        $this->assertSame($html, media::rewrite($html, []));
        // A reserved character in the stored name is URL-encoded as a path segment.
        $enc = media::rewrite('<img src="' . self::BASE . '/x">', [self::BASE . '/x' => 'case#1.jpg']);
        $this->assertStringContainsString('src="@@PLUGINFILE@@/case%231.jpg"', $enc);
    }

    /**
     * localise_html() copies iMIS pictures into the area and rewrites their addresses, leaving
     * other-host pictures and giving same-named files distinct names.
     *
     * @return void
     */
    public function test_localise_html(): void {
        $this->resetAfterTest();
        if (!function_exists('imagejpeg')) {
            $this->markTestSkipped('GD image functions are not available.');
        }
        $jpeg = $this->image_bytes('jpeg');
        $media = $this->localiser([
            self::BASE . '/a/case.jpg' => $jpeg,
            self::BASE . '/b/case.jpg' => $jpeg,
        ]);
        $postid = 4242;
        $html = '<figure><img class="img-fluid" src="' . self::BASE . '/a/case.jpg" alt="a"></figure>'
            . '<img src="' . self::BASE . '/b/case.jpg">'
            . '<img src="https://other.example.com/x.png">';
        $out = $media->localise_html($html, post::FILEAREA_BODY, $postid);
        $this->assertStringContainsString('src="@@PLUGINFILE@@/case.jpg"', $out);
        $this->assertStringContainsString('src="@@PLUGINFILE@@/case_2.jpg"', $out);
        // The other-host picture is left untouched.
        $this->assertStringContainsString('src="https://other.example.com/x.png"', $out);
        $this->assertStringNotContainsString(self::BASE, $out);
        $this->assertSame(2, $media->copied());
        $this->assertSame(0, $media->failed());
        // Both files are in the body area under the system context.
        $contextid = \context_system::instance()->id;
        $fs = get_file_storage();
        $this->assertNotFalse(
            $fs->get_file($contextid, 'local_imageblog', post::FILEAREA_BODY, $postid, '/', 'case.jpg')
        );
        $this->assertNotFalse(
            $fs->get_file($contextid, 'local_imageblog', post::FILEAREA_BODY, $postid, '/', 'case_2.jpg')
        );
    }

    /**
     * An unsupported type (or a failed download) is counted as failed and left pointing at iMIS.
     *
     * @return void
     */
    public function test_localise_html_unsupported_is_left(): void {
        $this->resetAfterTest();
        $media = $this->localiser([self::BASE . '/a/case.jpg' => 'not really an image']);
        $out = $media->localise_html('<img src="' . self::BASE . '/a/case.jpg">', post::FILEAREA_BODY, 7);
        $this->assertStringContainsString('src="' . self::BASE . '/a/case.jpg"', $out);
        $this->assertSame(0, $media->copied());
        $this->assertSame(1, $media->failed());
    }

    /**
     * localise_feature() stores the header picture, and only for addresses under the base.
     *
     * @return void
     */
    public function test_localise_feature(): void {
        $this->resetAfterTest();
        if (!function_exists('imagepng')) {
            $this->markTestSkipped('GD image functions are not available.');
        }
        $media = $this->localiser([self::BASE . '/img/cover.png' => $this->image_bytes('png')]);
        $postid = 99;
        $this->assertSame('cover.png', $media->localise_feature(self::BASE . '/img/cover.png', $postid));
        $contextid = \context_system::instance()->id;
        $fs = get_file_storage();
        $this->assertNotFalse(
            $fs->get_file($contextid, 'local_imageblog', post::FILEAREA_FEATURED, $postid, '/', 'cover.png')
        );
        // An address on another host is never fetched.
        $this->assertNull($media->localise_feature('https://other.example.com/x.png', $postid));
    }

    /**
     * clear() removes a post's files from an area, so a re-import starts clean.
     *
     * @return void
     */
    public function test_clear(): void {
        $this->resetAfterTest();
        if (!function_exists('imagepng')) {
            $this->markTestSkipped('GD image functions are not available.');
        }
        $media = $this->localiser([self::BASE . '/img/cover.png' => $this->image_bytes('png')]);
        $postid = 55;
        $media->localise_feature(self::BASE . '/img/cover.png', $postid);
        $contextid = \context_system::instance()->id;
        $fs = get_file_storage();
        $this->assertNotFalse(
            $fs->get_file($contextid, 'local_imageblog', post::FILEAREA_FEATURED, $postid, '/', 'cover.png')
        );
        $media->clear(post::FILEAREA_FEATURED, $postid);
        $this->assertFalse(
            $fs->get_file($contextid, 'local_imageblog', post::FILEAREA_FEATURED, $postid, '/', 'cover.png')
        );
    }

    /**
     * An empty base URL disables localisation and leaves the HTML unchanged.
     *
     * @return void
     */
    public function test_empty_base_is_noop(): void {
        $media = new media('');
        $html = '<img src="' . self::BASE . '/a.jpg">';
        $this->assertSame($html, $media->localise_html($html, post::FILEAREA_BODY, 1));
        $this->assertNull($media->localise_feature(self::BASE . '/a.jpg', 1));
    }

    /**
     * A media localiser whose downloads are the given canned responses (URL => bytes).
     *
     * @param array $responses Decoded URL to the bytes to return for it.
     * @return media
     */
    private function localiser(array $responses): media {
        return new class (self::BASE, $responses) extends media {
            /** @var array Canned URL => bytes. */
            private array $responses;

            /**
             * Build the localiser with canned download responses.
             *
             * @param string $baseurl   The iMIS base URL.
             * @param array  $responses Canned URL => bytes.
             */
            public function __construct(string $baseurl, array $responses) {
                parent::__construct($baseurl);
                $this->responses = $responses;
            }

            /**
             * Return the canned bytes for a URL instead of fetching it.
             *
             * @param string $url The picture URL.
             * @return string|null The canned bytes, or null when none were set.
             */
            protected function download(string $url): ?string {
                return $this->responses[$url] ?? null;
            }
        };
    }

    /**
     * A tiny image of the given type as a byte string.
     *
     * @param string $type png or jpeg.
     * @return string
     */
    private function image_bytes(string $type): string {
        $image = imagecreatetruecolor(4, 4);
        ob_start();
        if ($type === 'png') {
            imagepng($image);
        } else {
            imagejpeg($image);
        }
        $bytes = (string)ob_get_clean();
        imagedestroy($image);
        return $bytes;
    }
}
