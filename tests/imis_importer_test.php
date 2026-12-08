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
 * Unit tests for the iMIS Smart Blogs importer's pure helpers.
 *
 * @package    local_imageblog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_imageblog\imis;

/**
 * Tests the import mapping logic that needs no iMIS connection.
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_imageblog\imis\importer::class)]
final class imis_importer_test extends \advanced_testcase {
    /** @var array A representative published list row (as name => value). */
    private const META = [
        'key'         => 'abc',
        'author'      => '123',
        'title'       => 'Hi',
        'summary'     => 'Summary',
        'tags'        => 'a|b',
        'category'    => 'c',
        'subcategory' => 's',
        'thumbnail'   => '',
        'published'   => '2025-06-01T00:00:00+00:00',
        'updated'     => '2025-06-02',
    ];

    /**
     * is_key() accepts blog keys and rejects empties and spaces.
     *
     * @return void
     */
    public function test_is_key(): void {
        $this->assertTrue(importer::is_key('abc-1_2'));
        $this->assertFalse(importer::is_key(''));
        $this->assertFalse(importer::is_key('has space'));
    }

    /**
     * list_entry() returns a published row's details and rejects drafts and bad keys.
     *
     * @return void
     */
    public function test_list_entry(): void {
        $published = importer::list_entry(['BlogKey' => 'ABC-1', 'Status' => 'Published', 'Title' => 'T', 'ID' => '9']);
        $this->assertNotNull($published);
        $this->assertSame('abc-1', $published['key']);
        $this->assertSame('9', $published['author']);
        $this->assertNull(importer::list_entry(['BlogKey' => 'ABC', 'Status' => 'Draft']));
        $this->assertNull(importer::list_entry(['BlogKey' => 'bad key!', 'Status' => 'Published']));
    }

    /**
     * decide_posttype() maps a Conclusion to a case study and everything else to a blog post.
     *
     * @return void
     */
    public function test_decide_posttype(): void {
        $this->assertSame(
            [\local_imageblog\post_type::CASESTUDY, \local_imageblog\post_type::MODE_PRACTICE],
            importer::decide_posttype(['solution' => '<p>Answer</p>'])
        );
        $this->assertSame(
            [\local_imageblog\post_type::BLOG, \local_imageblog\post_type::MODE_NONE],
            importer::decide_posttype(['solution' => ''])
        );
    }

    /**
     * decode_blob() handles plain and gzip-compressed base64, and rejects non-base64.
     *
     * @return void
     */
    public function test_decode_blob(): void {
        $json = '{"content":[{"type":"Text"}]}';
        $this->assertSame($json, importer::decode_blob(base64_encode($json)));
        $this->assertSame($json, importer::decode_blob(base64_encode(gzencode($json))));
        $this->assertSame('', importer::decode_blob('!!!not base64!!!'));
        $this->assertSame('', importer::decode_blob(''));
    }

    /**
     * post_data() prefers the blob that carries block content.
     *
     * @return void
     */
    public function test_post_data(): void {
        $withcontent = base64_encode('{"content":[{"type":"Text","props":{"text":"x"}}]}');
        $out = importer::post_data(['BlogPostData' => $withcontent, 'BlogPostPreviewData' => '']);
        $this->assertArrayHasKey('content', $out);
        $this->assertSame([], importer::post_data(['BlogPostData' => '', 'BlogPostPreviewData' => '']));
    }

    /**
     * source_hash() is stable for the same inputs and changes when any part changes.
     *
     * @return void
     */
    public function test_source_hash(): void {
        $parts = ['body' => '<p>B</p>', 'intro' => '', 'solution' => '', 'reveal' => 0];
        $a = importer::source_hash(self::META, $parts, '', '');
        $b = importer::source_hash(self::META, $parts, '', 'Case');
        $this->assertSame($a, importer::source_hash(self::META, $parts, '', ''));
        $this->assertNotSame($a, $b);
    }

    /**
     * build_record() maps a Conclusion post to a members-only case study with source bookkeeping.
     *
     * @return void
     */
    public function test_build_record_case(): void {
        $this->resetAfterTest();
        $parts = [
            'body' => '<p>B</p>', 'intro' => '', 'solution' => '<p>Answer</p>',
            'reveal' => 1748736000, 'header' => '', 'ids' => [], 'unknown' => [], 'legacy' => false,
        ];
        $record = importer::build_record(self::META, $parts, 5, 'Case', 'hash123', 1700000000);
        $this->assertSame('casestudy', $record->posttype);
        $this->assertSame('practice', $record->assessmentmode);
        $this->assertSame('<p>Answer</p>', $record->caseoutcome);
        $this->assertSame(1748736000, $record->caserevealat);
        $this->assertSame(0, $record->caserevealed);
        $this->assertSame(1, $record->membersonly);
        $this->assertSame('imis', $record->sourcesystem);
        $this->assertSame('abc', $record->sourcekey);
        $this->assertSame('Case', $record->sourcetemplate);
        $this->assertSame(5, $record->authorid);
        $this->assertSame('Hi', $record->title);
    }

    /**
     * build_record() maps a post with no Conclusion to an ordinary blog post with no reveal.
     *
     * @return void
     */
    public function test_build_record_blog(): void {
        $this->resetAfterTest();
        $parts = [
            'body' => '<p>B</p>', 'intro' => '', 'solution' => '',
            'reveal' => 0, 'header' => '', 'ids' => [], 'unknown' => [], 'legacy' => false,
        ];
        $record = importer::build_record(self::META, $parts, 5, 'Other', 'h', 1700000000);
        $this->assertSame('blog', $record->posttype);
        $this->assertSame('none', $record->assessmentmode);
        $this->assertNull($record->caserevealat);
        $this->assertSame(1, $record->membersonly);
        // Both source-sync flags start pending, so a fresh post is localised and category-linked on
        // its first run; the importer flips them to 1 once each is done.
        $this->assertSame(0, $record->sourceimages);
        $this->assertSame(0, $record->sourcecats);
    }

    /**
     * comment_text() decodes a base64 body, passes plain text through, and strips markup.
     *
     * @return void
     */
    public function test_comment_text(): void {
        $this->assertSame('Great case!', importer::comment_text(base64_encode('Great case!')));
        $this->assertSame('Not encoded', importer::comment_text('Not encoded'));
        $this->assertSame('bold and link', importer::comment_text('<b>bold</b> and <a href="x">link</a>'));
        $this->assertSame("line one\nline two", importer::comment_text("line one\r\nline two"));
        $this->assertSame('', importer::comment_text(''));
        $this->assertSame('', importer::comment_text(null));
    }
}
