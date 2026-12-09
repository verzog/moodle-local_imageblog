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
 * Unit tests for the per-user read-tracking model.
 *
 * @package    local_imageblog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_imageblog;

/**
 * Unit tests for the readstate model (post reads and new-comment counts).
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_imageblog\readstate::class)]
final class readstate_test extends \advanced_testcase {
    /**
     * Grant the create/publish capabilities to the authenticated user role so the fixtures (plain
     * users) can save published posts to read.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $syscontext = \context_system::instance();
        $userrole = $GLOBALS['DB']->get_field('role', 'id', ['shortname' => 'user'], MUST_EXIST);
        assign_capability('local/imageblog:createpost', CAP_ALLOW, $userrole, $syscontext->id, true);
        assign_capability('local/imageblog:publishpost', CAP_ALLOW, $userrole, $syscontext->id, true);
    }

    /**
     * Save a published post owned by the current user and return its id.
     *
     * @param string $title
     * @return int
     */
    private function make_post(string $title): int {
        return post::save(
            (object)['title' => $title, 'status' => post::STATUS_PUBLISHED],
            \context_system::instance()
        );
    }

    /**
     * Insert a comment on a post with an explicit approval flag and creation time.
     *
     * @param int  $postid
     * @param int  $timecreated
     * @param int  $approved
     * @return int the new comment id
     */
    private function add_comment(int $postid, int $timecreated, int $approved = 1): int {
        global $DB;
        return (int)$DB->insert_record('local_imageblog_comments', (object)[
            'postid'        => $postid,
            'userid'        => null,
            'authorname'    => 'Reader',
            'content'       => 'A comment.',
            'contentformat' => FORMAT_PLAIN,
            'approved'      => $approved,
            'localoverride' => 0,
            'timecreated'   => $timecreated,
            'timemodified'  => $timecreated,
        ]);
    }

    /**
     * mark_read() inserts a row the first time and updates the read time on later views, keeping a
     * single row per (user, post).
     *
     * @return void
     */
    public function test_mark_read_inserts_then_updates(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $postid = $this->make_post('P');

        readstate::mark_read($postid, (int)$user->id);
        $this->assertSame(1, $DB->count_records('local_imageblog_postreads', ['userid' => $user->id, 'postid' => $postid]));
        $first = (int)$DB->get_field('local_imageblog_postreads', 'timeread', ['userid' => $user->id, 'postid' => $postid]);

        // Push the stored time into the past, then re-read: still one row, with a newer time.
        $DB->set_field('local_imageblog_postreads', 'timeread', $first - 1000, ['userid' => $user->id, 'postid' => $postid]);
        readstate::mark_read($postid, (int)$user->id);
        $this->assertSame(1, $DB->count_records('local_imageblog_postreads', ['userid' => $user->id, 'postid' => $postid]));
        $second = (int)$DB->get_field('local_imageblog_postreads', 'timeread', ['userid' => $user->id, 'postid' => $postid]);
        $this->assertGreaterThan($first - 1000, $second);
    }

    /**
     * mark_read() ignores non-positive ids rather than writing a bogus row.
     *
     * @return void
     */
    public function test_mark_read_ignores_invalid_ids(): void {
        global $DB;
        readstate::mark_read(0, 5);
        readstate::mark_read(5, 0);
        $this->assertSame(0, $DB->count_records('local_imageblog_postreads'));
    }

    /**
     * read_times_for_posts() returns a post-id => timeread map for the read posts only, omitting
     * posts the user has not opened.
     *
     * @return void
     */
    public function test_read_times_for_posts_batch(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $read   = $this->make_post('Read');
        $unread = $this->make_post('Unread');

        readstate::mark_read($read, (int)$user->id);
        $map = readstate::read_times_for_posts([$read, $unread], (int)$user->id);

        $this->assertArrayHasKey($read, $map);
        $this->assertArrayNotHasKey($unread, $map);
        $this->assertGreaterThan(0, $map[$read]);
        $this->assertSame([], readstate::read_times_for_posts([], (int)$user->id));
    }

    /**
     * new_comment_counts_for_posts() counts only approved comments created after the user's read
     * time, only on posts the user has read.
     *
     * @return void
     */
    public function test_new_comment_counts_after_read_time(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $readpost   = $this->make_post('Read');
        $unreadpost = $this->make_post('Unread');

        readstate::mark_read($readpost, (int)$user->id);
        $readtime = readstate::read_times_for_posts([$readpost], (int)$user->id)[$readpost];

        // On the read post: one comment before the read (ignored), two approved after (counted), one
        // unapproved after (ignored).
        $this->add_comment($readpost, $readtime - 100, 1);
        $this->add_comment($readpost, $readtime + 100, 1);
        $this->add_comment($readpost, $readtime + 200, 1);
        $this->add_comment($readpost, $readtime + 300, 0);
        // A comment on a post the user never read: no baseline, so never counted.
        $this->add_comment($unreadpost, $readtime + 100, 1);

        $counts = readstate::new_comment_counts_for_posts([$readpost, $unreadpost], (int)$user->id);
        $this->assertSame(2, $counts[$readpost]);
        $this->assertArrayNotHasKey($unreadpost, $counts);
        $this->assertSame([], readstate::new_comment_counts_for_posts([], (int)$user->id));
    }

    /**
     * delete_for_post() clears one post's read rows; delete_for_user() clears one user's.
     *
     * @return void
     */
    public function test_delete_for_post_and_user(): void {
        $alice = $this->getDataGenerator()->create_user();
        $bob   = $this->getDataGenerator()->create_user();
        $this->setUser($alice);
        $p1 = $this->make_post('P1');
        $p2 = $this->make_post('P2');

        readstate::mark_read($p1, (int)$alice->id);
        readstate::mark_read($p2, (int)$alice->id);
        readstate::mark_read($p1, (int)$bob->id);

        // Removing one post's rows leaves other posts and other users untouched.
        readstate::delete_for_post($p1);
        $this->assertSame([], readstate::read_times_for_posts([$p1], (int)$alice->id));
        $this->assertArrayHasKey($p2, readstate::read_times_for_posts([$p2], (int)$alice->id));
        $this->assertSame([], readstate::read_times_for_posts([$p1], (int)$bob->id));

        // Removing one user's rows leaves nothing of theirs behind.
        readstate::delete_for_user((int)$alice->id);
        $this->assertSame([], readstate::read_times_for_posts([$p1, $p2], (int)$alice->id));
    }
}
