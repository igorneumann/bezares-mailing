<?php
/* Tarea programada: ejecuta las automatizaciones (NPS periódico), aplica una vez al día los plazos de conservación
   del RGPD y envía un lote de la cola. Uso:
     - Web:  https://sudominio/cron.php?key=CLAVE   (la clave está en Ajustes)
     - CLI:  php cron.php */
declare(strict_types=1);
require __DIR__ . '/lib/boot.php';
require __DIR__ . '/lib/xlsx.php';
require __DIR__ . '/lib/mailer.php';
require __DIR__ . '/lib/media.php';
require __DIR__ . '/lib/auto.php';
if (!cfg()) exit("Sin instalar\n");
if (PHP_SAPI !== 'cli' && !hash_equals(setting('cron_key', token()), (string)($_GET['key'] ?? ''))) { http_response_code(403); exit('Clave incorrecta'); }
header('Content-Type: text/plain; charset=UTF-8');
migrate();
set_setting('cron_last', now());
// Clics de la última hora: se vuelven a clasificar por si los de una ráfaga de robots llegaron a la vez (lib/clicks.php)
try { click_recount_since(date('Y-m-d H:i:s', time() - 3600)); } catch (Throwable $e) {}
foreach (automation_run() as $line) echo $line, "\n";
// RGPD: plazos de conservación, una vez al día
try { foreach (gdpr_retention() as $line) echo $line, "\n"; } catch (Throwable $e) { echo 'RGPD: ERROR ', $e->getMessage(), "\n"; }
// Rebotes: avisos de no entregado del buzón de rebotes (lib/bounces.php)
try { foreach (bounce_run() as $line) echo $line, "
"; } catch (Throwable $e) { echo 'Rebotes: ERROR ', $e->getMessage(), "
"; }
$r = process_queue();
echo "enviados={$r['sent']} fallidos={$r['failed']} pendientes={$r['pending']}" . ($r['limited'] ? ' (límite por hora alcanzado)' : '') . "\n";
