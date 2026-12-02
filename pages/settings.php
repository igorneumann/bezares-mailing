<?php
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$fields = ['company', 'address', 'color', 'unsub_text', 'from_name', 'from_email', 'reply_to', 'driver',
    'smtp_host', 'smtp_port', 'smtp_secure', 'smtp_user', 'batch', 'hourly_limit',
    'bounce_email', 'bounce_host', 'bounce_port', 'bounce_secure', 'bounce_user', 'bounce_folder', 'bounce_soft_limit',
    'social_web', 'social_linkedin', 'social_x', 'social_facebook', 'social_youtube', 'google_review_url'];

if ($a === 'save' && $isPost) {
    foreach ($fields as $f) if (isset($_POST[$f])) set_setting($f, trim((string)$_POST[$f]));
    if (setting('google_review_url') !== '' && !preg_match('#^https?://#i', setting('google_review_url'))) set_setting('google_review_url', '');
    if (isset($_POST['smtp_pass'])) set_setting('smtp_pass', (string)$_POST['smtp_pass']);
    // Rebotes: la contraseña no se vuelve a mostrar (vacío = se queda la guardada)
    if (isset($_POST['bounce_host'])) {
        set_setting('bounce_verp', !empty($_POST['bounce_verp']) ? '1' : '0');
        if (trim((string)($_POST['bounce_pass'] ?? '')) !== '') set_setting('bounce_pass', (string)$_POST['bounce_pass']);
        if (setting('bounce_email') !== '' && !valid_email(setting('bounce_email'))) set_setting('bounce_email', '');
        if (!preg_match('/^[a-z0-9.-]*$/i', setting('bounce_host'))) set_setting('bounce_host', '');
        if (!in_array(setting('bounce_secure'), ['ssl', 'tls'], true)) set_setting('bounce_secure', 'ssl');
        set_setting('bounce_soft_limit', (string)max(1, min(10, (int)setting('bounce_soft_limit', '3'))));
        if (setting('bounce_email') === '' && setting('bounce_verp') === '1') set_setting('bounce_verp', '0');
    }
    // IA: la clave no se vuelve a mostrar; vacío = se queda la guardada
    if (!empty($_POST['openai_forget'])) set_setting('openai_key', '');
    elseif (trim((string)($_POST['openai_key'] ?? '')) !== '') set_setting('openai_key', trim((string)$_POST['openai_key']));
    if (isset($_POST['openai_model'])) set_setting('openai_model', preg_match('/^[\w.\-:]{1,60}$/', trim((string)$_POST['openai_model'])) ? trim((string)$_POST['openai_model']) : '');
    $msg = 'Ajustes guardados.';
    // Dirección de la aplicación: base de todos los enlaces y de las cookies. Se guarda en data/config.php.
    if (isset($_POST['base_url'])) {
        $base = rtrim(trim((string)$_POST['base_url']), '/');
        if (!valid_base_url($base)) {
            $msg .= ' La dirección de la aplicación no se cambió porque no es válida.';
        } elseif ($base !== config_base_url()) {
            if (write_config(['base_url' => $base])) {
                set_setting('base_url', ''); // la antigua de Ajustes ya no se usa
                $msg .= ' Dirección guardada en data/config.php.';
            } else {
                $msg .= " No se pudo escribir data/config.php: añada a mano la línea 'base_url' => '$base', en ese archivo.";
            }
        }
    }
    if (isset(ADMIN_TABS[$_POST['default_tab'] ?? ''])) set_setting('default_tab', (string)$_POST['default_tab']);
    if (isset($_POST['contacts_per_page']) && in_array((int)$_POST['contacts_per_page'], PER_PAGE_OPTIONS, true)) set_setting('contacts_per_page', (string)(int)$_POST['contacts_per_page']);
    $https = str_starts_with(base_url(), 'https://');
    set_setting('force_https', $https && !empty($_POST['force_https']) ? '1' : '0');
    // URLs de confianza que pueden incrustar la aplicación (Nextcloud, intranet…)
    if (isset($_POST['frame_origins'])) {
        $ok = []; $bad = [];
        foreach (preg_split('/[\r\n,]+/', (string)$_POST['frame_origins'], -1, PREG_SPLIT_NO_EMPTY) as $o) {
            if (trim($o) === '') continue;
            $n = normalize_origin($o);
            if ($n !== '') $ok[$n] = true; else $bad[] = $o;
        }
        set_setting('frame_origins', implode("\n", array_keys($ok)));
        if ($bad) $msg .= ' Se ignoraron estas URLs de confianza no válidas (una por línea, por ejemplo https://cloud.bezares.com): ' . implode(', ', $bad) . '.';
        if ($ok && cross_site_embedding() && !$https) $msg .= ' Para incrustar desde otro dominio la aplicación tiene que usar https://.';
    }
    if (!empty($_POST['force_https']) && !$https) $msg .= ' «Forzar HTTPS» requiere que la dirección empiece por https://.';
    $f = $_FILES['logo'] ?? null;
    if ($f && $f['error'] === UPLOAD_ERR_OK) {
        $info = @getimagesize($f['tmp_name']);
        $types = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_GIF => 'gif'];
        if ($info && isset($types[$info[2]])) {
            $name = 'logo-' . token(3) . '.' . $types[$info[2]];
            if (move_uploaded_file($f['tmp_name'], ROOT . '/uploads/' . $name)) set_setting('logo', $name);
            else $msg = 'Ajustes guardados, pero no se pudo guardar el logo (permisos de la carpeta uploads).';
        } else $msg = 'Ajustes guardados, pero el logo debe ser PNG, JPG o GIF.';
    }
    if (($new = (string)($_POST['newpass'] ?? '')) !== '') {
        // Cambiar la contraseña exige la actual (límite de intentos) y cierra las demás sesiones y navegadores recordados
        $uid = (int)$_SESSION['uid'];
        $pwKey = 'pwchange:' . $uid;
        $user = one('SELECT * FROM users WHERE id = ?', [$uid]);
        if (strlen($new) < 8) $msg .= ' La contraseña no se cambió: mínimo 8 caracteres.';
        elseif (!throttle_ok($pwKey, 5, 3600)) $msg .= ' La contraseña no se cambió: demasiados intentos con la contraseña actual incorrecta. Espere una hora.';
        elseif (!$user || !password_verify((string)($_POST['curpass'] ?? ''), $user['pass_hash'])) {
            throttle_hit($pwKey);
            $msg .= ' La contraseña no se cambió: la contraseña actual no es correcta.';
        } else {
            q('UPDATE users SET pass_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $uid]);
            throttle_clear($pwKey);
            $remembered = remember_parts() !== null;
            remember_revoke_all($uid);
            $user = one('SELECT * FROM users WHERE id = ?', [$uid]);
            login_user($user); // esta sesión sigue abierta con la nueva huella; las demás quedan cerradas
            if ($remembered) remember_set($user);
            $msg .= ' Contraseña cambiada. Se han cerrado las sesiones abiertas en otros navegadores.';
        }
    }
    flash($msg);
    redirect('index.php?p=settings');
}
if ($a === 'selfcheck' && $isPost) {
    $problems = exposure_check();
    set_setting('exposure', json_encode(['at' => now(), 'problems' => $problems], JSON_UNESCAPED_UNICODE));
    flash($problems ? 'Se han encontrado problemas de seguridad en el servidor: revise «Seguridad del servidor».' : 'Comprobación superada: las carpetas internas no son accesibles desde Internet.', $problems ? 'err' : 'ok');
    redirect('index.php?p=settings#seguridad');
}
/* Botones «Probar conexión»: prueban lo que hay escrito en el formulario (sin guardarlo); responden en JSON */
if (($a === 'probe_smtp' || $a === 'probe_imap') && $isPost) {
    header('Content-Type: application/json; charset=UTF-8');
    $in = fn(string $k) => trim((string)($_POST[$k] ?? setting($k)));
    try {
        $key = 'probe:' . (int)$_SESSION['uid'];
        if (!throttle_ok($key, 30, 3600)) throw new RuntimeException('Demasiadas pruebas en la última hora. Espere un poco.');
        throttle_hit($key);
        if ($a === 'probe_smtp') {
            if ($in('smtp_host') === '') throw new RuntimeException('Indique el servidor SMTP.');
            $from = valid_email($in('bounce_email')) ? $in('bounce_email') : $in('from_email');
            if (!valid_email($from)) throw new RuntimeException('Indique el correo del remitente.');
            $smtp = new Smtp($in('smtp_host'), (int)($in('smtp_port') ?: 587), (string)($_POST['smtp_secure'] ?? setting('smtp_secure', 'tls')), $in('smtp_user'),
                (string)($_POST['smtp_pass'] ?? setting('smtp_pass')));
            $msg = $smtp->probe($from);
        } else {
            $host = strtolower($in('bounce_host'));
            if ($host === '' || $in('bounce_user') === '') throw new RuntimeException('Indique el servidor IMAP y el usuario del buzón de rebotes.');
            $pass = (string)($_POST['bounce_pass'] ?? '') !== '' ? (string)$_POST['bounce_pass'] : setting('bounce_pass');
            if ($pass === '') throw new RuntimeException('Indique la contraseña del buzón de rebotes.');
            $msg = bounce_probe($host, (int)($in('bounce_port') ?: 993), ($_POST['bounce_secure'] ?? '') === 'tls' ? 'tls' : 'ssl', $in('bounce_user'), $pass, $in('bounce_folder'));
        }
        echo json_encode(['ok' => true, 'msg' => $msg], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'msg' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    return;
}
if ($a === 'bounces' && $isPost) {
    if (!bounce_enabled()) { flash('Indique el servidor IMAP y el usuario del buzón de rebotes y guarde los ajustes.', 'err'); redirect('index.php?p=settings#rebotes'); }
    $lines = bounce_run(true);
    if (setting('bounce_last_error') !== '') flash('Buzón de rebotes: ' . setting('bounce_last_error'), 'err');
    else flash('Buzón revisado: ' . preg_replace('/^[^·]*· /', '', setting('bounce_last_ok')) . '.' . (count($lines) > 1 ? ' ' . implode(' · ', array_slice($lines, 0, 8)) : ''));
    redirect('index.php?p=settings#rebotes');
}
if ($a === 'test' && $isPost) {
    [$list, $bad] = test_recipients((string)($_POST['to'] ?? ''));
    $html = '<p>Este es un correo de prueba de Bezares Mailing. Si lo ha recibido, la configuración de envío es correcta.</p>';
    $ok = []; $fail = [];
    $smtp = null;
    foreach ($list as $to) {
        try { deliver($to, ['subject' => 'Prueba de configuración', 'html' => $html, 'text' => html_to_text($html)], $smtp); $ok[] = $to; }
        catch (Throwable $e) { $fail[] = "$to (" . $e->getMessage() . ')'; $smtp = null; }
    }
    if ($smtp) $smtp->close();
    if ($ok) flash('Correo de prueba enviado a ' . implode(', ', $ok) . '.');
    if ($fail) flash('Fallo en el envío a: ' . implode(' · ', $fail), 'err');
    if ($bad) flash('Direcciones no válidas, omitidas: ' . implode(', ', $bad), 'err');
    if (!$list && !$bad) flash('Indique al menos un correo.', 'err');
    $_SESSION['test_to'] = implode(', ', $list);
    redirect('index.php?p=settings');
}

$s = fn($k, $d = '') => e(setting($k, $d));
$sel = fn($k, $v, $d = '') => setting($k, $d) === $v ? 'selected' : '';
$me = (string)val('SELECT email FROM users WHERE id = ?', [$_SESSION['uid']]);
$cron = base_url() . '/cron.php?key=' . setting('cron_key');
layout_start('Ajustes', 'settings'); ?>
<div class="head"><h1>Ajustes</h1></div>
<form method="post" action="index.php?p=settings&a=save" enctype="multipart/form-data">
<?= csrf_field() ?>
<div class="cols">
  <div class="card form">
    <h2>Empresa y diseño</h2>
    <label>Nombre de la empresa<input name="company" value="<?= $s('company') ?>"></label>
    <label>Dirección (aparece en el pie de los correos)<textarea name="address" rows="2"><?= $s('address') ?></textarea></label>
    <div class="row2">
      <label>Color corporativo<input type="color" name="color" value="<?= brand_color() ?>"></label>
      <label>Logo (PNG/JPG)<input type="file" name="logo" accept="image/png,image/jpeg,image/gif"></label>
    </div>
    <?php if (logo_url()): ?><p><img src="<?= e(logo_url()) ?>" alt="Logo actual" style="max-height:60px"></p><?php endif ?>
    <label>Texto de baja (el texto entre [corchetes] será el enlace)<input name="unsub_text" value="<?= $s('unsub_text') ?>"></label>
    <?php $here = rtrim(detect_base_url(), '/'); $mismatch = config_base_url() === '' && stored_base_url() !== '' && stored_base_url() !== $here; ?>
    <label>Dirección web de esta aplicación<input type="url" name="base_url" value="<?= e($mismatch ? $here : base_url()) ?>" required></label>
    <?php if ($mismatch): ?><p class="muted" style="color:#a12626;margin-top:-.5rem">La dirección guardada era <code><?= e(stored_base_url()) ?></code>, pero está entrando por <code><?= e($here) ?></code>. Guarde los ajustes para usar la nueva en los enlaces de los correos.</p>
    <?php elseif (config_base_url() === ''): ?><p class="muted" style="margin-top:-.5rem">Al guardar, la dirección se escribe en <code>data/config.php</code>.</p>
    <?php else: ?><p class="muted" style="margin-top:-.5rem">Se guarda en <code>data/config.php</code> (<code>'base_url' =&gt; '…'</code>). Si cambia de dominio y no puede entrar, edite esa línea en el archivo.</p><?php endif ?>
    <label class="check"><input type="checkbox" name="force_https" <?= setting('force_https') === '1' ? 'checked' : '' ?> <?= str_starts_with(base_url(), 'https://') ? '' : 'disabled' ?>> Forzar HTTPS (redirige http → https y activa HSTS)</label>
    <label>URLs de confianza que pueden incrustar la aplicación (una por línea)
      <textarea name="frame_origins" rows="2" placeholder="https://cloud.bezares.com"><?= e(implode("\n", frame_origins())) ?></textarea></label>
    <p class="muted" style="margin-top:-.5rem">Por ejemplo, la dirección de su Nextcloud para mostrar la aplicación con la app «External sites». Puede pegar la dirección completa: se guarda solo el dominio. Admite <code>https://*.bezares.com</code>. Las demás webs no pueden incrustarla.<?= frame_origins() && cookie_samesite() === 'None' ? ' Como están en otro dominio, las cookies de sesión se envían en modo «SameSite=None; Partitioned» para que el inicio de sesión funcione dentro del marco.' : '' ?></p>
    <?php if (!str_starts_with(base_url(), 'https://')): ?><p class="muted" style="color:#a12626">La dirección usa http: las contraseñas y las cookies viajan sin cifrar. Active un certificado en el hosting y cambie la dirección a https://.</p><?php endif ?>
    <h3>Redes sociales (temas Newsletter y Destacado)</h3>
    <div class="row2">
      <label>Web<input name="social_web" value="<?= $s('social_web') ?>"></label>
      <label>LinkedIn<input name="social_linkedin" value="<?= $s('social_linkedin') ?>"></label>
      <label>X / Twitter<input name="social_x" value="<?= $s('social_x') ?>"></label>
      <label>Facebook<input name="social_facebook" value="<?= $s('social_facebook') ?>"></label>
      <label>YouTube<input name="social_youtube" value="<?= $s('social_youtube') ?>"></label>
    </div>
    <h3>Reseñas en Google</h3>
    <label>Enlace para dejar una reseña en Google<input type="url" name="google_review_url" value="<?= $s('google_review_url') ?>" placeholder="https://g.page/r/…/review"></label>
    <p class="muted" style="margin-top:-.5rem">Lo usa el botón del correo de agradecimiento de las encuestas (<code>{{enlace_google}}</code>). En Google Business Profile: «Pedir reseñas» → copiar el enlace.</p>
  </div>
  <div class="card form">
    <h2>Envío de correo</h2>
    <div class="row2">
      <label>Nombre del remitente<input name="from_name" value="<?= $s('from_name') ?>"></label>
      <label>Correo del remitente *<input type="email" name="from_email" value="<?= $s('from_email') ?>" placeholder="mailing@sudominio.com"></label>
    </div>
    <label>Responder a (opcional)<input type="email" name="reply_to" value="<?= $s('reply_to') ?>"></label>
    <label>Método
      <select name="driver">
        <option value="smtp" <?= $sel('driver', 'smtp', 'smtp') ?>>SMTP (recomendado)</option>
        <option value="mail" <?= $sel('driver', 'mail') ?>>Función mail() del hosting</option>
      </select></label>
    <div class="row2">
      <label>Servidor SMTP<input name="smtp_host" value="<?= $s('smtp_host') ?>" placeholder="smtp.sudominio.com"></label>
      <label>Puerto<input type="number" name="smtp_port" value="<?= $s('smtp_port', '587') ?>"></label>
      <label>Seguridad
        <select name="smtp_secure">
          <option value="tls" <?= $sel('smtp_secure', 'tls', 'tls') ?>>STARTTLS (puerto 587)</option>
          <option value="ssl" <?= $sel('smtp_secure', 'ssl') ?>>SSL/TLS (puerto 465)</option>
          <option value="" <?= $sel('smtp_secure', '') ?>>Ninguna</option>
        </select></label>
      <label>Usuario<input name="smtp_user" value="<?= $s('smtp_user') ?>" autocomplete="off"></label>
    </div>
    <label>Contraseña SMTP<input type="password" name="smtp_pass" id="smtp_pass" value="<?= $s('smtp_pass') ?>" autocomplete="new-password"></label>
    <label class="check showpass"><input type="checkbox" data-showpass="#smtp_pass"> Mostrar contraseña</label>
    <p class="probe"><button type="button" class="btn" data-probe="index.php?p=settings&a=probe_smtp">Probar conexión SMTP</button> <span class="muted">Se conecta con los datos escritos (aunque no estén guardados) y comprueba el usuario y el remitente, sin enviar ningún correo.</span></p>
    <div class="row2">
      <label>Correos por lote<input type="number" min="1" max="200" name="batch" value="<?= $s('batch', '20') ?>"></label>
      <label>Límite por hora (0 = sin límite)<input type="number" min="0" name="hourly_limit" value="<?= $s('hourly_limit', '0') ?>"></label>
    </div>
    <p class="muted">Muchos hostings compartidos limitan los envíos por hora (por ejemplo 100–500). Indique aquí ese límite para no superarlo; lo que quede en cola se enviará en las horas siguientes.</p>
    <h3 id="rebotes">Rebotes (avisos de «no entregado»)</h3>
    <p class="muted">El servidor SMTP acepta el correo y la aplicación lo cuenta como enviado; si luego no se puede entregar (buzón inexistente, lleno…), el aviso llega horas después al <b>remitente del sobre</b>. Con un buzón de rebotes, la tarea programada lo lee y marca esos envíos como «Fallido» y el contacto como «Rebotado» (si el error es permanente o se repite).</p>
    <div class="row2">
      <label>Correo para los rebotes (remitente del sobre)<input type="email" name="bounce_email" value="<?= $s('bounce_email') ?>" placeholder="rebotes@<?= e(substr(strrchr(setting('from_email') ?: '@sudominio.com', '@'), 1)) ?>"></label>
      <label>Avisos temporales para marcar «Rebotado»<input type="number" min="1" max="10" name="bounce_soft_limit" value="<?= $s('bounce_soft_limit', '3') ?>"></label>
    </div>
    <p class="muted" style="margin-top:-.5rem">Vacío: los avisos siguen llegando al correo del remitente (también se pueden leer desde ahí indicando ese buzón abajo). Use una dirección del mismo dominio que el remitente para no afectar a SPF/DMARC. El «De» y el «Responder a» no cambian.</p>
    <label class="check"><input type="checkbox" name="bounce_verp" value="1" <?= setting('bounce_verp') === '1' ? 'checked' : '' ?>> Una dirección distinta por envío (VERP)</label>
    <p class="muted" style="margin-top:-.5rem">Por ejemplo <code>rebotes+q123-…@</code>: identifica cada aviso con seguridad, pero el servidor de correo tiene que entregar las direcciones con «+» en el buzón (compruébelo enviando un correo a <code>rebotes+prueba@…</code>). Sin VERP, los avisos se reconocen por la referencia del mensaje o por la dirección del contacto.</p>
    <div class="row2">
      <label>Servidor IMAP del buzón<input name="bounce_host" value="<?= $s('bounce_host') ?>" placeholder="mail.sudominio.com"></label>
      <label>Puerto<input type="number" name="bounce_port" value="<?= $s('bounce_port', '993') ?>"></label>
      <label>Seguridad
        <select name="bounce_secure">
          <option value="ssl" <?= $sel('bounce_secure', 'ssl', 'ssl') ?>>SSL/TLS (puerto 993)</option>
          <option value="tls" <?= $sel('bounce_secure', 'tls') ?>>STARTTLS (puerto 143)</option>
        </select></label>
      <label>Usuario<input name="bounce_user" value="<?= $s('bounce_user') ?>" autocomplete="off"></label>
      <label>Contraseña<input type="password" name="bounce_pass" id="bounce_pass" value="" autocomplete="new-password" placeholder="<?= setting('bounce_pass') !== '' ? 'Guardada; vacío = no cambiar' : '' ?>"></label>
      <label>Carpeta<input name="bounce_folder" value="<?= $s('bounce_folder', 'INBOX') ?>"></label>
    </div>
    <p class="probe"><button type="button" class="btn" data-probe="index.php?p=settings&a=probe_imap">Probar conexión IMAP</button> <span class="muted">Entra en el buzón con los datos escritos (aunque no estén guardados), sin leer ni cambiar nada.</span></p>
    <?php if (bounce_enabled()): $nb = all("SELECT kind, COUNT(*) n FROM bounces WHERE at >= ? GROUP BY kind", [date('Y-m-d H:i:s', time() - 30 * 86400)]); $nb = array_column($nb, 'n', 'kind'); ?>
      <p class="muted">Solo se lee (no se borra ni se marca nada). <?= setting('bounce_last_error') !== '' ? '<span class="badtxt">Último error: ' . e(setting('bounce_last_error')) . '</span>' : (setting('bounce_last_ok') !== '' ? 'Última revisión: ' . e(setting('bounce_last_ok')) . '.' : 'Todavía no se ha revisado.') ?>
        Últimos 30 días: <?= (int)($nb['hard'] ?? 0) ?> permanentes, <?= (int)($nb['soft'] ?? 0) ?> temporales, <?= (int)($nb['block'] ?? 0) ?> rechazados por el destino.</p>
      <p><button class="btn" form="bouncecheck">Revisar el buzón ahora</button></p>
    <?php endif ?>
    <h3>Tarea programada (cron)</h3>
    <p class="muted">Para que la cola se envíe sola aunque cierre el navegador, cree en el panel del hosting una tarea cada 5 minutos con esta dirección:</p>
    <pre class="code">wget -q -O /dev/null "<?= e($cron) ?>"</pre>
    <h3 id="ia">Inteligencia artificial</h3>
    <p class="muted">Con una clave de OpenAI aparece «Escribir con IA» en el editor de correos (escribe el texto a partir de una idea y mejora, acorta o hace más formal lo escrito) y «Traducir con IA» en el listado (crea una copia del correo traducida al inglés o al español). Solo se envía a OpenAI la idea, el texto y el asunto, nunca los datos de los contactos.</p>
    <div class="row2">
      <label>Clave de la API de OpenAI<input type="password" name="openai_key" id="openai_key" value="" autocomplete="new-password" placeholder="<?= ai_enabled() ? 'Guardada (termina en ' . e(substr(setting('openai_key'), -4)) . '); vacío = no cambiar' : 'sk-…' ?>"></label>
      <label>Modelo<input name="openai_model" value="<?= $s('openai_model') ?>" placeholder="<?= AI_DEFAULT_MODEL ?>"></label>
    </div>
    <?php if (ai_enabled()): ?><label class="check"><input type="checkbox" name="openai_forget" value="1"> Borrar la clave guardada (desactiva «Escribir con IA»)</label><?php endif ?>
    <h3>Panel</h3>
    <div class="row2">
      <label>Pestaña que se abre al entrar
        <select name="default_tab"><?php foreach (ADMIN_TABS as $k => $l): ?><option value="<?= $k ?>" <?= default_tab() === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach ?></select></label>
      <label>Contactos visibles a la vez en el listado
        <select name="contacts_per_page"><?php $cur = (int)setting('contacts_per_page', '50'); foreach (PER_PAGE_OPTIONS as $n): ?><option value="<?= $n ?>" <?= $cur === $n ? 'selected' : '' ?>><?= per_page_label($n) ?></option><?php endforeach ?></select></label>
    </div>
    <p class="muted">«Todos» muestra el listado completo en una sola página; con muchos miles de contactos puede tardar en cargar.</p>
    <h3>Cambiar contraseña de acceso</h3>
    <p class="muted">Al cambiarla se cierran las sesiones abiertas en otros navegadores.</p>
    <label>Contraseña actual<input type="password" name="curpass" id="curpass" autocomplete="current-password"></label>
    <label class="check showpass"><input type="checkbox" data-showpass="#curpass"> Mostrar contraseña</label>
    <label>Nueva contraseña (<?= e($me) ?>)<input type="password" name="newpass" id="newpass" minlength="8" autocomplete="new-password"></label>
    <label class="check showpass"><input type="checkbox" data-showpass="#newpass"> Mostrar contraseña</label>
  </div>
</div>
<p><button class="btn primary">Guardar ajustes</button></p>
</form>
<form method="post" action="index.php?p=settings&a=bounces" id="bouncecheck"><?= csrf_field() ?></form>
<form method="post" action="index.php?p=settings&a=test" class="card form inlineform">
  <?= csrf_field() ?>
  <h2>Probar el envío</h2>
  <p class="muted">Guarde los ajustes antes de probar.</p>
  <div class="row2"><label>Enviar un correo de prueba a (uno o varios correos separados por comas)<input type="text" name="to" value="<?= e(($_SESSION['test_to'] ?? '') ?: $me) ?>" placeholder="uno@empresa.com, otro@empresa.com" required></label><div class="end"><button class="btn">Enviar prueba</button></div></div>
</form>

<?php
$exp = json_decode((string)setting('exposure'), true) ?: null;
$dataOutside = !str_starts_with((realpath(data_dir()) ?: data_dir()) . DIRECTORY_SEPARATOR, (realpath(ROOT) ?: ROOT) . DIRECTORY_SEPARATOR);
?>
<form method="post" action="index.php?p=settings&a=selfcheck" class="card form" id="seguridad">
  <?= csrf_field() ?>
  <h2>Seguridad del servidor</h2>
  <ul class="secstat">
    <li class="<?= $dataOutside ? 'ok' : 'warn' ?>">Carpeta de datos: <code><?= e(data_dir()) ?></code> <?= $dataOutside ? '(fuera de la carpeta pública)' : '(dentro de la carpeta pública: depende de que el servidor la bloquee)' ?></li>
    <li class="<?= str_starts_with(base_url(), 'https://') ? 'ok' : 'bad' ?>">Dirección: <code><?= e(base_url()) ?></code><?= setting('force_https') === '1' ? ' · HTTPS forzado' : '' ?></li>
    <li class="<?= is_https() ? 'ok' : 'warn' ?>">Esta petición ha llegado por <?= is_https() ? 'HTTPS' : 'HTTP' ?><?= trusted_proxies() ? ' · proxies de confianza: ' . e(implode(', ', trusted_proxies())) : '' ?></li>
    <?php if ($exp): ?>
      <li class="<?= $exp['problems'] ? 'bad' : 'ok' ?>">Última comprobación desde Internet (<?= fecha($exp['at']) ?>): <?= $exp['problems'] ? 'se encontraron problemas' : 'carpetas internas protegidas' ?>
        <?php if ($exp['problems']): ?><ul><?php foreach ($exp['problems'] as $pr): ?><li><?= e($pr) ?></li><?php endforeach ?></ul><?php endif ?></li>
    <?php else: ?><li class="warn">Todavía no se ha comprobado si las carpetas internas son accesibles desde Internet.</li><?php endif ?>
  </ul>
  <p class="muted">La comprobación pide por HTTP, a la dirección de la aplicación, un archivo de prueba creado en la carpeta de datos y una plantilla interna. En Nginx hay que añadir las reglas de <code>nginx.conf.example</code>. Detrás de un proxy inverso, indique su IP en <code>data/config.php</code> (<code>'trusted_proxies' => ['IP']</code>) para que se reconozcan el HTTPS y la IP real de los visitantes.</p>
  <button class="btn">Comprobar ahora</button>
</form>
<?php layout_end();
