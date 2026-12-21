# Kostal Piko Legacy (PIKO 10.1) - IP-Symcon Modul

IP-Symcon-Modul für Kostal PIKO-Wechselrichter der alten Generation (PIKO 10.1,
Firmware 4.x, Weboberfläche mit `index.fhtml`). Getestet mit einem PIKO 10.1
aus 2011/2012, Firmware 4.12.

## Funktionsumfang

- Live-Werte vom Webinterface (`/index.fhtml`): AC-Leistung, Status,
  Gesamtertrag, Tagesertrag, Stringspannungen/-ströme, Phasenspannungen/-leistungen
- **Fehler- und Ereignisauswertung aus `/LogDaten.dat`**:
  - Fehlercode (z.B. 300 = Isolationswiderstand zu gering) mit Klartext
  - ENS-Fehlercode (z.B. 400 = Netzstörung der Überwachung)
  - Isolationswiderstand (kOhm) aus den Ereigniseinträgen
  - Letztes Ereignis mit Zeitstempel
- Saubere Instanz-Statuscodes (201/204/205/102), damit auch
  "Wechselrichter nicht erreichbar" nicht unbemerkt bleibt

## Installation

1. In IP-Symcon unter "Module Control" folgende URL hinzufügen
   (bzw. dieses Repository per GitHub forken und die eigene URL eintragen):
   `https://github.com/<dein-account>/Kostal-Piko-Legacy`
2. Instanz "PIKO 10.1 (Legacy)" unter dem Hersteller "Kostal (Legacy)" anlegen
3. Host/IP, Benutzername (Standard `pvserver`) und Passwort eintragen
4. Intervalle wählen (Live-Daten z.B. 15 s, Logdaten 60-300 s)

## Statusvariablen

| Variable | Typ | Beschreibung |
|---|---|---|
| Status | String | Betriebsart (Einspeisung MPP, Warten, Leerlauf, ...) |
| AC Leistung aktuell | Float | Wirkleistung in Watt |
| Gesamtertrag / Tagesertrag | Float | kWh |
| L1-L3 Spannung/Leistung | Float | Netzseite |
| String 1-3 Spannung/Strom | Float | DC-Seite |
| **Fehlercode** | Integer | 0 = kein Fehler, z.B. 300 = Isolation |
| **Fehlertext** | String | Klartext des Fehlercodes |
| **ENS Fehlercode** | Integer | 0 = kein Fehler, z.B. 400 |
| **Isolationswiderstand** | Float | kOhm, aus den Ereignisdaten |
| **Letztes Ereignis** | String | Zeitstempel + Rohdaten des Ereignisses |

## Fehlermeldung einrichten (Beispiel)

Auf der Variable "Fehlercode" ein Auslöser-Ereignis anlegen:

- Auslöser: Bei Variablenänderung
- Bedingung (z.B. im Skript): `if ($_IPS['VALUE'] != 0) { ... Alarm ... }`

Das gleiche gilt für "ENS Fehlercode" und "Isolationswiderstand"
(z.B. Alarm unter 1000 kOhm). Benachrichtigungen (Mail, Push, Telegram, ...)
bleiben damit vollständig in IP-Symcon konfigurierbar, ohne dass das Modul
davon etwas wissen muss.

## Hinweise

- Die Zugangsdaten des alten Piko-Webinterface sind werksseitig
  `pvserver` / `pvwr`. Bitte ändern und im Modul hinterlegen.
- Das Webinterface des WR nutzt unverschlüsseltes HTTP - nur im lokalen
  Netzwerk verwenden, nie aus dem Internet erreichbar machen.
- Die Spaltensyntax von `LogDaten.dat` wurde von Firmware 4.12 abgeleitet:
  Reguläre Zeilen enden mit `..., AC S, Err, ENS S, ENS Err`, spaltenarme
  Zeilen sind Ereigniseinträge (Zeit, Ereigniscode, Zähler, Iso R).
  Die Textzuordnung der Fehlercodes ist in `module.php` erweiterbar.
- Fehlercodes (Auszug): 300 Isolationswiderstand zu gering,
  400 ENS-Netzstörung, 200 Übertemperatur.
