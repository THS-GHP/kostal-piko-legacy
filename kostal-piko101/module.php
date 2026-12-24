<?php

declare(strict_types=1);

/**
 * IP-Symcon Modul: Kostal PIKO 10.1 (Legacy, Firmware 4.x, alte Weboberfläche)
 *
 * Datenquellen:
 *  - http://<host>/index.fhtml     Live-Werte (Basic-Auth)
 *  - http://<host>/LogDaten.dat    Fehler-, ENS-, Isolations- und Ereignisdaten
 *
 * Fehler (z.B. 300 = Isolationswiderstand) werden aus LogDaten.dat gelesen
 * und in den Variablen "Fehlercode" / "Fehlertext" bereitgestellt.
 * Alarmierung erfolgt per Auslöser-Ereignis auf diesen Variablen.
 */

class Piko101Legacy extends IPSModule
{
    // Fehlercode-Texte (erweiterbar)
    private static $errorTexts = [
        300 => 'Isolationswiderstand zu gering',
        301 => 'Isolationswiderstand zu gering (Kurzzeit)',
        302 => 'Isolationsfehler',
        400 => 'ENS: Netzstörung (Spannung/Frequenz außerhalb der Grenzen)',
        401 => 'ENS: Netzwiederkehr erkannt',
        402 => 'ENS: Störung',
        410 => 'Netzspannung zu hoch',
        411 => 'Netzspannung zu niedrig',
        412 => 'Netzfrequenz zu hoch',
        413 => 'Netzfrequenz zu niedrig',
        421 => 'Netz-Überfrequenz',
        200 => 'Übertemperatur',
        201 => 'Temperaturstörung',
    ];

    public function Create()
    {
        // Nie diese Zeile entfernen!
        parent::Create();

        $this->RegisterPropertyString('host', '');
        $this->RegisterPropertyString('user', 'pvserver');
        $this->RegisterPropertyString('password', '');
        $this->RegisterPropertyInteger('statusTimer', 15);
        $this->RegisterPropertyInteger('logTimer', 60);

        $this->RegisterAttributeInteger('LastLogLines', -1);

        $this->RegisterTimer('StatusUpdateTimer', 0, 'KPL101_UpdateStatus($_IPS[\'TARGET\']);');
        $this->RegisterTimer('LogUpdateTimer', 0, 'KPL101_UpdateLog($_IPS[\'TARGET\']);');
    }

    public function ApplyChanges()
    {
        // Nie diese Zeile entfernen!
        parent::ApplyChanges();

        $host = $this->ReadPropertyString('host');

        if (strlen($host) == 0) {
            $this->SetStatus(201); // Host nicht konfiguriert
            $this->SetTimerInterval('StatusUpdateTimer', 0);
            $this->SetTimerInterval('LogUpdateTimer', 0);
            return;
        }

        $this->RegisterProfile();

        // Live-Werte (index.fhtml)
        $this->RegisterVariableString('powerStatus', $this->Translate('Status'), '', 1);
        $this->RegisterVariableFloat('powerActual', $this->Translate('AC Leistung aktuell'), '~Watt.3680', 2);
        $this->RegisterVariableFloat('outputAll', $this->Translate('Gesamtertrag'), '~Electricity', 3);
        $this->RegisterVariableFloat('outputDay', $this->Translate('Tagesertrag'), '~Electricity', 4);
        $this->RegisterVariableFloat('l1Voltage', $this->Translate('L1 Spannung'), '~Volt', 5);
        $this->RegisterVariableFloat('l1Power', $this->Translate('L1 Leistung'), '~Watt.3680', 6);
        $this->RegisterVariableFloat('l2Voltage', $this->Translate('L2 Spannung'), '~Volt', 7);
        $this->RegisterVariableFloat('l2Power', $this->Translate('L2 Leistung'), '~Watt.3680', 8);
        $this->RegisterVariableFloat('l3Voltage', $this->Translate('L3 Spannung'), '~Volt', 9);
        $this->RegisterVariableFloat('l3Power', $this->Translate('L3 Leistung'), '~Watt.3680', 10);
        $this->RegisterVariableFloat('s1Voltage', $this->Translate('String 1 Spannung'), '~Volt', 11);
        $this->RegisterVariableFloat('s1Current', $this->Translate('String 1 Strom'), '~Ampere', 12);
        $this->RegisterVariableFloat('s2Voltage', $this->Translate('String 2 Spannung'), '~Volt', 13);
        $this->RegisterVariableFloat('s2Current', $this->Translate('String 2 Strom'), '~Ampere', 14);
        $this->RegisterVariableFloat('s3Voltage', $this->Translate('String 3 Spannung'), '~Volt', 15);
        $this->RegisterVariableFloat('s3Current', $this->Translate('String 3 Strom'), '~Ampere', 16);

        // Fehlerdaten (LogDaten.dat)
        $this->RegisterVariableFloat('gridFrequency', $this->Translate('Netzfrequenz'), '~Hertz', 19);
        $this->RegisterVariableInteger('errorCode', $this->Translate('Fehlercode'), '', 20);
        $this->RegisterVariableString('errorText', $this->Translate('Fehlertext'), '', 21);
        $this->RegisterVariableInteger('ensError', $this->Translate('ENS Fehlercode'), '', 22);
        $this->RegisterVariableFloat('isoResistance', $this->Translate('Isolationswiderstand'), 'KPL.kOhm', 23);
        $this->RegisterVariableString('lastEvent', $this->Translate('Letztes Ereignis'), '', 24);
        $this->RegisterVariableString('ensErrorText', $this->Translate('ENS Fehlertext'), '', 25);

        $this->SetTimerInterval('StatusUpdateTimer', $this->ReadPropertyInteger('statusTimer') * 1000);
        $this->SetTimerInterval('LogUpdateTimer', $this->ReadPropertyInteger('logTimer') * 1000);

        $this->SetStatus(102);
    }

    /**
     * Live-Werte von /index.fhtml abfragen.
     */
    public function UpdateStatus()
    {
        $html = $this->FetchPage('index.fhtml');
        if ($html === false) {
            $this->SetStatus(204); // Keine Verbindung
            return;
        }
        if (strpos($html, 'aktuell') === false) {
            $this->SetStatus(205); // Antwort nicht interpretierbar (Login fehlgeschlagen?)
            $this->SendDebug('UpdateStatus', 'index.fhtml enthält keine erwarteten Werte (Login?)', 0);
            return;
        }

        // AC-Leistung aktuell
        $this->SetFloat('powerActual', $this->ExtractValue($html, 'aktuell</td>', 65));
        // Status (Einspeisung MPP, Warten, Leerlauf, Störung, ...)
        $status = $this->ExtractValue($html, 'Status</td>', 33);
        if ($status !== null) {
            $this->SetValue('powerStatus', ($status === 'x x x') ? 'unbekannt' : trim((string) $status));
        }
        // Gesamtertrag / Tagesertrag
        $this->SetFloat('outputAll', $this->ExtractValue($html, 'Gesamtenergie</td>', 70));
        $this->SetFloat('outputDay', $this->ExtractValue($html, 'Tagesenergie</td>', 70));

        // Reihenfolge wie in der Startseite: S1 U, L1 U, S1 I, L1 P, S2 U, L2 U, S2 I, L2 P, S3 U, L3 U, S3 I, L3 P
        $p = 0;
        $p = $this->ChainFloat($html, $p, 'Spannung</td>', 66, 's1Voltage');
        $p = $this->ChainFloat($html, $p, 'Spannung</td>', 66, 'l1Voltage');
        $p = $this->ChainFloat($html, $p, 'Strom</td>', 63, 's1Current');
        $p = $this->ChainFloat($html, $p, 'Leistung</td>', 66, 'l1Power');
        $p = $this->ChainFloat($html, $p, 'Spannung</td>', 66, 's2Voltage');
        $p = $this->ChainFloat($html, $p, 'Spannung</td>', 66, 'l2Voltage');
        $p = $this->ChainFloat($html, $p, 'Strom</td>', 63, 's2Current');
        $p = $this->ChainFloat($html, $p, 'Leistung</td>', 66, 'l2Power');
        $p = $this->ChainFloat($html, $p, 'Spannung</td>', 66, 's3Voltage');
        $p = $this->ChainFloat($html, $p, 'Spannung</td>', 66, 'l3Voltage');
        $p = $this->ChainFloat($html, $p, 'Strom</td>', 63, 's3Current');
        $this->ChainFloat($html, $p, 'Leistung</td>', 66, 'l3Power');

        $this->SetStatus(102);
    }

    /**
     * Fehler-, ENS-, Isolations- und Ereignisdaten aus /LogDaten.dat auswerten.
     */
    public function UpdateLog()
    {
        $data = $this->FetchPage('LogDaten.dat');
        if ($data === false) {
            $this->SendDebug('UpdateLog', 'LogDaten.dat nicht abrufbar', 0);
            return;
        }

        $lines = array_values(array_filter(array_map('trim', explode("\n", $data)), function ($l) {
            return strlen($l) > 0;
        }));
        $lineCount = count($lines);
        $lastLines = $this->ReadAttributeInteger('LastLogLines');

        if ($lineCount < $lastLines) {
            // Log wurde vom WR gekürzt/rotiert -> nur Zähler anpassen, nicht alles neu alarmieren
            $this->SendDebug('UpdateLog', 'Log kleiner als vorher (' . $lineCount . ' < ' . $lastLines . '), Rotation angenommen', 0);
            $lastLines = max(0, $lineCount - 96);   // letzte 24 h bewerten
        }

        $newError = null;
        $newEnsError = null;
        $newEvent = null;

        // Erstabruf: nur die letzten 96 Zeilen (= 24 h bei 15-Min-Intervall) bewerten,
        // damit das historische Archiv keine Fehlalarme ausloest.
        if ($lastLines == 0 && $lineCount > 96) {
            $lastLines = $lineCount - 96;
            $this->SendDebug('UpdateLog', 'Erstabruf: bewerte nur letzte 96 Zeilen', 0);
        }

        // Zeilen mit allen Spalten enden mit: ..., AC S, Err, ENS S, ENS Err
        for ($i = max(0, $lastLines); $i < $lineCount; $i++) {
            $fields = preg_split('/\t+/', $lines[$i]);
            $n = count($fields);

            if ($n < 20) {
                // Spaltenarme Zeile = Ereigniseintrag (Zeit, Code, Zähler, Iso R)
                $newEvent = $this->DecodeEventLine($fields);
                $codeNum = ($n >= 2) ? $this->EventCodeToNumber(trim((string) $fields[1])) : null;
                if ($codeNum !== null && $codeNum > 0) {
                    $newEnsError = $codeNum;
                }
                continue;
            }

            // Reale Struktur (verifiziert am Log vom 24.12.2026, 38 Felder je Messzeile):
            // 0-basiert: 28=IAC F, 34=AC S, 35=Err, 36=ENS S, 37=ENS Err
            $err    = ($n > 35) ? (int) $fields[35] : 0;
            $acS    = ($n > 34) ? (int) $fields[34] : 0;
            $ensS   = ($n > 36) ? (int) $fields[36] : 0;
            $ensErr = ($n > 37) ? (int) $fields[37] : 0;

            // Netzfrequenz aus Spalte 28 (z.B. 50.0 Hz)
            if ($n > 28 && is_numeric(trim($fields[28]))) {
                $freq = (float) trim($fields[28]);
                if ($freq > 40 && $freq < 70) {
                    $this->SetValue('gridFrequency', $freq);
                }
            }

            // Semantische Pruefung: echte Fehlercodes liegen im Bereich 1..500.
            if ($err > 0 && $err <= 500) {
                $newError = $err;
                if (is_numeric($fields[0])) {
                    $newEvent = date('d.m.Y H:i:s', (int) $fields[0]) . ' Err=' . $err . ' AC-S=' . $acS;
                }
            } elseif ($err > 500) {
                $this->SendDebug('UpdateLog', 'Statuscode ignoriert: ' . $err, 0);
            }
            if ($ensErr > 0 && $ensErr <= 500) {
                $newEnsError = $ensErr;
                if ($newEvent === null && is_numeric($fields[0])) {
                    $newEvent = date('d.m.Y H:i:s', (int) $fields[0]) . ' ENS-Err=' . $ensErr . ' ENS-S=' . $ensS;
                }
            }
        }

        // Werte übernehmen: Letzter Fehler "gewinnt"
        // Kein neuer Fehler -> Fehlercode zuruecksetzen (0 = alles ok)
        $this->SetValue('errorCode', $newError ?? 0);
        $this->SetValue('errorText', ($newError !== null) ? $this->ErrorText($newError) : '');
        if ($newEnsError !== null) {
            $this->SetValue('ensError', $newEnsError);
        }
        $this->SetValue('ensErrorText', ($newEnsError !== null) ? $this->ErrorText($newEnsError) : '');
        if ($newEvent !== null) {
            $this->SetValue('lastEvent', $newEvent);
        }

        // Isolationswiderstand aus der letzten Ereigniszeile des gesamten Logs
        $isoFromEvents = $this->FindLastIsoResistance($lines);
        if ($isoFromEvents !== null) {
            $this->SetValue('isoResistance', $isoFromEvents);
        }

        $this->WriteAttributeInteger('LastLogLines', $lineCount);
    }

    // ============ Hilfsfunktionen ============

    private function FetchPage(string $page)
    {
        $host = $this->ReadPropertyString('host');
        $user = $this->ReadPropertyString('user');
        $password = $this->ReadPropertyString('password');

        $url = 'http://' . rawurlencode($user) . ':' . rawurlencode($password) . '@' . $host . '/' . $page;
        $context = stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true]]);

        // Alter Piko-Webserver: antwortet haeufig mit "service busy".
        // -> bis zu 3 Versuche im Abstand von 2 Sekunden.
        for ($try = 1; $try <= 3; $try++) {
            $data = @file_get_contents($url, false, $context);
            if ($data !== false && strlen($data) >= 50
                && stripos($data, 'service busy') === false
                && stripos($data, 'nicht verf') === false) {
                return $data;
            }
            if ($try < 3) {
                $this->SendDebug('FetchPage', $page . ': WR beschaeftigt, Versuch ' . $try . '/3...', 0);
                sleep(2);
            }
        }
        $this->SendDebug('FetchPage', $page . ' nicht abrufbar (' . $host . ')', 0);
        return false;
    }

    /**
     * Wert nach einem Tabellen-Label extrahieren (Alte Piko-Weboberfläche).
     */
    private function ExtractValue(string $html, string $needle, int $offset, int $startPos = 0)
    {
        $pos1 = strpos($html, $needle, $startPos);
        if ($pos1 === false) {
            return null;
        }
        $pos2 = strpos($html, '</td>', $pos1 + 20);
        if ($pos2 === false) {
            return null;
        }
        $data = substr($html, $pos1 + $offset, $pos2 - $pos1 - $offset);
        return trim($data);
    }

    /**
     * Aufeinanderfolgende Werte: gibt die nächste Suchposition zurück.
     */
    private function ChainFloat(string $html, int $startPos, string $needle, int $offset, string $ident)
    {
        $pos1 = strpos($html, $needle, $startPos);
        if ($pos1 === false) {
            return $startPos;
        }
        $raw = $this->ExtractValue($html, $needle, $offset, $startPos);
        if ($raw !== null) {
            $this->SetFloat($ident, $raw);
        }
        return $pos1 + strlen($needle);
    }

    private function SetFloat(string $ident, $raw)
    {
        if ($raw === null) {
            return;
        }
        $raw = trim((string) $raw);
        if ($raw === '' || $raw === 'x x x') {
            $value = 0.0;
        } else {
            // Deutsches Dezimalkomma in Punkt umwandeln
            $value = (float) str_replace(',', '.', $raw);
        }
        $this->SetValue($ident, $value);
    }

    private function ErrorText(int $code): string
    {
        if (isset(self::$errorTexts[$code])) {
            return $code . ' - ' . self::$errorTexts[$code];
        }
        return $code . ' - Unbekannter Fehler';
    }

    /**
     * Ereigniszeile (z.B. "1282331470 ... 80000400h 117030 2287") dekodieren.
     * Spaltenarme Zeilen enthalten am Ende: Ereigniscode, Zähler, Isolationswiderstand.
     */
    private function DecodeEventLine(array $fields): string
    {
        $n = count($fields);
        $time = (isset($fields[0]) && is_numeric($fields[0])) ? date('d.m.Y H:i:s', (int) $fields[0]) : 'unbekannte Zeit';
        $code = ($n >= 3) ? trim((string) $fields[$n - 3]) : '';
        $codeNum = $this->EventCodeToNumber($code);
        $text = $time . ' Ereignis ' . $code;
        if ($codeNum !== null) {
            $text .= ' (Fehler ' . $codeNum . ': ' . $this->ErrorText($codeNum) . ')';
        }
        return $text;
    }

    /**
     * "80000400h" -> 400 (die hinteren Stellen sind die Fehlernummer).
     */
    private function EventCodeToNumber(string $code)
    {
        $code = trim($code, " \th");
        if ($code === '' || !preg_match('/^([0-9A-Fa-f]+)h?$/u', $code, $m)) {
            return null;
        }
        $digits = $m[1];
        if (strlen($digits) > 4) {
            $digits = substr($digits, -4); // "80000300" -> "0300"
        }
        return (int) $digits;
    }

    /**
     * Isolationswiderstand aus der letzten Ereigniszeile im gesamten Log suchen.
     */
    private function FindLastIsoResistance(array $lines)
    {
        for ($i = count($lines) - 1; $i >= 1; $i--) {
            $fields = preg_split('/\t+/', $lines[$i]);
            $n = count($fields);
            // Ereigniszeilen: letztes Feld ist der Isolationswiderstand in kOhm
            if ($n >= 4 && $n < 20 && is_numeric($fields[$n - 1])) {
                $code = trim((string) $fields[$n - 3]);
                if (preg_match('/h$/u', $code)) {
                    return (float) $fields[$n - 1];
                }
            }
        }
        return null;
    }

    private function RegisterProfile()
    {
        if (!IPS_VariableProfileExists('KPL.kOhm')) {
            IPS_CreateVariableProfile('KPL.kOhm', 2);
            IPS_SetVariableProfileText('KPL.kOhm', '', ' kOhm');
            IPS_SetVariableProfileDigits('KPL.kOhm', 0);
        }
    }
}
