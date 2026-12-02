<?php
declare(strict_types=1);

/* Temas propios (pestaña Temas): se diseñan con opciones (colores, tipografía, cabecera, pie…) y el HTML del correo
   se genera a partir de ellas, con tablas y estilos en línea como los temas de serie. Se guardan en los ajustes
   (custom_themes) como {slug: config}; el slug empieza por «propio-». */

const CUSTOM_PREFIX = 'propio-';

const THEME_FONTS = [
    'helvetica' => ['Helvetica / Arial', 'Helvetica, Arial, sans-serif'],
    'ubuntu'    => ['Ubuntu (la de Bezares)', 'Ubuntu, Helvetica, Arial, sans-serif'],
    'segoe'     => ['Segoe UI (moderna)', "'Segoe UI', Helvetica, Arial, sans-serif"],
    'verdana'   => ['Verdana (muy legible)', 'Verdana, Geneva, sans-serif'],
    'trebuchet' => ['Trebuchet', "'Trebuchet MS', Helvetica, sans-serif"],
    'georgia'   => ['Georgia (con serifa)', 'Georgia, "Times New Roman", serif'],
];
const THEME_HEADERS = ['centrado' => 'Logo centrado', 'izquierda' => 'Logo a la izquierda', 'banda' => 'Banda de color arriba y logo', 'ninguna' => 'Sin cabecera'];

function theme_defaults(): array
{
    return [
        'name' => 'Mi tema', 'width' => 600, 'font' => 'helvetica', 'size' => 15,
        'bg' => '#f2f4f7', 'card' => '#ffffff', 'text' => '#333333', 'heading' => '#111111', 'accent' => '',
        'header' => 'centrado', 'radius' => 8, 'padding' => 30,
        'view_link' => 1, 'social' => 1, 'index' => 0,
        'footer_bg' => '#ffffff', 'footer_color' => '#888888', 'footer_text' => '',
    ];
}

/** Limpia la configuración que llega del formulario (o de los ajustes guardados). */
function theme_clean(array $in): array
{
    $d = theme_defaults();
    $hex = fn($v, $def) => is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', $v) ? strtolower($v) : $def;
    $pick = fn($v, array $ok, $def) => in_array($v, $ok, false) ? $v : $def;
    return [
        'name' => mb_substr(trim(strip_tags((string)($in['name'] ?? ''))), 0, 60) ?: $d['name'],
        'width' => (int)$pick((int)($in['width'] ?? 0), [560, 600, 680], $d['width']),
        'font' => isset(THEME_FONTS[$in['font'] ?? '']) ? $in['font'] : $d['font'],
        'size' => max(13, min(18, (int)($in['size'] ?? $d['size']))),
        'bg' => $hex($in['bg'] ?? '', $d['bg']), 'card' => $hex($in['card'] ?? '', $d['card']),
        'text' => $hex($in['text'] ?? '', $d['text']), 'heading' => $hex($in['heading'] ?? '', $d['heading']),
        // color de acento: vacío = el corporativo. El formulario siempre envía accent_custom (0 o 1); lo guardado, no.
        'accent' => array_key_exists('accent_custom', $in) && empty($in['accent_custom']) ? '' : $hex($in['accent'] ?? '', ''),
        'header' => isset(THEME_HEADERS[$in['header'] ?? '']) ? $in['header'] : $d['header'],
        'radius' => (int)$pick((int)($in['radius'] ?? -1), [0, 8, 16], $d['radius']),
        'padding' => (int)$pick((int)($in['padding'] ?? 0), [20, 30, 40], $d['padding']),
        'view_link' => empty($in['view_link']) ? 0 : 1, 'social' => empty($in['social']) ? 0 : 1, 'index' => empty($in['index']) ? 0 : 1,
        'footer_bg' => $hex($in['footer_bg'] ?? '', $d['footer_bg']), 'footer_color' => $hex($in['footer_color'] ?? '', $d['footer_color']),
        'footer_text' => mb_substr(trim(strip_tags((string)($in['footer_text'] ?? ''))), 0, 300),
    ];
}

function custom_themes(): array
{
    $t = json_decode(setting('custom_themes', '{}'), true);
    return is_array($t) ? $t : [];
}

function custom_theme(string $slug): ?array
{
    $t = custom_themes();
    return isset($t[$slug]) && is_array($t[$slug]) ? theme_clean($t[$slug]) : null;
}

function save_custom_theme(string $slug, array $cfg): string
{
    $all = custom_themes();
    if ($slug === '' || !isset($all[$slug])) {
        $n = 1;
        foreach (array_keys($all) as $k) $n = max($n, (int)substr($k, strlen(CUSTOM_PREFIX)) + 1);
        $slug = CUSTOM_PREFIX . $n;
    }
    $all[$slug] = theme_clean($cfg);
    set_setting('custom_themes', json_encode($all, JSON_UNESCAPED_UNICODE));
    return $slug;
}

function delete_custom_theme(string $slug): int
{
    $all = custom_themes();
    unset($all[$slug]);
    set_setting('custom_themes', json_encode($all, JSON_UNESCAPED_UNICODE));
    // Los correos que lo usaban pasan al tema «Comunicado» (si no, se enviarían igual con ese, pero así se ve en el editor)
    $n = q('UPDATE emails SET theme = ? WHERE theme = ?', ['comunicado', $slug])->rowCount();
    return $n;
}

/** Configuración de la vista previa en directo del diseñador (no se guarda). */
function theme_preview(?array $cfg = null): ?array
{
    static $p = null;
    if ($cfg !== null) $p = theme_clean($cfg);
    return $p;
}

/** HTML de correo de un tema propio, con los mismos marcadores que los temas de serie. */
function custom_theme_html(array $c): string
{
    $c = theme_clean($c);
    $font = THEME_FONTS[$c['font']][1];
    $f = htmlspecialchars($font, ENT_QUOTES);
    $accent = $c['accent'] !== '' ? $c['accent'] : '{{color}}';
    $w = $c['width'];
    $r = $c['radius'];
    $pad = $c['padding'];
    $outerPad = $r ? '24px 12px' : '0';
    $view = $c['view_link'] ? '<tr><td align="right" style="padding:12px ' . $pad . 'px 0;font-family:' . $f . ';font-size:11px;color:' . $c['footer_color'] . ';"><a href="{{ver_url}}" style="color:' . $c['footer_color'] . ';text-decoration:underline;">{{txt_ver}}</a></td></tr>' : '';
    $band = $c['header'] === 'banda' ? '<!--sin_cabecera--><tr><td height="8" style="height:8px;line-height:8px;font-size:8px;background-color:' . $accent . ';' . ($r ? 'border-radius:' . $r . 'px ' . $r . 'px 0 0;' : '') . '">&nbsp;</td></tr><!--/sin_cabecera-->' : '';
    $header = '';
    if ($c['header'] !== 'ninguna') {
        $align = $c['header'] === 'izquierda' ? 'left' : 'center';
        $header = '<tr><td align="' . $align . '" style="padding:6px ' . ($align === 'left' ? $pad : 0) . 'px 0;text-align:' . $align . ';">'
            . ($align === 'left' ? '<div class="th-left">{{cabecera}}</div>' : '{{cabecera}}') . '</td></tr>';
    }
    $index = $c['index'] ? '<tr><td style="padding:0 ' . $pad . 'px;">{{indice}}</td></tr>' : '';
    $social = $c['social'] ? '<tr><td align="center" style="padding:10px ' . $pad . 'px 0;">{{redes}}</td></tr>' : '';
    $extra = $c['footer_text'] !== '' ? '<p style="margin:0 0 8px;">' . nl2br(htmlspecialchars($c['footer_text'], ENT_QUOTES)) . '</p>' : '';
    $cardRadius = $r ? 'border-radius:' . $r . 'px;overflow:hidden;' : '';
    return '<!-- Tema: ' . htmlspecialchars($c['name'], ENT_QUOTES) . ' -->
<!doctype html>
<html lang="es"><head>
<meta charset="utf-8">
<title>{{asunto}}</title>
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<meta name="viewport" content="width=device-width, initial-scale=1">
<style type="text/css">
body{margin:0;padding:0;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%;}
table,td{border-collapse:collapse;mso-table-lspace:0pt;mso-table-rspace:0pt;}
img{border:0;height:auto;line-height:100%;outline:none;text-decoration:none;-ms-interpolation-mode:bicubic;}
.th-body h1,.th-body h2,.th-body h3{color:' . $c['heading'] . ' !important;font-family:' . $f . ';}
.th-left img{margin-left:0 !important;}
@media only screen and (max-width:479px){.col2{display:block !important;width:100% !important;}}
</style>
</head>
<body style="margin:0;padding:0;word-spacing:normal;background-color:' . $c['bg'] . ';">
<div style="display:none;font-size:1px;color:' . $c['bg'] . ';line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;">{{preheader}}</div>
<table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" bgcolor="' . $c['bg'] . '" style="background-color:' . $c['bg'] . ';"><tr><td align="center" style="padding:' . $outerPad . ';">
<!--[if mso | IE]><table role="presentation" border="0" cellpadding="0" cellspacing="0" width="' . $w . '" align="center"><tr><td><![endif]-->
<table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%" bgcolor="' . $c['card'] . '" style="max-width:' . $w . 'px;margin:0 auto;background-color:' . $c['card'] . ';' . $cardRadius . '">
' . $band . $view . $header . $index . '
<tr><td class="th-body" style="padding:18px ' . $pad . 'px 14px;font-family:' . $f . ';font-size:' . $c['size'] . 'px;line-height:1.6;color:' . $c['text'] . ';text-align:left;">
{{contenido}}
</td></tr>
' . $social . '
<tr><td bgcolor="' . $c['footer_bg'] . '" style="padding:16px ' . $pad . 'px 26px;background-color:' . $c['footer_bg'] . ';border-top:1px solid ' . ($c['footer_bg'] === $c['card'] ? '#e5e7eb' : $c['footer_bg']) . ';font-family:' . $f . ';font-size:11px;line-height:1.5;color:' . $c['footer_color'] . ';text-align:center;">
' . $extra . '{{pie}}
</td></tr>
</table>
<!--[if mso | IE]></td></tr></table><![endif]-->
</td></tr></table>
</body></html>';
}

/** Correo de ejemplo para la vista previa de los temas. */
function theme_sample_email(string $slug): array
{
    $body = '<h1>Novedades de ' . e(setting('company', 'Bezares')) . '</h1>'
        . '<p>Hola {{nombre}},</p><p>Así se verán sus correos con este tema: el texto, los titulares, los enlaces y los botones toman los colores y la tipografía elegidos.</p>'
        . '<h2>Un titular de sección</h2><p>Escriba aquí lo que quiera contar. Puede añadir <a href="#">enlaces</a>, imágenes y botones desde el editor del correo.</p>'
        . '<p><a href="#" style="display:inline-block;padding:12px 22px;border-radius:6px;background-color:{{color}};color:#ffffff;font-weight:bold;text-decoration:none;">Ver más</a></p>'
        . '<h2>Otro titular</h2><p>Un saludo,<br>' . e(setting('company', 'Bezares')) . '</p>';
    return ['id' => 0, 'name' => 'Vista previa', 'subject' => 'Vista previa del tema', 'preheader' => 'Así se verán sus correos', 'theme' => $slug,
        'header_image' => '', 'body' => $body, 'lang' => 'es', 'survey_id' => null];
}
