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
 * Import iMIS Smart Blogs posts into Image blog.
 *
 * @package    local_imageblog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_imageblog\imis;

use local_imageblog\category;
use local_imageblog\comment;
use local_imageblog\post;
use local_imageblog\post_type;
use local_imageblog\taxonomy;

/**
 * Reads the iMIS Smart Blogs posts through {@see client} and writes each one to the Image blog
 * posts table. Idempotent: every imported post carries its iMIS BlogKey and a content fingerprint,
 * so a re-run skips unchanged posts and updates changed ones. A post that carries a Conclusion
 * (a solution with a reveal time) is imported as a Case Study; the rest as ordinary Blog Posts.
 * Imported posts are flagged members-only. The post's pictures are copied from the iMIS site into
 * Image blog's own file storage ({@see media}), and its iMIS Category and Subcategory are brought in
 * as a two-level taxonomy ({@see category}) and linked to the post. Its reader comments are imported
 * too ({@see comment}), threaded and idempotent; CPD is handled by a later increment. Because iMIS
 * does not bump a post's UpdatedOn when only a comment changes, comments are re-synced for every
 * published post each run (unless disabled), independently of the post's own fast-skip.
 */
class importer {
    /** @var string The source-system marker stored on imported posts. */
    const SOURCE = 'imis';

    /** @var string[] The list-row fields read for each post. */
    const LIST_FIELDS = [
        'BlogKey', 'ID', 'Title', 'Summary', 'Tags',
        'CategoryKey', 'SubcategoryKey', 'ThumbnailUrl', 'PublishedOn', 'UpdatedOn', 'Status',
    ];

    /** @var client The iMIS read client. */
    private client $client;

    /** @var block_converter The block-to-HTML converter. */
    private block_converter $converter;

    /** @var media The picture localiser. */
    private media $media;

    /** @var \local_membershipbridge\user_lookup iMIS ID to Moodle user. */
    private \local_membershipbridge\user_lookup $lookup;

    /** @var array[] Template name => its distinguishing block ids. */
    private array $templates = [];

    /** @var array[] Local category ids keyed by iMIS source key: ['cat' => [key => id], 'sub' => [key => id]]. */
    private array $categories = ['cat' => [], 'sub' => []];

    /** @var bool Whether both category feeds loaded fully this run, so posts may be (re)linked. */
    private bool $categoriesready = false;

    /** @var int The user posts are attributed to when the iMIS author has no Moodle account. */
    private int $fallbackauthorid;

    /** @var bool Whether to report only, writing nothing. */
    private bool $dryrun;

    /** @var int|null Stop after this many published posts (null = all). */
    private ?int $limit;

    /** @var bool Whether to copy iMIS pictures into Image blog's file storage. */
    private bool $localiseimages;

    /** @var bool Whether to import each post's iMIS comments. */
    private bool $synccomments;

    /**
     * Prepare an importer: open the iMIS client, converter, user lookup and picture localiser.
     *
     * @param int|null $fallbackauthorid User id for posts whose iMIS author has no Moodle account
     *                                   (defaults to the admin account).
     * @param bool     $dryrun           Report only; write nothing.
     * @param int|null $limit            Stop after this many published posts.
     * @param bool     $localiseimages   Copy iMIS pictures into local file storage (default true).
     * @param bool     $synccomments     Import each post's iMIS comments (default true).
     * @throws \moodle_exception When the iMIS bridge is unavailable.
     */
    public function __construct(
        ?int $fallbackauthorid = null,
        bool $dryrun = false,
        ?int $limit = null,
        bool $localiseimages = true,
        bool $synccomments = true
    ) {
        $this->client = new client();
        $this->converter = new block_converter($this->client->base_url());
        $this->media = new media($this->client->base_url());
        $this->lookup = new \local_membershipbridge\user_lookup();
        $this->dryrun = $dryrun;
        $this->limit = $limit;
        $this->localiseimages = $localiseimages;
        $this->synccomments = $synccomments;
        $this->fallbackauthorid = $fallbackauthorid ?? self::default_author_id();
    }

    /**
     * The default fallback author: the admin account (id 2 if it cannot be found).
     *
     * @return int
     */
    public static function default_author_id(): int {
        global $DB;
        $id = $DB->get_field('user', 'id', ['username' => 'admin', 'deleted' => 0], IGNORE_MULTIPLE);
        return $id ? (int)$id : 2;
    }

    /**
     * Run the import.
     *
     * @param callable|null $log Optional sink for progress lines (string): e.g. cli_writeln.
     * @return array Report: read, created, updated, skipped, failed (ints) and notes (string[]).
     */
    public function run(?callable $log = null): array {
        $log ??= static function (string $message): void {
        };
        $report = ['read' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0, 'notes' => []];
        $this->templates = $this->load_templates();
        // Upsert the category tree once up front, so each post can be linked by its source keys.
        // In dry-run we write nothing. categoriesready stays false unless both feeds load fully, so a
        // transient feed failure never rebuilds a post's links from an empty or partial tree.
        $this->categories = ['cat' => [], 'sub' => []];
        $this->categoriesready = $this->dryrun ? false : $this->load_categories();
        $count = 0;
        foreach ($this->client->fetch_posts() as $row) {
            if ($this->limit !== null && $count >= $this->limit) {
                break;
            }
            $meta = self::list_entry(self::row_assoc($row, self::LIST_FIELDS));
            if ($meta === null) {
                continue; // A draft, or a row without a usable blog key.
            }
            $report['read']++;
            $count++;
            try {
                $result = $this->one($meta, $log);
            } catch (\Throwable $e) {
                $report['failed']++;
                $note = sprintf('%s: %s', $meta['title'], $e->getMessage());
                $report['notes'][] = $note;
                $log('! ' . $note);
                continue;
            }
            $report[$result]++;
            // Sync the post's comments after it is imported. This runs for skipped posts too, since
            // a comment can change in iMIS without bumping the post's UpdatedOn; in dry-run it is
            // left out along with every other write.
            if ($this->synccomments && !$this->dryrun) {
                $this->sync_comments($meta, $log);
            }
        }
        return $report;
    }

    /**
     * Import one post. Returns the outcome key (created|updated|skipped).
     *
     * @param array    $meta From {@see list_entry()}.
     * @param callable $log  Progress sink.
     * @return string created, updated or skipped.
     */
    private function one(array $meta, callable $log): string {
        global $DB;
        $existing = $DB->get_record(
            'local_imageblog_posts',
            ['sourcesystem' => self::SOURCE, 'sourcekey' => $meta['key']],
            '*',
            IGNORE_MULTIPLE
        );
        // Pictures still to copy: an existing post whose iMIS pictures have not been localised
        // (imported before picture copying existed, imported with --no-images, or a download that
        // failed) must be reprocessed when we are localising, even if its content is unchanged.
        $needsimages = $existing && $this->localiseimages && (int)$existing->sourceimages !== 1;
        // Category links still to apply: an existing post whose links are not yet in sync (imported
        // before this taxonomy existed, or written during a run whose category feed was unavailable)
        // must be reprocessed when the feed is loaded, even if its content is unchanged. The content
        // fingerprint already covers the category keys, so without this flag such a post would be
        // fast-skipped and never linked.
        $needscats = $existing && $this->categoriesready && (int)$existing->sourcecats !== 1;
        $needswork = $needsimages || $needscats;
        // Fast skip: the post is unchanged in iMIS since its last import (same UpdatedOn), we
        // already hold a fingerprint for it, and its pictures and category links are already in sync.
        if (
            $existing && !$needswork && $meta['updated'] !== '' && (string)$existing->sourcehash !== ''
            && (string)$existing->sourceupdated === $meta['updated']
        ) {
            return 'skipped';
        }
        $detail = $this->client->fetch_post($meta['key']);
        $data = $detail ? self::post_data(self::row_assoc($detail, ['BlogPostData', 'BlogPostPreviewData'])) : [];
        $parts = $this->converter->convert($data);
        if ($parts['body'] === '' && $parts['intro'] === '') {
            $log('- ' . $meta['title'] . ': no readable content, skipped.');
            return 'skipped';
        }
        $feature = $parts['header'] !== '' ? $parts['header'] : $meta['thumbnail'];
        $template = block_converter::template_for($parts['ids'], $parts['legacy'], $this->templates);
        $hash = self::source_hash($meta, $parts, $feature, $template);
        if ($existing && !$needswork && (string)$existing->sourcehash === $hash) {
            // Unchanged content, pictures local and category links in sync: refresh the update
            // marker so later runs can fast-skip it.
            if (!$this->dryrun && $meta['updated'] !== '' && (string)$existing->sourceupdated !== $meta['updated']) {
                $DB->set_field('local_imageblog_posts', 'sourceupdated', $meta['updated'], ['id' => $existing->id]);
            }
            return 'skipped';
        }
        if ($this->dryrun) {
            $log('~ would ' . ($existing ? 'update' : 'create') . ' "' . $meta['title'] . '"');
            return $existing ? 'updated' : 'created';
        }
        $authorid = $this->resolve_author($meta['author']);
        $now = time();
        $record = self::build_record($meta, $parts, $authorid, $template, $hash, $now);
        // Category links are synced only when the feed loaded fully this run; otherwise leave the
        // post pending (flag 0) and do not touch its existing links below, so a transient feed
        // failure never discards valid assignments.
        $record->sourcecats = $this->categoriesready ? 1 : 0;
        $tagids = $this->resolve_tags($meta['tags']);
        $transaction = $DB->start_delegated_transaction();
        try {
            if ($existing) {
                $record->id = (int)$existing->id;
                $record->timecreated = (int)$existing->timecreated;
                $DB->update_record('local_imageblog_posts', $record);
                $postid = (int)$existing->id;
            } else {
                $postid = (int)$DB->insert_record('local_imageblog_posts', $record);
            }
            post::set_taxonomy($postid, $tagids, []);
            if ($this->categoriesready) {
                category::set_for_post($postid, $this->post_category_ids($meta));
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
            throw $e;
        }
        // Copy pictures after the post is committed: downloads and file writes stay out of the
        // transaction, and a picture failure never undoes an otherwise-good import. The flag is
        // set only when every picture copied, so a run that left some remote retries them next time.
        if ($this->localiseimages) {
            $done = $this->localise($postid, $record, $this->converter->address($feature), $log, $meta['title']);
            $DB->set_field('local_imageblog_posts', 'sourceimages', $done ? 1 : 0, ['id' => $postid]);
        }
        return $existing ? 'updated' : 'created';
    }

    /**
     * Copy an imported post's iMIS pictures into Image blog's file storage and point the stored
     * HTML at the copies. Idempotent: the post's picture areas are cleared first, so a re-import
     * rebuilds them. A picture that cannot be copied is left pointing at iMIS and noted; it never
     * fails the post.
     *
     * @param int       $postid  The imported post id.
     * @param \stdClass $record  The record just written (its body and caseoutcome HTML).
     * @param string    $feature The resolved featured-picture address.
     * @param callable  $log     Progress sink.
     * @param string    $title   The post title, for notes.
     * @return bool Whether every picture was copied (so the post's pictures are fully local).
     */
    private function localise(int $postid, \stdClass $record, string $feature, callable $log, string $title): bool {
        global $DB;
        try {
            $this->media->reset();
            $this->media->clear(post::FILEAREA_BODY, $postid);
            $this->media->clear(post::FILEAREA_CASEOUTCOME, $postid);
            $this->media->clear(post::FILEAREA_FEATURED, $postid);
            $body = $this->media->localise_html($record->body, post::FILEAREA_BODY, $postid);
            $outcome = $this->media->localise_html($record->caseoutcome, post::FILEAREA_CASEOUTCOME, $postid);
            $update = (object)['id' => $postid];
            $changed = false;
            if ($body !== $record->body) {
                $update->body = $body;
                $changed = true;
            }
            if ($outcome !== $record->caseoutcome) {
                $update->caseoutcome = $outcome;
                $changed = true;
            }
            if ($changed) {
                $DB->update_record('local_imageblog_posts', $update);
            }
            $this->media->localise_feature($feature, $postid);
            if ($this->media->failed() > 0) {
                $log(sprintf('  %s: %d picture(s) left on the iMIS site.', $title, $this->media->failed()));
            }
            return $this->media->failed() === 0;
        } catch (\Throwable $e) {
            $log(sprintf('  %s: pictures could not be copied (%s).', $title, $e->getMessage()));
            return false;
        }
    }

    /**
     * A published post's details (not its content) from its list row, or null for a draft or a
     * row without a usable blog key.
     *
     * @param array $row The list row as name => value.
     * @return array|null
     */
    public static function list_entry(array $row): ?array {
        $key = strtolower((string)($row['BlogKey'] ?? ''));
        if (!self::is_key($key) || (string)($row['Status'] ?? '') !== 'Published') {
            return null;
        }
        return [
            'key'         => $key,
            'author'      => (string)($row['ID'] ?? ''),
            'title'       => trim((string)($row['Title'] ?? '')),
            'summary'     => trim((string)($row['Summary'] ?? '')),
            'tags'        => (string)($row['Tags'] ?? ''),
            'category'    => (string)($row['CategoryKey'] ?? ''),
            'subcategory' => (string)($row['SubcategoryKey'] ?? ''),
            'thumbnail'   => (string)($row['ThumbnailUrl'] ?? ''),
            'published'   => (string)($row['PublishedOn'] ?? ''),
            'updated'     => (string)($row['UpdatedOn'] ?? ''),
        ];
    }

    /**
     * Whether a string is a blog key: letters, digits, hyphens and underscores, up to 64.
     *
     * @param string $key The candidate key (already lowercased).
     * @return bool
     */
    public static function is_key(string $key): bool {
        return preg_match('/^[a-z0-9_-]{1,64}$/', $key) === 1;
    }

    /**
     * The post type and assessment mode for a converted post: a Conclusion (solution) makes it a
     * Case Study in Practice mode (no CPD is recorded on import); otherwise an ordinary Blog Post.
     *
     * @param array $parts From {@see block_converter::convert()}.
     * @return array [post type slug, assessment mode slug].
     */
    public static function decide_posttype(array $parts): array {
        if (trim((string)($parts['solution'] ?? '')) !== '') {
            return [post_type::CASESTUDY, post_type::MODE_PRACTICE];
        }
        return [post_type::BLOG, post_type::MODE_NONE];
    }

    /**
     * The database record for a post (without id), ready to insert or update.
     *
     * @param array  $meta     From {@see list_entry()}.
     * @param array  $parts    From {@see block_converter::convert()}.
     * @param int    $authorid The resolved Moodle author id.
     * @param string $template The source template label.
     * @param string $hash     The content fingerprint.
     * @param int    $now      The current time.
     * @return \stdClass
     */
    public static function build_record(
        array $meta,
        array $parts,
        int $authorid,
        string $template,
        string $hash,
        int $now
    ): \stdClass {
        [$posttype, $mode] = self::decide_posttype($parts);
        $published = self::parse_time($meta['published']) ?? $now;
        $reveal = (int)($parts['reveal'] ?? 0);
        $revealed = ($reveal > 0 && $reveal <= $now);
        $title = trim((string)clean_param($meta['title'], PARAM_TEXT));
        return (object)[
            'authorid'          => $authorid,
            'title'             => $title !== '' ? $title : get_string('imis_untitled', 'local_imageblog'),
            'summary'           => $meta['summary'],
            'body'              => $parts['body'],
            'bodyformat'        => FORMAT_HTML,
            'status'            => post::STATUS_PUBLISHED,
            'timescheduled'     => null,
            'timepublished'     => $published,
            'timecreated'       => $now,
            'timemodified'      => $now,
            'lazyimages'        => 1,
            'forumpostid'       => null,
            'featuredimage'     => null,
            'posttype'          => $posttype,
            'assessmentmode'    => $mode,
            'caseoutcome'       => $parts['solution'],
            'caseoutcomeformat' => FORMAT_HTML,
            'caserevealed'      => $revealed ? 1 : 0,
            'caserevealedtime'  => $revealed ? $reveal : null,
            'caserevealat'      => $reveal > 0 ? $reveal : null,
            'casebestdiagnosisid' => null,
            'casedifficulty'    => 1,
            'rubricid'          => null,
            'membersonly'       => 1,
            'sourcesystem'      => self::SOURCE,
            'sourcekey'         => $meta['key'],
            'sourcehash'        => $hash,
            'sourceupdated'     => $meta['updated'],
            'sourcetemplate'    => $template,
            'sourceimages'      => 0,
            'sourcecats'        => 0,
        ];
    }

    /**
     * A content fingerprint for change detection on re-import.
     *
     * @param array  $meta     From {@see list_entry()}.
     * @param array  $parts    From {@see block_converter::convert()}.
     * @param string $feature  The resolved header/thumbnail address.
     * @param string $template The source template label.
     * @return string A 32-character hash.
     */
    public static function source_hash(array $meta, array $parts, string $feature, string $template): string {
        return md5((string)json_encode([
            $meta['title'], $meta['summary'], $meta['tags'], $meta['category'], $meta['subcategory'],
            $parts['body'], $parts['intro'], $parts['solution'], $parts['reveal'], $feature, $template,
        ]));
    }

    /**
     * The decoded Smart Blogs post document (its block "content"), from the preferred of the two
     * stored blobs; an empty array when neither can be read.
     *
     * @param array $row The detail row with BlogPostData / BlogPostPreviewData.
     * @return array
     */
    public static function post_data(array $row): array {
        $found = [];
        foreach (['BlogPostData', 'BlogPostPreviewData'] as $field) {
            $json = json_decode(self::decode_blob((string)($row[$field] ?? '')), true);
            if (!is_array($json)) {
                continue;
            }
            if (!empty($json['content'])) {
                return $json;
            }
            $found = $found ?: $json;
        }
        return $found;
    }

    /**
     * Decode an iMIS blob to UTF-8 text: base64, then gzip/deflate if compressed, then any UTF-16
     * or UTF-8 byte-order mark. Returns '' when the bytes are not valid text.
     *
     * @param string $value The base64 blob as iMIS sent it.
     * @return string
     */
    public static function decode_blob(string $value): string {
        if ($value === '') {
            return '';
        }
        $bytes = base64_decode($value, true);
        if ($bytes === false) {
            return '';
        }
        if (strncmp($bytes, "\x1f\x8b", 2) === 0 && function_exists('gzdecode')) {
            $unzipped = @gzdecode($bytes); // A non-gzip body is left as-is.
            if ($unzipped !== false) {
                $bytes = $unzipped;
            }
        } else if (!self::is_utf8($bytes) && function_exists('gzinflate')) {
            $inflated = @gzinflate($bytes); // Not raw-deflate is left as-is.
            if ($inflated !== false) {
                $bytes = $inflated;
            }
        }
        if (strncmp($bytes, "\xff\xfe", 2) === 0) {
            $bytes = self::from_utf16(substr($bytes, 2), 'utf-16le');
        } else if (strncmp($bytes, "\xfe\xff", 2) === 0) {
            $bytes = self::from_utf16(substr($bytes, 2), 'utf-16be');
        } else if (strncmp($bytes, "\xef\xbb\xbf", 3) === 0) {
            $bytes = substr($bytes, 3);
        }
        return self::is_utf8($bytes) ? $bytes : '';
    }

    /**
     * Whether a byte string is valid UTF-8.
     *
     * @param string $string The bytes.
     * @return bool
     */
    private static function is_utf8(string $string): bool {
        return $string === '' || mb_check_encoding($string, 'UTF-8');
    }

    /**
     * Convert UTF-16 bytes to UTF-8 ('' if they cannot be converted).
     *
     * @param string $bytes The UTF-16 bytes (byte-order mark already removed).
     * @param string $encoding utf-16le or utf-16be.
     * @return string
     */
    private static function from_utf16(string $bytes, string $encoding): string {
        $converted = \core_text::convert($bytes, $encoding, 'utf-8');
        return is_string($converted) ? $converted : '';
    }

    /**
     * A timestamp from an iMIS date string (a Unix timestamp passes through; a zone-name suffix in
     * brackets is stripped; a bare date is read in the server's time zone). Null when unparseable.
     *
     * @param string $value The date string.
     * @return int|null
     */
    private static function parse_time(string $value): ?int {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (ctype_digit($value)) {
            return (int)$value;
        }
        $value = (string)preg_replace('/\[[^\]]*\]$/', '', $value);
        try {
            return (new \DateTimeImmutable($value, \core_date::get_server_timezone_object()))->getTimestamp();
        } catch (\Throwable $e) {
            $timestamp = strtotime($value);
            return $timestamp !== false ? $timestamp : null;
        }
    }

    /**
     * The Moodle author id for an iMIS member id, falling back to the configured fallback author.
     *
     * @param string $imisid The iMIS member id.
     * @return int
     */
    private function resolve_author(string $imisid): int {
        $user = $this->lookup->find($imisid);
        return $user ? (int)$user->id : $this->fallbackauthorid;
    }

    /**
     * Tag ids for a Smart Blogs Tags string (comma or pipe separated), creating tags as needed.
     *
     * @param string $tags The Tags value.
     * @return int[]
     */
    private function resolve_tags(string $tags): array {
        $ids = [];
        foreach (preg_split('/[|,]/', $tags) as $name) {
            $name = trim((string)$name);
            if ($name === '') {
                continue;
            }
            $ids[] = (int)taxonomy::save(taxonomy::TYPE_TAG, (object)['name' => $name]);
        }
        return array_values(array_unique($ids));
    }

    /**
     * The Smart Blogs templates as name => their distinguishing block ids, for labelling posts.
     * Templates only label a post, so a read failure returns none and the import proceeds.
     *
     * @return array[]
     */
    private function load_templates(): array {
        try {
            $rows = $this->client->fetch_templates();
        } catch (\Throwable $e) {
            return [];
        }
        $all = [];
        foreach ($rows as $row) {
            $name = trim((string)client::prop($row, 'Name'));
            $json = json_decode(self::decode_blob((string)client::prop($row, 'TemplateData')), true);
            if ($name !== '' && is_array($json)) {
                $all[$name] = block_converter::block_ids((array)($json['content'] ?? []));
            }
        }
        return block_converter::unique_ids($all);
    }

    /**
     * Upsert the iMIS Smart Blogs categories and subcategories into the local taxonomy, storing the
     * local ids keyed by source key in {@see $categories}. Categories are upserted first (so a
     * subcategory can point at its parent); a subcategory whose parent is unknown is stored as a
     * top-level category. Returns whether both feeds loaded fully: a read failure for either leaves
     * posts' category links untouched this run (the import of the posts themselves still proceeds),
     * so a transient outage never rebuilds links from an empty or partial tree.
     *
     * @return bool Whether both feeds loaded, so posts may be (re)linked this run.
     */
    private function load_categories(): bool {
        $this->categories = ['cat' => [], 'sub' => []];
        $order = 0;
        try {
            $categories = $this->client->fetch_categories();
        } catch (\Throwable $e) {
            return false;
        }
        foreach ($categories as $row) {
            $key = trim((string)client::prop($row, 'CategoryKey'));
            $name = trim((string)client::prop($row, 'Name'));
            if ($key === '' || $name === '') {
                continue;
            }
            $this->categories['cat'][$key] = category::upsert_from_source(self::SOURCE, $key, $name, null, $order++);
        }
        try {
            $subcategories = $this->client->fetch_subcategories();
        } catch (\Throwable $e) {
            return false;
        }
        foreach ($subcategories as $row) {
            $key = trim((string)client::prop($row, 'SubcategoryKey'));
            $name = trim((string)client::prop($row, 'Name'));
            if ($key === '' || $name === '') {
                continue;
            }
            $parentkey = trim((string)client::prop($row, 'ParentCategoryKey'));
            $parentid = $parentkey !== '' ? ($this->categories['cat'][$parentkey] ?? null) : null;
            $this->categories['sub'][$key] = category::upsert_from_source(self::SOURCE, $key, $name, $parentid, $order++);
        }
        return true;
    }

    /**
     * The local category ids to link to a post: its category and (when present) its subcategory,
     * resolved through the map built by {@see load_categories()}. Keys not found are skipped.
     *
     * @param array $meta From {@see list_entry()}.
     * @return int[]
     */
    private function post_category_ids(array $meta): array {
        $ids = [];
        if ($meta['category'] !== '' && isset($this->categories['cat'][$meta['category']])) {
            $ids[] = (int)$this->categories['cat'][$meta['category']];
        }
        if ($meta['subcategory'] !== '' && isset($this->categories['sub'][$meta['subcategory']])) {
            $ids[] = (int)$this->categories['sub'][$meta['subcategory']];
        }
        return $ids;
    }

    /**
     * Import a post's iMIS comments, if the post exists locally. Non-fatal: a read failure or a
     * comment that cannot be saved is noted and the run continues, since comments are re-synced on
     * every run and so self-heal on a later one.
     *
     * @param array    $meta From {@see list_entry()}.
     * @param callable $log  Progress sink.
     * @return void
     */
    private function sync_comments(array $meta, callable $log): void {
        global $DB;
        $postid = (int)$DB->get_field(
            'local_imageblog_posts',
            'id',
            ['sourcesystem' => self::SOURCE, 'sourcekey' => $meta['key']],
            IGNORE_MULTIPLE
        );
        if (!$postid) {
            return; // The post was not created (a draft, or a row with no readable content).
        }
        try {
            $rows = $this->client->fetch_comments($meta['key']);
        } catch (\Throwable $e) {
            $log(sprintf('  %s: comments could not be read (%s).', $meta['title'], $e->getMessage()));
            return;
        }
        if (!$this->import_comments($postid, $rows)) {
            $log(sprintf('  %s: some comments could not be saved; retried on the next run.', $meta['title']));
        }
    }

    /**
     * Upsert a post's comments, threaded, oldest first. Idempotent: each comment carries its iMIS
     * CommentKey and a fingerprint, so an unchanged comment is left alone and a changed one updated.
     * Replies are linked to their parents in a second pass, so a reply read before its parent (or
     * imported in an earlier run) is still threaded correctly.
     *
     * @param int     $postid The local post id.
     * @param array   $rows   The comment rows from {@see client::fetch_comments()}.
     * @return bool Whether every comment was saved and linked (false means a later run should retry).
     */
    private function import_comments(int $postid, array $rows): bool {
        usort($rows, static function (object $a, object $b): int {
            return strcmp((string)client::prop($a, 'CreatedOn'), (string)client::prop($b, 'CreatedOn'));
        });
        $bykey = comment::source_map($postid, self::SOURCE);
        $parents = [];
        $done = true;
        foreach ($rows as $row) {
            $key = strtolower(trim((string)client::prop($row, 'CommentKey')));
            if (!self::is_key($key)) {
                continue;
            }
            $text = self::comment_text(client::prop($row, 'Comment'));
            if ($text === '') {
                continue; // An empty or unreadable comment body: nothing to store.
            }
            $imis = trim((string)client::prop($row, 'ImisId'));
            $parentkey = strtolower(trim((string)client::prop($row, 'ParentCommentKey')));
            $approved = (string)client::prop($row, 'Status') === 'Published' ? 1 : 0;
            $created = self::parse_time((string)client::prop($row, 'CreatedOn'));
            [$userid, $authorname] = $this->resolve_commenter($imis);
            // The resolved Moodle author is part of the fingerprint, not just the iMIS content, so
            // a comment first imported before its member had an account is re-attributed on a later
            // run once the account exists (and so appears in that user's privacy export/erasure),
            // even though its iMIS content has not changed.
            $hash = md5((string)json_encode([$text, $imis, $parentkey, $approved, $userid, $authorname]));
            try {
                $id = comment::upsert_from_source(self::SOURCE, $key, (object)[
                    'postid'      => $postid,
                    'parentid'    => $parentkey !== '' ? ($bykey[$parentkey] ?? null) : null,
                    'userid'      => $userid,
                    'authorname'  => $authorname,
                    'content'     => $text,
                    'approved'    => $approved,
                    'timecreated' => $created ?? time(),
                    'sourcehash'  => $hash,
                ]);
            } catch (\Throwable $e) {
                $done = false;
                continue;
            }
            $bykey[$key] = $id;
            if ($parentkey !== '') {
                $parents[$id] = $parentkey;
            }
        }
        // Reconcile threading now that every key is mapped: this links a reply whose parent came
        // later in the list or was imported on an earlier run (set_parent is a no-op when unchanged).
        foreach ($parents as $id => $parentkey) {
            if (isset($bykey[$parentkey])) {
                comment::set_parent($id, (int)$bykey[$parentkey]);
            } else {
                $done = false; // The parent is missing from the feed; retried on a later run.
            }
        }
        return $done;
    }

    /**
     * The Moodle author and display name for a comment's iMIS member id: the Moodle user when the
     * bridge resolves one (name left null, so the account's name is shown), otherwise both null (an
     * external commenter shown as a generic member until a name is available).
     *
     * @param string $imisid The iMIS member id.
     * @return array [int|null userid, string|null authorname].
     */
    private function resolve_commenter(string $imisid): array {
        if ($imisid === '') {
            return [null, null];
        }
        $user = $this->lookup->find($imisid);
        return $user ? [(int)$user->id, null] : [null, null];
    }

    /**
     * A comment's body as plain text: iMIS keeps it base64-encoded, so decode it when the bytes are
     * valid base64 UTF-8, otherwise take it as-is; then strip any markup and carriage returns.
     *
     * @param mixed $value The raw Comment value from iMIS.
     * @return string
     */
    public static function comment_text($value): string {
        $value = is_string($value) ? trim($value) : '';
        if ($value === '') {
            return '';
        }
        $decoded = base64_decode($value, true);
        $text = ($decoded !== false && $decoded !== '' && mb_check_encoding($decoded, 'UTF-8')) ? $decoded : $value;
        return trim((string)clean_param(str_replace("\r", '', $text), PARAM_TEXT));
    }

    /**
     * A GenericEntityData row as name => value for the given fields.
     *
     * @param object   $row    The row from a fetch_* call.
     * @param string[] $fields The property names to read.
     * @return array
     */
    private static function row_assoc(object $row, array $fields): array {
        $out = [];
        foreach ($fields as $field) {
            $out[$field] = client::prop($row, $field);
        }
        return $out;
    }
}
