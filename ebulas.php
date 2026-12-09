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

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
require_login();

$context = context_system::instance();
local_railvieweradmin_require_any(['local/railvieweradmin:editsections', 'local/railvieweradmin:editebula'], $context);

$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/railvieweradmin/ebulas.php'));
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('ebula_timetables', 'local_railvieweradmin'));
$PAGE->set_heading(get_string('ebula_timetables', 'local_railvieweradmin'));
$PAGE->navbar->add(get_string('adminpagetitle', 'local_railvieweradmin'), new moodle_url('/local/railvieweradmin/index.php'));
$PAGE->navbar->add(get_string('ebula_timetables', 'local_railvieweradmin'));

global $DB, $CFG;

// Formularverarbeitung
$trainnumber = optional_param('trainnumber', '', PARAM_INT);
$date = optional_param('date', '', PARAM_RAW); // ISO: YYYY-MM-DD
$downloaded = false;
$errors = [];

if (optional_param('submit', '', PARAM_TEXT)) {
    // POST + sesskey: als GET-Formular löste jedes Neuladen (F5) der Ergebnisseite den Abruf
    // erneut aus und legte den Fahrplan nochmals an.
    require_sesskey();
    if (empty($trainnumber)) {
        $errors[] = get_string('train_number_cannot_be_empty', 'local_railvieweradmin');
    } elseif (strlen((string)$trainnumber) > 5) {
        $errors[] = get_string('train_number_max_5_digits', 'local_railvieweradmin');
    }

    if (empty($date)) {
        //$errors[] = get_string('date_cannot_be_empty', 'local_railvieweradmin');
    } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        $errors[] = get_string('date_format_yyyy_mm_dd', 'local_railvieweradmin');
    }

    if (empty($errors)) {
        // Authentifizierungsdaten
        $apiurl = get_config('local_railvieweradmin', 'ebula_api_url');
        $apiuser = get_config('local_railvieweradmin', 'ebula_api_user');
        $apipass = get_config('local_railvieweradmin', 'ebula_api_password');
        $apikey = get_config('local_railvieweradmin', 'ebula_api_key');
        
        $params=[];
        // Query-Parameter aufbauen
        if (empty($date)) {
            $params = [
                'train-number' => $trainnumber,
            ];
        } else {
            $params = [
                'train-number' => $trainnumber,
                'date' => $date,
            ];
        }
        
        // Dritter Parameter '&' erzwungen: Moodle setzt in lib/setup.php bewusst
        // ini_set('arg_separator.output', '&amp;') (historische XHTML-Absicherung), worauf sich
        // http_build_query() standardmäßig stützt - für eine echte HTTP-Anfrage ungültig. Ohne
        // diesen Fix sah die API bei gleichzeitig gesetzter Zugnummer UND Datum nur einen
        // einzigen, kaputten "train-number"-Parameter statt zwei getrennter Filter.
        $query = http_build_query($params, '', '&');
        $fullurl = $apiurl . '?' . $query;

        // Header + Auth
        $headers = [
            'Accept: application/zip',
            'apikey: ' . $apikey,  // API Key im Header
        ];

        // cURL mit Basic Auth + API Key
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $fullurl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERPWD => "$apiuser:$apipass", // Basic Auth
            CURLOPT_TIMEOUT => 20,
        ]);
        $zipdata = curl_exec($curl);
        $httpcode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        if ($httpcode === 200 && $zipdata) {
            $tmpbase = tempnam(sys_get_temp_dir(), 'ebula_');
            $tmpzip = $tmpbase . '.zip';
            @unlink($tmpbase); // tempnam() legt die Datei ohne Endung bereits an
            file_put_contents($tmpzip, $zipdata);
            $zip = new ZipArchive();
            if ($zip->open($tmpzip) === true) {
                ini_set('memory_limit', '512M');
                libxml_use_internal_errors(true);

                // Die EBuLa-API liefert denselben Buchfahrplan im ZIP in mehreren Schema-Versionen
                // (z.B. buchfahrplan/schemes/1.2 UND 1.3) als getrennte XML-Dateien. Das waren die
                // "doppelt gespeicherten" Fahrpläne. Pro Fahrplan (Zugnummer + Auswahlstring +
                // Fahrplanart) wird deshalb nur die Datei mit der höchsten Schema-Version behalten.
                $candidates = [];
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $filename = $zip->getNameIndex($i);
                    // Verzeichniseinträge und Nicht-XML-Dateien im ZIP überspringen
                    if (substr($filename, -1) === '/' || strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'xml') {
                        continue;
                    }
                    $content = $zip->getFromIndex($i);
                    $xmlobj = simplexml_load_string($content, 'SimpleXMLElement', LIBXML_NONET);

                    $version = '0';
                    if ($xmlobj !== false) {
                        $xmlcontent = $xmlobj->asXML();
                        $ns = $xmlobj->getNamespaces(true)[''] ?? '';
                        if (preg_match('#/schemes/([\d.]+)$#', $ns, $m)) {
                            $version = $m[1];
                        }
                        $xmlobj->registerXPathNamespace('ns', $ns);
                        $bfp = $xmlobj->xpath('//ns:Buchfahrplan');
                        $groupkey = $bfp ? ($bfp[0]['zugNr'] . '|' . $bfp[0]['auswahlstring'] . '|' . $bfp[0]['fahrplanart'])
                            : 'file:' . $filename;
                    } else {
                        $xmlcontent = json_encode([
                            'error' => 'Invalid XML',
                            'filename' => $filename,
                            'libxml_errors' => libxml_get_errors()
                        ]);
                        libxml_clear_errors();
                        $groupkey = 'file:' . $filename;
                    }
                    unset($xmlobj, $content);

                    if (!isset($candidates[$groupkey]) || version_compare($version, $candidates[$groupkey]['version'], '>')) {
                        $candidates[$groupkey] = ['version' => $version, 'xml' => $xmlcontent];
                    }
                }

                foreach ($candidates as $candidate) {
                    // Schon identisch gespeicherten Fahrplan (früherer Abruf) nicht erneut anlegen.
                    if ($DB->record_exists_select('railviewer_ebulas', $DB->sql_compare_text('xml') . ' = ' .
                            $DB->sql_compare_text('?', 32768), [$candidate['xml']])) {
                        continue;
                    }
                    $record = new stdClass();
                    $record->xml = $candidate['xml'];
                    $record->created_at = time();
                    $newebulaid = $DB->insert_record('railviewer_ebulas', $record);
                    \local_railvieweradmin\audit::log('fetch', 'ebula', (int) $newebulaid, local_railvieweradmin_ebula_label((int) $newebulaid),
                        ['train-number' => (string) $trainnumber, 'date' => (string) $date]);
                }
                $zip->close();
                unlink($tmpzip);
                // Post/Redirect/Get: verhindert erneutes Absenden beim Neuladen der Seite.
                redirect($PAGE->url, get_string('ebula_data_imported_successfully', 'local_railvieweradmin'),
                    null, \core\output\notification::NOTIFY_SUCCESS);
            } else {
                @unlink($tmpzip);
                $errors[] = get_string('zip_could_not_be_extracted', 'local_railvieweradmin');
            }
        } else {
            $message = get_string('error_retrieving_data_http_code', 'local_railvieweradmin') . " $httpcode – $error";

            // Bei einer Fehlerantwort (4xx/5xx) steckt in $zipdata der Antwort-Body der API
            // (z.B. eine konkrete Fehlermeldung wie "API-Key expired") statt der ZIP-Daten.
            // Den bislang verworfenen Body gekürzt und escaped mit anzeigen, damit man nicht
            // nur den nackten HTTP-Code sieht.
            if (!empty($zipdata)) {
                $bodytext = trim(strip_tags($zipdata));
                if ($bodytext !== '') {
                    if (function_exists('mb_strimwidth')) {
                        $bodytext = mb_strimwidth($bodytext, 0, 500, '…');
                    } else {
                        $bodytext = strlen($bodytext) > 500 ? substr($bodytext, 0, 500) . '…' : $bodytext;
                    }
                    $message .= html_writer::empty_tag('br')
                        . html_writer::tag('small', get_string('error_retrieving_data_response', 'local_railvieweradmin')
                            . ' ' . s($bodytext));
                }
            }

            $errors[] = $message;
        }
    }
}

// Formular
// Header erst nach der Verarbeitung ausgeben, damit redirect() sauber weiterleiten kann.
echo $OUTPUT->header();
echo html_writer::tag('h2', get_string('retrieve_ebula_timetables', 'local_railvieweradmin'));

if (!empty($errors)) {
    echo html_writer::div(implode('<br>', $errors), 'alert alert-danger');
}

if ($downloaded) {
    echo html_writer::div(get_string('ebula_data_imported_successfully', 'local_railvieweradmin'), 'alert alert-success');
}

echo html_writer::start_tag('form', ['method' => 'post', 'action' => $PAGE->url]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
echo html_writer::start_tag('div', ['class' => 'form-group']);
echo html_writer::label(get_string('train_number_max_5_digits_label', 'local_railvieweradmin'), 'trainnumber');
echo html_writer::empty_tag('input', [
    'type' => 'number',
    'name' => 'trainnumber',
    'id' => 'trainnumber',
    'value' => $trainnumber,
    'class' => 'form-control',
    'maxlength' => 5,
    'required' => 'required',
]);
echo html_writer::end_tag('div');

echo html_writer::start_tag('div', ['class' => 'form-group']);
echo html_writer::label(get_string('date_yyyy_mm_dd', 'local_railvieweradmin'), 'date');
echo html_writer::empty_tag('input', [
    'type' => 'date',
    'name' => 'date',
    'id' => 'date',
    'value' => $date,
    'class' => 'form-control',
]);
echo html_writer::end_tag('div');

echo html_writer::empty_tag('input', ['type' => 'submit', 'name' => 'submit', 'value' => get_string('retrieve', 'local_railvieweradmin'), 'class' => 'btn btn-primary']);
echo html_writer::end_tag('form');

// Vorhandene anzeigen
echo html_writer::tag('hr', '');
echo html_writer::tag('h3', get_string('saved_entries', 'local_railvieweradmin'));

// Nur Kopf des XML laden (Buchfahrplan-Attribute stehen ganz am Anfang) - das komplette XML
// einer Zeile ist mehrere MB groß und wurde bisher für jede Zeile vollständig geparst.
$ebulas = $DB->get_records_sql(
    "SELECT id, created_at, " . $DB->sql_substr('xml', 1, 4000) . " AS xmlhead
       FROM {railviewer_ebulas}
   ORDER BY id DESC"
);

// Welche Abschnitte nutzen einen aus einem Roh-Fahrplan stammenden Ausschnitt
// (railviewer_ebula_section.ebulaid)? Ältere Zuweisungen haben ebulaid = NULL.
$linkedsectionsbyebula = [];
if (!empty($ebulas)) {
    $links = $DB->get_records_sql("
        SELECT es.id AS linkid, es.ebulaid, s.id AS sectionid, s.name AS sectionname
          FROM {railviewer_ebula_section} es
          JOIN {railviewer_sections} s ON s.id = es.sectionid
         WHERE es.ebulaid IS NOT NULL
    ");
    foreach ($links as $link) {
        $linkedsectionsbyebula[$link->ebulaid][] = $link;
    }
}

/** Liest ein Attribut des Buchfahrplan-Elements aus dem XML-Kopf. */
$bfpattr = function(string $head, string $name): string {
    if (preg_match('/<(?:[A-Za-z0-9_]+:)?Buchfahrplan\s[^>]*?\b' . preg_quote($name, '/') . '="([^"]*)"/u', $head, $m)) {
        return html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
    return '';
};

$candelete = has_capability('local/railvieweradmin:deletesections', $context);
$isadmin = has_capability('local/railvieweradmin:bulkdelete', $context);

if (empty($ebulas)) {
    echo html_writer::div(get_string('no_ebula_data_saved_yet', 'local_railvieweradmin'), 'alert alert-info');
} else {
    echo html_writer::start_div('d-flex align-items-center mb-2', ['style' => 'gap:.75rem;flex-wrap:wrap']);
    echo html_writer::empty_tag('input', [
        'type' => 'search', 'id' => 'ebula-filter', 'class' => 'form-control', 'style' => 'max-width:24rem',
        'placeholder' => get_string('ebula_filter_placeholder', 'local_railvieweradmin'),
        'aria-label' => get_string('ebula_filter_placeholder', 'local_railvieweradmin'), 'autocomplete' => 'off',
    ]);
    echo html_writer::span('', 'text-muted', ['id' => 'ebula-filter-count']);
    if ($isadmin) {
        echo html_writer::tag('button', get_string('ebula_bulk_delete', 'local_railvieweradmin'), [
            'type' => 'submit', 'form' => 'ebula-bulk', 'id' => 'ebula-bulk-delete',
            'class' => 'btn btn-sm btn-danger ml-auto', 'disabled' => 'disabled',
        ]);
    }
    echo html_writer::end_div();

    if ($isadmin) {
        echo html_writer::start_tag('form', ['method' => 'post', 'id' => 'ebula-bulk',
            'action' => (new moodle_url('/local/railvieweradmin/ebula_delete.php'))->out(false)]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
    }

    echo html_writer::start_tag('table', ['class' => 'generaltable table-sm railviewer-compact', 'id' => 'ebula-list']);
    echo html_writer::tag('thead', html_writer::tag('tr',
        ($isadmin ? html_writer::tag('th', html_writer::empty_tag('input', [
            'type' => 'checkbox', 'id' => 'ebula-select-all',
            'title' => get_string('ebula_select_all_visible', 'local_railvieweradmin'),
            'aria-label' => get_string('ebula_select_all_visible', 'local_railvieweradmin'),
        ])) : '') .
        html_writer::tag('th', get_string('train_number', 'local_railvieweradmin'), ['data-sort' => 'num']) .
        html_writer::tag('th', get_string('ebula_from', 'local_railvieweradmin'), ['data-sort' => 'text']) .
        html_writer::tag('th', get_string('ebula_to', 'local_railvieweradmin'), ['data-sort' => 'text']) .
        html_writer::tag('th', get_string('selection_string', 'local_railvieweradmin'), ['data-sort' => 'text']) .
        html_writer::tag('th', get_string('uploaded_at', 'local_railvieweradmin'), ['data-sort' => 'num']) .
        html_writer::tag('th', get_string('linked_sections_col', 'local_railvieweradmin'), ['data-sort' => 'text']) .
        html_writer::tag('th', get_string('actions', 'local_railvieweradmin'))
    ));
    echo html_writer::start_tag('tbody');

    foreach ($ebulas as $e) {
        $zugnr = $bfpattr($e->xmlhead, 'zugNr');
        $von = $bfpattr($e->xmlhead, 'AnfangBetriebsstelle');
        $nach = $bfpattr($e->xmlhead, 'EndeBetriebsstelle');
        $auswahl = $bfpattr($e->xmlhead, 'auswahlstring');
        // "Von - Nach, Zeiträume": nur die Gültigkeitszeiträume nach dem ersten Komma anzeigen.
        $gueltig = (strpos($auswahl, ',') !== false) ? trim(substr($auswahl, strpos($auswahl, ',') + 1)) : $auswahl;

        $zeit = !empty($e->created_at) ? userdate($e->created_at, get_string('strftimedatetimeshort', 'langconfig')) : '–';

        $showurl = new moodle_url('/local/railvieweradmin/ebula_show.php', ['id' => $e->id]);
        $editurl = new moodle_url('/local/railvieweradmin/ebula_edit.php', ['id' => $e->id]);
        $deleteurl = new moodle_url('/local/railvieweradmin/ebula_delete.php', ['id' => $e->id, 'sesskey' => sesskey()]);
        $actions = html_writer::link($showurl, get_string('show', 'local_railvieweradmin'), ['class' => 'btn btn-sm btn-outline-primary']) . ' ' .
            html_writer::link($editurl, get_string('edit', 'local_railvieweradmin'), ['class' => 'btn btn-sm btn-outline-secondary']);
        if ($candelete) {
            $actions .= ' ' . html_writer::link($deleteurl, get_string('delete', 'local_railvieweradmin'), [
                'class' => 'btn btn-sm btn-outline-danger',
                'onclick' => 'return confirm(' . json_encode(get_string('confirm_delete', 'local_railvieweradmin')) . ');',
            ]);
        }

        $linkedsections = $linkedsectionsbyebula[$e->id] ?? [];
        if (empty($linkedsections)) {
            $linkedcell = html_writer::tag('span', '–', ['class' => 'text-muted']);
        } else {
            $linkedcell = implode(', ', array_map(function($l) {
                return html_writer::link(
                    new moodle_url('/local/railvieweradmin/edit_section.php', ['id' => $l->sectionid]),
                    format_string($l->sectionname)
                );
            }, $linkedsections));
        }

        $checkbox = $isadmin ? html_writer::tag('td', html_writer::empty_tag('input', [
            'type' => 'checkbox', 'name' => 'ids[]', 'value' => $e->id, 'class' => 'ebula-select',
            'aria-label' => get_string('ebula_select_row', 'local_railvieweradmin', s($zugnr)),
        ])) : '';
        echo html_writer::tag('tr',
            $checkbox .
            html_writer::tag('td', s($zugnr), ['data-value' => (int) $zugnr]) .
            html_writer::tag('td', s($von)) .
            html_writer::tag('td', s($nach)) .
            html_writer::tag('td', html_writer::span(s($gueltig), '', ['title' => s($auswahl)]) .
                html_writer::div('', 'small text-success railviewer-stopmatch'), ['class' => 'railviewer-ellipsis']) .
            html_writer::tag('td', $zeit, ['data-value' => (int) $e->created_at, 'class' => 'text-nowrap']) .
            html_writer::tag('td', $linkedcell) .
            html_writer::tag('td', $actions, ['class' => 'text-nowrap']),
            ['data-id' => $e->id]
        );
    }
    echo html_writer::end_tag('tbody');
    echo html_writer::end_tag('table');
    if ($isadmin) {
        echo html_writer::end_tag('form');
    }
    $confirmjs = json_encode(get_string('ebula_bulk_confirm', 'local_railvieweradmin'));

    $nomatch = json_encode(get_string('ebula_filter_count', 'local_railvieweradmin'));
    $searchurl = json_encode((new moodle_url('/local/railvieweradmin/ajax/search_ebula_stops.php'))->out(false));
    $sesskeyjs = json_encode(sesskey());
    $PAGE->requires->js_init_code("
    (function() {
        var table = document.getElementById('ebula-list');
        var input = document.getElementById('ebula-filter');
        var count = document.getElementById('ebula-filter-count');
        var tpl = {$nomatch};
        var rows = Array.prototype.slice.call(table.tBodies[0].rows);
        var searchurl = {$searchurl};
        var sesskey = {$sesskeyjs};
        var remote = {terms: {}, stops: {}}, timer = null, seq = 0;
        function termsOf() { return input.value.toLowerCase().split(/\\s+/).filter(Boolean); }
        function update() {
            var terms = termsOf(), shown = 0;
            rows.forEach(function(r) {
                var id = parseInt(r.getAttribute('data-id'), 10);
                var text = r.textContent.toLowerCase();
                var ok = terms.every(function(t) {
                    return text.indexOf(t) !== -1 || (remote.terms[t] && remote.terms[t].indexOf(id) !== -1);
                });
                r.style.display = ok ? '' : 'none';
                var box = r.querySelector('.railviewer-stopmatch');
                var names = terms.length && remote.stops[id] ? remote.stops[id] : [];
                box.textContent = (ok && names.length) ? names.join(', ') : '';
                if (ok) { shown++; }
            });
            count.textContent = tpl.replace('{shown}', shown).replace('{total}', rows.length);
        }
        function ask() {
            var terms = termsOf().filter(function(t) { return t.length >= 2; });
            if (!terms.length) { remote = {terms: {}, stops: {}}; update(); return; }
            var mine = ++seq;
            fetch(searchurl + '?sesskey=' + encodeURIComponent(sesskey) + '&q=' + encodeURIComponent(terms.join(' ')), {credentials: 'same-origin'})
                .then(function(r) { return r.json(); })
                .then(function(data) { if (mine === seq) { remote = data; update(); } })
                .catch(function() {});
        }
        // Mehrfachauswahl: Alle betrifft nur die aktuell sichtbaren (gefilterten) Zeilen.
        var selectAll = document.getElementById('ebula-select-all');
        var bulkBtn = document.getElementById('ebula-bulk-delete');
        var confirmTpl = {$confirmjs};
        function selected() {
            return rows.filter(function(r) { var c = r.querySelector('.ebula-select'); return c && c.checked; });
        }
        function syncBulk() {
            if (!bulkBtn) { return; }
            var n = selected().length;
            bulkBtn.disabled = n === 0;
            bulkBtn.textContent = bulkBtn.getAttribute('data-label') + (n ? ' (' + n + ')' : '');
        }
        if (bulkBtn) {
            bulkBtn.setAttribute('data-label', bulkBtn.textContent);
            selectAll.addEventListener('change', function() {
                rows.forEach(function(r) {
                    var c = r.querySelector('.ebula-select');
                    if (c) { c.checked = selectAll.checked && r.style.display !== 'none'; }
                });
                syncBulk();
            });
            table.addEventListener('change', function(e) { if (e.target.classList.contains('ebula-select')) { syncBulk(); } });
            document.getElementById('ebula-bulk').addEventListener('submit', function(e) {
                var n = selected().length;
                if (!n || !confirm(confirmTpl.replace('{n}', n))) { e.preventDefault(); }
            });
        }
        input.addEventListener('input', function() {
            update();
            clearTimeout(timer);
            timer = setTimeout(ask, 300);
        });
        update();
        // Sortieren per Klick auf die Spaltenköpfe.
        Array.prototype.forEach.call(table.tHead.rows[0].cells, function(th, idx) {
            if (!th.getAttribute('data-sort')) { return; }
            th.style.cursor = 'pointer';
            th.addEventListener('click', function() {
                var num = th.getAttribute('data-sort') === 'num';
                var dir = th.getAttribute('data-dir') === 'asc' ? -1 : 1;
                th.setAttribute('data-dir', dir === 1 ? 'asc' : 'desc');
                rows.sort(function(a, b) {
                    var x = a.cells[idx].getAttribute('data-value') || a.cells[idx].textContent;
                    var y = b.cells[idx].getAttribute('data-value') || b.cells[idx].textContent;
                    if (num) { return (parseFloat(x) - parseFloat(y)) * dir; }
                    return x.localeCompare(y, 'de') * dir;
                });
                rows.forEach(function(r) { table.tBodies[0].appendChild(r); });
            });
        });
    })();");
}

echo $OUTPUT->footer();
