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
 * Audit-Log: protokolliert, wer wann welche Stammdaten, Zuweisungen, Fahrpläne und Rollen
 * geändert hat (Tabelle railviewer_audit). Einstellungsänderungen stehen in Moodles eigenem
 * config_log und werden in audit.php zusätzlich angezeigt.
 *
 * Das Protokollieren darf nie die eigentliche Aktion stören: alle Methoden fangen Fehler ab.
 */
class audit {

    /** Feldnamen, deren Werte nie im Klartext protokolliert werden. */
    const SECRET_PATTERN = '/pass|secret|token|apikey|api_key|_key$|^key/i';

    /**
     * Kategorien, die der Plugin-Administrator einzeln ein-/ausschalten kann.
     * Kategorie => Objekttypen, die dazugehören.
     */
    const CATEGORIES = [
        'sections' => ['section', 'stop'],
        'routes' => ['route', 'route_requirements'],
        'overlays' => ['overlay'],
        'assignments' => ['assignment'],
        'masterdata' => ['einsatzstelle', 'method', 'experience_type'],
        'ebula' => ['ebula', 'ebula_section', 'ebula_map'],
        'imports' => ['import'],
        'compliance' => ['compliance'],
        'roles' => ['role', 'role_capabilities'],
    ];

    /** @return string[] Kategorie => Anzeigename (für die Einstellungen) */
    public static function category_labels(): array {
        $labels = [];
        foreach (array_keys(self::CATEGORIES) as $key) {
            $labels[$key] = get_string('audit_cat_' . $key, 'local_railvieweradmin');
        }
        return $labels;
    }

    /** Ist das Audit-Log insgesamt eingeschaltet? (Standard: ja, solange nie gespeichert.) */
    public static function enabled(): bool {
        $raw = get_config('local_railvieweradmin', 'audit_enabled');
        return $raw === false || $raw === null ? true : !empty($raw);
    }

    /** Wird dieser Objekttyp laut Einstellung protokolliert? */
    public static function type_enabled(string $objecttype): bool {
        if (!self::enabled()) {
            return false;
        }
        $raw = get_config('local_railvieweradmin', 'audit_categories');
        if ($raw === false || $raw === null) {
            return true; // Nie gespeichert: alles protokollieren.
        }
        $selected = array_filter(explode(',', (string) $raw));
        foreach (self::CATEGORIES as $category => $types) {
            if (in_array($objecttype, $types, true)) {
                return in_array($category, $selected, true);
            }
        }
        return true; // Unbekannter Typ: lieber protokollieren.
    }

    /** Felder, die bei Änderungsvergleichen ignoriert werden. */
    const IGNORED_FIELDS = ['timemodified', 'timecreated', 'created_at', 'id'];

    /**
     * Schreibt einen Protokolleintrag.
     *
     * @param string $action create, update, delete, assign, unassign, import, send, revoke, fetch, ...
     * @param string $objecttype section, route, overlay, assignment, ebula, role, ...
     * @param int|null $objectid
     * @param string $objectname lesbarer Name zum Zeitpunkt der Aktion (bleibt nach dem Löschen erhalten)
     * @param array|string|null $details geänderte Felder (Array) oder Freitext
     * @param int|null $userid Ausführender; Standard: aktueller Nutzer (0 bei CLI/Cron)
     */
    public static function log(string $action, string $objecttype, ?int $objectid = null, string $objectname = '',
            $details = null, ?int $userid = null): void {
        global $DB, $USER;
        static $tableexists = null;
        try {
            if (!self::type_enabled($objecttype)) {
                return;
            }
            if ($tableexists === null) {
                $tableexists = $DB->get_manager()->table_exists('railviewer_audit');
            }
            if (!$tableexists) {
                return; // Vor dem Upgrade noch keine Tabelle.
            }
            if (is_array($details)) {
                $details = $details ? json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
            }
            $DB->insert_record('railviewer_audit', (object) [
                'timecreated' => time(),
                'userid' => $userid ?? (isset($USER->id) ? (int) $USER->id : 0),
                'ip' => CLI_SCRIPT ? null : \core_text::substr((string) getremoteaddr(), 0, 45),
                'action' => \core_text::substr($action, 0, 30),
                'objecttype' => \core_text::substr($objecttype, 0, 40),
                'objectid' => $objectid,
                'objectname' => \core_text::substr($objectname, 0, 255),
                'details' => $details === null ? null : (string) $details,
            ]);
        } catch (\Throwable $e) {
            debugging('Audit-Log konnte nicht geschrieben werden: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Protokolliert eine Änderung: MUSS VOR $DB->update_record() aufgerufen werden, weil der
     * alte Zustand aus der Datenbank gelesen und mit dem neuen verglichen wird. Es wird nur
     * geloggt, wenn sich tatsächlich etwas geändert hat.
     *
     * @param string $table Tabelle ohne Präfix
     * @param \stdClass|array $new neuer Datensatz (mit id)
     * @param string $objecttype
     * @param string $namefield Feld mit dem lesbaren Namen
     * @param array $extra zusätzliche Änderungen [bezeichnung => [alt, neu]], z.B. Unterlisten
     */
    public static function log_update(string $table, $new, string $objecttype, string $namefield = 'name', array $extra = []): void {
        global $DB;
        try {
            $new = (object) $new;
            if (empty($new->id)) {
                return;
            }
            $old = $DB->get_record($table, ['id' => $new->id]);
            if (!$old) {
                return;
            }
            $changes = self::changes($old, $new) + $extra;
            if ($changes) {
                $name = (string) ($new->$namefield ?? $old->$namefield ?? '');
                self::log('update', $objecttype, (int) $new->id, $name, $changes);
            }
        } catch (\Throwable $e) {
            debugging('Audit-Log (update) fehlgeschlagen: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Protokolliert ein Löschen: MUSS VOR dem Löschen aufgerufen werden, damit der Name noch
     * gelesen werden kann.
     *
     * @param string $table Tabelle ohne Präfix
     * @param int $id
     * @param string $objecttype
     * @param string $namefield Feld mit dem lesbaren Namen ('' = kein Name)
     * @param array|string|null $details
     */
    public static function log_delete(string $table, int $id, string $objecttype, string $namefield = 'name', $details = null): void {
        global $DB;
        $name = '';
        try {
            if ($namefield !== '' && ($record = $DB->get_record($table, ['id' => $id]))) {
                $name = (string) ($record->$namefield ?? '');
            }
        } catch (\Throwable $e) {
            // Name ist nur Zusatzinformation.
        }
        self::log('delete', $objecttype, $id, $name, $details);
    }

    /**
     * Vergleicht zwei Datensätze und liefert die geänderten Felder als [feld => [alt, neu]].
     * Nur Felder, die im neuen Datensatz gesetzt sind, werden verglichen; Geheimnisse und sehr
     * lange Werte werden nicht im Klartext abgelegt.
     */
    public static function changes($old, $new): array {
        $changes = [];
        foreach ((array) $new as $field => $newvalue) {
            if (in_array($field, self::IGNORED_FIELDS, true) || !property_exists($old, $field)) {
                continue;
            }
            $oldvalue = $old->$field;
            if ((string) $oldvalue === (string) $newvalue) {
                continue;
            }
            $changes[$field] = [self::shorten($field, $oldvalue), self::shorten($field, $newvalue)];
        }
        return $changes;
    }

    /** Kürzt/maskiert einen Wert für die Ablage im Protokoll. */
    public static function shorten(string $field, $value): ?string {
        if ($value === null) {
            return null;
        }
        $value = (string) $value;
        if (preg_match(self::SECRET_PATTERN, $field)) {
            return $value === '' ? '' : '********';
        }
        if (\core_text::strlen($value) > 200) {
            return \core_text::substr($value, 0, 200) . '… (' . \core_text::strlen($value) . ' Zeichen)';
        }
        return $value;
    }

    /** Lesbare Bezeichnung einer Zuweisung: "Nutzername → Streckenname". */
    public static function assignment_label(int $userid, int $routeid): string {
        global $DB;
        try {
            $user = $DB->get_record('user', ['id' => $userid], 'id, firstname, lastname, firstnamephonetic, lastnamephonetic, middlename, alternatename');
            $route = $DB->get_field('railviewer_routes', 'name', ['id' => $routeid]);
            return ($user ? fullname($user) : '#' . $userid) . ' → ' . ($route !== false ? $route : '#' . $routeid);
        } catch (\Throwable $e) {
            return '#' . $userid . ' → #' . $routeid;
        }
    }
}
