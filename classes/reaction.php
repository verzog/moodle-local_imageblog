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
 * Reader reactions (like and save) on blog posts.
 *
 * @package    local_imageblog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_imageblog;

/**
 * Per-user, per-post reader reactions. A "like" is a public endorsement whose total is shown to
 * everyone; a "save" is a private bookmark that only its owner sees (used by the Saved listing
 * filter). Each (post, user, reaction) pair is unique, so a reaction is either present or absent and
 * toggling flips that state.
 */
class reaction {
    /** @var string The reactions table. */
    const TABLE = 'local_imageblog_reactions';

    /** @var string A public "like" endorsement. */
    const LIKE = 'like';

    /** @var string A private "save" (bookmark). */
    const SAVE = 'save';

    /**
     * Whether a reaction type is one this plugin stores.
     *
     * @param string $type
     * @return bool
     */
    public static function is_valid_type(string $type): bool {
        return $type === self::LIKE || $type === self::SAVE;
    }

    /**
     * Whether a user currently holds a reaction of this type on a post.
     *
     * @param int    $postid
     * @param int    $userid
     * @param string $type   One of self::LIKE or self::SAVE.
     * @return bool
     */
    public static function has(int $postid, int $userid, string $type): bool {
        global $DB;
        return $DB->record_exists(self::TABLE, [
            'postid'   => $postid,
            'userid'   => $userid,
            'reaction' => $type,
        ]);
    }

    /**
     * Add the reaction if absent, or remove it if present, and report the resulting state.
     *
     * @param int    $postid
     * @param int    $userid
     * @param string $type   One of self::LIKE or self::SAVE.
     * @return bool True if the reaction is now set, false if it was just removed.
     */
    public static function toggle(int $postid, int $userid, string $type): bool {
        global $DB;
        if (!self::is_valid_type($type)) {
            throw new \coding_exception('Invalid reaction type: ' . $type);
        }
        $existing = $DB->get_record(self::TABLE, [
            'postid'   => $postid,
            'userid'   => $userid,
            'reaction' => $type,
        ]);
        if ($existing) {
            $DB->delete_records(self::TABLE, ['id' => $existing->id]);
            return false;
        }
        try {
            $DB->insert_record(self::TABLE, (object)[
                'postid'      => $postid,
                'userid'      => $userid,
                'reaction'    => $type,
                'timecreated' => time(),
            ]);
        } catch (\dml_write_exception $e) {
            // A concurrent request already inserted the row (the unique index rejected this one);
            // the reaction is set either way, so report it as set rather than surfacing the clash.
            return true;
        }
        return true;
    }

    /**
     * How many reactions of a type a post has.
     *
     * @param int    $postid
     * @param string $type   One of self::LIKE or self::SAVE.
     * @return int
     */
    public static function count(int $postid, string $type): int {
        global $DB;
        return $DB->count_records(self::TABLE, ['postid' => $postid, 'reaction' => $type]);
    }

    /**
     * Reaction totals of a type for a page of posts, in one query.
     *
     * @param int[]  $postids
     * @param string $type    One of self::LIKE or self::SAVE.
     * @return int[] Count keyed by post id; posts with no reactions are omitted.
     */
    public static function counts_for_posts(array $postids, string $type): array {
        global $DB;
        $postids = array_values(array_unique(array_map('intval', $postids)));
        if (!$postids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($postids, SQL_PARAMS_NAMED, 'pid');
        $params['reaction'] = $type;
        $rows = $DB->get_records_sql(
            "SELECT postid, COUNT(id) AS cnt
               FROM {" . self::TABLE . "}
              WHERE postid $insql AND reaction = :reaction
           GROUP BY postid",
            $params
        );
        $map = [];
        foreach ($rows as $r) {
            $map[(int)$r->postid] = (int)$r->cnt;
        }
        return $map;
    }

    /**
     * Which reactions a single user holds across a page of posts, in one query.
     *
     * @param int[] $postids
     * @param int   $userid
     * @return array Keyed by post id; each value is ['like' => bool, 'save' => bool]. Posts the user
     *               has not reacted to are omitted.
     */
    public static function user_reactions_for_posts(array $postids, int $userid): array {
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
            'id, postid, reaction'
        );
        $map = [];
        foreach ($rows as $r) {
            $pid = (int)$r->postid;
            if (!isset($map[$pid])) {
                $map[$pid] = [self::LIKE => false, self::SAVE => false];
            }
            $map[$pid][(string)$r->reaction] = true;
        }
        return $map;
    }

    /**
     * Remove every reaction on a post (used when the post itself is removed).
     *
     * @param int $postid
     * @return void
     */
    public static function delete_for_post(int $postid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['postid' => $postid]);
    }

    /**
     * Remove every reaction a user has made (used for privacy erasure).
     *
     * @param int $userid
     * @return void
     */
    public static function delete_for_user(int $userid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['userid' => $userid]);
    }
}
