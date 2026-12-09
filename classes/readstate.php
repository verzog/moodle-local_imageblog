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
 * Per-user read tracking for posts and their comments.
 *
 * @package    local_imageblog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_imageblog;

/**
 * Records when a user last opened each post, so the listing can show which recent posts they have
 * not read yet and how many comments have appeared on a post since they last read it. A post is
 * marked read when the user opens its view page; there is one row per (user, post).
 */
class readstate {
    /** @var string The post-reads table. */
    const TABLE = 'local_imageblog_postreads';

    /**
     * How recently a post must have been published to earn a "new" badge when unread. Older posts
     * a user has never opened (for example a freshly imported back catalogue) are not flagged, so
     * the badge stays meaningful. New-comment counts are not subject to this window.
     *
     * @var int
     */
    const NEW_WINDOW_DAYS = 14;

    /**
     * Record that a user has just read a post, setting the read time to now (inserting the row the
     * first time, updating it on later views).
     *
     * @param int $postid
     * @param int $userid
     * @return void
     */
    public static function mark_read(int $postid, int $userid): void {
        global $DB;
        if ($postid <= 0 || $userid <= 0) {
            return;
        }
        $now = time();
        $existing = $DB->get_record(self::TABLE, ['userid' => $userid, 'postid' => $postid], 'id');
        if ($existing) {
            $DB->set_field(self::TABLE, 'timeread', $now, ['id' => $existing->id]);
            return;
        }
        try {
            $DB->insert_record(self::TABLE, (object)[
                'userid'   => $userid,
                'postid'   => $postid,
                'timeread' => $now,
            ]);
        } catch (\dml_write_exception $e) {
            // A concurrent request created the row first (the unique index rejected this insert);
            // just bring the existing row's read time up to date.
            $DB->set_field(self::TABLE, 'timeread', $now, ['userid' => $userid, 'postid' => $postid]);
        }
    }

    /**
     * The read times a user holds across a page of posts, in one query.
     *
     * @param int[] $postids
     * @param int   $userid
     * @return int[] timeread keyed by post id; posts the user has not read are omitted.
     */
    public static function read_times_for_posts(array $postids, int $userid): array {
        global $DB;
        $postids = array_values(array_unique(array_map('intval', $postids)));
        if (!$postids || $userid <= 0) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($postids, SQL_PARAMS_NAMED, 'pid');
        $params['userid'] = $userid;
        $rows = $DB->get_records_select(
            self::TABLE,
            "postid $insql AND userid = :userid",
            $params,
            '',
            'id, postid, timeread'
        );
        $map = [];
        foreach ($rows as $r) {
            $map[(int)$r->postid] = (int)$r->timeread;
        }
        return $map;
    }

    /**
     * How many approved comments have appeared on each post since the user last read it, in one
     * query. Only posts the user has read (so there is a baseline) are considered; a post with no
     * newer comments is omitted.
     *
     * @param int[] $postids
     * @param int   $userid
     * @return int[] New-comment count keyed by post id.
     */
    public static function new_comment_counts_for_posts(array $postids, int $userid): array {
        global $DB;
        $postids = array_values(array_unique(array_map('intval', $postids)));
        if (!$postids || $userid <= 0) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($postids, SQL_PARAMS_NAMED, 'pid');
        $params['userid'] = $userid;
        $sql = "SELECT c.postid, COUNT(c.id) AS newcount
                  FROM {" . comment::TABLE . "} c
                  JOIN {" . self::TABLE . "} r ON r.postid = c.postid AND r.userid = :userid
                 WHERE c.postid $insql
                   AND c.approved = 1
                   AND c.timecreated > r.timeread
              GROUP BY c.postid";
        $rows = $DB->get_records_sql($sql, $params);
        $map = [];
        foreach ($rows as $r) {
            $map[(int)$r->postid] = (int)$r->newcount;
        }
        return $map;
    }

    /**
     * Remove every read record for a post (used when the post itself is removed).
     *
     * @param int $postid
     * @return void
     */
    public static function delete_for_post(int $postid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['postid' => $postid]);
    }

    /**
     * Remove every read record belonging to a user (used for privacy erasure).
     *
     * @param int $userid
     * @return void
     */
    public static function delete_for_user(int $userid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['userid' => $userid]);
    }
}
