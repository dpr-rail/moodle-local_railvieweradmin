# Sicherheit – Überblick und Prüfstand

**Stand der Durchsicht:** 2026-12-09, Plugin-Version `202612090026` (Release v1.5.2). Es handelt sich um eine **manuelle
Code-Durchsicht** (Suchmuster über den gesamten Code plus Stichproben an den kritischen Stellen), **kein Penetrationstest** und kein
Lauf eines automatischen Scanners. PHPUnit-Tests liegen vor (`tests/`), wurden aber nicht in einer vollständigen Moodle-Testumgebung
ausgeführt. Die Korrekturen der letzten Durchsicht sind nur per Syntaxprüfung (`php -l`) und Einzeltests der Berechnungslogik
verifiziert, nicht im laufenden System.

## Rollen und Rechte
Rechte (`db/access.php`) und vordefinierte Rollen (`classes/roles.php`, werden beim Install/Upgrade angelegt):

| Rolle | Rechte |
|---|---|
| Railviewer-Administrator | alle: `managesettings`, `viewaudit`, `assignroles`, `editsections`, `editoverlays`, `editebula`, `deletesections`, `bulkdelete`, `manageeinsatzstellen`, `assignroutes`, `viewprogress`, `reportrides` |
| Railviewer-Redakteur | `editsections`, `editoverlays`, `editebula`, `manageeinsatzstellen`, `assignroutes`, `viewprogress` (keine Einstellungen, kein Löschen) |
| Overlay-/Fahrplanpfleger | `editoverlays`, `editebula` |
| Zuweiser | `assignroutes` |
| Auswerter | `viewprogress` (nur lesend) |
| Railviewer-Schnittstelle | `reportrides`, `viewprogress`, `assignroutes` – technischer Nutzer für den Web-Service, keine Oberfläche |

Die Rechte `bulkdelete`, `editoverlays`, `editebula`, `viewaudit`, `assignroles`, `reportrides` haben **keine** Standard-Archetypen; sie
werden nur über die Rollen oben oder explizit vergeben. Der Audit-Log (`viewaudit`) ist ausschließlich für Railviewer-Administratoren
vorgesehen. Die Rollenzuordnung (`assignroles`) ist auf die `railviewer_*`-Rollen im Systemkontext beschränkt.

## Geprüft und umgesetzt
* **Zugriff:** Jede Seite verlangt `require_login()` und ein passendes Recht. Der Daten-Import prüft das Recht **je Dateityp**
  (Zuweisungen: `assignroutes`, Einsatzstellen: `manageeinsatzstellen`), ebenso die Exporte.
* **CSRF:** Alle schreibenden Aktionen verlangen `sesskey` (eigene Formulare, Ajax, Löschlinks); Moodle-Formulare tun das automatisch.
  Auch der Verbindungstest der API-Einstellungen (`test_api.php`), der Anfragen mit den gespeicherten Zugangsdaten auslöst, verlangt ihn.
  Löschlinks, die per JavaScript ausgelöst werden, übergeben die Adresse unmaskiert (`out(false)`, `json_encode`).
* **Objektzugriff:** Fahrten und Ersetzungsentscheidungen werden nur für die eigene Zuweisung angenommen; die Bestätigung nur
  durch den benannten Ausbilder und nur im Status „ausstehend“. Unterschriften sind nur für Fahrenden, Ausbilder und Berechtigte abrufbar.
  Videos (hochgeladen, SharePoint) werden nur an Berechtigte oder Nutzer mit zugewiesener Strecke ausgeliefert.
* **SQL:** Ausschließlich Platzhalter/Moodle-DML; Suchen nutzen `sql_like` mit Escaping. Durchsicht aller dynamisch aufgebauten Abfragen: keine
  Einschleusung gefunden.
* **XSS:** Serverseitige Ausgabe über `s()`/`format_string()`; JSON für Inline-JS über `json_encode`; Erklärungstexte über `format_text()`.
  Clientseitiges `innerHTML` wird nur mit maskierten Werten befüllt. In der letzten Durchsicht behoben: ein unmaskiertes Attribut in der
  Overlay-Liste des Editors (gespeichertes XSS mit Rechteausweitung auf Administratoren), der unmaskierte Stopp-Name im Spieler (Overlay-
  Pfleger → Lernende) und fehlende erneute Bereinigung des Fahrplan-HTML beim Ausliefern älterer Datensätze (`play.php`).
* **XML (EBuLa):** Alle XML-Ladestellen laden ohne Netzwerkzugriff (`LIBXML_NONET`); beim manuellen Bearbeiten werden `DOCTYPE`/`ENTITY`
  abgelehnt (XXE, „Billion Laughs“). Gespeichertes Fahrplan-HTML wird beim Speichern **und** beim Ausliefern bereinigt.
* **Dateien:** Unterschriften werden als PNG geprüft (Typ, Größe, Bilddaten) und nur als Download ausgeliefert. Der ZIP-Import liest Einträge
  nur in den Speicher (kein Entpacken auf die Platte, daher kein „Zip Slip“), begrenzt Dateianzahl und Größe; Temp-Dateien liegen unter einem
  zufälligen, an die Sitzung gebundenen Token. Der EBuLa-Abruf löscht seine Temp-Dateien auch im Fehlerfall.
* **CSV-/Formel-Injection:** Exporte der Daten stellen Zellen, die mit `=`, `+` oder `@` beginnen, ein Apostroph voran; der Import entfernt es wieder.
  Der CSV-Export des Audit-Logs sichert zusätzlich `-` und Steuerzeichen ab (`local_railvieweradmin_csv_safe`). Der Stammdaten-Export
  (`data_export.php`) ist für den Re-Import gedacht und sichert führendes `-` bewusst nicht ab.
* **Import-Vorschau:** Läuft als Transaktion mit Rollback; auf Datenbanken ohne Transaktionen (z. B. MyISAM) ist der Import gesperrt.
* **Webhook/Mail:** Ziel-URL und Empfänger sind nur über die Einstellungen (`managesettings`) änderbar; HTTP-Zugriffe nutzen Moodles `curl`-Klasse
  (respektiert die Sperrlisten für Hosts/Ports). Secrets liegen als Passwort-Einstellung und werden im Audit-Log maskiert.
* **Abschluss eines Video-Durchlaufs:** Der Browser meldet „Durchlauf fertig“ selbst. Der Server (`mod_railviewer/log.php`) setzt den
  Abschluss-Marker nur nach Plausibilisierung (`railviewer_playcount_verified`): alle Abschnitte im Durchlauf geloggt, mindestens 90 % je
  Abschnitt (bei gepflegter Dauer) und seit dem ersten Log mindestens 80 % der Gesamtlänge vergangen. Vorher war der direkte Aufruf mit
  `sectionid = -1` ohne Prüfung möglich. Das ist **kein Kopierschutz**: wer die Zeit absitzt und den Spieler skriptet, kommt durch.
* **Overlay-Symbole:** Emojis liegen wegen der 3-Byte-`utf8`-Datenbank als Zeichencodes (`&#x…;`) in der Einstellung
  (`admin_setting_icons`); Ausgabe erfolgt maskiert bzw. als `textContent`.

## Web-Service / API (Befahrungsmeldung)
* Dienst `railviewer_api` ist auf berechtigte Nutzer beschränkt (`restrictedusers`); jede Funktion prüft Kontext und Recht
  (`reportrides`, `viewprogress`, `assignroutes`).
* `report_rides`: höchstens 200 Einträge je Aufruf; die Strecke muss dem Nutzer zugewiesen, die Methode aktiv, das Datum plausibel sein
  (höchstens 1 Tag in der Zukunft, 10 Jahre zurück); idempotent über `externalref` (je Nutzer). Fehler eines Eintrags stoppen den Aufruf nicht.
  Gemeldete Fahrten zählen **nicht** für den Ersterwerb und verlängern nur eine bereits erworbene Streckenkenntnis. Jede Meldung steht im Audit-Log.
* Vertrauen: Der Fahrtnachweis kommt vom Fremdsystem; es gibt keine Gegenprüfung im Plugin. Das Token ist deshalb wie ein Passwort zu schützen
  (HTTPS, IP-Beschränkung und Ablaufdatum am Token, technischer Nutzer mit der Rolle „Railviewer-Schnittstelle“ ohne weitere Rechte).
  Einrichtungsstatus: Einstellungen → API-Anbindung (`api_setup.php`), Beschreibung: `docs/api.md`.

## Audit-Log und Benachrichtigung
* Eigene Tabelle `railviewer_audit` (Zeit, Nutzer, IP, Aktion, Objekt, Details); Einsicht nur mit `viewaudit`; Umfang (Schalter und Bereiche) nur
  mit `managesettings` einstellbar. Geheimnisse werden nie im Klartext gespeichert oder angezeigt. Rollenänderungen werden über Moodles Ereignisse erfasst.
* Aufbewahrung: Einstellung „Aufbewahrung des Audit-Logs (Monate)“, geplanter Task `cleanup_audit` (täglich 3:15 Uhr). Das Moodle-eigene `config_log` ist davon nicht betroffen.
* Ein Fehler im Logger bricht die eigentliche Aktion nicht ab. Direkte Datenbankzugriffe außerhalb des Plugins sind nicht erfasst.
* Die Änderungsbenachrichtigung (geplanter Task) sendet Sammelmails an die zentral eingetragenen Adressen; der Inhalt enthält Namen und geänderte
  Felder. Nur interne Adressen eintragen (siehe Datenschutz).

## Bewusste Entscheidungen / Restrisiken
* **Ausbilder-Tippsuche:** Jeder angemeldete Nutzer kann Namen aktiver Nutzer finden (ab 2 Zeichen, max. 20 Treffer). Das ist fachlich gewollt
  („jeder Nutzer kann Ausbilder sein“), ermöglicht aber das Aufzählen von Nutzernamen. Bei Bedarf auf eine Rolle/Gruppe einschränken.
* **Externe Ausbilder:** Eine Fahrt mit Unterschrift zählt sofort; Name/EVU/Unterschrift sind nicht verifizierbar. Admins können Fahrten
  widerrufen (`assignroutes`).
* **Video-Durchlauf:** Plausibilisierung wie oben, aber keine kryptografische Absicherung; ohne gepflegte Abschnittsdauer greift nur die
  Prüfung „alle Abschnitte geloggt“.
* **Audit-Log:** Ohne gesetzte Aufbewahrungsfrist (Einstellung `audit_retention_months`, Standard 0) wächst es unbegrenzt; der Task `cleanup_audit` löscht sonst täglich Einträge, die älter als die Frist sind (mindestens 1 Monat), und protokolliert die Bereinigung (siehe Datenschutz).
* **Berichte/Mails:** PDFs enthalten personenbezogene Daten und Unterschriften – nur interne Empfänger eintragen, Mail-Transportverschlüsselung sicherstellen.
* **Nicht geprüft:** Browser-Verhalten der Raster-Auswahl (Touch/Maus), Lastverhalten bei sehr großen Importen, Drittbibliotheken
  (TCPDF aus dem Moodle-Core, `player.js`), Auswirkungen auf PHP-/Moodle-Versionen außerhalb von Moodle 3.4.

## Empfehlung vor dem Produktivbetrieb
Test auf einer Kopie (Upgrade, Import-Vorschau, Rollen, Web-Service mit Test-Token), Rollen mit den Einzelrechten sparsam vergeben, Backup vor dem
ersten Import, HTTPS erzwingen, Token mit IP-Beschränkung und Ablaufdatum, Datenschutz-Dokument (`DATENSCHUTZ.md`) mit dem
Datenschutzbeauftragten abstimmen, Ablaufdaten der Streckenkenntnis stichprobenartig gegen die Regeln prüfen.
