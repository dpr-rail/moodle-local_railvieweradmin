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
 * Geplanter Task: schickt neue Audit-Log-Einträge (Änderungen an Stammdaten, Strecken, Overlays ...)
 * gebündelt als eine Sammelmail an die in den Einstellungen hinterlegten Empfänger.
 *
 * Gesendet wird, was seit dem letzten Lauf neu im Audit-Log steht (Merker: Einstellung
 * notify_last_auditid), gefiltert nach Bereichen und Aktionen aus den Einstellungen. Das Intervall
 * steuert Moodle (Website-Administration > Server > Geplante Tasks).
 */
class send_change_notifications extends \core\task\scheduled_task {

    public function get_name() {
        return get_string('notify_task_name', 'local_railvieweradmin');
    }

    public function execute() {
        global $DB;

        $last = get_config('local_railvieweradmin', 'notify_last_auditid');
        $max = (int) $DB->get_field_sql('SELECT MAX(id) FROM {railviewer_audit}');

        if (empty(get_config('local_railvieweradmin', 'notify_enabled'))) {
            // Ausgeschaltet: Merker mitführen, damit beim Einschalten nicht die ganze Vorgeschichte versendet wird.
            if ($last === false || (int) $last < $max) {
                set_config('notify_last_auditid', $max, 'local_railvieweradmin');
            }
            return;
        }
        if ($last === false) {
            // Erster Lauf: ab jetzt melden, nicht die gesamte Historie.
            set_config('notify_last_auditid', $max, 'local_railvieweradmin');
            return;
        }
        $last = (int) $last;
        if ($max <= $last) {
            return;
        }

        // Empfänger und Filter (Bereiche, Aktionen) kommen ausschließlich aus den zentralen Plugin-Einstellungen.
        $subscribers = [];
        $global = \local_railvieweradmin\compliance_report::parse_recipients(get_config('local_railvieweradmin', 'notify_recipients'));
        if ($global) {
            $categoriesraw = get_config('local_railvieweradmin', 'notify_categories');
            $actionsraw = get_config('local_railvieweradmin', 'notify_actions');
            $subscribers[] = [
                'to' => $global,
                'categories' => ($categoriesraw === false) ? null : array_filter(explode(',', (string) $categoriesraw)),
                'actions' => ($actionsraw === false) ? null : array_filter(explode(',', (string) $actionsraw)),
            ];
        }
        if (!$subscribers) {
            mtrace('Änderungsbenachrichtigung: keine gültigen Empfänger hinterlegt.');
            return; // Merker bleibt, damit nach Eintragen von Empfängern nichts verloren geht.
        }

        $entries = [];
        $rs = $DB->get_recordset_sql(
            "SELECT a.*, u.firstname, u.lastname
               FROM {railviewer_audit} a
          LEFT JOIN {user} u ON u.id = a.userid
              WHERE a.id > :last AND a.id <= :max
           ORDER BY a.id", ['last' => $last, 'max' => $max]);
        foreach ($rs as $row) {
            $entries[] = $row;
        }
        $rs->close();

        $attempted = 0;
        $succeeded = 0;
        foreach ($subscribers as $sub) {
            $mine = array_values(array_filter($entries, function($e) use ($sub) {
                if ($sub['actions'] !== null && !in_array($e->action, $sub['actions'], true)) {
                    return false;
                }
                return $sub['categories'] === null || self::in_category($e->objecttype, $sub['categories']);
            }));
            if (!$mine) {
                continue;
            }
            $attempted++;
            if ($this->send($sub['to'], $mine)) {
                $succeeded++;
                mtrace('Änderungsbenachrichtigung: ' . count($mine) . ' Änderung(en) an ' . implode(', ', $sub['to']) . ' gemeldet.');
            }
        }
        if ($attempted && !$succeeded) {
            mtrace('Änderungsbenachrichtigung konnte nicht versendet werden - nächster Versuch beim nächsten Lauf.');
            return; // Merker unverändert: nichts geht verloren.
        }
        set_config('notify_last_auditid', $max, 'local_railvieweradmin');
    }

    /** Gehört der Objekttyp zu einer der gewählten Kategorien? Unbekannte Typen werden mitgemeldet. */
    private static function in_category(string $objecttype, array $categories): bool {
        foreach (\local_railvieweradmin\audit::CATEGORIES as $category => $types) {
            if (in_array($objecttype, $types, true)) {
                return in_array($category, $categories, true);
            }
        }
        return true;
    }

    /** Baut und versendet die Sammelmail (reiner Text). */
    private function send(array $recipients, array $entries): bool {
        $label = function(string $prefix, string $key): string {
            $id = $prefix . $key;
            return get_string_manager()->string_exists($id, 'local_railvieweradmin')
                ? get_string($id, 'local_railvieweradmin') : $key;
        };

        $lines = [];
        foreach ($entries as $e) {
            $who = empty($e->userid) ? get_string('audit_system', 'local_railvieweradmin')
                : (trim(($e->firstname ?? '') . ' ' . ($e->lastname ?? '')) ?: '#' . $e->userid);
            $lines[] = userdate($e->timecreated, get_string('strftimedatetimeshort', 'langconfig')) . ' – ' . $who . ': '
                . $label('audit_type_', $e->objecttype) . ' ' . $label('audit_action_', $e->action)
                . ($e->objectname !== null && $e->objectname !== '' ? ' – ' . $e->objectname : '');
            $details = json_decode((string) $e->details, true);
            if (is_array($details)) {
                foreach (array_slice($details, 0, 8, true) as $field => $value) {
                    if (is_array($value) && count($value) === 2) {
                        $lines[] = '    ' . $field . ': ' . ($value[0] ?? '–') . ' → ' . ($value[1] ?? '–');
                    } else if (is_scalar($value)) {
                        $lines[] = '    ' . $field . ': ' . $value;
                    }
                }
                if (count($details) > 8) {
                    $lines[] = '    … (' . (count($details) - 8) . ' weitere Felder, siehe Audit-Log)';
                }
            } else if ($e->details !== null && $e->details !== '') {
                $lines[] = '    ' . $e->details;
            }
        }
        $link = (new \moodle_url('/local/railvieweradmin/audit.php'))->out(false);
        $body = get_string('notify_mail_intro', 'local_railvieweradmin', count($entries)) . "\n\n"
            . implode("\n", $lines) . "\n\n" . get_string('notify_mail_link', 'local_railvieweradmin', $link);

        return \local_railvieweradmin\compliance_report::send_mail($recipients,
            get_string('notify_mail_subject', 'local_railvieweradmin', count($entries)), $body);
    }
}
