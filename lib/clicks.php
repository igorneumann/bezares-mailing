<?php
declare(strict_types=1);

require_once __DIR__ . '/opens.php';

/* Clics de robots. Los antivirus de correo de muchas empresas (Microsoft Defender / Safe Links, Proofpoint, Mimecast,
   Barracuda…) abren todos los enlaces de cada correo al recibirlo para revisarlos, y las vistas previas de enlaces
   (Teams, Slack, Outlook) también los piden. Esos «clics» se guardan, pero no cuentan en las estadísticas.

   Cada clic guardado lleva `bot`: 0 persona (cuenta), 1 robot, 2 repetición del mismo enlace, 3 enlace trampa.
   Se decide con lo que hay en la tabla, así que se puede recalcular siempre que se quiera (click_recount):
   - Enlace trampa: un enlace invisible al principio de cada correo. Una persona no puede pulsarlo; quien lo pide es
     un robot, y los clics de ese correo de los 2 minutos de alrededor se descartan.
   - Navegador de robot conocido o vacío (solo en los clics nuevos: los antiguos no guardaban el navegador).
   - Ráfaga: 3 o más enlaces distintos del mismo correo en 10 segundos.
   - Repetición: el mismo enlace del mismo correo otra vez antes de 5 minutos cuenta una sola vez. */

const CLICK_TRAP = '#trampa';      // url con la que se guarda la visita al enlace trampa
const CLICK_TRAP_WINDOW = 120;     // segundos alrededor de la trampa en los que los clics se dan por robot
const CLICK_BURST_WINDOW = 10;     // segundos de la ráfaga…
const CLICK_BURST_LINKS = 3;       // …y enlaces distintos que la forman
const CLICK_REPEAT_WINDOW = 300;   // segundos en los que el mismo enlace repetido no vuelve a contar

function click_trap_url(int $qid): string
{
    return base_url() . '/c.php?q=' . $qid . '&t=1&h=' . sign('t' . $qid);
}

/** Enlace trampa: invisible en todos los programas de correo (también Outlook, con mso-hide) y para los lectores de pantalla. */
function click_trap_html(int $qid): string
{
    return '<div style="display:none;max-height:0;overflow:hidden;mso-hide:all;font-size:0;line-height:0;" aria-hidden="true">'
        . '<a href="' . e(click_trap_url($qid)) . '" tabindex="-1" style="display:none;mso-hide:all;font-size:0;line-height:0;color:transparent;text-decoration:none;">&#8203;</a></div>';
}

/** Navegadores (User-Agent) de robots, escáneres y vistas previas de enlaces. Vacío también es robot. */
function click_bot_ua(string $ua): bool
{
    if (trim($ua) === '') return true;
    return (bool)preg_match('~bot\b|bot/|crawl|spider|slurp|preview|scanner|python|curl|wget|java/|go-http|okhttp|httpclient|libwww|'
        . 'axios|node-fetch|headless|phantom|facebookexternalhit|whatsapp|skypeuri|teams/|discord|proofpoint|mimecast|barracuda|'
        . 'forcepoint|symantec|trendmicro|sophos|fortinet|zscaler|ms-office|msoffice|microsoft office|safelinks~i', $ua);
}

/** IP abreviada (RGPD): IPv4 sin el último número y IPv6 con los 3 primeros grupos. */
function click_ip_short(string $ip): string
{
    $bin = @inet_pton($ip);
    if ($bin === false) return '';
    if (strlen($bin) === 4) return (string)inet_ntop(substr($bin, 0, 3) . "\0");
    return (string)inet_ntop(substr($bin, 0, 6) . str_repeat("\0", 10));
}

/**
 * Clasifica los clics de un mismo correo. $rows: [id, url, at, ua] (ua null en los clics antiguos).
 * Devuelve [id => bot] con 0 persona, 1 robot, 2 repetición, 3 trampa.
 */
function click_classify(array $rows): array
{
    usort($rows, fn($a, $b) => strcmp((string)$a['at'], (string)$b['at']) ?: (int)$a['id'] <=> (int)$b['id']);
    $t = [];
    $out = [];
    $traps = [];
    foreach ($rows as $r) {
        $id = (int)$r['id'];
        $t[$id] = strtotime((string)$r['at']) ?: 0;
        if ($r['url'] === CLICK_TRAP) { $out[$id] = 3; $traps[] = $t[$id]; }
        elseif ($r['ua'] !== null && click_bot_ua((string)$r['ua'])) $out[$id] = 1;
    }
    $links = array_values(array_filter($rows, fn($r) => $r['url'] !== CLICK_TRAP));
    // Alrededor de la trampa
    foreach ($links as $r) {
        foreach ($traps as $tt) if (abs($t[(int)$r['id']] - $tt) <= CLICK_TRAP_WINDOW) { $out[(int)$r['id']] = 1; break; }
    }
    // Ráfagas
    $n = count($links);
    for ($i = 0; $i < $n; $i++) {
        $start = $t[(int)$links[$i]['id']];
        $win = [];
        for ($j = $i; $j < $n && $t[(int)$links[$j]['id']] - $start <= CLICK_BURST_WINDOW; $j++) $win[(int)$links[$j]['id']] = (string)$links[$j]['url'];
        if (count(array_unique($win)) >= CLICK_BURST_LINKS) foreach (array_keys($win) as $id) $out[$id] = 1;
    }
    // Repeticiones entre los que quedan
    $last = [];
    foreach ($links as $r) {
        $id = (int)$r['id'];
        if (isset($out[$id])) continue;
        $u = (string)$r['url'];
        if (isset($last[$u]) && $t[$id] - $last[$u] < CLICK_REPEAT_WINDOW) { $out[$id] = 2; continue; }
        $out[$id] = 0;
        $last[$u] = $t[$id];
    }
    return $out;
}

/** Vuelve a clasificar los clics de un correo enviado y deja al día su contador y la fecha del primer clic de una persona. */
function click_recount(int $qid): void
{
    $rows = all('SELECT id, url, at, ua, bot FROM clicks WHERE queue_id = ?', [$qid]);
    $cls = click_classify($rows);
    $clicks = 0;
    $first = null;
    foreach ($rows as $r) {
        $b = $cls[(int)$r['id']] ?? 0;
        if ((int)$r['bot'] !== $b) q('UPDATE clicks SET bot = ? WHERE id = ?', [$b, $r['id']]);
        if ($b === 0) { $clicks++; if ($first === null || strcmp((string)$r['at'], $first) < 0) $first = (string)$r['at']; }
    }
    // opened_at no se toca: las estadísticas ya dan por abierto el correo con clicked_at, y así un clic que luego
    // resulta ser de un robot no deja marcada una apertura
    q('UPDATE queue SET clicks = ?, clicked_at = ? WHERE id = ?', [$clicks, $first, $qid]);
    // El enlace trampa también descarta las aperturas de esos minutos
    open_recount($qid);
}

/** Recalcula los correos con clics o aperturas desde $since (todos si es ''). Devuelve cuántos correos ha revisado. */
function click_recount_since(string $since = ''): int
{
    $ids = $since === '' ? all('SELECT queue_id FROM clicks UNION SELECT queue_id FROM opens')
        : all('SELECT queue_id FROM clicks WHERE at >= ? UNION SELECT queue_id FROM opens WHERE at >= ?', [$since, $since]);
    foreach ($ids as $r) click_recount((int)$r['queue_id']);
    return count($ids);
}
