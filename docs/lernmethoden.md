# Lernmethoden – Einrichtung und Bedienung

Das Feature wird unter *Website-Administration → Plugins → Lokale Plugins → Railviewer Admin → Lernmethoden*
mit **„Lernmethoden aktivieren“** eingeschaltet. Ausgeschaltet gilt unverändert nur das Ansehen des Streckenvideos.

## Einrichtung (Rolle mit `editsections`)
1. **Lernmethoden** (Kachel) – Selbstfahren, Mitfahren, je bei Nacht; weitere können ergänzt werden.
2. **Berufserfahrungstypen** (Kachel) – z.B. Berufseinsteiger, Quereinsteiger, Erfahren.
3. **Strecken → Anforderungen**: je Strecke die Anforderungsmatrix (Video + Methoden × Typ), die Soll-Dauer
   je Abschnitt und Methode sowie Ersetzungsregeln (z.B. 1× Nacht = 2× Tag; „Automatisch anwenden“ oder Entscheidung
   durch den Lernenden).
4. Optional in den Einstellungen: **Abschlusserklärung** (Text mit Platzhaltern `{firstname}`, `{lastname}`,
   `{fullname}`, `{idnumber}`, `{routes}`, `{einsatzstellen}`, `{duration}`, `{date}`) und **Compliance-Mail**.

## Zuweisen (Rolle mit `assignroutes`)
Nutzer, Strecken/Einsatzstelle und **Berufserfahrungstyp** wählen. Im zweiten Schritt können Strecken mit
Begründung abgewählt werden („erlassen“). Wird eine Strecke ein zweites Mal zugewiesen (z.B. über eine zweite
Einsatzstelle), werden die Anforderungen **kombiniert** (Maximum je Methode, nie addiert).

## Lernende
Unter *Meine Lernfahrten* (`/mod/railviewer/rides.php`): Fahrt erfassen (Datum, Zugnummer, Gesamtstrecke oder
Teilabschnitt von–bis, Ausbilder per Tippsuche). Der Ausbilder erhält eine Moodle-Nachricht und bestätigt oder lehnt ab.
Bei einem Ausbilder eines anderen EVU: Name, EVU und Unterschrift – die Fahrt zählt sofort. Eine Matrix zeigt je
Abschnitt und Methode, was noch fehlt; die Gesamtdauer des Auftrags wird angezeigt. Ist die Abschlusserklärung aktiv,
gilt der Auftrag erst nach deren Bestätigung als erledigt.

## Berichte (Rolle mit `viewprogress`)
* **Compliance-Matrix** (Soll): Strecken × Einsatzstellen × Methoden, pro Berufserfahrungstyp, als PDF.
* **Compliance-Bericht Soll/Ist** je Mitarbeiter als Ansicht und PDF; wird nach vollständigem Abschluss automatisch gemailt.

## CSV-Import von Abschnitten
*Strecken → Abschnitte → CSV-Import.* Spalten `name`, `description`, `routename`, `video_source` (`vimeo|ignite|sharepoint|s3`),
`video_ref`, optional `duration_sec` (Sekunden oder `m:ss`/`h:mm:ss`). **Für S3-Videos ist die Dauer Pflicht** (sie lässt sich nicht automatisch ermitteln; Zeilen ohne Dauer werden in der Vorschau als Fehler abgelehnt). Dasselbe gilt im Abschnittsformular für Upload und S3; Vimeo, ignite.video und SharePoint melden die Dauer beim Auswählen selbst. Die Videodauer ist Rückfall für die Soll-Dauer in der Anforderungsmatrix. Es gibt eine Vorschau mit Zeilenprüfung und eine Beispieldatei.

## Webservice
Zusätzlich zu den bisherigen Funktionen: `local_railvieweradmin_get_methods`, `local_railvieweradmin_get_experience_types`;
`assign_routes` akzeptiert `experiencetypeid`, `waive`, `waivereason`; `get_user_progress` liefert `missing[]`,
`declaration`, `ordercomplete` und die Dauer (Minuten). Seit v1.5.2 außerdem `report_rides` (Befahrungen melden) und
`get_user_knowledge` (Kenntnisstand). Vollständige Beschreibung: `docs/api.md`; Einrichtungsstatus im Plugin unter
*Einstellungen → API-Anbindung*.

## Daten-Import per CSV/ZIP (`import_data.php`)
Kachel „Daten-Import (CSV/ZIP)“ (Recht `editsections`). Elf Dateitypen in dieser Reihenfolge: `methoden`, `erfahrungstypen`,
`abschnitte`, `strecken`, `strecken_abschnitte`, `abschnitt_dauer`, `anforderungen` (Anzahl Lernfahrten je Strecke,
Berufserfahrungstyp und Methode – eine Zeile je Strecke × Typ, eine Spalte je Methode plus `video`), `ersetzungen`,
`einsatzstellen`, `einsatzstellen_strecken`, `zuweisungen`.

* **Nur neu anlegen:** Vorhandenes wird übersprungen, nie überschrieben.
* **Verweise** über `key` (optional, steht an Abschnitten/Strecken/Einsatzstellen) oder den Namen; Methoden und Typen über den Namen.
* **Vorschau** immer zuerst (derselbe Lauf in einer Transaktion, die zurückgerollt wird – nötig: InnoDB/PostgreSQL).
* **Exporte im Importformat:** „Leere Vorlage“, „Fehlendes ergänzen“ (alle vorhandenen Verweise, leere Zellen zum Ausfüllen,
  z. B. Strecke × Typ ohne Anzahl, Abschnitte ohne Dauer, Nutzer ohne Zuweisung) und „Bestand“; auch als ZIP aller Dateien.
  Leere auszufüllende Zeilen werden beim Wiederimport übersprungen.
* Nutzer in `zuweisungen` werden über Benutzername oder ID-Nummer gefunden; bei aktivem Feature ist der Berufserfahrungstyp
  erforderlich (oder es gibt nur einen aktiven Typ).


## Streckenkenntnis mit Gültigkeit (Ablauf)
*Einstellungen → Plugin-Einstellungen → „Gültigkeit der Streckenkenntnis“*; setzt dieses Lernmethoden-Feature voraus.

* **Der Ablauf beginnt erst, wenn die Strecke vollständig gelernt ist** (Zuweisung abgeschlossen; eine erlassene Strecke zählt ab dem Erlassdatum).
  Davor steht „Noch nicht vollständig gelernt“ ohne Datum.
* Ab dem Ersterwerb gilt die Kenntnis **„Gültigkeit nach Ersterwerb“** Monate (Standard 6). Jedes weitere bestätigte Befahren oder Lernen (Fahrt, erneuter Videodurchlauf) setzt
  das Ablaufdatum auf *Datum des Ereignisses + „Verlängerung je Befahren/Lernen“* Monate (Standard 12), nie früher als bisher.
* Die Werte sind Standardwerte und lassen sich **je Strecke** überschreiben (Streckenformular; leer = Standard, 0 = unbegrenzt bzw. keine Verlängerung).
* **Wiederaktivierung:** Ein Befahren nach Ablauf aktiviert die Kenntnis nur wieder, wenn seit dem letzten wirksamen Befahren/Lernen höchstens
  „Wiederaktivierung nur innerhalb (Monate)“ vergangen sind (Standard 36, 0 = ohne Frist, Schalter „Abgelaufene Kenntnis durch Befahren wieder aktivieren“).
  Danach ist ein Wiedererwerb nötig, spätere Befahrungen verlängern nichts; die Anzeige lautet „Abgelaufen – Wiedererwerb nötig“.
* **Warnschwelle:** „Läuft bald ab“ ab so vielen Tagen vor Ablauf (Standard 60).
* **Anzeige:** Lernende sehen unter „Streckenkenntnis und Ablauf“ (Button auf der Railviewer-Startseite) pro Strecke Erwerb, letzte Befahrungen/Lernvorgänge, Ablauf und Status;
  Berechtigte dieselbe Tabelle im Nutzerbericht.
* **Befahrungen per Schnittstelle** (`report_rides`) **verlängern nur**, sie lösen nie den Ersterwerb aus und zählen nicht für den Lernfortschritt.

## Overlays: Symbole und Stopps
* **Symbol:** In den Einstellungen („Overlay-Symbole“) steht die Auswahlliste (`schluessel|Bezeichnung|Symbol`, 16 Eisenbahn-Vorschläge: Gefahr, Halt, Signal,
  Bahnübergang, Bahnhof, Bahnsteig, Weiche, Geschwindigkeit, Hinweis, Funk, Oberleitung, Tunnel, Brücke, Gefälle, Dunkelheit, Läutetafel). Im Overlay-Formular wählt man ein Symbol,
  es wird mit der Textbox angezeigt (auch nur Symbol ohne Text). Gespeichert wird der Schlüssel; Änderungen der Liste wirken auf alle Overlays.
* **Video anhalten:** Die Checkbox „Video am Startzeitpunkt anhalten“ im Overlay-Formular legt einen Stopp am Startzeitpunkt an (Bezeichnung optional, sonst der Overlay-Text) und
  hält ihn synchron; beim Löschen des Overlays verschwindet der Stopp. Ein Overlay ohne Text und Symbol ist ein reiner Stopp und blendet keine Box ein.
  Die frühere eigene Stopp-Verwaltung entfällt; bestehende Stopps wurden beim Upgrade (202612090025) in Overlays ohne Text überführt.
* Beim Bearbeiten eines Overlays springt das Video zu dessen Startzeit.

## Rollen
Seit v1.5: vordefinierte Rollen (Administrator, Redakteur, Overlay-/Fahrplanpfleger, Zuweiser, Auswerter, Schnittstelle), Zuordnung unter
*Einstellungen → Rollenzuordnung*. Details und Rechte: `docs/sicherheit.md`. Änderungen sind im Audit-Log (*Einstellungen → Audit-Log*) nachvollziehbar;
Umfang und Benachrichtigung per Mail stellt der Plugin-Administrator in den Einstellungen ein.
