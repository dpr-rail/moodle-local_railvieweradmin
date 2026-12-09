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
 * Streckenkenntnis / Ortskenntnis: wann wurde eine Strecke fertig gelernt, wann wurde sie zuletzt
 * befahren bzw. gelernt, und wann läuft die Kenntnis ab?
 *
 * Regel: Der Ablauf beginnt erst, wenn die Strecke vollständig gelernt ist (Zuweisung abgeschlossen,
 * completedtime). Ab dem Ersterwerb gilt die Kenntnis "Erstgültigkeit" Monate; jedes weitere
 * Befahren oder Lernen danach (bestätigte Fahrt, erneuter Videodurchlauf) setzt das Ablaufdatum auf
 * "Datum des Ereignisses + Verlängerung" Monate (es wird nie verkürzt). Beide Werte sind je Strecke
 * einstellbar, sonst gelten die Standardwerte aus den Plugin-Einstellungen.
 *
 * @package local_railvieweradmin
 */
class knowledge {

    const STATUS_NOTACQUIRED = 'notacquired';
    const STATUS_VALID = 'valid';
    const STATUS_EXPIRING = 'expiring';
    const STATUS_EXPIRED = 'expired';
    const STATUS_NOEXPIRY = 'noexpiry';

    /** Ist die Gültigkeitsprüfung eingeschaltet? (braucht das Lernmethoden-Feature wegen completedtime) */
    public static function enabled(): bool {
        return !empty(get_config('local_railvieweradmin', 'validity_enabled')) && learning::enabled();
    }

    /** Standardwerte (Plugin-Einstellungen). */
    public static function defaults(): array {
        $initial = get_config('local_railvieweradmin', 'validity_initial_months');
        $renewal = get_config('local_railvieweradmin', 'validity_renewal_months');
        $reactivation = get_config('local_railvieweradmin', 'validity_reactivation');
        $reactmonths = get_config('local_railvieweradmin', 'validity_reactivation_months');
        $warn = get_config('local_railvieweradmin', 'validity_warn_days');
        return [
            'initial' => ($initial === false || $initial === '') ? 6 : max(0, (int) $initial),
            'renewal' => ($renewal === false || $renewal === '') ? 12 : max(0, (int) $renewal),
            'reactivation' => ($reactivation === false) ? true : !empty($reactivation),
            'reactivation_months' => ($reactmonths === false || $reactmonths === '') ? 36 : max(0, (int) $reactmonths),
            'warndays' => ($warn === false || $warn === '') ? 60 : max(0, (int) $warn),
        ];
    }

    /**
     * Wirksame Regeln einer Strecke: Streckenwert (falls gesetzt) sonst Standard.
     *
     * @param \stdClass|null $route Datensatz mit valid_initial_months / valid_renewal_months
     */
    public static function rules(?\stdClass $route): array {
        $rules = self::defaults();
        if ($route && isset($route->valid_initial_months) && $route->valid_initial_months !== null && $route->valid_initial_months !== '') {
            $rules['initial'] = max(0, (int) $route->valid_initial_months);
        }
        if ($route && isset($route->valid_renewal_months) && $route->valid_renewal_months !== null && $route->valid_renewal_months !== '') {
            $rules['renewal'] = max(0, (int) $route->valid_renewal_months);
        }
        return $rules;
    }

    /** Addiert Kalendermonate; ein 31. wird nie in den Folgemonat geschoben (31.8. + 6 = 28./29.2.). */
    public static function add_months(int $timestamp, int $months): int {
        $tz = class_exists('\core_date') ? \core_date::get_server_timezone_object() : new \DateTimeZone('UTC');
        $dt = (new \DateTimeImmutable('@' . $timestamp))->setTimezone($tz);
        $day = (int) $dt->format('j');
        $first = $dt->setDate((int) $dt->format('Y'), (int) $dt->format('n'), 1)->modify(($months >= 0 ? '+' : '-') . abs($months) . ' months');
        $last = (int) $first->format('t');
        return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), min($day, $last))->getTimestamp();
    }

    /**
     * Reine Berechnung (ohne Datenbankzugriff).
     *
     * @param int|null $completedtime Zeitpunkt, zu dem die Zuweisung vollständig wurde (null = noch nicht)
     * @param int[] $eventtimes Zeitpunkte aller bestätigten Befahrungen/Lernereignisse
     * @param array $rules ['initial' => Monate, 'renewal' => Monate, 'reactivation' => bool, 'warndays' => int]
     * @param int $now
     * @return array ['status', 'acquired', 'expires', 'lastevent', 'daysleft']
     */
    public static function compute(?int $completedtime, array $eventtimes, array $rules, int $now): array {
        $result = ['status' => self::STATUS_NOTACQUIRED, 'acquired' => null, 'expires' => null, 'lastevent' => null,
            'daysleft' => null, 'lost' => false];
        if (empty($completedtime)) {
            return $result;
        }
        sort($eventtimes);
        // Ersterwerb = Zeitpunkt der vollständigen Erlernung. Nur Ereignisse danach verlängern.
        $acquired = (int) $completedtime;
        $later = [];
        foreach ($eventtimes as $t) {
            if ($t > $acquired) {
                $later[] = (int) $t;
            }
        }
        $result['acquired'] = $acquired;

        if ((int) $rules['initial'] === 0) {
            $result['status'] = self::STATUS_NOEXPIRY;
            return $result;
        }
        $expires = self::add_months($acquired, (int) $rules['initial']);
        // Bezugspunkt für das Wiederaktivierungsfenster: letztes wirksames Ereignis (anfangs der Ersterwerb).
        // Ein Befahren nach Ablauf wirkt nur, wenn Wiederaktivierung erlaubt ist und seit dem letzten
        // wirksamen Ereignis höchstens "reactivation_months" Monate vergangen sind (0 = unbegrenzt);
        // sonst ist ein Wiedererwerb nötig und das Befahren verlängert nichts.
        $reference = $acquired;
        $months = (int) ($rules['reactivation_months'] ?? 0);
        if ((int) $rules['renewal'] > 0) {
            foreach ($later as $t) {
                $inwindow = $months === 0 || $t <= self::add_months($reference, $months);
                if ($t <= $expires || (!empty($rules['reactivation']) && $inwindow)) {
                    $expires = max($expires, self::add_months($t, (int) $rules['renewal']));
                    $reference = $t;
                }
            }
        }
        $result['lastevent'] = $reference;
        $result['expires'] = $expires;
        $result['daysleft'] = (int) floor(($expires - $now) / DAYSECS);
        if ($now > $expires) {
            $result['status'] = self::STATUS_EXPIRED;
            $result['lost'] = empty($rules['reactivation']) || ($months > 0 && $now > self::add_months($reference, $months));
        } else if ($expires - $now <= (int) $rules['warndays'] * DAYSECS) {
            $result['status'] = self::STATUS_EXPIRING;
        } else {
            $result['status'] = self::STATUS_VALID;
        }
        return $result;
    }

    /**
     * Streckenkenntnis aller Zuweisungen eines Nutzers.
     *
     * @return array[] je Zuweisung: assignmentid, routeid, routename, direction, completedtime, acquired,
     *         expires, lastevent, status, daysleft, rules, events (neueste zuerst: time, label, source)
     */
    public static function for_user(int $userid, ?int $now = null): array {
        global $DB;
        $now = $now ?? time();

        $assignments = $DB->get_records_sql(
            "SELECT a.id, a.routeid, a.completedtime, a.waived, a.waivedtime, r.name AS routename, r.direction,
                    r.pairedrouteid, r.valid_initial_months, r.valid_renewal_months
               FROM {railviewer_assignments} a
               JOIN {railviewer_routes} r ON r.id = a.routeid
              WHERE a.userid = :userid
           ORDER BY r.name", ['userid' => $userid]);
        if (!$assignments) {
            return [];
        }

        $methods = $DB->get_records_menu('railviewer_methods', null, '', 'id, name');
        $events = [];
        // Bestätigte Fahrten (Selbst-/Mitfahren, auch per Schnittstelle gemeldete).
        foreach ($DB->get_records('railviewer_rides', ['userid' => $userid, 'status' => 'confirmed'], 'ridedate ASC') as $ride) {
            $events[$ride->assignmentid][] = [
                'time' => (int) $ride->ridedate,
                'label' => format_string($methods[$ride->methodid] ?? get_string('ride', 'local_railvieweradmin')),
                'source' => ($ride->source ?? 'app') === 'api' ? 'api' : 'ride',
                'detail' => (string) $ride->trainnumber,
            ];
        }
        // Videodurchläufe (Marker sectionid = -1 je vollständigem Durchlauf).
        foreach ($DB->get_records('railviewer_views', ['userid' => $userid, 'sectionid' => -1], 'timemodified ASC') as $v) {
            $events[$v->assignmentid][] = [
                'time' => (int) $v->timemodified,
                'label' => get_string('method_video', 'local_railvieweradmin'),
                'source' => 'video',
                'detail' => '',
            ];
        }

        $rows = [];
        foreach ($assignments as $a) {
            $list = $events[$a->id] ?? [];
            usort($list, function($x, $y) {
                return $x['time'] <=> $y['time'];
            });
            $rules = self::rules($a);
            $completed = !empty($a->completedtime) ? (int) $a->completedtime
                : (!empty($a->waived) && !empty($a->waivedtime) ? (int) $a->waivedtime : null);
            $calc = self::compute($completed, array_column($list, 'time'), $rules, $now);
            $rows[] = $calc + [
                'assignmentid' => (int) $a->id, 'routeid' => (int) $a->routeid, 'routename' => $a->routename,
                'direction' => $a->direction, 'pairedrouteid' => $a->pairedrouteid, 'completedtime' => $completed,
                'rules' => $rules, 'events' => array_reverse($list),
            ];
        }
        return $rows;
    }

    /** Anzeigename und CSS-Klasse eines Status. */
    public static function status_label(string $status): array {
        $map = [
            self::STATUS_NOTACQUIRED => ['knowledge_status_notacquired', 'badge-secondary'],
            self::STATUS_VALID => ['knowledge_status_valid', 'badge-success'],
            self::STATUS_EXPIRING => ['knowledge_status_expiring', 'badge-warning'],
            self::STATUS_EXPIRED => ['knowledge_status_expired', 'badge-danger'],
            self::STATUS_NOEXPIRY => ['knowledge_status_noexpiry', 'badge-info'],
        ];
        [$string, $class] = $map[$status] ?? $map[self::STATUS_NOTACQUIRED];
        return ['label' => get_string($string, 'local_railvieweradmin'), 'class' => $class];
    }

    /**
     * Tabelle der Streckenkenntnis eines Nutzers (für Lernende und Administratoren).
     *
     * @param array[] $rows Ergebnis von for_user()
     * @return string HTML
     */
    public static function render_table(array $rows): string {
        if (!$rows) {
            return \html_writer::div(get_string('knowledge_none', 'local_railvieweradmin'), 'alert alert-info');
        }
        $datefmt = get_string('strftimedatefullshort', 'langconfig');
        $table = new \html_table();
        $table->attributes['class'] = 'generaltable table-sm railviewer-compact';
        $table->head = [
            get_string('route', 'local_railvieweradmin'),
            get_string('knowledge_acquired', 'local_railvieweradmin'),
            get_string('knowledge_history', 'local_railvieweradmin'),
            get_string('knowledge_expires', 'local_railvieweradmin'),
            get_string('knowledge_status', 'local_railvieweradmin'),
        ];
        foreach ($rows as $r) {
            $routelabel = format_string($r['routename']);
            if (!empty($r['pairedrouteid']) && !empty($r['direction'])) {
                $routelabel = get_string('direction_' . $r['direction'], 'local_railvieweradmin') . ': ' . $routelabel;
            }
            $history = [];
            foreach (array_slice($r['events'], 0, 5) as $e) {
                $history[] = \html_writer::span(userdate($e['time'], $datefmt), 'text-nowrap') . ' – ' . s($e['label'])
                    . ($e['detail'] !== '' ? ' (' . s($e['detail']) . ')' : '')
                    . ($e['source'] === 'api' ? ' ' . \html_writer::span('API', 'badge badge-light') : '');
            }
            if (count($r['events']) > 5) {
                $history[] = \html_writer::span(get_string('knowledge_more', 'local_railvieweradmin', count($r['events']) - 5), 'text-muted');
            }
            $status = self::status_label($r['status']);
            if (!empty($r['lost'])) {
                $status['label'] = get_string('knowledge_status_relearn', 'local_railvieweradmin');
            }
            $expires = '–';
            if ($r['expires']) {
                $expires = \html_writer::span(userdate($r['expires'], $datefmt), 'text-nowrap font-weight-bold');
                if ($r['daysleft'] !== null) {
                    $expires .= '<br>' . \html_writer::span($r['daysleft'] >= 0
                        ? get_string('knowledge_days_left', 'local_railvieweradmin', $r['daysleft'])
                        : get_string('knowledge_days_over', 'local_railvieweradmin', abs($r['daysleft'])), 'small text-muted');
                }
            }
            $rulehint = $r['rules']['initial'] > 0
                ? get_string('knowledge_rules', 'local_railvieweradmin', (object) ['initial' => $r['rules']['initial'], 'renewal' => $r['rules']['renewal']])
                : '';
            $table->data[] = [
                $routelabel . ($rulehint !== '' ? '<br>' . \html_writer::span($rulehint, 'small text-muted') : ''),
                $r['acquired'] ? userdate($r['acquired'], $datefmt) : '–',
                $history ? implode('<br>', $history) : '–',
                $expires,
                \html_writer::span($status['label'], 'badge ' . $status['class']),
            ];
        }
        return \html_writer::table($table);
    }
}
