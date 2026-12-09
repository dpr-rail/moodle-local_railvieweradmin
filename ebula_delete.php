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
require_capability('local/railvieweradmin:deletesections', $context);
require_sesskey();

// Einzelnes Löschen (GET-Link mit id) oder Mehrfachauswahl (POST mit ids[]).
$ids = optional_param_array('ids', [], PARAM_INT);
$single = optional_param('id', 0, PARAM_INT);
if ($ids) {
    // Mehrfachlöschen braucht das eigene Recht bulkdelete (Standard: nur Website-Administratoren).
    require_capability('local/railvieweradmin:bulkdelete', $context);
}
if ($single) {
    $ids[] = $single;
}
$ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

global $DB;

if (!$ids) {
    redirect(new moodle_url('/local/railvieweradmin/ebulas.php'),
        get_string('ebula_bulk_none_selected', 'local_railvieweradmin'), null, \core\output\notification::NOTIFY_WARNING);
}

// Nur wirklich vorhandene Datensätze zählen (z.B. bei doppeltem Absenden).
list($insql, $params) = $DB->get_in_or_equal($ids);
$existing = $DB->get_fieldset_select('railviewer_ebulas', 'id', "id $insql", $params);
if (!$existing && $single) {
    throw new moodle_exception('record_not_found', 'local_railvieweradmin');
}

// Löscht nur die Roh-Fahrpläne selbst - bereits einem Abschnitt zugewiesene Ausschnitte
// (railviewer_ebula_section) bleiben unangetastet, die sind als fertiges HTML/JSON kopiert und
// benötigen die Roh-XML nicht mehr. Der Verweis (ebulaid) auf einen dann gelöschten
// Fahrplan wird zu einer verwaisten ID, ohne dass das die Anzeige des Ausschnitts beeinträchtigt
// (siehe ebulas.php/index_ebulas.php - dort wird nicht gegen railviewer_ebulas zurückverknüpft).
if ($existing) {
    // Audit: je Fahrplan ein Eintrag, solange der XML-Kopf noch lesbar ist.
    foreach ($existing as $deletedid) {
        \local_railvieweradmin\audit::log('delete', 'ebula', (int) $deletedid, local_railvieweradmin_ebula_label((int) $deletedid),
            count($existing) > 1 ? 'Mehrfachlöschen (' . count($existing) . ' Fahrpläne)' : null);
    }
    list($delsql, $delparams) = $DB->get_in_or_equal($existing);
    $DB->delete_records_select('railviewer_ebulas', "id $delsql", $delparams);
}

redirect(new moodle_url('/local/railvieweradmin/ebulas.php'),
    count($ids) > 1 || !$single
        ? get_string('ebula_bulk_deleted', 'local_railvieweradmin', count($existing))
        : get_string('record_deleted', 'local_railvieweradmin'),
    null, \core\output\notification::NOTIFY_SUCCESS);
