# Bringing the iMIS members' blog into Image blog — feasibility & implementation plan

**Status:** feasibility confirmed; scope decisions locked (see §0)
**Date:** 2026-12-08
**Target:** add an iMIS Smart Blogs importer and the full members'-blog experience to `local_imageblog`, matching `wormiss` and adding CPD import and unread tracking.

---

## 0. Decisions locked

- **Comments:** dedicated Image blog comments subsystem (new tables) — full fidelity to the iMIS structure.
- **Categories:** add a **real category/subcategory taxonomy** to Image blog (not flattened into tags/levels).
- **CPD:** **both** — migrate the historical iMIS CPD logbook *and* award new blog CPD under Image blog's own rules going forward.
- **Unread:** **both** — track unread at the post level *and* the comment level.
- **Timing:** both a one-time migration and an ongoing daily sync (so idempotency per §7 is mandatory).
- **Conclusion posts** import as Patient Case / Case Study types. **membershipbridge** will be installed and reused.
- **Members-only scope:** only iMIS-imported posts are members-only, via a **per-post flag**; native Image blog posts keep the existing view behaviour. All decisions are now settled.

---

## 1. Plain-language summary

You already own most of the machinery needed for this, in three plugins:

- **`wormiss`** already imports the iMIS members' blog into WordPress. Its logic for *reading* Smart Blogs and *turning iMIS "blocks" into HTML* is the hard part, and it ports to Moodle almost unchanged because it is plain string handling.
- **`local_membershipbridge`** already has a working **Moodle** iMIS REST client, an audit log, and an iMIS-ID → Moodle-user lookup. Since it will be installed on the same site, Image blog can call it directly and reuse its configured iMIS credentials — no second login, no second audit log.
- **`local_imageblog`** already has the *write* side: a CSV importer that creates posts in batches (with a dry run), stores images through Moodle's file API, resolves authors, and attaches tags/levels. It also already has a CPD system (for clinical cases) and capability-based access control.

So this is mostly **adapting code you already wrote**, plus three genuinely new pieces: a **comments subsystem**, a **CPD-logbook import**, and **unread tracking**. The last two go *beyond* what wormiss's blog does today (wormiss has no unread feature, and its importer deliberately records no CPD), so they are new builds — but Moodle and Image blog give us good foundations for both.

**Verdict: feasible, substantial.** Best delivered in phases so something useful lands early.

---

## 2. What "matching iMIS / wormiss" actually means

The wormiss members' blog is not one feature — it is a set. Here is the full inventory and where each lands in Image blog.

| wormiss piece | What it does | Image blog today | Work |
|---|---|---|---|
| `blog-import` | Reads Smart Blogs posts, converts blocks → HTML, intro, Conclusion (solution + reveal), header + inline images, categories/tags, author | CSV importer writes posts/images/taxonomy | **Adapt** (biggest reusable chunk) |
| `blog-import` comments | Imports every comment + replies, author-linked, approval status, dedup | *Nothing* — no general comments | **New subsystem** |
| `blog` (post type) | Members' blog section, intro for all, full text for readers, solution after reveal | Post types incl. case reveal (`caseoutcome`/`caserevealat`) | **Mostly exists** |
| `blog-lock` | Hide posts from non-members (pages, feeds, REST, search) | `local/imageblog:view` capability + `can_view()` | **Mostly exists** (gate the capability) |
| `blog-actions` | Like a post, save a post, share, jump to comments | *Nothing* | **New** (like + save tables) |
| `blog-filters` | Listing filters: category, level, topic, author, dates, keyword, saved | `get_published()` filters: author, type, tag, level, keyword, dates | **Extend** (add category/subcategory + saved) |
| Category / Subcategory | iMIS category hierarchy | flat tags + levels only | **New taxonomy** (locked decision §0) |
| `blog-pictures` | Group consecutive images side-by-side; click to enlarge | `lazyimages` only | **Port** (display-time JS/CSS) |
| CPD (logbook + rates) | iMIS holds `CPD_Smart_Blog` rates and a `CPDLogbook` | Case CPD system (`local_imageblog_case_cpd`, award task, scoring) | **New import + recompute** (see §6) |
| Unread (posts + comments) | *Not in wormiss* | *Nothing* | **New** (see §6b) |

---

## 3. The three iMIS entities we read

All over the iMIS REST API, read-only, via membershipbridge's client:

- `GET /api/Smart_Blogs_Blog_Post` — the posts. Body lives in `BlogPostData` / `BlogPostPreviewData` (an encoded JSON "blocks" document).
- `GET /api/Smart_Blogs_Comment?BlogKey=…` — comments (with `CommentKey`, `ParentCommentKey`, `ImisId`, `Status`, `CreatedOn`).
- `GET /api/Smart_Blogs_Category` (+ `Smart_Blogs_Subcategory`) — the category/topic names.
- For CPD (new): `GET /api/CPD_Smart_Blog` (rates) and the `CPDLogbook` entity (member CPD entries).

membershipbridge's `rest_client` already exposes `get_token()`, `request()`, `get_all_entities($path)` and `run_iqa()` — enough to fetch all of these. We call it through a thin wrapper so Image blog never touches credentials directly.

---

## 4. Field mapping: Smart Blogs post → `local_imageblog_posts`

| iMIS Smart Blogs | Image blog | Notes |
|---|---|---|
| Blocks (text/image/separator/grid/showcase/legacy HTML) | `body` (HTML) | Port `convert()` + `block_html()` et al. from wormiss (~500 lines, pure string work) |
| Blocks visible to non-members | `summary` (intro) | Direct fit |
| `Conclusion` block + `revealAt` | `caseoutcome` + `caserevealat` + `caserevealed` | **Posts with a Conclusion import as Patient Case / Case Study** (your choice #4). Others import as Blog Post |
| Header picture | `featuredimage` (FILEAREA_FEATURED) | Importer already stores featured images |
| Inline pictures | files in body area, URLs rewritten to `@@PLUGINFILE@@` | **New**: download + store + rewrite (wormiss does the WP equivalent) |
| Category / Subcategory | new `local_imageblog_categories` (self-referencing parent) + post link | **New taxonomy** — mirror the iMIS hierarchy faithfully (locked decision) |
| Tags | `tags` | Direct fit |
| Author (iMIS ID) | `authorid` (mdl_user) | Use membershipbridge `user_lookup` (iMIS ID → user); fall back to a configured author |
| Blog key / updated / fingerprint | **new columns** | Required for idempotent re-import (see §7) |

---

## 5. New piece: comments subsystem (the biggest gap)

Image blog has no general comments — only case-specific diagnoses, questions and evaluations. **Decision locked: a dedicated Image blog comments subsystem** (new tables), for full fidelity to the iMIS structure and to keep likes/saves/CPD/unread in one consistent place.

New tables, e.g.:

```
local_imageblog_comments
  id, postid, userid (0 if unmatched), authorname, content, contentformat,
  approved (0/1), parentid (threaded replies), timecreated, timemodified,
  sourcekey (iMIS CommentKey), sourcehash (dedup), sourceimisid

local_imageblog_comment_reads        -- comment-level unread (§6b)
  id, commentid, userid, timeread
```

Gives full control over approval status, threaded replies, iMIS keys for dedup, and author-linking by iMIS ID — exactly wormiss's model.

Comment import logic (dedup by `CommentKey` + content hash, replies linked in a second pass when the parent arrives later, author by iMIS ID with a name fallback) ports directly from wormiss's `comments()` method.

**New category taxonomy** (locked decision — mirror the iMIS hierarchy rather than flatten):

```
local_imageblog_categories
  id, name, slug, parentid (0 = top-level category; else a subcategory),
  sortorder, sourcekey (iMIS category key for dedup)

local_imageblog_post_categories
  id, postid, categoryid
```

This sits alongside the existing `tags` and `levels`; filters and listing cards gain a category/subcategory facet.

---

## 6. New piece: CPD import + recompute (beyond wormiss) — **both**

wormiss **does not** import CPD. iMIS does hold it:

- `/api/CPD_Smart_Blog` — the blog CPD *rates*.
- `CPDLogbook` — members' CPD *entries* earned through the blog.

Image blog already has a CPD system for cases (`local_imageblog_case_cpd`, `award_case_cpd` adhoc task, `scoring` helpers). **Decision locked: do both.**

1. **Migrate history as-is.** Read the iMIS CPD logbook entries for blog activity, map each to a Moodle user (via `user_lookup`) and to the imported post, and record them with their original values. Add a parallel `local_imageblog_blog_cpd` table (or extend `local_imageblog_case_cpd` with `source`/`sourcekey`), with a dedup key so re-import never double-counts.
2. **Recompute going forward.** After migration, Image blog awards new blog CPD under its own rules (reusing the `scoring` helpers and an adhoc task like `award_case_cpd`) for activity that happens on the Moodle side.
3. **Boundary rule needed:** decide the cut-over date/flag so a member's CPD is never counted twice (once migrated, once recomputed) for the same activity — migrated rows are marked `source=imis` and excluded from recompute.

## 6b. New piece: unread tracking (posts + comments) — **both**

Not a wormiss feature; new build. Two levels:

- **Unread posts** — new blog posts a member hasn't opened since they last visited. Track with a lightweight per-user "last seen" (one timestamp per user, compared to `timepublished`) or a `local_imageblog_post_reads` table if per-post precision is wanted.
- **Unread comments** — new comments/replies a member hasn't seen on posts they've read, via the `local_imageblog_comment_reads` table (§5).

Surfaced as counts/badges on the listing and post pages. Moodle has no single drop-in for this at the local-plugin level, so it's bespoke but small, built on the comments subsystem above.

---

## 7. New piece: idempotent re-import (because you want ongoing sync too)

You want **both** a one-time migration **and** an ongoing daily sync. That means every imported post and comment must carry its iMIS identity so a later run can tell "new", "changed" and "unchanged" apart. wormiss does this with WordPress post meta; Image blog has no equivalent, and its CSV importer only ever *inserts*.

Required changes:

- Add columns to `local_imageblog_posts`: `sourcekey` (iMIS `BlogKey`), `sourcehash` (content fingerprint), `sourceupdated`, and a `sourcedetached` flag so an admin can pin a post and stop it being overwritten. (Plus the matching `db/upgrade.php` step and a version bump.)
- Same idea on the comments table (`sourcekey`, `sourcehash`).
- A **weekly reconcile** that re-reads the whole blog to catch edits and deletions, as wormiss does.

---

## 8. Scheduling, batching, dry-run

wormiss uses WP-Cron + option rows for its lock, batch list, "done" set and report. Image blog already has Moodle scheduled tasks (`db/tasks.php`) and the CSV importer already batches in transactions with a dry run. We reproduce wormiss's model with:

- a **scheduled task** for the daily import and the weekly reconcile;
- **adhoc tasks** for "run now";
- a **lock** (Moodle `\core\lock`) so two runs never overlap;
- config stored in plugin settings (enable/disable, batch size, seconds per batch, dry-run) — add these to `settings.php` (new; today it only has nav links).

---

## 9. Reuse, dependencies and licensing

- **Dependency on membershipbridge.** Declare it in Image blog's `version.php` (`$plugin->dependencies = ['local_membershipbridge' => ANY_VERSION]`) and call its classes behind a `class_exists()` guard. This reuses the configured iMIS client, credentials and audit log — the clean option, and you confirmed both will be installed.
- **Ported code from wormiss.** The block→HTML converter and comment logic come from wormiss (your GPLv3 Mode B plugin) into Image blog (also GPLv3 Mode B) — licence-compatible. Per your CLAUDE.md §9.4, track copied code; since both are yours and same-licence this is just a source note in the file/commit, not a third-party entry.
- **No writes back to iMIS.** Like wormiss, the importer only reads. Nothing is created or changed in iMIS.

---

## 10. Suggested phasing

**Phase 1 — posts (one-time, insert-only).** membershipbridge wrapper + block→HTML converter + post/featured-image/taxonomy writing + author mapping + Conclusion→case-type. Dry run + CLI trigger. *Delivers a usable migration fast.*

**Phase 2 — idempotency + ongoing sync.** Source-key/hash columns + upgrade step, scheduled daily import, weekly reconcile, inline-image download/rewrite, settings page.

**Phase 3 — comments + categories.** Comments tables + import (threaded, dedup, author-linked, approval) + display; new category/subcategory taxonomy + import + listing facet.

**Phase 4 — the blog experience.** Like/save, extended filters (category/subcategory/saved), picture-grouping display, members-only capability hardening (feeds/REST/search), unread tracking at both post and comment level.

**Phase 5 — CPD.** Logbook migration (history, deduped) + recompute going forward under Image blog's rules, with the cut-over rule so nothing is double-counted; display in the member's CPD view.

Each phase is one or more PRs, one concern each, off the plugin's latest `main` (per CLAUDE.md §13).

---

## 11. Risks / things to watch

- **iMIS "blocks" format drift.** The converter handles known block types and records unknown ones; new iMIS block types need handling. Low risk, visible in the report.
- **Inline-image rewriting under the `public/` docroot.** Must go through `file_rewrite_pluginfile_urls()` + a whitelisted `*_pluginfile()` area, and paths must be plugin-relative (CLAUDE.md §5).
- **Author/commenter matching.** Members without a matching Moodle account: store the iMIS name as an unlinked author (wormiss does this). Needs the iMIS-ID user field populated on the Moodle side.
- **Members-only leakage.** If posts are members-only, confirm they're excluded from core search, RSS and any web services (Image blog's RSS at `rss.php` and `subscribe.php` must respect the view capability).
- **CPD double-counting** on re-import — the dedup key must be in place before any ongoing sync runs.
- **Scale/timeouts.** Large blogs must import in bounded batches with a lock; never a long inline loop (CLAUDE.md §8).

---

## 12. Questions — resolved and remaining

**Resolved:**
- **Comments:** dedicated Image blog comments subsystem (§5).
- **Categories:** real category/subcategory taxonomy, mirroring iMIS (§5).
- **CPD:** both — migrate history *and* recompute going forward (§6).
- **Unread:** both — post level *and* comment level (§6b).

- **Members-only scope:** only iMIS-imported posts are members-only. Add a per-post `membersonly` flag (column on `local_imageblog_posts`, added with the source-key columns in Phase 2 and set by the importer); native posts keep the existing `local/imageblog:view` behaviour. Enforcement (pages, feeds, REST, search) lands in Phase 4.

**All open questions are now resolved.**
