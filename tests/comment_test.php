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
 * Tests for the reader-comment model.
 *
 * @package    local_imageblog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_imageblog;

/**
 * Unit tests for {@see comment}.
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_imageblog\comment::class)]
final class comment_test extends \advanced_testcase {
    /**
     * upsert_from_source() inserts once, skips an unchanged re-import, and updates a changed one.
     *
     * @return void
     */
    public function test_upsert_from_source_is_idempotent(): void {
        global $DB;
        $this->resetAfterTest();
        $post = $this->make_post();
        $first = $this->mkcomment($post->id, 'C-1', ['content' => 'Hello', 'sourcehash' => 'h1']);
        $again = $this->mkcomment($post->id, 'C-1', ['content' => 'Hello', 'sourcehash' => 'h1']);
        $this->assertSame($first, $again);
        $this->assertSame(1, $DB->count_records(comment::TABLE));
        $changed = $this->mkcomment($post->id, 'C-1', ['content' => 'Edited', 'sourcehash' => 'h2']);
        $this->assertSame($first, $changed);
        $this->assertSame('Edited', comment::get($first)->content);
        $this->assertSame($first, (int)comment::get_by_source('imis', 'C-1')->id);
        $this->assertNull(comment::get_by_source('imis', 'nope'));
    }

    /**
     * source_map() returns a post's imported comments keyed by their source key.
     *
     * @return void
     */
    public function test_source_map(): void {
        $this->resetAfterTest();
        $post = $this->make_post();
        $a = $this->mkcomment($post->id, 'C-1', ['sourcehash' => 'a']);
        $b = $this->mkcomment($post->id, 'C-2', ['sourcehash' => 'b']);
        $map = comment::source_map($post->id, 'imis');
        $this->assertSame(['C-1' => $a, 'C-2' => $b], $map);
    }

    /**
     * for_post() and count_for_post() honour the approved filter and order oldest first.
     *
     * @return void
     */
    public function test_for_post_and_count(): void {
        $this->resetAfterTest();
        $post = $this->make_post();
        $this->mkcomment($post->id, 'C-1', ['content' => 'First', 'timecreated' => 100, 'sourcehash' => '1']);
        $this->mkcomment($post->id, 'C-2', ['content' => 'Hidden', 'approved' => 0, 'timecreated' => 200, 'sourcehash' => '2']);
        $this->mkcomment($post->id, 'C-3', ['content' => 'Third', 'timecreated' => 300, 'sourcehash' => '3']);
        $approved = array_map(fn($c) => $c->content, comment::for_post($post->id));
        $this->assertSame(['First', 'Third'], $approved);
        $all = array_map(fn($c) => $c->content, comment::for_post($post->id, false));
        $this->assertSame(['First', 'Hidden', 'Third'], $all);
        $this->assertSame(2, comment::count_for_post($post->id));
        $this->assertSame(3, comment::count_for_post($post->id, false));
    }

    /**
     * set_parent() links a reply, is a no-op when unchanged, and refuses a self-parent.
     *
     * @return void
     */
    public function test_set_parent(): void {
        $this->resetAfterTest();
        $post = $this->make_post();
        $parent = $this->mkcomment($post->id, 'C-1', ['sourcehash' => 'p']);
        $child = $this->mkcomment($post->id, 'C-2', ['sourcehash' => 'c']);
        comment::set_parent($child, $parent);
        $this->assertSame($parent, (int)comment::get($child)->parentid);
        $before = comment::get($child)->timemodified;
        comment::set_parent($child, $parent); // No change: timemodified untouched.
        $this->assertSame($before, comment::get($child)->timemodified);
        comment::set_parent($child, $child); // Self-parent ignored: detaches instead.
        $this->assertNull(comment::get($child)->parentid);
    }

    /**
     * delete() removes a comment and every reply beneath it, leaving other threads intact.
     *
     * @return void
     */
    public function test_delete_cascades_subtree(): void {
        global $DB;
        $this->resetAfterTest();
        $post = $this->make_post();
        $root = $this->mkcomment($post->id, 'C-1', ['sourcehash' => '1']);
        $child = $this->mkcomment($post->id, 'C-2', ['parentid' => $root, 'sourcehash' => '2']);
        $grandchild = $this->mkcomment($post->id, 'C-3', ['parentid' => $child, 'sourcehash' => '3']);
        $other = $this->mkcomment($post->id, 'C-4', ['sourcehash' => '4']);
        comment::delete($root);
        $this->assertNull(comment::get($root));
        $this->assertNull(comment::get($child));
        $this->assertNull(comment::get($grandchild));
        $this->assertNotNull(comment::get($other));
        $this->assertSame(1, $DB->count_records(comment::TABLE, ['postid' => $post->id]));
    }

    /**
     * delete_for_post() removes every comment on a post and none on another.
     *
     * @return void
     */
    public function test_delete_for_post(): void {
        global $DB;
        $this->resetAfterTest();
        $post = $this->make_post();
        $other = $this->make_post();
        $this->mkcomment($post->id, 'C-1', ['sourcehash' => '1']);
        $this->mkcomment($post->id, 'C-2', ['sourcehash' => '2']);
        $kept = $this->mkcomment($other->id, 'C-3', ['sourcehash' => '3']);
        comment::delete_for_post($post->id);
        $this->assertSame(0, $DB->count_records(comment::TABLE, ['postid' => $post->id]));
        $this->assertNotNull(comment::get($kept));
    }

    /**
     * Upsert a comment from source for the given post, returning its id.
     *
     * @param int    $postid The post id.
     * @param string $key    The source key.
     * @param array  $opts   content, parentid, userid, approved, timecreated, sourcehash overrides.
     * @return int
     */
    private function mkcomment(int $postid, string $key, array $opts = []): int {
        return comment::upsert_from_source('imis', $key, (object)[
            'postid'      => $postid,
            'parentid'    => $opts['parentid'] ?? null,
            'userid'      => $opts['userid'] ?? null,
            'content'     => $opts['content'] ?? 'Body',
            'approved'    => $opts['approved'] ?? 1,
            'timecreated' => $opts['timecreated'] ?? 100,
            'sourcehash'  => $opts['sourcehash'] ?? 'h',
        ]);
    }

    /**
     * A minimal published post row to attach comments to.
     *
     * @return \stdClass
     */
    private function make_post(): \stdClass {
        global $DB;
        $now = time();
        $id = $DB->insert_record('local_imageblog_posts', (object)[
            'authorid'      => 2,
            'title'         => 'Post',
            'bodyformat'    => FORMAT_HTML,
            'status'        => post::STATUS_PUBLISHED,
            'timecreated'   => $now,
            'timemodified'  => $now,
            'timepublished' => $now,
        ]);
        return $DB->get_record('local_imageblog_posts', ['id' => $id]);
    }
}
