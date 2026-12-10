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
 * Post model class.
 *
 * @package    local_imageblog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_imageblog;

/**
 * Represents a single blog post and provides data-access methods.
 */
class post {
    /** @var int */
    public int $id = 0;
    /** @var int */
    public int $authorid = 0;
    /** @var string */
    public string $title = '';
    /** @var string */
    public string $summary = '';
    /** @var string */
    public string $body = '';
    /** @var int */
    public int $bodyformat = 1;
    /** @var string draft|scheduled|published|archived */
    public string $status = self::STATUS_DRAFT;
    /** @var int Whether the post is restricted to members (1) or public (0). */
    public int $membersonly = 0;
    /** @var int|null Future timestamp when a scheduled post should auto-publish. */
    public ?int $timescheduled = null;
    /** @var int|null */
    public ?int $timepublished = null;
    /** @var int */
    public int $timecreated = 0;
    /** @var int */
    public int $timemodified = 0;
    /** @var bool */
    public bool $lazyimages = true;
    /** @var int|null */
    public ?int $forumpostid = null;
    /** @var int|null */
    public ?int $featuredimage = null;
    /** @var string One of post_type::* (blog, news, patientcase, …). */
    public string $posttype = post_type::BLOG;
    /** @var string none|practice|assessable. */
    public string $assessmentmode = post_type::MODE_NONE;
    /** @var string */
    public string $caseoutcome = '';
    /** @var int */
    public int $caseoutcomeformat = 1;
    /** @var bool */
    public bool $caserevealed = false;
    /** @var int|null */
    public ?int $caserevealedtime = null;
    /** @var int|null Timestamp for the scheduled auto-reveal, or null. */
    public ?int $caserevealat = null;
    /** @var int|null */
    public ?int $casebestdiagnosisid = null;
    /** @var int */
    public int $casedifficulty = 1;
    /** @var int|null Chosen rubric template id for evaluate posts, or null. */
    public ?int $rubricid = null;

    /** @var string Draft post status. */
    const STATUS_DRAFT     = 'draft';
    /** @var string Scheduled post status — auto-publishes at timescheduled. */
    const STATUS_SCHEDULED = 'scheduled';
    /** @var string Published post status. */
    const STATUS_PUBLISHED = 'published';
    /** @var string Archived post status. */
    const STATUS_ARCHIVED  = 'archived';

    /** @var string Filearea for embedded body images. */
    const FILEAREA_BODY     = 'post_images';
    /** @var string Filearea for the featured (cover) image. */
    const FILEAREA_FEATURED = 'featured_image';
    /** @var string Filearea for an equirectangular 360° panorama. */
    const FILEAREA_PANORAMA = 'panorama';
    /** @var string Filearea for embedded images in the case outcome editor. */
    const FILEAREA_CASEOUTCOME = 'case_outcome';

    /**
     * Fetch a single post by id.
     *
     * @param int $id
     * @return self|null
     */
    public static function get(int $id): ?self {
        global $DB;
        $record = $DB->get_record('local_imageblog_posts', ['id' => $id]);
        return $record ? self::from_record($record) : null;
    }

    /**
     * Whether the current user may manage this post (edit, publish, act on it).
     *
     * The author keeps management rights on their own posts while they still
     * hold createpost; a manager with editanypost may manage any post.
     *
     * @param self     $post
     * @param \context $context System context.
     * @return bool
     */
    public static function can_manage(self $post, \context $context): bool {
        global $USER;
        return has_capability('local/imageblog:editanypost', $context)
            || (((int)$post->authorid === (int)$USER->id)
                && has_capability('local/imageblog:createpost', $context));
    }

    /**
     * Whether the current user may see this post at all.
     *
     * Published posts are visible to anyone with the view capability; drafts,
     * scheduled and archived posts are visible only to the author or a manager.
     * Callers must still enforce the view capability separately.
     *
     * @param self     $post
     * @param \context $context System context.
     * @return bool
     */
    public static function can_view(self $post, \context $context): bool {
        if ($post->status !== self::STATUS_PUBLISHED) {
            return self::can_manage($post, $context);
        }
        // A published members-only post (as iMIS imports are) is visible only to members — holders
        // of the viewmembersonly capability — and to the post's own author or editors.
        if ((int)$post->membersonly === 1) {
            return has_capability('local/imageblog:viewmembersonly', $context)
                || self::can_manage($post, $context);
        }
        return true;
    }

    /**
     * Fetch posts for the listing page.
     *
     * By default returns only published posts. Pass `statuses` to widen the
     * window (e.g. include drafts), and pass `mineonly` + `viewerid` to scope
     * the result to a single author — used so non-managers can find their
     * own drafts without seeing other authors' unpublished work.
     *
     * @param array $filters Keys: authorid, posttype, assessmentmode, tagid,
     *                       levelid, categoryid, keyword, datefrom, dateto, page,
     *                       statuses (string[]), mineonly (bool),
     *                       viewerid (int), canviewmembers (bool),
     *                       savedby (int, restrict to posts this user saved),
     *                       unreadby (int, restrict to posts this user has not read),
     *                       sourcetemplate (string, restrict to posts imported from
     *                       this iMIS source template),
     *                       order (string 'asc'|'desc', publish-date sort direction;
     *                       defaults to 'desc', newest first)
     * @param int   $perpage
     * @return array With keys 'posts' (post[]) and 'total' (int).
     */
    public static function get_published(array $filters = [], int $perpage = 12): array {
        global $DB;

        $statuses = (array)($filters['statuses'] ?? [self::STATUS_PUBLISHED]);
        $statuses = array_values(array_intersect($statuses, [
            self::STATUS_PUBLISHED,
            self::STATUS_DRAFT,
            self::STATUS_SCHEDULED,
            self::STATUS_ARCHIVED,
        ]));
        if (!$statuses) {
            $statuses = [self::STATUS_PUBLISHED];
        }
        [$statussql, $statusparams] = $DB->get_in_or_equal($statuses, SQL_PARAMS_NAMED, 'st');
        $params = $statusparams;
        $where  = ["p.status $statussql"];
        $joins  = '';

        if (!empty($filters['mineonly']) && !empty($filters['viewerid'])) {
            $where[]            = 'p.authorid = :viewerid';
            $params['viewerid'] = (int)$filters['viewerid'];
        }

        if (!empty($filters['authorid'])) {
            $where[]            = 'p.authorid = :authorid';
            $params['authorid'] = (int)$filters['authorid'];
        }

        if (!empty($filters['posttype']) && post_type::is_valid((string)$filters['posttype'])) {
            $where[]            = 'p.posttype = :posttype';
            $params['posttype'] = (string)$filters['posttype'];
        }

        if (!empty($filters['assessmentmode']) && post_type::is_valid_mode((string)$filters['assessmentmode'])) {
            $where[]                  = 'p.assessmentmode = :assessmentmode';
            $params['assessmentmode'] = (string)$filters['assessmentmode'];
        }

        // Source template is the iMIS Smart Blogs template an imported post was built from (or
        // 'Legacy'/'Other'); the facet lets editors scope the listing to one of those templates.
        if (!empty($filters['sourcetemplate'])) {
            $where[]                  = 'p.sourcetemplate = :sourcetemplate';
            $params['sourcetemplate'] = (string)$filters['sourcetemplate'];
        }

        if (!empty($filters['tagid'])) {
            $joins .= ' JOIN {local_imageblog_post_tags} pt ON pt.postid = p.id ';
            $where[]         = 'pt.tagid = :tagid';
            $params['tagid'] = (int)$filters['tagid'];
        }

        if (!empty($filters['levelid'])) {
            $joins .= ' JOIN {local_imageblog_post_levels} pl ON pl.postid = p.id ';
            $where[]           = 'pl.levelid = :levelid';
            $params['levelid'] = (int)$filters['levelid'];
        }

        if (!empty($filters['categoryid'])) {
            // Posts are linked to both their category and subcategory, so filtering by a top-level
            // category also returns posts filed only under one of its subcategories.
            $joins .= ' JOIN {local_imageblog_post_categories} pc ON pc.postid = p.id ';
            $where[]              = 'pc.categoryid = :categoryid';
            $params['categoryid'] = (int)$filters['categoryid'];
        }

        // Members-only posts are hidden unless the caller says the viewer may see them (the
        // viewmembersonly capability, resolved by the page). An author always sees their own, and
        // callers that pass no viewer at all (e.g. the anonymous RSS feed) never see members-only.
        if (empty($filters['canviewmembers'])) {
            $viewerid = (int)($filters['viewerid'] ?? 0);
            if ($viewerid > 0) {
                $where[]             = '(p.membersonly = 0 OR p.authorid = :mviewerid)';
                $params['mviewerid'] = $viewerid;
            } else {
                $where[] = 'p.membersonly = 0';
            }
        }

        // Restrict to posts the given user has saved (bookmarked). The join to a single user's save
        // rows yields at most one row per post, so it does not inflate the result.
        if (!empty($filters['savedby'])) {
            $joins .= ' JOIN {local_imageblog_reactions} rx ON rx.postid = p.id ';
            $where[]             = 'rx.userid = :savedby AND rx.reaction = :savedtype';
            $params['savedby']   = (int)$filters['savedby'];
            $params['savedtype'] = reaction::SAVE;
        }

        // Restrict to posts the given user has not yet opened. NOT EXISTS keeps the result free of
        // extra rows (a post has at most one read row per user anyway), so it leaves the count and
        // pagination untouched.
        if (!empty($filters['unreadby'])) {
            $where[] = 'NOT EXISTS (SELECT 1 FROM {local_imageblog_postreads} ur
                                     WHERE ur.postid = p.id AND ur.userid = :unreadby)';
            $params['unreadby'] = (int)$filters['unreadby'];
        }

        if (!empty($filters['datefrom'])) {
            $where[]            = 'p.timepublished >= :datefrom';
            $params['datefrom'] = (int)$filters['datefrom'];
        }
        if (!empty($filters['dateto'])) {
            $where[]          = 'p.timepublished <= :dateto';
            $params['dateto'] = (int)$filters['dateto'];
        }

        if (!empty($filters['keyword'])) {
            $titlelike = $DB->sql_like('p.title', ':keyword_title', false);
            $taglike   = $DB->sql_like('t.name', ':keyword_tag', false);
            $where[] = "($titlelike OR EXISTS (
                            SELECT 1
                              FROM {local_imageblog_post_tags} kt
                              JOIN {local_imageblog_tags} t ON t.id = kt.tagid
                             WHERE kt.postid = p.id AND $taglike
                        ))";
            $kw = '%' . $DB->sql_like_escape($filters['keyword']) . '%';
            $params['keyword_title'] = $kw;
            $params['keyword_tag']   = $kw;
        }

        $wheresql = implode(' AND ', $where);
        $page     = max(0, (int)($filters['page'] ?? 0));

        // Publish-date sort direction. Only the two whitelisted keywords ever reach the SQL, so
        // interpolating $dir is safe; anything but an explicit 'asc' keeps the newest-first default.
        $dir = ((string)($filters['order'] ?? 'desc') === 'asc') ? 'ASC' : 'DESC';

        // Fetch ids first so the DISTINCT only operates on the id +
        // sort-key columns — DISTINCT over the full row would have to sort
        // body/summary text columns and is rejected by Postgres.
        $idsql = "SELECT DISTINCT p.id,
                         COALESCE(p.timepublished, p.timemodified, p.timecreated) AS sortkey
                    FROM {local_imageblog_posts} p
                    $joins
                   WHERE $wheresql
                ORDER BY sortkey $dir, p.id $dir";

        $countsql = "SELECT COUNT(DISTINCT p.id)
                       FROM {local_imageblog_posts} p
                       $joins
                      WHERE $wheresql";

        $total = (int)$DB->count_records_sql($countsql, $params);
        $idrows = $DB->get_records_sql($idsql, $params, $page * $perpage, $perpage);
        $ids = array_map(fn($r) => (int)$r->id, array_values($idrows));
        if (!$ids) {
            return ['posts' => [], 'total' => $total];
        }
        [$insql, $inparams] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'pid');
        $records = $DB->get_records_select('local_imageblog_posts', "id $insql", $inparams);
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($records[$id])) {
                $ordered[] = $records[$id];
            }
        }
        $posts = array_map([self::class, 'from_record'], $ordered);

        return ['posts' => $posts, 'total' => $total];
    }

    /**
     * Save a new or updated post, including editor and filemanager content.
     *
     * @param object   $data    Form data from post_form
     * @param \context $context System context
     * @return int Post id
     */
    public static function save(object $data, \context $context): int {
        global $DB, $USER, $CFG;

        require_once($CFG->dirroot . '/lib/filelib.php');
        require_once($CFG->dirroot . '/lib/formslib.php');

        $now = time();
        $isnew = empty($data->id);

        $requestedstatus = $data->status ?? self::STATUS_DRAFT;
        $validstatuses = [
            self::STATUS_DRAFT,
            self::STATUS_SCHEDULED,
            self::STATUS_PUBLISHED,
            self::STATUS_ARCHIVED,
        ];
        if (!in_array($requestedstatus, $validstatuses, true)) {
            $requestedstatus = self::STATUS_DRAFT;
        }

        $existing = $isnew
            ? null
            : $DB->get_record('local_imageblog_posts', ['id' => (int)$data->id], '*', MUST_EXIST);

        // Re-check edit rights against the *saved* id, not just the page-load
        // id. edit.php authorises on the query-string id, but the update path
        // keys off the submitted hidden id, so without this a tampered POST
        // could edit another author's post with only createpost. Authors may
        // edit their own posts; editing anyone's needs editanypost.
        if (!$isnew) {
            $canedit = ((int)$existing->authorid === (int)$USER->id
                    && has_capability('local/imageblog:createpost', $context))
                || has_capability('local/imageblog:editanypost', $context);
            if (!$canedit) {
                throw new \moodle_exception('error_nopermission', 'local_imageblog');
            }
        }

        // Transitions that make the post live (now or in the future) require
        // the publish capability. editanypost is the admin override.
        $canpublish = has_capability('local/imageblog:publishpost', $context)
            || has_capability('local/imageblog:editanypost', $context);
        $previousstatus = $existing->status ?? self::STATUS_DRAFT;
        $livestatuses = [self::STATUS_PUBLISHED, self::STATUS_SCHEDULED];
        if (!$canpublish) {
            $waslive = in_array($previousstatus, $livestatuses, true);
            $willbelive = in_array($requestedstatus, $livestatuses, true);
            if ($willbelive && !$waslive) {
                $requestedstatus = self::STATUS_DRAFT;
            } else if ($waslive && !$willbelive) {
                $requestedstatus = $previousstatus;
            }
        }

        // Validate and normalise the schedule timestamp.
        $timescheduled = isset($data->timescheduled) ? (int)$data->timescheduled : 0;
        if ($requestedstatus === self::STATUS_SCHEDULED) {
            if ($timescheduled <= $now) {
                // A past or empty schedule time means "publish now".
                $requestedstatus = self::STATUS_PUBLISHED;
                $timescheduled = null;
            }
        } else {
            $timescheduled = null;
        }

        $record = new \stdClass();
        $record->title       = $data->title;
        $record->summary     = $data->summary ?? '';
        $record->status      = $requestedstatus;
        $record->timescheduled = $timescheduled;
        $record->lazyimages  = !empty($data->lazyimages) ? 1 : 0;
        $record->bodyformat  = FORMAT_HTML;
        $record->body        = '';
        $record->timemodified = $now;
        $record->posttype = (!empty($data->posttype) && post_type::is_valid((string)$data->posttype))
            ? (string)$data->posttype
            : post_type::BLOG;
        // Assessment mode only applies to interactive types, where a post is
        // always assessable (CPD) or practice; it falls back to the default
        // (assessable) when unset or invalid. Read-only types (Blog Post, News,
        // Reference Article) are always 'none'.
        if (post_type::is_interactive($record->posttype)) {
            $mode = (string)($data->assessmentmode ?? '');
            $record->assessmentmode = post_type::is_valid_interactive_mode($mode)
                ? $mode
                : post_type::default_interactive_mode();
        } else {
            $record->assessmentmode = post_type::MODE_NONE;
        }
        // Difficulty (CPD scaling) and the optional author-set auto-reveal time
        // apply to every interactive type — diagnose and evaluate alike. A null
        // caserevealat means the admin default window (from publish) applies,
        // enforced on cron.
        if (post_type::is_interactive($record->posttype)) {
            $record->casedifficulty = max(1, min(5, (int)($data->casedifficulty ?? 1)));
            $record->caserevealat = !empty($data->caserevealat) ? (int)$data->caserevealat : null;
        }
        // The chosen rubric template belongs to evaluate posts only; cleared
        // for any other type.
        $record->rubricid = null;
        if (post_type::is_evaluate($record->posttype)) {
            $rid = (int)($data->rubricid ?? 0);
            $record->rubricid = ($rid > 0 && rubric::template_exists($rid)) ? $rid : null;
        }

        // Changing a post's type changes (or removes) its interaction, so the
        // reveal state carried from the old interaction no longer applies —
        // reset it. Otherwise an already-revealed case converted to an evaluate
        // post (or the reverse) would appear revealed with the wrong data.
        if (!$isnew && $existing->posttype !== $record->posttype) {
            $record->caserevealed = 0;
            $record->caserevealedtime = null;
            $record->casebestdiagnosisid = null;
        }

        $becamepublished = false;
        if ($isnew) {
            $record->authorid    = (int)$USER->id;
            $record->timecreated = $now;
            $record->timepublished = ($record->status === self::STATUS_PUBLISHED) ? $now : null;
            $record->id = (int)$DB->insert_record('local_imageblog_posts', $record);
            $becamepublished = ($record->status === self::STATUS_PUBLISHED);
        } else {
            $record->id = (int)$existing->id;
            if (
                $existing->status !== self::STATUS_PUBLISHED
                && $record->status === self::STATUS_PUBLISHED
            ) {
                $record->timepublished = $now;
                $becamepublished = true;
            }
            $DB->update_record('local_imageblog_posts', $record);
        }

        // Process body editor (text + draft files for embedded images).
        if (!empty($data->body_editor)) {
            $data->id = $record->id;
            $data = file_postupdate_standard_editor(
                $data,
                'body',
                self::editor_options($context),
                $context,
                'local_imageblog',
                self::FILEAREA_BODY,
                $record->id
            );
            $DB->update_record('local_imageblog_posts', (object)[
                'id'         => $record->id,
                'body'       => $data->body,
                'bodyformat' => $data->bodyformat,
            ]);
        }

        // Process the case outcome editor when this is a diagnose-type post.
        if (post_type::is_diagnose($record->posttype) && !empty($data->caseoutcome_editor)) {
            $data->id = $record->id;
            $data = file_postupdate_standard_editor(
                $data,
                'caseoutcome',
                self::editor_options($context),
                $context,
                'local_imageblog',
                self::FILEAREA_CASEOUTCOME,
                $record->id
            );
            $DB->update_record('local_imageblog_posts', (object)[
                'id'                => $record->id,
                'caseoutcome'       => $data->caseoutcome,
                'caseoutcomeformat' => $data->caseoutcomeformat,
            ]);
        }

        // Save featured image draft files into the permanent area.
        if (!empty($data->featured_image)) {
            file_save_draft_area_files(
                (int)$data->featured_image,
                $context->id,
                'local_imageblog',
                self::FILEAREA_FEATURED,
                $record->id,
                self::featured_options()
            );
        }

        // The 360° panorama is an optional component. Persist its draft
        // files only when the author enabled it; otherwise clear any
        // previously stored panorama so disabling the toggle removes it.
        if (!empty($data->haspanorama) && !empty($data->panorama_image)) {
            file_save_draft_area_files(
                (int)$data->panorama_image,
                $context->id,
                'local_imageblog',
                self::FILEAREA_PANORAMA,
                $record->id,
                self::panorama_options()
            );
        } else {
            get_file_storage()->delete_area_files(
                $context->id,
                'local_imageblog',
                self::FILEAREA_PANORAMA,
                $record->id
            );
        }

        $tagids        = isset($data->tagids) && is_array($data->tagids)
            ? self::resolve_tagids($data->tagids)
            : [];
        $levelids      = isset($data->levelids) && is_array($data->levelids) ? $data->levelids : [];
        self::set_taxonomy($record->id, $tagids, $levelids);

        if ($becamepublished) {
            subscription::notify_immediate_subscribers($record->id);
        }

        // If an already-revealed diagnose case is switched to assessable (e.g.
        // from practice), its participants never had CPD queued at reveal time.
        // Queue the idempotent award now so turning assessment on after the
        // reveal backfills their hours.
        if (
            !$isnew
            && post_type::is_diagnose($record->posttype)
            && !empty($existing->caserevealed)
            && $record->assessmentmode === post_type::MODE_ASSESSABLE
            && ($existing->assessmentmode ?? post_type::MODE_NONE) !== post_type::MODE_ASSESSABLE
        ) {
            case_post::queue_cpd_award($record->id);
        }

        return $record->id;
    }

    /**
     * Standard editor options for the body field.
     *
     * @param \context $context
     * @return array
     */
    public static function editor_options(\context $context): array {
        global $CFG;
        return [
            'maxfiles'  => 20,
            'maxbytes'  => $CFG->maxbytes,
            'trusttext' => false,
            'context'   => $context,
            'subdirs'   => false,
        ];
    }

    /**
     * Filemanager options for the featured image.
     *
     * @return array
     */
    public static function featured_options(): array {
        return [
            'maxbytes'       => 2097152,
            'accepted_types' => ['.jpg', '.jpeg', '.png', '.webp'],
            'maxfiles'       => 1,
            'subdirs'        => 0,
        ];
    }

    /**
     * Filemanager options for a 360° panorama image. Allows larger files
     * because equirectangular sources are typically high-resolution.
     *
     * @return array
     */
    public static function panorama_options(): array {
        return [
            'maxbytes'       => 20 * 1024 * 1024,
            'accepted_types' => ['.jpg', '.jpeg', '.png'],
            'maxfiles'       => 1,
            'subdirs'        => 0,
        ];
    }

    /**
     * Update the status of a single post in place.
     *
     * @param int $postid
     * @param string $status One of self::STATUS_*
     */
    public static function set_status(int $postid, string $status): void {
        global $DB;
        $allowed = [
            self::STATUS_DRAFT,
            self::STATUS_SCHEDULED,
            self::STATUS_PUBLISHED,
            self::STATUS_ARCHIVED,
        ];
        if (!in_array($status, $allowed, true)) {
            throw new \moodle_exception('error_invalidstatus', 'local_imageblog');
        }
        $now = time();
        $update = (object)[
            'id'           => $postid,
            'status'       => $status,
            'timemodified' => $now,
        ];
        // Moving off the scheduled state clears the pending timestamp; moving
        // to published for the first time stamps timepublished.
        if ($status !== self::STATUS_SCHEDULED) {
            $update->timescheduled = null;
        }
        $waspublished = false;
        if ($status === self::STATUS_PUBLISHED) {
            $existing = $DB->get_record(
                'local_imageblog_posts',
                ['id' => $postid],
                'status, timepublished'
            );
            $waspublished = $existing && $existing->status === self::STATUS_PUBLISHED;
            if ($existing && empty($existing->timepublished)) {
                $update->timepublished = $now;
            }
        }
        $DB->update_record('local_imageblog_posts', $update);
        if ($status === self::STATUS_PUBLISHED && !$waspublished) {
            subscription::notify_immediate_subscribers($postid);
        }
    }

    /**
     * Convert a mixed array of tag ids and free-text tag names (as produced by
     * the autocomplete element with tags=true) into a list of existing tag ids,
     * creating any new tags on the fly.
     *
     * @param array $values
     * @return int[]
     */
    private static function resolve_tagids(array $values): array {
        global $DB;
        $ids = [];
        foreach ($values as $value) {
            if ($value === '' || $value === null) {
                continue;
            }
            // Treat as an existing id only when a row with that id exists;
            // otherwise (including numeric tag names like "2024") fall through
            // to the slug/create path.
            if (is_int($value) || (is_string($value) && ctype_digit($value))) {
                $candidateid = (int)$value;
                if ($candidateid > 0 && $DB->record_exists('local_imageblog_tags', ['id' => $candidateid])) {
                    $ids[] = $candidateid;
                    continue;
                }
            }
            $name = trim((string)$value);
            if ($name === '') {
                continue;
            }
            $slug = taxonomy::slugify($name);
            $existing = $DB->get_record('local_imageblog_tags', ['slug' => $slug], 'id');
            if ($existing) {
                $ids[] = (int)$existing->id;
                continue;
            }
            $ids[] = taxonomy::save(taxonomy::TYPE_TAG, (object)['name' => $name]);
        }
        return array_values(array_unique($ids));
    }

    /**
     * Replace the tag and level associations for this post.
     *
     * @param int   $postid
     * @param int[] $tagids
     * @param int[] $levelids
     */
    public static function set_taxonomy(
        int $postid,
        array $tagids,
        array $levelids
    ): void {
        global $DB;

        // Wrap the clear-then-repopulate in a transaction so a failure part way
        // through cannot leave the post with its taxonomy links wiped and not
        // rebuilt.
        $transaction = $DB->start_delegated_transaction();

        $DB->delete_records('local_imageblog_post_tags', ['postid' => $postid]);
        $DB->delete_records('local_imageblog_post_levels', ['postid' => $postid]);

        foreach (array_unique(array_filter(array_map('intval', $tagids))) as $tagid) {
            $DB->insert_record('local_imageblog_post_tags', (object)[
                'postid' => $postid,
                'tagid'  => $tagid,
            ]);
        }

        foreach (array_unique(array_filter(array_map('intval', $levelids))) as $levelid) {
            $DB->insert_record('local_imageblog_post_levels', (object)[
                'postid'  => $postid,
                'levelid' => $levelid,
            ]);
        }

        $transaction->allow_commit();
    }

    /**
     * Tag ids attached to this post.
     *
     * @return int[]
     */
    public function get_tag_ids(): array {
        global $DB;
        return array_map('intval', array_values($DB->get_fieldset_select(
            'local_imageblog_post_tags',
            'tagid',
            'postid = :postid',
            ['postid' => $this->id]
        )));
    }

    /**
     * Level ids attached to this post.
     *
     * @return int[]
     */
    public function get_level_ids(): array {
        global $DB;
        return array_map('intval', array_values($DB->get_fieldset_select(
            'local_imageblog_post_levels',
            'levelid',
            'postid = :postid',
            ['postid' => $this->id]
        )));
    }

    /**
     * Tags attached to this post.
     *
     * @return \stdClass[]
     */
    public function get_tags(): array {
        global $DB;
        $sql = "SELECT t.*
                  FROM {local_imageblog_tags} t
                  JOIN {local_imageblog_post_tags} pt ON pt.tagid = t.id
                 WHERE pt.postid = :postid
              ORDER BY t.name";
        return array_values($DB->get_records_sql($sql, ['postid' => $this->id]));
    }

    /**
     * Difficulty levels attached to this post.
     *
     * @return \stdClass[]
     */
    public function get_levels(): array {
        global $DB;
        $sql = "SELECT l.*
                  FROM {local_imageblog_levels} l
                  JOIN {local_imageblog_post_levels} pl ON pl.levelid = l.id
                 WHERE pl.postid = :postid
              ORDER BY l.sortorder";
        return array_values($DB->get_records_sql($sql, ['postid' => $this->id]));
    }

    /**
     * URL to the featured image, or null if none.
     *
     * @return \moodle_url|null
     */
    public function get_featured_image_url(): ?\moodle_url {
        $context = \context_system::instance();
        $fs      = get_file_storage();
        $files   = $fs->get_area_files(
            $context->id,
            'local_imageblog',
            self::FILEAREA_FEATURED,
            $this->id,
            'itemid, filepath, filename',
            false
        );
        if (!$files) {
            return null;
        }
        $file = reset($files);
        return \moodle_url::make_pluginfile_url(
            $file->get_contextid(),
            $file->get_component(),
            $file->get_filearea(),
            $file->get_itemid(),
            $file->get_filepath(),
            $file->get_filename()
        );
    }

    /**
     * URL to the 360° panorama image, or null if none.
     *
     * @return \moodle_url|null
     */
    public function get_panorama_url(): ?\moodle_url {
        $context = \context_system::instance();
        $fs      = get_file_storage();
        $files   = $fs->get_area_files(
            $context->id,
            'local_imageblog',
            self::FILEAREA_PANORAMA,
            $this->id,
            'itemid, filepath, filename',
            false
        );
        if (!$files) {
            return null;
        }
        $file = reset($files);
        return \moodle_url::make_pluginfile_url(
            $file->get_contextid(),
            $file->get_component(),
            $file->get_filearea(),
            $file->get_itemid(),
            $file->get_filepath(),
            $file->get_filename()
        );
    }

    /**
     * Build a post object from a DB record.
     *
     * @param \stdClass $record
     * @return self
     */
    private static function from_record(\stdClass $record): self {
        $post                = new self();
        $post->id            = (int)$record->id;
        $post->authorid      = (int)$record->authorid;
        $post->title         = $record->title;
        $post->summary       = $record->summary ?? '';
        $post->body          = $record->body ?? '';
        $post->bodyformat    = (int)($record->bodyformat ?? FORMAT_HTML);
        $post->status        = $record->status;
        $post->membersonly   = (int)($record->membersonly ?? 0);
        $post->timescheduled = isset($record->timescheduled) ? (int)$record->timescheduled : null;
        $post->timepublished = isset($record->timepublished) ? (int)$record->timepublished : null;
        $post->timecreated   = (int)$record->timecreated;
        $post->timemodified  = (int)$record->timemodified;
        $post->lazyimages    = !empty($record->lazyimages);
        $post->forumpostid   = isset($record->forumpostid) ? (int)$record->forumpostid : null;
        $post->featuredimage = isset($record->featuredimage) ? (int)$record->featuredimage : null;
        $post->posttype          = $record->posttype ?? post_type::BLOG;
        $post->assessmentmode    = $record->assessmentmode ?? post_type::MODE_NONE;
        $post->caseoutcome       = $record->caseoutcome ?? '';
        $post->caseoutcomeformat = (int)($record->caseoutcomeformat ?? FORMAT_HTML);
        $post->caserevealed      = !empty($record->caserevealed);
        $post->caserevealedtime  = isset($record->caserevealedtime) ? (int)$record->caserevealedtime : null;
        $post->caserevealat      = isset($record->caserevealat) ? (int)$record->caserevealat : null;
        $post->casebestdiagnosisid = isset($record->casebestdiagnosisid) ? (int)$record->casebestdiagnosisid : null;
        $post->casedifficulty    = (int)($record->casedifficulty ?? 1);
        $post->rubricid          = isset($record->rubricid) ? (int)$record->rubricid : null;
        return $post;
    }
}
