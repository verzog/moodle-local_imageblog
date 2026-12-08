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
 * Reader-comment CRUD helpers.
 *
 * @package    local_imageblog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_imageblog;

/**
 * Threaded reader comments on blog posts. A comment belongs to a post and may reply to another
 * comment on the same post through parentid. Its author is a Moodle user (userid) when known, or an
 * external commenter named by authorname (userid null) — for iMIS comments whose member has no
 * Moodle account. Imported comments carry a source system, key and fingerprint so a re-import
 * updates each one in place instead of duplicating it.
 */
class comment {
    /** @var string The comments table. */
    const TABLE = 'local_imageblog_comments';

    /**
     * A single comment row, or null when it does not exist.
     *
     * @param int $id The comment id.
     * @return \stdClass|null
     */
    public static function get(int $id): ?\stdClass {
        global $DB;
        $record = $DB->get_record(self::TABLE, ['id' => $id]);
        return $record ?: null;
    }

    /**
     * A comment imported from a source system, found by its source key, or null.
     *
     * @param string $system The source system, e.g. imis.
     * @param string $key    The source key (iMIS CommentKey).
     * @return \stdClass|null
     */
    public static function get_by_source(string $system, string $key): ?\stdClass {
        global $DB;
        $record = $DB->get_record(self::TABLE, ['sourcesystem' => $system, 'sourcekey' => $key], '*', IGNORE_MULTIPLE);
        return $record ?: null;
    }

    /**
     * A map of source key => local comment id for a post's comments imported from a source system.
     *
     * @param int    $postid The post id.
     * @param string $system The source system, e.g. imis.
     * @return int[] Keyed by source key.
     */
    public static function source_map(int $postid, string $system): array {
        global $DB;
        $rows = $DB->get_records_select(
            self::TABLE,
            'postid = :postid AND sourcesystem = :system AND sourcekey IS NOT NULL',
            ['postid' => $postid, 'system' => $system],
            '',
            'id, sourcekey'
        );
        $map = [];
        foreach ($rows as $row) {
            $map[(string)$row->sourcekey] = (int)$row->id;
        }
        return $map;
    }

    /**
     * A post's comments as a flat list, oldest first.
     *
     * @param int  $postid       The post id.
     * @param bool $approvedonly Only approved (visible) comments. Default true.
     * @return \stdClass[]
     */
    public static function for_post(int $postid, bool $approvedonly = true): array {
        global $DB;
        $conditions = ['postid' => $postid];
        if ($approvedonly) {
            $conditions['approved'] = 1;
        }
        return array_values($DB->get_records(self::TABLE, $conditions, 'timecreated ASC, id ASC'));
    }

    /**
     * How many comments a post has.
     *
     * @param int  $postid       The post id.
     * @param bool $approvedonly Only approved (visible) comments. Default true.
     * @return int
     */
    public static function count_for_post(int $postid, bool $approvedonly = true): int {
        global $DB;
        $conditions = ['postid' => $postid];
        if ($approvedonly) {
            $conditions['approved'] = 1;
        }
        return $DB->count_records(self::TABLE, $conditions);
    }

    /**
     * A post's comments as a nested tree, oldest first at each level. Each returned row gains a
     * `children` array of its replies (recursively). A reply whose parent is not in the visible set
     * (for example a reply to a hidden comment, when only approved comments are fetched) is promoted
     * to the top level rather than dropped.
     *
     * @param int  $postid       The post id.
     * @param bool $approvedonly Only approved (visible) comments. Default true.
     * @return \stdClass[] The top-level comments, each with a `children` array.
     */
    public static function tree_for_post(int $postid, bool $approvedonly = true): array {
        $flat = self::for_post($postid, $approvedonly);
        $byid = [];
        foreach ($flat as $row) {
            $row->children = [];
            $byid[(int)$row->id] = $row;
        }
        $roots = [];
        foreach ($flat as $row) {
            $parentid = (int)($row->parentid ?? 0);
            if ($parentid > 0 && isset($byid[$parentid])) {
                $byid[$parentid]->children[] = $row;
            } else {
                $roots[] = $row;
            }
        }
        return $roots;
    }

    /**
     * Create a comment written on the site (not imported), returning its id.
     *
     * @param object $data postid and content (required); userid, authorname and parentid (optional).
     * @return int
     */
    public static function create(object $data): int {
        global $DB;
        $content = trim((string)($data->content ?? ''));
        if ($content === '') {
            throw new \moodle_exception('error_commentempty', 'local_imageblog');
        }
        $now = time();
        return (int)$DB->insert_record(self::TABLE, (object)[
            'postid'        => (int)$data->postid,
            'parentid'      => isset($data->parentid) && (int)$data->parentid > 0 ? (int)$data->parentid : null,
            'userid'        => isset($data->userid) && (int)$data->userid > 0 ? (int)$data->userid : null,
            'authorname'    => isset($data->authorname) && $data->authorname !== '' ? (string)$data->authorname : null,
            'content'       => $content,
            'contentformat' => FORMAT_PLAIN,
            'approved'      => 1,
            'timecreated'   => $now,
            'timemodified'  => $now,
        ]);
    }

    /**
     * Set a comment's approved (visible) flag.
     *
     * @param int $id       The comment id.
     * @param int $approved 1 to show, 0 to hide.
     * @return void
     */
    public static function set_approved(int $id, int $approved): void {
        global $DB;
        // Flag the decision as a local override so a later import does not rewrite approved from
        // the source status (see upsert_from_source).
        $DB->update_record(self::TABLE, (object)[
            'id'            => $id,
            'approved'      => $approved ? 1 : 0,
            'localoverride' => 1,
            'timemodified'  => time(),
        ]);
    }

    /**
     * Insert or update a comment imported from a source system, keyed by its source key so a
     * re-import updates it in place. Returns the local comment id. When the stored fingerprint
     * already matches the one supplied, nothing is written and the existing id is returned.
     *
     * @param string $system The source system, e.g. imis.
     * @param string $key    The source key (iMIS CommentKey).
     * @param object $data    postid, content and sourcehash (required); parentid, userid,
     *                        authorname, contentformat, approved and timecreated (optional).
     * @return int The local comment id.
     */
    public static function upsert_from_source(string $system, string $key, object $data): int {
        global $DB;
        $now = time();
        $hash = (string)($data->sourcehash ?? '');
        $existing = self::get_by_source($system, $key);
        if ($existing && $hash !== '' && (string)$existing->sourcehash === $hash) {
            return (int)$existing->id;
        }
        $record = (object)[
            'postid'        => (int)$data->postid,
            'parentid'      => isset($data->parentid) && (int)$data->parentid > 0 ? (int)$data->parentid : null,
            'userid'        => isset($data->userid) && (int)$data->userid > 0 ? (int)$data->userid : null,
            'authorname'    => isset($data->authorname) && $data->authorname !== '' ? (string)$data->authorname : null,
            'content'       => (string)($data->content ?? ''),
            'contentformat' => (int)($data->contentformat ?? FORMAT_PLAIN),
            'approved'      => !empty($data->approved) ? 1 : 0,
            'timemodified'  => $now,
            'sourcesystem'  => $system,
            'sourcekey'     => $key,
            'sourcehash'    => $hash,
        ];
        if ($existing) {
            $record->id = (int)$existing->id;
            // A moderator's local decision on this comment wins over the source status, so routine
            // re-synchronisation cannot unhide (or re-show) a comment they moderated. The record
            // omits localoverride, so update_record leaves that flag as it stands.
            if (!empty($existing->localoverride)) {
                $record->approved = (int)$existing->approved;
            }
            $DB->update_record(self::TABLE, $record);
            return (int)$existing->id;
        }
        $record->timecreated = (int)($data->timecreated ?? $now);
        return (int)$DB->insert_record(self::TABLE, $record);
    }

    /**
     * Point a comment at a parent comment (or detach it with null), if that differs from its
     * current parent. Ignores a parent that is the comment itself.
     *
     * @param int      $id       The comment id.
     * @param int|null $parentid The parent comment id, or null for top-level.
     * @return void
     */
    public static function set_parent(int $id, ?int $parentid): void {
        global $DB;
        $parentid = ($parentid !== null && $parentid > 0 && $parentid !== $id) ? $parentid : null;
        $current = $DB->get_field(self::TABLE, 'parentid', ['id' => $id]);
        if ($current === false) {
            return;
        }
        if ((int)$current === (int)$parentid) {
            return;
        }
        $DB->update_record(self::TABLE, (object)[
            'id'           => $id,
            'parentid'     => $parentid,
            'timemodified' => time(),
        ]);
    }

    /**
     * Delete a comment and every reply beneath it (the whole subtree), with their descendants.
     *
     * @param int $id The comment id.
     * @return void
     */
    public static function delete(int $id): void {
        global $DB;
        $ids = [$id];
        $frontier = [$id];
        // Walk down the reply tree breadth-first, collecting every descendant to delete together.
        while ($frontier) {
            [$insql, $inparams] = $DB->get_in_or_equal($frontier, SQL_PARAMS_NAMED);
            $children = $DB->get_fieldset_select(self::TABLE, 'id', "parentid $insql", $inparams);
            $children = array_values(array_diff(array_map('intval', $children), $ids));
            if (!$children) {
                break;
            }
            $ids = array_merge($ids, $children);
            $frontier = $children;
        }
        [$insql, $inparams] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
        $DB->delete_records_select(self::TABLE, "id $insql", $inparams);
    }

    /**
     * Delete every comment on a post (used when the post itself is removed).
     *
     * @param int $postid The post id.
     * @return void
     */
    public static function delete_for_post(int $postid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['postid' => $postid]);
    }
}
