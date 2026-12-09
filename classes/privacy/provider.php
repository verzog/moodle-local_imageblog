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
 * Privacy provider.
 *
 * @package    local_imageblog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_imageblog\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy provider — describes and serves user data stored by local_imageblog.
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /**
     * Describe what user data this plugin stores.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table(
            'local_imageblog_posts',
            [
                'authorid'      => 'privacy:metadata:posts:authorid',
                'title'         => 'privacy:metadata:posts:title',
                'summary'       => 'privacy:metadata:posts:summary',
                'body'          => 'privacy:metadata:posts:body',
                'caseoutcome'   => 'privacy:metadata:posts:caseoutcome',
                'status'        => 'privacy:metadata:posts:status',
                'timecreated'   => 'privacy:metadata:posts:timecreated',
                'timemodified'  => 'privacy:metadata:posts:timemodified',
                'timepublished' => 'privacy:metadata:posts:timepublished',
            ],
            'privacy:metadata:posts'
        );

        $collection->add_database_table(
            'local_imageblog_case_diags',
            [
                'userid'       => 'privacy:metadata:diags:userid',
                'diagnosis'    => 'privacy:metadata:diags:diagnosis',
                'reasoning'    => 'privacy:metadata:diags:reasoning',
                'timecreated'  => 'privacy:metadata:diags:timecreated',
                'timemodified' => 'privacy:metadata:diags:timemodified',
            ],
            'privacy:metadata:diags'
        );

        $collection->add_database_table(
            'local_imageblog_case_qs',
            [
                'userid'       => 'privacy:metadata:qs:userid',
                'question'     => 'privacy:metadata:qs:question',
                'answer'       => 'privacy:metadata:qs:answer',
                'answeredby'   => 'privacy:metadata:qs:answeredby',
                'timeasked'    => 'privacy:metadata:qs:timeasked',
                'timeanswered' => 'privacy:metadata:qs:timeanswered',
            ],
            'privacy:metadata:qs'
        );

        $collection->add_database_table(
            'local_imageblog_case_cpd',
            [
                'userid'      => 'privacy:metadata:cpd:userid',
                'hours'       => 'privacy:metadata:cpd:hours',
                'reason'      => 'privacy:metadata:cpd:reason',
                'timeawarded' => 'privacy:metadata:cpd:timeawarded',
            ],
            'privacy:metadata:cpd'
        );

        $collection->add_database_table(
            'local_imageblog_evals',
            [
                'userid'       => 'privacy:metadata:evals:userid',
                'commenttext'  => 'privacy:metadata:evals:comment',
                'timecreated'  => 'privacy:metadata:evals:timecreated',
                'timemodified' => 'privacy:metadata:evals:timemodified',
            ],
            'privacy:metadata:evals'
        );

        $collection->add_database_table(
            'local_imageblog_eval_scores',
            [
                'score' => 'privacy:metadata:evalscores:score',
            ],
            'privacy:metadata:evalscores'
        );

        $collection->add_database_table(
            'local_imageblog_eval_refs',
            [
                'refscore' => 'privacy:metadata:evalrefs:refscore',
            ],
            'privacy:metadata:evalrefs'
        );

        $collection->add_database_table(
            'local_imageblog_subs',
            [
                'userid'       => 'privacy:metadata:subs:userid',
                'frequency'    => 'privacy:metadata:subs:frequency',
                'lastsent'     => 'privacy:metadata:subs:lastsent',
                'timecreated'  => 'privacy:metadata:subs:timecreated',
                'timemodified' => 'privacy:metadata:subs:timemodified',
            ],
            'privacy:metadata:subs'
        );

        $collection->add_database_table(
            'local_imageblog_comments',
            [
                'userid'       => 'privacy:metadata:comments:userid',
                'authorname'   => 'privacy:metadata:comments:authorname',
                'content'      => 'privacy:metadata:comments:content',
                'approved'     => 'privacy:metadata:comments:approved',
                'timecreated'  => 'privacy:metadata:comments:timecreated',
                'timemodified' => 'privacy:metadata:comments:timemodified',
            ],
            'privacy:metadata:comments'
        );

        $collection->add_database_table(
            'local_imageblog_reactions',
            [
                'userid'      => 'privacy:metadata:reactions:userid',
                'postid'      => 'privacy:metadata:reactions:postid',
                'reaction'    => 'privacy:metadata:reactions:reaction',
                'timecreated' => 'privacy:metadata:reactions:timecreated',
            ],
            'privacy:metadata:reactions'
        );

        $collection->add_database_table(
            'local_imageblog_postreads',
            [
                'userid'   => 'privacy:metadata:postreads:userid',
                'postid'   => 'privacy:metadata:postreads:postid',
                'timeread' => 'privacy:metadata:postreads:timeread',
            ],
            'privacy:metadata:postreads'
        );

        $collection->add_subsystem_link('core_files', [], 'privacy:metadata:files');

        return $collection;
    }

    /**
     * Get the list of contexts that contain user data for the user.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();

        // All user data lives at system context — return it if the user has
        // any row in any of our tables.
        $sql = "SELECT c.id
                  FROM {context} c
                 WHERE c.contextlevel = :contextlevel
                   AND (EXISTS (SELECT 1 FROM {local_imageblog_posts} WHERE authorid = :u1)
                        OR EXISTS (SELECT 1 FROM {local_imageblog_case_diags} WHERE userid = :u2)
                        OR EXISTS (SELECT 1 FROM {local_imageblog_case_qs}
                                    WHERE userid = :u3 OR answeredby = :u4)
                        OR EXISTS (SELECT 1 FROM {local_imageblog_case_cpd} WHERE userid = :u5)
                        OR EXISTS (SELECT 1 FROM {local_imageblog_evals} WHERE userid = :u7)
                        OR EXISTS (SELECT 1 FROM {local_imageblog_comments} WHERE userid = :u8)
                        OR EXISTS (SELECT 1 FROM {local_imageblog_reactions} WHERE userid = :u9)
                        OR EXISTS (SELECT 1 FROM {local_imageblog_postreads} WHERE userid = :u10)
                        OR EXISTS (SELECT 1 FROM {local_imageblog_subs} WHERE userid = :u6))";
        $contextlist->add_from_sql($sql, [
            'contextlevel' => CONTEXT_SYSTEM,
            'u1' => $userid, 'u2' => $userid, 'u3' => $userid, 'u4' => $userid, 'u5' => $userid,
            'u6' => $userid, 'u7' => $userid, 'u8' => $userid, 'u9' => $userid, 'u10' => $userid,
        ]);

        return $contextlist;
    }

    /**
     * Get the list of users in a given context.
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist): void {
        $context = $userlist->get_context();
        if ($context->contextlevel !== CONTEXT_SYSTEM) {
            return;
        }
        $userlist->add_from_sql('authorid', "SELECT authorid FROM {local_imageblog_posts}", []);
        $userlist->add_from_sql('userid', "SELECT userid FROM {local_imageblog_case_diags}", []);
        $userlist->add_from_sql('userid', "SELECT userid FROM {local_imageblog_case_qs}", []);
        $sql = "SELECT answeredby FROM {local_imageblog_case_qs} WHERE answeredby IS NOT NULL";
        $userlist->add_from_sql('answeredby', $sql, []);
        $userlist->add_from_sql('userid', "SELECT userid FROM {local_imageblog_case_cpd}", []);
        $userlist->add_from_sql('userid', "SELECT userid FROM {local_imageblog_evals}", []);
        $sql = "SELECT userid FROM {local_imageblog_comments} WHERE userid IS NOT NULL";
        $userlist->add_from_sql('userid', $sql, []);
        $userlist->add_from_sql('userid', "SELECT userid FROM {local_imageblog_reactions}", []);
        $userlist->add_from_sql('userid', "SELECT userid FROM {local_imageblog_postreads}", []);
        $userlist->add_from_sql('userid', "SELECT userid FROM {local_imageblog_subs}", []);
    }

    /**
     * Export all user data for the contexts the user has data in.
     *
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;

        $user = $contextlist->get_user();
        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel !== CONTEXT_SYSTEM) {
                continue;
            }
            $pluginname = get_string('pluginname', 'local_imageblog');
            $records = $DB->get_records('local_imageblog_posts', ['authorid' => $user->id]);
            foreach ($records as $record) {
                $data = (object)[
                    'title'         => $record->title,
                    'summary'       => $record->summary,
                    'body'          => $record->body,
                    'caseoutcome'   => $record->caseoutcome,
                    'status'        => $record->status,
                    'timecreated'   => \core_privacy\local\request\transform::datetime($record->timecreated),
                    'timemodified'  => \core_privacy\local\request\transform::datetime($record->timemodified),
                    'timepublished' => $record->timepublished
                        ? \core_privacy\local\request\transform::datetime($record->timepublished)
                        : null,
                ];
                // The author's rubric reference ratings for an evaluate post.
                $refs = $DB->get_records('local_imageblog_eval_refs', ['postid' => $record->id], '', 'criterionid, refscore');
                if ($refs) {
                    $data->rubricreferences = array_map(fn($r) => (int)$r->refscore, array_values($refs));
                }
                $path = [$pluginname, 'post-' . $record->id];
                $w = writer::with_context($context);
                $w->export_data($path, $data);
                foreach (['featured_image', 'post_images', 'panorama', 'case_outcome'] as $area) {
                    $w->export_area_files($path, 'local_imageblog', $area, $record->id);
                }
            }

            // Case diagnoses submitted by the user.
            $diags = $DB->get_records('local_imageblog_case_diags', ['userid' => $user->id]);
            foreach ($diags as $d) {
                $data = (object)[
                    'diagnosis'    => $d->diagnosis,
                    'reasoning'    => $d->reasoning,
                    'timecreated'  => \core_privacy\local\request\transform::datetime($d->timecreated),
                    'timemodified' => \core_privacy\local\request\transform::datetime($d->timemodified),
                ];
                writer::with_context($context)
                    ->export_data([$pluginname, 'case-diagnosis-' . $d->id], $data);
            }

            // Case questions asked or answered by the user.
            $qs = $DB->get_records_select(
                'local_imageblog_case_qs',
                'userid = :u1 OR answeredby = :u2',
                ['u1' => $user->id, 'u2' => $user->id]
            );
            foreach ($qs as $q) {
                $data = (object)[
                    'question'     => $q->question,
                    'answer'       => $q->answer,
                    'asked'        => (int)$q->userid === (int)$user->id,
                    'answered'     => (int)$q->answeredby === (int)$user->id,
                    'timeasked'    => \core_privacy\local\request\transform::datetime($q->timeasked),
                    'timeanswered' => $q->timeanswered
                        ? \core_privacy\local\request\transform::datetime($q->timeanswered)
                        : null,
                ];
                writer::with_context($context)
                    ->export_data([$pluginname, 'case-question-' . $q->id], $data);
            }

            // CPD awards for the user.
            $cpd = $DB->get_records('local_imageblog_case_cpd', ['userid' => $user->id]);
            foreach ($cpd as $row) {
                $data = (object)[
                    'hours'       => $row->hours,
                    'reason'      => $row->reason,
                    'timeawarded' => \core_privacy\local\request\transform::datetime($row->timeawarded),
                ];
                writer::with_context($context)
                    ->export_data([$pluginname, 'case-cpd-' . $row->id], $data);
            }

            // Evaluations submitted by the user (with per-criterion scores).
            $evals = $DB->get_records('local_imageblog_evals', ['userid' => $user->id]);
            foreach ($evals as $e) {
                $scores = $DB->get_records('local_imageblog_eval_scores', ['evalid' => $e->id], '', 'criterionid, score');
                $data = (object)[
                    'comment'      => $e->commenttext,
                    'scores'       => array_map(fn($s) => (int)$s->score, array_values($scores)),
                    'timecreated'  => \core_privacy\local\request\transform::datetime($e->timecreated),
                    'timemodified' => \core_privacy\local\request\transform::datetime($e->timemodified),
                ];
                writer::with_context($context)
                    ->export_data([$pluginname, 'evaluation-' . $e->id], $data);
            }

            // Subscription preferences.
            $sub = $DB->get_record('local_imageblog_subs', ['userid' => $user->id]);
            if ($sub) {
                $data = (object)[
                    'frequency' => $sub->frequency,
                    'lastsent'  => $sub->lastsent
                        ? \core_privacy\local\request\transform::datetime($sub->lastsent)
                        : null,
                ];
                writer::with_context($context)
                    ->export_data([$pluginname, 'subscription'], $data);
            }

            // Comments written by the user.
            $comments = $DB->get_records('local_imageblog_comments', ['userid' => $user->id]);
            foreach ($comments as $c) {
                $data = (object)[
                    'postid'       => (int)$c->postid,
                    'content'      => $c->content,
                    'approved'     => (int)$c->approved === 1,
                    'timecreated'  => \core_privacy\local\request\transform::datetime($c->timecreated),
                    'timemodified' => \core_privacy\local\request\transform::datetime($c->timemodified),
                ];
                writer::with_context($context)
                    ->export_data([$pluginname, 'comment-' . $c->id], $data);
            }

            // Likes and saves made by the user.
            $reactions = $DB->get_records('local_imageblog_reactions', ['userid' => $user->id]);
            foreach ($reactions as $r) {
                $data = (object)[
                    'postid'      => (int)$r->postid,
                    'reaction'    => $r->reaction,
                    'timecreated' => \core_privacy\local\request\transform::datetime($r->timecreated),
                ];
                writer::with_context($context)
                    ->export_data([$pluginname, 'reaction-' . $r->id], $data);
            }

            // Per-post read timestamps used for unread and new-comment indicators.
            $reads = $DB->get_records('local_imageblog_postreads', ['userid' => $user->id]);
            foreach ($reads as $read) {
                $data = (object)[
                    'postid'   => (int)$read->postid,
                    'timeread' => \core_privacy\local\request\transform::datetime($read->timeread),
                ];
                writer::with_context($context)
                    ->export_data([$pluginname, 'postread-' . $read->id], $data);
            }
        }
    }

    /**
     * Delete all data for all users in the specified context.
     *
     * @param \context $context
     */
    public static function delete_data_for_all_users_in_context(\context $context): void {
        global $DB;
        if ($context->contextlevel !== CONTEXT_SYSTEM) {
            return;
        }
        $postids = $DB->get_fieldset_select('local_imageblog_posts', 'id', '');
        self::delete_posts($postids, $context);

        // The case + evaluation + subscription tables only contain user data —
        // wipe them entirely. (Author reference ratings are cleared with the
        // posts by delete_posts() above.)
        $DB->delete_records('local_imageblog_case_diags', null);
        $DB->delete_records('local_imageblog_case_qs', null);
        $DB->delete_records('local_imageblog_case_cpd', null);
        $DB->delete_records('local_imageblog_eval_scores', null);
        $DB->delete_records('local_imageblog_evals', null);
        $DB->delete_records('local_imageblog_subs', null);
        // Comments on the surviving posts are handled by delete_posts() above; this wipes any that
        // remain (e.g. on posts already gone), leaving none behind.
        $DB->delete_records('local_imageblog_comments', null);
        // Reactions are purely per-user data — wipe them all.
        $DB->delete_records('local_imageblog_reactions', null);
        // Post-read markers are purely per-user data — wipe them all.
        $DB->delete_records('local_imageblog_postreads', null);
    }

    /**
     * Delete all data for the user in the specified contexts.
     *
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        global $DB;
        $user = $contextlist->get_user();
        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel !== CONTEXT_SYSTEM) {
                continue;
            }
            // Remove this user's own case participation first, so the leftover
            // check in delete_authored_posts() only sees other users' rows.
            self::delete_case_data_for_users([$user->id]);
            $postids = $DB->get_fieldset_select(
                'local_imageblog_posts',
                'id',
                'authorid = :userid',
                ['userid' => $user->id]
            );
            self::delete_authored_posts($postids, $context);
        }
    }

    /**
     * Delete data for the listed users in the given context.
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        global $DB;
        $context = $userlist->get_context();
        if ($context->contextlevel !== CONTEXT_SYSTEM) {
            return;
        }
        $userids = $userlist->get_userids();
        if (!$userids) {
            return;
        }
        // Remove the listed users' own case participation first, so the
        // leftover check in delete_authored_posts() only sees rows belonging
        // to users who did not request erasure.
        self::delete_case_data_for_users($userids);
        [$insql, $inparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $postids = $DB->get_fieldset_select(
            'local_imageblog_posts',
            'id',
            "authorid $insql",
            $inparams
        );
        self::delete_authored_posts($postids, $context);
    }

    /**
     * Remove case submissions, Q&A authorship, CPD rows and subscriptions
     * for the listed users. Posts authored by them are handled separately.
     *
     * @param int[] $userids
     */
    private static function delete_case_data_for_users(array $userids): void {
        global $DB;
        if (!$userids) {
            return;
        }
        [$insql, $inparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $DB->delete_records_select('local_imageblog_case_diags', "userid $insql", $inparams);
        $DB->delete_records_select('local_imageblog_case_cpd', "userid $insql", $inparams);
        $DB->delete_records_select('local_imageblog_subs', "userid $insql", $inparams);
        // Reader evaluations: drop their per-criterion scores first, then the
        // evaluation headers belonging to the listed users.
        $evalids = $DB->get_fieldset_select('local_imageblog_evals', 'id', "userid $insql", $inparams);
        if ($evalids) {
            [$esql, $eparams] = $DB->get_in_or_equal($evalids, SQL_PARAMS_NAMED, 'e');
            $DB->delete_records_select('local_imageblog_eval_scores', "evalid $esql", $eparams);
        }
        $DB->delete_records_select('local_imageblog_evals', "userid $insql", $inparams);
        // Drop rows where the user asked the question; for rows they only
        // answered, keep the question intact and null out the answer fields.
        $DB->delete_records_select('local_imageblog_case_qs', "userid $insql", $inparams);
        $DB->execute(
            "UPDATE {local_imageblog_case_qs}
                SET answeredby = NULL, answer = NULL, timeanswered = NULL
              WHERE answeredby $insql",
            $inparams
        );
        // Comments written by the listed users: promote any replies left underneath them to
        // top-level (so other people's replies survive, unparented rather than orphaned), then
        // delete the users' own comments.
        $ownids = $DB->get_fieldset_select('local_imageblog_comments', 'id', "userid $insql", $inparams);
        if ($ownids) {
            [$csql, $cparams] = $DB->get_in_or_equal($ownids, SQL_PARAMS_NAMED, 'c');
            $DB->set_field_select('local_imageblog_comments', 'parentid', null, "parentid $csql", $cparams);
            $DB->delete_records_select('local_imageblog_comments', "id $csql", $cparams);
        }
        // Reactions (likes and saves) belonging to the listed users.
        $DB->delete_records_select('local_imageblog_reactions', "userid $insql", $inparams);
        // Post-read markers belonging to the listed users.
        $DB->delete_records_select('local_imageblog_postreads', "userid $insql", $inparams);
    }

    /**
     * Erase authored posts without destroying other users' contributions.
     *
     * A case authored by the erased user may carry diagnoses, questions or CPD
     * rows submitted by other people. Cascade-deleting the post would wipe
     * those third-party records (including CPD hours with credentialing value),
     * so a post that still has any such rows is anonymised instead of deleted:
     * its author-written content and files are removed and its authorship is
     * reassigned to the site guest account. Posts with no remaining
     * participation are deleted outright.
     *
     * Must be called after the erased users' own case rows have been removed,
     * so only other users' rows remain to be detected here.
     *
     * @param array    $postids
     * @param \context $context
     */
    private static function delete_authored_posts(array $postids, \context $context): void {
        global $DB;
        if (!$postids) {
            return;
        }
        $topurge = [];
        foreach ($postids as $postid) {
            $hasothers = $DB->record_exists('local_imageblog_case_diags', ['postid' => $postid])
                || $DB->record_exists('local_imageblog_case_qs', ['postid' => $postid])
                || $DB->record_exists('local_imageblog_case_cpd', ['postid' => $postid])
                || $DB->record_exists('local_imageblog_evals', ['postid' => $postid])
                || $DB->record_exists('local_imageblog_comments', ['postid' => $postid]);
            if ($hasothers) {
                self::anonymise_post((int)$postid, $context);
            } else {
                $topurge[] = $postid;
            }
        }
        self::delete_posts($topurge, $context);
    }

    /**
     * Strip an erased author's personal content from a post while keeping the
     * post (and other users' participation) intact.
     *
     * @param int      $postid
     * @param \context $context
     */
    private static function anonymise_post(int $postid, \context $context): void {
        global $DB, $CFG;
        $fs = get_file_storage();
        foreach (['featured_image', 'post_images', 'panorama', 'case_outcome'] as $area) {
            $fs->delete_area_files($context->id, 'local_imageblog', $area, $postid);
        }
        // The author's rubric reference ratings are their content too — drop
        // them when scrubbing the post.
        $DB->delete_records('local_imageblog_eval_refs', ['postid' => $postid]);
        // Archive the scrubbed shell and clear any pending schedule. Otherwise a
        // draft/scheduled post retained for its participants would still be
        // published by the scheduled-posts task after erasure — notifying
        // subscribers about a blanked placeholder the author asked to remove.
        $DB->update_record('local_imageblog_posts', (object)[
            'id'            => $postid,
            'authorid'      => (int)$CFG->siteguest,
            'title'         => get_string('privacy:deletedpost', 'local_imageblog'),
            'summary'       => '',
            'body'          => '',
            'caseoutcome'   => '',
            'status'        => \local_imageblog\post::STATUS_ARCHIVED,
            'timescheduled' => null,
            'timemodified'  => time(),
        ]);
    }

    /**
     * Helper to delete posts and their attached files.
     *
     * @param array    $postids
     * @param \context $context
     */
    private static function delete_posts(array $postids, \context $context): void {
        global $DB;
        if (!$postids) {
            return;
        }
        [$insql, $inparams] = $DB->get_in_or_equal($postids, SQL_PARAMS_NAMED);

        $fs = get_file_storage();
        foreach ($postids as $postid) {
            $fs->delete_area_files($context->id, 'local_imageblog', 'featured_image', $postid);
            $fs->delete_area_files($context->id, 'local_imageblog', 'post_images', $postid);
            $fs->delete_area_files($context->id, 'local_imageblog', 'panorama', $postid);
            $fs->delete_area_files($context->id, 'local_imageblog', 'case_outcome', $postid);
        }

        // Cascade-delete case rows belonging to the deleted posts.
        $DB->delete_records_select('local_imageblog_case_diags', "postid $insql", $inparams);
        $DB->delete_records_select('local_imageblog_case_qs', "postid $insql", $inparams);
        $DB->delete_records_select('local_imageblog_case_cpd', "postid $insql", $inparams);

        // Cascade-delete evaluation rows: per-criterion scores (via the eval
        // headers), the headers, then the author reference ratings.
        $evalids = $DB->get_fieldset_select('local_imageblog_evals', 'id', "postid $insql", $inparams);
        if ($evalids) {
            [$esql, $eparams] = $DB->get_in_or_equal($evalids, SQL_PARAMS_NAMED, 'e');
            $DB->delete_records_select('local_imageblog_eval_scores', "evalid $esql", $eparams);
        }
        $DB->delete_records_select('local_imageblog_evals', "postid $insql", $inparams);
        $DB->delete_records_select('local_imageblog_eval_refs', "postid $insql", $inparams);

        // Comments and reactions on the deleted posts, and the taxonomy link rows (categories, tags,
        // levels).
        $DB->delete_records_select('local_imageblog_comments', "postid $insql", $inparams);
        $DB->delete_records_select('local_imageblog_reactions', "postid $insql", $inparams);
        $DB->delete_records_select('local_imageblog_postreads', "postid $insql", $inparams);
        $DB->delete_records_select('local_imageblog_post_categories', "postid $insql", $inparams);
        $DB->delete_records_select('local_imageblog_post_tags', "postid $insql", $inparams);
        $DB->delete_records_select('local_imageblog_post_levels', "postid $insql", $inparams);
        $DB->delete_records_select('local_imageblog_posts', "id $insql", $inparams);
    }
}
