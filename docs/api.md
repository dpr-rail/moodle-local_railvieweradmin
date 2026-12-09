# Webservice „Railviewer API“ (`railviewer_api`)

Über diese Schnittstelle können externe Systeme (Dienstplan, Fahrtenerfassung, Personalsystem) Strecken zuweisen, den
Bearbeitungsstand und die Streckenkenntnis abfragen und **Befahrungen eines Nutzers melden**. Der Stand der Einrichtung
und ein Beispiel zum Kopieren stehen im Plugin unter **Einstellungen → API-Anbindung** (`api_setup.php`).

## Einrichtung

1. Website-Administration → Server → Web-Services → Übersicht: Web-Services und das **REST-Protokoll** aktivieren.
2. Einen technischen Nutzer anlegen und ihm im Plugin unter **Rollenzuordnung** die Rolle **Railviewer-Schnittstelle**
   geben (Rechte: `reportrides`, `viewprogress`, `assignroutes`, sonst nichts).
3. Website-Administration → Server → Web-Services → Token verwalten: Token für diesen Nutzer und den Dienst
   „Railviewer API“ anlegen. Empfohlen: **IP-Beschränkung** und **Ablaufdatum** am Token setzen.
4. Nur per **HTTPS** aufrufen; das Token wie ein Passwort behandeln.

Der Dienst ist auf berechtigte Nutzer beschränkt (`restrictedusers`).

## Funktionen

| Funktion | Recht | Zweck |
|---|---|---|
| `local_railvieweradmin_get_routes` | assignroutes | Strecken (id, Name, Gegenrichtung) |
| `local_railvieweradmin_get_methods` | assignroutes | Lernmethoden (id, Name, Nacht) |
| `local_railvieweradmin_get_experience_types` | assignroutes | Berufserfahrungstypen |
| `local_railvieweradmin_assign_routes` | assignroutes | Strecken zuweisen: `userid`, `routeid`, `requiredviews` (ohne Lernmethoden), `experiencetypeid`, `waive`, `waivereason`. Rückgabe je Eintrag: `created`, `updated`, `exists` oder ein Fehlerstatus |
| `local_railvieweradmin_get_user_progress` | viewprogress | Stand je Strecke inkl. `missing[]`, `declaration`, `ordercomplete`, Soll-/Ist-Minuten |
| `local_railvieweradmin_get_user_knowledge` | viewprogress | Streckenkenntnis je Strecke: `status`, `acquired`, `lastevent`, `expires`, `daysleft` |
| `local_railvieweradmin_report_rides` | reportrides | Befahrungen melden (siehe unten) |

## Befahrungen melden: `local_railvieweradmin_report_rides`

Parameter `rides[]` (höchstens **200** je Aufruf), je Eintrag:

| Feld | Pflicht | Bedeutung |
|---|---|---|
| `userid` | ja | Moodle-Nutzer-ID des Fahrenden |
| `routeid` | ja | Strecken-ID; dem Nutzer muss diese Strecke zugewiesen sein |
| `methodid` | ja | Lernmethoden-ID (aktiv, siehe `get_methods`) |
| `ridedate` | ja | Unix-Zeitstempel der Fahrt (höchstens 1 Tag in der Zukunft, höchstens 10 Jahre zurück) |
| `trainnumber` | ja | Zugnummer (höchstens 30 Zeichen) |
| `externalref` | ja | Eindeutige Kennung der Fahrt im meldenden System (höchstens 100 Zeichen) |
| `reporter` | nein | Name des meldenden Systems oder der Person (erscheint im Bericht) |
| `fromsectionid`, `tosectionid` | nein | befahrener Abschnittsbereich; Standard: ganze Strecke |

Rückgabe je Eintrag: `externalref`, `status`, `rideid`, `message`.

| `status` | Bedeutung |
|---|---|
| `created` | Befahrung wurde angelegt |
| `duplicate` | `externalref` dieses Nutzers war schon gemeldet; nichts geändert (Wiederholung ist gefahrlos) |
| `error` | Eintrag abgelehnt, Grund in `message`; die übrigen Einträge des Aufrufs sind davon nicht betroffen |

Regeln:

* **Idempotent:** Dieselbe `externalref` desselben Nutzers legt nie eine zweite Fahrt an. Bei Netzwerkfehlern kann der
  gesamte Aufruf unbedenklich wiederholt werden.
* **Nur Verlängerung, kein Ersterwerb:** Per Schnittstelle gemeldete Fahrten zählen **nicht** für den Lernfortschritt und
  machen eine Strecke nie vollständig. Sie verlängern nur die Gültigkeit der Streckenkenntnis einer bereits erworbenen
  Strecke (Einstellungen → „Gültigkeit der Streckenkenntnis“). Davor haben sie keine Wirkung auf die Kenntnis.
* Die Fahrt gilt sofort als bestätigt (kein Ausbilder-Schritt). Sie erscheint im Verlauf des Nutzers und in den
  Berichten mit dem Vermerk „API“ und im Audit-Log.
* Abgelaufene Kenntnis wird nur reaktiviert, wenn die Fahrt innerhalb der eingestellten Frist (Standard 36 Monate) nach
  dem letzten wirksamen Befahren liegt.

### Beispiel (REST/JSON)

```
curl -s -X POST "https://moodle.example.org/webservice/rest/server.php" \
  --data-urlencode "wstoken=DEIN_TOKEN" \
  --data-urlencode "wsfunction=local_railvieweradmin_report_rides" \
  --data-urlencode "moodlewsrestformat=json" \
  --data-urlencode "rides[0][userid]=42" \
  --data-urlencode "rides[0][routeid]=7" \
  --data-urlencode "rides[0][methodid]=1" \
  --data-urlencode "rides[0][ridedate]=1765000000" \
  --data-urlencode "rides[0][trainnumber]=RE 4711" \
  --data-urlencode "rides[0][externalref]=dienstplan-2026-12-09-0042" \
  --data-urlencode "rides[0][reporter]=Dienstplan"
```

Antwort:

```
[{"externalref":"dienstplan-2026-12-09-0042","status":"created","rideid":123,"message":""}]
```

## Kenntnisstand abfragen

```
wstoken=…&wsfunction=local_railvieweradmin_get_user_knowledge&moodlewsrestformat=json&userid=42
```

`status`: `notacquired` · `valid` · `expiring` · `expired` · `noexpiry`. Zeitwerte sind Unix-Zeitstempel (0 = nicht vorhanden);
`daysleft` ist negativ, wenn die Kenntnis abgelaufen ist. Eine abgelaufene Kenntnis, bei der die Wiederaktivierungsfrist
verstrichen ist, meldet ebenfalls `expired`.

## Ereignisse

`\local_railvieweradmin\event\route_completed` und `…\all_routes_completed` (bei aktivierter Abschlusserklärung erst nach
deren Bestätigung). Optional als Webhook (Einstellungen), signiert mit HMAC-SHA256 im Header `X-Railviewer-Signature`.
