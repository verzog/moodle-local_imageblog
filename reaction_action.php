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
 * Toggles a reader reaction (like or save) on a post, then returns to where the reader was.
 *
 * @package    local_imageblog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/local/imageblog/lib.php');

require_login();
require_sesskey();

$context = context_system::instance();
require_capability('local/imageblog:view', $context);
require_capability('local/imageblog:react', $context);

$postid = required_param('postid', PARAM_INT);
$type   = required_param('type', PARAM_ALPHA);
$returnraw = optional_param('returnurl', '', PARAM_LOCALURL);

if (!\local_imageblog\reaction::is_valid_type($type)) {
    throw new moodle_exception('error_invalidstatus', 'local_imageblog');
}

$post = \local_imageblog\post::get($postid);
if (!$post) {
    throw new moodle_exception('error_notfound', 'local_imageblog');
}
// Only let a reader react to a post they can actually see, so a members-only or unpublished post
// cannot be liked or saved by id.
if (!\local_imageblog\post::can_view($post, $context)) {
    throw new moodle_exception('error_notfound', 'local_imageblog');
}

\local_imageblog\reaction::toggle($postid, (int)$USER->id, $type);

// Return to the listing (or wherever the reader acted from) when a local return URL was supplied,
// otherwise fall back to the post itself.
if ($returnraw !== '') {
    $returnurl = new moodle_url($returnraw);
    // A save/unsave can change which posts the listing holds (and so how many pages it has), so
    // drop any page offset: otherwise unsaving the last card on a later page of "Saved posts only"
    // would land on a now-empty page with no pagination to get back. The reader returns to page 1.
    $returnurl->remove_params(['page']);
} else {
    $returnurl = new moodle_url('/local/imageblog/view.php', ['id' => $postid]);
}
redirect($returnurl);
