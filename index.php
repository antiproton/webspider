<?php
/**
 * ============================================================
 * Projekt:      PHP WebSpider
 * Datei:        index.php
 * Beschreibung: Grafische Benutzeroberfläche des WebSpiders
 *
 * Erstellt am:  10.12.2026
 * Geändert am:  10.12.2026
 * Version:      1.1.0
 * Ersteller:    Dr. R. Urban / ChatGPT
 * Copyright:    (c) 2026 Dr. R. Urban
 * Lizenz:       MIT
 *
 * SPDX-License-Identifier: MIT
 *
 * Repository:
 * https://github.com/antiproton/webspider
 *
 * Voraussetzungen:
 * PHP 8.3, PDO, MySQL, JavaScript
 * ============================================================
 *
 * Änderungshistorie:
 *
 * 1.0.0 - 10.12.2026
 *         Ersterstellung
 *
 * 1.1.0 - 10.12.2026
 *         Grafische Crawler-Steuerung
 *         Start- und Stoppfunktion
 *         Live-Fortschrittsanzeige
 *         Medienzähler
 *         Laufzeitanzeige
 *         Live-Protokoll
 *         Domainübergreifende Suche
 *         Datenbank-Fehlerbehandlung
 *         CSRF-Schutz bei Anmeldung und Abmeldung
 *
 * ============================================================
 */

declare(strict_types=1);

require_once __DIR__ . '/lib.php';

start_session();

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$error = '';
$msg = '';

/* ============================================================
 * Administrator-Anmeldung
 * ============================================================ */

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    isset($_POST['login'])
) {
    check_csrf();

    $password = $_POST['password'] ?? '';

    if (
        is_string($password) &&
        hash_equals(
            (string) cfg()['admin_password'],
            $password
        )
    ) {
        session_regenerate_id(true);

        $_SESSION['ok'] = true;

        $_SESSION['csrf'] =
            bin2hex(random_bytes(32));

        header('Location: index.php');
        exit;
    }

    $error = 'Passwort falsch.';
}


/* ============================================================
 * Administrator-Abmeldung
 * ============================================================ */

if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    isset($_POST['logout'])
) {
    check_csrf();

    $_SESSION = [];

    session_destroy();

    header('Location: index.php');
    exit;
}


/* ============================================================
 * Anmeldemaske
 * ============================================================ */

if (empty($_SESSION['ok'])):
?>

<!DOCTYPE html>
<html lang="de">

<head>

<meta charset="UTF-8">

<meta name="viewport"
      content="width=device-width, initial-scale=1">

<title>WebSpider – Anmeldung</title>

<style>

* {
    box-sizing: border-box;
}

body {
    font-family: Arial, sans-serif;
    background: #eef2f6;
    display: grid;
    place-items: center;
    min-height: 100vh;
    margin: 0;
}

.login-box {
    background: white;
    padding: 35px;
    border-radius: 12px;
    width: min(400px, 92%);
    box-shadow: 0 5px 25px #00000015;
}

h1 {
    color: #185abc;
    margin-bottom: 5px;
}

input,
button {
    width: 100%;
    padding: 13px;
    margin-top: 15px;
    border-radius: 6px;
    border: 1px solid #cccccc;
    font-size: 15px;
}

button {
    background: #185abc;
    color: white;
    cursor: pointer;
    border: none;
}

.error {
    color: #b00020;
}

.version {
    color: #777777;
    font-size: 12px;
    margin-top: 20px;
    text-align: center;
}

</style>

</head>

<body>

<div class="login-box">

    <h1>PHP WebSpider</h1>

    <p>Administrator-Anmeldung</p>

    <?php if ($error !== ''): ?>

        <p class="error">
            <?= e($error) ?>
        </p>

    <?php endif; ?>

    <form method="post">

        <input type="hidden"
               name="csrf"
               value="<?= e(csrf_token()) ?>">

        <input type="password"
               name="password"
               placeholder="Administrator-Passwort"
               autocomplete="current-password"
               required>

        <button name="login" value="1">
            Anmelden
        </button>

    </form>

    <div class="version">
        Version 1.1.0 – MIT-Lizenz
    </div>

</div>

</body>
</html>

<?php

exit;

endif;


/* ============================================================
 * Anmeldung und Datenbankverbindung prüfen
 * ============================================================ */

require_login();

try {

    $pdo = db();

} catch (PDOException $exception) {

    error_log($exception->getMessage());

    http_response_code(503);

    exit(
        '<!DOCTYPE html>
        <html lang="de">
        <meta charset="UTF-8">
        <title>Datenbankfehler</title>
        <body style="font-family:Arial;padding:30px">
        <h1>Datenbankserver nicht erreichbar</h1>
        <p>Bitte überprüfe, ob MySQL in XAMPP
        gestartet wurde.</p>
        <p>Überprüfe gegebenenfalls auch
        die Datenbankeinstellungen.</p>
        <a href="index.php">Erneut versuchen</a>
        </body>
        </html>'
    );
}


/* ============================================================
 * Startadresse hinzufügen
 * ============================================================ */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    check_csrf();

    if (isset($_POST['add_seed'])) {

        $input = $_POST['url'] ?? '';

        $url = is_string($input)
            ? normalize_url($input)
            : null;

        if ($url === null) {

            $msg = 'Ungültige Internetadresse.';

        } else {

            try {

                $host = strtolower(
                    (string) parse_url(
                        $url,
                        PHP_URL_HOST
                    )
                );

                assert_public_host($host);

                $statement = $pdo->prepare(
                    'INSERT IGNORE INTO seeds
                    (url, host)
                    VALUES (?, ?)'
                );

                $statement->execute([
                    $url,
                    $host
                ]);

                $msg = $statement->rowCount() > 0
                    ? 'Startadresse gespeichert.'
                    : 'Startadresse bereits vorhanden.';

            } catch (Throwable $exception) {

                $msg = 'Fehler: ' .
                    $exception->getMessage();
            }
        }
    }


    /* ========================================================
     * Startadresse löschen
     * ======================================================== */

    if (isset($_POST['delete_seed'])) {

        $id = filter_var(
            $_POST['delete_seed'],
            FILTER_VALIDATE_INT
        );

        if ($id !== false && $id > 0) {

            $statement = $pdo->prepare(
                'DELETE FROM seeds WHERE id = ?'
            );

            $statement->execute([$id]);

            $msg = 'Startadresse gelöscht.';
        }
    }
}


/* ============================================================
 * Suchfilter auswerten
 * ============================================================ */

$q = isset($_GET['q']) && is_string($_GET['q'])
    ? trim($_GET['q'])
    : '';

$type = isset($_GET['type']) && is_string($_GET['type'])
    ? $_GET['type']
    : '';

$sql = 'SELECT * FROM media WHERE 1=1';

$args = [];

if ($q !== '') {

    $sql .= '
        AND (
            filename LIKE ?
            OR media_url LIKE ?
            OR page_url LIKE ?
        )
    ';

    $like = '%' . $q . '%';

    array_push(
        $args,
        $like,
        $like,
        $like
    );
}

if (in_array(
    $type,
    ['Bild', 'Datei', 'MP4'],
    true
)) {

    $sql .= ' AND media_type = ?';

    $args[] = $type;
}

$sql .= ' ORDER BY discovered_at DESC LIMIT 300';

$statement = $pdo->prepare($sql);

$statement->execute($args);

$items = $statement->fetchAll();

$seeds = $pdo->query(
    'SELECT * FROM seeds ORDER BY id DESC'
)->fetchAll();


/* ============================================================
 * Gesamtstatistik der Datenbank
 * ============================================================ */

$statistics = $pdo->query(
    "SELECT
        COUNT(*) AS total,
        COALESCE(SUM(media_type = 'Bild'), 0) AS images,
        COALESCE(SUM(media_type = 'MP4'), 0) AS videos,
        COALESCE(SUM(media_type = 'Datei'), 0) AS files
     FROM media"
)->fetch();

$csrf = csrf_token();

?>

<!DOCTYPE html>
<html lang="de">

<head>

<meta charset="UTF-8">

<meta name="viewport"
      content="width=device-width, initial-scale=1">

<title>PHP WebSpider 1.1.0</title>

<style>

* {
    box-sizing: border-box;
}

body {
    font: 15px Arial, sans-serif;
    margin: 0;
    background: #f0f3f7;
    color: #20242a;
}

.wrap {
    max-width: 1250px;
    margin: 25px auto;
    padding: 0 16px;
}

.panel,
.top {
    background: white;
    padding: 22px;
    border-radius: 10px;
    margin-bottom: 18px;
    box-shadow: 0 2px 12px #0000000c;
}

.top {
    display: flex;
    justify-content: space-between;
    align-items: center;
}

h1 {
    margin: 0 0 6px;
    color: #185abc;
}

h2 {
    margin-top: 0;
    font-size: 20px;
}

.small {
    color: #687080;
    font-size: 12px;
}

input,
select,
button {
    padding: 11px;
    border: 1px solid #ccd2da;
    border-radius: 6px;
    font-size: 14px;
}

button {
    background: #185abc;
    color: white;
    border: 0;
    cursor: pointer;
}

button:disabled {
    opacity: 0.45;
    cursor: not-allowed;
}

.btn-start {
    background: #218838;
}

.btn-stop,
.btn-delete {
    background: #bd303d;
}

.btn-delete {
    padding: 6px 10px;
    font-size: 12px;
}

.btn-secondary {
    background: #64748b;
}

.inline {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}

.inline input[type=url] {
    flex: 1;
    min-width: 220px;
}

.statistics {
    display: grid;
    grid-template-columns:
        repeat(auto-fit, minmax(135px, 1fr));
    gap: 12px;
    margin: 15px 0;
}

.stat {
    border: 1px solid #e0e5eb;
    border-radius: 8px;
    padding: 15px;
    background: #f8fafc;
}

.stat-value {
    font-size: 28px;
    font-weight: bold;
    margin-bottom: 5px;
    color: #185abc;
}

.stat-label {
    color: #687080;
    font-size: 13px;
}

.progress-track {
    background: #e4e9ef;
    height: 24px;
    border-radius: 6px;
    overflow: hidden;
    margin: 12px 0;
}

.progress-bar {
    background: #218838;
    color: white;
    width: 0%;
    height: 100%;
    text-align: center;
    line-height: 24px;
    font-size: 13px;
    transition: width 0.3s;
}

.status-line {
    padding: 12px;
    border-radius: 6px;
    background: #eef3f8;
    margin: 10px 0;
    overflow-wrap: anywhere;
}

.controls {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px;
    margin: 18px 0;
}

.controls button {
    min-width: 145px;
}

.log {
    background: #17212b;
    color: #a6e3a1;
    border-radius: 7px;
    padding: 15px;
    height: 240px;
    overflow-y: auto;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
    font: 13px Consolas, monospace;
}

.msg {
    padding: 12px;
    background: #eef3f8;
    border-radius: 6px;
}

.tablewrap {
    overflow: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
}

th,
td {
    text-align: left;
    padding: 12px;
    border-bottom: 1px solid #e5e7eb;
    vertical-align: middle;
}

th {
    background: #f3f5f8;
}

a {
    color: #185abc;
    overflow-wrap: anywhere;
}

.seed-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    padding: 10px 0;
    border-bottom: 1px solid #eeeeee;
    overflow-wrap: anywhere;
}

footer {
    color: #687080;
    text-align: center;
    font-size: 12px;
    padding: 20px;
}

</style>

</head>

<body>

<div class="wrap">


<!-- ========================================================
     Kopfbereich
     ======================================================== -->

<div class="top">

    <div>

        <h1>PHP WebSpider</h1>

        <div class="small">
            Media Search Engine – Version 1.1.0
        </div>

    </div>

    <form method="post">

        <input type="hidden"
               name="csrf"
               value="<?= e($csrf) ?>">

        <button class="btn-secondary"
                name="logout"
                value="1">
            Abmelden
        </button>

    </form>

</div>


<!-- ========================================================
     Gesamtstatistik
     ======================================================== -->

<div class="panel">

    <h2>Datenbankstatistik</h2>

    <div class="statistics">

        <div class="stat">

            <div class="stat-value">
                <?= (int) $statistics['total'] ?>
            </div>

            <div class="stat-label">
                Medien insgesamt
            </div>

        </div>

        <div class="stat">

            <div class="stat-value">
                <?= (int) $statistics['images'] ?>
            </div>

            <div class="stat-label">Bilder</div>

        </div>

        <div class="stat">

            <div class="stat-value">
                <?= (int) $statistics['videos'] ?>
            </div>

            <div class="stat-label">MP4-Videos</div>

        </div>

        <div class="stat">

            <div class="stat-value">
                <?= (int) $statistics['files'] ?>
            </div>

            <div class="stat-label">Dateien</div>

        </div>

    </div>

</div>


<!-- ========================================================
     Crawler-Steuerung
     ======================================================== -->

<div class="panel">

    <h2>Crawler-Steuerung</h2>

    <div id="crawlerStatus" class="status-line">
        Spider bereit.
    </div>

    <div class="statistics">

        <div class="stat">
            <div class="stat-value" id="pages">0</div>
            <div class="stat-label">Webseiten</div>
        </div>

        <div class="stat">
            <div class="stat-value" id="images">0</div>
            <div class="stat-label">Neue Bilder</div>
        </div>

        <div class="stat">
            <div class="stat-value" id="videos">0</div>
            <div class="stat-label">Neue MP4-Videos</div>
        </div>

        <div class="stat">
            <div class="stat-value" id="files">0</div>
            <div class="stat-label">Neue Dateien</div>
        </div>

        <div class="stat">
            <div class="stat-value" id="errors">0</div>
            <div class="stat-label">Fehler</div>
        </div>

        <div class="stat">
            <div class="stat-value" id="blocked">0</div>
            <div class="stat-label">Blockiert</div>
        </div>

        <div class="stat">
            <div class="stat-value" id="pending">0</div>
            <div class="stat-label">Warteschlange</div>
        </div>

    </div>

    <strong>Suchfortschritt</strong>

    <div class="progress-track">

        <div id="progressBar"
             class="progress-bar">
            0 %
        </div>

    </div>

    <p>
        Laufzeit:
        <strong id="elapsed">00:00:00</strong>
    </p>

    <p>
        Zuletzt bearbeitete Webseite:
    </p>

    <div id="currentUrl" class="status-line">
        Keine
    </div>

    <div class="controls">

        <button id="startButton"
                class="btn-start"
                type="button">
            ▶ Spider starten
        </button>

        <button id="stopButton"
                class="btn-stop"
                type="button"
                disabled>
            ■ Spider stoppen
        </button>

        <button id="refreshButton"
                class="btn-secondary"
                type="button">
            Ergebnisse aktualisieren
        </button>

        <label>

            <input type="checkbox"
                   id="external">

            Domainübergreifende Suche

        </label>

    </div>

    <p class="small">
        Maximale Adressen pro Suchlauf:
        <?= (int) cfg()['max_pages_per_run'] ?>

        |

        Suchtiefe:
        <?= (int) cfg()['max_depth'] ?>
    </p>

    <h3>Live-Protokoll</h3>

    <div id="log" class="log">Spider bereit.</div>

</div>


<!-- ========================================================
     Startadressen verwalten
     ======================================================== -->

<div class="panel">

    <h2>Startadressen</h2>

    <?php if ($msg !== ''): ?>

        <div class="msg">
            <?= e($msg) ?>
        </div>

    <?php endif; ?>

    <form class="inline" method="post">

        <input type="hidden"
               name="csrf"
               value="<?= e($csrf) ?>">

        <input type="url"
               name="url"
               placeholder="https://example.com/"
               required>

        <button name="add_seed" value="1">
            Hinzufügen
        </button>

    </form>

    <?php if (!$seeds): ?>

        <p>Keine Startadressen vorhanden.</p>

    <?php endif; ?>

    <?php foreach ($seeds as $seed): ?>

        <div class="seed-row">

            <span>
                <?= e($seed['url']) ?>
            </span>

            <form method="post"
                  class="delete-form">

                <input type="hidden"
                       name="csrf"
                       value="<?= e($csrf) ?>">

                <button class="btn-delete"
                        name="delete_seed"
                        value="<?= (int) $seed['id'] ?>">
                    Löschen
                </button>

            </form>

        </div>

    <?php endforeach; ?>

</div>


<!-- ========================================================
     Gefundene Medien
     ======================================================== -->

<div class="panel">

    <h2>Gefundene Medien</h2>

    <form class="inline" method="get">

        <input name="q"
               value="<?= e($q) ?>"
               placeholder="Suchbegriff oder Dateiname">

        <select name="type">

            <option value="">Alle Dateitypen</option>

            <?php foreach (
                ['Bild', 'Datei', 'MP4'] as $t
            ): ?>

                <option
                    value="<?= e($t) ?>"
                    <?= $type === $t ? 'selected' : '' ?>
                >
                    <?= e($t) ?>
                </option>

            <?php endforeach; ?>

        </select>

        <button>Suchen</button>

        <a href="index.php">Filter zurücksetzen</a>

    </form>

    <p class="small">
        Angezeigte Treffer: <?= count($items) ?>
        (maximal 300)
    </p>

    <div class="tablewrap">

        <table>

            <thead>

                <tr>

                    <th>Typ</th>
                    <th>Dateiname</th>
                    <th>Größe</th>
                    <th>Fundseite</th>
                    <th>Status</th>
                    <th>Aktion</th>

                </tr>

            </thead>

            <tbody>

            <?php foreach ($items as $item): ?>

                <tr>

                    <td>
                        <?= e($item['media_type']) ?>
                    </td>

                    <td>

                        <?= e($item['filename']) ?>

                        <div class="small">

                            <?= e(strtoupper(
                                $item['extension']
                            )) ?>

                        </div>

                    </td>

                    <td>

                        <?php if (
                            $item['file_size'] !== null
                        ): ?>

                            <?= number_format(
                                (float) $item['file_size']
                                / 1048576,
                                2,
                                ',',
                                '.'
                            ) ?> MB

                        <?php else: ?>

                            Unbekannt

                        <?php endif; ?>

                    </td>

                    <td>

                        <?php
                        $pageUrl = normalize_url(
                            $item['page_url']
                        );
                        ?>

                        <?php if ($pageUrl !== null): ?>

                            <a href="<?= e($pageUrl) ?>"
                               target="_blank"
                               rel="noopener noreferrer">
                                Öffnen
                            </a>

                        <?php endif; ?>

                    </td>

                    <td>

                        <?= (int) $item['downloaded'] === 1
                            ? 'Gespeichert'
                            : 'Gefunden' ?>

                    </td>

                    <td>

                        <a href="download.php?id=<?= (int) $item['id'] ?>">
                            Download
                        </a>

                    </td>

                </tr>

            <?php endforeach; ?>

            <?php if (!$items): ?>

                <tr>

                    <td colspan="6">
                        Keine Medien gefunden.
                    </td>

                </tr>

            <?php endif; ?>

            </tbody>

        </table>

    </div>

</div>


<footer>

    PHP WebSpider 1.1.0 |
    Copyright 2026 Dr. R. Urban |
    MIT-Lizenz |

    <a href="https://github.com/antiproton/webspider"
       target="_blank"
       rel="noopener noreferrer">
        GitHub
    </a>

</footer>

</div>


<!-- ========================================================
     JavaScript – Crawler-Steuerung
     ======================================================== -->

<script>

'use strict';

const csrfToken = <?= json_encode(
    $csrf,
    JSON_HEX_TAG |
    JSON_HEX_AMP |
    JSON_HEX_APOS |
    JSON_HEX_QUOT
) ?>;

let running = false;
let busy = false;
let stopRequested = false;

let timer = null;

const startButton =
    document.getElementById('startButton');

const stopButton =
    document.getElementById('stopButton');

const external =
    document.getElementById('external');

const logBox =
    document.getElementById('log');


/* ============================================================
 * AJAX-Anfrage an crawler.php
 * ============================================================ */

async function request(action, parameters = {}) {

    const data = new URLSearchParams();

    data.set('csrf', csrfToken);
    data.set('action', action);

    for (const [key, value] of Object.entries(parameters)) {

        data.set(key, value);
    }

    const response = await fetch('crawler.php', {

        method: 'POST',

        credentials: 'same-origin',

        cache: 'no-store',

        headers: {
            'Content-Type':
                'application/x-www-form-urlencoded'
        },

        body: data.toString()

    });

    const text = await response.text();

    let result;

    try {

        result = JSON.parse(text);

    } catch (error) {

        throw new Error(
            'Keine gültige JSON-Antwort. HTTP-Status: ' +
            response.status
        );
    }

    if (!response.ok || !result.success) {

        throw new Error(
            result.error ||
            'HTTP-Fehler ' + response.status
        );
    }

    return result.status;
}


/* ============================================================
 * Laufzeit formatieren
 * ============================================================ */

function formatTime(seconds) {

    seconds = Math.max(0, Number(seconds) || 0);

    const hours = Math.floor(seconds / 3600);

    const minutes = Math.floor(
        (seconds % 3600) / 60
    );

    const secs = Math.floor(seconds % 60);

    return [hours, minutes, secs]

        .map(value =>
            String(value).padStart(2, '0')
        )

        .join(':');
}


/* ============================================================
 * Schaltflächen aktualisieren
 * ============================================================ */

function updateButtons() {

    startButton.disabled =
        running || busy || stopRequested;

    stopButton.disabled =
        !running || stopRequested;

    external.disabled =
        running || busy || stopRequested;
}


/* ============================================================
 * Statusanzeige aktualisieren
 * ============================================================ */

function renderStatus(status) {

    if (!status) {

        running = false;

        updateButtons();

        return;
    }

    running = Boolean(status.running);

    const fields = [

        'pages',
        'images',
        'videos',
        'files',
        'errors',
        'blocked',
        'pending'

    ];

    for (const field of fields) {

        document.getElementById(field).textContent =
            status[field] ?? 0;
    }

    const progress = Math.max(

        0,

        Math.min(
            100,
            Number(status.progress) || 0
        )
    );

    const bar =
        document.getElementById('progressBar');

    bar.style.width = progress + '%';

    bar.textContent = progress + ' %';

    document.getElementById('elapsed').textContent =
        formatTime(status.elapsed);

    document.getElementById('currentUrl').textContent =
        status.current_url || 'Keine';

    document.getElementById('crawlerStatus').textContent =
        stopRequested
            ? 'Spider wird gestoppt ...'
            : running
                ? 'Spider läuft ...'
                : 'Suchvorgang beendet.';

    if (Array.isArray(status.log)) {

        logBox.textContent = status.log

            .map(entry =>
                '[' + entry.time + '] ' +
                entry.message
            )

            .join('\n');

        logBox.scrollTop = logBox.scrollHeight;
    }

    updateButtons();
}


/* ============================================================
 * Fehler anzeigen
 * ============================================================ */

function showError(error) {

    running = false;

    stopRequested = false;

    clearTimeout(timer);

    document.getElementById('crawlerStatus').textContent =
        'Fehler: ' + error.message;

    logBox.textContent +=
        '\nFEHLER: ' + error.message;

    updateButtons();
}


/* ============================================================
 * Nächsten Verarbeitungsschritt planen
 * ============================================================ */

function scheduleStep() {

    clearTimeout(timer);

    if (running && !stopRequested) {

        timer = setTimeout(processStep, 100);
    }
}


/* ============================================================
 * Spider starten
 * ============================================================ */

async function startCrawler() {

    if (running || busy) {
        return;
    }

    busy = true;

    stopRequested = false;

    updateButtons();

    try {

        const status = await request('start', {

            external: external.checked ? '1' : '0'

        });

        renderStatus(status);

    } catch (error) {

        showError(error);

    } finally {

        busy = false;

        updateButtons();

        scheduleStep();
    }
}


/* ============================================================
 * Eine Webseite verarbeiten
 * ============================================================ */

async function processStep() {

    if (!running || busy || stopRequested) {
        return;
    }

    busy = true;

    updateButtons();

    try {

        const status = await request('step');

        renderStatus(status);

    } catch (error) {

        showError(error);

    } finally {

        busy = false;

        updateButtons();

        if (stopRequested) {

            await stopCrawler();

        } else {

            scheduleStep();
        }
    }
}


/* ============================================================
 * Spider stoppen
 * ============================================================ */

async function stopCrawler() {

    stopRequested = true;

    clearTimeout(timer);

    document.getElementById('crawlerStatus').textContent =
        'Spider wird gestoppt ...';

    updateButtons();

    // Laufende Anfrage zunächst abschließen lassen.

    if (busy) {
        return;
    }

    busy = true;

    try {

        const status = await request('stop');

        stopRequested = false;

        renderStatus(status);

        document.getElementById('crawlerStatus').textContent =
            'Spider gestoppt.';

    } catch (error) {

        showError(error);

    } finally {

        busy = false;

        stopRequested = false;

        updateButtons();
    }
}


/* ============================================================
 * Vorhandenen Crawler-Status laden
 * ============================================================ */

async function loadStatus() {

    busy = true;

    updateButtons();

    try {

        const status = await request('status');

        renderStatus(status);

    } catch (error) {

        showError(error);

    } finally {

        busy = false;

        updateButtons();

        scheduleStep();
    }
}


/* ============================================================
 * Ereignisse registrieren
 * ============================================================ */

startButton.addEventListener(
    'click',
    startCrawler
);

stopButton.addEventListener(
    'click',
    stopCrawler
);

document.getElementById('refreshButton')

    .addEventListener('click', () => {

        window.location.reload();

    });

document.querySelectorAll('.delete-form')

    .forEach(form => {

        form.addEventListener('submit', event => {

            if (!confirm(
                'Startadresse wirklich löschen?'
            )) {

                event.preventDefault();
            }

        });

    });


/* ============================================================
 * Initialisierung
 * ============================================================ */

loadStatus();

</script>

</body>

</html>

<?php
/* ============================================================
 * Ende der Datei index.php
 * Version 1.1.0
 * ============================================================
 */
?>