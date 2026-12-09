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
 * Event-Observer: stellt für jedes Fortschritts-Event einen Webhook-Aufruf in die Queue.
 *
 * @package local_railvieweradmin
 */
class observer {

    public static function progress_event(\core\event\base $event) {
        global $DB;

        // Soll/Ist-Abschlussbericht per Mail, sobald der gesamte Auftrag erledigt ist.
        if ($event instanceof \local_railvieweradmin\event\all_routes_completed
                && \local_railvieweradmin\learning::enabled()
                && !empty(get_config('local_railvieweradmin', 'compliance_mail_enabled'))
                && !$DB->record_exists('railviewer_compliance_mail', ['userid' => $event->relateduserid])) {
            $mailtask = new \local_railvieweradmin\task\send_compliance_mail();
            $mailtask->set_custom_data(['userid' => (int) $event->relateduserid]);
            \core\task\manager::queue_adhoc_task($mailtask);
        }

        $url = trim((string) get_config('local_railvieweradmin', 'webhook_url'));
        if ($url === '') {
            return;
        }

        $user = $DB->get_record('user', ['id' => $event->relateduserid], 'id, username, idnumber');
        $payload = [
            'event' => $event->eventname,
            'timestamp' => $event->timecreated,
            'user' => $user ? [
                'id' => (int) $user->id,
                'username' => $user->username,
                'idnumber' => $user->idnumber,
            ] : ['id' => (int) $event->relateduserid],
            'data' => $event->other,
        ];
        if ($event->objectid) {
            $payload['assignmentid'] = (int) $event->objectid;
        }

        $task = new \local_railvieweradmin\task\send_webhook();
        $task->set_custom_data($payload);
        \core\task\manager::queue_adhoc_task($task);
    }

    /**
     * Beim Löschen eines Nutzers dessen Lernfahrten, Unterschriften, Erklärungen und
     * Zuweisungs-Nebendaten entfernen; bei ihm offene Bestätigungen anderer werden abgelehnt.
     */
    public static function user_deleted(\core\event\user_deleted $event) {
        global $DB;
        $userid = (int) $event->objectid;
        $fs = get_file_storage();
        $contextid = \context_system::instance()->id;
        foreach ($DB->get_fieldset_select('railviewer_rides', 'id', 'userid = ?', [$userid]) as $rideid) {
            $fs->delete_area_files($contextid, 'local_railvieweradmin', 'ridesignature', $rideid);
            $DB->delete_records('railviewer_ride_sections', ['rideid' => $rideid]);
        }
        $DB->delete_records('railviewer_rides', ['userid' => $userid]);
        $DB->set_field_select('railviewer_rides', 'status', 'rejected', "trainerid = ? AND status = 'pending'", [$userid]);
        foreach ($DB->get_fieldset_select('railviewer_assignments', 'id', 'userid = ?', [$userid]) as $aid) {
            $DB->delete_records('railviewer_assignment_req', ['assignmentid' => $aid]);
            $DB->delete_records('railviewer_assignment_subst', ['assignmentid' => $aid]);
        }
        $DB->delete_records('railviewer_declarations', ['userid' => $userid]);
        $DB->delete_records('railviewer_user_einsatz', ['userid' => $userid]);
        $DB->delete_records('railviewer_compliance_mail', ['userid' => $userid]);
    }

    // ---- Audit-Log: Railviewer-Rollen ---------------------------------------------------------

    /** Kurzname der Rolle, falls es eine vordefinierte Railviewer-Rolle ist, sonst null. */
    private static function railviewer_role(int $roleid): ?\stdClass {
        global $DB;
        $role = $DB->get_record('role', ['id' => $roleid], 'id, shortname, name');
        return ($role && strpos($role->shortname, 'railviewer_') === 0) ? $role : null;
    }

    public static function role_assigned(\core\event\role_assigned $event) {
        self::log_role_event($event, 'assign');
    }

    public static function role_unassigned(\core\event\role_unassigned $event) {
        self::log_role_event($event, 'unassign');
    }

    private static function log_role_event(\core\event\base $event, string $action) {
        global $DB;
        $role = self::railviewer_role((int) $event->objectid);
        if (!$role) {
            return;
        }
        $user = $DB->get_record('user', ['id' => $event->relateduserid]);
        $target = $user ? fullname($user) . ' (#' . $user->id . ')' : '#' . $event->relateduserid;
        \local_railvieweradmin\audit::log($action, 'role', (int) $role->id, $role->shortname,
            ['user' => $target, 'userid' => (int) $event->relateduserid], (int) $event->userid);
    }

    public static function role_capabilities_updated(\core\event\role_capabilities_updated $event) {
        $role = self::railviewer_role((int) $event->objectid);
        if ($role) {
            \local_railvieweradmin\audit::log('update', 'role_capabilities', (int) $role->id, $role->shortname,
                'Rechte der Rolle geändert', (int) $event->userid);
        }
    }
}
