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

// Sucht Betriebsstellen (Langname bzw. DS100-Kürzel) im Inhalt der gespeicherten EBuLa-Fahrpläne.
// Antwort: {"terms": {"<begriff>": [ebulaid, ...]}, "stops": {"<ebulaid>": ["Betriebsstelle", ...]}}
require_once(__DIR__ . '/../../../config.php');
require_once(__DIR__ . '/../lib.php');
require_login();
require_sesskey();
local_railvieweradmin_require_any(['local/railvieweradmin:editsections', 'local/railvieweradmin:editebula'], context_system::instance());

header('Content-Type: application/json');

global $DB;

$raw = optional_param('q', '', PARAM_TEXT);
$terms = array_slice(array_values(array_unique(array_filter(
    preg_split('/\s+/u', \core_text::strtolower(trim($raw))),
    function($t) {
        return \core_text::strlen($t) >= 2;
    }
))), 0, 4);

$result = ['terms' => (object) [], 'stops' => (object) []];
$byterm = [];
$stops = [];

foreach ($terms as $term) {
    $byterm[$term] = [];
    // Grobe Vorauswahl in der Datenbank (nur Zeilen, in denen der Text überhaupt vorkommt) ...
    $like = $DB->sql_like('xml', ':t', false, false);
    $rs = $DB->get_recordset_select('railviewer_ebulas', $like, ['t' => '%' . $DB->sql_like_escape($term) . '%'], 'id DESC', 'id, xml');
    foreach ($rs as $row) {
        // ... und genaue Prüfung nur auf Betriebsstellen-Zeilen (Langname bzw. ds100).
        $found = [];
        if (preg_match_all('/<BfplZeile\b[^>]*\btypeEntry="Betriebsstelle"[^>]*>\s*<Langname>([^<]*)<\/Langname>/u', $row->xml, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                $name = html_entity_decode($hit[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
                $ds100 = '';
                if (preg_match('/\bds100="([^"]*)"/', $hit[0], $d)) {
                    $ds100 = $d[1];
                }
                if (\core_text::strpos(\core_text::strtolower($name), $term) !== false
                        || ($ds100 !== '' && \core_text::strtolower($ds100) === $term)) {
                    $found[$name] = true;
                }
            }
        }
        if ($found) {
            $byterm[$term][] = (int) $row->id;
            $stops[$row->id] = array_values(array_unique(array_merge($stops[$row->id] ?? [], array_keys($found))));
        }
    }
    $rs->close();
}

foreach ($stops as $id => $names) {
    $stops[$id] = array_slice($names, 0, 6);
}
if ($byterm) {
    $result['terms'] = $byterm;
}
if ($stops) {
    $result['stops'] = $stops;
}
echo json_encode($result);
