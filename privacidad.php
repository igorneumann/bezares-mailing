<?php
/* Solicitudes de protección de datos (RGPD): acceso, supresión, rectificación, portabilidad u oposición.
   Español o inglés (?lang=en). Dirección: /privacidad.php (o /privacidad con la regla de .htaccess / nginx).

   - El formulario crea la solicitud «sin confirmar» y envía un enlace a la dirección indicada. Solo cuando la persona
     lo pulsa (y confirma con un botón, para que los antivirus que abren enlaces no lo hagan por ella) la solicitud
     pasa a «Nueva» y empieza a contar el plazo de un mes. Así nadie puede pedir los datos de otra persona.
   - La página nunca muestra datos: la respuesta se gestiona desde el panel (Privacidad) y se envía por correo.
   - La respuesta al visitante es la misma exista o no la dirección. Límites por IP y por correo, campo trampa y
     marca de tiempo firmada (como el formulario de suscripción). */
declare(strict_types=1);
require __DIR__ . '/lib/public.php';
public_boot();

$lang = lang_es_en($_GET['lang'] ?? $_POST['lang'] ?? 'es');
$ip = client_ip();
$T = [
    'title' => ['Protección de datos', 'Data protection'],
    'intro' => ['Desde este formulario puede ejercer sus derechos sobre los datos personales que %s trata para el envío de comunicaciones y encuestas. Le enviaremos un correo para comprobar que la dirección es suya; una vez confirmada, responderemos en el plazo máximo de un mes.',
        'Use this form to exercise your rights over the personal data that %s processes to send communications and surveys. We will email you to check that the address is yours; once confirmed, we will reply within one month at the latest.'],
    'name' => ['Nombre y apellidos', 'Full name'], 'email' => ['Correo electrónico', 'Email address'],
    'kind' => ['¿Qué desea solicitar?', 'What would you like to request?'],
    'message' => ['Detalles (opcional)', 'Details (optional)'],
    'message_ph' => ['Por ejemplo, qué dato quiere corregir o a qué tratamiento se opone.', 'For example, which data you want corrected or which processing you object to.'],
    'confirm' => ['Confirmo que soy el titular de estos datos (o su representante legal) y acepto que se usen para atender esta solicitud.',
        'I confirm that I am the owner of this data (or their legal representative) and agree that it is used to handle this request.'],
    'send' => ['Enviar solicitud', 'Send request'],
    'bad_email' => ['Indique un correo electrónico válido.', 'Please enter a valid email address.'],
    'bad_name' => ['Indique su nombre.', 'Please enter your name.'],
    'bad_kind' => ['Elija el tipo de solicitud.', 'Please choose the type of request.'],
    'need_confirm' => ['Marque la casilla de confirmación.', 'Please tick the confirmation box.'],
    'sent' => ['Le hemos enviado un correo a %s. Pulse el enlace que contiene para confirmar la solicitud; hasta entonces no podemos tramitarla. El enlace caduca a los %d días.',
        'We have sent an email to %s. Please click the link in it to confirm your request; we cannot process it until then. The link expires in %d days.'],
    'too_many' => ['Se han recibido demasiadas solicitudes desde su conexión. Inténtelo de nuevo más tarde.', 'Too many requests have been received from your connection. Please try again later.'],
    'expired' => ['El formulario ha caducado. Recargue la página e inténtelo de nuevo.', 'The form has expired. Please reload the page and try again.'],
    'error' => ['No hemos podido tramitar la solicitud en este momento. Inténtelo de nuevo más tarde.', 'We could not process your request right now. Please try again later.'],
    'mail_subject' => ['Confirme su solicitud de protección de datos', 'Please confirm your data protection request'],
    'mail_text' => ["Hemos recibido una solicitud de «%s» para esta dirección de correo en %s.\n\nSi la ha hecho usted, pulse el botón para confirmarla. Si no, ignore este mensaje: sin confirmar no se tramita y se borra en unos días.",
        "We have received a request for “%s” for this email address at %s.\n\nIf you made it, click the button to confirm it. If not, please ignore this message: unconfirmed requests are not processed and are deleted within a few days."],
    'mail_button' => ['Confirmar la solicitud', 'Confirm the request'],
    'ask' => ['Confirme su solicitud de «%s» para %s.', 'Please confirm your request for “%s” for %s.'],
    'done' => ['Solicitud confirmada. La atenderemos y le responderemos por correo antes del %s.', 'Request confirmed. We will handle it and reply by email before %s.'],
    'bad_link' => ['El enlace no es válido o ha caducado. Puede enviar una nueva solicitud desde el formulario.', 'The link is not valid or has expired. You can send a new request from the form.'],
    'new_request' => ['Nueva solicitud', 'New request'],
];
$t = function (string $k) use ($T, &$lang): string { return $T[$k][$lang === 'en' ? 1 : 0]; }; // $lang cambia al confirmar
$company = setting('company', 'Bezares');
$self = 'privacidad.php' . ($lang === 'en' ? '?lang=en' : '');
$kindLabel = function (string $k) use (&$lang): string { return GDPR_KINDS[$k][$lang === 'en' ? 1 : 0] ?? $k; };
$fmtDate = function (string $d) use (&$lang): string { return date($lang === 'en' ? 'F j, Y' : 'd/m/Y', strtotime($d)); };

/* ---------- Confirmación desde el correo: GET muestra un botón, POST confirma ---------- */
$raw = (string)($_POST['t'] ?? $_GET['t'] ?? '');
if ($raw !== '') {
    if (!throttle_ok('gdpr-try:' . $ip, 30, 3600)) public_message($t('title'), $t('too_many'), 'err', $lang);
    $req = preg_match('/^[a-f0-9]{48}$/', $raw)
        ? one("SELECT * FROM gdpr_requests WHERE token_hash = ? AND status = 'unverified' AND created_at >= ?", [hash('sha256', $raw), date('Y-m-d H:i:s', time() - GDPR_UNVERIFIED_DAYS * 86400)])
        : null;
    if (!$req) { throttle_hit('gdpr-try:' . $ip); public_message($t('title'), $t('bad_link'), 'err', $lang); }
    $lang = lang_es_en($req['lang']);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $now = now();
        $due = gdpr_due($now);
        // Un solo uso: solo una petición consigue pasarla de «sin confirmar» a «nueva»
        $ok = q("UPDATE gdpr_requests SET status = 'new', token_hash = NULL, verified_at = ?, due_at = ? WHERE id = ? AND status = 'unverified'", [$now, $due, $req['id']])->rowCount() === 1;
        if (!$ok) public_message($t('title'), $t('bad_link'), 'err', $lang);
        // Aviso a los administradores (sin los datos de la persona: se consultan en el panel)
        try {
            $url = base_url() . '/index.php?p=privacy&a=view&id=' . (int)$req['id'];
            $subj = 'Nueva solicitud RGPD: ' . (GDPR_KINDS[$req['kind']][0] ?? $req['kind']);
            foreach (array_column(all('SELECT email FROM users'), 'email') as $to)
                gdpr_send($to, $subj, gdpr_mail_html('es', $subj, "Se ha confirmado una solicitud de «" . (GDPR_KINDS[$req['kind']][0] ?? $req['kind']) . "». Hay que responder antes del " . date('d/m/Y', strtotime($due)) . '.', ['Abrir la solicitud', $url]));
        } catch (Throwable $e) {}
        public_message($t('title'), sprintf($t('done'), $fmtDate($due)), 'ok', $lang);
    }
    public_start($t('title'), $lang); ?>
    <div class="pmsg"><h1><?= e($t('title')) ?></h1><p><?= sprintf(e($t('ask')), e($kindLabel($req['kind'])), '<b>' . e($req['email']) . '</b>') ?></p></div>
    <form method="post" action="privacidad.php" class="center-form">
      <input type="hidden" name="t" value="<?= e($raw) ?>"><input type="hidden" name="lang" value="<?= $lang ?>">
      <button class="btn primary big"><?= e($t('mail_button')) ?></button>
    </form>
    <?php public_end(); exit;
}

/* ---------- Formulario ---------- */
$in = ['name' => '', 'email' => '', 'kind' => '', 'message' => ''];
$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($in as $k => $_) $in[$k] = trim((string)($_POST[$k] ?? ''));
    $in['name'] = mb_substr($in['name'], 0, 150);
    $in['message'] = mb_substr($in['message'], 0, 3000);
    $email = norm_email($in['email']);
    $ts = (int)($_POST['ts'] ?? 0);
    $bot = ($_POST['web'] ?? '') !== '' || !hash_equals(sign('gts' . $ts), (string)($_POST['th'] ?? '')) || time() - $ts < 2;
    $neutral = sprintf($t('sent'), $email, GDPR_UNVERIFIED_DAYS);
    if ($bot) public_message($t('title'), $neutral, 'ok', $lang);
    if (!throttle_ok('gdpr-ip:' . $ip, 5, 3600) || !throttle_ok('gdpr-ip:' . $ip, 20, 86400)) public_message($t('title'), $t('too_many'), 'err', $lang);
    if (time() - $ts > 43200) $errors['form'] = $t('expired');
    if ($in['name'] === '') $errors['name'] = $t('bad_name');
    if (!valid_email($email)) $errors['email'] = $t('bad_email');
    if (!isset(GDPR_KINDS[$in['kind']])) $errors['kind'] = $t('bad_kind');
    if (empty($_POST['confirm'])) $errors['confirm'] = $t('need_confirm');
    if (!$errors) {
        throttle_hit('gdpr-ip:' . $ip);
        // Por dirección: como mucho 3 correos de verificación al día (la respuesta al visitante es la misma)
        if (throttle_ok('gdpr-mail:' . $email, 3, 86400) && throttle_ok('gdpr-mail-all', 60, 3600)) {
            throttle_hit('gdpr-mail:' . $email);
            throttle_hit('gdpr-mail-all');
            $tok = token(24);
            try {
                insert('INSERT INTO gdpr_requests (kind, name, email, message, status, channel, lang, token_hash, ip, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)',
                    [$in['kind'], $in['name'], $email, $in['message'], 'unverified', 'web', $lang, hash('sha256', $tok), $ip, now()]);
                $url = base_url() . '/privacidad.php?t=' . $tok;
                gdpr_send($email, $t('mail_subject'), gdpr_mail_html($lang, $t('mail_subject'), sprintf($t('mail_text'), $kindLabel($in['kind']), $company), [$t('mail_button'), $url]));
            } catch (Throwable $e) {
                public_message($t('title'), $t('error'), 'err', $lang);
            }
        }
        public_message($t('title'), $neutral, 'ok', $lang);
    }
}

$ts = time();
public_start($t('title'), $lang); ?>
<h1><?= e($t('title')) ?></h1>
<p class="intro"><?= e(sprintf($t('intro'), $company)) ?></p>
<?php if (isset($errors['form'])): ?><div class="pmsg err"><p><?= e($errors['form']) ?></p></div><?php endif ?>
<form method="post" action="<?= e($self) ?>" class="survey" novalidate>
  <input type="hidden" name="lang" value="<?= $lang ?>"><input type="hidden" name="ts" value="<?= $ts ?>"><input type="hidden" name="th" value="<?= sign('gts' . $ts) ?>">
  <div class="hp" aria-hidden="true"><label>No rellenar<input name="web" tabindex="-1" autocomplete="off"></label></div>
  <fieldset class="<?= isset($errors['name']) ? 'bad' : '' ?>"><legend><?= e($t('name')) ?> <em>*</em></legend>
    <input type="text" name="name" value="<?= e($in['name']) ?>" required maxlength="150" autocomplete="name">
    <?php if (isset($errors['name'])): ?><p class="error"><?= e($errors['name']) ?></p><?php endif ?></fieldset>
  <fieldset class="<?= isset($errors['email']) ? 'bad' : '' ?>"><legend><?= e($t('email')) ?> <em>*</em></legend>
    <input type="email" name="email" value="<?= e($in['email']) ?>" required autocomplete="email" placeholder="<?= e(tr('email_ph', $lang)) ?>">
    <?php if (isset($errors['email'])): ?><p class="error"><?= e($errors['email']) ?></p><?php endif ?></fieldset>
  <fieldset class="<?= isset($errors['kind']) ? 'bad' : '' ?>"><legend><?= e($t('kind')) ?> <em>*</em></legend>
    <?php foreach (GDPR_KINDS as $k => $l): ?>
    <label class="check"><input type="radio" name="kind" value="<?= $k ?>" <?= $in['kind'] === $k ? 'checked' : '' ?>> <?= e($l[$lang === 'en' ? 1 : 0]) ?></label>
    <?php endforeach ?>
    <?php if (isset($errors['kind'])): ?><p class="error"><?= e($errors['kind']) ?></p><?php endif ?></fieldset>
  <fieldset><legend><?= e($t('message')) ?></legend>
    <textarea name="message" rows="4" maxlength="3000" placeholder="<?= e($t('message_ph')) ?>"><?= e($in['message']) ?></textarea></fieldset>
  <fieldset class="<?= isset($errors['confirm']) ? 'bad' : '' ?>">
    <label class="check"><input type="checkbox" name="confirm" value="1" <?= !empty($_POST['confirm']) ? 'checked' : '' ?>> <span><?= e($t('confirm')) ?></span></label>
    <?php $pol = setting('sub_privacy_' . $lang) ?: setting('sub_privacy_es'); if ($pol !== ''): ?><p class="muted" style="margin:.4rem 0 0"><a href="<?= e($pol) ?>" target="_blank" rel="noopener"><?= $lang === 'en' ? 'Privacy policy' : 'Política de privacidad' ?></a></p><?php endif ?>
    <?php if (isset($errors['confirm'])): ?><p class="error"><?= e($errors['confirm']) ?></p><?php endif ?></fieldset>
  <button class="btn primary big"><?= e($t('send')) ?></button>
</form>
<?php public_end();
