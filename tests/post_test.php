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
 * Unit tests for the post model.
 *
 * @package    local_imageblog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_imageblog;

/**
 * Unit tests for the post model.
 *
 * @covers \local_imageblog\post
 */
final class post_test extends \advanced_testcase {
    /**
     * Grant the publish/create capabilities to the authenticated user role so
     * the test fixtures (which use plain users, not managers) can save posts
     * in any status.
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
     * Saving a new draft post creates a record owned by the current user.
     */
    public function test_save_creates_post_for_current_user(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $context = \context_system::instance();
        $data = (object)[
            'id'          => 0,
            'title'       => 'Hello',
            'summary'     => 'A summary',
            'status'      => post::STATUS_DRAFT,
            'lazyimages'  => 1,
        ];

        $postid = post::save($data, $context);
        $loaded = post::get($postid);

        $this->assertNotNull($loaded);
        $this->assertSame('Hello', $loaded->title);
        $this->assertSame((int)$user->id, $loaded->authorid);
        $this->assertSame(post::STATUS_DRAFT, $loaded->status);
        $this->assertNull($loaded->timepublished);
    }

    /**
     * Publishing a post sets timepublished, and re-saving keeps the original.
     */
    public function test_publishing_sets_timepublished_once(): void {
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user());

        $context = \context_system::instance();
        $postid = post::save((object)[
            'title'  => 'Draft',
            'status' => post::STATUS_DRAFT,
        ], $context);

        $published = post::save((object)[
            'id'     => $postid,
            'title'  => 'Published',
            'status' => post::STATUS_PUBLISHED,
        ], $context);

        $first = post::get($published);
        $this->assertNotNull($first->timepublished);
        $original = $first->timepublished;

        $resaved = post::save((object)[
            'id'     => $published,
            'title'  => 'Edited',
            'status' => post::STATUS_PUBLISHED,
        ], $context);

        $second = post::get($resaved);
        $this->assertSame($original, $second->timepublished);
    }

    /**
     * get_published filters by author, post type and tag.
     */
    public function test_get_published_filters(): void {
        global $DB;
        $this->resetAfterTest();

        $alice = $this->getDataGenerator()->create_user();
        $bob   = $this->getDataGenerator()->create_user();
        $context = \context_system::instance();

        $this->setUser($alice);
        $postalice = post::save((object)[
            'title'    => 'Alice published',
            'status'   => post::STATUS_PUBLISHED,
            'posttype' => post_type::NEWS,
        ], $context);

        $this->setUser($bob);
        post::save((object)[
            'title'  => 'Bob draft',
            'status' => post::STATUS_DRAFT,
        ], $context);
        $postbob = post::save((object)[
            'title'  => 'Bob published',
            'status' => post::STATUS_PUBLISHED,
        ], $context);

        $tagid = $DB->insert_record('local_imageblog_tags', (object)[
            'name' => 'test-feature', 'slug' => 'test-feature',
        ]);
        post::set_taxonomy($postalice, [$tagid], []);

        $all = post::get_published();
        $this->assertSame(2, $all['total']);

        $byauthor = post::get_published(['authorid' => $alice->id]);
        $this->assertSame(1, $byauthor['total']);
        $this->assertSame($postalice, $byauthor['posts'][0]->id);

        $bytype = post::get_published(['posttype' => post_type::NEWS]);
        $this->assertSame(1, $bytype['total']);
        $this->assertSame($postalice, $bytype['posts'][0]->id);

        $bytag = post::get_published(['tagid' => $tagid]);
        $this->assertSame(1, $bytag['total']);

        $bykeyword = post::get_published(['keyword' => 'bob']);
        $this->assertSame(1, $bykeyword['total']);
        $this->assertSame($postbob, $bykeyword['posts'][0]->id);

        // Keyword should also match tag names — alice's post has the
        // 'test-feature' tag so searching by 'feature' should find it.
        $bykeywordtag = post::get_published(['keyword' => 'feature']);
        $this->assertSame(1, $bykeywordtag['total']);
        $this->assertSame($postalice, $bykeywordtag['posts'][0]->id);
    }

    /**
     * Assessment-mode, level and date-range filters narrow results correctly.
     */
    public function test_get_published_assessmentmode_level_and_date_filters(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $context = \context_system::instance();

        $now = time();
        $level = $DB->insert_record('local_imageblog_levels', (object)[
            'name' => 'Beginner', 'colourkey' => 'teal', 'sortorder' => 0,
        ]);

        $postderm = post::save((object)[
            'title'          => 'Dermoscopy basics',
            'status'         => post::STATUS_PUBLISHED,
            'posttype'       => post_type::PATIENTCASE,
            'assessmentmode' => post_type::MODE_ASSESSABLE,
        ], $context);
        post::set_taxonomy($postderm, [], [$level]);

        $postproc = post::save((object)[
            'title'  => 'Cryotherapy procedure',
            'status' => post::STATUS_PUBLISHED,
        ], $context);
        post::set_taxonomy($postproc, [], []);

        // Backdate the dermoscopy post to last month.
        $lastmonth = $now - (35 * DAYSECS);
        $DB->set_field('local_imageblog_posts', 'timepublished', $lastmonth, ['id' => $postderm]);

        $bymode = post::get_published(['assessmentmode' => post_type::MODE_ASSESSABLE]);
        $this->assertSame(1, $bymode['total']);
        $this->assertSame($postderm, $bymode['posts'][0]->id);

        $bylevel = post::get_published(['levelid' => $level]);
        $this->assertSame(1, $bylevel['total']);
        $this->assertSame($postderm, $bylevel['posts'][0]->id);

        $recent = post::get_published(['datefrom' => $now - DAYSECS]);
        $this->assertSame(1, $recent['total']);
        $this->assertSame($postproc, $recent['posts'][0]->id);

        $old = post::get_published(['dateto' => $now - DAYSECS]);
        $this->assertSame(1, $old['total']);
        $this->assertSame($postderm, $old['posts'][0]->id);
    }

    /**
     * The category filter narrows to a category, and a parent category also matches posts filed
     * under one of its subcategories (because the import links a post to both).
     */
    public function test_get_published_category_filter(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $context = \context_system::instance();

        $derm  = category::save((object)['name' => 'Dermatology']);
        $sub   = category::save((object)['name' => 'Melanoma', 'parentid' => $derm]);
        $other = category::save((object)['name' => 'Cardiology']);

        // A post filed under the subcategory is linked to both it and its parent, as the import does.
        $postsub = post::save((object)[
            'title'  => 'A melanoma case',
            'status' => post::STATUS_PUBLISHED,
        ], $context);
        category::set_for_post($postsub, [$derm, $sub]);

        $postother = post::save((object)[
            'title'  => 'A cardiology case',
            'status' => post::STATUS_PUBLISHED,
        ], $context);
        category::set_for_post($postother, [$other]);

        // The subcategory matches only its own post.
        $bysub = post::get_published(['categoryid' => $sub]);
        $this->assertSame(1, $bysub['total']);
        $this->assertSame($postsub, $bysub['posts'][0]->id);

        // The parent category also matches the post filed under its subcategory.
        $byparent = post::get_published(['categoryid' => $derm]);
        $this->assertSame(1, $byparent['total']);
        $this->assertSame($postsub, $byparent['posts'][0]->id);

        // A different category matches only its own post.
        $byother = post::get_published(['categoryid' => $other]);
        $this->assertSame(1, $byother['total']);
        $this->assertSame($postother, $byother['posts'][0]->id);
    }

    /**
     * can_view() hides a published members-only post from a viewer without the viewmembersonly
     * capability, and shows it once the capability is granted. Non-members-only posts are unaffected.
     */
    public function test_can_view_membersonly(): void {
        global $DB;
        $this->resetAfterTest();
        $context = \context_system::instance();
        $author = $this->getDataGenerator()->create_user();
        $this->setUser($author);

        $memid = post::save((object)[
            'title'  => 'Members content',
            'status' => post::STATUS_PUBLISHED,
        ], $context);
        $DB->set_field('local_imageblog_posts', 'membersonly', 1, ['id' => $memid]);
        $openid = post::save((object)[
            'title'  => 'Open content',
            'status' => post::STATUS_PUBLISHED,
        ], $context);
        $members = post::get($memid);
        $open = post::get($openid);

        // A plain authenticated viewer (no capability) sees the open post but not the members-only one.
        $viewer = $this->getDataGenerator()->create_user();
        $this->setUser($viewer);
        $this->assertTrue(post::can_view($open, $context));
        $this->assertFalse(post::can_view($members, $context));

        // Granting the capability (via a role) reveals the members-only post. Re-set the user so the
        // access cache reloads with the new assignment before can_view() reads it.
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('local/imageblog:viewmembersonly', CAP_ALLOW, $roleid, $context->id, true);
        role_assign($roleid, $viewer->id, $context->id);
        $this->setUser($viewer);
        $this->assertTrue(post::can_view($members, $context));
    }

    /**
     * get_published() hides members-only posts from a non-member, shows them to a member (the
     * capability resolved by the page) and to the post's own author, and never to the anonymous feed.
     */
    public function test_get_published_membersonly_filter(): void {
        global $DB;
        $this->resetAfterTest();
        $context = \context_system::instance();
        $author = $this->getDataGenerator()->create_user();
        $this->setUser($author);

        $openid = post::save((object)['title' => 'Open', 'status' => post::STATUS_PUBLISHED], $context);
        $memid  = post::save((object)['title' => 'Members', 'status' => post::STATUS_PUBLISHED], $context);
        $DB->set_field('local_imageblog_posts', 'membersonly', 1, ['id' => $memid]);

        $viewer = $this->getDataGenerator()->create_user();

        // A non-member (no capability) sees only the open post.
        $nonmember = post::get_published(['canviewmembers' => false, 'viewerid' => (int)$viewer->id]);
        $this->assertSame(1, $nonmember['total']);
        $this->assertSame($openid, $nonmember['posts'][0]->id);

        // A member (capability resolved by the page) sees both.
        $member = post::get_published(['canviewmembers' => true, 'viewerid' => (int)$viewer->id]);
        $this->assertSame(2, $member['total']);

        // The author sees their own members-only post even without the capability.
        $own = post::get_published(['canviewmembers' => false, 'viewerid' => (int)$author->id]);
        $this->assertSame(2, $own['total']);

        // The anonymous feed (no viewer, no capability) sees only the open post.
        $anon = post::get_published();
        $this->assertSame(1, $anon['total']);
        $this->assertSame($openid, $anon['posts'][0]->id);
    }

    /**
     * Status + scope filter narrows to drafts, optionally limited to the viewer's own posts.
     */
    public function test_get_published_status_and_mineonly_filters(): void {
        $this->resetAfterTest();

        $alice = $this->getDataGenerator()->create_user();
        $bob   = $this->getDataGenerator()->create_user();
        $context = \context_system::instance();

        $this->setUser($alice);
        $alicedraft = post::save((object)[
            'title' => 'Alice draft', 'status' => post::STATUS_DRAFT,
        ], $context);
        post::save((object)[
            'title' => 'Alice published', 'status' => post::STATUS_PUBLISHED,
        ], $context);

        $this->setUser($bob);
        $bobdraft = post::save((object)[
            'title' => 'Bob draft', 'status' => post::STATUS_DRAFT,
        ], $context);

        // Default behaviour unchanged: only published.
        $this->assertSame(1, post::get_published()['total']);

        // Manager view of all drafts: both authors' drafts visible.
        $alldrafts = post::get_published(['statuses' => [post::STATUS_DRAFT]]);
        $this->assertSame(2, $alldrafts['total']);

        // Author scope: alice asks for drafts and is restricted to her own.
        $minedrafts = post::get_published([
            'statuses' => [post::STATUS_DRAFT],
            'mineonly' => true,
            'viewerid' => $alice->id,
        ]);
        $this->assertSame(1, $minedrafts['total']);
        $this->assertSame($alicedraft, $minedrafts['posts'][0]->id);

        // Bob's own scope returns his draft only.
        $bobscope = post::get_published([
            'statuses' => [post::STATUS_DRAFT],
            'mineonly' => true,
            'viewerid' => $bob->id,
        ]);
        $this->assertSame(1, $bobscope['total']);
        $this->assertSame($bobdraft, $bobscope['posts'][0]->id);
    }

    /**
     * set_taxonomy replaces existing associations.
     */
    public function test_set_taxonomy_replaces_associations(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user());

        $context = \context_system::instance();
        $postid = post::save((object)[
            'title'  => 'Tagged',
            'status' => post::STATUS_DRAFT,
        ], $context);

        $tag1 = $DB->insert_record('local_imageblog_tags', (object)['name' => 't1', 'slug' => 't1']);
        $tag2 = $DB->insert_record('local_imageblog_tags', (object)['name' => 't2', 'slug' => 't2']);

        post::set_taxonomy($postid, [$tag1, $tag2], []);
        $loaded = post::get($postid);
        $this->assertEqualsCanonicalizing([$tag1, $tag2], $loaded->get_tag_ids());

        post::set_taxonomy($postid, [$tag2], []);
        $this->assertSame([$tag2], $loaded->get_tag_ids());
    }

    /**
     * save() normalises the assessment mode: an interactive type with no (or an
     * invalid) mode defaults to assessable, while a read-only type is forced to
     * none regardless of what was submitted.
     */
    public function test_save_normalises_assessment_mode(): void {
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user());
        $context = \context_system::instance();

        // Interactive type, no mode supplied -> defaults to assessable.
        $caseid = post::save((object)[
            'title'    => 'Case without a mode',
            'status'   => post::STATUS_DRAFT,
            'posttype' => post_type::PATIENTCASE,
        ], $context);
        $this->assertSame(post_type::MODE_ASSESSABLE, post::get($caseid)->assessmentmode);

        // Interactive type, practice mode supplied -> kept.
        $practiceid = post::save((object)[
            'title'          => 'Practice case',
            'status'         => post::STATUS_DRAFT,
            'posttype'       => post_type::CASESTUDY,
            'assessmentmode' => post_type::MODE_PRACTICE,
        ], $context);
        $this->assertSame(post_type::MODE_PRACTICE, post::get($practiceid)->assessmentmode);

        // Read-only type -> forced to none even if a mode is submitted.
        $blogid = post::save((object)[
            'title'          => 'A blog post',
            'status'         => post::STATUS_DRAFT,
            'posttype'       => post_type::BLOG,
            'assessmentmode' => post_type::MODE_ASSESSABLE,
        ], $context);
        $this->assertSame(post_type::MODE_NONE, post::get($blogid)->assessmentmode);
    }

    /**
     * A user with only createpost cannot edit someone else's post by sending a
     * tampered id to save() — ownership is enforced on the saved id.
     */
    public function test_save_rejects_editing_another_users_post_without_editanypost(): void {
        $this->resetAfterTest();
        $context = \context_system::instance();
        $alice = $this->getDataGenerator()->create_user();
        $bob   = $this->getDataGenerator()->create_user();

        $this->setUser($alice);
        $aliceid = post::save((object)[
            'id'     => 0,
            'title'  => 'Alice post',
            'status' => post::STATUS_DRAFT,
        ], $context);

        // Bob has createpost (granted in setUp) but not editanypost; a submit
        // carrying Alice's id must be rejected rather than overwrite her post.
        $this->setUser($bob);
        $this->expectException(\moodle_exception::class);
        post::save((object)[
            'id'     => $aliceid,
            'title'  => 'Hijacked',
            'status' => post::STATUS_DRAFT,
        ], $context);
    }

    /**
     * A manager (editanypost) may still edit any author's post.
     */
    public function test_save_allows_manager_to_edit_any_post(): void {
        global $DB;
        $this->resetAfterTest();
        $context = \context_system::instance();

        $alice = $this->getDataGenerator()->create_user();
        $this->setUser($alice);
        $aliceid = post::save((object)[
            'id'     => 0,
            'title'  => 'Alice post',
            'status' => post::STATUS_DRAFT,
        ], $context);

        $manager = $this->getDataGenerator()->create_user();
        $managerrole = $DB->get_field('role', 'id', ['shortname' => 'manager'], MUST_EXIST);
        role_assign($managerrole, $manager->id, $context->id);

        $this->setUser($manager);
        $savedid = post::save((object)[
            'id'     => $aliceid,
            'title'  => 'Edited by manager',
            'status' => post::STATUS_DRAFT,
        ], $context);

        $this->assertSame($aliceid, $savedid);
        $this->assertSame('Edited by manager', post::get($aliceid)->title);
    }

    /**
     * can_view / can_manage gate access to unpublished posts. This is the logic
     * pluginfile, view.php and case_action.php rely on to keep draft and
     * pre-reveal content (including case-answer images) from leaking by id.
     */
    public function test_can_view_and_can_manage_enforce_visibility(): void {
        global $DB;
        $this->resetAfterTest();
        $context = \context_system::instance();
        $alice = $this->getDataGenerator()->create_user();
        $bob   = $this->getDataGenerator()->create_user();

        $this->setUser($alice);
        $draftid = post::save((object)['id' => 0, 'title' => 'D', 'status' => post::STATUS_DRAFT], $context);
        $pubid   = post::save((object)['id' => 0, 'title' => 'P', 'status' => post::STATUS_PUBLISHED], $context);
        $draft = post::get($draftid);
        $pub   = post::get($pubid);

        // Author sees and manages their own draft.
        $this->assertTrue(post::can_view($draft, $context));
        $this->assertTrue(post::can_manage($draft, $context));

        // Bob has view + createpost but is not the author and lacks editanypost:
        // he cannot see or manage Alice's draft, but can view the published post.
        $this->setUser($bob);
        $this->assertFalse(post::can_view($draft, $context));
        $this->assertFalse(post::can_manage($draft, $context));
        $this->assertTrue(post::can_view($pub, $context));
        $this->assertFalse(post::can_manage($pub, $context));

        // A manager with editanypost can see and manage any post.
        $manager = $this->getDataGenerator()->create_user();
        $managerrole = $DB->get_field('role', 'id', ['shortname' => 'manager'], MUST_EXIST);
        role_assign($managerrole, $manager->id, $context->id);
        $this->setUser($manager);
        $this->assertTrue(post::can_view($draft, $context));
        $this->assertTrue(post::can_manage($draft, $context));
    }

    /**
     * get_published()'s unreadby filter restricts the listing to posts the given user has not read.
     */
    public function test_get_published_unreadby_filter(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $context = \context_system::instance();

        $read   = post::save((object)['title' => 'Read', 'status' => post::STATUS_PUBLISHED], $context);
        $unread = post::save((object)['title' => 'Unread', 'status' => post::STATUS_PUBLISHED], $context);

        // Mark one post read; the other has no read row for this user.
        readstate::mark_read($read, (int)$user->id);

        // Without the facet, both published posts are listed.
        $this->assertSame(2, post::get_published()['total']);

        // With it, only the unopened post remains.
        $result = post::get_published(['unreadby' => (int)$user->id]);
        $this->assertSame(1, $result['total']);
        $this->assertSame($unread, (int)$result['posts'][0]->id);

        // Another user, who has read nothing, sees both posts as unread.
        $other = $this->getDataGenerator()->create_user();
        $this->assertSame(2, post::get_published(['unreadby' => (int)$other->id])['total']);
    }

    /**
     * The sourcetemplate filter restricts the listing to posts imported from one iMIS template.
     */
    public function test_get_published_sourcetemplate_filter(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $context = \context_system::instance();

        // The sourcetemplate column is import-only metadata, so stamp it directly on saved posts.
        $case   = post::save((object)['title' => 'Case', 'status' => post::STATUS_PUBLISHED], $context);
        $legacy = post::save((object)['title' => 'Legacy', 'status' => post::STATUS_PUBLISHED], $context);
        $plain  = post::save((object)['title' => 'Plain', 'status' => post::STATUS_PUBLISHED], $context);
        $DB->set_field('local_imageblog_posts', 'sourcetemplate', 'Case', ['id' => $case]);
        $DB->set_field('local_imageblog_posts', 'sourcetemplate', 'Legacy', ['id' => $legacy]);

        // Without the facet, every published post is listed.
        $this->assertSame(3, post::get_published()['total']);

        // With it, only the posts built from that template remain.
        $result = post::get_published(['sourcetemplate' => 'Case']);
        $this->assertSame(1, $result['total']);
        $this->assertSame($case, (int)$result['posts'][0]->id);

        // A template no post carries returns nothing.
        $this->assertSame(0, post::get_published(['sourcetemplate' => 'Nope'])['total']);
    }

    /**
     * The order filter flips the publish-date sort; the default is newest first.
     */
    public function test_get_published_order_filter(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $context = \context_system::instance();

        $older = post::save((object)['title' => 'Older', 'status' => post::STATUS_PUBLISHED], $context);
        $newer = post::save((object)['title' => 'Newer', 'status' => post::STATUS_PUBLISHED], $context);
        // Stamp distinct publish dates so the sort is deterministic rather than tied on "now".
        $DB->set_field('local_imageblog_posts', 'timepublished', 1000, ['id' => $older]);
        $DB->set_field('local_imageblog_posts', 'timepublished', 2000, ['id' => $newer]);

        // Default (and an explicit desc) lists the newest post first.
        $default = post::get_published();
        $this->assertSame([$newer, $older], array_map(fn($p) => (int)$p->id, $default['posts']));
        $desc = post::get_published(['order' => 'desc']);
        $this->assertSame([$newer, $older], array_map(fn($p) => (int)$p->id, $desc['posts']));

        // Ascending lists the oldest post first.
        $asc = post::get_published(['order' => 'asc']);
        $this->assertSame([$older, $newer], array_map(fn($p) => (int)$p->id, $asc['posts']));
    }
}
