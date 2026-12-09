<?php
/* Pestaña Privacidad (RGPD): solicitudes de los interesados, plazos de conservación y registro de borrados.
   Las funciones están en lib/gdpr.php; el formulario público, en privacidad.php. */
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$req = $id ? one("SELECT * FROM gdpr_requests WHERE id = ?", [$id]) : null;
$back = fn() => redirect('index.php?p=privacy' . ($req ? '&a=view&id=' . (int)$req['id'] : ''));
$jsonName = fn(string $email) => 'datos-' . preg_replace('/[^a-z0-9]+/', '-', strtolower($email)) . '-' . date('Ymd') . '.json';

/* ---------- Exportar los datos de una dirección (de una solicitud o desde la ficha del contacto) ---------- */
if ($a === 'export') {
    $email = $req ? (string)$req['email'] : norm_email((string)($_GET['email'] ?? ''));
    if (!valid_email($email)) { flash('Dirección no válida.', 'err'); redirect('index.php?p=privacy'); }
    gdpr_log('export', 'Exportación de datos' . ($req ? ' (solicitud n.º ' . (int)$req['id'] . ')' : ' desde la ficha del contacto'), 1);
    header('Content-Type: application/json; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $jsonName($email) . '"');
    echo json_encode(gdpr_export($email), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/* ---------- Plazos de conservación ---------- */
if ($a === 'retention' && $isPost) {
    foreach (GDPR_RETENTION as $k => $_) set_setting($k, (string)max(0, min(240, (int)($_POST[$k] ?? 0))));
    if (!empty($_POST['run'])) {
        $lines = gdpr_retention(true);
        flash('Plazos guardados y aplicados. ' . ($lines ? implode('. ', $lines) . '.' : 'No había nada que borrar.'));
    } else flash('Plazos de conservación guardados. Se aplican una vez al día desde la tarea programada (cron.php).');
    redirect('index.php?p=privacy#conservacion');
}

/* ---------- Registrar una solicitud recibida por otro canal ---------- */
if ($a === 'add' && $isPost) {
    $email = norm_email((string)($_POST['email'] ?? ''));
    $kind = (string)($_POST['kind'] ?? '');
    $channel = isset(GDPR_CHANNELS[$_POST['channel'] ?? '']) ? (string)$_POST['channel'] : 'other';
    $at = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['received'] ?? '')) ? $_POST['received'] . date(' H:i:s') : now();
    if ($at > now()) $at = now();
    if (!valid_email($email)) { flash('El correo electrónico no es válido.', 'err'); redirect('index.php?p=privacy&a=new'); }
    if (!isset(GDPR_KINDS[$kind])) { flash('Elija el tipo de solicitud.', 'err'); redirect('index.php?p=privacy&a=new'); }
    $nid = insert('INSERT INTO gdpr_requests (kind, name, email, message, status, channel, lang, ip, created_at, verified_at, due_at, note) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
        [$kind, mb_substr(trim((string)($_POST['name'] ?? '')), 0, 150), $email, mb_substr(trim((string)($_POST['message'] ?? '')), 0, 3000), 'new', $channel,
         lang_es_en($_POST['lang'] ?? 'es'), '', $at, $at, gdpr_due($at), mb_substr(trim((string)($_POST['note'] ?? '')), 0, 2000)]);
    flash('Solicitud registrada. Plazo para responder: ' . date('d/m/Y', strtotime(gdpr_due($at))) . '.');
    redirect('index.php?p=privacy&a=view&id=' . $nid);
}

/* ---------- Acciones sobre una solicitud ---------- */
if ($req && $isPost && in_array($a, ['progress', 'erase', 'close', 'note', 'delete'], true)) {
    if ($req['status'] === 'unverified' && $a !== 'delete') { flash('La solicitud todavía no está confirmada por el interesado.', 'err'); $back(); }
    if ($a === 'progress') {
        q("UPDATE gdpr_requests SET status = 'progress' WHERE id = ? AND status = 'new'", [$req['id']]);
        flash('Solicitud marcada «En curso».');
    }
    if ($a === 'note') {
        q('UPDATE gdpr_requests SET note = ? WHERE id = ?', [mb_substr(trim((string)($_POST['note'] ?? '')), 0, 2000), $req['id']]);
        flash('Nota guardada.');
    }
    if ($a === 'erase') {
        if (($_POST['confirm_email'] ?? '') !== $req['email']) { flash('Para borrar, escriba exactamente la dirección de correo de la solicitud.', 'err'); $back(); }
        $r = gdpr_erase($req['email'], 'Solicitud n.º ' . (int)$req['id'] . ' (' . (GDPR_KINDS[$req['kind']][0] ?? $req['kind']) . ')');
        q('UPDATE gdpr_requests SET note = ? WHERE id = ?', [trim(($req['note'] ? $req['note'] . "\n" : '') . date('d/m/Y H:i') . ': datos borrados (' . ($r['contact'] ? 'contacto, ' : '') . "{$r['responses']} respuesta(s), {$r['sends']} envío(s))."), $req['id']]);
        flash('Datos borrados: ' . ($r['contact'] ? 'ficha del contacto, ' : 'no había ficha de contacto, ') . "{$r['responses']} respuesta(s) y {$r['sends']} envío(s) con sus aperturas y clics. Los consentimientos se conservan como prueba, sin enlace al contacto.");
    }
    if ($a === 'close') {
        $st = ($_POST['result'] ?? '') === 'rejected' ? 'rejected' : 'done';
        $answer = trim((string)($_POST['answer'] ?? ''));
        $mail = !empty($_POST['send']);
        if ($mail && $answer === '') { flash('Escriba la respuesta para poder enviarla por correo.', 'err'); $back(); }
        if ($mail) {
            try { gdpr_send_answer($req, $answer, !empty($_POST['attach']) && in_array($req['kind'], ['access', 'portability'], true)); }
            catch (Throwable $e) { flash('No se pudo enviar la respuesta: ' . $e->getMessage() . ' La solicitud no se ha cerrado.', 'err'); $back(); }
        }
        q('UPDATE gdpr_requests SET status = ?, answer = ?, done_at = ?, answered_at = ? WHERE id = ?', [$st, $answer, now(), $mail ? now() : null, $req['id']]);
        flash('Solicitud marcada «' . GDPR_STATUS[$st] . '»' . ($mail ? ' y respuesta enviada a ' . $req['email'] : '') . '.');
    }
    if ($a === 'delete') {
        q('DELETE FROM gdpr_requests WHERE id = ?', [$req['id']]);
        flash('Solicitud eliminada.');
        redirect('index.php?p=privacy');
    }
    $back();
}

$kindL = fn(string $k) => GDPR_KINDS[$k][0] ?? $k;
$statusPill = fn(array $r) => '<span class="pill gdpr-' . e($r['status']) . '">' . e(GDPR_STATUS[$r['status']] ?? $r['status']) . '</span>'
    . (gdpr_overdue($r) ? ' <span class="pill gdpr-late">Fuera de plazo</span>' : '');

/* ---------- Nueva solicitud (otro canal) ---------- */
if ($a === 'new') {
    layout_start('Registrar solicitud', 'privacy'); ?>
    <div class="head"><h1>Registrar solicitud recibida por otro canal</h1><a class="btn" href="index.php?p=privacy">Volver</a></div>
    <form method="post" action="index.php?p=privacy&a=add" class="card form">
      <?= csrf_field() ?>
      <p class="muted">Para solicitudes recibidas por correo, teléfono, carta o en persona. Antes de registrarla, compruebe la identidad de quien la hace. El plazo de un mes cuenta desde la fecha de recepción.</p>
      <div class="row2">
        <label>Nombre<input name="name" maxlength="150"></label>
        <label>Correo electrónico *<input type="email" name="email" required></label>
      </div>
      <div class="row2">
        <label>Tipo *<select name="kind"><?php foreach (GDPR_KINDS as $k => $l): ?><option value="<?= $k ?>"><?= e($l[0]) ?></option><?php endforeach ?></select></label>
        <label>Recibida por<select name="channel"><?php foreach (GDPR_CHANNELS as $k => $l): if ($k === 'web') continue; ?><option value="<?= $k ?>"><?= e($l) ?></option><?php endforeach ?></select></label>
      </div>
      <div class="row2">
        <label>Fecha de recepción<input type="date" name="received" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>"></label>
        <label>Idioma de la respuesta<select name="lang"><option value="es">Español</option><option value="en">Inglés</option></select></label>
      </div>
      <label>Lo que pide<textarea name="message" rows="3" maxlength="3000"></textarea></label>
      <label>Nota interna (cómo se comprobó la identidad, etc.)<textarea name="note" rows="2" maxlength="2000"></textarea></label>
      <button class="btn primary">Registrar</button>
    </form>
    <?php layout_end(); return;
}

/* ---------- Ficha de una solicitud ---------- */
if ($a === 'view' && $req) {
    $sum = gdpr_summary($req['email']);
    $open = in_array($req['status'], ['new', 'progress'], true);
    $canJson = in_array($req['kind'], ['access', 'portability'], true);
    layout_start('Solicitud RGPD', 'privacy'); ?>
    <div class="head"><h1>Solicitud n.º <?= (int)$req['id'] ?> <small><?= e($kindL($req['kind'])) ?></small></h1><a class="btn" href="index.php?p=privacy">Volver</a></div>
    <div class="card">
      <table class="kv">
        <tr><th>Estado</th><td><?= $statusPill($req) ?></td></tr>
        <tr><th>Persona</th><td><?= e($req['name']) ?> &lt;<?= e($req['email']) ?>&gt;</td></tr>
        <tr><th>Recibida</th><td><?= e(fecha($req['created_at'])) ?> · <?= e(GDPR_CHANNELS[$req['channel']] ?? $req['channel']) ?><?= $req['ip'] !== '' ? ' · IP ' . e($req['ip']) : '' ?></td></tr>
        <tr><th>Confirmada</th><td><?= $req['verified_at'] ? e(fecha($req['verified_at'])) : '<span class="muted">Pendiente de que el interesado pulse el enlace del correo</span>' ?></td></tr>
        <?php if ($req['due_at']): ?><tr><th>Responder antes del</th><td><b<?= gdpr_overdue($req) ? ' style="color:#a12626"' : '' ?>><?= e(date('d/m/Y', strtotime($req['due_at']))) ?></b></td></tr><?php endif ?>
        <?php if ($req['done_at']): ?><tr><th>Resuelta</th><td><?= e(fecha($req['done_at'])) ?><?= $req['answered_at'] ? ' · respuesta enviada por correo' : '' ?></td></tr><?php endif ?>
        <tr><th>Idioma</th><td><?= $req['lang'] === 'en' ? 'Inglés' : 'Español' ?></td></tr>
      </table>
      <?php if (trim((string)$req['message']) !== ''): ?><h3>Lo que pide</h3><p style="white-space:pre-wrap"><?= e($req['message']) ?></p><?php endif ?>
      <?php if (trim((string)$req['answer']) !== ''): ?><h3>Respuesta</h3><p style="white-space:pre-wrap"><?= e($req['answer']) ?></p><?php endif ?>
    </div>

    <?php if ($req['status'] !== 'unverified'): ?>
    <div class="card">
      <h2>Datos guardados de esta dirección</h2>
      <p><?php if ($sum['contact']): ?>Contacto: <a href="index.php?p=contacts&a=edit&id=<?= (int)$sum['contact']['id'] ?>"><?= e(trim($sum['contact']['nombre'] . ' ' . $sum['contact']['apellidos']) ?: $sum['contact']['email']) ?></a> (<?= e($sum['contact']['status']) ?>)<?php else: ?><span class="muted">No hay ficha de contacto con esta dirección.</span><?php endif ?>
        · <?= $sum['sends'] ?> envío(s) · <?= $sum['clicks'] ?> clic(s) · <?= $sum['responses'] ?> respuesta(s) · <?= $sum['consents'] ?> registro(s) de consentimiento</p>
      <p><a class="btn" href="index.php?p=privacy&a=export&id=<?= (int)$req['id'] ?>">Exportar todos sus datos (JSON)</a></p>
      <?php if ($req['kind'] === 'rectify' && $sum['contact']): ?><p class="muted">Rectificación: corrija los datos en la <a href="index.php?p=contacts&a=edit&id=<?= (int)$sum['contact']['id'] ?>">ficha del contacto</a> y después cierre la solicitud.</p><?php endif ?>
      <?php if ($req['kind'] === 'objection' && $sum['contact']): ?><p class="muted">Oposición: si se opone a recibir comunicaciones, márquelo como «Baja» en la <a href="index.php?p=contacts&a=edit&id=<?= (int)$sum['contact']['id'] ?>">ficha del contacto</a> (queda en su historial de consentimientos).</p><?php endif ?>
      <details<?= $req['kind'] === 'delete' && $open ? ' open' : '' ?>><summary><b>Borrar sus datos</b></summary>
        <form method="post" action="index.php?p=privacy&a=erase" class="form" style="margin-top:.6rem">
          <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$req['id'] ?>">
          <p class="muted">Borra la ficha del contacto, sus respuestas a encuestas (también las enviadas con este correo desde el formulario público) y su historial de envíos, aperturas y clics. No se puede deshacer. Los consentimientos se conservan, sin enlace al contacto, como prueba de lo que aceptó o retiró.</p>
          <label>Escriba la dirección para confirmar<input name="confirm_email" autocomplete="off" placeholder="<?= e($req['email']) ?>" required></label>
          <button class="btn danger">Borrar definitivamente</button>
        </form>
      </details>
    </div>
    <?php endif ?>

    <?php if ($open): ?>
    <form method="post" action="index.php?p=privacy&a=close" class="card form">
      <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$req['id'] ?>">
      <h2>Resolver</h2>
      <label>Respuesta al interesado<textarea name="answer" rows="6" maxlength="5000" placeholder="<?= $req['lang'] === 'en' ? 'Dear …' : 'Estimado/a …' ?>"></textarea></label>
      <div class="row2">
        <label>Resultado<select name="result"><option value="done">Atendida</option><option value="rejected">Rechazada</option></select></label>
        <div>
          <label class="check"><input type="checkbox" name="send" value="1" checked> Enviar la respuesta por correo a <?= e($req['email']) ?></label>
          <?php if ($canJson): ?><label class="check"><input type="checkbox" name="attach" value="1" checked> Adjuntar sus datos en JSON</label><?php endif ?>
        </div>
      </div>
      <div class="actions"><button class="btn primary">Cerrar la solicitud</button>
        <?php if ($req['status'] === 'new'): ?><button class="btn" formaction="index.php?p=privacy&a=progress">Marcar «En curso»</button><?php endif ?></div>
    </form>
    <?php endif ?>

    <form method="post" action="index.php?p=privacy&a=note" class="card form">
      <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$req['id'] ?>">
      <label>Nota interna<textarea name="note" rows="3" maxlength="2000"><?= e((string)$req['note']) ?></textarea></label>
      <div class="actions"><button class="btn">Guardar nota</button>
        <button class="btn danger small" formaction="index.php?p=privacy&a=delete" onclick="return confirm('¿Eliminar esta solicitud del registro?')">Eliminar la solicitud</button></div>
    </form>
    <?php layout_end(); return;
}

/* ---------- Listado ---------- */
$filter = (string)($_GET['estado'] ?? 'abiertas');
$where = match ($filter) {
    'todas' => "status <> 'unverified'", 'sin' => "status = 'unverified'", 'cerradas' => "status IN ('done', 'rejected')",
    default => "status IN ('new', 'progress')",
};
$rows = all("SELECT * FROM gdpr_requests WHERE $where ORDER BY CASE WHEN due_at IS NULL THEN 1 ELSE 0 END, due_at, id DESC LIMIT 500");
$late = (int)val("SELECT COUNT(*) FROM gdpr_requests WHERE status IN ('new', 'progress') AND due_at < ?", [now()]);
$log = all('SELECT * FROM gdpr_log ORDER BY id DESC LIMIT 100');
layout_start('Privacidad', 'privacy'); ?>
<div class="head">
  <h1>Privacidad <small>RGPD</small></h1>
  <a class="btn primary" href="index.php?p=privacy&a=new">Registrar solicitud recibida por otro canal</a>
</div>
<?php if ($late): ?><div class="flash err"><?= $late ?> solicitud(es) fuera de plazo (más de un mes desde que se confirmaron).</div><?php endif ?>
<p class="muted">Formulario público para ejercer los derechos: <a href="<?= e(gdpr_form_url()) ?>" target="_blank" rel="noopener"><?= e(gdpr_form_url()) ?></a> (en inglés: <a href="<?= e(gdpr_form_url('en')) ?>" target="_blank" rel="noopener">?lang=en</a>). Enlácelo desde la política de privacidad.</p>

<h2>Solicitudes</h2>
<div class="filters" style="margin-bottom:.8rem">
  <?php foreach (['abiertas' => 'Abiertas', 'cerradas' => 'Cerradas', 'todas' => 'Todas', 'sin' => 'Sin confirmar'] as $k => $l): ?>
  <a class="btn small<?= $filter === $k ? ' primary' : '' ?>" href="index.php?p=privacy&estado=<?= $k ?>"><?= $l ?></a>
  <?php endforeach ?>
</div>
<div class="card table"><table>
  <thead><tr><th>N.º</th><th>Tipo</th><th>Persona</th><th>Recibida</th><th>Plazo</th><th>Estado</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $r): $url = 'index.php?p=privacy&a=view&id=' . (int)$r['id']; ?>
    <tr data-href="<?= e($url) ?>"<?= gdpr_overdue($r) ? ' class="gdpr-overdue"' : '' ?>>
      <td><a href="<?= e($url) ?>"><?= (int)$r['id'] ?></a></td>
      <td><a href="<?= e($url) ?>"><?= e($kindL($r['kind'])) ?></a></td>
      <td><?= e($r['name']) ?><br><span class="muted"><?= e($r['email']) ?></span></td>
      <td class="nowrap"><?= e(fecha($r['created_at'])) ?><br><span class="muted"><?= e(GDPR_CHANNELS[$r['channel']] ?? $r['channel']) ?></span></td>
      <td class="nowrap"><?= $r['due_at'] ? e(date('d/m/Y', strtotime($r['due_at']))) : '<span class="muted">—</span>' ?></td>
      <td><?= $statusPill($r) ?></td>
    </tr>
  <?php endforeach ?>
  <?php if (!$rows): ?><tr><td colspan="6" class="empty">No hay solicitudes en esta vista.</td></tr><?php endif ?>
  </tbody>
</table></div>
<?php if ($filter === 'sin'): ?><p class="muted">Las solicitudes sin confirmar no cuentan como recibidas: quien la hizo no ha pulsado el enlace del correo. Se borran solas a los <?= GDPR_UNVERIFIED_DAYS ?> días.</p><?php endif ?>

<form method="post" action="index.php?p=privacy&a=retention" class="card form" id="conservacion">
  <?= csrf_field() ?>
  <h2>Plazos de conservación</h2>
  <p class="muted">En meses; 0 = no se borra nunca. Se aplican una vez al día desde la tarea programada (cron.php)<?= setting('gdpr_last_run') !== '' ? '; última vez el ' . e(date('d/m/Y', strtotime(setting('gdpr_last_run')))) : '' ?>. Lo borrado queda anotado en el registro de abajo.</p>
  <?php foreach (GDPR_RETENTION as $k => [$label, $help]): ?>
  <label><?= e($label) ?><input type="number" name="<?= $k ?>" min="0" max="240" value="<?= gdpr_months($k) ?>" style="max-width:8rem"><small class="muted"><?= e($help) ?></small></label>
  <?php endforeach ?>
  <div class="actions"><button class="btn primary">Guardar</button>
    <button class="btn" name="run" value="1" onclick="return confirm('Se borrarán ahora los datos que superen los plazos. No se puede deshacer. ¿Continuar?')">Guardar y aplicar ahora</button></div>
</form>

<h2>Registro de borrados y exportaciones</h2>
<div class="card table"><table>
  <thead><tr><th>Fecha</th><th>Motivo</th><th>Detalle</th><th>Elementos</th></tr></thead>
  <tbody>
  <?php foreach ($log as $l): ?>
    <tr><td class="nowrap"><?= e(fecha($l['at'])) ?></td><td><?= e(['retention' => 'Plazo de conservación', 'erase' => 'Supresión', 'export' => 'Exportación'][$l['event']] ?? $l['event']) ?></td>
      <td><?= e($l['detail']) ?></td><td><?= (int)$l['n'] ?></td></tr>
  <?php endforeach ?>
  <?php if (!$log): ?><tr><td colspan="4" class="empty">Todavía no se ha borrado ni exportado nada.</td></tr><?php endif ?>
  </tbody>
</table></div>
<?php layout_end();
