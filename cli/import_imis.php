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
 * Import the iMIS Smart Blogs members' blog into Image blog.
 *
 * Reads Smart Blogs posts through local_membershipbridge's configured iMIS REST client and
 * writes each one to the Image blog posts table. Idempotent: re-running skips unchanged posts
 * and updates changed ones. Posts carrying a Conclusion import as Case Study type; the rest as
 * Blog Posts. Imported posts are flagged members-only.
 *
 * Usage:
 *   php local/imageblog/cli/import_imis.php [--dry-run] [--limit=N] [--fallback-author=admin]
 *       [--no-images] [--no-comments]
 *
 * @package    local_imageblog
 * @copyright  2026 Vernon Spain
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

[$options, $unrecognised] = cli_get_params([
    'dry-run'         => false,
    'limit'           => null,
    'fallback-author' => 'admin',
    'no-images'       => false,
    'no-comments'     => false,
    'help'            => false,
], [
    'h' => 'help',
]);

if ($unrecognised) {
    cli_error(get_string('cliunknowoption', 'admin', implode("\n  ", $unrecognised)));
}

if ($options['help']) {
    echo "Import the iMIS Smart Blogs members' blog into Image blog.\n\n";
    echo "Options:\n";
    echo "  --dry-run                 Report what would be imported without writing.\n";
    echo "  --limit=N                 Import at most N published posts (default: all).\n";
    echo "  --fallback-author=USER    Username for posts whose iMIS author has no Moodle\n";
    echo "                            account (default: admin).\n";
    echo "  --no-images               Do not copy iMIS pictures locally; leave them linked\n";
    echo "                            to the iMIS site.\n";
    echo "  --no-comments             Do not import post comments.\n";
    exit(0);
}

if (!\local_imageblog\imis\client::is_available()) {
    cli_error(get_string('imis_unavailable', 'local_imageblog'));
}

$dryrun = (bool)$options['dry-run'];
$limit  = ($options['limit'] !== null && $options['limit'] !== '') ? max(1, (int)$options['limit']) : null;

$fallback = $DB->get_record('user', ['username' => $options['fallback-author'], 'deleted' => 0], 'id', MUST_EXIST);

$localiseimages = !(bool)$options['no-images'];
$synccomments = !(bool)$options['no-comments'];

$importer = new \local_imageblog\imis\importer(
    (int)$fallback->id,
    $dryrun,
    $limit,
    $localiseimages,
    $synccomments
);

cli_heading('iMIS Smart Blogs import' . ($dryrun ? ' (dry run)' : ''));
$report = $importer->run(static function (string $message): void {
    cli_writeln('  ' . $message);
});

cli_writeln('');
cli_writeln(sprintf(
    'Done%s: read=%d created=%d updated=%d skipped=%d failed=%d',
    $dryrun ? ' (dry run)' : '',
    $report['read'],
    $report['created'],
    $report['updated'],
    $report['skipped'],
    $report['failed']
));
exit($report['failed'] > 0 ? 1 : 0);
