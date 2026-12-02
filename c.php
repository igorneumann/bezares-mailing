<?php
/* Clic en un enlace de un correo: se anota (para las estadísticas) y se redirige al destino original.
   Los clics de robots (antivirus de correo, vistas previas de enlaces) se guardan marcados y no cuentan: ver lib/clicks.php. */
declare(strict_types=1);
require __DIR__ . '/lib/boot.php';
require __DIR__ . '/lib/clicks.php';
$q = (int)($_GET['q'] ?? 0);
$h = (string)($_GET['h'] ?? '');

// Enlace trampa (invisible en el correo): solo lo piden los robots
if (isset($_GET['t'])) {
    if (cfg() && $q && hash_equals(sign('t' . $q), $h)) {
        try {
            q('INSERT INTO clicks (queue_id, url, at, ua, ip, bot) VALUES (?, ?, ?, ?, ?, 3)',
                [$q, CLICK_TRAP, now(), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255), click_ip_short(client_ip())]);
            click_recount($q);
        } catch (Throwable $e) {}
    }
    header('Cache-Control: no-store');
    http_response_code(204);
    exit;
}

$url = (string)($_GET['u'] ?? '');
// Solo se redirige a direcciones firmadas por la aplicación: no sirve como redirector abierto
if (!cfg() || !$q || !preg_match('#^https?://#i', $url) || !hash_equals(sign('c' . $q . '|' . $url), $h)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Enlace no válido.');
}
// Solo cuentan las visitas de verdad (GET): HEAD y demás son comprobaciones de escáneres y vistas previas
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    try {
        $ua = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
        q('INSERT INTO clicks (queue_id, url, at, ua, ip, bot) VALUES (?, ?, ?, ?, ?, ?)',
            [$q, mb_substr($url, 0, 1000), now(), $ua, click_ip_short(client_ip()), click_bot_ua($ua) ? 1 : 0]);
        click_recount($q);
    } catch (Throwable $e) { /* la redirección no debe fallar por las estadísticas */ }
}
header('Referrer-Policy: no-referrer');
header('Location: ' . $url, true, 302);
