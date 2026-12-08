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
 * Copy iMIS Smart Blogs pictures into Image blog's own file storage.
 *
 * @package    local_imageblog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_imageblog\imis;

use local_imageblog\post;

/**
 * Localises the pictures referenced by an imported post: it downloads each image hosted on the
 * iMIS site into the matching Image blog file area (itemid = the post id) and rewrites the image's
 * address in the stored HTML to a Moodle @@PLUGINFILE@@ file reference, so the plugin serves the
 * copy under its own visibility rules rather than linking back
 * to iMIS. Only images under the iMIS base URL are fetched, and only raster types Moodle can serve
 * (JPEG, PNG, GIF, WebP); anything else is left pointing at iMIS. The pure parsing, naming and
 * rewriting helpers are static so they can be tested without a network or file storage.
 */
class media {
    /** @var array Map of image type (an IMAGETYPE_* constant) to the file extension to use. */
    const TYPES = [
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG  => 'png',
        IMAGETYPE_GIF  => 'gif',
        IMAGETYPE_WEBP => 'webp',
    ];

    /** @var int The largest picture to copy; a bigger download is left on the iMIS site. */
    const MAX_BYTES = 20971520;

    /** @var string The iMIS site base URL (no trailing slash); '' disables localisation. */
    private string $base;

    /** @var int The system context id (all Image blog files live in the system context). */
    private int $contextid;

    /** @var int Pictures copied since the last {@see reset()}. */
    private int $copied = 0;

    /** @var int Pictures that could not be copied since the last {@see reset()}. */
    private int $failed = 0;

    /**
     * Build a localiser bound to an iMIS base URL.
     *
     * @param string $baseurl The iMIS site base URL (normally {@see client::base_url()}); an empty
     *                        value disables localisation and leaves every address pointing at iMIS.
     */
    public function __construct(string $baseurl) {
        $this->base = rtrim(trim($baseurl), '/');
        $this->contextid = \context_system::instance()->id;
    }

    /**
     * Reset the copied/failed counters (call once per post before localising its fields).
     *
     * @return void
     */
    public function reset(): void {
        $this->copied = 0;
        $this->failed = 0;
    }

    /**
     * How many pictures were copied since the last reset.
     *
     * @return int
     */
    public function copied(): int {
        return $this->copied;
    }

    /**
     * How many pictures could not be copied (left on iMIS) since the last reset.
     *
     * @return int
     */
    public function failed(): int {
        return $this->failed;
    }

    /**
     * Remove every file this plugin holds in one area for one post, so a re-import starts clean.
     *
     * @param string $filearea One of {@see post}'s FILEAREA_* constants.
     * @param int    $itemid   The post id.
     * @return void
     */
    public function clear(string $filearea, int $itemid): void {
        get_file_storage()->delete_area_files($this->contextid, 'local_imageblog', $filearea, $itemid);
    }

    /**
     * Localise the iMIS pictures embedded in one HTML field: copy each into the given area and
     * rewrite its address to @@PLUGINFILE@@. The HTML is returned unchanged when nothing was copied.
     *
     * @param string $html     The stored HTML (image addresses as the converter wrote them).
     * @param string $filearea One of {@see post}'s FILEAREA_* constants.
     * @param int    $itemid   The post id.
     * @return string The HTML with copied pictures pointing at the local files.
     */
    public function localise_html(string $html, string $filearea, int $itemid): string {
        if ($html === '' || $this->base === '') {
            return $html;
        }
        $used = [];
        $map = [];
        foreach (self::image_urls($html, $this->base) as $attr) {
            $url = html_entity_decode($attr, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $name = $this->store($url, $filearea, $itemid, $used);
            if ($name !== null) {
                $map[$attr] = $name;
            }
        }
        return self::rewrite($html, $map);
    }

    /**
     * Copy the post's header/thumbnail picture into the featured-image area as its only file.
     *
     * @param string $url    The featured picture address (already resolved to a full iMIS URL).
     * @param int    $itemid The post id.
     * @return string|null The stored file name, or null when nothing was copied.
     */
    public function localise_feature(string $url, int $itemid): ?string {
        $url = trim($url);
        if ($url === '' || $this->base === '' || strpos($url, $this->base . '/') !== 0) {
            return null;
        }
        $used = [];
        return $this->store($url, post::FILEAREA_FEATURED, $itemid, $used);
    }

    /**
     * Download one picture and store it in a file area, returning its (unique) file name.
     *
     * @param string              $url      The full iMIS picture URL.
     * @param string              $filearea One of {@see post}'s FILEAREA_* constants.
     * @param int                 $itemid   The post id.
     * @param array  $used     File names already taken in this area/item, as name => true (updated by reference).
     * @return string|null The stored file name, or null when the picture was left on iMIS.
     */
    private function store(string $url, string $filearea, int $itemid, array &$used): ?string {
        $bytes = $this->download($url);
        if ($bytes === null) {
            $this->failed++;
            return null;
        }
        $name = self::sniff_name($bytes, $url);
        if ($name === null) {
            // Not a raster type Moodle serves (e.g. SVG): leave it pointing at iMIS.
            $this->failed++;
            return null;
        }
        $name = self::unique_name($name, $used);
        $filerecord = (object)[
            'contextid' => $this->contextid,
            'component' => 'local_imageblog',
            'filearea'  => $filearea,
            'itemid'    => $itemid,
            'filepath'  => '/',
            'filename'  => $name,
        ];
        try {
            get_file_storage()->create_file_from_string($filerecord, $bytes);
        } catch (\Throwable $e) {
            $this->failed++;
            return null;
        }
        $used[$name] = true;
        $this->copied++;
        return $name;
    }

    /**
     * Fetch a picture's bytes from the iMIS site, or null on any failure.
     *
     * Only addresses under the iMIS base URL are fetched, and Moodle's cURL security helper (left
     * enabled) blocks internal hosts, so this cannot be pointed at the Moodle server's own network.
     *
     * @param string $url The full iMIS picture URL.
     * @return string|null The bytes, or null when the picture could not be fetched.
     */
    protected function download(string $url): ?string {
        if ($this->base === '' || strpos($url, $this->base . '/') !== 0) {
            return null;
        }
        // Collect the body through a write callback that aborts once MAX_BYTES is reached, so an
        // oversized (or endless) response cannot buffer until the PHP process runs out of memory
        // and dies with an unrecoverable fatal error. Memory stays bounded to about one chunk over
        // the limit.
        $buffer = '';
        $toobig = false;
        $sink = static function ($handle, string $chunk) use (&$buffer, &$toobig): int {
            $buffer .= $chunk;
            if (strlen($buffer) > self::MAX_BYTES) {
                $toobig = true;
                return 0;
            }
            return strlen($chunk);
        };
        $curl = new \curl();
        $curl->get($url, [], [
            'CURLOPT_TIMEOUT'        => 30,
            'CURLOPT_CONNECTTIMEOUT' => 10,
            'CURLOPT_FOLLOWLOCATION' => 1,
            'CURLOPT_MAXREDIRS'      => 3,
            'CURLOPT_WRITEFUNCTION'  => $sink,
        ]);
        $info = $curl->get_info();
        if ($toobig || $curl->get_errno() || (int)($info['http_code'] ?? 0) !== 200) {
            return null;
        }
        return $buffer !== '' ? $buffer : null;
    }

    /**
     * The iMIS picture addresses in some HTML (in an img src, or an href to a picture file), as
     * written there.
     *
     * An img src under the iMIS base URL is taken whatever its extension, because iMIS serves many
     * pictures from an extension-less handler (e.g. GetImage?id=7); the real type is sniffed from
     * the downloaded bytes ({@see sniff_name()}), and anything that is not an image is left in
     * place. An href is taken only when it points at a picture file (a linked full-size image), to
     * avoid downloading ordinary page links. Each address appears once.
     *
     * @param string $html The HTML to scan.
     * @param string $base The iMIS site base URL (no trailing slash).
     * @return string[] The matched address strings (still HTML-escaped as in the source).
     */
    public static function image_urls(string $html, string $base): array {
        if ($html === '' || $base === '') {
            return [];
        }
        $quoted = preg_quote($base, '#');
        $urls = [];
        if (preg_match_all('#<img\b[^>]*?\bsrc="(' . $quoted . '/[^"]+)"#i', $html, $found)) {
            $urls = array_merge($urls, $found[1]);
        }
        if (preg_match_all('#\bhref="(' . $quoted . '/[^"?\#]+\.(?:jpe?g|png|gif|webp)(?:\?[^"\#]*)?)"#i', $html, $found)) {
            $urls = array_merge($urls, $found[1]);
        }
        return array_values(array_unique($urls));
    }

    /**
     * A file name for a downloaded picture: its stem from the URL, its extension from the real type.
     *
     * iMIS often serves images from an extension-less handler (e.g. GetImage), so the extension is
     * taken from the bytes, not the address. Returns null when the bytes are not a raster type
     * Moodle serves.
     *
     * @param string $bytes The downloaded picture bytes.
     * @param string $url   The source URL, for the file-name stem.
     * @return string|null The file name (stem plus a real extension), or null for an unsupported type.
     */
    public static function sniff_name(string $bytes, string $url): ?string {
        $info = @getimagesizefromstring($bytes);
        if ($info === false || !isset($info[2]) || !isset(self::TYPES[$info[2]])) {
            return null;
        }
        $ext = self::TYPES[$info[2]];
        $path = (string)parse_url($url, PHP_URL_PATH);
        $stem = $path !== '' ? basename(urldecode($path)) : '';
        $stem = (string)preg_replace('/\.[A-Za-z0-9]+$/', '', $stem);
        $stem = trim((string)clean_param($stem, PARAM_FILE));
        if ($stem === '') {
            $stem = 'image';
        }
        return $stem . '.' . $ext;
    }

    /**
     * A file name not already taken in the area, adding a numeric suffix when it is.
     *
     * @param string             $name The wanted file name.
     * @param array $used File names already taken, as name => true.
     * @return string A free file name.
     */
    public static function unique_name(string $name, array $used): string {
        if (!isset($used[$name])) {
            return $name;
        }
        $dot = strrpos($name, '.');
        $stem = $dot === false ? $name : substr($name, 0, $dot);
        $ext = $dot === false ? '' : substr($name, $dot);
        $i = 2;
        while (isset($used[$stem . '_' . $i . $ext])) {
            $i++;
        }
        return $stem . '_' . $i . $ext;
    }

    /**
     * Rewrite picture addresses in HTML to @@PLUGINFILE@@ references.
     *
     * @param string               $html The HTML.
     * @param array $map  Matched address (as in the HTML) to its stored file name.
     * @return string The rewritten HTML.
     */
    public static function rewrite(string $html, array $map): string {
        if (!$map) {
            return $html;
        }
        $pairs = [];
        foreach ($map as $attr => $name) {
            // Encode the file name as a URL path segment: a reserved character such as '#' in the
            // name would otherwise start a fragment and point the browser at the wrong file.
            $pairs['"' . $attr . '"'] = '"@@PLUGINFILE@@/' . rawurlencode($name) . '"';
        }
        return strtr($html, $pairs);
    }
}
