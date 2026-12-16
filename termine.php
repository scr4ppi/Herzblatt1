<?php
declare(strict_types=1);

/**
 * Herzblatt – Mini-Backend für den Aktuelles-Kalender (Strato Webspace / PHP 7.4+)
 *
 * Speichert Sondereinträge (z. B. Geschlossene Gesellschaft, Events, geänderte Zeiten)
 * DSGVO-konform und ohne externe Datenbank direkt in `termine.json`.
 *
 * Aufruf des versteckten Team-Panels auf der Website:
 *   - Direkt über die URL:  https://eure-domain.de/#team
 *   - Oder 5x schnell auf das ©-Zeichen im Footer klicken
 */

// =============================================================================
// 1. KONFIGURATION – Passwort bitte vor dem Live-Gang auf Strato anpassen!
// =============================================================================
$TEAM_PASSWORT = 'Herzblatt2026!';

// Optional: statt Klartext kann hier auch ein password_hash()-String stehen:
// $TEAM_PASSWORT_HASH = '';
$TEAM_PASSWORT_HASH = '';

$DATEI_PFAD = __DIR__ . '/termine.json';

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

function ladeTermine(string $pfad): array {
    if (!file_exists($pfad)) {
        return [];
    }
    $inhalt = @file_get_contents($pfad);
    if ($inhalt === false || trim($inhalt) === '') {
        return [];
    }
    $daten = json_decode($inhalt, true);
    return is_array($daten) ? $daten : [];
}

function speichereTermine(string $pfad, array $termine): bool {
    ksort($termine);
    $json = json_encode(
        empty($termine) ? new stdClass() : $termine,
        JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
    );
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
        $geschrieben = fwrite($fp, $json . "\n");
        fflush($fp);
        flock($fp, LOCK_UN);
        $ok = ($geschrieben !== false);
    }
    fclose($fp);
    return $ok;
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

// =============================================================================
// 3. ANFRAGEN VERARBEITEN (GET = Lesen für Besucher, POST = Team-Bearbeitung)
// =============================================================================
$methode = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($methode === 'GET') {
    $termine = ladeTermine($DATEI_PFAD);
    sendeAntwort([
        'ok' => true,
        'termine' => empty($termine) ? new stdClass() : $termine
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
$passwort = (string)($body['passwort'] ?? '');

if (!pruefePasswort($passwort, $TEAM_PASSWORT, $TEAM_PASSWORT_HASH)) {
    usleep(400000); // 0,4s Bremse gegen Passwort-Raten
    sendeAntwort(['ok' => false, 'fehler' => 'Das Passwort stimmt leider nicht.'], 401);
}

// Login-Prüfung
if ($aktion === 'login') {
    $termine = ladeTermine($DATEI_PFAD);
    sendeAntwort([
        'ok' => true,
        'termine' => empty($termine) ? new stdClass() : $termine
    ]);
}

// Termin speichern oder aktualisieren
if ($aktion === 'save') {
    $datum = trim((string)($body['datum'] ?? ''));
    if (!istGueltigesDatum($datum)) {
        sendeAntwort(['ok' => false, 'fehler' => 'Bitte ein gültiges Datum (JJJJ-MM-TT) wählen.'], 400);
    }

    $eintrag = $body['eintrag'] ?? null;
    if (!is_array($eintrag)) {
        sendeAntwort(['ok' => false, 'fehler' => 'Fehlende Termindaten.'], 400);
    }

    $erlaubteTypen = ['geschlossen', 'event', 'ruhe', 'offen', 'snack'];
    $typ = (string)($eintrag['typ'] ?? 'event');
    if (!in_array($typ, $erlaubteTypen, true)) {
        $typ = 'event';
    }

    $titel = bereinigeText($eintrag['titel'] ?? '', 120);
    $statusLabel = bereinigeText($eintrag['statusLabel'] ?? '', 60);
    $zeiten = bereinigeText($eintrag['zeiten'] ?? '', 120);
    $beschreibung = bereinigeText($eintrag['beschreibung'] ?? '', 500);

    if ($titel === '') {
        sendeAntwort(['ok' => false, 'fehler' => 'Bitte einen Titel angeben.'], 400);
    }

    $termine = ladeTermine($DATEI_PFAD);
    $termine[$datum] = [
        'typ' => $typ,
        'statusLabel' => $statusLabel,
        'titel' => $titel,
        'zeiten' => $zeiten,
        'beschreibung' => $beschreibung
    ];

    if (!speichereTermine($DATEI_PFAD, $termine)) {
        sendeAntwort([
            'ok' => false,
            'fehler' => 'termine.json konnte auf dem Server nicht gespeichert werden (Schreibrechte prüfen).'
        ], 500);
    }

    sendeAntwort([
        'ok' => true,
        'termine' => empty($termine) ? new stdClass() : $termine
    ]);
}

// Termin löschen (stellt wieder die normalen Wochentags-Öffnungszeiten her)
if ($aktion === 'delete') {
    $datum = trim((string)($body['datum'] ?? ''));
    if (!istGueltigesDatum($datum)) {
        sendeAntwort(['ok' => false, 'fehler' => 'Ungültiges Datum.'], 400);
    }

    $termine = ladeTermine($DATEI_PFAD);
    unset($termine[$datum]);

    if (!speichereTermine($DATEI_PFAD, $termine)) {
        sendeAntwort([
            'ok' => false,
            'fehler' => 'termine.json konnte auf dem Server nicht aktualisiert werden.'
        ], 500);
    }

    sendeAntwort([
        'ok' => true,
        'termine' => empty($termine) ? new stdClass() : $termine
    ]);
}

sendeAntwort(['ok' => false, 'fehler' => 'Unbekannte Aktion.'], 400);
