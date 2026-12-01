/**
 * Expediente documental — UI compartida (mi expediente, requisitos, consulta).
 */
const hayExpediente = (function () {
  function msg(el, text, ok) {
    if (!el) return;
    el.textContent = text;
    el.style.display = text ? 'block' : 'none';
    el.className = 'catalog-alert ' + (ok ? 'catalog-alert--ok' : 'catalog-alert--err');
  }

  function estadoKey(est) {
    if (!est) return 'vacio';
    if (est === 'pendiente' || est === 'aprobado' || est === 'rechazado' || est === 'exento') {
      return est;
    }
    return 'vacio';
  }

  function estadoIcon(est, asClass) {
    const key = estadoKey(est);
    const icons = {
      vacio: { icon: 'fa-file', title: 'Pendiente de subir' },
      pendiente: { icon: 'fa-clock', title: 'En revisión' },
      aprobado: { icon: 'fa-check-circle', title: 'Aceptado' },
      rechazado: { icon: 'fa-times-circle', title: 'No aceptado' },
      exento: { icon: 'fa-minus-circle', title: 'Exento' },
    };
    const meta = icons[key] || icons.vacio;
    const cls = asClass || ('exp-estado-icon exp-estado-icon--' + key);
    return `<span class="${cls}" title="${meta.title}" aria-label="${meta.title}"><i class="fas ${meta.icon}"></i></span>`;
  }

  function escapeHtml(s) {
    return String(s || '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function renderItemsMi(container, items, stream) {
    if (!items.length) {
      container.innerHTML = '<p class="exp-mi-empty">No hay documentos requeridos para este perfil.</p>';
      return;
    }
    let html = '<div class="exp-mi-list">';
    items.forEach(({ requisito: r, entrega: e, id_hay_area: idHayArea }) => {
      const idEnt = e ? e.id_entrega : 0;
      const est = e ? e.estado : '';
      const key = estadoKey(est);
      const ver = idEnt && e.ruta
        ? `<a class="exp-mi-row__link" href="${stream}?id=${idEnt}" target="_blank" rel="noopener">Ver archivo</a>`
        : '';
      const idArea = idHayArea || 0;
      const showUpload = key !== 'aprobado';
      let actions = '';
      if (ver) actions += ver;
      if (showUpload) {
        actions += `<form class="exp-upload-form" data-req="${r.id_requisito}" data-area="${idArea}">
          <input type="file" name="archivo" accept=".pdf,.jpg,.jpeg,.png,.webp" required>
          <button type="submit" class="secondary">${idEnt ? 'Reemplazar' : 'Subir'}</button>
        </form>`;
      }
      const desc = (r.descripcion || '').trim();
      const reject = e && e.comentario_rechazo
        ? `<p class="exp-mi-row__reject">${escapeHtml(e.comentario_rechazo)}</p>`
        : '';
      html += `<article class="exp-mi-row">
        <div class="exp-mi-row__status exp-mi-row__status--${key}">${estadoIcon(est, 'exp-mi-status-ico')}</div>
        <div class="exp-mi-row__body">
          <h3 class="exp-mi-row__title">${escapeHtml(r.nombre || '')}</h3>
          ${desc ? `<p class="exp-mi-row__desc">${escapeHtml(desc)}</p>` : ''}
          ${reject}
        </div>
        <div class="exp-mi-row__actions">${actions}</div>
      </article>`;
    });
    html += '</div>';
    container.innerHTML = html;
  }

  function renderItems(container, items, stream, opts) {
    opts = opts || {};
    if (opts.upload && !opts.eval) {
      renderItemsMi(container, items, stream);
      return;
    }
    if (!items.length) {
      container.innerHTML = '<p class="exp-mi-empty">No hay documentos requeridos para este perfil.</p>';
      return;
    }
    const showPuntaje = !!opts.eval;
    let html = '<table class="catalog-table"><thead><tr><th>Documento</th><th>Estado</th>'
      + (showPuntaje ? '<th>Puntaje</th>' : '')
      + '<th>Archivo</th><th>Acciones</th></tr></thead><tbody>';
    items.forEach(({ requisito: r, entrega: e, id_hay_area: idHayArea }) => {
      const idEnt = e ? e.id_entrega : 0;
      const est = e ? e.estado : '';
      const punt = e && e.puntaje != null ? e.puntaje : '—';
      const ver = idEnt && e.ruta
        ? `<a href="${stream}?id=${idEnt}" target="_blank" rel="noopener">Ver</a>`
        : '—';
      let acc = '';
      if (opts.upload) {
        const idArea = idHayArea || 0;
        acc += `<form class="exp-upload-form" data-req="${r.id_requisito}" data-area="${idArea}" style="display:inline;">
          <input type="file" name="archivo" accept=".pdf,.jpg,.jpeg,.png,.webp" required style="max-width:160px;">
          <button type="submit" class="secondary">Subir</button>
        </form>`;
      }
      if (opts.eval && idEnt) {
        acc += `<button type="button" class="primary exp-eval-btn" data-id="${idEnt}" data-est="aprobado">Aprobar</button>`;
        acc += `<button type="button" class="secondary exp-eval-btn" data-id="${idEnt}" data-est="rechazado">Rechazar</button>`;
        acc += `<button type="button" class="secondary exp-sync-btn" data-id="${idEnt}">Sync Moodle</button>`;
      }
      if (e && e.comentario_rechazo) {
        acc += `<p style="font-size:12px;color:#a00;margin:4px 0 0;">${escapeHtml(e.comentario_rechazo)}</p>`;
      }
      html += `<tr>
        <td><strong>${escapeHtml(r.nombre)}</strong><br><small>${escapeHtml(r.descripcion || '')}</small></td>
        <td>${estadoIcon(est)}</td>
        ${showPuntaje ? `<td>${punt}${e && e.origen_puntaje ? ' (' + escapeHtml(e.origen_puntaje) + ')' : ''}</td>` : ''}
        <td>${ver}</td>
        <td>${acc}</td>
      </tr>`;
    });
    html += '</tbody></table>';
    container.innerHTML = html;
  }

  async function postForm(api, fd) {
    const res = await fetch(api, { method: 'POST', body: fd, credentials: 'same-origin' });
    return res.json();
  }

  function initMi(cfg) {
    const lista = document.getElementById('exp-mi-lista');
    const sel = document.getElementById('exp-mi-entidad');
    const msgEl = document.getElementById('exp-mi-msg');

    async function load() {
      if (!sel || !lista) return;
      const [tipo, id] = sel.value.split(':');
      const url = `${cfg.api}?action=list_mine&tipo_entidad=${encodeURIComponent(tipo)}&id_entidad=${encodeURIComponent(id)}`;
      try {
        const data = await fetch(url, { credentials: 'same-origin' }).then((r) => r.json());
        if (data.status !== 'ok' || !data.expedientes || !data.expedientes[0]) {
          msg(msgEl, data.message || 'No se pudo cargar', false);
          lista.innerHTML = '';
          return;
        }
        renderItems(lista, data.expedientes[0].items || [], cfg.stream, { upload: true });
        lista.querySelectorAll('.exp-upload-form').forEach((form) => {
          form.addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const fd = new FormData(form);
            fd.append('action', 'upload');
            fd.append('id_requisito', form.dataset.req);
            fd.append('id_hay_area', form.dataset.area || '0');
            fd.append('tipo_entidad', tipo);
            fd.append('id_entidad', id);
            const d = await postForm(cfg.api, fd);
            msg(msgEl, d.message, d.status === 'ok');
            if (d.status === 'ok') load();
          });
        });
      } catch (err) {
        msg(msgEl, 'No se pudo mostrar el expediente. Recargue la página.', false);
        lista.innerHTML = '';
      }
    }

    sel?.addEventListener('change', load);
    load();
  }

  function initRequisitos(cfg) {
    const dlg = document.getElementById('exp-req-dialog');
    const form = document.getElementById('exp-req-form');
    const msgEl = document.getElementById('exp-req-msg');
    const page = cfg.page || 1;
    const perPage = cfg.perPage || 25;

    function goPage(p) {
      if (typeof cargarSeccion === 'function') {
        cargarSeccion('expediente_requisitos', 'page=' + p + '&per_page=' + perPage);
      }
    }

    document.getElementById('exp-req-nuevo')?.addEventListener('click', () => {
      form.reset();
      document.getElementById('exp-req-id').value = '0';
      document.getElementById('exp-req-titulo').textContent = 'Nuevo requisito';
      document.getElementById('exp-req-oblig').checked = true;
      document.getElementById('exp-req-activo').checked = true;
      dlg.showModal();
    });

    document.getElementById('exp-req-cancel')?.addEventListener('click', () => dlg.close());

    document.getElementById('exp-req-prev')?.addEventListener('click', (ev) => {
      const p = parseInt(ev.currentTarget.dataset.page || '1', 10);
      goPage(p);
    });
    document.getElementById('exp-req-next')?.addEventListener('click', (ev) => {
      const p = parseInt(ev.currentTarget.dataset.page || '1', 10);
      goPage(p);
    });

    document.querySelectorAll('.exp-req-edit').forEach((btn) => {
      btn.addEventListener('click', () => {
        const r = JSON.parse(btn.dataset.row);
        document.getElementById('exp-req-id').value = r.id_requisito;
        document.getElementById('exp-req-clave').value = r.clave;
        document.getElementById('exp-req-nombre').value = r.nombre;
        document.getElementById('exp-req-desc').value = r.descripcion || '';
        document.getElementById('exp-req-cat').value = r.categoria;
        document.getElementById('exp-req-tipo').value = r.tipo_verificacion;
        document.getElementById('exp-req-moodle').value = r.moodle_course_id || '';
        document.getElementById('exp-req-umbral').value = r.umbral_aprobacion || 70;
        document.getElementById('exp-req-orden').value = r.orden || 100;
        let roles = r.roles_json;
        if (roles && typeof roles === 'string') {
          try { roles = JSON.parse(roles); } catch (_) { roles = []; }
        }
        document.getElementById('exp-req-roles').value = Array.isArray(roles) ? roles.join(',') : '';
        document.getElementById('exp-req-oblig').checked = !!+r.obligatorio;
        document.getElementById('exp-req-activo').checked = !!+r.activo;
        document.getElementById('exp-req-titulo').textContent = 'Editar requisito';
        dlg.showModal();
      });
    });

    form?.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const fd = new FormData(form);
      if (!document.getElementById('exp-req-oblig').checked) fd.set('obligatorio', '0');
      if (!document.getElementById('exp-req-activo').checked) fd.set('activo', '0');
      const d = await postForm(cfg.api, fd);
      msg(msgEl, d.message, d.status === 'ok');
      if (d.status === 'ok' && typeof cargarSeccion === 'function') {
        cargarSeccion('expediente_requisitos', 'page=' + page + '&per_page=' + perPage);
      }
    });
  }

  function initConsulta(cfg) {
    const resBox = document.getElementById('exp-cons-resultados');
    const det = document.getElementById('exp-cons-detalle');
    const msgEl = document.getElementById('exp-cons-msg');
    const tipoIn = document.getElementById('exp-cons-tipo');
    const idIn = document.getElementById('exp-cons-id');

    async function loadDetalle(tipo, id) {
      if (!tipo || !id) return;
      const url = `${cfg.api}?action=consulta&tipo_entidad=${encodeURIComponent(tipo)}&id_entidad=${id}`;
      const data = await fetch(url, { credentials: 'same-origin' }).then((r) => r.json());
      if (data.status !== 'ok') {
        msg(msgEl, data.message, false);
        return;
      }
      renderItems(det, data.items, cfg.stream, { eval: cfg.puedeEvaluar });
      bindEvalActions();
    }

    function bindEvalActions() {
      det.querySelectorAll('.exp-eval-btn').forEach((btn) => {
        btn.addEventListener('click', async () => {
          const est = btn.dataset.est;
          let puntaje = null;
          let com = '';
          if (est === 'aprobado') {
            const p = prompt('Puntaje a registrar (opcional, ej. 85):');
            if (p !== null && p.trim() !== '') puntaje = parseFloat(p);
          } else {
            com = prompt('Motivo del rechazo (se inscribirá en examen Moodle si está configurado):') || '';
          }
          const fd = new FormData();
          fd.append('action', 'evaluar');
          fd.append('id_entrega', btn.dataset.id);
          fd.append('estado', est);
          if (puntaje != null) fd.append('puntaje', String(puntaje));
          if (est === 'rechazado') fd.append('comentario', com || '');
          const d = await postForm(cfg.api, fd);
          msg(msgEl, d.message, d.status === 'ok');
          if (d.status === 'ok') loadDetalle(tipoIn.value, idIn.value);
        });
      });
      det.querySelectorAll('.exp-sync-btn').forEach((btn) => {
        btn.addEventListener('click', async () => {
          const fd = new FormData();
          fd.append('action', 'sync_moodle');
          fd.append('id_entrega', btn.dataset.id);
          const d = await postForm(cfg.api, fd);
          msg(msgEl, d.message, d.status === 'ok');
          if (d.status === 'ok') loadDetalle(tipoIn.value, idIn.value);
        });
      });
    }

    document.getElementById('exp-cons-buscar')?.addEventListener('click', async () => {
      const q = document.getElementById('exp-cons-q')?.value.trim();
      if (!q) return;
      const data = await fetch(`${cfg.api}?action=buscar&q=${encodeURIComponent(q)}`, { credentials: 'same-origin' }).then((r) => r.json());
      if (!data.results || !data.results.length) {
        resBox.innerHTML = '<p>No hay resultados.</p>';
        return;
      }
      resBox.innerHTML = data.results.map((r) =>
        `<button type="button" class="secondary exp-pick" data-tipo="${r.tipo}" data-id="${r.id}" style="margin:4px;">${r.label}</button>`
      ).join('');
      resBox.querySelectorAll('.exp-pick').forEach((b) => {
        b.addEventListener('click', () => {
          tipoIn.value = b.dataset.tipo;
          idIn.value = b.dataset.id;
          loadDetalle(b.dataset.tipo, b.dataset.id);
        });
      });
    });

    if (tipoIn.value && idIn.value) {
      loadDetalle(tipoIn.value, idIn.value);
    }
  }

  return { initMi, initRequisitos, initConsulta };
})();
