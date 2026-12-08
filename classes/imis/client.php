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
 * Read the iMIS Smart Blogs entities through local_membershipbridge's REST client.
 *
 * @package    local_imageblog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_imageblog\imis;

/**
 * A thin, read-only wrapper over the iMIS REST client provided and configured by
 * local_membershipbridge. The dependency is soft: Image blog installs and runs
 * without membershipbridge, and the iMIS import features light up only when it is
 * present and configured ({@see client::is_available()}). This class never writes
 * to iMIS and never takes iMIS credentials of its own — membershipbridge holds them.
 */
class client {
    /** @var string Smart Blogs post entity. */
    const PATH_POSTS = '/api/Smart_Blogs_Blog_Post';

    /** @var string Smart Blogs comment entity. */
    const PATH_COMMENTS = '/api/Smart_Blogs_Comment';

    /** @var string Smart Blogs category entity. */
    const PATH_CATEGORIES = '/api/Smart_Blogs_Category';

    /** @var string Smart Blogs subcategory entity. */
    const PATH_SUBCATEGORIES = '/api/Smart_Blogs_Subcategory';

    /** @var string Smart Blogs template entity. */
    const PATH_TEMPLATES = '/api/Smart_Blogs_Template';

    /** @var \local_membershipbridge\rest_client The membershipbridge REST client. */
    private \local_membershipbridge\rest_client $rest;

    /**
     * Whether the iMIS bridge is installed and configured, so an import can run.
     *
     * @return bool
     */
    public static function is_available(): bool {
        return class_exists('\local_membershipbridge\rest_client')
            && \local_membershipbridge\rest_client::is_configured();
    }

    /**
     * Open a read-only iMIS client, reusing membershipbridge's configured connection.
     *
     * @throws \moodle_exception When the membershipbridge iMIS client is unavailable.
     */
    public function __construct() {
        if (!self::is_available()) {
            throw new \moodle_exception('imis_unavailable', 'local_imageblog');
        }
        $this->rest = new \local_membershipbridge\rest_client();
    }

    /**
     * The iMIS site base URL (no trailing slash), for resolving image and link addresses.
     *
     * @return string
     */
    public function base_url(): string {
        return rtrim((string)get_config('local_membershipbridge', 'rest_base_url'), '/');
    }

    /**
     * Every published and unpublished Smart Blogs post (the caller filters by Status).
     *
     * @return object[] GenericEntityData rows; read fields with {@see client::prop()}.
     */
    public function fetch_posts(): array {
        return $this->rest->get_all_entities(self::PATH_POSTS, 100);
    }

    /**
     * One Smart Blogs post by its blog key, or null if there is none.
     *
     * @param string $blogkey The BlogKey.
     * @return object|null
     */
    public function fetch_post(string $blogkey): ?object {
        $rows = $this->rest->get_all_entities(self::PATH_POSTS . '?BlogKey=' . rawurlencode($blogkey), 1);
        return $rows[0] ?? null;
    }

    /**
     * A post's comments.
     *
     * @param string $blogkey The BlogKey.
     * @return object[] GenericEntityData rows; read fields with {@see client::prop()}.
     */
    public function fetch_comments(string $blogkey): array {
        return $this->rest->get_all_entities(self::PATH_COMMENTS . '?BlogKey=' . rawurlencode($blogkey), 100);
    }

    /**
     * The Smart Blogs categories.
     *
     * @return object[]
     */
    public function fetch_categories(): array {
        return $this->rest->get_all_entities(self::PATH_CATEGORIES, 100);
    }

    /**
     * The Smart Blogs subcategories.
     *
     * @return object[]
     */
    public function fetch_subcategories(): array {
        return $this->rest->get_all_entities(self::PATH_SUBCATEGORIES, 100);
    }

    /**
     * The Smart Blogs templates (their layouts, for labelling which template a post came from).
     *
     * @return object[]
     */
    public function fetch_templates(): array {
        return $this->rest->get_all_entities(self::PATH_TEMPLATES, 200);
    }

    /**
     * A named property of a GenericEntityData row, type-wrapped scalars unwrapped (null if absent).
     *
     * @param object $row  The row from a fetch_* call.
     * @param string $name The property name.
     * @return mixed
     */
    public static function prop(object $row, string $name) {
        return \local_membershipbridge\rest_client::property($row, $name);
    }
}
