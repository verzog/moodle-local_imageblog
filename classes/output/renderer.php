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
 * Output renderer.
 *
 * @package    local_imageblog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_imageblog\output;

use local_imageblog\post;
use local_imageblog\case_post;
use local_imageblog\comment;
use local_imageblog\evaluation;
use local_imageblog\gallery;
use local_imageblog\post_type;
use local_imageblog\reaction;
use local_imageblog\readstate;
use local_imageblog\rubric;
use moodle_url;
use plugin_renderer_base;

/**
 * Renderer for local_imageblog.
 */
class renderer extends plugin_renderer_base {
    /**
     * Render the listing page.
     *
     * @param post[] $posts
     * @param int    $total
     * @param int    $page    Current page (0-indexed)
     * @param int    $perpage
     * @param array  $filters
     * @param array  $taxonomy
     * @return string
     */
    public function render_listing(
        array $posts,
        int $total,
        int $page,
        int $perpage,
        array $filters,
        array $taxonomy
    ): string {
        $batch = $this->prefetch_card_data($posts);
        $cards = [];
        foreach ($posts as $p) {
            $cards[] = $this->build_card_context($p, $batch);
        }

        global $USER;
        $subsenabled = (bool)get_config('local_imageblog', 'subscriptions_enabled');
        $issubscribed = $subsenabled
            && isloggedin()
            && !isguestuser()
            && \local_imageblog\subscription::get_for_user((int)$USER->id) !== null;

        $rssenabled = (bool)get_config('local_imageblog', 'rss_enabled');

        // The current listing URL, so a save toggled from a card returns to the same filtered view.
        $pageurl = qualified_me();

        $context = [
            'cards'      => $cards,
            'hascards'   => !empty($cards),
            'total'      => $total,
            'filterbar'  => $this->build_filter_context($filters, $taxonomy),
            'pagination' => $this->build_pagination($total, $page, $perpage, $filters),
            'cancreate'  => has_capability('local/imageblog:createpost', \context_system::instance()),
            'newposturl' => (new moodle_url('/local/imageblog/edit.php'))->out(false),
            'subsenabled' => $subsenabled,
            'issubscribed' => $issubscribed,
            'subscribeurl' => (new moodle_url('/local/imageblog/subscribe.php'))->out(false),
            'rssenabled' => $rssenabled,
            'rssurl' => (new moodle_url('/local/imageblog/rss.php'))->out(false),
            // Engagement scope shared by every card's save form (looked up from card context).
            'canreact'    => has_capability('local/imageblog:react', \context_system::instance()),
            'sesskey'     => sesskey(),
            'reactionurl' => (new moodle_url('/local/imageblog/reaction_action.php'))->out(false),
            'returnurl'   => $pageurl ?: '',
        ];

        return $this->render_from_template('local_imageblog/listing', $context);
    }

    /**
     * Render a single post page.
     *
     * @param post $post
     * @return string
     */
    public function render_post(post $post): string {
        global $DB;

        $namefields = implode(', ', \core_user\fields::get_name_fields());
        $author = $DB->get_record(
            'user',
            ['id' => $post->authorid],
            'id, ' . $namefields,
            IGNORE_MISSING
        );

        global $USER;

        $panourl = $post->get_panorama_url();
        $syscontext = \context_system::instance();
        $canmanage = has_capability('local/imageblog:editanypost', $syscontext);
        $isowner = ($post->authorid === (int)$USER->id);
        $canauthor = has_capability('local/imageblog:createpost', $syscontext);
        $canedit = $canmanage || ($isowner && $canauthor);
        $ispublished = ($post->status === post::STATUS_PUBLISHED);
        $canpostcomment = has_capability('local/imageblog:comment', $syscontext);
        $canmoderatecomments = $canedit || has_capability('local/imageblog:moderatecomments', $syscontext);

        $canreact    = has_capability('local/imageblog:react', $syscontext);
        $likecount   = reaction::count($post->id, reaction::LIKE);
        $myreactions = reaction::user_reactions_for_posts([$post->id], (int)$USER->id);
        $mine        = $myreactions[$post->id] ?? [];
        $liked       = !empty($mine[reaction::LIKE]);
        $saved       = !empty($mine[reaction::SAVE]);

        $context = [
            'id'            => $post->id,
            'title'         => format_string($post->title),
            'hastypelabel'  => $post->posttype !== post_type::BLOG,
            'typelabel'     => post_type::label($post->posttype),
            // Loose pictures placed one after another are grouped into side-by-side galleries for
            // display only (unless an administrator has turned grouping off); grids and rows the
            // import already built are left untouched.
            'body'          => gallery::maybe_group(format_text(
                file_rewrite_pluginfile_urls(
                    $post->body,
                    'pluginfile.php',
                    $syscontext->id,
                    'local_imageblog',
                    post::FILEAREA_BODY,
                    $post->id
                ),
                $post->bodyformat,
                ['context' => $syscontext]
            )),
            'authorname'    => $author ? fullname($author) : '',
            'datepublished' => $post->timepublished
                ? userdate($post->timepublished, get_string('strftimedate', 'langconfig'))
                : '',
            'haspanorama'   => !empty($panourl),
            'panoramaurl'   => $panourl ? $panourl->out(false) : '',
            'listingurl'    => (new moodle_url('/local/imageblog/index.php'))->out(false),
            'lazyimages'    => !empty($post->lazyimages),
            'isdraft'       => !$ispublished,
            'statuslabel'   => get_string('status_' . $post->status, 'local_imageblog'),
            'membersonly'   => (int)$post->membersonly === 1,
            'canunpublish'  => $canmanage && $ispublished,
            'unpublishurl'  => (new moodle_url(
                '/local/imageblog/view.php',
                ['id' => $post->id, 'action' => 'unpublish', 'sesskey' => sesskey()]
            ))->out(false),
            'canedit'       => $canedit,
            'editurl'       => (new moodle_url(
                '/local/imageblog/edit.php',
                ['id' => $post->id]
            ))->out(false),
            'iscase'        => post_type::is_diagnose($post->posttype),
            'casepanel'     => post_type::is_diagnose($post->posttype)
                ? $this->build_case_context($post, (int)$USER->id, $canmanage || ($isowner && $canauthor))
                : null,
            'iseval'        => post_type::is_evaluate($post->posttype),
            'evalpanel'     => post_type::is_evaluate($post->posttype)
                ? $this->build_eval_context($post, (int)$USER->id, $canmanage || ($isowner && $canauthor))
                : null,
            'comments'      => $this->build_comments_context($post, $canpostcomment, $canmoderatecomments),
            // Reader engagement: a like toggle (with its running total) and a save toggle, each a
            // small POST form to reaction_action.php that returns to this page.
            'canreact'      => $canreact,
            'likecount'     => $likecount,
            'haslikes'      => $likecount > 0,
            'liked'         => $liked,
            'saved'         => $saved,
            'sesskey'       => sesskey(),
            'reactionurl'   => (new moodle_url('/local/imageblog/reaction_action.php'))->out(false),
            'returnurl'     => (new moodle_url('/local/imageblog/view.php', ['id' => $post->id]))->out(false),
        ];

        return $this->render_from_template('local_imageblog/post', $context);
    }

    /**
     * Render the subscription digest email for one recipient.
     *
     * @param post[]    $posts
     * @param \stdClass $user      Recipient user record.
     * @param string    $frequency Subscription frequency.
     * @return array Numerically indexed: [0] html, [1] text, [2] subject,
     *   [3] array mapping cid => stored_file for inline image embedding.
     */
    public function render_digest_email(array $posts, \stdClass $user, string $frequency): array {
        global $SITE;

        $syscontext = \context_system::instance();
        $fs = get_file_storage();
        $inlineimages = [];

        $items = [];
        foreach ($posts as $p) {
            $imagecid = '';
            $files = $fs->get_area_files(
                $syscontext->id,
                'local_imageblog',
                post::FILEAREA_FEATURED,
                $p->id,
                'itemid, filepath, filename',
                false
            );
            $file = $files ? reset($files) : null;
            if ($file && !$file->is_directory()) {
                $imagecid = 'imageblog-featured-' . $p->id;
                $inlineimages[$imagecid] = $file;
            }

            $items[] = [
                'title'     => format_string($p->title),
                'summary'   => format_string($p->summary),
                // The digest labels every item (unlike the on-site cards, which
                // omit the default Blog Post badge to reduce clutter).
                'typelabel' => post_type::label($p->posttype),
                'hasimage'  => $imagecid !== '',
                'imagecid'  => $imagecid,
                'viewurl'   => (new moodle_url('/local/imageblog/view.php', ['id' => $p->id]))->out(false),
            ];
        }

        $sitename = format_string($SITE->fullname);
        $context = [
            'sitename'        => $sitename,
            'recipientname'   => fullname($user),
            'frequencylabel'  => get_string('frequency_' . $frequency, 'local_imageblog'),
            'items'           => $items,
            'count'           => count($items),
            'listingurl'      => (new moodle_url('/local/imageblog/index.php'))->out(false),
            'subscribeurl'    => (new moodle_url('/local/imageblog/subscribe.php'))->out(false),
            'readmorelabel'   => get_string('readmore', 'local_imageblog'),
        ];

        $html = $this->render_from_template('local_imageblog/digest_email', $context);

        $textlines = [];
        $textlines[] = get_string('digest_intro', 'local_imageblog', $sitename);
        $textlines[] = '';
        foreach ($items as $item) {
            $textlines[] = '* ' . $item['title'] . ' (' . $item['typelabel'] . ')';
            if ($item['summary'] !== '') {
                $textlines[] = '  ' . $item['summary'];
            }
            $textlines[] = '  ' . $item['viewurl'];
            $textlines[] = '';
        }
        $textlines[] = get_string('digest_footer', 'local_imageblog', $context['subscribeurl']);
        $text = implode("\n", $textlines);

        $subject = get_string('digest_subject', 'local_imageblog', (object)[
            'site'  => $sitename,
            'count' => count($items),
        ]);

        return [$html, $text, $subject, $inlineimages];
    }

    /**
     * Build the Mustache context for the case panel rendered under a post.
     *
     * @param post $post
     * @param int  $userid    Viewer id
     * @param bool $isauthor  True when viewer can manage the case
     * @return array
     */
    private function build_case_context(post $post, int $userid, bool $isauthor): array {
        $syscontext = \context_system::instance();
        $revealed = !empty($post->caserevealed);
        $usersub = case_post::get_user_diagnosis($post->id, $userid);
        $allquestions = case_post::get_questions($post->id);

        $diagnoses = [];
        if ($revealed || $isauthor) {
            foreach (case_post::get_diagnoses($post->id) as $d) {
                $diagnoses[] = [
                    'id'         => (int)$d->id,
                    'userid'     => (int)$d->userid,
                    'username'   => fullname($d),
                    'diagnosis'  => format_text($d->diagnosis, FORMAT_PLAIN, ['context' => $syscontext]),
                    'reasoning'  => $d->reasoning
                        ? format_text($d->reasoning, FORMAT_PLAIN, ['context' => $syscontext])
                        : '',
                    'hasreasoning' => !empty($d->reasoning),
                    'isbest'     => $post->casebestdiagnosisid && (int)$d->id === (int)$post->casebestdiagnosisid,
                    'markbesturl' => (new moodle_url('/local/imageblog/case_action.php', [
                        'postid'       => $post->id,
                        'diagnosisid'  => (int)$d->id,
                        'action'       => 'markbest',
                        'sesskey'      => sesskey(),
                    ]))->out(false),
                    'time'       => userdate((int)$d->timecreated, get_string('strftimedatetimeshort', 'langconfig')),
                ];
            }
        }

        $questions = [];
        foreach ($allquestions as $q) {
            $questions[] = [
                'id'        => (int)$q->id,
                'username'  => fullname($q),
                'question'  => format_text($q->question, FORMAT_PLAIN, ['context' => $syscontext]),
                'hasanswer' => !empty($q->answer),
                'answer'    => $q->answer
                    ? format_text($q->answer, FORMAT_PLAIN, ['context' => $syscontext])
                    : '',
                'asktime'   => userdate((int)$q->timeasked, get_string('strftimedatetimeshort', 'langconfig')),
                'answertime' => $q->timeanswered
                    ? userdate((int)$q->timeanswered, get_string('strftimedatetimeshort', 'langconfig'))
                    : '',
            ];
        }

        $totalhours = case_post::get_user_total_hours($post->id, $userid);

        return [
            'postid'           => $post->id,
            'revealed'         => $revealed,
            'isauthor'         => $isauthor,
            'cansubmit'        => !$revealed && has_capability('local/imageblog:submitdiagnosis', $syscontext)
                && !$isauthor,
            'canask'           => has_capability('local/imageblog:askcasequestion', $syscontext) && !$isauthor,
            'hasusersub'       => !empty($usersub),
            'userdiagnosis'    => $usersub ? format_text($usersub->diagnosis, FORMAT_PLAIN, ['context' => $syscontext]) : '',
            'userreasoning'    => $usersub && $usersub->reasoning
                ? format_text($usersub->reasoning, FORMAT_PLAIN, ['context' => $syscontext]) : '',
            'outcome'          => $revealed
                ? format_text(
                    file_rewrite_pluginfile_urls(
                        $post->caseoutcome,
                        'pluginfile.php',
                        $syscontext->id,
                        'local_imageblog',
                        post::FILEAREA_CASEOUTCOME,
                        $post->id
                    ),
                    $post->caseoutcomeformat,
                    ['context' => $syscontext]
                )
                : '',
            'difficulty'       => (int)$post->casedifficulty,
            'diagnoses'        => $diagnoses,
            'hasdiagnoses'     => !empty($diagnoses),
            'showdiagnoses'    => $revealed || $isauthor,
            'questions'        => $questions,
            'hasquestions'     => !empty($questions),
            'sesskey'          => sesskey(),
            'actionurl'        => (new moodle_url('/local/imageblog/case_action.php'))->out(false),
            'revealurl'        => (new moodle_url('/local/imageblog/case_action.php', [
                'postid'  => $post->id,
                'action'  => 'reveal',
                'sesskey' => sesskey(),
            ]))->out(false),
            'cpdtotal'         => $totalhours > 0 ? number_format($totalhours, 2) : '',
            'hascpd'           => $totalhours > 0,
        ];
    }

    /**
     * Build the Mustache context for the evaluate panel rendered under a post.
     *
     * @param post $post
     * @param int  $userid   Viewer id
     * @param bool $isauthor True when the viewer can manage the post
     * @return array
     */
    private function build_eval_context(post $post, int $userid, bool $isauthor): array {
        $syscontext = \context_system::instance();
        $revealed = !empty($post->caserevealed);
        $criteria = evaluation::get_criteria($post);
        $max = evaluation::maxscore($post);
        $refs = evaluation::get_reference($post->id);
        $usereval = evaluation::get_user_evaluation($post->id, $userid);
        $userscores = $usereval->scores ?? [];
        $agg = $revealed ? evaluation::aggregate($post->id) : ['count' => 0, 'means' => []];
        $scalelist = range(1, $max);

        $rows = [];
        foreach ($criteria as $c) {
            $cid = (int)$c->id;
            $refsel = $refs[$cid] ?? 0;
            $usersel = $userscores[$cid] ?? 0;
            $rows[] = [
                'id'            => $cid,
                'name'          => format_string($c->name),
                'description'   => $c->description
                    ? format_text($c->description, FORMAT_PLAIN, ['context' => $syscontext])
                    : '',
                'hasdescription' => !empty($c->description),
                'refoptions'    => array_map(fn($v) => ['value' => $v, 'selected' => $v === $refsel], $scalelist),
                'useroptions'   => array_map(fn($v) => ['value' => $v, 'selected' => $v === $usersel], $scalelist),
                'refscore'      => $refsel ?: '-',
                'userscore'     => $usersel ?: '-',
                'meanscore'     => array_key_exists($cid, $agg['means']) ? $agg['means'][$cid] : '-',
            ];
        }

        $score = $revealed ? evaluation::score_for($post, $userid) : null;
        $ispractice = $post->assessmentmode === post_type::MODE_PRACTICE;
        $totalhours = evaluation::get_user_total_hours($post->id, $userid);

        $showothers = $revealed && (bool)get_config('local_imageblog', 'evaluate_show_others');
        $others = [];
        if ($showothers) {
            foreach (evaluation::get_evaluations($post->id) as $e) {
                $escores = [];
                foreach ($criteria as $c) {
                    $cid = (int)$c->id;
                    $escores[] = [
                        'name'  => format_string($c->name),
                        'score' => array_key_exists($cid, $e->scores) ? $e->scores[$cid] : '-',
                    ];
                }
                $others[] = [
                    'username'   => fullname($e),
                    'hascomment' => trim((string)$e->commenttext) !== '',
                    'comment'    => format_text((string)$e->commenttext, FORMAT_PLAIN, ['context' => $syscontext]),
                    'scores'     => $escores,
                    'time'       => userdate((int)$e->timecreated, get_string('strftimedatetimeshort', 'langconfig')),
                ];
            }
        }

        return [
            'postid'            => $post->id,
            'revealed'          => $revealed,
            'isauthor'          => $isauthor,
            'maxscore'          => $max,
            'criteria'          => $rows,
            'hasrubric'         => !empty($rows),
            'norubric'          => empty($rows),
            'cansetreference'   => $isauthor && !$revealed && !empty($rows),
            'referencecomplete' => evaluation::has_full_reference($post),
            'cansubmit'         => !$revealed && !$isauthor && !empty($rows)
                && has_capability('local/imageblog:submitevaluation', $syscontext),
            'hasusereval'       => !empty($usereval),
            'usercomment'       => $usereval ? $usereval->commenttext : '',
            'showresults'       => $revealed,
            'hasuserscore'      => $score !== null,
            'scorepercent'      => $score !== null ? $score['percent'] : 0,
            'completenesspct'   => $score !== null ? (int)round($score['completeness'] * 100) : 0,
            'agreementpct'      => $score !== null ? (int)round($score['agreement'] * 100) : 0,
            'ispractice'        => $ispractice,
            'cpdtotal'          => $totalhours > 0 ? number_format($totalhours, 2) : '',
            'hascpd'            => $totalhours > 0,
            'aggregatecount'    => (int)$agg['count'],
            'showothers'        => $showothers,
            'others'            => $others,
            'hasothers'         => !empty($others),
            'sesskey'           => sesskey(),
            'actionurl'         => (new moodle_url('/local/imageblog/eval_action.php'))->out(false),
            'revealurl'         => (new moodle_url('/local/imageblog/eval_action.php', [
                'postid'  => $post->id,
                'action'  => 'reveal',
                'sesskey' => sesskey(),
            ]))->out(false),
        ];
    }

    /**
     * Build the Mustache context for the comments section rendered under a post: the threaded
     * comments, and the flags the template uses to show the post box, reply boxes and moderation
     * controls. Moderators also see hidden comments (flagged); everyone else sees only approved ones.
     *
     * @param post $post        The post.
     * @param bool $canpost     Whether the viewer may post comments (false = read-only).
     * @param bool $canmoderate Whether the viewer may hide/show comments.
     * @return array
     */
    private function build_comments_context(post $post, bool $canpost, bool $canmoderate): array {
        global $DB;
        $syscontext = \context_system::instance();
        $tree = comment::tree_for_post($post->id, !$canmoderate);

        // Gather the author ids across the whole tree, then resolve their names in one query.
        $userids = [];
        $gather = function (array $nodes) use (&$gather, &$userids): void {
            foreach ($nodes as $node) {
                if (!empty($node->userid)) {
                    $userids[(int)$node->userid] = true;
                }
                $gather($node->children);
            }
        };
        $gather($tree);
        $names = [];
        if ($userids) {
            $namefields = implode(', ', \core_user\fields::get_name_fields());
            [$insql, $inparams] = $DB->get_in_or_equal(array_keys($userids), SQL_PARAMS_NAMED);
            foreach ($DB->get_records_select('user', "id $insql", $inparams, '', 'id, ' . $namefields) as $u) {
                $names[(int)$u->id] = fullname($u);
            }
        }

        $items = $this->format_comment_nodes($tree, $names, $syscontext);
        return [
            'count'       => comment::count_for_post($post->id),
            'hascomments' => !empty($items),
            'items'       => $items,
            'canpost'     => $canpost,
            'isreadonly'  => !$canpost,
            'canmoderate' => $canmoderate,
            'postid'      => $post->id,
            'sesskey'     => sesskey(),
            'actionurl'   => (new moodle_url('/local/imageblog/comment_action.php'))->out(false),
        ];
    }

    /**
     * Map a tree of comment records to Mustache context, recursively. The shared flags (postid,
     * sesskey, actionurl, canpost, canmoderate) come from the enclosing comments context on the
     * render stack, so each node carries only its own data.
     *
     * @param \stdClass[] $nodes The comment nodes (each with a children array).
     * @param array       $names userid => display name.
     * @param \context    $ctx   The system context, for formatting.
     * @return array
     */
    private function format_comment_nodes(array $nodes, array $names, \context $ctx): array {
        $out = [];
        foreach ($nodes as $node) {
            if (!empty($node->userid) && isset($names[(int)$node->userid])) {
                $author = $names[(int)$node->userid];
            } else if ($node->authorname !== null && $node->authorname !== '') {
                $author = $node->authorname;
            } else {
                $author = get_string('comment_member', 'local_imageblog');
            }
            $out[] = [
                'id'          => (int)$node->id,
                'authorname'  => $author,
                'date'        => userdate((int)$node->timecreated, get_string('strftimedatetime', 'langconfig')),
                'content'     => format_text($node->content, FORMAT_PLAIN, ['context' => $ctx]),
                'ishidden'    => (int)$node->approved !== 1,
                'haschildren' => !empty($node->children),
                'children'    => $this->format_comment_nodes($node->children, $names, $ctx),
            ];
        }
        return $out;
    }

    /**
     * Pre-fetch tags, levels, authors, featured images, like totals, the
     * current user's reactions, and their read state (read times and
     * new-comment counts) for a page of posts in a fixed number of queries, so
     * build_card_context doesn't have to do per-post lookups.
     *
     * @param post[] $posts
     * @return array Keyed by 'tags', 'levels', 'authors', 'images',
     *               'likecounts', 'myreactions', 'reads' and 'newcomments'.
     */
    private function prefetch_card_data(array $posts): array {
        global $DB, $USER;
        $batch = [
            'tags'        => [],
            'levels'      => [],
            'authors'     => [],
            'images'      => [],
            'likecounts'  => [],
            'myreactions' => [],
            'reads'       => [],
            'newcomments' => [],
        ];
        if (!$posts) {
            return $batch;
        }

        $postids   = array_map(fn($p) => (int)$p->id, $posts);
        $authorids = array_values(array_unique(array_map(fn($p) => (int)$p->authorid, $posts)));

        // Like totals for the whole page in one grouped query, and the current user's own
        // reactions in another, so the cards never do per-post reaction lookups.
        $batch['likecounts']  = reaction::counts_for_posts($postids, reaction::LIKE);
        $batch['myreactions'] = reaction::user_reactions_for_posts($postids, (int)$USER->id);

        // Read tracking for the signed-in reader: when they last opened each post, and how many
        // comments have appeared since, both in one query each. Guests are not tracked.
        if (isloggedin() && !isguestuser()) {
            $batch['reads']       = readstate::read_times_for_posts($postids, (int)$USER->id);
            $batch['newcomments'] = readstate::new_comment_counts_for_posts($postids, (int)$USER->id);
        }

        [$pinsql, $pparams] = $DB->get_in_or_equal($postids, SQL_PARAMS_NAMED, 'pid');

        $tagrows = $DB->get_records_sql(
            "SELECT pt.id AS rowid, pt.postid, t.name
               FROM {local_imageblog_post_tags} pt
               JOIN {local_imageblog_tags} t ON t.id = pt.tagid
              WHERE pt.postid $pinsql
           ORDER BY t.name",
            $pparams
        );
        foreach ($tagrows as $r) {
            $batch['tags'][(int)$r->postid][] = $r->name;
        }

        $levelrows = $DB->get_records_sql(
            "SELECT pl.id AS rowid, pl.postid, l.name, l.colourkey, l.sortorder
               FROM {local_imageblog_post_levels} pl
               JOIN {local_imageblog_levels} l ON l.id = pl.levelid
              WHERE pl.postid $pinsql
           ORDER BY l.sortorder",
            $pparams
        );
        foreach ($levelrows as $r) {
            $batch['levels'][(int)$r->postid][] = ['name' => $r->name, 'colourkey' => $r->colourkey];
        }

        if ($authorids) {
            [$ainsql, $aparams] = $DB->get_in_or_equal($authorids, SQL_PARAMS_NAMED, 'uid');
            $batch['authors'] = $DB->get_records_select(
                'user',
                "id $ainsql",
                $aparams,
                '',
                'id, firstname, lastname, firstnamephonetic, lastnamephonetic, middlename, alternatename'
            );
        }

        // One file-storage query covers all featured images for the page.
        $syscontext = \context_system::instance();
        $fs = get_file_storage();
        $files = $fs->get_area_files(
            $syscontext->id,
            'local_imageblog',
            post::FILEAREA_FEATURED,
            false,
            'itemid, filepath, filename',
            false
        );
        $wanted = array_flip($postids);
        foreach ($files as $f) {
            $iid = (int)$f->get_itemid();
            if (!isset($wanted[$iid]) || isset($batch['images'][$iid])) {
                continue;
            }
            $batch['images'][$iid] = \moodle_url::make_pluginfile_url(
                $f->get_contextid(),
                $f->get_component(),
                $f->get_filearea(),
                $f->get_itemid(),
                $f->get_filepath(),
                $f->get_filename()
            );
        }

        return $batch;
    }

    /**
     * Build the Mustache context for a single card.
     *
     * @param post  $post
     * @param array $batch Pre-fetched data from prefetch_card_data().
     * @return array
     */
    private function build_card_context(post $post, array $batch = []): array {
        global $USER;

        $author = $batch['authors'][$post->authorid] ?? null;
        $imgurl = $batch['images'][$post->id] ?? null;
        $tags   = $batch['tags'][$post->id] ?? [];
        $levels = $batch['levels'][$post->id] ?? [];

        $syscontext = \context_system::instance();
        $isowner    = ($post->authorid === (int)$USER->id);
        $canedit    = has_capability('local/imageblog:editanypost', $syscontext)
            || ($isowner && has_capability('local/imageblog:createpost', $syscontext));

        $likecount = (int)($batch['likecounts'][$post->id] ?? 0);
        $mine      = $batch['myreactions'][$post->id] ?? [];
        $saved     = !empty($mine[reaction::SAVE]);

        // Unread indicators for the signed-in reader. A published post the reader has not opened
        // and that was published within the recent window earns a "new" badge; a post they have
        // read shows how many comments have appeared since. Guests see neither.
        $trackreads     = isloggedin() && !isguestuser();
        $readtime       = $batch['reads'][$post->id] ?? null;
        $recentlyposted = $post->timepublished
            && (time() - (int)$post->timepublished) <= (readstate::NEW_WINDOW_DAYS * DAYSECS);
        $isunread = $trackreads
            && $post->status === post::STATUS_PUBLISHED
            && $readtime === null
            && $recentlyposted;
        $newcommentcount = ($trackreads && $readtime !== null)
            ? (int)($batch['newcomments'][$post->id] ?? 0)
            : 0;

        return [
            'id'            => $post->id,
            'viewurl'       => (new moodle_url('/local/imageblog/view.php', ['id' => $post->id]))->out(false),
            'title'         => format_string($post->title),
            'summary'       => format_string($post->summary),
            'authorname'    => $author ? fullname($author) : '',
            'datepublished' => $post->timepublished
                ? userdate($post->timepublished, get_string('strftimedate', 'langconfig'))
                : '',
            // Label every type except the default Blog Post, so ordinary posts
            // aren't cluttered with a redundant badge.
            'hastypelabel'  => $post->posttype !== post_type::BLOG,
            'typelabel'     => post_type::label($post->posttype),
            'hasimage'      => !empty($imgurl),
            'imageurl'      => $imgurl ? $imgurl->out(false) : '',
            'tags'          => array_map(fn($name) => ['name' => format_string($name)], $tags),
            'levels'        => array_map(fn($l) => [
                'name'      => format_string($l['name']),
                'colourkey' => $l['colourkey'],
            ], $levels),
            'hastags'       => !empty($tags),
            'haslevels'     => !empty($levels),
            'isdraft'       => $post->status === post::STATUS_DRAFT,
            'isarchived'    => $post->status === post::STATUS_ARCHIVED,
            'membersonly'   => (int)$post->membersonly === 1,
            'statuslabel'   => $post->status !== post::STATUS_PUBLISHED
                ? get_string('status_' . $post->status, 'local_imageblog')
                : '',
            'canedit'       => $canedit,
            'editurl'       => $canedit
                ? (new moodle_url('/local/imageblog/edit.php', ['id' => $post->id]))->out(false)
                : '',
            // Engagement: the like total is shown on every card; the save toggle is a small POST
            // form (canreact, sesskey, reactionurl and returnurl come from the listing scope).
            'likecount'     => $likecount,
            'haslikes'      => $likecount > 0,
            'saved'         => $saved,
            // Unread tracking: a "new" badge for an unread recent post, and a count of comments
            // added since the reader last opened a post they have read.
            'isunread'       => $isunread,
            'hasnewcomments' => $newcommentcount > 0,
            'newcommentcount' => $newcommentcount,
        ];
    }

    /**
     * Build the filter-bar context, marking the currently-selected option
     * in each dropdown so the form can reflect state across requests.
     *
     * @param array $filters
     * @param array $taxonomy
     * @return array
     */
    private function build_filter_context(array $filters, array $taxonomy): array {
        $mark = function (array $items, int $current): array {
            return array_map(function ($item) use ($current) {
                return [
                    'id'       => $item['id'],
                    'name'     => $item['name'],
                    'selected' => ((int)$item['id'] === $current),
                ];
            }, $items);
        };

        // Post type and assessment mode replaced the old category/subcategory
        // filters. Both are string-slug selects rather than numeric ids.
        $currenttype = (string)($filters['posttype'] ?? '');
        $posttypes = [];
        foreach (post_type::menu() as $slug => $label) {
            $posttypes[] = [
                'value'    => $slug,
                'label'    => $label,
                'selected' => $slug === $currenttype,
            ];
        }

        $currentmode = (string)($filters['assessmentmode'] ?? '');
        $assessmentmodes = [];
        foreach (post_type::interactive_mode_menu() as $slug => $label) {
            $assessmentmodes[] = [
                'value'    => $slug,
                'label'    => $label,
                'selected' => $slug === $currentmode,
            ];
        }

        $currentcategory = (int)($filters['categoryid'] ?? 0);
        $categories = array_map(function ($c) use ($currentcategory) {
            return [
                'id'       => (int)$c['id'],
                'name'     => $c['name'],
                'ischild'  => !empty($c['ischild']),
                'selected' => ((int)$c['id'] === $currentcategory),
            ];
        }, $taxonomy['categories'] ?? []);

        $currentstatus = (string)($filters['status'] ?? '');
        $statusoptions = [];
        if (!empty($filters['canseestatuses'])) {
            $choices = [
                ''          => 'status_published',
                'mine'      => 'status_mine',
                'draft'     => 'status_draft',
                'archived'  => 'status_archived',
            ];
            foreach ($choices as $value => $stringkey) {
                $statusoptions[] = [
                    'value'    => $value,
                    'label'    => get_string($stringkey, 'local_imageblog'),
                    'selected' => $value === $currentstatus,
                ];
            }
        }

        // Publish-date sort facet, offered to every reader. Defaults to newest first; the chosen
        // direction persists across submits and pagination.
        $currentorder = ((string)($filters['order'] ?? 'desc') === 'asc') ? 'asc' : 'desc';
        $sortoptions = [
            [
                'value'    => 'desc',
                'label'    => get_string('sortnewest', 'local_imageblog'),
                'selected' => $currentorder === 'desc',
            ],
            [
                'value'    => 'asc',
                'label'    => get_string('sortoldest', 'local_imageblog'),
                'selected' => $currentorder === 'asc',
            ],
        ];

        // The Template facet lists the iMIS source templates found on posts. It is offered only to
        // the authors/managers who may widen the status scope (canseestatuses), and only once at
        // least one imported post carries a template, so a site that never imported never sees it.
        $currenttemplate = (string)($filters['sourcetemplate'] ?? '');
        $sourcetemplates = [];
        foreach (($taxonomy['sourcetemplates'] ?? []) as $name) {
            $sourcetemplates[] = [
                'value'    => $name,
                'label'    => $name,
                'selected' => $name === $currenttemplate,
            ];
        }
        $showtemplate = !empty($filters['canseestatuses']) && !empty($sourcetemplates);

        // The "Saved posts only" checkbox is offered to any logged-in, non-guest user who may react
        // (and therefore may have saved posts); its checked state persists across submits.
        $showsaved = isloggedin() && !isguestuser()
            && has_capability('local/imageblog:react', \context_system::instance());

        // The "Unread only" checkbox is offered to any logged-in, non-guest reader, since read
        // tracking applies to them; its checked state persists across submits.
        $showunread = isloggedin() && !isguestuser();

        return [
            'authors'         => $mark($taxonomy['authors'] ?? [], (int)($filters['authorid'] ?? 0)),
            'posttypes'       => $posttypes,
            'assessmentmodes' => $assessmentmodes,
            'tags'            => $mark($taxonomy['tags'] ?? [], (int)($filters['tagid'] ?? 0)),
            'levels'          => $mark($taxonomy['levels'] ?? [], (int)($filters['levelid'] ?? 0)),
            'haslevels'       => !empty($taxonomy['levels'] ?? []),
            'categories'      => $categories,
            'hascategories'   => !empty($categories),
            'keyword'         => $filters['keyword'] ?? '',
            'datefrom'        => $filters['datefromraw'] ?? '',
            'dateto'          => $filters['datetoraw'] ?? '',
            'showstatus'      => !empty($filters['canseestatuses']),
            'statusoptions'   => $statusoptions,
            'showtemplate'    => $showtemplate,
            'sourcetemplates' => $sourcetemplates,
            'sortoptions'     => $sortoptions,
            'showsaved'       => $showsaved,
            'savedonly'       => !empty($filters['savedonly']),
            'showunread'      => $showunread,
            'unreadonly'      => !empty($filters['unreadonly']),
            'formaction'      => (new moodle_url('/local/imageblog/index.php'))->out(false),
        ];
    }

    /**
     * Build pagination context, preserving current filters in URLs.
     *
     * @param int   $total
     * @param int   $page
     * @param int   $perpage
     * @param array $filters
     * @return array
     */
    private function build_pagination(int $total, int $page, int $perpage, array $filters): array {
        $totalpages = (int)ceil($total / max(1, $perpage));
        if ($totalpages <= 1) {
            return ['show' => false];
        }

        // Map our internal filter shape back to the URL param shape: drop
        // page + datetimes + internal flags, swap raw date strings back in.
        // savedby/unreadby are derived server-side from the savedonly/unreadonly
        // checkbox params (which are carried), so they stay out of the URL.
        $base = $filters;
        unset(
            $base['page'],
            $base['datefrom'],
            $base['dateto'],
            $base['statuses'],
            $base['mineonly'],
            $base['viewerid'],
            $base['canseestatuses'],
            $base['canviewmembers'],
            $base['savedby'],
            $base['unreadby']
        );
        if (!empty($base['datefromraw'])) {
            $base['datefrom'] = $base['datefromraw'];
        }
        if (!empty($base['datetoraw'])) {
            $base['dateto'] = $base['datetoraw'];
        }
        unset($base['datefromraw'], $base['datetoraw']);
        if (empty($base['status'])) {
            unset($base['status']);
        }
        // The default sort needs no URL param; only a non-default 'asc' is carried.
        if (($base['order'] ?? 'desc') !== 'asc') {
            unset($base['order']);
        }

        $url = function (int $p) use ($base): string {
            return (new moodle_url('/local/imageblog/index.php', $base + ['page' => $p]))->out(false);
        };

        $pages = [];
        for ($i = 0; $i < $totalpages; $i++) {
            $pages[] = [
                'num'    => $i + 1,
                'active' => ($i === $page),
                'url'    => $url($i),
            ];
        }

        return [
            'show'    => true,
            'pages'   => $pages,
            'hasprev' => $page > 0,
            'hasnext' => $page < $totalpages - 1,
            'prevurl' => $url(max(0, $page - 1)),
            'nexturl' => $url(min($totalpages - 1, $page + 1)),
        ];
    }

    /**
     * Render the taxonomy admin index for the given type.
     *
     * @param string $type One of \local_imageblog\taxonomy::TYPE_*
     * @param \stdClass[] $items
     * @return string
     */
    public function render_taxonomy_index(string $type, array $items): string {
        $rows = [];
        foreach ($items as $item) {
            $row = [
                'id'   => (int)$item->id,
                'name' => format_string($item->name),
            ];
            if (property_exists($item, 'sortorder')) {
                $row['sortorder'] = (int)$item->sortorder;
            }
            if (property_exists($item, 'slug')) {
                $row['slug'] = $item->slug;
            }
            if (property_exists($item, 'colourkey')) {
                $row['colourkey'] = $item->colourkey;
            }
            $row['editurl'] = (new moodle_url(
                '/local/imageblog/manage.php',
                ['type' => $type, 'action' => 'edit', 'id' => (int)$item->id]
            ))->out(false);
            $row['deleteurl'] = (new moodle_url(
                '/local/imageblog/manage.php',
                ['type' => $type, 'action' => 'delete', 'id' => (int)$item->id, 'sesskey' => sesskey()]
            ))->out(false);
            $rows[] = $row;
        }

        $context = [
            'type'      => $type,
            'rows'      => $rows,
            'hasrows'   => !empty($rows),
            'addurl'    => (new moodle_url(
                '/local/imageblog/manage.php',
                ['type' => $type, 'action' => 'add']
            ))->out(false),
            'showslug'  => $type === \local_imageblog\taxonomy::TYPE_TAG,
            'showcolour' => $type === \local_imageblog\taxonomy::TYPE_LEVEL,
            'showorder'  => $type === \local_imageblog\taxonomy::TYPE_LEVEL,
            'tabs'      => $this->build_taxonomy_tabs($type),
        ];

        return $this->render_from_template('local_imageblog/taxonomy_index', $context);
    }

    /**
     * Build the tab strip for the taxonomy admin pages.
     *
     * @param string $current
     * @return array[]
     */
    private function build_taxonomy_tabs(string $current): array {
        $types = [
            \local_imageblog\taxonomy::TYPE_TAG,
            \local_imageblog\taxonomy::TYPE_LEVEL,
        ];
        $tabs = [];
        foreach ($types as $type) {
            $tabs[] = [
                'label'  => get_string('manage_' . $type, 'local_imageblog'),
                'url'    => (new moodle_url('/local/imageblog/manage.php', ['type' => $type]))->out(false),
                'active' => $type === $current,
            ];
        }
        return $tabs;
    }

    /**
     * Render the rubric-template admin index.
     *
     * @param \stdClass[] $templates
     * @return string
     */
    public function render_rubric_index(array $templates): string {
        global $DB;
        $rows = [];
        foreach ($templates as $t) {
            $rows[] = [
                'name'        => format_string($t->name),
                'maxscore'    => (int)$t->maxscore,
                'critcount'   => (int)$DB->count_records('local_imageblog_rubric_crit', ['rubricid' => $t->id]),
                'criteriaurl' => (new moodle_url(
                    '/local/imageblog/rubrics.php',
                    ['action' => 'criteria', 'rubricid' => (int)$t->id]
                ))->out(false),
                'editurl'     => (new moodle_url(
                    '/local/imageblog/rubrics.php',
                    ['action' => 'edit', 'id' => (int)$t->id]
                ))->out(false),
                'deleteurl'   => (new moodle_url(
                    '/local/imageblog/rubrics.php',
                    ['action' => 'delete', 'id' => (int)$t->id, 'sesskey' => sesskey()]
                ))->out(false),
            ];
        }
        return $this->render_from_template('local_imageblog/rubric_index', [
            'rows'    => $rows,
            'hasrows' => !empty($rows),
            'addurl'  => (new moodle_url('/local/imageblog/rubrics.php', ['action' => 'add']))->out(false),
        ]);
    }

    /**
     * Render the criteria list for one rubric template.
     *
     * @param \stdClass   $template
     * @param \stdClass[] $criteria
     * @return string
     */
    public function render_rubric_criteria(\stdClass $template, array $criteria): string {
        $syscontext = \context_system::instance();
        $rows = [];
        foreach ($criteria as $c) {
            $rows[] = [
                'name'        => format_string($c->name),
                'description' => $c->description
                    ? format_text($c->description, FORMAT_PLAIN, ['context' => $syscontext])
                    : '',
                'sortorder'   => (int)$c->sortorder,
                'editurl'     => (new moodle_url('/local/imageblog/rubrics.php', [
                    'action' => 'editcrit', 'id' => (int)$c->id, 'rubricid' => (int)$template->id,
                ]))->out(false),
                'deleteurl'   => (new moodle_url('/local/imageblog/rubrics.php', [
                    'action' => 'deletecrit', 'id' => (int)$c->id,
                    'rubricid' => (int)$template->id, 'sesskey' => sesskey(),
                ]))->out(false),
            ];
        }
        return $this->render_from_template('local_imageblog/rubric_criteria', [
            'name'    => format_string($template->name),
            'rows'    => $rows,
            'hasrows' => !empty($rows),
            'addurl'  => (new moodle_url('/local/imageblog/rubrics.php', [
                'action' => 'addcrit', 'rubricid' => (int)$template->id,
            ]))->out(false),
            'backurl' => (new moodle_url('/local/imageblog/rubrics.php'))->out(false),
        ]);
    }
}
