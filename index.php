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
 * Blog listing page.
 *
 * @package    local_imageblog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/local/imageblog/lib.php');

require_login();
$context = context_system::instance();
require_capability('local/imageblog:view', $context);

$datefromraw = optional_param('datefrom', '', PARAM_TEXT);
$datetoraw   = optional_param('dateto', '', PARAM_TEXT);
$datefrom    = $datefromraw !== '' ? strtotime($datefromraw . ' 00:00:00') : 0;
$dateto      = $datetoraw !== '' ? strtotime($datetoraw . ' 23:59:59') : 0;

// Status scope (visible only to authors/managers; defaults to published).
$canauthor = has_capability('local/imageblog:createpost', $context);
$canmanage = has_capability('local/imageblog:editanypost', $context);
$canseestatuses = $canauthor || $canmanage;

$status = optional_param('status', '', PARAM_ALPHA);
$validstatuses = [
    \local_imageblog\post::STATUS_PUBLISHED,
    \local_imageblog\post::STATUS_DRAFT,
    \local_imageblog\post::STATUS_ARCHIVED,
];
if (!in_array($status, array_merge([''], $validstatuses, ['mine']), true)) {
    $status = '';
}

$statuses = [\local_imageblog\post::STATUS_PUBLISHED];
$mineonly = false;
if ($canseestatuses) {
    if ($status === 'mine') {
        // Show only the current user's posts in any status.
        $statuses = $validstatuses;
        $mineonly = true;
    } else if (in_array($status, $validstatuses, true)) {
        $statuses = [$status];
        $mineonly = !$canmanage && $status !== \local_imageblog\post::STATUS_PUBLISHED;
    }
}

$filters = [
    'authorid'       => optional_param('authorid', 0, PARAM_INT),
    'posttype'       => optional_param('posttype', '', PARAM_ALPHA),
    'assessmentmode' => optional_param('assessmentmode', '', PARAM_ALPHA),
    'tagid'          => optional_param('tagid', 0, PARAM_INT),
    'levelid'        => optional_param('levelid', 0, PARAM_INT),
    'categoryid'     => optional_param('categoryid', 0, PARAM_INT),
    'keyword'        => optional_param('keyword', '', PARAM_RAW_TRIMMED),
    // Publish-date sort direction; anything but an explicit 'asc' keeps the newest-first default.
    'order'          => optional_param('order', 'desc', PARAM_ALPHA) === 'asc' ? 'asc' : 'desc',
    'datefrom'       => $datefrom ?: 0,
    'dateto'         => $dateto ?: 0,
    'datefromraw'    => $datefromraw,
    'datetoraw'      => $datetoraw,
    'page'           => optional_param('page', 0, PARAM_INT),
    'status'         => $status,
    'statuses'       => $statuses,
    'mineonly'       => $mineonly,
    'viewerid'       => (int)$USER->id,
    'canseestatuses' => $canseestatuses,
    'canviewmembers' => has_capability('local/imageblog:viewmembersonly', $context) || $canmanage,
    // Source-template facet: iMIS provenance metadata, so it is honoured only for the
    // authors/managers who may already widen the status scope (ordinary readers never see it).
    'sourcetemplate' => $canseestatuses ? optional_param('sourcetemplate', '', PARAM_RAW_TRIMMED) : '',
    // Saved-posts-only facet: scope the listing to posts the current user has bookmarked.
    'savedonly'      => optional_param('savedonly', 0, PARAM_BOOL),
    'savedby'        => optional_param('savedonly', 0, PARAM_BOOL) ? (int)$USER->id : 0,
    // Unread-only facet: scope the listing to posts the current user has not opened. Only logged-in
    // non-guest readers are tracked, so the facet is a no-op for anyone else.
    'unreadonly'     => optional_param('unreadonly', 0, PARAM_BOOL),
    'unreadby'       => (optional_param('unreadonly', 0, PARAM_BOOL) && isloggedin() && !isguestuser())
        ? (int)$USER->id
        : 0,
];

$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/imageblog/index.php'));
$PAGE->set_title(get_string('blogposts', 'local_imageblog'));
$PAGE->set_heading(get_string('blogposts', 'local_imageblog'));
$PAGE->set_pagelayout('standard');

if (get_config('local_imageblog', 'rss_enabled')) {
    $rssurl = (new moodle_url('/local/imageblog/rss.php'))->out(false);
    $PAGE->add_alternate_version(
        get_string('rss_link', 'local_imageblog'),
        $rssurl,
        'application/rss+xml'
    );
}

$perpage = 12;
$result = \local_imageblog\post::get_published($filters, $perpage);
$taxonomy = local_imageblog_get_taxonomy();

/** @var \local_imageblog\output\renderer $renderer */
$renderer = $PAGE->get_renderer('local_imageblog');

echo $OUTPUT->header();
echo local_imageblog_get_custom_css_html();
echo $renderer->render_listing(
    $result['posts'],
    $result['total'],
    (int)$filters['page'],
    $perpage,
    $filters,
    $taxonomy
);
echo $OUTPUT->footer();
