<?php
declare(strict_types=1);
/* «Escribir con IA» en el editor de correos: llamadas a OpenAI con la clave de Ajustes → Inteligencia artificial.
   Solo se envía a OpenAI la idea, lo ya escrito y el asunto; nunca datos de los contactos. */

const AI_DEFAULT_MODEL = 'gpt-5.6-luna';
const AI_ACTIONS = ['write', 'improve', 'shorter', 'formal'];

function ai_enabled(): bool { return setting('openai_key') !== ''; }
function ai_model(): string { return setting('openai_model') ?: AI_DEFAULT_MODEL; }

/** Pregunta simple a OpenAI. Devuelve el texto; si falla, lanza RuntimeException con el motivo (sin la clave). */
function ai_ask(string $system, string $user, int $timeout = 45): string
{
    if (!ai_enabled()) throw new RuntimeException('Falta la clave de OpenAI (Ajustes → Inteligencia artificial).');
    if (!function_exists('curl_init')) throw new RuntimeException('El servidor necesita la extensión cURL de PHP para usar la IA.');
    $body = ['model' => ai_model(), 'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]]];
    $ch = curl_init('https://api.openai.com/v1/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . setting('openai_key')],
        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
    ]);
    $r = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    $d = is_string($r) ? json_decode($r, true) : null;
    if ($code !== 200 || !isset($d['choices'][0]['message']['content'])) {
        $why = (string)($d['error']['message'] ?? ($err ?: 'OpenAI no responde (HTTP ' . $code . ')'));
        throw new RuntimeException('OpenAI: ' . preg_replace('/sk-[\w\-*]+/', '…', $why));
    }
    return trim((string)$d['choices'][0]['message']['content']);
}

/**
 * Texto propuesto para el correo. $action: write (a partir de la idea), improve, shorter o formal (sobre lo escrito).
 * Devuelve solo el cuerpo, en párrafos separados por una línea en blanco; quien escribe lo revisa antes de enviar.
 */
function ai_write_email(string $action, string $idea, string $draft, string $subject, string $lang): string
{
    $action = in_array($action, AI_ACTIONS, true) ? $action : 'write';
    $idea = mb_substr(trim($idea), 0, 1500);
    $draft = mb_substr(trim($draft), 0, 6000);
    if ($action === 'write' && $idea === '' && $draft === '') throw new RuntimeException('Escriba en una frase de qué trata el correo.');
    if ($action !== 'write' && $draft === '') throw new RuntimeException('Primero elija un párrafo del correo para mejorarlo.');
    $do = [
        'write'   => $idea !== '' ? 'Escribe el texto del correo a partir de esta idea: ' . $idea . ($draft !== '' ? "\n\nTen en cuenta lo que ya está escrito:\n" . $draft : '') : "Termina y mejora este borrador:\n" . $draft,
        'improve' => "Mejora este texto: más claro, natural y sin faltas, con el mismo sentido y longitud parecida. Texto:\n" . $draft,
        'shorter' => "Haz este texto más corto y directo, sin perder nada importante. Texto:\n" . $draft,
        'formal'  => "Haz este texto más formal y profesional, con el mismo contenido. Texto:\n" . $draft,
    ][$action];
    $subject = mb_substr(trim(preg_replace('/\s+/u', ' ', $subject)), 0, 200);
    $system = 'Escribes textos para campañas y boletines de correo a clientes en nombre de ' . setting('company', 'Bezares') . '. '
        . 'Párrafos cortos separados por una línea en blanco; puedes usar {{nombre}} para el nombre del cliente. '
        . 'Trata al cliente de usted. Devuelve solo el texto del correo: sin asunto ni firma, sin comillas, sin marcas de formato ni emojis. '
        . 'No inventes datos (precios, fechas, plazos ni compromisos) que no estén en la petición. '
        . 'Escribe en ' . (AI_LANGS[$lang] ?? 'español') . '.';
    $r = ai_ask($system, $do . ($subject !== '' ? "\n\nAsunto del correo: " . $subject : ''));
    $r = trim(str_replace(['**', '__'], '', $r), " \n\"«»");
    if ($r === '') throw new RuntimeException('La IA no ha devuelto nada. Inténtelo de nuevo.');
    return mb_substr($r, 0, 6000);
}

const AI_LANGS = ['es' => 'español', 'en' => 'inglés', 'fr' => 'francés'];

/**
 * «Traducir con IA»: devuelve el correo traducido a $to (asunto, texto de vista previa y cuerpo).
 * Solo se envían a OpenAI los textos visibles (y los alt/title de las imágenes); las etiquetas HTML, estilos,
 * enlaces y marcadores {{...}} se quedan tal cual, byte a byte, para no romper el diseño.
 */
function ai_translate_email(array $email, string $to): array
{
    if (!isset(AI_LANGS[$to])) throw new RuntimeException('Idioma no válido.');
    $seg = [];   // textos a traducir (ya sin entidades)
    $add = function (string $s) use (&$seg): ?int {
        $plain = trim(html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        // Nada que traducir: vacío, solo marcadores, cifras, signos o direcciones
        if ($plain === '' || !preg_match('/\p{L}/u', preg_replace('/\{\{[^}]*\}\}|https?:\/\/\S+|\S+@\S+/u', '', $plain))) return null;
        $seg[] = $plain;
        return count($seg) - 1;
    };
    $subj = $add((string)$email['subject']);
    $pre = $add((string)$email['preheader']);
    // Trozos del cuerpo: comentarios, etiquetas y texto entre ellas
    $parts = preg_split('/(<!--.*?-->|<[^>]*>)/su', (string)$email['body'], -1, PREG_SPLIT_DELIM_CAPTURE);
    $map = []; $skip = false;
    foreach ($parts as $i => $p) {
        if ($p === '') continue;
        if ($p[0] === '<') {
            if (preg_match('/^<(style|script)\b/i', $p)) $skip = true;
            elseif (preg_match('/^<\/(style|script)\b/i', $p)) $skip = false;
            elseif (!str_starts_with($p, '<!--') && preg_match_all('/\s(alt|title)\s*=\s*"([^"]*)"/i', $p, $mm, PREG_OFFSET_CAPTURE)) {
                foreach ($mm[2] as $m) if (($k = $add($m[0])) !== null) $map[] = ['attr', $i, $m[1], strlen($m[0]), $k];
            }
            continue;
        }
        if (!$skip && ($k = $add($p)) !== null) $map[] = ['text', $i, 0, 0, $k];
    }
    // Traducción por lotes (para correos largos), como lista JSON con el mismo número de elementos
    $out = [];
    $system = 'Eres traductor profesional de correos comerciales de ' . setting('company', 'Bezares') . '. '
        . 'Recibes un objeto JSON {"t": [...]} con los textos de un correo en orden; algunos son trozos de la misma frase separados por negritas o enlaces. '
        . 'Tradúcelos al ' . AI_LANGS[$to] . ' y devuelve solo un objeto JSON {"t": [...]} con exactamente el mismo número de elementos y en el mismo orden. '
        . 'Conserva sin traducir los marcadores {{...}}, las direcciones web y de correo, los nombres de marcas y productos, y los espacios o signos del principio y final de cada trozo. '
        . 'Trata al cliente de usted si el idioma lo distingue. Sin comentarios ni marcas de formato.';
    $batch = []; $len = 0;
    $flush = function () use (&$batch, &$len, &$out, $system) {
        if (!$batch) return;
        $r = ai_ask($system, json_encode(['t' => $batch], JSON_UNESCAPED_UNICODE), 120);
        $r = preg_replace('/^```(?:json)?\s*|\s*```$/', '', trim($r));
        $d = json_decode($r, true);
        $t = $d['t'] ?? (array_is_list((array)$d) ? $d : null);
        if (!is_array($t) || count($t) !== count($batch)) throw new RuntimeException('La IA no ha devuelto la traducción completa. Inténtelo de nuevo.');
        foreach ($t as $x) $out[] = is_string($x) ? $x : (string)json_encode($x);
        $batch = []; $len = 0;
    };
    foreach ($seg as $s) {
        if ($len + mb_strlen($s) > 6000) $flush();
        $batch[] = $s; $len += mb_strlen($s);
    }
    $flush();
    // Recolocar: cada texto conserva los espacios que tenía alrededor; los atributos, de atrás adelante para no mover posiciones
    foreach (array_reverse($map) as [$kind, $i, $pos, $l, $k]) {
        $tr = trim($out[$k]);
        if ($kind === 'attr') $parts[$i] = substr_replace($parts[$i], htmlspecialchars($tr, ENT_QUOTES, 'UTF-8'), $pos, $l);
        else {
            preg_match('/^(\s*)(.*?)(\s*)$/su', $parts[$i], $ws);
            $parts[$i] = $ws[1] . htmlspecialchars($tr, ENT_NOQUOTES, 'UTF-8') . $ws[3];
        }
    }
    return [
        'subject' => $subj === null ? (string)$email['subject'] : mb_substr(trim($out[$subj]), 0, 250),
        'preheader' => $pre === null ? (string)$email['preheader'] : mb_substr(trim($out[$pre]), 0, 250),
        'body' => implode('', $parts),
    ];
}
