# Image blog #

A Moodle local plugin that provides a site-wide image-led blog. Posts support a
featured image, rich body content, optional 360° equirectangular panoramas,
tags and difficulty levels, and draft or scheduled publishing. Each post has a
**post type** — Blog Post, News and Reference Article (read-only); Patient Case
and Case Study (readers submit a diagnosis and the author reveals the outcome);
and Tutorial, Critical Review and Design Evaluation (readers appraise the post
against a rubric). The interactive types run in an **assessment mode** —
Assessable (CPD hours) or Practice (sample score). The post type is shown as a
badge on the listing cards and the post page (except for ordinary Blog Posts),
and every item is labelled with its type in the digest email and the RSS feed.
Readers can also opt in to periodic email digests of newly published posts.

## Installing via uploaded ZIP file ##

1. Log in to your Moodle site as an admin and go to _Site administration >
   Plugins > Install plugins_.
2. Upload the ZIP file with the plugin code. You should only be prompted to add
   extra details if your plugin type is not automatically detected.
3. Check the plugin validation report and finish the installation.

## Installing manually ##

The plugin can be also installed by putting the contents of this directory to

    {your/moodle/dirroot}/local/imageblog

Afterwards, log in to your Moodle site as an admin and go to _Site
administration > Notifications_ to complete the installation.

Alternatively, you can run

    $ php admin/cli/upgrade.php

to complete the installation from the command line.

## Requirements ##

* Moodle 5.1 (2025100600) to 5.3 LTS.
* PHP 8.2, 8.3 or 8.4 (per the requirements of the Moodle version in use).
* PostgreSQL, MySQL or MariaDB (all three are exercised in CI).

## Configuration ##

All settings live under _Site administration > Plugins > Local plugins >
Image blog > Settings_.

**CPD hours for clinical cases** — how many CPD hours readers earn for taking
part in an assessable case (Patient Case or Case Study in Assessable mode):

* _Base CPD hours per case_, _Difficulty multipliers_ (one per difficulty
  level 1–5), and the per-action factors: _submitted a diagnosis_,
  _viewed reveal_, and the _best diagnosis_ bonus.
* _Award CPD hours for clinical cases_ is a kill-switch (on by default). When
  turned off, no new CPD is awarded for participation, outcome views or
  best-answer bonuses, and awards already granted are left untouched. Use it if
  the CPD rules ever misfire in production.
* _Default reveal window (days)_ — how long after a case is published its
  outcome is revealed automatically, unless the author sets an explicit reveal
  time on the post.

**Subscription emails** — let readers opt in to digests of newly published
posts:

* _Enable digest emails_ (off by default), plus the hour of day and the weekday
  on which the daily and weekly digests are sent.

**RSS feed** — _Publish an RSS feed_ exposes a public feed of recent published
posts at `/local/imageblog/rss.php`.

**Appearance** — _Custom CSS_ is injected into the blog listing and post pages
only, so it can restyle the blog without affecting the rest of the Moodle site.

**Evaluate posts** — _Show other readers' evaluations_ controls whether, after
the result is revealed, each reader can see other readers' ratings and comments.

## Evaluate posts and rubrics ##

The evaluate post types — Tutorial, Critical Review and Design Evaluation — let
readers appraise the post against a rubric and leave a comment. Define rubric
templates under _Site administration > Plugins > Local plugins > Image blog >
Manage evaluation rubrics_: each template has a rating scale (1 up to a chosen
maximum) and a list of criteria.

When authoring an evaluate post the author picks a rubric, then sets a
reference ("model") rating for each criterion on the post page. Readers rate
each criterion and comment; once the author reveals the result (or the reveal
window elapses, as for cases) each reader sees a score that is **completeness ×
agreement** — how much of the rubric they completed, multiplied by how closely
their ratings matched the reference. Assessable posts record CPD hours for
participation (using the same rates as cases); Practice posts show the score
without recording CPD.

## Blog authors ##

The plugin defines a custom **Blog author** role that lets a user create,
publish and edit their **own** blog posts without making them a site manager.
(Editing _any_ author's post still requires a manager or the `editanypost`
capability.) Assign or remove the role from _Site administration > Plugins >
Local plugins > Image blog > Manage blog authors_.

## Members-only posts ##

Posts can be flagged **members-only** (the iMIS import sets this on every post
it brings in). A members-only post is hidden on the post page, in the listing,
in the RSS feed and in digest emails from anyone who does not hold the
`local/imageblog:viewmembersonly` capability; a post's own author and holders of
`local/imageblog:editanypost` always see their posts, and such posts show a
_Members only_ badge.

By default only managers hold this capability. **Grant
`local/imageblog:viewmembersonly` to your member role(s)** — for example the
role your membership sync assigns — so members can read members-only content.
Do not grant it to the Authenticated user role unless every logged-in user on
the site should count as a member.

## Likes and saved posts ##

Readers can **like** a post (a public endorsement whose running total is shown
on the post and on its listing card) and **save** it (a private bookmark). Both
are one-click toggles on the post page; the listing card also carries a Save
button, and the filter bar gains a **Saved posts only** checkbox that narrows
the listing to the reader's own saved posts.

Both actions require the `local/imageblog:react` capability, which is granted to
all authenticated users by default. A members-only post can only be liked or
saved by someone allowed to view it. Likes and saves are stored per user and are
included in the plugin's privacy (GDPR) export and erasure.

## Unread posts and new comments ##

When a signed-in reader opens a post, the plugin records when they last read it.
On the blog listing, a post the reader has not yet opened shows a **New** badge
if it was published within the last 14 days, so a freshly imported back
catalogue does not light up every card. A post the reader has already opened
instead shows how many approved comments have appeared since they last read it
(for example **3 new comments**), making it easy to spot discussions worth
returning to. Guests see neither badge.

The filter bar also gains an **Unread only** checkbox (for signed-in readers)
that narrows the listing to posts the reader has not yet opened, across all
dates; the choice is preserved across pagination.

Read tracking is per user and needs no configuration. The read timestamps are
stored in `local_imageblog_postreads` and are included in the plugin's privacy
(GDPR) export and erasure.

## Sorting ##

The filter bar has a **Sort by** dropdown that orders the listing by publish date,
**Newest first** (the default) or **Oldest first**. The choice persists across
filtering and pagination. It is available to every reader.

## Filtering by source template ##

Posts imported from iMIS Smart Blogs record the source template they were built
from (or _Legacy_/_Other_ when none matches). The filter bar gains a **Template**
dropdown that scopes the listing to one of those templates, which helps editors
triage imported content — for example finding every post built from a particular
layout, or everything that fell back to _Legacy_. The dropdown is shown only to
users who can author or manage posts, and only once at least one imported post
carries a template, so ordinary readers never see it and a site that has never
imported from iMIS is unaffected. The choice is preserved across pagination.

## Picture galleries ##

Posts (especially those imported from iMIS) often place their pictures one
after another, so they would otherwise stack down the page at full width. When
a post is displayed, two or more consecutive pictures with nothing but
whitespace between them are grouped into a side-by-side gallery: two as a pair,
three across, four as two pairs, and larger runs in threes. Pictures that are
already arranged in a grid or a row — including showcases built during import —
are left exactly as they are, and a lone picture is never grouped.

The grouping is display-only: it rewrites just the HTML the reader is shown, so
it needs no re-import and changes nothing stored. Clicking any picture in a post
opens it at full size. On narrow screens the gallery collapses back to a single
column.

Grouping is on by default and can be turned off site-wide under **Site
administration → Plugins → Local plugins → Image blog**, with the _Group
pictures into galleries_ setting (in the Appearance section). Turning it off
leaves every post's pictures exactly as they were entered.

## Bulk import and export ##

Two CLI tools share a common CSV format (columns: `title`, `summary`, `body`,
`status`, `timepublished`, `author_email`, `post_type`, `assessment_mode`,
`tags`, `levels`, `featured_image`, `panorama_image`), so an export from one
site can be re-imported into another.

Import legacy posts from a CSV plus an optional directory of images:

    $ php local/imageblog/cli/import.php --csv=/path/posts.csv \
          --imagedir=/path/images --fallback-author=admin [--dry-run]

Export posts (and their featured/panorama images) to the same format:

    $ php local/imageblog/cli/export.php --csv=/path/posts.csv \
          --imagedir=/path/images [--status=published] [--overwrite]

Run either script with `--help` for the full option list.

## Uninstalling ##

Uninstalling the plugin via _Site administration > Plugins > Plugins
overview_ removes all plugin database tables, settings, capabilities,
scheduled tasks and stored files, and also deletes the custom "Blog author"
role the plugin creates (including any assignments of that role).

## Third-party libraries ##

This plugin bundles the [Pannellum](https://github.com/mpetroff/pannellum)
panorama viewer to render the optional 360° equirectangular images. Pannellum
version 2.5.6 is shipped under `thirdparty/pannellum/` and is also declared in
`thirdpartylibs.xml`.

Pannellum is Copyright (c) 2011-2019 Matthew Petroff and is distributed under
the MIT License. The full license text is included alongside the library at
`thirdparty/pannellum/LICENSE`. The bundled files are used unmodified; no
changes have been made to the upstream source.

> Petroff, Matthew A. "Pannellum: a lightweight web-based panorama viewer."
> _Journal of Open Source Software_ 4, no. 40 (2019): 1628.
> [doi:10.21105/joss.01628](https://doi.org/10.21105/joss.01628)

## Commercial support ##

Image blog is free, open-source software under the GNU GPL v3 (see _License_
below) and always will be — you are free to use it, including in commercial and
for-profit settings, redistribute it and modify it under the terms of that
licence.

If your institution would like hands-on help beyond the community, EduCheckout
offers commercial services for the plugin, including:

* Installation, upgrade and hosting assistance.
* Custom features, integrations and theming.
* Priority bug fixes and help configuring the CPD and clinical-case rules.
* Training for blog authors and administrators.

These services are optional and separate from the plugin itself; the software
remains GPL v3 whether or not you buy support. For a quote or to discuss your
requirements, contact Vernon Spain at EduCheckout: <verzog@gmail.com>.

## License ##

Copyright (c) 2026 Vernon Spain

This program is free software: you can redistribute it and/or modify it under
the terms of the GNU General Public License as published by the Free Software
Foundation, either version 3 of the License, or (at your option) any later
version.

This program is distributed in the hope that it will be useful, but WITHOUT ANY
WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR A
PARTICULAR PURPOSE. See the GNU General Public License for more details.

You should have received a copy of the GNU General Public License along with
this program. If not, see <https://www.gnu.org/licenses/>.

The bundled Pannellum library (see _Third-party libraries_ above) is under the
MIT License.
