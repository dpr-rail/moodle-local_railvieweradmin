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

require_once(__DIR__.'/../../config.php');
require_once(__DIR__ . '/lib.php');
require_login();
$context = context_system::instance();
local_railvieweradmin_require_any(['local/railvieweradmin:editsections', 'local/railvieweradmin:editebula'], $context);

header('Content-Type: application/json');

$input = file_get_contents('php://input');
if (empty($input)) {
    echo json_encode(['success' => false, 'message' => get_string('no_input_received', 'local_railvieweradmin')]);
    exit;
}
$data = json_decode($input);
if ($data === null) {
    echo json_encode(['success' => false, 'message' => get_string('json_decode_error', 'local_railvieweradmin')]);
    exit;
}

if (!isset($data->sesskey) || !confirm_sesskey($data->sesskey)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => get_string('invalid_session', 'local_railvieweradmin')]);
    exit;
}

// Objekt vorbereiten
$record = new stdClass();
$record->sectionid = (int)$data->sectionid;
$record->videotime = (float)$data->videotime;
$record->line_top = (float)$data->line_top;
$record->is_static = (int)$data->is_static;


global $DB;

try {
    $mapid = $DB->insert_record('railviewer_ebula_section_map', $record);
    \local_railvieweradmin\audit::log('create', 'ebula_map', (int) $mapid,
        (string) $DB->get_field('railviewer_sections', 'name', ['id' => $record->sectionid ?? 0]),
        ['videotime' => (string) $record->videotime, 'line_top' => (string) $record->line_top, 'is_static' => (int) $record->is_static]);
    echo json_encode(['success' => true, 'record' => $record]);
} catch (Exception $e) {
    // Interne Fehlerdetails nur ins Moodle-Debug-Log, nicht an den Client.
    debugging('ebula_section_map_save.php: ' . $e->getMessage(), DEBUG_NORMAL);
    echo json_encode(['success' => false, 'message' => get_string('generic_ajax_error', 'local_railvieweradmin')]);
}

