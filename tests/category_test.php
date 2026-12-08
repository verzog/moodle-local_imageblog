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
 * Tests for the blog category/subcategory taxonomy.
 *
 * @package    local_imageblog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_imageblog;

/**
 * Unit tests for {@see category}.
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_imageblog\category::class)]
final class category_test extends \advanced_testcase {
    /**
     * upsert_from_source() inserts once and then updates the same row in place on re-import.
     *
     * @return void
     */
    public function test_upsert_from_source_is_idempotent(): void {
        global $DB;
        $this->resetAfterTest();
        $first = category::upsert_from_source('imis', 'CAT-1', 'Dermoscopy', null, 0);
        $again = category::upsert_from_source('imis', 'CAT-1', 'Dermoscopy (renamed)', null, 3);
        $this->assertSame($first, $again);
        $this->assertSame(1, $DB->count_records('local_imageblog_categories'));
        $row = category::get($first);
        $this->assertSame('Dermoscopy (renamed)', $row->name);
        $this->assertSame(3, (int)$row->sortorder);
    }

    /**
     * get_by_source() finds an imported category by its source key, and null when absent.
     *
     * @return void
     */
    public function test_get_by_source(): void {
        $this->resetAfterTest();
        $id = category::upsert_from_source('imis', 'CAT-9', 'Pathology', null, 0);
        $found = category::get_by_source('imis', 'CAT-9');
        $this->assertNotNull($found);
        $this->assertSame($id, (int)$found->id);
        $this->assertNull(category::get_by_source('imis', 'nope'));
    }

    /**
     * A subcategory records its parent, and all() lists each parent followed by its children.
     *
     * @return void
     */
    public function test_hierarchy_ordering(): void {
        $this->resetAfterTest();
        $melanoma = category::upsert_from_source('imis', 'CAT-M', 'Melanoma', null, 0);
        $benign = category::upsert_from_source('imis', 'CAT-B', 'Benign', null, 1);
        $nodular = category::upsert_from_source('imis', 'SUB-N', 'Nodular', $melanoma, 2);
        $naevus = category::upsert_from_source('imis', 'SUB-V', 'Naevus', $benign, 3);
        $this->assertSame($melanoma, (int)category::get($nodular)->parentid);
        $order = array_map(fn($c) => (int)$c->id, category::all());
        $this->assertSame([$melanoma, $nodular, $benign, $naevus], $order);
    }

    /**
     * set_for_post() replaces a post's categories, dropping duplicates and zeros, and for_post()
     * reads them back in order.
     *
     * @return void
     */
    public function test_set_for_post_replaces(): void {
        global $DB;
        $this->resetAfterTest();
        $post = $this->make_post();
        $cat = category::upsert_from_source('imis', 'CAT-1', 'Melanoma', null, 0);
        $sub = category::upsert_from_source('imis', 'SUB-1', 'Nodular', $cat, 1);
        $other = category::upsert_from_source('imis', 'CAT-2', 'Benign', null, 2);
        category::set_for_post($post->id, [$cat, $sub, $cat, 0]);
        $linked = array_map(fn($c) => (int)$c->id, category::for_post($post->id));
        $this->assertSame([$cat, $sub], $linked);
        // A second call replaces rather than appends.
        category::set_for_post($post->id, [$other]);
        $linked = array_map(fn($c) => (int)$c->id, category::for_post($post->id));
        $this->assertSame([$other], $linked);
        $this->assertSame(1, $DB->count_records('local_imageblog_post_categories', ['postid' => $post->id]));
    }

    /**
     * delete() removes the category and its links and detaches its subcategories.
     *
     * @return void
     */
    public function test_delete_detaches_children(): void {
        global $DB;
        $this->resetAfterTest();
        $post = $this->make_post();
        $parent = category::upsert_from_source('imis', 'CAT-1', 'Melanoma', null, 0);
        $child = category::upsert_from_source('imis', 'SUB-1', 'Nodular', $parent, 1);
        category::set_for_post($post->id, [$parent, $child]);
        category::delete($parent);
        $this->assertNull(category::get($parent));
        $this->assertNull(category::get($child)->parentid);
        $this->assertSame(0, $DB->count_records('local_imageblog_post_categories', ['categoryid' => $parent]));
        $this->assertSame(1, $DB->count_records('local_imageblog_post_categories', ['postid' => $post->id]));
    }

    /**
     * save() creates a native category and rejects an empty name.
     *
     * @return void
     */
    public function test_save_validates_name(): void {
        $this->resetAfterTest();
        $id = category::save((object)['name' => 'Reference', 'sortorder' => 2]);
        $this->assertSame('Reference', category::get($id)->name);
        $this->expectException(\moodle_exception::class);
        category::save((object)['name' => '   ']);
    }

    /**
     * A minimal published post row to link categories to.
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
