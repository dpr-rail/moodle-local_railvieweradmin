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

// Zuordnung der vordefinierten Railviewer-Rollen zu Nutzern (Systemkontext).
require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
require_login();

$context = context_system::instance();
require_capability('local/railvieweradmin:assignroles', $context);

global $DB, $USER;

$self = new moodle_url('/local/railvieweradmin/role_assignments.php');
$definitions = \local_railvieweradmin\roles::definitions();

// Nur die vordefinierten Plugin-Rollen sind hier zuweisbar - keine beliebigen Moodle-Rollen.
$roles = [];
foreach (array_keys($definitions) as $shortname) {
    if ($role = $DB->get_record('role', ['shortname' => $shortname])) {
        $roles[$shortname] = $role;
    }
}

$action = optional_param('action', '', PARAM_ALPHA);
if ($action && data_submitted()) {
    require_sesskey();
    $roleid = required_param('roleid', PARAM_INT);
    $userid = required_param('userid', PARAM_INT);
    $role = null;
    foreach ($roles as $candidate) {
        if ((int) $candidate->id === $roleid) {
            $role = $candidate;
        }
    }
    if (!$role) {
        throw new moodle_exception('invalidparameter');
    }
    $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0], '*', MUST_EXIST);
    $a = (object) ['user' => fullname($user), 'role' => role_get_name($role, $context)];
    if ($action === 'assign') {
        role_assign($role->id, $user->id, $context->id);
        $msg = get_string('roleassign_assigned', 'local_railvieweradmin', $a);
    } else if ($action === 'unassign') {
        role_unassign($role->id, $user->id, $context->id);
        $msg = get_string('roleassign_unassigned', 'local_railvieweradmin', $a);
    } else {
        throw new moodle_exception('invalidparameter');
    }
    redirect($self, $msg, null, \core\output\notification::NOTIFY_SUCCESS);
}

$PAGE->set_context($context);
$PAGE->set_url($self);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('roleassign_title', 'local_railvieweradmin'));
$PAGE->set_heading(get_string('roleassign_title', 'local_railvieweradmin'));
$PAGE->navbar->add(get_string('adminpagetitle', 'local_railvieweradmin'), new moodle_url('/local/railvieweradmin/index.php'));
$PAGE->navbar->add(get_string('roleassign_title', 'local_railvieweradmin'));

echo $OUTPUT->header();
echo html_writer::tag('p', get_string('roleassign_desc', 'local_railvieweradmin'), ['class' => 'text-muted']);

if (count($roles) < count($definitions)) {
    echo $OUTPUT->notification(get_string('roleassign_missing', 'local_railvieweradmin'), 'warning');
}

$namefields = 'u.id, u.username, u.email, u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename';
foreach ($roles as $shortname => $role) {
    $caps = array_map(function($c) {
        return get_string('railvieweradmin:' . $c, 'local_railvieweradmin');
    }, $definitions[$shortname]);
    $members = get_role_users($role->id, $context, false, $namefields, 'u.lastname, u.firstname');

    echo html_writer::start_div('card mb-3', ['style' => 'max-width:960px']);
    echo html_writer::start_div('card-body');
    echo html_writer::tag('h3', s(role_get_name($role, $context)), ['class' => 'h5 card-title']);
    if (!empty($role->description)) {
        echo html_writer::tag('p', s($role->description), ['class' => 'mb-1']);
    }
    echo html_writer::tag('p', html_writer::tag('strong', get_string('roleassign_rights', 'local_railvieweradmin') . ': ')
        . s(implode('; ', $caps)), ['class' => 'small text-muted']);

    if ($members) {
        $table = new html_table();
        $table->attributes['class'] = 'generaltable table-sm railviewer-compact';
        $table->head = [get_string('audit_user', 'local_railvieweradmin'), get_string('username'), get_string('email'), ''];
        foreach ($members as $m) {
            $form = html_writer::start_tag('form', ['method' => 'post', 'action' => $self->out(false), 'class' => 'd-inline',
                'onsubmit' => 'return confirm(' . json_encode(get_string('roleassign_confirm_remove', 'local_railvieweradmin', fullname($m))) . ');']);
            $form .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
            $form .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'unassign']);
            $form .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'roleid', 'value' => $role->id]);
            $form .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'userid', 'value' => $m->id]);
            $form .= html_writer::tag('button', get_string('roleassign_remove', 'local_railvieweradmin'),
                ['type' => 'submit', 'class' => 'btn btn-sm btn-outline-danger']);
            $form .= html_writer::end_tag('form');
            $table->data[] = [
                html_writer::link(new moodle_url('/user/profile.php', ['id' => $m->id]), s(fullname($m))),
                s($m->username), s($m->email), $form,
            ];
        }
        echo html_writer::table($table);
    } else {
        echo html_writer::tag('p', get_string('roleassign_nobody', 'local_railvieweradmin'), ['class' => 'text-muted']);
    }

    // Nutzer hinzufügen: Tippsuche, Auswahl setzt die userid, danach "Zuordnen".
    $key = 'ra-' . $role->id;
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => $self->out(false), 'class' => 'mt-2',
        'data-roleform' => $key]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'assign']);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'roleid', 'value' => $role->id]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'userid', 'value' => '', 'data-role' => 'userid']);
    echo html_writer::empty_tag('input', ['type' => 'text', 'class' => 'form-control', 'style' => 'max-width:30em',
        'id' => $key . '-q', 'data-role' => 'q', 'autocomplete' => 'off',
        'placeholder' => get_string('ride_trainer_placeholder', 'local_railvieweradmin'),
        'aria-label' => get_string('roleassign_add_label', 'local_railvieweradmin')]);
    echo html_writer::div('', 'list-group', ['data-role' => 'results', 'style' => 'max-width:30em']);
    echo html_writer::tag('button', get_string('roleassign_add', 'local_railvieweradmin'),
        ['type' => 'submit', 'class' => 'btn btn-primary mt-2', 'data-role' => 'submit', 'disabled' => 'disabled']);
    echo html_writer::end_tag('form');
    echo html_writer::end_div();
    echo html_writer::end_div();
}

$searchurl = json_encode((new moodle_url('/local/railvieweradmin/ajax/search_role_users.php'))->out(false));
$sesskeyjs = json_encode(sesskey());
$PAGE->requires->js_init_code("
(function() {
    var searchurl = {$searchurl}, sesskey = {$sesskeyjs};
    Array.prototype.forEach.call(document.querySelectorAll('form[data-roleform]'), function(form) {
        var q = form.querySelector('[data-role=q]'), box = form.querySelector('[data-role=results]');
        var uid = form.querySelector('[data-role=userid]'), btn = form.querySelector('[data-role=submit]');
        var timer = null, seq = 0;
        q.addEventListener('input', function() {
            uid.value = ''; btn.disabled = true;
            clearTimeout(timer);
            var term = q.value.trim();
            if (term.length < 2) { box.textContent = ''; return; }
            timer = setTimeout(function() {
                var mine = ++seq;
                fetch(searchurl + '?sesskey=' + encodeURIComponent(sesskey) + '&q=' + encodeURIComponent(term), {credentials: 'same-origin'})
                    .then(function(r) { return r.json(); })
                    .then(function(list) {
                        if (mine !== seq) { return; }
                        box.textContent = '';
                        list.forEach(function(u) {
                            var a = document.createElement('a');
                            a.href = '#'; a.className = 'list-group-item list-group-item-action'; a.textContent = u.name;
                            a.addEventListener('click', function(e) {
                                e.preventDefault();
                                uid.value = u.id; q.value = u.name; box.textContent = ''; btn.disabled = false;
                            });
                            box.appendChild(a);
                        });
                    });
            }, 250);
        });
        form.addEventListener('submit', function(e) { if (!uid.value) { e.preventDefault(); } });
    });
})();");

echo $OUTPUT->footer();
