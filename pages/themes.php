<?php
declare(strict_types=1);
/* Pestaña Temas: los temas de serie y los propios, con un diseñador para crear y editar los propios. */
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$slug = (string)($_GET['t'] ?? $_POST['t'] ?? '');
$own = custom_themes();
$builtin = array_filter(themes(), fn($k) => !str_starts_with($k, CUSTOM_PREFIX), ARRAY_FILTER_USE_KEY);

/* ---------- Vista previa (HTML tal cual, para el iframe) ---------- */
if ($a === 'preview') {
    if ($slug === '~preview') {
        theme_preview($_GET); // diseñador: las opciones del formulario, sin guardar
    } elseif (!isset($own[$slug]) && !isset($builtin[$slug])) {
        $slug = 'comunicado';
    }
    $r = render_email(theme_sample_email($slug), sample_contact());
    header('Content-Type: text/html; charset=UTF-8');
    header("Content-Security-Policy: sandbox; script-src 'none'; frame-ancestors " . frame_ancestors());
    echo $r['html'];
    return;
}

/* ---------- Guardar, duplicar y borrar ---------- */
if ($a === 'save' && $isPost) {
    if ($slug !== '' && !isset($own[$slug])) $slug = '';
    $new = save_custom_theme($slug, $_POST);
    flash($slug === '' ? 'Tema creado. Ya puede elegirlo en «Ajustes del correo» al editar un correo.' : 'Tema guardado.');
    redirect('index.php?p=themes&a=edit&t=' . rawurlencode($new));
}
if ($a === 'copy' && $isPost && isset($own[$slug])) {
    $c = theme_clean($own[$slug]);
    $c['name'] = mb_substr($c['name'] . ' (copia)', 0, 60);
    $new = save_custom_theme('', $c);
    flash('Tema duplicado.');
    redirect('index.php?p=themes&a=edit&t=' . rawurlencode($new));
}
if ($a === 'delete' && $isPost && isset($own[$slug])) {
    $n = delete_custom_theme($slug);
    flash('Tema borrado.' . ($n ? ' ' . $n . ' correo(s) que lo usaban pasan al tema «Comunicado».' : ''));
    redirect('index.php?p=themes');
}

/* ---------- Diseñador ---------- */
if ($a === 'edit') {
    $c = isset($own[$slug]) ? theme_clean($own[$slug]) : theme_defaults();
    if (!isset($own[$slug])) $slug = '';
    $used = $slug !== '' ? (int)val('SELECT COUNT(*) FROM emails WHERE theme = ?', [$slug]) : 0;
    $color = function (string $k, string $label) use ($c): string {
        return '<label>' . e($label) . '<span class="th-color"><input type="color" name="' . $k . '" value="' . e($c[$k]) . '"><code>' . e($c[$k]) . '</code></span></label>';
    };
    $sel = function (string $k, array $opts) use ($c): string {
        $o = '';
        foreach ($opts as $v => $l) $o .= '<option value="' . e((string)$v) . '"' . ((string)$c[$k] === (string)$v ? ' selected' : '') . '>' . e($l) . '</option>';
        return '<select name="' . $k . '">' . $o . '</select>';
    };
    $check = fn(string $k, string $label) => '<label class="check"><input type="checkbox" name="' . $k . '" value="1"' . ($c[$k] ? ' checked' : '') . '> ' . e($label) . '</label>';
    $fonts = array_map(fn($f) => $f[0], THEME_FONTS);
    layout_start($slug ? 'Editar tema' : 'Nuevo tema', 'themes'); ?>
<div class="head"><h1><?= $slug ? 'Editar tema' : 'Nuevo tema' ?> <small><?= $slug ? ($used ? 'Lo usan ' . $used . ' correo(s)' : 'Ningún correo lo usa todavía') : 'Elija las opciones y vea el resultado a la derecha' ?></small></h1>
  <div class="actions"><a class="btn" href="index.php?p=themes">Volver a los temas</a></div></div>
<div class="split th-split">
  <form method="post" action="index.php?p=themes&a=save" class="card form" data-theme-designer><?= csrf_field() ?><input type="hidden" name="t" value="<?= e($slug) ?>">
    <label>Nombre del tema<input name="name" value="<?= e($c['name']) ?>" maxlength="60" required></label>

    <h3>Colores</h3>
    <div class="row2"><?= $color('bg', 'Fondo exterior') ?><?= $color('card', 'Fondo del correo') ?></div>
    <div class="row2"><?= $color('text', 'Texto') ?><?= $color('heading', 'Titulares') ?></div>
    <div class="row2">
      <label>Color de acento (banda y botones)
        <span class="th-color"><input type="hidden" name="accent_custom" value="0"><input type="color" name="accent" value="<?= e($c['accent'] !== '' ? $c['accent'] : brand_color()) ?>"><code><?= e($c['accent'] !== '' ? $c['accent'] : brand_color()) ?></code></span>
      </label>
      <label class="check end"><input type="checkbox" name="accent_custom" value="1"<?= $c['accent'] !== '' ? ' checked' : '' ?>> Usar este color en vez del corporativo</label>
    </div>

    <h3>Tipografía y formato</h3>
    <div class="row2"><label>Tipografía<?= $sel('font', $fonts) ?></label><label>Tamaño del texto<?= $sel('size', [13 => '13 px', 14 => '14 px', 15 => '15 px (normal)', 16 => '16 px', 17 => '17 px', 18 => '18 px (grande)']) ?></label></div>
    <div class="row2"><label>Ancho<?= $sel('width', [560 => '560 px (estrecho)', 600 => '600 px (normal)', 680 => '680 px (ancho)']) ?></label><label>Márgenes interiores<?= $sel('padding', [20 => 'Pequeños', 30 => 'Normales', 40 => 'Amplios']) ?></label></div>
    <div class="row2"><label>Esquinas<?= $sel('radius', [0 => 'Rectas, a todo el ancho', 8 => 'Redondeadas', 16 => 'Muy redondeadas']) ?></label><label>Cabecera<?= $sel('header', THEME_HEADERS) ?></label></div>

    <h3>Contenido</h3>
    <?= $check('view_link', 'Enlace «Ver en el navegador» arriba') ?>
    <?= $check('index', 'Índice con los titulares del correo') ?>
    <?= $check('social', 'Redes sociales de la empresa (Ajustes) antes del pie') ?>

    <h3>Pie</h3>
    <div class="row2"><?= $color('footer_bg', 'Fondo del pie') ?><?= $color('footer_color', 'Texto del pie') ?></div>
    <label>Texto propio del pie (opcional)<textarea name="footer_text" rows="2" maxlength="300" placeholder="Dirección, teléfono, aviso legal…"><?= e($c['footer_text']) ?></textarea><small class="muted">Debajo va siempre el enlace para darse de baja.</small></label>

    <div class="savebar"><button class="btn primary"><?= $slug ? 'Guardar el tema' : 'Crear el tema' ?></button></div>
  </form>
  <div class="card preview"><iframe data-theme-preview src="index.php?p=themes&a=preview&t=<?= $slug ? e(rawurlencode($slug)) : '~preview' ?>" title="Vista previa del tema"></iframe></div>
</div>
<?php if ($slug): ?>
<div class="card th-danger">
  <form method="post" action="index.php?p=themes&a=copy" class="inline"><?= csrf_field() ?><input type="hidden" name="t" value="<?= e($slug) ?>"><button class="btn">Duplicar</button></form>
  <form method="post" action="index.php?p=themes&a=delete" class="inline" onsubmit="return confirm(<?= e(json_encode('¿Borrar el tema «' . $c['name'] . '»?' . ($used ? ' Los ' . $used . ' correo(s) que lo usan pasarán al tema «Comunicado».' : ''), JSON_UNESCAPED_UNICODE)) ?>)"><?= csrf_field() ?><input type="hidden" name="t" value="<?= e($slug) ?>"><button class="btn danger">Borrar el tema</button></form>
</div>
<?php endif;
    layout_end();
    return;
}

/* ---------- Listado ---------- */
$uses = [];
foreach (all('SELECT theme, COUNT(*) n FROM emails GROUP BY theme') as $r) $uses[$r['theme']] = (int)$r['n'];
layout_start('Temas', 'themes'); ?>
<div class="head"><h1>Temas <small>El diseño de sus correos: colores, tipografía, cabecera y pie</small></h1>
  <div class="actions"><a class="btn primary" href="index.php?p=themes&a=edit">Nuevo tema</a></div></div>

<h2>Temas propios</h2>
<?php if (!$own): ?>
<div class="card empty-state"><p>Todavía no hay temas propios. Con el diseñador se eligen los colores, la tipografía, la cabecera y el pie, y se ve el resultado al momento.</p><p><a class="btn primary" href="index.php?p=themes&a=edit">Crear el primer tema</a></p></div>
<?php else: ?>
<div class="th-grid">
  <?php foreach ($own as $k => $t): $t = theme_clean($t); ?>
  <div class="card th-card">
    <div class="th-thumb"><iframe src="index.php?p=themes&a=preview&t=<?= e(rawurlencode($k)) ?>" title="<?= e($t['name']) ?>" loading="lazy" tabindex="-1"></iframe></div>
    <div class="th-meta"><b><?= e($t['name']) ?></b><small class="muted"><?= !empty($uses[$k]) ? 'Lo usan ' . $uses[$k] . ' correo(s)' : 'Sin usar' ?></small></div>
    <div class="th-acts"><a class="btn small primary" href="index.php?p=themes&a=edit&t=<?= e(rawurlencode($k)) ?>">Editar</a>
      <form method="post" action="index.php?p=themes&a=copy" class="inline"><?= csrf_field() ?><input type="hidden" name="t" value="<?= e($k) ?>"><button class="btn small">Duplicar</button></form></div>
  </div>
  <?php endforeach ?>
</div>
<?php endif ?>

<h2>Temas de serie</h2>
<p class="muted">Vienen con el programa y no se pueden cambiar. Usan el logo y el color corporativo de Ajustes.</p>
<div class="th-grid">
  <?php foreach ($builtin as $k => $name): ?>
  <div class="card th-card">
    <div class="th-thumb"><iframe src="index.php?p=themes&a=preview&t=<?= e(rawurlencode($k)) ?>" title="<?= e($name) ?>" loading="lazy" tabindex="-1"></iframe></div>
    <div class="th-meta"><b><?= e($name) ?></b><small class="muted"><?= !empty($uses[$k]) ? 'Lo usan ' . $uses[$k] . ' correo(s)' : 'Sin usar' ?></small></div>
  </div>
  <?php endforeach ?>
</div>
<?php layout_end();
