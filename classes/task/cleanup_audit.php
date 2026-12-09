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

namespace local_railvieweradmin\task;

defined('MOODLE_INTERNAL') || die();

/**
 * Geplanter Task: löscht Audit-Log-Einträge (railviewer_audit), die älter sind als die in den
 * Einstellungen festgelegte Aufbewahrungsfrist (Monate). 0 = nie löschen (Standard).
 * Die Bereinigung selbst wird im Audit-Log vermerkt (Anzahl und Stichtag, ohne Einzelheiten).
 */
class cleanup_audit extends \core\task\scheduled_task {

    /** Kleinste zulässige Frist, damit Fehleinstellungen nicht das ganze Protokoll leeren. */
    const MIN_MONTHS = 1;

    public function get_name() {
        return get_string('audit_cleanup_task_name', 'local_railvieweradmin');
    }

    public function execute() {
        global $DB;

        $months = (int) get_config('local_railvieweradmin', 'audit_retention_months');
        if ($months <= 0) {
            return; // Aufbewahrung unbegrenzt.
        }
        $months = max(self::MIN_MONTHS, $months);
        $cutoff = \local_railvieweradmin\knowledge::add_months(time(), -$months);

        $count = $DB->count_records_select('railviewer_audit', 'timecreated < ?', [$cutoff]);
        if (!$count) {
            return;
        }
        $DB->delete_records_select('railviewer_audit', 'timecreated < ?', [$cutoff]);
        mtrace("Audit-Log-Bereinigung: {$count} Einträge älter als " . userdate($cutoff) . ' gelöscht.');
        \local_railvieweradmin\audit::log('delete', 'audit', null, 'Audit-Log',
            ['entries' => (string) $count, 'older_than' => userdate($cutoff), 'retention_months' => (string) $months]);
    }
}
