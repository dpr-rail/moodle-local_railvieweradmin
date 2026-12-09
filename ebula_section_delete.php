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
local_railvieweradmin_require_any(['local/railvieweradmin:deletesections', 'local/railvieweradmin:editebula'], $context);
require_sesskey();

$id = required_param('id', PARAM_INT);

global $DB;

// prüfen ob Eintrag existiert
if ($DB->record_exists('railviewer_ebula_section', ['id' => $id])) {
    $sectionid = $DB->get_record('railviewer_ebula_section', ['id' => $id])->sectionid;
    \local_railvieweradmin\audit::log('delete', 'ebula_section', (int) $sectionid,
        (string) $DB->get_field('railviewer_sections', 'name', ['id' => $sectionid]), 'Zugeordneten Fahrplan-Ausschnitt entfernt');
    $DB->delete_records('railviewer_ebula_section', ['id' => $id]);
    redirect(new moodle_url('/local/railvieweradmin/index_ebulas.php', ['id' => $sectionid]),
        get_string('record_deleted', 'local_railvieweradmin'), 2, \core\output\notification::NOTIFY_SUCCESS);
} else {
    throw new moodle_exception('record_not_found', 'local_railvieweradmin');
}

