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
        . 'Escribe en ' . ($lang === 'en' ? 'inglés' : 'español') . '.';
    $r = ai_ask($system, $do . ($subject !== '' ? "\n\nAsunto del correo: " . $subject : ''));
    $r = trim(str_replace(['**', '__'], '', $r), " \n\"«»");
    if ($r === '') throw new RuntimeException('La IA no ha devuelto nada. Inténtelo de nuevo.');
    return mb_substr($r, 0, 6000);
}
