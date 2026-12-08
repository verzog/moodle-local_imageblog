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
 * Handles comment actions: post a comment or reply, and (for moderators) hide or show one.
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

$postid = required_param('postid', PARAM_INT);
$action = required_param('action', PARAM_ALPHA);

$post = \local_imageblog\post::get($postid);
if (!$post) {
    throw new moodle_exception('error_notfound', 'local_imageblog');
}
// Only allow interaction with posts the user can actually see, so a comment-capable user cannot
// post to or moderate comments on a draft or archived post by id.
if (!\local_imageblog\post::can_view($post, $context)) {
    throw new moodle_exception('error_notfound', 'local_imageblog');
}

$canmoderate = \local_imageblog\post::can_manage($post, $context)
    || has_capability('local/imageblog:moderatecomments', $context);

$returnurl = new moodle_url('/local/imageblog/view.php', ['id' => $postid]);

switch ($action) {
    case 'add':
        require_capability('local/imageblog:comment', $context);
        $content = trim(required_param('content', PARAM_TEXT));
        $parentid = optional_param('parentid', 0, PARAM_INT);
        if ($content === '') {
            redirect(
                $returnurl,
                get_string('error_emptyfield', 'local_imageblog'),
                null,
                \core\output\notification::NOTIFY_ERROR
            );
        }
        if ($parentid > 0) {
            $parent = \local_imageblog\comment::get($parentid);
            // The parent must belong to this post; a reader may only reply to a visible comment.
            if (
                !$parent || (int)$parent->postid !== $postid
                || ((int)$parent->approved !== 1 && !$canmoderate)
            ) {
                throw new moodle_exception('error_commentparent', 'local_imageblog');
            }
        }
        $id = \local_imageblog\comment::create((object)[
            'postid'   => $postid,
            'parentid' => $parentid,
            'userid'   => (int)$USER->id,
            'content'  => $content,
        ]);
        redirect(
            new moodle_url('/local/imageblog/view.php', ['id' => $postid], 'comment-' . $id),
            get_string('comment_added', 'local_imageblog'),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
        break;

    case 'hide':
    case 'show':
        if (!$canmoderate) {
            throw new moodle_exception('error_nopermission', 'local_imageblog');
        }
        $commentid = required_param('commentid', PARAM_INT);
        $comment = \local_imageblog\comment::get($commentid);
        if (!$comment || (int)$comment->postid !== $postid) {
            throw new moodle_exception('error_notfound', 'local_imageblog');
        }
        \local_imageblog\comment::set_approved($commentid, $action === 'show' ? 1 : 0);
        redirect(
            new moodle_url('/local/imageblog/view.php', ['id' => $postid], 'comment-' . $commentid),
            get_string($action === 'show' ? 'comment_shown' : 'comment_hidden', 'local_imageblog'),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
        break;

    default:
        throw new moodle_exception('error_invalidstatus', 'local_imageblog');
}
