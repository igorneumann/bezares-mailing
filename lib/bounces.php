<?php
declare(strict_types=1);
/*
 * Rebotes: los avisos de «no entregado» (Undeliverable, Mail delivery failed…) llegan horas después del envío, como
 * correos al remitente del sobre (Return-Path). El servidor SMTP ya había aceptado el mensaje, así que en la cola
 * figuraba como enviado. Aquí:
 *   - el remitente del sobre pasa a ser el buzón de rebotes (con VERP opcional: rebotes+q123-firma@dominio);
 *   - cada mensaje lleva su referencia firmada en el Message-ID y en X-Mailing-Ref, que los avisos suelen copiar;
 *   - el cron lee ese buzón por IMAP (solo lectura) y, por cada aviso:
 *       permanente (5.x.x)            → el correo pasa a «Fallido» y el contacto a «Rebotado»;
 *       temporal o bloqueo (4.x, spam) → el correo pasa a «Fallido»; el contacto, solo tras N avisos en 90 días;
 *       retrasado («delayed»)          → no se hace nada (todavía puede entregarse).
 * Los avisos que no se refieren a ningún envío reciente de la aplicación se ignoran, así que el buzón puede ser
 * también el del remitente.
 */

function bounce_hash(int $qid): string { return substr(sign('b' . $qid), 0, 8); }
function bounce_ref(int $qid): string { return $qid . '-' . bounce_hash($qid); }

/** Remitente del sobre (MAIL FROM / Return-Path) para un envío. */
function bounce_envelope(int $qid = 0): string
{
    $addr = setting('bounce_email');
    if (!valid_email($addr)) return setting('from_email');
    if ($qid > 0 && setting('bounce_verp') === '1') {
        [$local, $domain] = explode('@', $addr, 2);
        return "$local+q$qid-" . bounce_hash($qid) . "@$domain";
    }
    return $addr;
}

function bounce_enabled(): bool { return setting('bounce_host') !== '' && setting('bounce_user') !== ''; }

/* ---------- Cliente IMAP mínimo (solo lectura). PHP 8.4 ya no trae la extensión imap. ---------- */

final class ImapReader
{
    private $s = null;
    private int $n = 0;

    public function __construct(private string $host, private int $port, private string $secure, private int $timeout = 20) {}

    public function connect(string $user, string $pass): void
    {
        $host = strtolower(trim($this->host));
        if (!preg_match('/^[a-z0-9.-]+$/', $host)) throw new RuntimeException('El servidor IMAP no es válido.');
        $ctx = stream_context_create(['ssl' => ['peer_name' => $host, 'SNI_enabled' => true]]);
        $this->s = @stream_socket_client(($this->secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $this->port,
            $errno, $errstr, $this->timeout, STREAM_CLIENT_CONNECT, $ctx);
        if (!$this->s) throw new RuntimeException("No se puede conectar con $host:$this->port" . ($errstr ? " ($errstr)" : ''));
        stream_set_timeout($this->s, $this->timeout);
        $g = fgets($this->s);
        if ($g === false || !str_starts_with($g, '* OK')) throw new RuntimeException('El servidor no responde como un servidor IMAP.');
        if ($this->secure === 'tls') {
            $this->cmd('STARTTLS');
            if (!@stream_socket_enable_crypto($this->s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT))
                throw new RuntimeException('No se pudo cifrar la conexión (STARTTLS).');
        }
        try { $this->cmd('LOGIN ' . self::q($user) . ' ' . self::q($pass)); }
        catch (RuntimeException $e) { throw new RuntimeException('IMAP: usuario o contraseña incorrectos (' . preg_replace('/^IMAP: /', '', $e->getMessage()) . ').'); }
    }

    private static function q(string $s): string
    {
        if (preg_match('/[\r\n\0]/', $s)) throw new RuntimeException('Caracteres no válidos.');
        return '"' . addcslashes($s, '"\\') . '"';
    }

    /** Envía un comando y devuelve las líneas no etiquetadas (con los literales {n} dentro). */
    public function cmd(string $c): array
    {
        $tag = 'B' . (++$this->n);
        if (@fwrite($this->s, "$tag $c\r\n") === false) throw new RuntimeException('Se ha cortado la conexión IMAP.');
        $out = [];
        $total = 0;
        while (true) {
            $line = fgets($this->s);
            if ($line === false) throw new RuntimeException('El servidor IMAP no contesta.');
            while (preg_match('/\{(\d+)\}\r\n$/', $line, $m)) {
                $len = (int)$m[1];
                if (($total += $len) > 16777216) throw new RuntimeException('Respuesta IMAP demasiado grande.');
                $lit = '';
                while (strlen($lit) < $len) {
                    $x = fread($this->s, min(65536, $len - strlen($lit)));
                    if ($x === false || $x === '') throw new RuntimeException('El servidor IMAP no contesta.');
                    $lit .= $x;
                }
                $rest = fgets($this->s);
                $line .= $lit . ($rest === false ? '' : $rest);
            }
            if (str_starts_with($line, "$tag ")) {
                if (!str_starts_with($line, "$tag OK")) throw new RuntimeException('IMAP: ' . trim(substr($line, strlen($tag) + 1)));
                return $out;
            }
            $out[] = $line;
        }
    }

    /** Abre la carpeta en solo lectura. Devuelve [UIDVALIDITY, mensajes]. */
    public function examine(string $folder): array
    {
        $v = 0; $n = 0;
        foreach ($this->cmd('EXAMINE ' . self::q($folder)) as $l) {
            if (preg_match('/UIDVALIDITY (\d+)/i', $l, $m)) $v = (int)$m[1];
            if (preg_match('/^\* (\d+) EXISTS/i', $l, $m)) $n = (int)$m[1];
        }
        return [$v, $n];
    }

    /** UIDs posteriores a $after o, si es 0, desde una fecha. */
    public function search(int $after, int $since): array
    {
        $ids = [];
        foreach ($this->cmd($after > 0 ? 'UID SEARCH UID ' . ($after + 1) . ':*' : 'UID SEARCH SINCE ' . date('j-M-Y', $since)) as $x) {
            if (stripos($x, '* SEARCH') !== 0) continue;
            foreach (preg_split('/\s+/', trim(substr($x, 8))) as $u)
                if (ctype_digit($u) && (int)$u > $after) $ids[] = (int)$u; // «N:*» siempre incluye el último
        }
        sort($ids);
        return $ids;
    }

    /** Mensaje completo (hasta $max bytes; el aviso va al principio y el original adjunto, después). */
    public function message(int $uid, int $max = 262144): string
    {
        foreach ($this->cmd('UID FETCH ' . $uid . ' (UID BODY.PEEK[]<0.' . $max . '>)') as $l)
            if (preg_match('/\{(\d+)\}\r\n/', $l, $m, PREG_OFFSET_CAPTURE))
                return substr($l, $m[0][1] + strlen($m[0][0]), (int)$m[1][0]);
        return '';
    }

    public function logout(): void
    {
        if (!$this->s) return;
        try { $this->cmd('LOGOUT'); } catch (Throwable $e) {}
        @fclose($this->s);
        $this->s = null;
    }
}

/* ---------- Lectura de los avisos ---------- */

/** Cabeceras en minúsculas y desplegadas. */
function mime_headers(string $raw): array
{
    $o = [];
    foreach (explode("\n", preg_replace('/\n[ \t]+/', ' ', str_replace("\r\n", "\n", $raw))) as $l)
        if (preg_match('/^([A-Za-z0-9-]+):\s*(.*)$/', $l, $m)) $o[strtolower($m[1])] ??= trim($m[2]);
    return $o;
}
function mime_decode_header(string $v): string
{
    if (!str_contains($v, '=?')) return $v;
    $d = function_exists('iconv_mime_decode') ? @iconv_mime_decode($v, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') : false;
    return $d !== false ? $d : mb_decode_mimeheader($v);
}

/** Partes hoja de un mensaje: [[type, headers, data decodificada], …]. */
function mime_parts(string $raw): array
{
    $raw = str_replace("\r\n", "\n", $raw);
    $p = strpos($raw, "\n\n");
    $out = [];
    mime_leaf(mime_headers($p === false ? $raw : substr($raw, 0, $p)), $p === false ? '' : substr($raw, $p + 2), $out, 0);
    return $out;
}
function mime_leaf(array $h, string $b, array &$out, int $depth): void
{
    if ($depth > 6 || count($out) > 40) return;
    $ctRaw = $h['content-type'] ?? 'text/plain';
    $ct = strtolower(trim(explode(';', $ctRaw)[0]));
    if (str_starts_with($ct, 'multipart/')) {
        if (!preg_match('/boundary="?([^";]+)"?/i', $ctRaw, $m)) return;
        foreach (array_slice(explode('--' . $m[1], $b), 1) as $part) {
            if (str_starts_with($part, '--')) break;
            $part = ltrim($part, "\n");
            $q = strpos($part, "\n\n");
            if ($q !== false) mime_leaf(mime_headers(substr($part, 0, $q)), substr($part, $q + 2), $out, $depth + 1);
        }
        return;
    }
    $enc = strtolower(trim($h['content-transfer-encoding'] ?? ''));
    if ($enc === 'base64') $b = (string)base64_decode(preg_replace('/\s+/', '', $b));
    elseif ($enc === 'quoted-printable') $b = quoted_printable_decode($b);
    if (str_starts_with($ct, 'text/') && preg_match('/charset="?([^";\s]+)"?/i', $ctRaw, $m) && strtoupper($m[1]) !== 'UTF-8'
        && in_array(strtoupper($m[1]), array_map('strtoupper', mb_list_encodings()), true)) $b = mb_convert_encoding($b, 'UTF-8', $m[1]);
    $out[] = [$ct, $h, $b];
}

/** Clasifica un código de estado (RFC 3463) y el diagnóstico: hard, soft o block (el problema es del remitente). */
function bounce_kind(string $code, string $diag): string
{
    if (preg_match('/\b(spam|blocked|block ?list|black ?list|blacklisted|listed (at|in|on)|spamhaus|barracuda|reputation|policy|dmarc|spf|dkim|rejected for policy|banned|abuse)\b/i', $diag)) return 'block';
    if ($code !== '' && $code[0] === '5') {
        if (str_starts_with($code, '5.7.')) return 'block';
        if (in_array($code, ['5.2.2', '5.2.3', '5.3.4'], true)) return 'soft'; // buzón lleno, mensaje demasiado grande
        return 'hard';
    }
    if ($code !== '' && $code[0] === '4') return 'soft';
    if (preg_match('/(mailbox (is )?full|over ?quota|quota exceeded|insufficient storage|buz[oó]n (est[aá] )?lleno)/i', $diag)) return 'soft';
    if (preg_match('/(user unknown|unknown user|no such (user|mailbox|recipient)|does not exist|doesn\'t exist|not exist|mailbox unavailable|mailbox not found|invalid (recipient|mailbox|address)|address rejected|recipient rejected|account (has been )?disabled|no existe|desconocido|unbekannt|inexistant|host not found|domain not found|no mx)/i', $diag)) return 'hard';
    return 'soft'; // en la duda, que un solo aviso no deje al contacto sin correos
}

/**
 * Analiza un mensaje del buzón. Devuelve null si no es un aviso de no entregado, o
 * ['delay' => bool, 'qid' => ?int, 'items' => [['email', 'code', 'diag', 'kind'], …], 'subject' => …].
 */
function bounce_parse(string $raw): ?array
{
    $raw = str_replace("\r\n", "\n", $raw);
    $p = strpos($raw, "\n\n");
    $h = mime_headers($p === false ? $raw : substr($raw, 0, $p));
    $subject = mime_decode_header($h['subject'] ?? '');
    $from = mime_decode_header($h['from'] ?? '');
    $isReport = (bool)preg_match('#multipart/report#i', $h['content-type'] ?? '') && preg_match('/report-type="?(global-)?delivery-status/i', $h['content-type'] ?? '');
    $looks = $isReport
        || preg_match('/(mailer-daemon|postmaster|mail delivery (system|subsystem)|microsoftexchange)/i', $from)
        || preg_match('/(undeliver|undelivered|delivery (status notification|failure|has failed|failed|incomplete)|failure notice|returned mail|mail delivery failed|returned to sender|no se (ha )?pod(ido|ía) entregar|no entregado|non remis|non recapitabile|unzustellbar|não (foi )?entregue|niet bezorgd)/i', $subject);
    if (!$looks) return null;
    // Respuestas automáticas («fuera de la oficina») que no son avisos
    if (!$isReport && preg_match('/auto-replied/i', $h['auto-submitted'] ?? '') && !preg_match('/mailer-daemon|postmaster/i', $from)) return null;

    $parts = mime_parts($raw);
    $items = [];
    $delay = false;
    $text = '';
    foreach ($parts as [$ct, $ph, $data]) {
        if ($ct === 'message/delivery-status' || $ct === 'message/global-delivery-status') {
            foreach (preg_split('/\n\s*\n/', str_replace("\r\n", "\n", trim($data))) as $group) {
                $g = mime_headers($group);
                if (empty($g['final-recipient']) && empty($g['original-recipient'])) continue;
                $rcpt = $g['final-recipient'] ?? $g['original-recipient'];
                $email = norm_email(preg_replace('/^[a-z0-9-]+;\s*/i', '', $rcpt));
                $action = strtolower(trim($g['action'] ?? 'failed'));
                if (in_array($action, ['delayed', 'delivered', 'relayed', 'expanded'], true)) { $delay = $delay || $action === 'delayed'; continue; }
                $code = preg_match('/([245]\.\d{1,3}\.\d{1,3})/', $g['status'] ?? '', $m) ? $m[1] : '';
                if ($code !== '' && $code[0] === '2') continue;
                $diag = trim(preg_replace('/^[a-z0-9-]+;\s*/i', '', $g['diagnostic-code'] ?? ''));
                if (valid_email($email)) $items[] = ['email' => $email, 'code' => $code, 'diag' => mb_substr($diag, 0, 300), 'kind' => bounce_kind($code, $diag)];
            }
        } elseif (str_starts_with($ct, 'text/') && mb_strlen($text) < 20000) {
            $text .= "\n" . ($ct === 'text/html' ? html_entity_decode(strip_tags(preg_replace('#<(br|/p|/div|/tr)\b[^>]*>#i', "\n", $data)), ENT_QUOTES | ENT_HTML5, 'UTF-8') : $data);
        }
    }

    // Referencia del envío: VERP en el destinatario, X-Mailing-Ref o el Message-ID del original (si el aviso lo copia)
    $qid = null;
    $hay = $raw . "\n" . implode("\n", array_column($parts, 2));
    if (preg_match_all('/\+q(\d+)-([0-9a-f]{8})@|X-Mailing-Ref:\s*(\d+)-([0-9a-f]{8})|<m(\d+)\.([0-9a-f]{8})\./i', $hay, $mm, PREG_SET_ORDER)) {
        foreach ($mm as $m) {
            $id = (int)($m[1] ?: ($m[3] ?? '') ?: ($m[5] ?? ''));
            $hs = strtolower($m[2] ?: ($m[4] ?? '') ?: ($m[6] ?? ''));
            if ($id > 0 && hash_equals(bounce_hash($id), $hs)) { $qid = $id; break; }
        }
    }

    if (!$items) {
        // Aviso sin la parte estándar: se busca en el texto el código y las direcciones
        if (preg_match('/\b(delayed|delay|will retry|retrasad|still trying|not yet been delivered)\b/i', $subject . ' ' . mb_substr($text, 0, 1500)) && !preg_match('/(permanent|fatal|failed permanently)/i', $text)) $delay = true;
        $code = preg_match('/\b([45]\.\d{1,3}\.\d{1,3})\b/', $text, $m) ? $m[1] : '';
        $diag = '';
        if (preg_match('/^.*\b([45]\d\d[ -][45]\.\d{1,3}\.\d{1,3}|[45]\.\d{1,3}\.\d{1,3}|5\d\d\s).*$/m', $text, $m)) $diag = trim($m[0]);
        if ($diag === '' && preg_match('/^.*(user unknown|does not exist|no such user|mailbox (unavailable|full)|quota|rejected|not found|no existe).*$/mi', $text, $m)) $diag = trim($m[0]);
        $own = array_filter([setting('from_email'), setting('bounce_email'), setting('reply_to')]);
        $ownDomains = array_map(fn($a) => strtolower(substr(strrchr($a, '@'), 1)), $own);
        preg_match_all('/[A-Za-z0-9._%+\'-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', $text, $am);
        foreach (array_unique(array_map('norm_email', $am[0])) as $email) {
            $dom = substr(strrchr($email, '@'), 1);
            if (in_array($dom, $ownDomains, true) || preg_match('/^(mailer-daemon|postmaster|noreply|no-reply)@/i', $email)) continue;
            $items[] = ['email' => $email, 'code' => $code, 'diag' => mb_substr($diag, 0, 300), 'kind' => bounce_kind($code, $diag . ' ' . mb_substr($text, 0, 3000))];
            if (count($items) >= 5) break;
        }
    }
    if ($delay && !$items) return ['delay' => true, 'qid' => $qid, 'items' => [], 'subject' => $subject];
    return ['delay' => false, 'qid' => $qid, 'items' => $items, 'subject' => $subject];
}

/* ---------- Efecto en la cola y los contactos ---------- */

/** Aplica un aviso ya analizado. Devuelve la lista de cambios (texto) para el registro del cron. */
function bounce_apply(array $b, string $at = ''): array
{
    if ($b['delay'] && !$b['items']) return [];
    $at = $at ?: now();
    $done = [];
    $rows = []; // [queue row, item]
    if ($b['qid']) {
        $qrow = one('SELECT q.id, q.status, q.contact_id, c.email FROM queue q LEFT JOIN contacts c ON c.id = q.contact_id WHERE q.id = ?', [$b['qid']]);
        if ($qrow) {
            $item = null;
            foreach ($b['items'] as $it) if ($it['email'] === norm_email((string)$qrow['email'])) $item = $it;
            $item ??= $b['items'][0] ?? null;
            // Con la referencia firmada vale aunque el aviso no traiga código: se trata como temporal
            $rows[] = [$qrow, $item ?? ['email' => (string)$qrow['email'], 'code' => '', 'diag' => $b['subject'], 'kind' => 'soft']];
        }
    } else {
        // Sin referencia: solo direcciones de contactos con un envío de la aplicación en los últimos 30 días
        foreach ($b['items'] as $it) {
            $qrow = one("SELECT q.id, q.status, q.contact_id, c.email FROM queue q JOIN contacts c ON c.id = q.contact_id
                WHERE c.email = ? AND q.status IN ('sent','failed') AND q.sent_at >= ? AND q.sent_at <= ? ORDER BY q.sent_at DESC, q.id DESC LIMIT 1",
                [$it['email'], date('Y-m-d H:i:s', strtotime($at) - 30 * 86400), date('Y-m-d H:i:s', strtotime($at) + 3600)]);
            if ($qrow) $rows[] = [$qrow, $it];
        }
    }
    $limit = max(1, (int)setting('bounce_soft_limit', '3'));
    foreach ($rows as [$qrow, $it]) {
        $qid = (int)$qrow['id'];
        if (val('SELECT 1 FROM bounces WHERE queue_id = ? LIMIT 1', [$qid])) continue; // el mismo aviso, repetido
        $label = ['hard' => 'Rebote', 'soft' => 'Rebote temporal', 'block' => 'Rechazado por el servidor de destino'][$it['kind']] ?? 'Rebote';
        $why = trim($label . ': ' . trim($it['code'] . ' ' . $it['diag']));
        insert('INSERT INTO bounces (queue_id, contact_id, email, kind, code, diag, at) VALUES (?,?,?,?,?,?,?)',
            [$qid, (int)$qrow['contact_id'], $it['email'], $it['kind'], $it['code'], mb_substr($it['diag'], 0, 480), $at]);
        q("UPDATE queue SET status = 'failed', error = ? WHERE id = ?", [mb_substr($why, 0, 480), $qid]);
        $line = "rebote {$it['kind']} " . ($it['code'] ?: '-') . " cola=$qid";
        $c = one('SELECT id, status FROM contacts WHERE id = ?', [(int)$qrow['contact_id']]);
        if ($c && in_array($c['status'], ['subscribed', 'pending'], true)) {
            // Los rechazos por spam o reputación son problema del remitente: nunca dejan al contacto sin correos
            $soft = $it['kind'] !== 'soft' ? 0 : (int)val("SELECT COUNT(*) FROM bounces WHERE contact_id = ? AND kind = 'soft' AND at >= ?", [$c['id'], date('Y-m-d H:i:s', strtotime($at) - 90 * 86400)]);
            if ($it['kind'] === 'hard' || $soft >= $limit) {
                q("UPDATE contacts SET status = 'bounced' WHERE id = ?", [$c['id']]);
                $line .= ' → contacto marcado como rebotado';
            }
        }
        $done[] = $line;
    }
    return $done;
}

/** Prueba el buzón: se conecta, entra y abre la carpeta, sin leer ni cambiar nada. */
function bounce_probe(string $host, int $port, string $secure, string $user, string $pass, string $folder): string
{
    $imap = new ImapReader($host, $port, $secure);
    try {
        $imap->connect($user, $pass);
        [, $n] = $imap->examine($folder ?: 'INBOX');
    } finally {
        $imap->logout();
    }
    return "Conexión correcta con $host:$port: la carpeta " . ($folder ?: 'INBOX') . " tiene $n mensaje" . ($n === 1 ? '' : 's') . '.';
}

/** Revisa el buzón de rebotes. Devuelve líneas para el registro. */
function bounce_run(bool $force = false, int $max = 150): array
{
    if (!bounce_enabled()) return [];
    if (!$force && strtotime(setting('bounce_last_run', '2000-01-01')) > time() - 240) return [];
    set_setting('bounce_last_run', now());
    $imap = new ImapReader(setting('bounce_host'), (int)setting('bounce_port', '993'), setting('bounce_secure', 'ssl'));
    $out = []; $seen = 0; $hits = 0;
    try {
        $imap->connect(setting('bounce_user'), setting('bounce_pass'));
        [$validity] = $imap->examine(setting('bounce_folder') ?: 'INBOX');
        $last = (int)setting('bounce_last_uid', '0');
        if ((string)$validity !== setting('bounce_uidvalidity')) $last = 0; // buzón nuevo o recreado: se empieza por los últimos 30 días
        $uids = array_slice($imap->search($last, time() - 30 * 86400), 0, $max);
        foreach ($uids as $uid) {
            $raw = $imap->message($uid);
            $seen++;
            try {
                $b = $raw !== '' ? bounce_parse($raw) : null;
                if ($b) {
                    $date = strtotime(mime_headers(substr(str_replace("\r\n", "\n", $raw), 0, 20000))['date'] ?? '') ?: time();
                    $lines = bounce_apply($b, date('Y-m-d H:i:s', min($date, time())));
                    $hits += count($lines);
                    array_push($out, ...$lines);
                }
            } catch (Throwable $e) { $out[] = "rebotes: mensaje $uid no procesado (" . $e->getMessage() . ')'; }
            set_setting('bounce_last_uid', (string)$uid);
        }
        set_setting('bounce_uidvalidity', (string)$validity);
        set_setting('bounce_last_error', '');
        set_setting('bounce_last_ok', now() . " · $seen mensajes leídos, $hits rebotes aplicados");
    } catch (Throwable $e) {
        set_setting('bounce_last_error', now() . ' · ' . $e->getMessage());
        $out[] = 'rebotes: ERROR ' . $e->getMessage();
    } finally {
        $imap->logout();
    }
    if ($seen) $out[] = "rebotes: $seen mensajes leídos, $hits aplicados";
    return $out;
}
