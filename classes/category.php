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
 * Blog category / subcategory taxonomy CRUD helpers.
 *
 * @package    local_imageblog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_imageblog;

/**
 * A two-level category taxonomy for blog posts, mirroring the iMIS Smart Blogs
 * Category/Subcategory hierarchy. A top-level category has a null parent; a subcategory points at
 * its category through parentid. A post is linked to its category and (when it has one) its
 * subcategory through the local_imageblog_post_categories table. Imported rows carry the source
 * system and key so a re-import updates them in place instead of duplicating them.
 */
class category {
    /** @var string The categories table. */
    const TABLE = 'local_imageblog_categories';

    /** @var string The post-to-category link table. */
    const TABLE_LINK = 'local_imageblog_post_categories';

    /**
     * A single category row, or null when it does not exist.
     *
     * @param int $id The category id.
     * @return \stdClass|null
     */
    public static function get(int $id): ?\stdClass {
        global $DB;
        $record = $DB->get_record(self::TABLE, ['id' => $id]);
        return $record ?: null;
    }

    /**
     * A category imported from a source system, found by its source key, or null.
     *
     * @param string $system The source system, e.g. imis.
     * @param string $key    The source key (iMIS CategoryKey or SubcategoryKey).
     * @return \stdClass|null
     */
    public static function get_by_source(string $system, string $key): ?\stdClass {
        global $DB;
        $record = $DB->get_record(self::TABLE, ['sourcesystem' => $system, 'sourcekey' => $key], '*', IGNORE_MULTIPLE);
        return $record ?: null;
    }

    /**
     * Every category, top-level categories first and each one's subcategories after it, in display
     * order (sortorder then name).
     *
     * @return \stdClass[]
     */
    public static function all(): array {
        global $DB;
        $rows = $DB->get_records(self::TABLE, null, 'sortorder ASC, name ASC');
        $children = [];
        foreach ($rows as $row) {
            $parent = (int)($row->parentid ?? 0);
            if ($parent > 0) {
                $children[$parent][] = $row;
            }
        }
        $ordered = [];
        $seen = [];
        foreach ($rows as $row) {
            if ((int)($row->parentid ?? 0) > 0) {
                continue; // A subcategory: placed under its parent below, or appended as an orphan.
            }
            $ordered[] = $row;
            $seen[(int)$row->id] = true;
            foreach ($children[(int)$row->id] ?? [] as $child) {
                $ordered[] = $child;
                $seen[(int)$child->id] = true;
            }
        }
        // A subcategory whose parent is missing still appears, in order, after the rest.
        foreach ($rows as $row) {
            if (!isset($seen[(int)$row->id])) {
                $ordered[] = $row;
            }
        }
        return array_values($ordered);
    }

    /**
     * Insert or update a native category row (not tied to a source system), returning its id.
     *
     * @param object $data An object with name, and optionally id, parentid and sortorder.
     * @return int
     */
    public static function save(object $data): int {
        global $DB;
        $name = trim((string)($data->name ?? ''));
        if ($name === '') {
            throw new \moodle_exception('error_nameempty', 'local_imageblog');
        }
        $record = (object)[
            'name'         => $name,
            'parentid'     => isset($data->parentid) && (int)$data->parentid > 0 ? (int)$data->parentid : null,
            'sortorder'    => (int)($data->sortorder ?? 0),
            'timemodified' => time(),
        ];
        if (!empty($data->id)) {
            $record->id = (int)$data->id;
            $DB->update_record(self::TABLE, $record);
            return $record->id;
        }
        return (int)$DB->insert_record(self::TABLE, $record);
    }

    /**
     * Insert or update a category imported from a source system, keyed by its source key so a
     * re-import updates it in place. Returns the local category id.
     *
     * @param string   $system    The source system, e.g. imis.
     * @param string   $key       The source key (iMIS CategoryKey or SubcategoryKey).
     * @param string   $name      The category name.
     * @param int|null $parentid  The parent category's local id, or null for a top-level category.
     * @param int      $sortorder The display order.
     * @return int The local category id.
     */
    public static function upsert_from_source(
        string $system,
        string $key,
        string $name,
        ?int $parentid,
        int $sortorder = 0
    ): int {
        global $DB;
        $now = time();
        $existing = self::get_by_source($system, $key);
        if ($existing) {
            $samparent = (int)($existing->parentid ?? 0) === (int)($parentid ?? 0);
            if ((string)$existing->name !== $name || !$samparent || (int)$existing->sortorder !== $sortorder) {
                $DB->update_record(self::TABLE, (object)[
                    'id'           => (int)$existing->id,
                    'name'         => $name,
                    'parentid'     => $parentid,
                    'sortorder'    => $sortorder,
                    'timemodified' => $now,
                ]);
            }
            return (int)$existing->id;
        }
        return (int)$DB->insert_record(self::TABLE, (object)[
            'name'         => $name,
            'parentid'     => $parentid,
            'sortorder'    => $sortorder,
            'sourcesystem' => $system,
            'sourcekey'    => $key,
            'timemodified' => $now,
        ]);
    }

    /**
     * Replace the categories linked to a post with the given set (cleared then repopulated).
     *
     * @param int   $postid      The post id.
     * @param int[] $categoryids The category ids to link (duplicates and zeros are dropped).
     * @return void
     */
    public static function set_for_post(int $postid, array $categoryids): void {
        global $DB;
        $transaction = $DB->start_delegated_transaction();
        $DB->delete_records(self::TABLE_LINK, ['postid' => $postid]);
        foreach (array_unique(array_filter(array_map('intval', $categoryids))) as $categoryid) {
            $DB->insert_record(self::TABLE_LINK, (object)[
                'postid'     => $postid,
                'categoryid' => $categoryid,
            ]);
        }
        $transaction->allow_commit();
    }

    /**
     * The categories linked to a post, in display order.
     *
     * @param int $postid The post id.
     * @return \stdClass[]
     */
    public static function for_post(int $postid): array {
        global $DB;
        $sql = "SELECT c.*
                  FROM {" . self::TABLE . "} c
                  JOIN {" . self::TABLE_LINK . "} pc ON pc.categoryid = c.id
                 WHERE pc.postid = :postid
              ORDER BY c.sortorder ASC, c.name ASC";
        return array_values($DB->get_records_sql($sql, ['postid' => $postid]));
    }

    /**
     * Delete a category, its link rows, and detach any subcategories (they become top-level).
     *
     * @param int $id The category id.
     * @return void
     */
    public static function delete(int $id): void {
        global $DB;
        $transaction = $DB->start_delegated_transaction();
        $DB->delete_records(self::TABLE_LINK, ['categoryid' => $id]);
        $DB->set_field(self::TABLE, 'parentid', null, ['parentid' => $id]);
        $DB->delete_records(self::TABLE, ['id' => $id]);
        $transaction->allow_commit();
    }
}
