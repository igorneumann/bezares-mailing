<?php
/* Píxel de apertura. Cada visita se guarda con el navegador y la IP abreviada; las de robots (descarga automática de
   Apple Mail, antivirus de correo) no cuentan: ver lib/opens.php. */
declare(strict_types=1);
require __DIR__ . '/lib/boot.php';
require __DIR__ . '/lib/opens.php';
$q = (int)($_GET['q'] ?? 0);
// Solo cuentan las descargas de verdad (GET): HEAD y demás son comprobaciones de escáneres
if (cfg() && $q && hash_equals(sign('o' . $q), (string)($_GET['h'] ?? '')) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    try { open_hit($q); } catch (Throwable $e) {}
}
header('Content-Type: image/gif');
header('Cache-Control: no-store, max-age=0');
echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
