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

namespace local_railvieweradmin;

defined('MOODLE_INTERNAL') || die();

/**
 * Legt die vordefinierten Rollen des Plugins an.
 *
 * Die Rollen sind ein Angebot: Sie werden nur angelegt, wenn es keine Rolle mit demselben
 * Kurznamen gibt, und bei bereits vorhandenen Rollen werden lediglich fehlende Rechte ergänzt
 * (ohne etwas zu entziehen oder zu überschreiben, was ein Administrator angepasst hat).
 */
class roles {

    /**
     * Rollen => Kurzname => Rechte (ohne Präfix "local/railvieweradmin:").
     *
     * @return array
     */
    public static function definitions(): array {
        return [
            // Volle Verwaltung des Plugins inkl. Einstellungen, Löschen und Mehrfachlöschen.
            'railviewer_admin' => [
                'managesettings', 'viewaudit', 'assignroles', 'editsections', 'editoverlays', 'editebula', 'deletesections', 'bulkdelete',
                'manageeinsatzstellen', 'assignroutes', 'viewprogress', 'reportrides',
            ],
            // Technischer Nutzer für die Schnittstelle: Befahrungen melden und Kenntnisstand abfragen, sonst nichts.
            'railviewer_api' => ['reportrides', 'viewprogress', 'assignroutes'],
            // Fachliche Pflege ohne Einstellungen und ohne Löschrechte.
            'railviewer_editor' => [
                'editsections', 'editoverlays', 'editebula', 'manageeinsatzstellen', 'assignroutes', 'viewprogress',
            ],
            // Pflegt nur Overlays und EBuLa-Fahrpläne (inkl. Zuordnung zu Videos), keine Strecken oder
            // Abschnitte. Overlays und Fahrplan-Ausschnitte darf diese Rolle auch wieder entfernen.
            'railviewer_content' => [
                'editoverlays', 'editebula',
            ],
            // Weist Nutzern Strecken zu (einzeln und per Mehrfachzuweisung), mehr nicht.
            'railviewer_assigner' => [
                'assignroutes',
            ],
            // Reine Auswertung: Compliance-Matrix, Nutzerberichte und Bearbeitungsstand
            // (inkl. API), ohne Zuweisungen oder Änderungen.
            'railviewer_analyst' => [
                'viewprogress',
            ],
        ];
    }

    /**
     * Legt fehlende Rollen an und ergänzt fehlende Rechte (idempotent).
     */
    public static function ensure(): void {
        global $DB;

        // Beim Upgrade/Install werden neue Rechte sonst erst NACH diesem Schritt registriert.
        update_capabilities('local_railvieweradmin');
        // Neue Sprachstrings (Rollennamen) sind beim Upgrade evtl. noch nicht im Cache.
        get_string_manager()->reset_caches();

        $systemcontext = \context_system::instance();
        foreach (self::definitions() as $shortname => $capabilities) {
            $role = $DB->get_record('role', ['shortname' => $shortname]);
            if ($role) {
                $roleid = (int) $role->id;
            } else {
                $roleid = create_role(
                    get_string('role_' . $shortname, 'local_railvieweradmin'),
                    $shortname,
                    get_string('role_' . $shortname . '_desc', 'local_railvieweradmin'),
                    ''
                );
                set_role_contextlevels($roleid, [CONTEXT_SYSTEM]);
            }
            foreach ($capabilities as $capability) {
                $name = 'local/railvieweradmin:' . $capability;
                if (!$DB->record_exists('capabilities', ['name' => $name])) {
                    continue;
                }
                // Überschreibt eine bestehende (ggf. bewusst geänderte) Einstellung nicht.
                if (!$DB->record_exists('role_capabilities',
                        ['roleid' => $roleid, 'capability' => $name, 'contextid' => $systemcontext->id])) {
                    assign_capability($name, CAP_ALLOW, $roleid, $systemcontext->id);
                }
            }
        }
    }
}
