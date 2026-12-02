<?php
declare(strict_types=1);

require_once __DIR__ . '/clicks.php';

/* Aperturas de robots. El píxel de apertura (o.php) no lo piden solo las personas:
   - Apple Mail (iPhone, iPad, Mac) con «Protección de la privacidad en Mail» descarga todas las imágenes de cada correo
     al recibirlo, desde los servidores de Apple, se lea o no. Esa «apertura» no dice nada.
   - Algunos antivirus de correo de empresa abren el correo en un entorno aislado al recibirlo y cargan sus imágenes.
   Cada visita al píxel se guarda en `opens` con `bot`: 0 persona (cuenta), 1 robot (navegador), 2 Apple (descarga
   automática), 3 demasiado pronto tras el envío, 4 junto al enlace trampa. Se decide con lo que hay en las tablas, así
   que se puede recalcular siempre (open_recount). La fecha de apertura del correo (queue.opened_at) es la primera
   apertura de una persona; si no hay ninguna, queda vacía. El clic de una persona (queue.clicked_at) también da el
   correo por abierto en el panel. */

const OPEN_MIN_DELAY = 60;   // segundos tras el envío en los que el píxel se da por robot (descarga al recibir)
const OPEN_KEEP = 20;        // visitas al píxel que se guardan como mucho por correo (las siguientes no cambian nada)

/** Navegadores de robots y escáneres al pedir el píxel. Vacío también es robot. (Outlook de escritorio se presenta como
    «ms-office»: aquí sí es una persona, a diferencia de los clics.) */
function open_bot_ua(string $ua): bool
{
    if (trim($ua) === '') return true;
    return (bool)preg_match('~bot\b|bot/|crawl|spider|slurp|scanner|python|curl|wget|java/|go-http|okhttp|httpclient|libwww|'
        . 'axios|node-fetch|headless|phantom|proofpoint|mimecast|barracuda|forcepoint|symantec|trendmicro|sophos|fortinet|'
        . 'zscaler|safelinks~i', $ua);
}

/** Descarga automática de Apple Mail: sale de la red de Apple (17.0.0.0/8) o con el navegador genérico «Mozilla/5.0». */
function open_apple_proxy(string $ua, string $ip): bool
{
    return trim($ua) === 'Mozilla/5.0' || str_starts_with($ip, '17.');
}

/**
 * Clasifica las visitas al píxel de un correo. $rows: [id, at, ua, ip] (ua null en las aperturas anteriores a esta
 * versión, de las que solo se sabe la hora). $sentAt: cuándo se envió. $traps: horas (time) del enlace trampa.
 * Devuelve [id => bot].
 */
function open_classify(array $rows, ?string $sentAt, array $traps): array
{
    $sent = $sentAt ? (strtotime($sentAt) ?: 0) : 0;
    $out = [];
    foreach ($rows as $r) {
        $t = strtotime((string)$r['at']) ?: 0;
        $b = 0;
        if ($r['ua'] !== null) {
            if (open_apple_proxy((string)$r['ua'], (string)$r['ip'])) $b = 2;
            elseif (open_bot_ua((string)$r['ua'])) $b = 1;
        }
        if (!$b && $sent && $t - $sent < OPEN_MIN_DELAY) $b = 3;
        if (!$b) foreach ($traps as $tt) if (abs($t - $tt) <= CLICK_TRAP_WINDOW) { $b = 4; break; }
        $out[(int)$r['id']] = $b;
    }
    return $out;
}

/** Vuelve a clasificar las aperturas de un correo y deja su fecha de apertura (queue.opened_at) al día. */
function open_recount(int $qid): void
{
    $sentAt = val('SELECT sent_at FROM queue WHERE id = ?', [$qid]);
    $traps = array_map(fn($r) => strtotime((string)$r['at']) ?: 0, all('SELECT at FROM clicks WHERE queue_id = ? AND url = ?', [$qid, CLICK_TRAP]));
    $rows = all('SELECT id, at, ua, ip, bot FROM opens WHERE queue_id = ?', [$qid]);
    $cls = open_classify($rows, $sentAt === null ? null : (string)$sentAt, $traps);
    $first = null;
    foreach ($rows as $r) {
        $b = $cls[(int)$r['id']] ?? 0;
        if ((int)$r['bot'] !== $b) q('UPDATE opens SET bot = ? WHERE id = ?', [$b, $r['id']]);
        if ($b === 0 && ($first === null || strcmp((string)$r['at'], $first) < 0)) $first = (string)$r['at'];
    }
    q('UPDATE queue SET opened_at = ? WHERE id = ?', [$first, $qid]);
}

/** Anota una visita al píxel (o.php) y recalcula. */
function open_hit(int $qid): void
{
    if ((int)val('SELECT COUNT(*) FROM opens WHERE queue_id = ?', [$qid]) < OPEN_KEEP) {
        q('INSERT INTO opens (queue_id, at, ua, ip, bot) VALUES (?, ?, ?, ?, 0)',
            [$qid, now(), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255), click_ip_short(client_ip())]);
    }
    open_recount($qid);
}

/**
 * Aperturas anteriores a esta versión: solo queda queue.opened_at. Antes un clic cualquiera (también de un robot)
 * ponía esa fecha, así que si coincide con la del primer clic la apertura salió del clic y no se guarda (si el clic fue
 * de una persona, el correo sigue abierto por clicked_at). Si no, fue el píxel: se guarda una apertura sin navegador, que se clasifica
 * solo por la hora. Devuelve cuántas se han guardado.
 */
function open_import_legacy(): int
{
    $n = 0;
    foreach (all('SELECT q.id, q.opened_at, (SELECT MIN(c.at) FROM clicks c WHERE c.queue_id = q.id) first_click FROM queue q
        WHERE q.opened_at IS NOT NULL AND NOT EXISTS (SELECT 1 FROM opens o WHERE o.queue_id = q.id)') as $r) {
        if ($r['first_click'] !== null && (string)$r['first_click'] === (string)$r['opened_at']) continue;
        q('INSERT INTO opens (queue_id, at, ua, ip, bot) VALUES (?, ?, NULL, NULL, 0)', [$r['id'], $r['opened_at']]);
        $n++;
    }
    return $n;
}
