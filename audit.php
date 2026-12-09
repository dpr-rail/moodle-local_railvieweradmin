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

// Audit-Log: wer hat wann was geändert?
//  - Reiter "Änderungen": Stammdaten, Zuweisungen, Fahrpläne, Imports, Rollen (Tabelle railviewer_audit,
//    siehe classes/audit.php; ob und was protokolliert wird, steuert der Plugin-Administrator in den Einstellungen).
//  - Reiter "Einstellungen": Änderungen an den Plugin-Einstellungen aus Moodles eigenem config_log.
require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
require_login();

$context = context_system::instance();
require_capability('local/railvieweradmin:viewaudit', $context);

global $DB;

$view = optional_param('view', 'changes', PARAM_ALPHA) === 'settings' ? 'settings' : 'changes';
$q = optional_param('q', '', PARAM_TEXT);
$type = optional_param('type', '', PARAM_ALPHANUMEXT);
$actionfilter = optional_param('actionfilter', '', PARAM_ALPHANUMEXT);
$from = optional_param('from', '', PARAM_RAW);
$to = optional_param('to', '', PARAM_RAW);
$page = optional_param('page', 0, PARAM_INT);
$download = optional_param('download', 0, PARAM_INT);
$perpage = 50;

$url = new moodle_url('/local/railvieweradmin/audit.php', ['view' => $view, 'q' => $q, 'type' => $type,
    'actionfilter' => $actionfilter, 'from' => $from, 'to' => $to]);

// Datumsfilter (YYYY-MM-DD, Serverzeitzone).
$fromts = preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? strtotime($from . ' 00:00:00') : 0;
$tots = preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) ? strtotime($to . ' 23:59:59') : 0;

/** Sprachstring mit Rückfall auf den Rohwert (für Aktionen/Objekttypen). */
$label = function(string $prefix, string $key): string {
    $id = $prefix . $key;
    return get_string_manager()->string_exists($id, 'local_railvieweradmin') ? get_string($id, 'local_railvieweradmin') : $key;
};
/** Werte geheimer Einstellungen (Passwörter, Schlüssel, Token) nie im Klartext anzeigen. */
$issecret = function(string $name): bool {
    return (bool) preg_match(\local_railvieweradmin\audit::SECRET_PATTERN, $name);
};
$shorten = function(?string $value): string {
    if ($value === null) {
        return '–';
    }
    if ($value === '') {
        return '(leer)';
    }
    return \core_text::strlen($value) > 120 ? \core_text::substr($value, 0, 120) . '…' : $value;
};
$settingvalue = function(string $name, $value) use ($issecret, $shorten): string {
    if ($value !== null && $value !== '' && $issecret($name)) {
        return '********';
    }
    return $shorten($value);
};
/** Details (JSON aus dem Audit-Log) als lesbaren Text, "feld: alt → neu" bzw. "feld: wert". */
$renderdetails = function(?string $details) use ($shorten): string {
    if ($details === null || $details === '') {
        return '';
    }
    $data = json_decode($details, true);
    if (!is_array($data)) {
        return s($details);
    }
    $lines = [];
    foreach ($data as $field => $value) {
        if (is_array($value) && count($value) === 2 && array_key_exists(0, $value) && array_key_exists(1, $value)) {
            $lines[] = html_writer::tag('code', s($field)) . ': ' . html_writer::span(s($shorten($value[0] === null ? null : (string) $value[0])), 'text-muted')
                . ' → ' . html_writer::span(s($shorten($value[1] === null ? null : (string) $value[1])));
        } else {
            $lines[] = html_writer::tag('code', s($field)) . ': ' . s(is_scalar($value) ? $shorten((string) $value) : json_encode($value, JSON_UNESCAPED_UNICODE));
        }
    }
    return implode('<br>', $lines);
};

// ---- Datenquelle je Reiter ------------------------------------------------------------------
$params = [];
$where = [];
if ($view === 'settings') {
    $where[] = "cl.plugin IN ('local_railvieweradmin', 'mod_railviewer')";
    $textfields = ['cl.name'];
    $timefield = 'cl.timemodified';
    $userfield = 'cl.userid';
    $fromsql = "FROM {config_log} cl LEFT JOIN {user} u ON u.id = cl.userid";
    $select = "SELECT cl.id, cl.userid, cl.timemodified AS timecreated, cl.plugin, cl.name, cl.value, cl.oldvalue, u.firstname, u.lastname";
    $order = "ORDER BY cl.timemodified DESC, cl.id DESC";
} else {
    $textfields = ['a.objectname', 'a.details'];
    $timefield = 'a.timecreated';
    $fromsql = "FROM {railviewer_audit} a LEFT JOIN {user} u ON u.id = a.userid";
    $select = "SELECT a.id, a.timecreated, a.userid, a.ip, a.action, a.objecttype, a.objectid, a.objectname, a.details, u.firstname, u.lastname";
    $order = "ORDER BY a.timecreated DESC, a.id DESC";
    if ($type !== '') {
        $where[] = 'a.objecttype = :type';
        $params['type'] = $type;
    }
    if ($actionfilter !== '') {
        $where[] = 'a.action = :actionfilter';
        $params['actionfilter'] = $actionfilter;
    }
}
if ($q !== '') {
    $like = '%' . $DB->sql_like_escape($q) . '%';
    $parts = [];
    foreach ($textfields as $i => $field) {
        $parts[] = $DB->sql_like($field, ':qt' . $i, false, false);
        $params['qt' . $i] = $like;
    }
    $parts[] = $DB->sql_like('u.lastname', ':qu1', false, false);
    $parts[] = $DB->sql_like('u.firstname', ':qu2', false, false);
    $params['qu1'] = $like;
    $params['qu2'] = $like;
    $where[] = '(' . implode(' OR ', $parts) . ')';
}
if ($fromts) {
    $where[] = "$timefield >= :fromts";
    $params['fromts'] = $fromts;
}
if ($tots) {
    $where[] = "$timefield <= :tots";
    $params['tots'] = $tots;
}
$wheresql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$whoname = function($r): string {
    if (empty($r->userid)) {
        return get_string('audit_system', 'local_railvieweradmin');
    }
    $who = trim(($r->firstname ?? '') . ' ' . ($r->lastname ?? ''));
    return $who !== '' ? $who : '#' . $r->userid;
};

// ---- CSV-Export -----------------------------------------------------------------------------
if ($download) {
    require_sesskey();
    $rows = $DB->get_recordset_sql("$select $fromsql $wheresql $order", $params);
    $export = new \csv_export_writer();
    // Alle Zellen gegen Formel-Einschleusung absichern (Objektnamen und Details sind frei eingegebener Text).
    $adddata = function(array $cells) use ($export) {
        $export->add_data(array_map('local_railvieweradmin_csv_safe', $cells));
    };
    $export->set_filename('railviewer_audit_' . $view . '_' . date('Ymd'));
    if ($view === 'settings') {
        $adddata([get_string('audit_time', 'local_railvieweradmin'), get_string('audit_user', 'local_railvieweradmin'),
            get_string('audit_plugin', 'local_railvieweradmin'), get_string('audit_setting', 'local_railvieweradmin'),
            get_string('audit_old', 'local_railvieweradmin'), get_string('audit_new', 'local_railvieweradmin')]);
        foreach ($rows as $r) {
            $adddata([userdate($r->timecreated), $whoname($r), $r->plugin, $r->name,
                $settingvalue($r->name, $r->oldvalue), $settingvalue($r->name, $r->value)]);
        }
    } else {
        $adddata([get_string('audit_time', 'local_railvieweradmin'), get_string('audit_user', 'local_railvieweradmin'),
            get_string('audit_action', 'local_railvieweradmin'), get_string('audit_object', 'local_railvieweradmin'),
            get_string('audit_name', 'local_railvieweradmin'), 'ID', get_string('audit_details', 'local_railvieweradmin'), 'IP']);
        foreach ($rows as $r) {
            $adddata([userdate($r->timecreated), $whoname($r), $label('audit_action_', $r->action),
                $label('audit_type_', $r->objecttype), $r->objectname, $r->objectid, (string) $r->details, $r->ip]);
        }
    }
    $rows->close();
    $export->download_file();
    exit;
}

$PAGE->set_context($context);
$PAGE->set_url($url);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('audit_title', 'local_railvieweradmin'));
$PAGE->set_heading(get_string('audit_title', 'local_railvieweradmin'));
$PAGE->navbar->add(get_string('adminpagetitle', 'local_railvieweradmin'), new moodle_url('/local/railvieweradmin/index.php'));
$PAGE->navbar->add(get_string('audit_title', 'local_railvieweradmin'));

$total = $DB->count_records_sql("SELECT COUNT(1) $fromsql $wheresql", $params);
$rows = $DB->get_records_sql("$select $fromsql $wheresql $order", $params, $page * $perpage, $perpage);

echo $OUTPUT->header();

// Reiter.
echo html_writer::start_tag('ul', ['class' => 'nav nav-tabs mb-3']);
foreach (['changes' => 'audit_tab_changes', 'settings' => 'audit_tab_settings'] as $key => $stringid) {
    echo html_writer::tag('li', html_writer::link(new moodle_url('/local/railvieweradmin/audit.php', ['view' => $key]),
        get_string($stringid, 'local_railvieweradmin'), ['class' => 'nav-link' . ($view === $key ? ' active' : '')]), ['class' => 'nav-item']);
}
echo html_writer::end_tag('ul');

if ($view === 'changes' && !\local_railvieweradmin\audit::enabled()) {
    echo $OUTPUT->notification(get_string('audit_disabled_notice', 'local_railvieweradmin'), 'warning');
}
echo html_writer::tag('p', get_string($view === 'settings' ? 'audit_desc' : 'audit_desc_changes', 'local_railvieweradmin'), ['class' => 'text-muted']);

// Filter.
echo html_writer::start_tag('form', ['method' => 'get', 'action' => (new moodle_url('/local/railvieweradmin/audit.php'))->out(false),
    'class' => 'form-inline mb-3', 'style' => 'gap:.5rem;flex-wrap:wrap']);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'view', 'value' => $view]);
echo html_writer::empty_tag('input', ['type' => 'search', 'name' => 'q', 'value' => $q, 'class' => 'form-control',
    'placeholder' => get_string('audit_filter_placeholder', 'local_railvieweradmin'),
    'aria-label' => get_string('audit_filter_placeholder', 'local_railvieweradmin'), 'autocomplete' => 'off']);
if ($view === 'changes') {
    $typeoptions = ['' => get_string('audit_all_types', 'local_railvieweradmin')];
    foreach ($DB->get_fieldset_sql("SELECT DISTINCT objecttype FROM {railviewer_audit} ORDER BY objecttype") as $t) {
        $typeoptions[$t] = $label('audit_type_', $t);
    }
    echo html_writer::select($typeoptions, 'type', $type, false, ['class' => 'form-control', 'aria-label' => get_string('audit_object', 'local_railvieweradmin')]);
    $actionoptions = ['' => get_string('audit_all_actions', 'local_railvieweradmin')];
    foreach ($DB->get_fieldset_sql("SELECT DISTINCT action FROM {railviewer_audit} ORDER BY action") as $a) {
        $actionoptions[$a] = $label('audit_action_', $a);
    }
    echo html_writer::select($actionoptions, 'actionfilter', $actionfilter, false, ['class' => 'form-control', 'aria-label' => get_string('audit_action', 'local_railvieweradmin')]);
}
echo html_writer::empty_tag('input', ['type' => 'date', 'name' => 'from', 'value' => $from, 'class' => 'form-control',
    'aria-label' => get_string('audit_from', 'local_railvieweradmin'), 'autocomplete' => 'off']);
echo html_writer::empty_tag('input', ['type' => 'date', 'name' => 'to', 'value' => $to, 'class' => 'form-control',
    'aria-label' => get_string('audit_to', 'local_railvieweradmin'), 'autocomplete' => 'off']);
echo html_writer::tag('button', get_string('audit_filter', 'local_railvieweradmin'), ['type' => 'submit', 'class' => 'btn btn-primary']);
echo html_writer::link(new moodle_url($url, ['download' => 1, 'sesskey' => sesskey()]),
    get_string('export_csv', 'local_railvieweradmin'), ['class' => 'btn btn-secondary']);
echo html_writer::end_tag('form');

if (!$rows) {
    echo $OUTPUT->notification(get_string('audit_empty', 'local_railvieweradmin'), 'info');
} else {
    $table = new html_table();
    $table->attributes['class'] = 'generaltable table-sm railviewer-compact';
    foreach ($rows as $r) {
        $usercell = empty($r->userid) ? html_writer::span(s($whoname($r)), 'text-muted')
            : html_writer::link(new moodle_url('/user/profile.php', ['id' => $r->userid]), s($whoname($r)));
        $time = html_writer::span(userdate($r->timecreated, get_string('strftimedatetimeshort', 'langconfig')), 'text-nowrap');
        if ($view === 'settings') {
            $table->head = [get_string('audit_time', 'local_railvieweradmin'), get_string('audit_user', 'local_railvieweradmin'),
                get_string('audit_plugin', 'local_railvieweradmin'), get_string('audit_setting', 'local_railvieweradmin'),
                get_string('audit_old', 'local_railvieweradmin'), get_string('audit_new', 'local_railvieweradmin')];
            $table->data[] = [$time, $usercell, s(preg_replace('/^(local|mod)_/', '', $r->plugin)),
                html_writer::tag('code', s($r->name)),
                html_writer::span(s($settingvalue($r->name, $r->oldvalue)), 'text-muted', ['style' => 'word-break:break-all']),
                html_writer::span(s($settingvalue($r->name, $r->value)), '', ['style' => 'word-break:break-all'])];
        } else {
            $table->head = [get_string('audit_time', 'local_railvieweradmin'), get_string('audit_user', 'local_railvieweradmin'),
                get_string('audit_action', 'local_railvieweradmin'), get_string('audit_object', 'local_railvieweradmin'),
                get_string('audit_name', 'local_railvieweradmin'), get_string('audit_details', 'local_railvieweradmin')];
            $table->data[] = [$time, $usercell,
                html_writer::span(s($label('audit_action_', $r->action)), 'badge badge-secondary'),
                s($label('audit_type_', $r->objecttype)),
                s((string) $r->objectname) . ($r->objectid ? ' ' . html_writer::span('#' . (int) $r->objectid, 'text-muted small') : ''),
                html_writer::div($renderdetails($r->details), 'small', ['style' => 'word-break:break-word'])];
        }
    }
    echo html_writer::table($table);
    echo $OUTPUT->paging_bar($total, $page, $perpage, $url);
}
echo $OUTPUT->footer();
