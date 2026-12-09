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

require_once(__DIR__.'/../../config.php');
require_once(__DIR__ . '/lib.php');
require_login();

// Absoluter Pfad, damit die Validierung unabhängig vom aktuellen Arbeitsverzeichnis des
// PHP-Prozesses funktioniert (lädt auch kopfdaten.xsd aus demselben Verzeichnis nach).
$schemaFile = __DIR__ . '/ebulabfpl_v_1_3.xsd';

$context = context_system::instance();
local_railvieweradmin_require_any(['local/railvieweradmin:editsections', 'local/railvieweradmin:editebula'], $context);

$id = optional_param('id', 0, PARAM_INT);
$sectionid = optional_param('sectionid', 0, PARAM_INT);

$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/railvieweradmin/ebula_show.php', ['id' => $id]));
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('show_ebula', 'local_railvieweradmin'));
$PAGE->set_heading(get_string('show_ebula', 'local_railvieweradmin'));

echo $OUTPUT->header();

global $DB;

// stop-Daten vorbereiten
$ebula = $DB->get_record('railviewer_ebulas', ['id' => $id], '*', MUST_EXIST);

$xmlstring = trim($ebula->xml);
if ($xmlstring === '') {
    throw new moodle_exception('xml_string_empty', 'local_railvieweradmin', new moodle_url('/local/railvieweradmin/index_ebulas.php'));
}

libxml_use_internal_errors(true); // Fehler sammeln

$dom = new DOMDocument();
$dom->loadXML($xmlstring, LIBXML_NONET); // statt load()

if (!$dom) {
    echo "❌ " . get_string('xml_parse_error', 'local_railvieweradmin') . "<br>";
    foreach (libxml_get_errors() as $error) {
        echo "<pre>" . htmlentities($error->message) . "</pre>";
    }
    libxml_clear_errors();
    echo $OUTPUT->footer();
    exit;
}

if (!$dom->schemaValidate($schemaFile)) {
    echo "❌ " . get_string('xml_not_valid_schema', 'local_railvieweradmin') . "<br>";
    foreach (libxml_get_errors() as $error) {
        echo "<pre>" . htmlentities($error->message) . "</pre>";
    }
    libxml_clear_errors();
} else {
    echo "✅ " . get_string('xml_valid_schema', 'local_railvieweradmin') . "<br>";
}

libxml_use_internal_errors(true);  // Fehler intern sammeln

$xml = simplexml_load_string($xmlstring, 'SimpleXMLElement', LIBXML_NONET);

if ($xml === false) {
    echo "❌ " . get_string('xml_simplexml_load_error', 'local_railvieweradmin') . "<br>";
    foreach (libxml_get_errors() as $error) {
        echo htmlspecialchars($error->message) . "<br>";
    }
    libxml_clear_errors();
    echo $OUTPUT->footer();
    exit;
}

$namespaces = $xml->getDocNamespaces(true);
$nsPrefix = array_keys($namespaces)[0];
$nsUri = $namespaces[$nsPrefix];

$xml->registerXPathNamespace('ns', $nsUri);

echo "<style>
    #ebula-show table {border-collapse: collapse; width: 100%;}
    #ebula-show td, #ebula-show th {border-left: 1px solid #ccc; border-right: 1px solid black; padding: 4px; text-align: left;}
    #ebula-show .simplified {border: 1px solid black; border-collapse: collapse; width: 100%; margin-bottom: 0.5em;}
    #ebula-show .simplified td, #ebula-show .simplified th {border-left: 1px solid black; border-right: 1px solid black; padding: 2px;}
    #ebula-show .simplified td:first-child, #ebula-show .simplified th:first-child {border-left: none;}
    #ebula-show .simplified td:last-child, #ebula-show .simplified th:last-child {border-right: none;}
    #ebula-show .inverse-speed { background-color: black; color: white; }
</style>";
echo "<div id='ebula-show'>";

// Ausgabe puffern, damit am Seitenanfang ein Inhaltsverzeichnis stehen kann, das erst nach dem
// Durchlauf aller Tabellen vollständig bekannt ist.
ob_start();
$toc = [];
$tocn = 0;

foreach ($xml->xpath('//ns:BfplTabelle') as $tabelle) {
    $tocn++;
    $tabelleChildren = $tabelle->children($nsUri);
    $typeEntry = (string)$tabelle['typeEntry'];
    $fahrwegname = (string)$tabelleChildren->Fahrwegname;
    $referencedid = (string)$tabelle['id'] ?? null;

    $toc[$tocn] = $typeEntry . ' – ' . $fahrwegname;
    // Nur der Regelweg ist standardmäßig aufgeklappt, alle Alternativen eingeklappt.
    echo "<details id='tbl-{$tocn}'" . ($typeEntry === 'Regelweg' ? ' open' : '') . "><summary style='cursor:pointer'>";
    echo "<h2 style='display:inline'";
    if ($referencedid) {
        echo ' id="' . htmlspecialchars($referencedid) . '"';
    }
    echo '>' . htmlspecialchars($typeEntry . ' – ' . $fahrwegname) . "</h2></summary>";

    $gruppen = ['links' => [], 'rechts' => []];

    foreach ($tabelleChildren->BfplStrecke as $strecke) {
        $streckeAttrs = $strecke->attributes();
        $streckenName = (string)$streckeAttrs['strecke'];
        $letzterKm = null;
        $letzteEntfernung = null;

        foreach ($strecke->KmGruppe as $kmGruppe) {
            $kmAttrs = $kmGruppe->attributes();
            $km = (string)$kmAttrs['km'];
            $neigung = (string)$kmAttrs['neigung'];
            $radius = (string)$kmAttrs['radius'];
            $gleislageGroup = (string)$kmAttrs['gleislage'];
            $bplZeilen = $kmGruppe->BfplZeile;

            if (count($bplZeilen) > 0) {
                foreach ($bplZeilen as $zeile) {
                    $zeileAttrs = $zeile->attributes();
                    $typeEntryZeile = isset($zeileAttrs['typeEntry']) ? (string)$zeileAttrs['typeEntry'] : '';
                    $langname = '';
                    $latitude = false;
                    $longitude = false;
                    $artFwgpunktZeile='';

                    if ($typeEntryZeile === 'Betriebsstelle') {
                        $langname = $zeile->Langname;
                        if ($zeile->Wgs84koordinate[0] != '') {
                            $latitude = floatval(explode(" ", $zeile->Wgs84koordinate[0])[0]);
                            $longitude = floatval(explode(" ", $zeile->Wgs84koordinate[0])[1]);
                        }
                    }
                    else if ($typeEntryZeile === 'Fahrwegpunkt') {
                       $artFwgpunktZeile = isset($zeileAttrs['art']) ? (string)$zeileAttrs['art'] : '';
                       foreach ($zeile->Mutterbahnhof as $mutterbahnhof){
                            $artFwgpunktZeile=$artFwgpunktZeile." ".$mutterbahnhof;
                       }
                    }

                    $anzahlsaegelinie = ($typeEntryZeile === 'Saegelinie') ? intval($zeileAttrs['anzahl']) : 0;
                    $gleislageZeile = isset($zeileAttrs['gleislage']) ? (string)$zeileAttrs['gleislage'] : '';
                    $inverseZeile = isset($zeileAttrs['istInversDarzustellen']) ? (string)$zeileAttrs['istInversDarzustellen'] : '';
                    $gestrichelteLinieZeile = isset($zeileAttrs['hatGestrichelteLinie']) ? (string)$zeileAttrs['hatGestrichelteLinie'] : '';

                    $kmhZeile = isset($zeileAttrs['kmh']) ? (string)$zeileAttrs['kmh'] : '';
                    $entfernungvonanfangZeile = isset($zeileAttrs['entfernungVomFahrweganfang']) ? (string)$zeileAttrs['entfernungVomFahrweganfang'] : '';
                    $neigungZeile = isset($zeileAttrs['neigung']) ? (string)$zeileAttrs['neigung'] : '';
                    $radiusZeile = isset($zeileAttrs['radius']) ? (string)$zeileAttrs['radius'] : '';
                    $inhalt = trim((string)$zeile);
                    $rowid = (string)$zeileAttrs['AlternativeRef'] ?? null;
                    $id = (string)$zeileAttrs['id'] ?? null;

                    $zuweisungen = [];

                    // Gruppenzuweisung je nach gleislage
                    $gleiswert = $gleislageZeile ?: $gleislageGroup;
                    if (in_array($gleiswert, ['links', 'beidegleise', 'einzig'])) {
                        $zuweisungen[] = 'links';
                    }
                    if (in_array($gleiswert, ['rechts', 'beidegleise', 'einzig'])) {
                        $zuweisungen[] = 'rechts';
                    }

                    $eintrag = [
                        'strecke' => $streckenName,
                        'km' => $km,
                        'entfernung' => $entfernungvonanfangZeile,
                        'typeEntry' => $typeEntryZeile,
                        'neigung' => $neigungZeile ?: $neigung,
                        'radius' => $radiusZeile ?: $radius,
                        'gleislage' => $gleiswert,
                        'geschw' => $kmhZeile,
                        'bstelle' => $langname,
                        'lat' => $latitude,
                        'lon' => $longitude,
                        'info' => $inhalt,
                        'saege' => $anzahlsaegelinie,
                        'id' => $id,
                        'ref' => $rowid,
                        'artfwgpunkt'=>$artFwgpunktZeile,
                        'inverseDarstellung'=>$inverseZeile,
                        'gestrichelteLinie'=>$gestrichelteLinieZeile,
                    ];

                    foreach ($zuweisungen as $seite) {
                        $gruppen[$seite][] = $eintrag;
                    }

                    if ($entfernungvonanfangZeile !== '') {
                        $letzterKm = (float)$km;
                        $letzteEntfernung = (float)$entfernungvonanfangZeile * 1000;
                    }
                }
            } else {
                // Neigung oder Radius ohne BfplZeile
                $entfernungBerechnet = '';
                if ($letzterKm !== null && $letzteEntfernung !== null && $km !== '') {
                    $deltaKm = abs((float)$letzterKm - (float)$km);
                    $entfernungBerechnet = $letzteEntfernung + ($deltaKm * 1000);
                }

                $zuweisungen = [];
                if (in_array($gleislageGroup, ['links', 'beidegleise', 'einzig'])) {
                    $zuweisungen[] = 'links';
                }
                if (in_array($gleislageGroup, ['rechts', 'beidegleise', 'einzig'])) {
                    $zuweisungen[] = 'rechts';
                }

                if ($neigung !== '') {
                    $eintrag = [
                        'strecke' => $streckenName,
                        'km' => $km,
                        'entfernung' => is_numeric($entfernungBerechnet) ? number_format($entfernungBerechnet / 1000, 3, '.', '') : '',
                        'typeEntry' => get_string('gradient', 'local_railvieweradmin'),
                        'neigung' => $neigung,
                        'radius' => '',
                        'gleislage' => $gleislageGroup,
                        'geschw' => '',
                        'bstelle' => '',
                        'lat' => '',
                        'lon' => '',
                        'info' => '',
                        'saege' => '',
                        'id' => '',
                        'ref' => '',
                        'artfwgpunkt'=>'',
                        'inverseDarstellung'=>'',
                        'gestrichelteLinie'=>'',
                    ];
                    foreach ($zuweisungen as $seite) {
                        $gruppen[$seite][] = $eintrag;
                    }
                }

                if ($radius !== '') {
                    $eintrag = [
                        'strecke' => $streckenName,
                        'km' => $km,
                        'entfernung' => is_numeric($entfernungBerechnet) ? number_format($entfernungBerechnet / 1000, 3, '.', '') : '',
                        'typeEntry' => get_string('radius', 'local_railvieweradmin'),
                        'neigung' => '',
                        'radius' => $radius,
                        'gleislage' => $gleislageGroup,
                        'geschw' => '',
                        'bstelle' => '',
                        'lat' => '',
                        'lon' => '',
                        'info' => '',
                        'saege' => '',
                        'id' => '',
                        'ref' => '',
                        'artfwgpunkt'=>'',
                        'inverseDarstellung'=>'',
                        'gestrichelteLinie'=>'',
                    ];
                    foreach ($zuweisungen as $seite) {
                        $gruppen[$seite][] = $eintrag;
                    }
                }
            }
        }
    }

    // Einstellung "Übernommene Elemente" anwenden (Zeilen und Neigung/Radius-Spalten).
    $gruppen = local_railvieweradmin_ebula_filter_groups($gruppen);

    // Übersichtstabelle oberhalb – reduzierte Darstellung
    foreach (['links', 'rechts'] as $seite) {
        $filterEintraege = [];

        foreach (array_reverse($gruppen[$seite]) as $eintrag) {
            if (in_array($eintrag['typeEntry'], ['Betriebsstelle', 'Geschwindigkeit','Fahrwegpunkt'])) {
                
                $bstelleText = '';

                if ($eintrag['typeEntry'] === 'Fahrwegpunkt' && (string)$eintrag['artfwgpunkt']==='WE') {
                    $bstelleText = get_string('fahrwegpunkt_art_we', 'local_railvieweradmin');
                } elseif ($eintrag['typeEntry'] === 'Fahrwegpunkt') {
                    $bstelleText = isset($eintrag['artfwgpunkt']) ? (string)$eintrag['artfwgpunkt'] : '';
                } elseif ($eintrag['typeEntry'] === 'Betriebsstelle') {
                    $bstelleText = $eintrag['bstelle'];

                    // Betriebsstellennotizen derselben km-Gruppe anhängen
                    $kmMatch = $eintrag['km'];
                    $notizen = array_filter($gruppen[$seite], function($z) use ($kmMatch) {
                        return $z['km'] === $kmMatch && $z['typeEntry'] === 'Betriebsstellennotiz';
                    });

                    foreach ($notizen as $n) {
                        $bstelleText .= ' – ' . $n['info'];
                    }
                }

                $isInverse = ($eintrag['typeEntry'] === 'Geschwindigkeit' && isset($eintrag['inverseDarstellung']) && $eintrag['inverseDarstellung'] == 'true');

                $filterEintraege[] = [
                    'km' => $eintrag['km'],
                    'geschw' => $eintrag['geschw'],
                    'bstelle' => $bstelleText,
                    'isInverse' => $isInverse,
                    'hasSpeed' => $eintrag['geschw'] !== '',
                    'gestrichelteLinie'=>   $eintrag['gestrichelteLinie']                         
                ];
            }
        }

        // Ausgabe der Übersichtstabelle
        echo "<h3 id='tbl-{$tocn}-ov-{$seite}'>⏫ " . get_string('overview', 'local_railvieweradmin') . " (" . get_string('track_position', 'local_railvieweradmin', ucfirst($seite)) . ")</h3>";
        echo "<table class='simplified'>";
        echo "<tr><th>" . get_string('km', 'local_railvieweradmin') . "</th><th>" . get_string('speed', 'local_railvieweradmin') . "</th><th>" . get_string('operating_point', 'local_railvieweradmin') . "</th></tr>";
        foreach ($filterEintraege as $row) {
            $speedStyle='';
            if($row['gestrichelteLinie']==='true')
                $speedStyle = " style='border-top: 1px dashed black;'";
            else
                $speedStyle = $row['hasSpeed'] ? " style='border-top: 1px solid black;'" : "";
            
            $speedClass = $row['isInverse'] ? " class='inverse-speed'" : "";

            echo "<tr>";
            echo "<td>" . htmlspecialchars($row['km']) . "</td>";
            echo "<td$speedClass$speedStyle>" . htmlspecialchars($row['geschw']) . "</td>";
            echo "<td>" . htmlspecialchars($row['bstelle']) . "</td>";
            echo "</tr>";
        }
        echo "</table><br>";
    }

    // Ausgabe der Tabellen je Gruppe
    foreach (['links', 'rechts'] as $seite) {
        echo "<h3 id='tbl-{$tocn}-det-{$seite}'>" . get_string('track_position', 'local_railvieweradmin', ucfirst($seite)) . "</h3>";
        echo "<table>";
        echo "<tr><th>" . get_string('route', 'local_railvieweradmin') . "</th><th>" . get_string('km', 'local_railvieweradmin') . "</th><th>" . get_string('distance', 'local_railvieweradmin') . "</th><th>" . get_string('type_entry', 'local_railvieweradmin') . "</th><th>" . get_string('gradient', 'local_railvieweradmin') . "</th><th>" . get_string('radius', 'local_railvieweradmin') . "</th><th>" . get_string('track_position_short', 'local_railvieweradmin') . "</th><th>" . get_string('speed', 'local_railvieweradmin') . "</th><th>" . get_string('operating_point', 'local_railvieweradmin') . "</th><th>" . get_string('width', 'local_railvieweradmin') . "</th><th>" . get_string('length', 'local_railvieweradmin') . "</th><th>" . get_string('info', 'local_railvieweradmin') . "</th><th>" . get_string('saw_lines', 'local_railvieweradmin') . "</th></tr>";

        foreach ($gruppen[$seite] as $eintrag) {
            if (!local_railvieweradmin_ebula_entry_enabled($eintrag)) {
                continue;
            }
            echo "<tr" . ($eintrag['id'] ? " id='" . htmlspecialchars($eintrag['id']) . "'" : "") . ">";
            echo "<td>" . htmlspecialchars($eintrag['strecke']) . "</td>";
            echo "<td>" . htmlspecialchars($eintrag['km']) . "</td>";
            echo "<td>" . htmlspecialchars($eintrag['entfernung']) . "</td>";

            // Sonderfall: Links bei Abzweigung oder Fortsetzung
            if ($eintrag['typeEntry'] === 'Abzweigung' && $eintrag['ref']) {
                echo "<td><a href='#" . htmlspecialchars($eintrag['ref']) . "'>" . get_string('branch', 'local_railvieweradmin') . "</a></td>";
            } elseif ($eintrag['typeEntry'] === 'Fortsetzung' && $eintrag['ref']) {
                echo "<td><a href='#" . htmlspecialchars($eintrag['ref']) . "'>" . get_string('continuation', 'local_railvieweradmin') . "</a></td>";
            } else {
                echo "<td>" . htmlspecialchars($eintrag['typeEntry']) . "</td>";
            }

            echo "<td>" . htmlspecialchars($eintrag['neigung']) . "</td>";
            echo "<td>" . htmlspecialchars($eintrag['radius']) . "</td>";
            echo "<td>" . htmlspecialchars($eintrag['gleislage']) . "</td>";
            echo "<td>" . htmlspecialchars($eintrag['geschw']) . "</td>";
            echo "<td>" . htmlspecialchars($eintrag['bstelle']) . "</td>";
            echo "<td>" . htmlspecialchars($eintrag['lat']) . "</td>";
            echo "<td>" . htmlspecialchars($eintrag['lon']) . "</td>";
            echo "<td>" . htmlspecialchars($eintrag['info']) . "</td>";
            echo "<td>" . ($eintrag['saege'] !== 0 ? htmlspecialchars($eintrag['saege']) : "") . "</td>";
            echo "</tr>";
        }

        echo "</table><hr>";
    }
    echo "</details>";
}

$body = ob_get_clean();

// Inhaltsverzeichnis: je Fahrweg-Tabelle eine Zeile mit Sprunglinks zu Übersicht und Detailtabelle.
if ($toc) {
    echo "<h2>" . get_string('ebula_toc', 'local_railvieweradmin') . "</h2>";
    echo "<table class='simplified'><tr><th>" . get_string('bfpl_tables', 'local_railvieweradmin') . "</th>";
    foreach (['links', 'rechts'] as $seite) {
        echo "<th>" . get_string('overview', 'local_railvieweradmin') . " ("
            . htmlspecialchars(get_string('track_position', 'local_railvieweradmin', ucfirst($seite))) . ")</th>";
        echo "<th>" . get_string('details', 'local_railvieweradmin') . " ("
            . htmlspecialchars(get_string('track_position', 'local_railvieweradmin', ucfirst($seite))) . ")</th>";
    }
    echo "</tr>";
    foreach ($toc as $n => $title) {
        echo "<tr><td><a href='#tbl-{$n}'>" . htmlspecialchars($title) . "</a></td>";
        foreach (['links', 'rechts'] as $seite) {
            echo "<td><a href='#tbl-{$n}-ov-{$seite}'>↓</a></td>";
            echo "<td><a href='#tbl-{$n}-det-{$seite}'>↓</a></td>";
        }
        echo "</tr>";
    }
    echo "</table><hr>";
}
echo $body;

echo "<script>
(function() {
    // Sprungziel (Inhaltsverzeichnis, Abzweigung/Fortsetzung) in eingeklappten Bereichen aufklappen.
    function openTarget() {
        var id = decodeURIComponent(location.hash.replace(/^#/, ''));
        var el = id ? document.getElementById(id) : null;
        for (var p = el; p; p = p.parentElement) {
            if (p.tagName === 'DETAILS') { p.open = true; }
        }
        if (el) { el.scrollIntoView(); }
    }
    window.addEventListener('hashchange', openTarget);
    openTarget();
})();
</script>";
echo "</div>";
echo $OUTPUT->footer();
?>
