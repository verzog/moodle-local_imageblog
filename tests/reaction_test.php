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
 * Unit tests for the reaction (like/save) model.
 *
 * @package    local_imageblog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_imageblog;

/**
 * Unit tests for the reaction model and the saved-posts listing filter.
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_imageblog\reaction::class)]
final class reaction_test extends \advanced_testcase {
    /**
     * Grant the create/publish capabilities to the authenticated user role so the fixtures (plain
     * users) can save published posts to react to.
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
     * Toggling a reaction adds it when absent and removes it when present, reporting the new state.
     *
     * @return void
     */
    public function test_toggle_adds_then_removes(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $postid = $this->make_post('P');

        $this->assertFalse(reaction::has($postid, (int)$user->id, reaction::LIKE));
        $this->assertTrue(reaction::toggle($postid, (int)$user->id, reaction::LIKE));
        $this->assertTrue(reaction::has($postid, (int)$user->id, reaction::LIKE));
        $this->assertSame(1, reaction::count($postid, reaction::LIKE));

        $this->assertFalse(reaction::toggle($postid, (int)$user->id, reaction::LIKE));
        $this->assertFalse(reaction::has($postid, (int)$user->id, reaction::LIKE));
        $this->assertSame(0, reaction::count($postid, reaction::LIKE));
    }

    /**
     * Like and save are stored independently: removing one leaves the other in place.
     *
     * @return void
     */
    public function test_like_and_save_are_independent(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $postid = $this->make_post('P');

        reaction::toggle($postid, (int)$user->id, reaction::LIKE);
        reaction::toggle($postid, (int)$user->id, reaction::SAVE);
        $this->assertTrue(reaction::has($postid, (int)$user->id, reaction::LIKE));
        $this->assertTrue(reaction::has($postid, (int)$user->id, reaction::SAVE));

        reaction::toggle($postid, (int)$user->id, reaction::LIKE);
        $this->assertFalse(reaction::has($postid, (int)$user->id, reaction::LIKE));
        $this->assertTrue(reaction::has($postid, (int)$user->id, reaction::SAVE));
    }

    /**
     * The batch helpers return per-post like totals and a single user's reactions across a page.
     *
     * @return void
     */
    public function test_counts_and_user_reactions_batch(): void {
        $alice = $this->getDataGenerator()->create_user();
        $bob   = $this->getDataGenerator()->create_user();
        $this->setUser($alice);
        $p1 = $this->make_post('P1');
        $p2 = $this->make_post('P2');

        reaction::toggle($p1, (int)$alice->id, reaction::LIKE);
        reaction::toggle($p1, (int)$bob->id, reaction::LIKE);
        reaction::toggle($p2, (int)$alice->id, reaction::LIKE);
        reaction::toggle($p1, (int)$alice->id, reaction::SAVE);

        $counts = reaction::counts_for_posts([$p1, $p2], reaction::LIKE);
        $this->assertSame(2, $counts[$p1]);
        $this->assertSame(1, $counts[$p2]);

        $mine = reaction::user_reactions_for_posts([$p1, $p2], (int)$alice->id);
        $this->assertTrue($mine[$p1][reaction::LIKE]);
        $this->assertTrue($mine[$p1][reaction::SAVE]);
        $this->assertTrue($mine[$p2][reaction::LIKE]);
        $this->assertFalse($mine[$p2][reaction::SAVE]);

        // Bob only liked p1, so p2 is absent from his map entirely.
        $bobmine = reaction::user_reactions_for_posts([$p1, $p2], (int)$bob->id);
        $this->assertTrue($bobmine[$p1][reaction::LIKE]);
        $this->assertArrayNotHasKey($p2, $bobmine);
    }

    /**
     * get_published()'s savedby filter restricts the listing to posts the given user has saved.
     *
     * @return void
     */
    public function test_get_published_savedby_filter(): void {
        $alice = $this->getDataGenerator()->create_user();
        $this->setUser($alice);
        $saved = $this->make_post('Saved');
        $this->make_post('Other');
        reaction::toggle($saved, (int)$alice->id, reaction::SAVE);

        $this->assertSame(2, post::get_published()['total']);

        $result = post::get_published(['savedby' => (int)$alice->id]);
        $this->assertSame(1, $result['total']);
        $this->assertSame($saved, (int)$result['posts'][0]->id);
    }

    /**
     * is_valid_type() accepts only the known types, and toggling an unknown type is a coding error.
     *
     * @return void
     */
    public function test_invalid_type_rejected(): void {
        $this->assertTrue(reaction::is_valid_type(reaction::LIKE));
        $this->assertTrue(reaction::is_valid_type(reaction::SAVE));
        $this->assertFalse(reaction::is_valid_type('bogus'));

        $this->expectException(\coding_exception::class);
        reaction::toggle(1, 1, 'bogus');
    }

    /**
     * delete_for_post() clears one post's reactions; delete_for_user() clears one user's.
     *
     * @return void
     */
    public function test_delete_for_post_and_user(): void {
        $alice = $this->getDataGenerator()->create_user();
        $this->setUser($alice);
        $p1 = $this->make_post('P1');
        $p2 = $this->make_post('P2');
        reaction::toggle($p1, (int)$alice->id, reaction::LIKE);
        reaction::toggle($p2, (int)$alice->id, reaction::SAVE);

        reaction::delete_for_post($p1);
        $this->assertFalse(reaction::has($p1, (int)$alice->id, reaction::LIKE));
        $this->assertTrue(reaction::has($p2, (int)$alice->id, reaction::SAVE));

        reaction::delete_for_user((int)$alice->id);
        $this->assertSame(0, reaction::count($p2, reaction::SAVE));
    }
}
