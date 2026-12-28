<?php
declare(strict_types=1);

/**
 * Herzblatt – Tischreservierungs-Backend (Strato Webspace / PHP 7.4+)
 *
 * Speichert Tischbuchungen DSGVO-konform und ohne externe Datenbank in
 * `reservierungen.json` sowie Einstellungen (z. B. Außenbereich an/aus)
 * in `einstellungen.json`.
 *
 * Öffentlicher Abruf (GET) liefert KEINE personenbezogenen Daten, sondern nur
 * die belegten Tisch-IDs für den gewählten Tag + Einstellungen.
 *
 * Architektur-Hinweis:
 *   Aktuell gilt kein festes Zeitslot-Limit (ein gebuchter Tisch ist für den
 *   jeweiligen Abend reserviert; `uhrzeit` zeigt dem Team, ab wann der Tisch
 *   benötigt wird). Das Feld `dauerMinuten` (aktuell null) ist bereits
 *   vorbereitet, damit später problemlos Zeitslots aktiviert werden können.
 */

// =============================================================================
// 1. KONFIGURATION
// =============================================================================
$TEAM_PASSWORT = 'Herzblatt2026!';
$TEAM_PASSWORT_HASH = '';
if (file_exists(__DIR__ . '/team-config.php')) {
    require_once __DIR__ . '/team-config.php';
}

$RES_PFAD = __DIR__ . '/reservierungen.json';
$SETTINGS_PFAD = __DIR__ . '/einstellungen.json';
$TERMINE_PFAD = __DIR__ . '/termine.json';

// Alle verfügbaren Tische (Innen exakt nach Tischplan; Außen als erweiterbarer Plan)
$TISCHE = [
    // Innenbereich (exakt laut hochgeladenem Innen-Tischplan)
    'innen-1'  => ['bereich' => 'innen', 'nummer' => '1',  'plaetze' => 6],
    'innen-2'  => ['bereich' => 'innen', 'nummer' => '2',  'plaetze' => 5],
    'innen-3'  => ['bereich' => 'innen', 'nummer' => '3',  'plaetze' => 8],
    'innen-4'  => ['bereich' => 'innen', 'nummer' => '4',  'plaetze' => 5],
    'innen-5'  => ['bereich' => 'innen', 'nummer' => '5',  'plaetze' => 6],
    'innen-6'  => ['bereich' => 'innen', 'nummer' => '6',  'plaetze' => 5],
    'innen-7'  => ['bereich' => 'innen', 'nummer' => '7',  'plaetze' => 5],
    'innen-8'  => ['bereich' => 'innen', 'nummer' => '8',  'plaetze' => 4],
    'innen-9'  => ['bereich' => 'innen', 'nummer' => '9',  'plaetze' => 4],
    'innen-10' => ['bereich' => 'innen', 'nummer' => '10', 'plaetze' => 2],
    'innen-11' => ['bereich' => 'innen', 'nummer' => '11', 'plaetze' => 3],
    'innen-12' => ['bereich' => 'innen', 'nummer' => '12', 'plaetze' => 1],
    'innen-13' => ['bereich' => 'innen', 'nummer' => '13', 'plaetze' => 1],
    'innen-14' => ['bereich' => 'innen', 'nummer' => '14', 'plaetze' => 1],
    'innen-15' => ['bereich' => 'innen', 'nummer' => '15', 'plaetze' => 1],
    'innen-16' => ['bereich' => 'innen', 'nummer' => '16', 'plaetze' => 1],

    // Außenbereich / Biergarten (~90 Sitzplätze; leicht anpassbar an finalen Außenplan)
    'aussen-A1'  => ['bereich' => 'aussen', 'nummer' => 'A1',  'plaetze' => 6],
    'aussen-A2'  => ['bereich' => 'aussen', 'nummer' => 'A2',  'plaetze' => 6],
    'aussen-A3'  => ['bereich' => 'aussen', 'nummer' => 'A3',  'plaetze' => 8],
    'aussen-A4'  => ['bereich' => 'aussen', 'nummer' => 'A4',  'plaetze' => 8],
    'aussen-A5'  => ['bereich' => 'aussen', 'nummer' => 'A5',  'plaetze' => 6],
    'aussen-A6'  => ['bereich' => 'aussen', 'nummer' => 'A6',  'plaetze' => 6],
    'aussen-A7'  => ['bereich' => 'aussen', 'nummer' => 'A7',  'plaetze' => 4],
    'aussen-A8'  => ['bereich' => 'aussen', 'nummer' => 'A8',  'plaetze' => 4],
    'aussen-A9'  => ['bereich' => 'aussen', 'nummer' => 'A9',  'plaetze' => 4],
    'aussen-A10' => ['bereich' => 'aussen', 'nummer' => 'A10', 'plaetze' => 4],
    'aussen-A11' => ['bereich' => 'aussen', 'nummer' => 'A11', 'plaetze' => 6],
    'aussen-A12' => ['bereich' => 'aussen', 'nummer' => 'A12', 'plaetze' => 6],
    'aussen-A13' => ['bereich' => 'aussen', 'nummer' => 'A13', 'plaetze' => 8],
    'aussen-A14' => ['bereich' => 'aussen', 'nummer' => 'A14', 'plaetze' => 6],
    'aussen-A15' => ['bereich' => 'aussen', 'nummer' => 'A15', 'plaetze' => 4],
    'aussen-A16' => ['bereich' => 'aussen', 'nummer' => 'A16', 'plaetze' => 4],
];

// =============================================================================
// 2. HEADER & HILFSFUNKTIONEN
// =============================================================================
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

function sendeAntwort(array $daten, int $status = 200): void {
    http_response_code($status);
    echo json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

function pruefePasswort(string $eingabe, string $klartext, string $hash): bool {
    if ($hash !== '') {
        return password_verify($eingabe, $hash);
    }
    return hash_equals($klartext, $eingabe);
}

function bereinigeText($wert, int $maxLen): string {
    $text = trim(strip_tags((string)$wert));
    if (function_exists('mb_substr')) {
        return mb_substr($text, 0, $maxLen, 'UTF-8');
    }
    return substr($text, 0, $maxLen);
}

function istGueltigesDatum(string $datum): bool {
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $datum, $m)) {
        return false;
    }
    return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

function istGueltigeUhrzeit(string $uhrzeit): bool {
    return (bool)preg_match('/^(1[7-9]|2[0-3]):(00|15|30|45)$/', $uhrzeit);
}

function ladeJsonDatei(string $pfad, array $fallback): array {
    if (!file_exists($pfad)) {
        return $fallback;
    }
    $inhalt = @file_get_contents($pfad);
    if ($inhalt === false || trim($inhalt) === '') {
        return $fallback;
    }
    $daten = json_decode($inhalt, true);
    return is_array($daten) ? $daten : $fallback;
}

function speichereJsonDatei(string $pfad, array $daten): bool {
    $json = json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($json === false) {
        return false;
    }
    $fp = @fopen($pfad, 'c+');
    if ($fp === false) {
        return false;
    }
    $ok = false;
    if (flock($fp, LOCK_EX)) {
        ftruncate($fp, 0);
        rewind($fp);
        $ok = (fwrite($fp, $json . "\n") !== false);
        fflush($fp);
        flock($fp, LOCK_UN);
    }
    fclose($fp);
    return $ok;
}

function ladeEinstellungen(string $pfad): array {
    $roh = ladeJsonDatei($pfad, ['aussenAktiv' => false]);
    return [
        'aussenAktiv' => (bool)($roh['aussenAktiv'] ?? false),
    ];
}

function pruefeTagBuchbar(string $datum, string $terminePfad): ?string {
    $termine = ladeJsonDatei($terminePfad, []);
    if (isset($termine[$datum]) && is_array($termine[$datum])) {
        $typ = (string)($termine[$datum]['typ'] ?? '');
        if ($typ === 'geschlossen') {
            return 'An diesem Tag haben wir eine geschlossene Gesellschaft – es sind leider keine Tischreservierungen möglich.';
        }
        if ($typ === 'ruhe') {
            return 'An diesem Tag haben wir einen außerordentlichen Ruhetag.';
        }
        return null; // Sondertermin erlaubt Buchung (z. B. Event / geänderte Zeiten)
    }

    $ts = strtotime($datum);
    if ($ts === false) {
        return 'Ungültiges Datum.';
    }
    $dow = (int)date('w', $ts); // 0 = So, 1 = Mo
    if ($dow === 0 || $dow === 1) {
        return 'Sonntag und Montag sind unsere Ruhetage. Ab Dienstag um 17:00 Uhr sind wir wieder für euch da!';
    }
    return null;
}

// =============================================================================
// 3. ANFRAGEN VERARBEITEN
// =============================================================================
$methode = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// Öffentlicher Abruf: nur belegte Tisch-IDs & Einstellungen (DSGVO-konform)
if ($methode === 'GET') {
    $datum = trim((string)($_GET['datum'] ?? ''));
    $einstellungen = ladeEinstellungen($SETTINGS_PFAD);

    $belegt = [];
    if ($datum !== '' && istGueltigesDatum($datum)) {
        $alle = ladeJsonDatei($RES_PFAD, []);
        foreach ($alle as $r) {
            if (is_array($r) && ($r['datum'] ?? '') === $datum && !empty($r['tischId'])) {
                $belegt[] = (string)$r['tischId'];
            }
        }
    }

    sendeAntwort([
        'ok' => true,
        'einstellungen' => $einstellungen,
        'belegteTische' => array_values(array_unique($belegt)),
    ]);
}

if ($methode !== 'POST') {
    sendeAntwort(['ok' => false, 'fehler' => 'Methode nicht erlaubt.'], 405);
}

$roh = file_get_contents('php://input');
$body = json_decode($roh ?: '', true);
if (!is_array($body)) {
    sendeAntwort(['ok' => false, 'fehler' => 'Ungültige Anfrage.'], 400);
}

$aktion = (string)($body['action'] ?? '');

// -----------------------------------------------------------------------------
// A) ÖFFENTLICHE GAST-BUCHUNG (action = "book")
// -----------------------------------------------------------------------------
if ($aktion === 'book') {
    $datum = trim((string)($body['datum'] ?? ''));
    $uhrzeit = trim((string)($body['uhrzeit'] ?? ''));
    $tischId = trim((string)($body['tischId'] ?? ''));
    $personen = (int)($body['personen'] ?? 0);
    $name = bereinigeText($body['name'] ?? '', 100);
    $telefon = bereinigeText($body['telefon'] ?? '', 40);
    $email = bereinigeText($body['email'] ?? '', 120);
    $notiz = bereinigeText($body['notiz'] ?? '', 300);

    if (!istGueltigesDatum($datum)) {
        sendeAntwort(['ok' => false, 'fehler' => 'Bitte wähle ein gültiges Datum aus.'], 400);
    }
    if ($datum < date('Y-m-d')) {
        sendeAntwort(['ok' => false, 'fehler' => 'Das gewählte Datum liegt in der Vergangenheit.'], 400);
    }

    $sperrGrund = pruefeTagBuchbar($datum, $TERMINE_PFAD);
    if ($sperrGrund !== null) {
        sendeAntwort(['ok' => false, 'fehler' => $sperrGrund], 400);
    }

    if ($personen < 1) {
        sendeAntwort(['ok' => false, 'fehler' => 'Bitte gib die Personenanzahl an.'], 400);
    }
    if ($personen > 8) {
        sendeAntwort([
            'ok' => false,
            'fehler' => 'Für Gruppen ab 9 Personen bitten wir um eine individuelle Anfrage über unser Veranstaltungsformular oder per Telefon.'
        ], 400);
    }
    if (!istGueltigeUhrzeit($uhrzeit)) {
        sendeAntwort(['ok' => false, 'fehler' => 'Bitte wähle eine gültige Uhrzeit aus.'], 400);
    }
    if (!isset($TISCHE[$tischId])) {
        sendeAntwort(['ok' => false, 'fehler' => 'Bitte wähle einen verfügbaren Tisch aus.'], 400);
    }

    $tisch = $TISCHE[$tischId];
    $einstellungen = ladeEinstellungen($SETTINGS_PFAD);
    if ($tisch['bereich'] === 'aussen' && !$einstellungen['aussenAktiv']) {
        sendeAntwort(['ok' => false, 'fehler' => 'Der Außenbereich ist aktuell (z. B. Winterpause) nicht für Reservierungen freigegeben.'], 400);
    }
    if ($tisch['plaetze'] < $personen) {
        sendeAntwort(['ok' => false, 'fehler' => 'Dieser Tisch hat leider zu wenige Plätze für eure Gruppengröße.'], 400);
    }
    if ($name === '' || ($telefon === '' && $email === '')) {
        sendeAntwort(['ok' => false, 'fehler' => 'Bitte gib deinen Namen sowie Telefonnummer oder E-Mail-Adresse an.'], 400);
    }

    // Atomares Sperren, Prüfen auf Doppelbuchung & Speichern
    $fp = @fopen($RES_PFAD, 'c+');
    if ($fp === false) {
        sendeAntwort(['ok' => false, 'fehler' => 'reservierungen.json konnte auf dem Server nicht geöffnet werden.'], 500);
    }

    $buchung = null;
    $doppelt = false;
    if (flock($fp, LOCK_EX)) {
        $inhalt = stream_get_contents($fp);
        $alle = json_decode($inhalt ?: '[]', true);
        if (!is_array($alle)) {
            $alle = [];
        }

        foreach ($alle as $r) {
            if (is_array($r) && ($r['datum'] ?? '') === $datum && ($r['tischId'] ?? '') === $tischId) {
                $doppelt = true;
                break;
            }
        }

        if (!$doppelt) {
            $code = 'HB-' . str_replace('-', '', $datum) . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
            $buchung = [
                'id' => $code,
                'datum' => $datum,
                'uhrzeit' => $uhrzeit,
                'dauerMinuten' => null, // Vorbereitet für spätere Zeitslots
                'bereich' => $tisch['bereich'],
                'tischId' => $tischId,
                'tischNummer' => $tisch['nummer'],
                'personen' => $personen,
                'name' => $name,
                'telefon' => $telefon,
                'email' => $email,
                'notiz' => $notiz,
                'erstelltAm' => date('c'),
            ];
            $alle[] = $buchung;

            usort($alle, static function ($a, $b) {
                return strcmp(($a['datum'] ?? '') . ' ' . ($a['uhrzeit'] ?? ''), ($b['datum'] ?? '') . ' ' . ($b['uhrzeit'] ?? ''));
            });

            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($alle, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");
            fflush($fp);
        }
        flock($fp, LOCK_UN);
    }
    fclose($fp);

    if ($doppelt) {
        sendeAntwort(['ok' => false, 'fehler' => 'Dieser Tisch wurde gerade eben schon reserviert. Bitte wähle einen anderen freien Tisch.'], 409);
    }
    if ($buchung === null) {
        sendeAntwort(['ok' => false, 'fehler' => 'Reservierung konnte nicht gespeichert werden.'], 500);
    }

    sendeAntwort([
        'ok' => true,
        'buchung' => [
            'id' => $buchung['id'],
            'datum' => $buchung['datum'],
            'uhrzeit' => $buchung['uhrzeit'],
            'bereich' => $buchung['bereich'],
            'tischId' => $buchung['tischId'],
            'tischNummer' => $buchung['tischNummer'],
            'personen' => $buchung['personen'],
        ],
    ]);
}

// -----------------------------------------------------------------------------
// B) TEAM-AKTIONEN (passwortgeschützt: list, delete, settings)
// -----------------------------------------------------------------------------
$passwort = (string)($body['passwort'] ?? '');
if (!pruefePasswort($passwort, $TEAM_PASSWORT, $TEAM_PASSWORT_HASH)) {
    usleep(400000);
    sendeAntwort(['ok' => false, 'fehler' => 'Das Passwort stimmt leider nicht.'], 401);
}

if ($aktion === 'list') {
    $alle = ladeJsonDatei($RES_PFAD, []);
    $einstellungen = ladeEinstellungen($SETTINGS_PFAD);
    sendeAntwort([
        'ok' => true,
        'reservierungen' => array_values($alle),
        'einstellungen' => $einstellungen,
    ]);
}

if ($aktion === 'delete') {
    $id = trim((string)($body['id'] ?? ''));
    if ($id === '') {
        sendeAntwort(['ok' => false, 'fehler' => 'Fehlende Buchungs-ID.'], 400);
    }
    $alle = ladeJsonDatei($RES_PFAD, []);
    $neu = array_values(array_filter($alle, static function ($r) use ($id) {
        return is_array($r) && ($r['id'] ?? '') !== $id;
    }));

    if (!speichereJsonDatei($RES_PFAD, $neu)) {
        sendeAntwort(['ok' => false, 'fehler' => 'reservierungen.json konnte nicht aktualisiert werden.'], 500);
    }

    sendeAntwort([
        'ok' => true,
        'reservierungen' => $neu,
        'einstellungen' => ladeEinstellungen($SETTINGS_PFAD),
    ]);
}

if ($aktion === 'settings') {
    $aussenAktiv = !empty($body['aussenAktiv']);
    $neuSettings = ['aussenAktiv' => $aussenAktiv];
    if (!speichereJsonDatei($SETTINGS_PFAD, $neuSettings)) {
        sendeAntwort(['ok' => false, 'fehler' => 'einstellungen.json konnte nicht gespeichert werden.'], 500);
    }
    sendeAntwort([
        'ok' => true,
        'einstellungen' => $neuSettings,
    ]);
}

sendeAntwort(['ok' => false, 'fehler' => 'Unbekannte Aktion.'], 400);
