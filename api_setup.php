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
 * Part of the local_railvieweradmin plugin.
 *
 * @package    local_railvieweradmin
 * @copyright  dpr-rail
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Einrichtungsstatus und Anleitung der Web-Service-Schnittstelle (Befahrungsmeldung durch externe Systeme).
require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
require_login();

$context = context_system::instance();
require_capability('local/railvieweradmin:managesettings', $context);

global $DB, $CFG;

$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/railvieweradmin/api_setup.php'));
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('apisetup_title', 'local_railvieweradmin'));
$PAGE->set_heading(get_string('apisetup_title', 'local_railvieweradmin'));
$PAGE->navbar->add(get_string('adminpagetitle', 'local_railvieweradmin'), new moodle_url('/local/railvieweradmin/index.php'));
$PAGE->navbar->add(get_string('apisetup_title', 'local_railvieweradmin'));

// ---- Status ermitteln -----------------------------------------------------------------------
$service = $DB->get_record('external_services', ['shortname' => 'railviewer_api']);
$functions = $service ? $DB->get_fieldset_select('external_services_functions', 'functionname', 'externalserviceid = ?', [$service->id]) : [];
sort($functions);
$role = $DB->get_record('role', ['shortname' => 'railviewer_api']);
$roleusers = $role ? $DB->count_records('role_assignments', ['roleid' => $role->id, 'contextid' => $context->id]) : 0;
$tokens = $service ? $DB->count_records_select('external_tokens',
    'externalserviceid = ? AND tokentype = ? AND (validuntil IS NULL OR validuntil = 0 OR validuntil > ?)',
    [$service->id, EXTERNAL_TOKEN_PERMANENT, time()]) : 0;
$restenabled = in_array('rest', array_filter(array_map('trim', explode(',', (string) ($CFG->webserviceprotocols ?? '')))), true);
$https = (strpos($CFG->wwwroot, 'https://') === 0);

$checks = [
    [!empty($CFG->enablewebservices), get_string('apisetup_check_ws', 'local_railvieweradmin'),
        new moodle_url('/admin/search.php', ['query' => 'enablewebservices'])],
    [$restenabled, get_string('apisetup_check_rest', 'local_railvieweradmin'),
        new moodle_url('/admin/settings.php', ['section' => 'webserviceprotocols'])],
    [$service && !empty($service->enabled), get_string('apisetup_check_service', 'local_railvieweradmin'),
        new moodle_url('/admin/settings.php', ['section' => 'externalservices'])],
    [$role !== false, get_string('apisetup_check_role', 'local_railvieweradmin'), null],
    [$roleusers > 0, get_string('apisetup_check_roleuser', 'local_railvieweradmin', $roleusers),
        new moodle_url('/local/railvieweradmin/role_assignments.php')],
    [$tokens > 0, get_string('apisetup_check_token', 'local_railvieweradmin', $tokens),
        new moodle_url('/admin/webservice/tokens.php')],
    [$https, get_string('apisetup_check_https', 'local_railvieweradmin'), null],
];

echo $OUTPUT->header();
echo html_writer::tag('p', get_string('apisetup_intro', 'local_railvieweradmin'), ['class' => 'text-muted']);

echo html_writer::tag('h3', get_string('apisetup_status', 'local_railvieweradmin'), ['class' => 'h5']);
echo html_writer::start_tag('ul', ['class' => 'list-unstyled']);
foreach ($checks as [$ok, $text, $url]) {
    $mark = $ok ? html_writer::span('✔', 'text-success font-weight-bold') : html_writer::span('✘', 'text-danger font-weight-bold');
    $link = (!$ok && $url) ? ' ' . html_writer::link($url, get_string('apisetup_fix', 'local_railvieweradmin')) : '';
    echo html_writer::tag('li', $mark . ' ' . s($text) . $link, ['class' => 'mb-1']);
}
echo html_writer::end_tag('ul');

echo html_writer::tag('h3', get_string('apisetup_endpoint', 'local_railvieweradmin'), ['class' => 'h5 mt-4']);
$endpoint = $CFG->wwwroot . '/webservice/rest/server.php';
echo html_writer::tag('pre', s($endpoint));

echo html_writer::tag('h3', get_string('apisetup_functions', 'local_railvieweradmin'), ['class' => 'h5 mt-4']);
if ($functions) {
    echo html_writer::tag('ul', implode('', array_map(function($f) {
        return html_writer::tag('li', html_writer::tag('code', s($f)));
    }, $functions)));
} else {
    echo $OUTPUT->notification(get_string('apisetup_no_functions', 'local_railvieweradmin'), 'warning');
}

echo html_writer::tag('h3', get_string('apisetup_example', 'local_railvieweradmin'), ['class' => 'h5 mt-4']);
$example = "curl -s -X POST \"{$endpoint}\" \\\n"
    . "  --data-urlencode \"wstoken=DEIN_TOKEN\" \\\n"
    . "  --data-urlencode \"wsfunction=local_railvieweradmin_report_rides\" \\\n"
    . "  --data-urlencode \"moodlewsrestformat=json\" \\\n"
    . "  --data-urlencode \"rides[0][userid]=42\" \\\n"
    . "  --data-urlencode \"rides[0][routeid]=7\" \\\n"
    . "  --data-urlencode \"rides[0][methodid]=1\" \\\n"
    . "  --data-urlencode \"rides[0][ridedate]=" . time() . "\" \\\n"
    . "  --data-urlencode \"rides[0][trainnumber]=RE 4711\" \\\n"
    . "  --data-urlencode \"rides[0][externalref]=dienstplan-0042\" \\\n"
    . "  --data-urlencode \"rides[0][reporter]=Dienstplan\"";
echo html_writer::tag('pre', s($example), ['style' => 'white-space:pre-wrap']);
echo html_writer::tag('p', get_string('apisetup_example_note', 'local_railvieweradmin'), ['class' => 'text-muted']);

$docpath = $CFG->dirroot . '/local/railvieweradmin/docs/api.md';
echo html_writer::tag('p', get_string('apisetup_docs', 'local_railvieweradmin', 'local/railvieweradmin/docs/api.md'));
echo $OUTPUT->footer();
