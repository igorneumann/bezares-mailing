(function () {
  'use strict';
  const $ = (s, r) => (r || document).querySelector(s);
  const $$ = (s, r) => Array.from((r || document).querySelectorAll(s));
  // Ampliación de las pantallas grandes (zoom del CSS): las medidas del ratón y de getBoundingClientRect vienen ya
  // ampliadas y lo que se escribe en style.left/top se amplía otra vez, así que se divide por este factor.
  const zf = () => parseFloat(getComputedStyle(document.documentElement).zoom) || 1;
  const esc = s => String(s).replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));

  /* Diálogos y "seleccionar todo" */
  $$('[data-open]').forEach(b => b.addEventListener('click', () => $('#' + b.dataset.open).showModal()));
  $$('[data-close]').forEach(b => b.addEventListener('click', () => b.closest('dialog').close()));
  // «Traducir con IA» en el listado de correos: el icono abre la lista de idiomas y cada idioma envía el formulario.
  // Tarda unos segundos: que se vea y no se pulse dos veces
  const trClose = except => $$('form[data-translate]').forEach(f => {
    if (f === except) return;
    const m = $('.ml-trmenu', f);
    if (m && !m.hidden) { m.hidden = true; $('[data-tr-open]', f).setAttribute('aria-expanded', 'false'); }
  });
  $$('form[data-translate]').forEach(f => {
    const open = $('[data-tr-open]', f), menu = $('.ml-trmenu', f);
    if (!open || !menu) return;
    open.addEventListener('click', e => {
      e.stopPropagation();
      trClose(f);
      menu.hidden = !menu.hidden;
      open.setAttribute('aria-expanded', menu.hidden ? 'false' : 'true');
      if (!menu.hidden) {
        // Fijo respecto al botón (la tabla tiene overflow y lo recortaría), sin salirse de la ventana
        const z = zf(), b = open.getBoundingClientRect(), m = menu.getBoundingClientRect();
        const vw = window.innerWidth, vh = window.innerHeight;
        let left = b.right - m.width, top = b.bottom + 4;
        if (left < 8) left = Math.min(b.left, vw - m.width - 8);
        if (top + m.height > vh - 8) top = Math.max(8, b.top - m.height - 4);
        menu.style.left = (left / z) + 'px'; menu.style.top = (top / z) + 'px';
        $('button', menu).focus({ preventScroll: true });
      }
    });
    menu.addEventListener('keydown', e => { if (e.key === 'Escape') { trClose(); open.focus(); } });
    f.addEventListener('submit', () => {
      setTimeout(() => {
        $$('button', f).forEach(b => { b.disabled = true; });
        menu.hidden = true;
        open.innerHTML = '<span>Traduciendo…</span>';
        document.body.style.cursor = 'progress';
      }, 0);
    });
  });
  document.addEventListener('click', e => { if (!e.target.closest('.ml-trmenu')) trClose(); });
  window.addEventListener('scroll', () => trClose(), true); // va fijo en la pantalla: al desplazar se cierra
  window.addEventListener('resize', () => trClose());
  $$('[data-checkall]').forEach(c => c.addEventListener('change', () =>
    $$('tbody input[type=checkbox]', c.closest('table')).forEach(x => { x.checked = c.checked; })));

  /* Casillas "Mostrar contraseña" */
  $$('[data-showpass]').forEach(c => c.addEventListener('change', () =>
    $$(c.dataset.showpass).forEach(i => { i.type = c.checked ? 'text' : 'password'; })));

  /* Botones «Probar conexión» de Ajustes: envían el formulario tal cual está y enseñan el resultado al lado */
  $$('[data-probe]').forEach(b => b.addEventListener('click', async () => {
    const out = b.nextElementSibling, label = b.textContent;
    b.disabled = true; b.textContent = 'Probando…';
    try {
      const r = await fetch(b.dataset.probe, { method: 'POST', body: new FormData(b.form), credentials: 'same-origin' });
      const j = await r.json();
      out.textContent = (j.ok ? '✓ ' : '✗ ') + j.msg;
      out.className = j.ok ? 'oktxt' : 'badtxt';
    } catch (e) {
      out.textContent = '✗ No se pudo hacer la prueba (recargue la página).'; out.className = 'badtxt';
    }
    b.disabled = false; b.textContent = label;
  }));

  $$('[data-copy]').forEach(b => b.addEventListener('click', async () => {
    try { await navigator.clipboard.writeText(b.dataset.copy); } catch (e) { prompt('Copie la dirección:', b.dataset.copy); return; }
    const t = b.textContent; b.textContent = 'Copiada ✓'; setTimeout(() => { b.textContent = t; }, 1500);
  }));

  /* Filas que llevan a otra página al pulsarlas (pestaña Etiquetas) */
  $$('tr[data-href]').forEach(tr => tr.addEventListener('click', e => { if (!e.target.closest('a,button,input,form')) location.href = tr.dataset.href; }));
  /* Importar a una etiqueta concreta (pestaña Etiquetas) */
  const ti = $('#dlg-tagimport');
  if (ti) $$('[data-import-tag]').forEach(b => b.addEventListener('click', () => {
    const tag = b.dataset.importTag, input = $('[name=preset_tag]', ti);
    input.value = tag;
    $('[data-import-title]', ti).textContent = tag ? 'Importar contactos a «' + tag + '»' : 'Importar contactos a una etiqueta nueva';
    ti.showModal();
    (tag ? $('[name=file]', ti) : input).focus();
  }));

  /* ---------- Acciones masivas en el listado de contactos ---------- */
  const bulk = $('#bulkform');
  if (bulk) {
    const bar = $('[data-bulkbar]', bulk), all = $('[data-allfiltered]', bulk);
    const boxes = () => $$('input[name="ids[]"]', bulk); // filas de la lista o fichas de la cuadrícula
    const update = () => {
      const n = all && all.checked ? +all.closest('label').textContent.match(/\d+/)[0] : boxes().filter(b => b.checked).length;
      $('[data-selcount]', bar).textContent = n;
      bar.classList.toggle('active', n > 0);
    };
    bulk.addEventListener('change', update);
    if (all) all.addEventListener('change', () => { boxes().forEach(b => { b.checked = all.checked; b.disabled = all.checked; }); update(); });
    $$('[data-bulk]', bar).forEach(btn => btn.addEventListener('click', e => {
      const n = +$('[data-selcount]', bar).textContent;
      const tags = $('[name=bulk_tags]', bar).value.trim();
      if (!n) { e.preventDefault(); alert('Marque primero los contactos en la lista.'); return; }
      if (btn.dataset.bulk !== 'delete' && !tags) { e.preventDefault(); $('[name=bulk_tags]', bar).focus(); return; }
      const msg = btn.dataset.bulk === 'delete' ? '¿Eliminar ' + n + ' contacto(s)? No se puede deshacer.'
        : (btn.dataset.bulk === 'add' ? '¿Añadir «' + tags + '» a ' : '¿Quitar «' + tags + '» de ') + n + ' contacto(s)?';
      if (!confirm(msg)) e.preventDefault();
    }));
    update();
  }

  /* ---------- Editor de correos ----------
     Se hace clic en un elemento (imagen, botón, enlace o texto) y sus opciones aparecen en el panel lateral. */
  const ed = $('.editor');
  if (ed) {
    const canvas = $('.canvas', ed), source = $('.source', ed), file = $('input[type=file]', ed);
    const wrap = $('.canvaswrap', ed), mark = $('.selmark', ed), panel = $('#props');
    const brand = ed.dataset.brand || '#00567d';
    const font = 'Ubuntu, Helvetica, Arial, sans-serif';
    canvas.innerHTML = source.value;
    let html = false, sel = null, kind = '', lastRange = null;

    /* Deshacer / rehacer por instantáneas */
    const hist = [canvas.innerHTML]; let hpos = 0, htimer = null;
    const snapshot = () => {
      if (hist[hpos] === canvas.innerHTML) return;
      hist.splice(hpos + 1); hist.push(canvas.innerHTML);
      if (hist.length > 60) hist.shift();
      hpos = hist.length - 1;
    };
    const sync = () => {
      if (!html) source.value = canvas.innerHTML;
      place(); clearTimeout(htimer); htimer = setTimeout(snapshot, 400);
    };
    const commit = () => { clearTimeout(htimer); snapshot(); };
    const travel = d => {
      clearTimeout(htimer); snapshot();
      const n = hpos + d;
      if (n < 0 || n >= hist.length) return;
      hpos = n; canvas.innerHTML = hist[hpos]; source.value = hist[hpos]; select(null);
    };

    /* Utilidades */
    const el = (tag, props, kids) => {
      const n = Object.assign(document.createElement(tag), props || {});
      (kids || []).forEach(k => n.append(k));
      return n;
    };
    const field = (label, input, hint) => el('label', { className: 'pf' }, [label, input].concat(hint ? [el('small', { textContent: hint })] : []));
    const choice = (options, current, onPick) => {
      const box = el('div', { className: 'choice' });
      options.forEach(([val, text]) => {
        const b = el('button', { type: 'button', textContent: text, className: val === current ? 'on' : '' });
        b.addEventListener('click', () => { $$('button', box).forEach(x => x.classList.remove('on')); b.classList.add('on'); onPick(val); sync(); });
        box.append(b);
      });
      return box;
    };
    const topOf = n => { while (n && n.parentNode !== canvas) n = n.parentNode; return n; };
    const isButton = a => a.parentElement && a.parentElement.tagName === 'TD' && a.parentElement.hasAttribute('bgcolor');
    const toHex = c => {
      const m = /rgba?\((\d+),\s*(\d+),\s*(\d+)/.exec(c || '');
      return m ? '#' + [1, 2, 3].map(i => (+m[i]).toString(16).padStart(2, '0')).join('') : (/^#[0-9a-f]{6}$/i.test(c || '') ? c : '#000000');
    };
    const place = () => {
      if (!sel || !canvas.contains(sel) || html) { mark.hidden = true; return; }
      const r = sel.getBoundingClientRect(), w = wrap.getBoundingClientRect(), z = zf();
      Object.assign(mark.style, { left: (r.left - w.left) / z - 3 + 'px', top: (r.top - w.top) / z - 3 + 'px', width: r.width / z + 6 + 'px', height: r.height / z + 6 + 'px' });
      mark.dataset.label = { image: 'Imagen', button: 'Botón', link: 'Enlace', text: 'Texto' }[kind] || '';
      mark.hidden = false;
    };
    window.addEventListener('resize', place);
    canvas.addEventListener('load', place, true);

    /* Biblioteca de imágenes */
    const picker = $('#picker'), grid = $('.pickgrid', picker);
    let onPick = null, pickKind = 'image';
    const tile = m => m.kind === 'image'
      ? '<img src="' + esc(m.url) + '" alt="" loading="lazy"><span>' + esc(m.name) + '</span>'
      : '<i class="docicon ' + esc(m.ext) + '">' + esc(m.ext.toUpperCase()) + '</i><span>' + esc(m.name) + '</span>';
    const loadGrid = async () => {
      grid.innerHTML = '<p class="muted">Cargando…</p>';
      const list = await (await fetch('index.php?p=media&a=json' + (pickKind === 'file' ? '' : '&kind=' + pickKind))).json();
      grid.innerHTML = list.length ? '' : pickKind === 'header'
        ? '<p class="empty">No hay imágenes marcadas como cabecera. Suba una aquí (quedará marcada) o, en la Biblioteca, pulse «Usar como cabecera» en las que quiera ofrecer.</p>'
        : '<p class="empty">La biblioteca está vacía. Suba el primer archivo.</p>';
      list.forEach(m => {
        const b = el('button', { type: 'button', className: 'pick', title: m.name });
        b.innerHTML = tile(m);
        b.addEventListener('click', () => { picker.close(); if (onPick) onPick(m.url, m); });
        grid.appendChild(b);
      });
    };
    const openPicker = (cb, kind) => {
      onPick = cb; pickKind = kind || 'image';
      $('[data-pick-title]', picker).textContent = pickKind === 'file' ? 'Elija el archivo que quiere adjuntar' : pickKind === 'header' ? 'Imágenes de cabecera' : 'Biblioteca de imágenes';
      file.accept = pickKind === 'file' ? file.dataset.acceptFile : 'image/*';
      picker.showModal(); loadGrid();
    };
    // La «Imagen de cabecera» solo ofrece las imágenes marcadas como cabecera en la Biblioteca
    $$('[data-pick]').forEach(b => b.addEventListener('click', () => openPicker(url => { $('#' + b.dataset.pick).value = url; }, b.dataset.pick === 'header_image' ? 'header' : 'image')));
    $('[data-pick-upload]', picker).addEventListener('click', () => file.click());
    file.addEventListener('change', async () => {
      if (!file.files[0]) return;
      const fd = new FormData();
      fd.append('image', file.files[0]); fd.append('_csrf', window.CSRF); fd.append('kind', pickKind);
      try {
        const j = await (await fetch('index.php?p=emails&a=upload', { method: 'POST', body: fd })).json();
        if (j.error) throw new Error(j.error);
        await loadGrid();
      } catch (e) { alert(e.message || 'No se pudo subir el archivo'); }
      file.value = '';
    });

    /* Archivos adjuntos del correo */
    const att = $('#attach'), attList = $('.attlist', att);
    const fmtSize = n => n >= 1048576 ? (n / 1048576).toFixed(1).replace('.', ',') + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB';
    const attCheck = () => {
      const total = $$('[data-size]', attList).reduce((t, x) => t + (+x.dataset.size || 0), 0);
      $('.attwarn', att).hidden = total <= 5 * 1048576;
    };
    attList.addEventListener('click', e => { if (e.target.matches('[data-unattach]')) { e.target.closest('li').remove(); attCheck(); } });
    $('[data-attach]', att).addEventListener('click', () => openPicker((url, m) => {
      if ($$('input', attList).some(i => i.value === m.name)) return;
      const li = el('li');
      li.innerHTML = '<input type="hidden" name="attachments[]" value="' + esc(m.name) + '"><span class="docicon mini ' + esc(m.ext) + '">' + esc(m.ext.toUpperCase()) +
        '</span> <a href="' + esc(m.url) + '" target="_blank">' + esc(m.name) + '</a> <span class="muted" data-size="' + m.size + '">' + fmtSize(m.size) +
        '</span> <button type="button" class="btn small danger" data-unattach title="Quitar adjunto">×</button>';
      attList.append(li); attCheck();
    }, 'file'));
    attCheck();

    /* ---- Panel de opciones ---- */
    const blockTools = () => {
      const top = topOf(sel);
      const mk = (text, fn, cls) => { const b = el('button', { type: 'button', className: 'btn small ' + (cls || ''), textContent: text }); b.addEventListener('click', fn); return b; };
      return el('div', { className: 'ptools' }, [
        el('span', { className: 'muted', textContent: 'Bloque:' }),
        mk('↑ Subir', () => { if (top.previousElementSibling) { canvas.insertBefore(top, top.previousElementSibling); sync(); } }),
        mk('↓ Bajar', () => { if (top.nextElementSibling) { canvas.insertBefore(top.nextElementSibling, top); sync(); } }),
        mk('Duplicar', () => { top.after(top.cloneNode(true)); sync(); }),
        mk('Eliminar', () => { top.remove(); select(null); sync(); }, 'danger')
      ]);
    };
    const linkOf = n => (n.parentElement && n.parentElement.tagName === 'A' ? n.parentElement : null);
    const panels = {
      // Vídeo de YouTube: el servidor descarga la miniatura, le dibuja el botón de reproducir y devuelve el bloque
      video: () => {
        const box = sel, a = $('a', box), img = $('img', box), out = [];
        const isPh = !img || /placehold\.co/.test(img.src);
        if (img && !isPh) out.push(el('div', { className: 'pimg' }, [el('img', { src: img.src, className: 'pthumb', alt: '' })]));
        const url = el('input', { value: a && !isPh ? a.getAttribute('href') || '' : '', placeholder: 'https://www.youtube.com/watch?v=…' });
        const load = el('button', { type: 'button', className: 'btn primary', textContent: isPh ? 'Poner el vídeo' : 'Cambiar el vídeo' });
        const msg = el('p', { className: 'muted' });
        msg.hidden = true;
        const run = async () => {
          const v = url.value.trim();
          if (!v) { url.focus(); return; }
          load.disabled = true; msg.hidden = false; msg.textContent = 'Descargando la miniatura del vídeo…';
          try {
            const fd = new FormData();
            fd.append('_csrf', window.CSRF); fd.append('url', v);
            const d = await (await fetch('index.php?p=emails&a=video', { method: 'POST', body: fd })).json();
            if (!d.ok) { msg.textContent = d.error || 'No se ha podido cargar el vídeo.'; return; }
            commit();
            const t = document.createElement('template');
            t.innerHTML = d.html;
            const node = t.content.firstElementChild;
            box.replaceWith(node);
            sync(); select(node, 'video');
          } catch (e) {
            msg.textContent = 'No se ha podido cargar el vídeo. Inténtelo de nuevo.';
          } finally { load.disabled = false; }
        };
        load.addEventListener('click', run);
        url.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); run(); } });
        out.push(field('Dirección del vídeo de YouTube', url, 'Se pone la miniatura del vídeo con el botón de reproducir; al hacer clic se abre el vídeo en YouTube.'), load, msg);
        if (img && !isPh) {
          const alt = el('input', { value: (img.getAttribute('alt') || '').replace(/^▶\s*/, ''), placeholder: 'Título del vídeo' });
          alt.addEventListener('input', () => { img.setAttribute('alt', '▶ ' + (alt.value.trim() || 'Vídeo')); sync(); });
          out.push(field('Texto alternativo', alt, 'Se muestra si la imagen no carga y lo leen los lectores de pantalla.'));
        }
        return ['Vídeo de YouTube', out];
      },
      image: () => {
        const img = sel, out = [];
        const thumb = el('img', { src: img.src, className: 'pthumb', alt: '' });
        const change = el('button', { type: 'button', className: 'btn primary', textContent: 'Cambiar imagen…' });
        change.addEventListener('click', () => openPicker(url => { img.src = url; thumb.src = url; sync(); }));
        out.push(el('div', { className: 'pimg' }, [thumb, change]));
        const alt = el('input', { value: img.getAttribute('alt') || '', placeholder: 'Descripción breve de la imagen' });
        alt.addEventListener('input', () => { img.setAttribute('alt', alt.value); sync(); });
        out.push(field('Texto alternativo', alt, 'Se muestra si la imagen no carga y lo leen los lectores de pantalla.'));
        const a0 = linkOf(img);
        const href = el('input', { value: a0 ? a0.getAttribute('href') || '' : '', placeholder: 'https://… (vacío = sin enlace)' });
        href.addEventListener('input', () => {
          let a = linkOf(img);
          const v = href.value.trim();
          if (v) {
            if (!a) { a = el('a', { target: '_blank' }); a.style.textDecoration = 'none'; img.replaceWith(a); a.append(img); }
            a.setAttribute('href', v);
          } else if (a) a.replaceWith(img);
          sync();
        });
        out.push(field('Enlace al hacer clic en la imagen', href));
        const cur = img.style.width && img.style.width.endsWith('%') ? img.style.width : 'auto';
        out.push(field('Ancho', choice([['100%', 'Completo'], ['75%', '75%'], ['50%', '50%'], ['25%', '25%'], ['auto', 'Original']], cur, v => {
          img.removeAttribute('width'); img.removeAttribute('height');
          img.style.height = 'auto'; img.style.maxWidth = '100%';
          img.style.width = v === 'auto' ? '' : v;
        })));
        const m = img.style.marginLeft === 'auto' ? (img.style.marginRight === 'auto' ? 'center' : 'right') : 'left';
        out.push(field('Alineación', choice([['left', 'Izquierda'], ['center', 'Centro'], ['right', 'Derecha']], m, v => {
          img.style.display = 'block';
          img.style.marginLeft = v === 'left' ? '0' : 'auto';
          img.style.marginRight = v === 'right' ? '0' : 'auto';
        })));
        const del = el('button', { type: 'button', className: 'btn small danger', textContent: 'Quitar solo la imagen' });
        del.addEventListener('click', () => { (linkOf(img) || img).remove(); select(null); sync(); });
        out.push(del);
        return ['Imagen', out];
      },
      button: () => {
        const a = sel, td = a.parentElement, out = [];
        const text = el('input', { value: a.textContent.trim() });
        text.addEventListener('input', () => { a.textContent = text.value; sync(); });
        out.push(field('Texto del botón', text));
        const href = el('input', { value: a.getAttribute('href') || '', placeholder: 'https://…' });
        href.addEventListener('input', () => { a.setAttribute('href', href.value.trim()); sync(); });
        out.push(field('Enlace (dirección a la que lleva)', href));
        const color = el('input', { type: 'color', value: toHex(td.getAttribute('bgcolor') || td.style.backgroundColor) });
        color.addEventListener('input', () => { td.setAttribute('bgcolor', color.value); td.style.background = color.value; sync(); });
        out.push(field('Color del botón', color));
        const table = td.closest('table');
        const w = table && table.getAttribute('width') === '100%' ? 'full' : 'fit';
        out.push(field('Ancho', choice([['full', 'Completo'], ['fit', 'Ajustado al texto']], w, v => {
          if (!table) return;
          if (v === 'full') { table.setAttribute('width', '100%'); table.removeAttribute('align'); table.style.margin = '6px 0 22px'; }
          else { table.removeAttribute('width'); table.setAttribute('align', 'center'); table.style.margin = '6px auto 22px'; }
        })));
        return ['Botón', out];
      },
      link: () => {
        const a = sel, out = [];
        const text = el('input', { value: a.textContent });
        text.addEventListener('input', () => { a.textContent = text.value; sync(); });
        if (!a.querySelector('*')) out.push(field('Texto del enlace', text));
        const href = el('input', { value: a.getAttribute('href') || '', placeholder: 'https://…' });
        href.addEventListener('input', () => { a.setAttribute('href', href.value.trim()); sync(); });
        out.push(field('Enlace (dirección a la que lleva)', href, 'Puede usar {{encuesta_url}} o {{baja_url}}.'));
        const un = el('button', { type: 'button', className: 'btn small danger', textContent: 'Quitar el enlace (deja el texto)' });
        un.addEventListener('click', () => { a.replaceWith(...a.childNodes); select(null); sync(); });
        out.push(un);
        return ['Enlace', out];
      },
      table: () => {
        const cell = sel, tb = cell.closest('table'), out = [];
        const r = cell.parentElement.rowIndex, c = cell.cellIndex;
        const again = (rr, cc) => { sync(); const row = tb.rows[Math.min(rr, tb.rows.length - 1)]; select(row.cells[Math.min(cc, row.cells.length - 1)], 'table'); };
        const ta = el('textarea', { rows: 4, placeholder: 'Pegue aquí las celdas copiadas de Excel, Google Sheets o Word' });
        const fill = el('button', { type: 'button', className: 'btn small primary', textContent: 'Poner este contenido en la tabla' });
        ta.addEventListener('paste', e => {
          const g = clipGrid(e.clipboardData);
          if (!g) return;
          e.preventDefault();
          ta.setRangeText(gridText(g), ta.selectionStart, ta.selectionEnd, 'end');
        });
        fill.addEventListener('click', () => {
          const g = parseGrid(ta.value, true);
          if (!g.length) { ta.focus(); return; }
          commit(); fillGrid(tb, g, 0, 0, true); again(0, 0);
        });
        out.push(field('Pegar el contenido de la tabla', ta, 'Cada fila en una línea; las columnas separadas por tabuladores (como al copiar de Excel), punto y coma o comas. Sustituye todo lo que hay en la tabla. También puede pegar directamente en una celda: se rellena a partir de ella.'));
        out.push(fill);
        const mk = (text, fn, cls) => { const b = el('button', { type: 'button', className: 'btn small ' + (cls || ''), textContent: text }); b.addEventListener('click', () => { commit(); fn(); }); return b; };
        out.push(field('Filas y columnas', el('div', { className: 'ptools' }, [
          mk('+ Fila debajo', () => { addRow(tb, r + 1); again(r + 1, c); }),
          mk('+ Columna a la derecha', () => { addCol(tb, c + 1); again(r, c + 1); }),
          mk('Quitar fila', () => { if (tb.rows.length < 2) return; tb.deleteRow(r); again(r, c); }, 'danger'),
          mk('Quitar columna', () => { if (tblCols(tb) < 2) return; [...tb.rows].forEach(x => x.cells[c] && x.deleteCell(c)); again(r, c); }, 'danger')
        ])));
        out.push(field('Primera fila', choice([['1', 'Encabezado (en color)'], ['0', 'Normal']], tblHead(tb) ? '1' : '0', v => {
          setHead(tb, v === '1'); setTimeout(() => again(r, c));
        })));
        if (tblHead(tb)) {
          const color = el('input', { type: 'color', value: toHex(tblBg(tb)) });
          color.addEventListener('input', () => {
            [...tb.rows[0].cells].forEach(x => { x.setAttribute('bgcolor', color.value); x.style.backgroundColor = color.value; x.style.borderColor = color.value; });
            sync();
          });
          out.push(field('Color del encabezado', color));
        }
        out.push(el('h3', { textContent: 'Texto de la celda' }), ...panels.text()[1]);
        return ['Tabla', out];
      },
      text: () => {
        const out = [], tag = sel.tagName.toLowerCase();
        if (['p', 'h1', 'h2', 'h3', 'h4'].includes(tag)) {
          out.push(field('Tipo de texto', choice([['p', 'Párrafo'], ['h2', 'Título'], ['h3', 'Subtítulo']], tag === 'h1' ? 'h2' : tag, v => {
            const n = el(v); n.innerHTML = sel.innerHTML;
            if (sel.style.textAlign) n.style.textAlign = sel.style.textAlign;
            if (sel.style.color) n.style.color = sel.style.color;
            sel.replaceWith(n); sel = n; place();
          })));
        }
        out.push(field('Alineación', choice([['left', 'Izquierda'], ['center', 'Centro'], ['right', 'Derecha'], ['justify', 'Justificado']], sel.style.textAlign || 'left', v => { sel.style.textAlign = v; })));
        out.push(field('Tamaño', choice([['12px', 'Pequeño'], ['', 'Normal'], ['18px', 'Grande'], ['24px', 'Muy grande']], sel.style.fontSize || '', v => {
          sel.style.fontSize = v; sel.style.lineHeight = v ? '1.4' : '';
        })));
        const color = el('input', { type: 'color', value: toHex(sel.style.color || getComputedStyle(sel).color) });
        color.addEventListener('input', () => { sel.style.color = color.value; sync(); });
        out.push(field('Color del texto', color));
        const fmt = el('div', { className: 'choice' });
        [['bold', 'Negrita'], ['italic', 'Cursiva'], ['underline', 'Subrayado']].forEach(([cmd, label]) => {
          const b = el('button', { type: 'button', textContent: label });
          b.addEventListener('mousedown', e => { e.preventDefault(); document.execCommand(cmd); sync(); });
          fmt.append(b);
        });
        out.push(field('Formato de las palabras seleccionadas', fmt));
        const url = el('input', { placeholder: 'https://…' });
        const add = el('button', { type: 'button', className: 'btn small', textContent: 'Convertir la selección en enlace' });
        add.addEventListener('click', () => {
          if (!lastRange || lastRange.collapsed || !canvas.contains(lastRange.commonAncestorContainer)) { alert('Primero seleccione con el ratón las palabras que serán el enlace.'); return; }
          if (!url.value.trim()) { url.focus(); return; }
          const s = window.getSelection(); s.removeAllRanges(); s.addRange(lastRange);
          document.execCommand('createLink', false, url.value.trim());
          const a = s.anchorNode && s.anchorNode.parentElement && s.anchorNode.parentElement.closest('a');
          sync(); if (a) select(a, 'link');
        });
        out.push(field('Añadir un enlace', url, 'Seleccione palabras del texto, escriba la dirección y pulse el botón.'));
        out.push(add);
        return ['Texto', out];
      }
    };
    const select = (node, k) => {
      sel = node; kind = node ? k : '';
      panel.innerHTML = '';
      if (!node) {
        panel.append(el('h2', { textContent: 'Opciones del elemento' }),
          el('p', { className: 'muted', textContent: 'Haga clic en una imagen, un botón, un enlace o un texto del correo para ver y cambiar aquí sus opciones.' }));
        place(); return;
      }
      const [title, items] = panels[k]();
      const close = el('button', { type: 'button', className: 'btn small', textContent: 'Cerrar' });
      close.addEventListener('click', () => select(null));
      panel.append(el('div', { className: 'phead' }, [el('h2', { textContent: title }), close]), ...items, blockTools());
      place();
    };
    const pick = t => {
      if (!t || t === canvas || !canvas.contains(t)) return select(null);
      const vid = t.closest('.mvideo');
      if (vid && canvas.contains(vid)) return select(vid, 'video');
      if (t.tagName === 'IMG') return select(t, 'image');
      const a = t.closest('a');
      if (a && canvas.contains(a)) return select(a, isButton(a) ? 'button' : 'link');
      const cell = t.closest('table.mtbl td, table.mtbl th');
      if (cell && canvas.contains(cell)) return select(cell, 'table');
      const blk = t.closest('p,h1,h2,h3,h4,li,td,div');
      if (blk && blk !== canvas && canvas.contains(blk)) return select(blk, 'text');
      select(null);
    };
    // Al elegir otro elemento, en escritorio la columna lateral (que tiene su propia barra de desplazamiento) se desplaza
    // hasta «Opciones del elemento». En móvil no se mueve nada: la columna no tiene barra propia y el panel queda debajo
    const side = panel.closest('.side');
    const showProps = () => {
      if (side && side.scrollHeight > side.clientHeight + 1 && getComputedStyle(side).overflowY !== 'visible') {
        side.scrollTo({ top: side.scrollTop + panel.getBoundingClientRect().top - side.getBoundingClientRect().top, behavior: 'smooth' });
      }
    };
    canvas.addEventListener('click', e => {
      e.preventDefault(); commit();
      const before = sel; pick(e.target);
      if (sel && sel !== before) showProps();
    });
    const remember = () => {
      const s = window.getSelection();
      if (s.rangeCount && canvas.contains(s.anchorNode)) lastRange = s.getRangeAt(0).cloneRange();
    };
    canvas.addEventListener('mouseup', remember);
    canvas.addEventListener('keyup', () => { remember(); place(); });
    canvas.addEventListener('input', sync);
    /* Arrastrar y soltar bloques. Al pasar el ratón, el bloque se marca y sale un asa ⠿ a su izquierda; los bloques
       sin texto que escribir (imágenes, botones, separadores, tablas) se cogen también directamente. Mientras se arrastra,
       una copia sigue al ratón y una línea marca dónde cae. Todo eso va fuera del correo: no se guarda en su HTML. */
    const grip = el('button', { type: 'button', className: 'blk-grip', title: 'Arrastrar para mover el bloque · clic derecho: más acciones', textContent: '⠿' });
    grip.setAttribute('aria-label', 'Arrastrar para mover el bloque');
    const hl = el('div', { className: 'blk-hl' }), drop = el('div', { className: 'blk-drop' });
    grip.hidden = hl.hidden = drop.hidden = true;
    wrap.append(hl, grip, drop);
    let hover = null, drag = null, before = undefined, ghost = null, pend = null, menu = null;
    const box = (n, pad) => { const r = n.getBoundingClientRect(), w = wrap.getBoundingClientRect(), z = zf(); return { left: (r.left - w.left) / z - pad, top: (r.top - w.top) / z - pad, width: r.width / z + pad * 2, height: r.height / z + pad * 2 }; };
    const showGrip = b => {
      hover = b && b.parentNode === canvas && !html ? b : null;
      if (!hover) { if (!drag) grip.hidden = hl.hidden = true; return; }
      const r = box(hover, 4);
      Object.assign(hl.style, { left: r.left + 'px', top: r.top + 'px', width: r.width + 'px', height: r.height + 'px' });
      Object.assign(grip.style, { left: Math.max(0, r.left - 32) + 'px', top: r.top + Math.min(r.height / 2, 22) - 16 + 'px' });
      hl.hidden = grip.hidden = false;
    };
    // ¿Se puede coger el bloque directamente? (los que no tienen texto que escribir)
    const grabbable = (b, t) => b && (t.tagName === 'IMG' || (/^(TABLE|HR)$/.test(b.tagName) && !b.classList.contains('mtbl')) || (b.tagName === 'DIV' && !b.textContent.trim()));
    // El asa está en el margen, a la izquierda del bloque: al ir hacia ella el ratón sale del bloque. Mientras siga a la
    // altura del bloque (o encima del asa) no se esconde; fuera, se esconde con un pequeño margen de tiempo.
    let hideT = 0;
    const track = e => {
      if (drag || menu) return;
      const b = e.target === grip || grip.contains(e.target) ? hover : (canvas.contains(e.target) ? topOf(e.target) : null);
      if (b && b !== canvas) { clearTimeout(hideT); if (b !== hover || grip.hidden) showGrip(b); return; }
      if (hover) {
        const r = hover.getBoundingClientRect();
        if (e.clientY >= r.top - 6 && e.clientY <= r.bottom + 6) { clearTimeout(hideT); return; } // a su altura: en el margen o yendo al asa
      }
      clearTimeout(hideT);
      hideT = setTimeout(() => { if (!drag && !menu) { hover = null; grip.hidden = hl.hidden = true; } }, 350);
    };
    wrap.addEventListener('mousemove', track);
    wrap.addEventListener('mouseleave', () => { if (!drag && !menu) { clearTimeout(hideT); hideT = setTimeout(() => { if (!drag && !menu) { hover = null; grip.hidden = hl.hidden = true; } }, 350); } });
    grip.addEventListener('mouseenter', () => clearTimeout(hideT));
    canvas.addEventListener('click', () => { if (sel && canvas.contains(sel)) showGrip(topOf(sel)); }); // en el móvil, el del bloque elegido
    // Mientras se arrastra no se selecciona texto (el lienzo deja de ser editable un momento)
    const freeze = on => { canvas.contentEditable = on ? 'false' : 'true'; if (on) window.getSelection().removeAllRanges(); };
    // Dónde caería en el punto (x, y): antes de qué bloque (null = al final); dibuja la línea. $skip: el bloque que se mueve
    const spot = (e, skip) => {
      const kids = Array.from(canvas.children).filter(k => k !== skip);
      const at = kids.find(k => { const r = k.getBoundingClientRect(); return e.clientY < r.top + r.height / 2; }) || null;
      const w = wrap.getBoundingClientRect(), c = canvas.getBoundingClientRect();
      const y = at ? at.getBoundingClientRect().top - 4 : (kids.length ? kids[kids.length - 1].getBoundingClientRect().bottom + 4 : c.top + 20);
      const z = zf();
      Object.assign(drop.style, { left: (c.left - w.left) / z + 12 + 'px', width: c.width / z - 24 + 'px', top: (y - w.top) / z - 1 + 'px' });
      drop.hidden = false;
      // cerca de los bordes de la ventana, la página se desplaza sola
      if (e.clientY < 70) window.scrollBy(0, -12); else if (e.clientY > window.innerHeight - 60) window.scrollBy(0, 12);
      return at;
    };
    const follow = e => { if (ghost) Object.assign(ghost.style, { left: (e.clientX + 14) / zf() + 'px', top: (e.clientY + 10) / zf() + 'px' }); };
    const startDrag = (b, e) => {
      drag = b; before = undefined;
      freeze(true);
      drag.classList.add('blk-dragging');
      mark.hidden = hl.hidden = true;
      ghost = drag.cloneNode(true);
      ghost.className = 'blk-ghost';
      ghost.style.width = drag.getBoundingClientRect().width / zf() + 'px';
      document.body.append(ghost);
      moveDrag(e);
    };
    const moveDrag = e => {
      if (!drag) return;
      before = spot(e, drag);
      follow(e);
      grip.hidden = true;
    };
    const endDrag = () => {
      pend = null;
      if (!drag) return;
      freeze(false);
      drag.classList.remove('blk-dragging');
      if (drag.classList.length === 0) drag.removeAttribute('class'); // que no quede class="" en el HTML del correo
      if (ghost) { ghost.remove(); ghost = null; }
      if (before !== undefined && before !== drag.nextElementSibling) {
        commit();
        if (before) canvas.insertBefore(drag, before); else canvas.append(drag);
        sync();
        commit();
      }
      const moved = drag;
      drag = null; drop.hidden = true;
      showGrip(moved); place();
    };
    // desde el asa (ratón o dedo)
    grip.addEventListener('pointerdown', e => {
      if (!hover || e.button !== 0) return; // el botón derecho abre el menú del bloque
      e.preventDefault();
      grip.setPointerCapture(e.pointerId);
      startDrag(hover, e);
    });
    grip.addEventListener('pointermove', moveDrag);
    grip.addEventListener('pointerup', endDrag);
    grip.addEventListener('pointercancel', endDrag);
    // Clic derecho en el asa (o la tecla de menú con el asa enfocada): subir, bajar, duplicar o eliminar el bloque
    const closeMenu = () => {
      if (!menu) return;
      menu.remove(); menu = null;
      document.removeEventListener('pointerdown', outMenu, true);
      document.removeEventListener('keydown', keyMenu, true);
    };
    const outMenu = e => { if (menu && !menu.contains(e.target)) closeMenu(); };
    const keyMenu = e => {
      if (e.key === 'Escape' || e.key === 'Tab') { e.preventDefault(); closeMenu(); grip.focus(); return; }
      if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
      e.preventDefault();
      const its = $$('button:not(:disabled)', menu), i = its.indexOf(document.activeElement);
      its[(i + (e.key === 'ArrowDown' ? 1 : its.length - 1)) % its.length].focus();
    };
    const blockAct = fn => { commit(); const b = fn(); sync(); commit(); showGrip(b); place(); };
    grip.addEventListener('contextmenu', e => {
      e.preventDefault();
      const b = hover;
      closeMenu();
      if (!b || drag || html) return;
      clearTimeout(hideT);
      const item = (text, fn, off, danger) => {
        const it = el('button', { type: 'button', className: 'blk-menu-it' + (danger ? ' danger' : ''), textContent: text, disabled: !!off });
        it.setAttribute('role', 'menuitem');
        it.addEventListener('click', () => { closeMenu(); fn(); });
        return it;
      };
      menu = el('div', { className: 'blk-menu' }, [
        item('↑ Subir', () => blockAct(() => { canvas.insertBefore(b, b.previousElementSibling); return b; }), !b.previousElementSibling),
        item('↓ Bajar', () => blockAct(() => { canvas.insertBefore(b.nextElementSibling, b); return b; }), !b.nextElementSibling),
        item('Duplicar', () => blockAct(() => { const c = b.cloneNode(true); b.after(c); return c; })),
        el('hr'),
        item('Eliminar', () => {
          if (sel && b.contains(sel)) select(null);
          blockAct(() => { b.remove(); return null; });
        }, false, true)
      ]);
      menu.setAttribute('role', 'menu');
      document.body.append(menu);
      // junto al ratón (con la tecla de menú, junto al asa), sin salirse de la ventana
      const g = grip.getBoundingClientRect(), m = menu.getBoundingClientRect();
      const x = Math.max(8, Math.min(e.clientX || g.right, innerWidth - m.width - 8)), y = Math.max(8, Math.min(e.clientY || g.top, innerHeight - m.height - 8));
      Object.assign(menu.style, { left: x / zf() + 'px', top: y / zf() + 'px' });
      document.addEventListener('pointerdown', outMenu, true);
      document.addEventListener('keydown', keyMenu, true);
      const first = menu.querySelector('button:not(:disabled)');
      if (first) first.focus();
    });
    window.addEventListener('resize', closeMenu);
    window.addEventListener('scroll', closeMenu, { passive: true });
    // cogiendo el bloque directamente (ratón): empieza a arrastrar al moverse unos píxeles
    canvas.addEventListener('mousedown', e => {
      const b = topOf(e.target);
      if (e.button !== 0 || html || !grabbable(b, e.target)) return;
      pend = { b, x: e.clientX, y: e.clientY };
    });
    document.addEventListener('mousemove', e => {
      if (pend && !drag && Math.abs(e.clientX - pend.x) + Math.abs(e.clientY - pend.y) > 6) { e.preventDefault(); startDrag(pend.b, e); }
      else if (drag) moveDrag(e);
    });
    document.addEventListener('mouseup', () => { if (drag || pend) endDrag(); });
    canvas.addEventListener('dragstart', e => { if (topOf(e.target)) e.preventDefault(); }); // sin el arrastre propio del navegador (imágenes)
    // el asa no debe moverse sola si cambia el contenido o se desplaza la página
    canvas.addEventListener('input', () => { if (hover) showGrip(hover); });
    window.addEventListener('scroll', () => { if (hover && !drag) showGrip(hover); }, { passive: true });
    // Pegar como texto limpio: evita arrastrar estilos de Word u Outlook
    canvas.addEventListener('paste', e => {
      // Varias celdas (Excel, Google Sheets, una tabla de Word o de una web): en una celda de una tabla, la rellenan a
      // partir de ella; en cualquier otro sitio, se crea una tabla nueva debajo del bloque. Va antes de mirar si hay
      // imagen: Word y Excel ponen también una imagen de la tabla en el portapapeles
      const grid = clipGrid(e.clipboardData);
      const t = e.clipboardData.getData('text/plain');
      if (!grid && (!t || e.clipboardData.types.includes('Files'))) return;
      e.preventDefault();
      if (grid) {
        commit();
        const s = window.getSelection(), an = s.anchorNode && (s.anchorNode.nodeType === 1 ? s.anchorNode : s.anchorNode.parentElement);
        const cell = an && an.closest('table.mtbl td, table.mtbl th');
        if (cell && canvas.contains(cell)) {
          const tb = cell.closest('table'), r = cell.parentElement.rowIndex, c = cell.cellIndex;
          fillGrid(tb, grid, r, c, false); sync(); select(tb.rows[r].cells[c], 'table');
          return;
        }
        const tpl = document.createElement('template');
        tpl.innerHTML = tableHtml(grid, true);
        const node = tpl.content.firstElementChild, after = an && canvas.contains(an) && an !== canvas ? topOf(an) : null;
        if (after) after.after(node); else canvas.append(node);
        sync(); select(node.rows[0].cells[0], 'table');
        return;
      }
      const parts = t.split(/\n{2,}/).map(p => esc(p).replace(/\n/g, '<br>'));
      document.execCommand('insertHTML', false, parts.length > 1 ? parts.map(p => '<p>' + p + '</p>').join('') : parts[0]);
      sync();
    });

    /* ---- Añadir bloques (debajo del elemento seleccionado, o al final) ---- */
    // Botón: el color va en la celda (bgcolor) para que Outlook lo pinte; el panel lo reconoce como botón
    const MF = "'Segoe UI',Helvetica,Arial,sans-serif", INK = '#1b2230', TXT = '#3d4756', MUTED = '#6b7686', LINE = '#e3e8ee', RED = '#f5333f', SKY = '#009fe3';
    const button = (text, url, bg, color) => { bg = bg || brand; color = color || '#ffffff';
      return '<table role="presentation" border="0" cellpadding="0" cellspacing="0" style="margin:6px 0 24px;"><tr>' +
      '<td align="center" bgcolor="' + bg + '" style="background:' + bg + ';border-radius:8px;">' +
      '<a href="' + esc(url) + '" target="_blank" style="display:inline-block;padding:13px 28px;color:' + color + ';font-family:' + MF +
      ';font-size:15px;font-weight:700;line-height:20px;text-decoration:none;border-radius:8px;">' + esc(text) + '</a></td></tr></table>'; };
    const P = (t, size, color, mb) => '<p style="margin:0 0 ' + (mb == null ? 16 : mb) + 'px;font-family:' + MF + ';font-size:' + (size || 16) + 'px;line-height:1.65;color:' + (color || TXT) + ';">' + t + '</p>';
    const EYE = (t, c) => '<p style="margin:0 0 10px;font-family:' + MF + ';font-size:12px;font-weight:700;letter-spacing:1.6px;text-transform:uppercase;color:' + (c || RED) + ';">' + t + '</p>';
    const H2 = (t, size, mb) => '<h2 style="margin:0 0 ' + (mb || 10) + 'px;font-family:' + MF + ';font-size:' + (size || 22) + 'px;line-height:1.3;font-weight:700;color:' + INK + ';"><a href="https://" target="_blank" style="color:' + INK + ';text-decoration:none;">' + t + '</a></h2>';
    const MORE = (t, size) => '<p style="margin:0 0 6px;font-family:' + MF + ';font-size:' + (size || 15) + 'px;"><a href="https://" target="_blank" style="font-weight:700;color:' + brand + ';text-decoration:none;">' + t + ' &rarr;</a></p>';
    const IMG = (w, h, max, r) => '<img src="' + ph(w, h) + '" width="' + max + '" alt="" style="display:block;width:100%;max-width:' + max + 'px;height:auto;border:0;border-radius:' + (r == null ? 10 : r) + 'px;">';
    const TWO = (a, b) => '<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="margin:0 0 26px;"><tr>' +
      '<td class="col2 mstack" width="50%" valign="top" style="width:50%;padding:0 12px 18px 0;">' + a + '</td>' +
      '<td class="col2 mstack" width="50%" valign="top" style="width:50%;padding:0 0 18px 12px;">' + b + '</td></tr></table>';
    // Tres columnas (se apilan en el móvil, como las de dos): 33 % · 34 % · 33 %
    const THREE = (a, b, c) => '<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="margin:0 0 26px;"><tr>' +
      '<td class="col2 mstack" width="33%" valign="top" style="width:33%;padding:0 10px 18px 0;">' + a + '</td>' +
      '<td class="col2 mstack" width="34%" valign="top" style="width:34%;padding:0 5px 18px 5px;">' + b + '</td>' +
      '<td class="col2 mstack" width="33%" valign="top" style="width:33%;padding:0 0 18px 10px;">' + c + '</td></tr></table>';
    const small3 = () => '<div class="full" style="margin:0 0 12px;">' + IMG(360, 240, 166, 8) + '</div>' + EYE('Categoría', SKY) + H2('Titular de la noticia', 15, 6) + P('Resumen breve…', 13, TXT, 8) + MORE('Leer más', 13);
    const small = () => '<div class="full" style="margin:0 0 14px;">' + IMG(520, 340, 252) + '</div>' + EYE('Categoría', SKY) + H2('Titular de la noticia', 17, 8) + P('Resumen breve de la noticia…', 14, TXT, 10) + MORE('Leer más', 14);
    const product = () => '<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="border:1px solid ' + LINE + ';border-radius:12px;">' +
      '<tr><td class="full" style="padding:0;">' + IMG(520, 380, 250, 0) + '</td></tr><tr><td style="padding:16px 18px 18px;">' +
      '<h2 style="margin:0 0 4px;font-family:' + MF + ';font-size:17px;line-height:1.3;font-weight:700;color:' + INK + ';">Nombre del producto</h2>' +
      '<p style="margin:0 0 12px;font-family:' + MF + ';font-size:13px;line-height:1.5;color:' + MUTED + ';">Características principales</p>' +
      '<p style="margin:0 0 14px;font-family:' + MF + ';font-size:14px;color:' + TXT + ';"><span style="text-decoration:line-through;color:' + MUTED + ';">100 €</span>&nbsp; <strong style="font-size:20px;color:' + RED + ';">85 €</strong></p>' +
      MORE('Ver producto', 14) + '</td></tr></table>';
    const ph = (w, h) => 'https://placehold.co/' + w + 'x' + h + '/e9eef2/667782?text=Haga+clic+para+elegir+imagen';
    const col = '<td class="col2" width="50%" valign="top" style="width:50%;padding:0 8px 16px;font-family:' + font + ';font-size:13px;line-height:1.5;">' +
      '<img src="' + ph(520, 520) + '" alt="" style="display:block;width:100%;height:auto;border:0;">' +
      '<p style="margin:10px 0;"><strong>Título</strong></p><p style="margin:0 0 10px;">Texto…</p>' + button('Más información >', 'https://') + '</td>';
    const col3 = '<td class="col2" width="33%" valign="top" style="width:33%;padding:0 6px 16px;font-family:' + font + ';font-size:13px;line-height:1.5;">' +
      '<img src="' + ph(360, 360) + '" alt="" style="display:block;width:100%;height:auto;border:0;">' +
      '<p style="margin:10px 0;"><strong>Título</strong></p><p style="margin:0 0 10px;">Texto…</p>' + button('Ver más >', 'https://') + '</td>';
    /* Tabla de datos (class="mtbl"): la primera fila puede ser de encabezado (<th> con bgcolor, para Outlook) */
    const TD_CSS = 'border:1px solid ' + LINE + ';padding:8px 10px;font-family:' + MF + ';font-size:14px;line-height:1.45;color:' + TXT + ';text-align:left;vertical-align:top;';
    const TH_CSS = bg => 'border:1px solid ' + bg + ';padding:8px 10px;font-family:' + MF + ';font-size:14px;line-height:1.45;font-weight:700;color:#ffffff;background-color:' + bg + ';text-align:left;vertical-align:top;';
    const cellHtml = (v, head, bg) => head ? '<th align="left" bgcolor="' + bg + '" style="' + TH_CSS(bg) + '">' + v + '</th>' : '<td style="' + TD_CSS + '">' + v + '</td>';
    const cellText = v => esc(v).replace(/\n/g, '<br>');
    const tableHtml = (grid, head) => {
      const n = Math.max(1, ...grid.map(r => r.length));
      return '<table class="mtbl" width="100%" border="0" cellpadding="0" cellspacing="0" style="width:100%;border-collapse:collapse;margin:6px 0 22px;"><tbody>' +
        grid.map((r, i) => '<tr>' + Array.from({ length: n }, (_, j) => cellHtml(cellText(r[j] || ''), head && i === 0, brand)).join('') + '</tr>').join('') + '</tbody></table>';
    };
    // Lo copiado de Excel o Google Sheets llega con tabuladores; de un .csv, con «;» o «,». Respeta las comillas ("a;b", saltos de línea)
    const parseGrid = (text, csv) => {
      text = String(text || '').replace(/\r\n?/g, '\n').replace(/\n+$/, '');
      if (!text.trim()) return [];
      const first = text.split('\n')[0];
      const sep = first.includes('\t') || !csv ? '\t' : (first.includes(';') ? ';' : (first.includes(',') ? ',' : '\t'));
      const rows = []; let row = [], cell = '', q = false;
      for (let i = 0; i < text.length; i++) {
        const c = text[i];
        if (q) { if (c === '"') { if (text[i + 1] === '"') { cell += '"'; i++; } else q = false; } else cell += c; }
        else if (c === '"' && cell === '') q = true;
        else if (c === sep) { row.push(cell); cell = ''; }
        else if (c === '\n') { row.push(cell); rows.push(row); row = []; cell = ''; }
        else cell += c;
      }
      row.push(cell); rows.push(row);
      return rows.map(r => r.map(s => s.trim()));
    };
    // Una tabla copiada de Word o de una página web (texto de cada celda)
    // Si la tabla viene dentro de otra (Word, Outlook, muchas webs), se queda con la que tiene más columnas y celdas.
    // Excel a veces solo da las filas (<tr>…) sin la etiqueta <table>
    const gridSize = g => g.reduce((n, r) => n + r.length, 0);
    const gridCols = g => Math.max(0, ...g.map(r => r.length));
    // Texto de una celda: cada párrafo o <br> en su línea (Word pone un <p> por párrafo)
    const htmlCellText = c => {
      const d = document.createElement('template');
      d.innerHTML = c.innerHTML.replace(/<\/(p|div|li|h[1-6])>|<br\s*\/?>/gi, '$&\n');
      return d.content.textContent.split('\n').map(x => x.replace(/\s+/g, ' ').trim()).filter(Boolean).join('\n');
    };
    const htmlGrid = h => {
      if (!h || !/<t(able|r)[\s>]/i.test(h)) return [];
      if (!/<table[\s>]/i.test(h)) h = '<table>' + h + '</table>';
      let best = [], score = 0;
      new DOMParser().parseFromString(h, 'text/html').querySelectorAll('table').forEach(t => {
        const g = [...t.rows].map(r => [...r.cells].filter(c => !c.querySelector('table')).map(htmlCellText))
          .filter(r => r.length && r.some(v => v !== ''));
        const sc = (gridCols(g) > 1 ? 1e6 : 0) + gridSize(g);
        if (sc > score) { best = g; score = sc; }
      });
      return best;
    };
    // Lo pegado como tabla: la versión HTML (Word, webs) o los tabuladores (Excel, Google Sheets), la que dé más columnas
    const clipGrid = cd => {
      const a = htmlGrid(cd.getData('text/html')), t = cd.getData('text/plain'), b = t && t.includes('\t') ? parseGrid(t) : [];
      const g = gridCols(b) > gridCols(a) || (gridCols(b) === gridCols(a) && gridSize(b) > gridSize(a)) ? b : a;
      return g.length > 1 || gridCols(g) > 1 ? g : null;
    };
    const gridText = g => g.map(r => r.map(v => /[\t\n"]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v).join('\t')).join('\n');
    const tblHead = tb => !!(tb.rows[0] && tb.rows[0].cells[0] && tb.rows[0].cells[0].tagName === 'TH');
    const tblBg = tb => (tblHead(tb) && tb.rows[0].cells[0].getAttribute('bgcolor')) || brand;
    const newCell = (head, bg) => {
      const c = document.createElement(head ? 'th' : 'td');
      c.setAttribute('style', head ? TH_CSS(bg) : TD_CSS);
      if (head) { c.setAttribute('align', 'left'); c.setAttribute('bgcolor', bg); }
      return c;
    };
    const tblCols = tb => Math.max(1, ...[...tb.rows].map(r => r.cells.length));
    const addRow = (tb, at) => { // nueva fila normal en la posición at
      const tr = tb.tBodies[0] ? tb.tBodies[0].insertRow(at) : tb.insertRow(at);
      for (let j = 0, n = tblCols(tb); j < n; j++) tr.append(newCell(false));
      return tr;
    };
    const addCol = (tb, at) => [...tb.rows].forEach((r, i) => {
      const c = newCell(i === 0 && tblHead(tb), tblBg(tb));
      r.insertBefore(c, r.cells[at] || null);
    });
    const setHead = (tb, on) => {
      const r = tb.rows[0], bg = tblBg(tb);
      if (!r || tblHead(tb) === on) return;
      [...r.cells].forEach(c => { const n = newCell(on, bg); n.innerHTML = c.innerHTML; c.replaceWith(n); });
    };
    // Rellena desde la celda (r0, c0) y crece lo que haga falta; con r0 = c0 = 0 y replace, sustituye todo
    const fillGrid = (tb, grid, r0, c0, replace) => {
      if (replace) {
        const head = tblHead(tb), bg = tblBg(tb);
        while (tb.rows.length) tb.deleteRow(0);
        const n = Math.max(1, ...grid.map(r => r.length));
        grid.forEach((r, i) => {
          const tr = tb.tBodies[0] ? tb.tBodies[0].insertRow(-1) : tb.insertRow(-1);
          for (let j = 0; j < n; j++) { const c = newCell(head && i === 0, bg); c.innerHTML = cellText(r[j] || ''); tr.append(c); }
        });
        return;
      }
      const w = Math.max(...grid.map(r => r.length));
      while (tb.rows.length < r0 + grid.length) addRow(tb, -1);
      while (tblCols(tb) < c0 + w) addCol(tb, -1);
      [...tb.rows].forEach(r => { while (r.cells.length < tblCols(tb)) r.append(newCell(false)); });
      grid.forEach((r, i) => r.forEach((v, j) => { tb.rows[r0 + i].cells[c0 + j].innerHTML = cellText(v); }));
    };
    const blocks = {
      table: () => tableHtml([['Columna 1', 'Columna 2', 'Columna 3'], ['Dato', 'Dato', 'Dato'], ['Dato', 'Dato', 'Dato']], true),
      text: () => '<p>Escriba aquí el texto…</p>',
      title: () => '<h2>Título</h2>',
      image: () => '<img src="' + ph(1100, 400) + '" alt="" style="display:block;width:100%;height:auto;border:0;">',
      button: () => button('Más información', 'https://'),
      article: () => '<div><img src="' + ph(1100, 500) + '" alt="" style="display:block;width:100%;height:auto;border:0;">' +
        '<h2 style="margin:12px 0 10px;font-family:Helvetica, sans-serif;font-size:24px;line-height:32px;color:' + brand + ';">Título del artículo</h2>' +
        '<p style="margin:0 0 14px;">Texto del artículo…</p>' + button('Más información >', 'https://') + '</div>',
      columns: () => '<table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%"><tr>' + col + col + '</tr></table>',
      columns3: () => '<table role="presentation" border="0" cellpadding="0" cellspacing="0" width="100%"><tr>' + col3 + col3 + col3 + '</tr></table>',
      divider: () => '<div style="border-top:1px solid ' + LINE + ';font-size:1px;line-height:1px;margin:10px 0 24px;">&nbsp;</div>',
      callout: () => '<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="margin:6px 0 22px;"><tr>' +
        '<td bgcolor="#f1f7fb" style="background-color:#f1f7fb;border-left:4px solid ' + SKY + ';border-radius:0 10px 10px 0;padding:16px 20px;font-family:' + MF + ';font-size:15px;line-height:1.6;color:' + INK + ';">' +
        '<strong>Título del recuadro</strong><br>Texto destacado…</td></tr></table>',
      news: () => '<div style="margin:0 0 30px;"><div class="full" style="margin:0 0 18px;">' + IMG(1100, 560, 528) + '</div>' + EYE('Categoría', SKY) + H2('Titular de la noticia') + P('Resumen de la noticia…', 15, TXT, 12) + MORE('Leer más') + '</div>',
      news2: () => TWO(small(), small()),
      news3: () => THREE(small3(), small3(), small3()),
      stats: () => '<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="margin:6px 0 24px;"><tr><td bgcolor="' + brand + '" style="background-color:' + brand + ';border-radius:12px;padding:20px 14px;">' +
        '<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0"><tr>' +
        [['1947', 'Desde'], ['10', 'Empresas'], ['+100', 'Países']].map(([n, l]) => '<td width="33%" align="center" style="padding:10px 6px;font-family:' + MF + ';color:#ffffff;"><div style="font-size:30px;font-weight:700;line-height:1.1;color:#ffffff;">' + n + '</div><div style="font-size:13px;color:#cfe2ec;padding-top:4px;">' + l + '</div></td>').join('') +
        '</tr></table></td></tr></table>',
      hero: () => '<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="margin:0 0 26px;"><tr>' +
        '<td bgcolor="' + brand + '" style="background-color:' + brand + ';background-image:linear-gradient(135deg,' + brand + ' 0%,#002f45 100%);border-radius:14px;padding:40px 34px 38px;">' +
        '<p style="margin:0 0 14px;"><span style="display:inline-block;background-color:' + RED + ';color:#ffffff;font-family:' + MF + ';font-size:12px;font-weight:700;letter-spacing:1.4px;padding:6px 12px;border-radius:20px;">OFERTA</span></p>' +
        '<h1 class="h1" style="margin:0 0 12px;font-family:' + MF + ';font-size:36px;line-height:1.15;font-weight:800;color:#ffffff;">Titular de la oferta</h1>' +
        '<p style="margin:0 0 24px;font-family:' + MF + ';font-size:17px;line-height:1.55;color:#d3e6f0;">Texto de la promoción…</p>' + button('Ver la oferta', 'https://', '#ffffff', brand) + '</td></tr></table>',
      products: () => TWO(product(), product()),
      coupon: () => '<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="margin:6px 0 24px;"><tr>' +
        '<td bgcolor="#fff4f4" style="background-color:#fff4f4;border:1px dashed ' + RED + ';border-radius:12px;padding:18px 20px;font-family:' + MF + ';font-size:14px;line-height:1.5;color:' + TXT + ';text-align:center;">' +
        'Use este código al hacer su pedido:<br><strong style="font-size:22px;letter-spacing:3px;color:' + RED + ';">CODIGO</strong><br><span style="font-size:13px;color:' + MUTED + ';">Válido hasta el 31/12/2026</span></td></tr></table>',
      event: () => '<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="margin:4px 0 26px;">' +
        [['&#128197;', 'Fecha', '13 al 19 de abril de 2026'], ['&#128205;', 'Lugar', 'Ciudad · Recinto'], ['&#128337;', 'Horario', 'De 9:30 a 18:30 h']].map(([i, t, d]) =>
          '<tr><td width="34" valign="top" style="padding:9px 0;font-size:18px;">' + i + '</td><td style="padding:9px 0;border-bottom:1px solid ' + LINE + ';font-family:' + MF + ';font-size:15px;line-height:1.5;color:' + TXT + ';"><strong style="color:' + INK + ';">' + t + '</strong><br>' + d + '</td></tr>').join('') + '</table>',
      survey: () => '<p>{{encuesta}}</p>',
      // Vídeo de YouTube: hasta que se pega la dirección en el panel, una imagen de muestra
      video: () => '<div class="full mvideo" style="margin:0 0 18px;"><a href="https://www.youtube.com/" target="_blank" style="text-decoration:none;">' +
        '<img src="https://placehold.co/1280x720/e9eef2/667782?text=Pegue+la+direcci%C3%B3n+del+v%C3%ADdeo+de+YouTube" width="528" alt="" style="display:block;width:100%;max-width:528px;height:auto;border:0;border-radius:10px;"></a></div>'
    };
    const focusVideo = node => { if (node.classList && node.classList.contains('mvideo')) { const i = $('input', panel); if (i) i.focus(); } };
    $$('[data-add]', ed).forEach(b => b.addEventListener('click', () => {
      if (b.dataset.dragged) return; // se ha arrastrado hasta su sitio (abajo)
      commit();
      const t = document.createElement('template');
      t.innerHTML = blocks[b.dataset.add]();
      const node = t.content.firstElementChild;
      const after = sel && canvas.contains(sel) ? topOf(sel) : null;
      if (after) after.after(node); else canvas.append(node);
      sync();
      const first = b.dataset.add === 'button' ? $('a', node) : b.dataset.add === 'table' ? node.rows[0].cells[0] : (node.tagName === 'IMG' ? node : $('img', node) || node);
      pick(first); node.scrollIntoView({ block: 'nearest', behavior: 'smooth' }); focusVideo(node);
      if (b.dataset.add === 'image') openPicker(url => { node.src = url; sync(); select(node, 'image'); });
    }));
    // Arrastrar un bloque nuevo desde «Añadir» hasta su sitio en el correo (con el ratón; un clic sigue añadiéndolo debajo)
    let adding = null;
    $$('[data-add]', ed).forEach(b => b.addEventListener('pointerdown', e => {
      if (e.button !== 0 || e.pointerType !== 'mouse' || html) return;
      adding = { b, x: e.clientX, y: e.clientY, on: false, at: undefined };
    }));
    document.addEventListener('pointermove', e => {
      if (!adding) return;
      if (!adding.on) {
        if (Math.abs(e.clientX - adding.x) + Math.abs(e.clientY - adding.y) < 7) return;
        adding.on = true;
        freeze(true);
        ghost = el('div', { className: 'blk-ghost blk-ghost-new', textContent: '+ ' + adding.b.textContent });
        document.body.append(ghost);
      }
      follow(e);
      const r = wrap.getBoundingClientRect();
      const inside = e.clientX >= r.left && e.clientX <= r.right && e.clientY >= r.top && e.clientY <= r.bottom;
      if (inside) adding.at = spot(e, null); else { adding.at = undefined; drop.hidden = true; }
    });
    document.addEventListener('pointerup', () => {
      const a = adding;
      adding = null;
      if (!a || !a.on) return;
      freeze(false);
      if (ghost) { ghost.remove(); ghost = null; }
      drop.hidden = true;
      a.b.dataset.dragged = '1'; // que el clic que llega al soltar no lo añada otra vez
      setTimeout(() => { delete a.b.dataset.dragged; }, 0);
      if (a.at === undefined) return; // soltado fuera del correo: nada
      commit();
      const t = document.createElement('template');
      t.innerHTML = blocks[a.b.dataset.add]();
      const node = t.content.firstElementChild;
      if (a.at) canvas.insertBefore(node, a.at); else canvas.append(node);
      sync();
      const first = a.b.dataset.add === 'button' ? $('a', node) : a.b.dataset.add === 'table' ? node.rows[0].cells[0] : (node.tagName === 'IMG' ? node : $('img', node) || node);
      pick(first); focusVideo(node);
      if (a.b.dataset.add === 'image') openPicker(url => { node.src = url; sync(); select(node, 'image'); });
    });
    /* «Escribir con IA»: un cuadro con la idea y Escribir / Mejorar / Más corto / Más formal (index.php?p=emails&a=ai).
       Con un párrafo elegido lo puede mejorar; si no, escribe texto nuevo debajo del elemento elegido (o al final).
       En un correo nuevo es el bloque por defecto: el cuadro ocupa el sitio del texto de ejemplo hasta que hay texto o se cierra. */
    const aiBtn = $('[data-act=ai]', ed);
    if (aiBtn) {
      const startHtml = canvas.innerHTML; // el texto de ejemplo de un correo nuevo («Hola…», «Escriba aquí…»)
      const HINT = 'Escriba en una frase de qué trata. Por ejemplo: invita a los clientes a nuestro stand en la feria, pabellón B5';
      const aiBox = el('div', { className: 'ai-w' });
      aiBox.innerHTML = '<b class="ai-w-title"></b><textarea class="ai-w-idea" rows="2" aria-label="De qué trata el texto"></textarea><div class="ai-w-acts">' +
        '<button type="button" class="btn small primary" data-a="write">Escribir</button><button type="button" class="btn small" data-a="improve">Mejorar el párrafo</button>' +
        '<button type="button" class="btn small" data-a="shorter">Más corto</button><button type="button" class="btn small" data-a="formal">Más formal</button>' +
        '<button type="button" class="btn small ai-w-x" data-a="close"></button></div><p class="ai-w-msg" hidden></p>';
      const idea = $('.ai-w-idea', aiBox), aiMsg = $('.ai-w-msg', aiBox);
      let aiBlock = null, aiStart = false;
      const say = (t, bad) => { aiMsg.hidden = !t; aiMsg.textContent = t || ''; aiMsg.classList.toggle('bad', !!bad); };
      const aiClose = () => { aiBox.remove(); wrap.classList.remove('ai-starting'); aiStart = false; place(); };
      const aiOpen = start => {
        if (aiBox.isConnected && !start) { aiClose(); return; } // el mismo botón lo cierra
        aiStart = start;
        aiBlock = !start && sel && canvas.contains(sel) ? topOf(sel) : null;
        aiBox.classList.toggle('ai-w-start', start);
        $('.ai-w-title', aiBox).textContent = start ? '✨ Escriba este correo con IA' : '✨ Escribir con IA';
        $('[data-a=close]', aiBox).textContent = start ? 'Escribir sin IA' : '✕';
        $('[data-a=close]', aiBox).title = start ? 'Cerrar y escribir el correo a mano' : 'Cerrar';
        idea.placeholder = HINT;
        say(aiBlock && aiBlock.tagName === 'P' ? 'Párrafo elegido: «Mejorar», «Más corto» y «Más formal» lo cambian; «Escribir» añade texto debajo.' : '');
        if (start) { wrap.classList.add('ai-starting'); wrap.prepend(aiBox); } else $('.toolbar', ed).after(aiBox);
        idea.focus();
      };
      const aiRun = async a => {
        const block = aiBlock && canvas.contains(aiBlock) ? aiBlock : null;
        const fd = new FormData();
        fd.append('_csrf', window.CSRF); fd.append('accion', a); fd.append('idea', idea.value);
        fd.append('draft', block && block.tagName === 'P' ? block.textContent.trim() : '');
        fd.append('subject', ($('[name=subject]') || {}).value || ''); fd.append('lang', ($('[name=lang]') || {}).value || 'es');
        const btns = $$('button', aiBox);
        btns.forEach(b => { b.disabled = true; }); say('Escribiendo…');
        try {
          const d = await (await fetch('index.php?p=emails&a=ai', { method: 'POST', body: fd })).json();
          if (!d.ok) { say(d.error || 'No se ha podido escribir. Inténtelo de nuevo.', true); return; }
          commit();
          const t = document.createElement('template');
          t.innerHTML = d.text.split(/\n{2,}/).map(p => '<p>' + esc(p.trim()).replace(/\n/g, '<br>') + '</p>').join('');
          const nodes = [...t.content.children];
          if (aiStart && canvas.innerHTML === startHtml) { canvas.innerHTML = ''; canvas.append(t.content); } // el ejemplo, sin tocar: se sustituye
          else if (a !== 'write' && block && block.tagName === 'P') block.replaceWith(t.content);
          else if (block) block.after(t.content); else canvas.append(t.content);
          sync(); commit();
          if (aiStart) { // ya hay correo: el cuadro pasa a la barra, con Mejorar, Más corto y Más formal
            wrap.classList.remove('ai-starting'); aiBox.classList.remove('ai-w-start'); aiStart = false;
            $('.ai-w-title', aiBox).textContent = '✨ Escribir con IA'; $('[data-a=close]', aiBox).textContent = '✕';
            $('.toolbar', ed).after(aiBox);
          }
          aiBlock = nodes[nodes.length - 1] || null;
          if (nodes[0]) { select(nodes[0], 'text'); nodes[0].scrollIntoView({ block: 'nearest', behavior: 'smooth' }); aiBlock = nodes[0].tagName === 'P' && nodes.length === 1 ? nodes[0] : aiBlock; }
          say('Listo: revise el texto antes de enviar. Se puede deshacer con «Deshacer».');
        } catch (e) { say('No se ha podido escribir. Inténtelo de nuevo.', true); }
        finally { btns.forEach(b => { b.disabled = false; }); }
      };
      idea.addEventListener('keydown', e => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); aiRun('write'); } if (e.key === 'Escape') aiClose(); });
      aiBox.addEventListener('click', e => { const b = e.target.closest('[data-a]'); if (b) { if (b.dataset.a === 'close') aiClose(); else aiRun(b.dataset.a); } });
      aiBtn.addEventListener('click', () => aiOpen(false));
      // al elegir otro párrafo con el cuadro abierto, «Mejorar» trabaja sobre ese
      canvas.addEventListener('click', () => { if (aiBox.isConnected && !aiStart && sel && canvas.contains(sel)) aiBlock = topOf(sel); });
      if (ed.hasAttribute('data-ai-start')) aiOpen(true); // correo nuevo: empieza escribiendo con IA, dentro del correo
    }
    // Menú «Más» de la barra: se cierra al elegir algo, al hacer clic fuera o con Escape
    const more = $('.tb-more', ed);
    if (more) {
      more.addEventListener('click', e => { if (e.target.closest('[data-add],[data-var]')) more.open = false; });
      document.addEventListener('click', e => { if (more.open && !more.contains(e.target)) more.open = false; });
      document.addEventListener('keydown', e => { if (e.key === 'Escape' && more.open) { more.open = false; $('summary', more).focus(); } });
      document.addEventListener('pointermove', () => { if (adding && adding.on && more.open) more.open = false; }); // al arrastrar un bloque, que no tape el correo
    }
    $$('[data-var]', ed).forEach(b => b.addEventListener('mousedown', e => e.preventDefault())); // que no se pierda el cursor del texto
    $$('[data-var]', ed).forEach(b => b.addEventListener('click', () => {
      const v = b.dataset.var;
      if (html) { source.setRangeText(v, source.selectionStart, source.selectionEnd, 'end'); return; }
      if (lastRange && canvas.contains(lastRange.commonAncestorContainer)) { const s = window.getSelection(); s.removeAllRanges(); s.addRange(lastRange); }
      else canvas.focus();
      document.execCommand('insertText', false, v); sync();
    }));
    $('[data-act=undo]', ed).addEventListener('click', () => travel(-1));
    $('[data-act=redo]', ed).addEventListener('click', () => travel(1));
    const srcBtn = $('[data-act=source]', ed);
    srcBtn.addEventListener('click', () => {
      html = !html;
      if (html) { select(null); source.value = canvas.innerHTML; } else { canvas.innerHTML = source.value; snapshot(); }
      source.hidden = !html; wrap.hidden = html; srcBtn.classList.toggle('on', html);
    });
    ed.closest('form').addEventListener('submit', () => { if (!html) source.value = canvas.innerHTML; });
    select(null);
  }

  /* Editor de correos: botón «Vista previa» junto a «Guardar». Abre una ventana grande con el correo y el tema, generada
     al abrirla con lo que hay en el editor (sin guardar). */
  const pvBig = document.getElementById('pvbig'), emailForm = document.getElementById('emailform');
  if (pvBig && emailForm) {
    const edSrc = emailForm.querySelector('.source'), edCanvas = emailForm.querySelector('.canvas');
    const frame = pvBig.querySelector('.ml-pv-frame'), bigFrame = frame.querySelector('iframe');
    let seq = 0;
    // Se pide con fetch y se pone en el iframe con srcdoc: el iframe está aislado (sandbox, sin scripts)
    const send = () => {
      if (edSrc && edCanvas && edSrc.hidden) edSrc.value = edCanvas.innerHTML; // en modo visual, el texto está en el lienzo
      const n = ++seq;
      bigFrame.srcdoc = '';
      fetch('index.php?p=emails&a=livepreview', { method: 'POST', body: new FormData(emailForm), credentials: 'same-origin' })
        .then(r => r.ok && !r.redirected ? r.text() : Promise.reject(r.status)) // redirigida: sesión caducada o demo
        .then(h => { if (seq === n) bigFrame.srcdoc = h; })
        .catch(() => { if (seq === n) bigFrame.srcdoc = '<p style="font:14px sans-serif;color:#667085;padding:1rem">No se pudo generar la vista previa.</p>'; });
    };
    document.querySelectorAll('[data-pv-open]').forEach(b => b.addEventListener('click', () => { pvBig.showModal(); send(); }));
    pvBig.querySelectorAll('[data-pv-size]').forEach(a => a.addEventListener('click', e => {
      e.preventDefault();
      pvBig.querySelectorAll('[data-pv-size]').forEach(x => x.classList.toggle('on', x === a));
      frame.classList.toggle('mob', a.dataset.pvSize === 'mob');
    }));
  }

  /* Editor de correos: con el tema «Comunicado con imagen/vídeo» se ve el campo «Vídeo o imagen del comunicado» (URL de
     YouTube o imagen), y la imagen de cabecera sustituye al logo, la fecha y la etiqueta. Al elegir ese tema se abre su
     sección y se pone el cursor en el campo del vídeo */
  const hdrLabel = document.querySelector('[data-hdr-label]'), mediaRow = document.querySelector('[data-media-row]');
  const themeSel = emailForm && emailForm.querySelector('select[name=theme]');
  if (hdrLabel && mediaRow && themeSel) {
    const hdrHtml = hdrLabel.innerHTML, mediaInput = mediaRow.querySelector('input');
    const hdrSet = focus => {
      const v = themeSel.value === 'moderno-video';
      mediaRow.hidden = !v;
      hdrLabel.innerHTML = v ? 'Imagen de cabecera (opcional; sustituye al logo, la fecha y la etiqueta «Comunicado»)' : hdrHtml;
      if (v && focus) { const d = mediaRow.closest('details'); if (d) d.open = true; mediaInput.focus(); }
    };
    themeSel.addEventListener('change', () => hdrSet(true));
    hdrSet(false);
  }

  /* Pestaña Temas: diseñador con vista previa en directo (las opciones van en la dirección de la vista previa; no se guardan) */
  const designer = document.querySelector('[data-theme-designer]');
  if (designer) {
    let frame = document.querySelector('[data-theme-preview]'), timer = 0;
    const refresh = () => {
      const q = new URLSearchParams();
      new FormData(designer).forEach((v, k) => { if (k !== '_csrf' && k !== 't') q.append(k, v); });
      // marco nuevo en vez de cambiar src: se pinta siempre y no llena el historial del botón «Atrás»
      const n = frame.cloneNode();
      n.src = 'index.php?p=themes&a=preview&t=~preview&' + q.toString();
      frame.replaceWith(n); frame = n;
    };
    designer.addEventListener('input', e => {
      if (e.target.type === 'color') { const c = e.target.parentNode.querySelector('code'); if (c) c.textContent = e.target.value; }
      if (e.target.name === 'accent') { const box = designer.querySelector('input[type=checkbox][name=accent_custom]'); if (box) box.checked = true; }
      clearTimeout(timer); timer = setTimeout(refresh, 300);
    });
    designer.addEventListener('change', () => { clearTimeout(timer); timer = setTimeout(refresh, 150); });
  }

  /* Aviso por correo de las respuestas: muestra solo los campos que aplican */
  const nm = $('[data-notifymode]');
  if (nm) {
    const upd = () => {
      $('[data-notifymax]').hidden = nm.value !== 'low';
      $$('[data-notifyto]').forEach(x => { x.hidden = nm.value === ''; });
    };
    nm.addEventListener('change', upd); upd();
  }

  /* ---------- Diseñador de encuestas: pestañas, preguntas plegables, tipos, condiciones y vista previa en directo ---------- */
  const sfEd = document.querySelector('[data-sf-editor]');
  if (sfEd) {
    const qs = sfEd.querySelector('#questions');
    let next = 1000;
    const cards = () => Array.from(qs.querySelectorAll('[data-q]'));
    /* Pestañas (sin JavaScript se ven todas) */
    const tabs = Array.from(sfEd.querySelectorAll('[data-tab]'));
    const showTab = k => {
      tabs.forEach(t => t.classList.toggle('on', t.dataset.tab === k));
      sfEd.querySelectorAll('[data-panel]').forEach(p => { p.hidden = p.dataset.panel !== k; });
    };
    tabs.forEach(t => t.addEventListener('click', () => showTab(t.dataset.tab)));
    showTab('q');
    /* Una pregunta: lo que se ve según el tipo y el resumen de la línea plegada */
    const refresh = card => {
      const sel = card.querySelector('[data-qtype]'), t = sel.value, opt = sel.selectedOptions[0];
      card.querySelectorAll('[data-show]').forEach(el => { el.hidden = el.dataset.show.split(' ').indexOf(t) < 0; });
      card.querySelectorAll('[data-hide]').forEach(el => { el.hidden = el.dataset.hide.split(' ').indexOf(t) >= 0; });
      card.querySelector('[data-label-q]').textContent = t === 'section' ? 'Título de la sección' : 'Pregunta';
      const ol = card.querySelector('[data-opts-label]');
      if (ol) ol.textContent = t === 'matrix' ? 'Columnas: la escala de cada fila (una por línea)' : (t === 'rank' ? 'Elementos a ordenar (uno por línea)' : 'Opciones (una por línea)');
      card.querySelector('[data-qic]').textContent = opt ? opt.dataset.ic : '';
      card.querySelector('[data-qty]').textContent = opt ? opt.textContent.replace(/^\S+\s/, '') : '';
      const lab = card.querySelector('[data-qlabel]').value.trim();
      card.querySelector('[data-qlab]').innerHTML = lab ? '' : '<i>Sin texto</i>';
      if (lab) card.querySelector('[data-qlab]').textContent = lab;
      card.querySelector('[data-qreq]').hidden = !(card.querySelector('[data-qrequired]').checked && t !== 'section');
      const on = card.querySelector('[data-cond-on]').checked;
      card.querySelector('[data-cond-box]').hidden = !on;
      card.querySelector('[data-qcondb]').hidden = !(on && card.querySelector('[data-cond-ref]').value);
    };
    /* Números y lista de preguntas anteriores en cada condición */
    const renumber = () => {
      const list = cards();
      let n = 0;
      list.forEach((c, i) => {
        const t = c.querySelector('[data-qtype]').value;
        c.querySelector('.qn').textContent = t === 'section' ? '§' : ++n;
        const sel = c.querySelector('[data-cond-ref]'), cur = sel.value || sel.dataset.cur || '';
        sel.innerHTML = '<option value="">la pregunta…</option>';
        let m = 0;
        list.slice(0, i).forEach(p => {
          const pt = p.querySelector('[data-qtype]').value;
          if (pt === 'section') return;
          m++;
          const o = document.createElement('option');
          o.value = p.dataset.i;
          o.textContent = m + '. ' + (p.querySelector('[data-qlabel]').value.trim() || 'Sin texto').slice(0, 60);
          if (o.value === cur) o.selected = true;
          sel.appendChild(o);
        });
        sel.dataset.cur = sel.value;
      });
      const qc = sfEd.querySelector('[data-qcount]');
      if (qc) qc.textContent = list.filter(c => c.querySelector('[data-qtype]').value !== 'section').length;
    };
    /* Vista previa en directo: se envía el formulario a la vista previa (sin guardar) dentro del iframe */
    const frame = sfEd.querySelector('[data-pv-frame]');
    let pvTimer = 0;
    const preview = () => {
      if (!frame) return;
      cards().forEach(c => { if (!c.querySelector('[data-cond-on]').checked) c.querySelector('[data-cond-ref]').value = ''; });
      const action = sfEd.getAttribute('action'), target = sfEd.getAttribute('target');
      sfEd.setAttribute('action', sfEd.dataset.preview);
      sfEd.setAttribute('target', frame.name);
      HTMLFormElement.prototype.submit.call(sfEd);
      sfEd.setAttribute('action', action);
      if (target) sfEd.setAttribute('target', target); else sfEd.removeAttribute('target');
    };
    const later = () => { clearTimeout(pvTimer); pvTimer = setTimeout(preview, 500); };
    sfEd.querySelectorAll('[data-pv]').forEach(a => a.addEventListener('click', e => {
      e.preventDefault();
      sfEd.querySelectorAll('[data-pv]').forEach(x => x.classList.toggle('on', x === a));
      sfEd.querySelector('[data-pv-lang]').value = a.dataset.pv;
      preview();
    }));
    /* Añadir, duplicar, quitar y ordenar */
    const add = (type, after) => {
      const d = document.createElement('div');
      d.innerHTML = document.getElementById('qtpl').innerHTML.replace(/__I__/g, String(next++));
      const card = d.firstElementChild;
      if (after) after.after(card); else qs.appendChild(card);
      if (type) card.querySelector('[data-qtype]').value = type;
      cards().forEach(c => { if (c !== card) c.open = false; });
      card.open = true;
      refresh(card); renumber(); later();
      card.scrollIntoView({ block: 'center', behavior: 'smooth' });
      card.querySelector('[data-qlabel]').focus({ preventScroll: true });
      return card;
    };
    sfEd.querySelectorAll('[data-add]').forEach(b => b.addEventListener('click', () => add(b.dataset.add)));
    qs.addEventListener('click', e => {
      const card = e.target.closest('[data-q]');
      if (!card) return;
      const b = e.target.closest('button');
      if (!b) return;
      if (b.hasAttribute('data-del')) {
        if (cards().length > 1 && confirm('¿Quitar esta pregunta? Sus respuestas se borrarán al guardar.')) card.remove();
      } else if (b.hasAttribute('data-up') && card.previousElementSibling) qs.insertBefore(card, card.previousElementSibling);
      else if (b.hasAttribute('data-down') && card.nextElementSibling) qs.insertBefore(card.nextElementSibling, card);
      else if (b.hasAttribute('data-dup')) {
        const copy = add(card.querySelector('[data-qtype]').value, card);
        card.querySelectorAll('input, select, textarea').forEach(src => {
          const m = /^q\[[^\]]+\]\[(.+)\]$/.exec(src.name || '');
          if (!m || m[1] === 'id') return;
          const dst = copy.querySelector('[name$="[' + m[1] + ']"]');
          if (!dst) return;
          if (src.type === 'checkbox') dst.checked = src.checked; else dst.value = src.value;
        });
        copy.querySelector('[data-cond-on]').checked = card.querySelector('[data-cond-on]').checked;
        refresh(copy);
      } else return;
      renumber(); later();
    });
    /* Arrastrar por el asa ⋮⋮ */
    let drag = null;
    qs.addEventListener('dragstart', e => {
      if (!e.target.classList || !e.target.classList.contains('qgrip')) return;
      drag = e.target.closest('[data-q]');
      drag.classList.add('dragging');
      e.dataTransfer.effectAllowed = 'move';
      e.dataTransfer.setData('text/plain', '');
    });
    qs.addEventListener('dragover', e => {
      if (!drag) return;
      e.preventDefault();
      const over = e.target.closest('[data-q]');
      if (!over || over === drag) return;
      const r = over.getBoundingClientRect();
      qs.insertBefore(drag, e.clientY < r.top + r.height / 2 ? over : over.nextElementSibling);
    });
    qs.addEventListener('dragend', () => { if (drag) { drag.classList.remove('dragging'); drag = null; renumber(); later(); } });
    /* Cambios: resumen, números, condiciones y vista previa */
    sfEd.addEventListener('input', e => { const c = e.target.closest('[data-q]'); if (c) refresh(c); if (e.target.matches('[data-qlabel]')) renumber(); later(); });
    sfEd.addEventListener('change', e => {
      const c = e.target.closest('[data-q]');
      if (c) { refresh(c); if (e.target.matches('[data-qtype]')) renumber(); }
      if (e.target.matches('[data-cond-on]') && !e.target.checked) c.querySelector('[data-cond-ref]').value = '';
      if (e.target.matches('[data-active]')) {
        const pill = sfEd.querySelector('[data-status-pill]');
        pill.textContent = e.target.checked ? 'Abierta' : 'Cerrada';
        pill.className = 'pill ' + (e.target.checked ? 'subscribed' : 'unsubscribed');
      }
      later();
    });
    /* Al guardar: las condiciones desmarcadas no se envían */
    sfEd.addEventListener('submit', () => cards().forEach(c => { if (!c.querySelector('[data-cond-on]').checked) c.querySelector('[data-cond-ref]').value = ''; }));
    cards().forEach(refresh);
    renumber();
    preview();
  }

  /* ---------- Progreso del envío ---------- */
  const pg = $('#progress');
  if (pg) {
    const total = +pg.dataset.total, msg = $('#pmsg');
    const paint = s => {
      const sent = s.sent || 0, failed = s.failed || 0, skipped = s.skipped || 0;
      const pending = (s.pending || 0) + (s.sending || 0);
      $('[data-k=sent]', pg).textContent = sent;
      $('[data-k=failed]', pg).textContent = failed;
      $('[data-k=pending]', pg).textContent = pending;
      $('.fill', pg).style.width = (total ? (sent + failed + skipped) / total * 100 : 100) + '%';
      return pending;
    };
    let errors = 0;
    const step = async () => {
      try {
        const r = await fetch('index.php?p=emails&a=process&send=' + pg.dataset.send, { method: 'POST', headers: { 'X-CSRF': window.CSRF } });
        const j = await r.json();
        const pending = paint(j.stats || {});
        if (!pending) { msg.textContent = 'Envío terminado.'; if (j.stats.failed) setTimeout(() => location.reload(), 600); return; }
        if (j.limited) { msg.textContent = 'Se ha alcanzado el límite de envíos por hora. El resto continuará automáticamente (con esta página abierta o mediante la tarea programada).'; return setTimeout(step, 60000); }
        if (j.sent === 0 && j.failed > 0) {
          msg.textContent = 'El servidor de correo está rechazando los envíos: ' + (j.error || '') + ' Revise los Ajustes y recargue esta página para reintentar los pendientes.';
          return;
        }
        errors = 0; setTimeout(step, 400);
      } catch (e) {
        if (++errors > 5) { msg.textContent = 'Se ha perdido la conexión. Recargue la página para continuar.'; return; }
        setTimeout(step, 3000);
      }
    };
    step();
  }
})();
/* Listados en el móvil (table.tbl-compact): cada fila en dos o tres líneas, con la etiqueta de cada dato en línea */
(function () {
  if (!window.matchMedia || !window.matchMedia('(max-width: 640px), (pointer: coarse) and (max-height: 500px)').matches) return;
  document.querySelectorAll('table.tbl-compact').forEach(function (t) {
    var ths = t.tHead ? Array.prototype.slice.call(t.tHead.rows[0].cells) : [];
    var names = ths.map(function (th) { return th.textContent.trim(); });
    var firstCol = ths.findIndex(function (th) { return th.classList.contains('m-first'); });
    Array.prototype.forEach.call(t.tBodies, function (tb) {
      Array.prototype.forEach.call(tb.rows, function (tr) {
        var col = 0, done = false;
        Array.prototype.forEach.call(tr.cells, function (td) {
          var single = tr.cells.length === 1;
          var name = single ? '' : (names[col] || '');
          var i = col;
          col += td.colSpan || 1;
          td.setAttribute('data-label', name);
          var empty = !td.textContent.trim() && !td.querySelector('input,select,img,svg,button,a');
          var chk = td.querySelector('input[type=checkbox]') && !td.textContent.trim();
          td.classList.toggle('blank', empty);
          td.classList.toggle('chk', !!chk || td.classList.contains('chk'));
          td.classList.toggle('nolabel', name === '' || !!chk);
          if (single || (!done && !empty && !chk && (firstCol < 0 || i === firstCol))) { td.classList.add('first', 'nolabel'); done = true; }
        });
      });
    });
    t.classList.add('m-cmp');
  });
})();

(function () {
  'use strict';
  // Etiquetas con un clic (ficha de contacto): todas las etiquetas como chips, las más usadas primero.
  // Clic: el contacto tiene la etiqueta. Clic derecho o mantener pulsado: se dio de baja de ese listado.
  // Los campos de texto «tags» y «unsub_tags» se siguen enviando igual (se ocultan y se rellenan desde aquí).
  document.querySelectorAll('[data-tagpick]').forEach(function (box) {
    var form = box.closest('form');
    var tIn = form && form.querySelector('[name="tags"]'), uIn = form && form.querySelector('[name="unsub_tags"]');
    if (!tIn) return;
    var all = [];
    try { all = JSON.parse(box.getAttribute('data-all') || '[]'); } catch (e) {}
    var txt = function (k, d) { return box.getAttribute('data-t-' + k) || d; };
    var split = function (v) { return String(v || '').split(/[,;|]/).map(function (s) { return s.trim().toLowerCase(); }).filter(Boolean); };
    var on = {}, off = {}, count = {};
    split(tIn.value).forEach(function (t) { on[t] = 1; });
    if (uIn) split(uIn.value).forEach(function (t) { off[t] = 1; });
    all.forEach(function (a) { count[String(a[0]).toLowerCase()] = +a[1] || 0; });
    Object.keys(on).concat(Object.keys(off)).forEach(function (t) { if (!(t in count)) count[t] = 0; });
    [tIn, uIn].forEach(function (i) { // los campos de texto quedan en el formulario, ocultos
      if (!i) return;
      var w = i.closest('.field') || i.closest('label');
      if (w) w.hidden = true;
    });
    var chips = document.createElement('div');
    chips.className = 'tagpick-chips';
    var hint = document.createElement('p');
    hint.className = 'tagpick-hint';
    hint.textContent = txt('hint', 'Pulsa una etiqueta para añadirla o quitarla. Clic derecho o mantener pulsado: se dio de baja de ese listado.');
    box.appendChild(chips);
    box.appendChild(hint);

    function sync() {
      tIn.value = Object.keys(on).join(', ');
      if (uIn) uIn.value = Object.keys(off).join(', ');
    }
    function paint(b, t) {
      b.className = 'tagpick-chip' + (off[t] ? ' off' : (on[t] ? ' on' : ''));
      b.setAttribute('aria-pressed', on[t] || off[t] ? 'true' : 'false');
      b.title = off[t] ? txt('off', 'Se dio de baja de este listado: no recibe sus envíos') : '';
    }
    function chip(t) {
      var b = document.createElement('button');
      b.type = 'button';
      b.appendChild(document.createTextNode(t));
      var n = document.createElement('i');
      n.textContent = count[t] ? String(count[t]) : txt('new', 'nueva');
      b.appendChild(n);
      var longPress = false, timer = 0;
      function baja() { // marcar o quitar la baja de este listado (sin quitar la etiqueta)
        if (off[t]) { delete off[t]; } else { off[t] = 1; on[t] = 1; }
        paint(b, t);
        sync();
      }
      b.addEventListener('click', function () {
        if (longPress) { longPress = false; return; }
        if (off[t]) { delete off[t]; on[t] = 1; } else if (on[t]) { delete on[t]; } else { on[t] = 1; }
        paint(b, t);
        sync();
      });
      b.addEventListener('contextmenu', function (e) { e.preventDefault(); baja(); });
      b.addEventListener('pointerdown', function (e) {
        if (e.pointerType === 'mouse') return; // con ratón: clic derecho
        timer = setTimeout(function () { longPress = true; baja(); }, 550);
      });
      ['pointerup', 'pointerleave', 'pointercancel'].forEach(function (ev) { b.addEventListener(ev, function () { clearTimeout(timer); }); });
      paint(b, t);
      return b;
    }
    Object.keys(count).sort(function (a, b) { return count[b] - count[a] || a.localeCompare(b); }).forEach(function (t) { chips.appendChild(chip(t)); });

    // + nueva etiqueta
    var add = document.createElement('button');
    add.type = 'button';
    add.className = 'tagpick-add';
    add.textContent = txt('add', '+ nueva etiqueta');
    chips.appendChild(add);
    add.addEventListener('click', function () {
      var i = document.createElement('input');
      i.className = 'tagpick-input';
      i.maxLength = 60;
      i.placeholder = txt('placeholder', 'nombre de la etiqueta');
      chips.insertBefore(i, add);
      add.hidden = true;
      i.focus();
      var done = function (keep) {
        var t = keep ? split(i.value)[0] : '';
        i.remove();
        add.hidden = false;
        if (!t) return;
        if (!(t in count)) {
          count[t] = 0;
          chips.insertBefore(chip(t), add);
        }
        on[t] = 1;
        delete off[t];
        chips.querySelectorAll('.tagpick-chip').forEach(function (b) { if (b.firstChild.nodeValue === t) paint(b, t); });
        sync();
      };
      i.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') { e.preventDefault(); done(true); }
        if (e.key === 'Escape') { e.preventDefault(); done(false); }
      });
      i.addEventListener('blur', function () { if (i.isConnected) done(true); });
    });
  });
})();
