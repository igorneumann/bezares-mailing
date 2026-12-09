<?php
declare(strict_types=1);

/* =====================================================================
   RGPD: consentimientos, plazos de conservación y solicitudes de los interesados.

   - gdpr_consents: historial de consentimientos (solo se añade, nunca se modifica). Cada fila dice qué finalidad, si se
     dio o se retiró, de dónde vino (fuente), el texto que se aceptó, la IP y la fecha. Al borrar un contacto se quita
     el enlace (contact_id = NULL) pero se conserva la prueba.
   - gdpr_log: lo que se ha borrado (por los plazos de conservación o por una solicitud) y cuándo.
   - gdpr_requests: solicitudes de acceso, supresión, rectificación, portabilidad u oposición. Las de la página pública
     (privacidad.php) no cuentan hasta que la persona confirma desde el enlace del correo; desde entonces hay un mes.
   ===================================================================== */

const GDPR_PURPOSES = [
    'newsletter' => 'Boletín y comunicaciones comerciales',
    'forms' => 'Tratamiento de los datos de formularios y encuestas',
    'profiling' => 'Perfilado y análisis (aperturas y clics)',
    'terms' => 'Condiciones y política de privacidad',
];
const GDPR_KINDS = [
    'access' => ['Acceso a sus datos', 'Access to my data'],
    'delete' => ['Supresión (derecho al olvido)', 'Erasure (right to be forgotten)'],
    'rectify' => ['Rectificación', 'Rectification'],
    'portability' => ['Portabilidad', 'Data portability'],
    'objection' => ['Oposición o limitación del tratamiento', 'Objection or restriction of processing'],
];
const GDPR_STATUS = ['unverified' => 'Sin confirmar', 'new' => 'Nueva', 'progress' => 'En curso', 'done' => 'Atendida', 'rejected' => 'Rechazada'];
const GDPR_CHANNELS = ['web' => 'Formulario web', 'email' => 'Correo electrónico', 'phone' => 'Teléfono', 'post' => 'Correo postal', 'inperson' => 'En persona', 'other' => 'Otro'];
/* Plazos de conservación (ajuste => [título, explicación]). Meses; 0 = no se borra nunca. */
const GDPR_RETENTION = [
    'gdpr_ret_contacts' => ['Contactos inactivos sin suscripción', 'Contactos que nunca confirmaron, se dieron de baja o rebotaron, sin actividad (envíos, aperturas, clics ni respuestas) en ese tiempo. Se borran con sus respuestas y su historial de envíos.'],
    'gdpr_ret_responses' => ['Respuestas a encuestas y formularios', 'Respuestas más antiguas que ese plazo (también las de contactos que siguen suscritos).'],
    'gdpr_ret_sends' => ['Registro de envíos (destinatarios, aperturas y clics)', 'Detalle por destinatario de los envíos más antiguos que ese plazo. Los totales de cada envío se conservan, pero sus estadísticas detalladas desaparecen.'],
];
const GDPR_UNVERIFIED_DAYS = 7; // las solicitudes sin confirmar se borran pasado este plazo

function gdpr_ip(): string { return PHP_SAPI === 'cli' ? '' : client_ip(); }

/** Registra un consentimiento (o su retirada). Nunca debe romper el flujo que lo llama. */
function gdpr_consent(?int $cid, string $email, string $purpose, bool $granted, string $source, string $wording = ''): void
{
    if (!isset(GDPR_PURPOSES[$purpose])) return;
    try {
        q('INSERT INTO gdpr_consents (contact_id, email, purpose, granted, source, wording, ip, at) VALUES (?,?,?,?,?,?,?,?)',
            [$cid ?: null, norm_email($email), $purpose, $granted ? 1 : 0, mb_substr($source, 0, 250), mb_substr($wording, 0, 2000), gdpr_ip(), now()]);
    } catch (Throwable $e) { /* sin tabla todavía (antes de migrar): no se registra */ }
}

/** Consentimientos de un contacto (por id o por su correo, para los que se registraron antes del alta), los más nuevos primero. */
function gdpr_consents_of(array $contact): array
{
    return all('SELECT * FROM gdpr_consents WHERE contact_id = ? OR (contact_id IS NULL AND email = ?) ORDER BY at DESC, id DESC',
        [(int)$contact['id'], norm_email((string)$contact['email'])]);
}
/** Estado actual por finalidad: la fila más reciente de cada una. */
function gdpr_current(array $history): array
{
    $cur = [];
    foreach ($history as $r) $cur[$r['purpose']] ??= $r;
    return $cur;
}

function gdpr_log(string $event, string $detail, int $n = 0): void
{
    try { q('INSERT INTO gdpr_log (at, event, detail, n) VALUES (?,?,?,?)', [now(), $event, mb_substr($detail, 0, 490), $n]); } catch (Throwable $e) {}
}

/* ---------- Exportar y borrar los datos de una persona ---------- */

/** Todos los datos de una dirección de correo, para el derecho de acceso o de portabilidad. */
function gdpr_export(string $email): array
{
    $email = norm_email($email);
    $c = one('SELECT * FROM contacts WHERE email = ?', [$email]);
    $out = ['generado' => date('c'), 'responsable' => setting('company', 'Bezares'), 'correo' => $email];
    if ($c) {
        $out['contacto'] = ['email' => $c['email'], 'nombre' => $c['nombre'], 'apellidos' => $c['apellidos'], 'empresa' => $c['empresa'],
            'etiquetas' => tags_list((string)$c['tags']), 'estado' => $c['status'], 'bajas_de_listados' => optouts($c),
            'alta' => $c['created_at'], 'baja' => $c['unsub_at']];
        $queue = all('SELECT q.id, q.status, q.sent_at, q.opened_at, q.clicked_at, q.clicks, q.unsub_at, e.name, e.subject, s.tag
            FROM queue q LEFT JOIN emails e ON e.id = q.email_id LEFT JOIN sends s ON s.id = q.send_id WHERE q.contact_id = ? ORDER BY q.id', [$c['id']]);
        $out['envios'] = array_map(fn($q) => ['correo' => $q['subject'] ?: $q['name'], 'listado' => $q['tag'], 'estado' => $q['status'],
            'enviado' => $q['sent_at'], 'abierto' => $q['opened_at'], 'primer_clic' => $q['clicked_at'], 'clics' => (int)$q['clicks'],
            'baja_desde_este_correo' => $q['unsub_at'],
            'enlaces_pulsados' => array_map(fn($k) => ['url' => $k['url'], 'fecha' => $k['at'], 'navegador' => $k['ua'], 'ip_abreviada' => $k['ip'],
                'cuenta' => (int)$k['bot'] === 0], all('SELECT url, at, ua, ip, bot FROM clicks WHERE queue_id = ? ORDER BY id', [$q['id']])),
            'aperturas' => array_map(fn($k) => ['fecha' => $k['at'], 'navegador' => $k['ua'], 'ip_abreviada' => $k['ip'],
                'cuenta' => (int)$k['bot'] === 0], all('SELECT at, ua, ip, bot FROM opens WHERE queue_id = ? ORDER BY id', [$q['id']]))], $queue);
    } else {
        $out['contacto'] = null;
    }
    $resp = all('SELECT r.id, r.created_at, r.lang, r.verified, s.title FROM responses r LEFT JOIN surveys s ON s.id = r.survey_id
        WHERE r.email = ?' . ($c ? ' OR r.contact_id = ' . (int)$c['id'] : '') . ' ORDER BY r.id', [$email]);
    $out['respuestas'] = array_map(function ($r) {
        $ans = [];
        foreach (all('SELECT q.label, a.value FROM answers a LEFT JOIN questions q ON q.id = a.question_id WHERE a.response_id = ? ORDER BY q.position, q.id', [$r['id']]) as $a)
            if ((string)$a['value'] !== '') $ans[] = ['pregunta' => (string)$a['label'], 'respuesta' => (string)$a['value']];
        return ['encuesta' => $r['title'], 'fecha' => $r['created_at'], 'idioma' => $r['lang'], 'verificada' => (bool)$r['verified'], 'respuestas' => $ans];
    }, $resp);
    $out['consentimientos'] = array_map(fn($r) => ['finalidad' => GDPR_PURPOSES[$r['purpose']] ?? $r['purpose'], 'otorgado' => (bool)$r['granted'],
        'fuente' => $r['source'], 'texto' => $r['wording'], 'ip' => $r['ip'], 'fecha' => $r['at']],
        all('SELECT * FROM gdpr_consents WHERE email = ?' . ($c ? ' OR contact_id = ' . (int)$c['id'] : '') . ' ORDER BY at, id', [$email]));
    $out['solicitudes'] = array_map(fn($r) => ['tipo' => GDPR_KINDS[$r['kind']][0] ?? $r['kind'], 'estado' => GDPR_STATUS[$r['status']] ?? $r['status'],
        'recibida' => $r['created_at'], 'confirmada' => $r['verified_at'], 'resuelta' => $r['done_at']],
        all("SELECT * FROM gdpr_requests WHERE email = ? AND status <> 'unverified' ORDER BY id", [$email]));
    return $out;
}

/** Resumen de lo que hay guardado de una dirección (para la ficha de la solicitud). */
function gdpr_summary(string $email): array
{
    $email = norm_email($email);
    $c = one('SELECT * FROM contacts WHERE email = ?', [$email]);
    $cid = $c ? (int)$c['id'] : 0;
    return ['contact' => $c,
        'sends' => $cid ? (int)val('SELECT COUNT(*) FROM queue WHERE contact_id = ?', [$cid]) : 0,
        'clicks' => $cid ? (int)val('SELECT COUNT(*) FROM clicks WHERE queue_id IN (SELECT id FROM queue WHERE contact_id = ?)', [$cid]) : 0,
        'responses' => (int)val('SELECT COUNT(*) FROM responses WHERE email = ? OR (contact_id = ? AND contact_id > 0)', [$email, $cid]),
        'consents' => (int)val('SELECT COUNT(*) FROM gdpr_consents WHERE email = ? OR (contact_id = ? AND contact_id > 0)', [$email, $cid])];
}

/** Borra las respuestas indicadas con sus contestaciones. */
function gdpr_delete_responses(array $ids): int
{
    $n = 0;
    foreach (array_chunk(array_map('intval', $ids), 500) as $chunk) {
        $in = implode(',', $chunk);
        q("DELETE FROM answers WHERE response_id IN ($in)");
        $n += q("DELETE FROM responses WHERE id IN ($in)")->rowCount();
    }
    return $n;
}
/** Borra filas de la cola (historial de envío por destinatario) con sus clics y aperturas. */
function gdpr_delete_queue(array $ids): int
{
    $n = 0;
    foreach (array_chunk(array_map('intval', $ids), 500) as $chunk) {
        $in = implode(',', $chunk);
        q("DELETE FROM clicks WHERE queue_id IN ($in)");
        q("DELETE FROM opens WHERE queue_id IN ($in)");
        $n += q("DELETE FROM queue WHERE id IN ($in)")->rowCount();
    }
    return $n;
}

/**
 * Supresión: borra el contacto de esa dirección, sus respuestas (también las del formulario público con ese correo),
 * su historial de envíos, aperturas y clics y sus confirmaciones pendientes. Los consentimientos se conservan como
 * prueba, sin el enlace al contacto. Devuelve los contadores.
 */
function gdpr_erase(string $email, string $why): array
{
    $email = norm_email($email);
    $c = one('SELECT * FROM contacts WHERE email = ?', [$email]);
    $cid = $c ? (int)$c['id'] : 0;
    $own = db()->inTransaction() ? false : db()->beginTransaction();
    try {
        $r = ['contact' => $c ? 1 : 0,
            'responses' => gdpr_delete_responses(array_column(all('SELECT id FROM responses WHERE email = ? OR (contact_id = ? AND contact_id > 0)', [$email, $cid]), 'id')),
            'sends' => $cid ? gdpr_delete_queue(array_column(all('SELECT id FROM queue WHERE contact_id = ?', [$cid]), 'id')) : 0];
        if ($cid) {
            q('DELETE FROM confirmations WHERE contact_id = ?', [$cid]);
            q('UPDATE gdpr_consents SET contact_id = NULL WHERE contact_id = ?', [$cid]);
            q('DELETE FROM contacts WHERE id = ?', [$cid]);
        }
        if ($own) db()->commit();
    } catch (Throwable $e) {
        if ($own && db()->inTransaction()) db()->rollBack();
        throw $e;
    }
    // En el registro no se guarda el correo: solo cuántos datos se borraron y por qué
    gdpr_log('erase', $why . ': ' . ($r['contact'] ? 'contacto' : 'sin ficha de contacto') . ", {$r['responses']} respuesta(s), {$r['sends']} envío(s) con sus aperturas y clics", $r['contact'] + $r['responses'] + $r['sends']);
    return $r;
}

/* ---------- Plazos de conservación (una vez al día desde cron.php) ---------- */

function gdpr_months(string $k): int { return max(0, min(240, (int)setting($k, '0'))); }

/** Aplica los plazos. $force: aunque ya se haya hecho hoy (botón «Aplicar ahora»). Devuelve líneas para el registro del cron. */
function gdpr_retention(bool $force = false): array
{
    if (!$force && setting('gdpr_last_run') === date('Y-m-d')) return [];
    set_setting('gdpr_last_run', date('Y-m-d'));
    $out = [];
    $cut = fn(int $m) => date('Y-m-d H:i:s', strtotime("-$m months"));

    if ($m = gdpr_months('gdpr_ret_contacts')) {
        $c = $cut($m);
        $ids = array_column(all("SELECT id FROM contacts WHERE status <> 'subscribed' AND COALESCE(unsub_at, created_at) < ?
            AND NOT EXISTS (SELECT 1 FROM queue q WHERE q.contact_id = contacts.id AND (q.sent_at >= ? OR q.opened_at >= ? OR q.clicked_at >= ?))
            AND NOT EXISTS (SELECT 1 FROM responses r WHERE r.contact_id = contacts.id AND r.created_at >= ?) LIMIT 2000", [$c, $c, $c, $c, $c]), 'id');
        $n = 0; $nr = 0; $ns = 0;
        db()->beginTransaction();
        try {
            foreach ($ids as $id) {
                $nr += gdpr_delete_responses(array_column(all('SELECT id FROM responses WHERE contact_id = ?', [$id]), 'id'));
                $ns += gdpr_delete_queue(array_column(all('SELECT id FROM queue WHERE contact_id = ?', [$id]), 'id'));
                q('DELETE FROM confirmations WHERE contact_id = ?', [$id]);
                q('UPDATE gdpr_consents SET contact_id = NULL WHERE contact_id = ?', [$id]);
                $n += q('DELETE FROM contacts WHERE id = ?', [$id])->rowCount();
            }
            db()->commit();
        } catch (Throwable $e) { db()->rollBack(); $out[] = 'RGPD: error al borrar contactos inactivos: ' . $e->getMessage(); $n = 0; }
        if ($n) { gdpr_log('retention', "Contactos sin suscripción e inactivos más de $m mes(es): $n contacto(s), $nr respuesta(s), $ns envío(s)", $n); $out[] = "RGPD: $n contacto(s) inactivo(s) borrado(s)"; }
    }
    if ($m = gdpr_months('gdpr_ret_responses')) {
        $n = gdpr_delete_responses(array_column(all('SELECT id FROM responses WHERE created_at < ? LIMIT 20000', [$cut($m)]), 'id'));
        if ($n) { gdpr_log('retention', "Respuestas de más de $m mes(es): $n respuesta(s)", $n); $out[] = "RGPD: $n respuesta(s) borrada(s)"; }
    }
    if ($m = gdpr_months('gdpr_ret_sends')) {
        $n = gdpr_delete_queue(array_column(all("SELECT q.id FROM queue q JOIN sends s ON s.id = q.send_id
            WHERE s.created_at < ? AND q.status NOT IN ('pending', 'sending') LIMIT 50000", [$cut($m)]), 'id'));
        if ($n) { gdpr_log('retention', "Registro de envíos de más de $m mes(es): $n destinatario(s) con sus aperturas y clics", $n); $out[] = "RGPD: $n registro(s) de envío borrado(s)"; }
    }
    // Solicitudes que nadie confirmó: no son solicitudes, solo datos de quien rellenó el formulario
    $n = q("DELETE FROM gdpr_requests WHERE status = 'unverified' AND created_at < ?", [date('Y-m-d H:i:s', time() - GDPR_UNVERIFIED_DAYS * 86400)])->rowCount();
    if ($n) gdpr_log('retention', "Solicitudes sin confirmar de más de " . GDPR_UNVERIFIED_DAYS . " días: $n", $n);
    return $out;
}

/* ---------- Solicitudes ---------- */

function gdpr_due(string $from): string { return date('Y-m-d H:i:s', strtotime('+1 month', strtotime($from))); }
function gdpr_overdue(array $r): bool { return in_array($r['status'], ['new', 'progress'], true) && $r['due_at'] && $r['due_at'] < now(); }
function gdpr_form_url(string $lang = 'es'): string { return base_url() . '/privacidad.php' . ($lang === 'en' ? '?lang=en' : ''); }

/** Correo sencillo con el estilo del de confirmación de suscripción. $button: [texto, url]. */
function gdpr_mail_html(string $lang, string $title, string $text, array $button = []): string
{
    $company = setting('company', 'Bezares');
    $color = brand_color();
    $f = 'font-family:Ubuntu, Helvetica, Arial, sans-serif;';
    $logo = logo_url();
    return '<!doctype html><html lang="' . $lang . '"><head><meta charset="utf-8"><title>' . e($title) . '</title></head><body style="margin:0;padding:20px;background:#eef1f4;">'
        . '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="max-width:560px;margin:0 auto;background:#ffffff;"><tr><td style="padding:28px;">'
        . ($logo ? '<img src="' . e($logo) . '" alt="' . e($company) . '" width="200" style="display:block;width:200px;height:auto;border:0;margin:0 0 20px;">' : '')
        . '<p style="' . $f . 'font-size:15px;line-height:1.5;color:#222;margin:0 0 18px;">' . nl2br(e($text)) . '</p>'
        . ($button ? '<table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr><td bgcolor="' . $color . '" style="background:' . $color . ';border-radius:4px;">'
            . '<a href="' . e($button[1]) . '" style="display:inline-block;padding:12px 26px;' . $f . 'font-size:15px;font-weight:bold;color:#ffffff;text-decoration:none;">' . e($button[0]) . '</a></td></tr></table>' : '')
        . '<p style="' . $f . 'font-size:12px;line-height:1.5;color:#777;margin:20px 0 0;">' . e($company) . '</p></td></tr></table></body></html>';
}
function gdpr_send(string $to, string $subject, string $html, array $attachments = []): void
{
    $smtp = null;
    try { deliver($to, ['subject' => $subject, 'html' => $html, 'text' => html_to_text($html), 'attachments' => $attachments], $smtp); }
    finally { if ($smtp) $smtp->close(); }
}

/** Envía la respuesta de una solicitud; con $json adjunta la exportación de los datos. */
function gdpr_send_answer(array $req, string $answer, bool $json): void
{
    $lang = lang_es_en($req['lang'] ?? 'es');
    $kind = GDPR_KINDS[$req['kind']][$lang === 'en' ? 1 : 0] ?? $req['kind'];
    $subject = ($lang === 'en' ? 'Your data protection request: ' : 'Su solicitud de protección de datos: ') . $kind;
    $files = [];
    $dir = '';
    if ($json) {
        $dir = rtrim(sys_get_temp_dir(), '/\\') . '/bzm-rgpd-' . token(8);
        @mkdir($dir, 0700, true);
        $file = $dir . '/' . ($lang === 'en' ? 'personal-data.json' : 'datos-personales.json');
        if (@file_put_contents($file, json_encode(gdpr_export($req['email']), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === false)
            throw new RuntimeException('No se pudo preparar el archivo de datos para adjuntarlo.');
        $files[] = $file;
    }
    try { gdpr_send($req['email'], $subject, gdpr_mail_html($lang, $subject, $answer), $files); }
    finally { foreach ($files as $f) @unlink($f); if ($dir) @rmdir($dir); }
}

/* ---------- Casilla de consentimiento de las encuestas ---------- */

/** Texto por defecto de la casilla, con el nombre de la empresa. */
function sf_consent_default(string $lang): string
{
    $company = setting('company', 'Bezares');
    return $lang === 'en'
        ? "I agree that $company processes the data in this form to handle my answer, as described in its privacy policy."
        : "Acepto que $company trate los datos de este formulario para atender mi respuesta, según su política de privacidad.";
}
/** Texto de la casilla de una encuesta ('' si la encuesta no la tiene). $scfg: columna config de la encuesta. */
function sf_consent_text(array $scfg, string $lang): string
{
    if (empty($scfg['consent'])) return '';
    return trim((string)($scfg['consent_' . ($lang === 'en' ? 'en' : 'es')] ?? '')) ?: sf_consent_default($lang);
}
