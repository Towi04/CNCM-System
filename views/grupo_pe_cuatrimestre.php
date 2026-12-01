<?php
require_once __DIR__ . '/../config.php';
$idGrupo = (int) ($_GET['id_grupo'] ?? 0);
if (!pe_escolarizada_puede_gestionar()) {
    echo '<div class="alert">Sin permiso para gestionar PE.</div>';
    return;
}
$g = pe_escolarizada_cargar_grupo($pdo, $idGrupo);
if (!$g || !pe_escolarizada_grupo_es_pe($g)) {
    echo '<div class="alert">Grupo no encontrado o no es preparatoria escolarizada.</div>';
    echo '<p><button type="button" class="secondary" onclick="cargarSeccion(\'grupos\')">Volver</button></p>';
    return;
}
pe_escolarizada_ensure_schema($pdo);
?>
<link rel="stylesheet" href="css/admin_catalogo.css">
<div class="catalog-wrap">
  <div class="catalog-header">
    <h2><i class="fas fa-graduation-cap"></i> PE — <?php echo htmlspecialchars((string) $g['clave']); ?></h2>
    <button type="button" class="secondary" onclick="cargarSeccion('grupos')">Volver a grupos</button>
  </div>

  <p style="color:#555;max-width:820px;">
    El grupo se mantiene en cuatrimestres <strong>1–4</strong>. Al avanzar se reinicia la inscripción
    para cobro. En <strong>5º</strong> elija bachillerato o divida el grupo en
    <code>-Q</code> / <code>-E</code> / <code>-F</code> / <code>-H</code>.
  </p>

  <div id="pe-msg" class="catalog-alert" style="display:none;"></div>

  <div class="catalog-toolbar" style="gap:12px;flex-wrap:wrap;align-items:end;">
    <div class="field">
      <label>Cuatrimestre actual</label>
      <div id="pe-cuat-label" style="font-size:1.25rem;font-weight:600;">—</div>
    </div>
    <div class="field">
      <label>Bachillerato</label>
      <div id="pe-bach-label">—</div>
    </div>
    <div class="field">
      <label>Periodo inscripción</label>
      <code id="pe-periodo">—</code>
    </div>
    <button type="button" class="secondary" id="btn-pe-init">Inicializar / sincronizar malla</button>
    <button type="button" class="primary" id="btn-pe-avanzar">Avanzar cuatrimestre</button>
  </div>

  <div id="pe-avanzar-extra" style="display:none;margin:8px 0 16px;">
    <label>Bachillerato (obligatorio al pasar a 5º si el grupo no se divide)</label>
    <select id="pe-bach-sel">
      <option value="">— Elegir —</option>
    </select>
  </div>

  <h3>Materias del cuatrimestre</h3>
  <ul id="pe-malla" style="columns:2;max-width:720px;"></ul>

  <h3 style="margin-top:24px;">Alumnos del grupo</h3>
  <div style="overflow:auto;">
    <table class="catalog-table" id="pe-alumnos">
      <thead>
        <tr>
          <th></th>
          <th>Alumno</th>
          <th>Control</th>
          <th>Cuat.</th>
          <th>Insc. cubierta</th>
          <th>Bach.</th>
        </tr>
      </thead>
      <tbody></tbody>
    </table>
  </div>

  <details open style="margin-top:20px;padding:12px;border:1px solid #ddd;border-radius:8px;">
    <summary><strong>Dividir por bachillerato (5º–6º)</strong></summary>
    <p style="color:#666;">Marque alumnos y cree el grupo hijo (ej. <?php echo htmlspecialchars((string) $g['clave']); ?>-Q).</p>
    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:end;">
      <div class="field">
        <label>Bachillerato</label>
        <select id="pe-div-bach"></select>
      </div>
      <div class="field">
        <label>Cuatrimestre destino</label>
        <select id="pe-div-cuat">
          <option value="5">5</option>
          <option value="6">6</option>
        </select>
      </div>
      <button type="button" class="primary" id="btn-pe-dividir">Crear / mover a grupo bachillerato</button>
    </div>
    <div id="pe-hijos" style="margin-top:12px;color:#444;"></div>
  </details>

  <h3 style="margin-top:24px;">Historial de avances</h3>
  <ul id="pe-hist" style="color:#555;"></ul>
</div>

<script>
(function () {
  const idGrupo = <?php echo (int) $idGrupo; ?>;
  const api = 'php/pe_escolarizada_api.php';
  const msg = document.getElementById('pe-msg');
  let ctx = null;

  function show(t, ok) {
    msg.style.display = 'block';
    msg.className = 'catalog-alert catalog-alert--' + (ok ? 'ok' : 'error');
    msg.textContent = t;
  }

  function esc(s) {
    const d = document.createElement('div');
    d.textContent = s == null ? '' : String(s);
    return d.innerHTML;
  }

  function fillBachSelects(list) {
    ['pe-bach-sel', 'pe-div-bach'].forEach((id) => {
      const sel = document.getElementById(id);
      const keep = sel.value;
      sel.innerHTML = id === 'pe-bach-sel'
        ? '<option value="">— Elegir —</option>'
        : '';
      (list || []).forEach((b) => {
        const o = document.createElement('option');
        o.value = b.codigo;
        o.textContent = b.codigo + ' — ' + b.nombre;
        sel.appendChild(o);
      });
      if (keep) sel.value = keep;
    });
  }

  function render(d) {
    ctx = d;
    const g = d.grupo || {};
    document.getElementById('pe-cuat-label').textContent = (g.pe_cuatrimestre || 1) + 'º';
    const bachNom = ((d.bachilleratos || []).find((b) => b.codigo === g.pe_bachillerato) || {}).nombre;
    document.getElementById('pe-bach-label').textContent = g.pe_bachillerato
      ? (g.pe_bachillerato + ' — ' + (bachNom || g.pe_bachillerato))
      : 'Tronco común';
    document.getElementById('pe-periodo').textContent = g.periodo_inscripcion || '—';
    document.getElementById('pe-avanzar-extra').style.display =
      (g.pe_cuatrimestre || 1) >= 4 && !g.pe_bachillerato ? 'block' : 'none';

    fillBachSelects(d.bachilleratos || []);

    const ul = document.getElementById('pe-malla');
    ul.innerHTML = '';
    (d.malla || []).forEach((m) => {
      const li = document.createElement('li');
      li.textContent = m.materia_nombre + (m.horas_semana ? ' (' + m.horas_semana + ' h)' : '');
      ul.appendChild(li);
    });
    if (!(d.malla || []).length) {
      ul.innerHTML = '<li style="color:#888;">Sin malla para este cuatrimestre/bachillerato.</li>';
    }

    const tb = document.querySelector('#pe-alumnos tbody');
    tb.innerHTML = '';
    (d.alumnos || []).forEach((a) => {
      const tr = document.createElement('tr');
      tr.innerHTML =
        '<td><input type="checkbox" class="pe-al" value="' + a.id_alumno + '"></td>' +
        '<td>' + esc(a.nombre_completo) + '</td>' +
        '<td>' + esc(a.numero_control) + '</td>' +
        '<td>' + esc(a.cuatrimestre_actual || g.pe_cuatrimestre) + '</td>' +
        '<td>' + (String(a.inscripcion_cubierta) === '1' ? 'Sí' : 'No') + '</td>' +
        '<td>' + esc(a.pe_bachillerato || '—') + '</td>';
      tb.appendChild(tr);
    });
    if (!(d.alumnos || []).length) {
      tb.innerHTML = '<tr><td colspan="6" style="color:#888;">Sin alumnos activos.</td></tr>';
    }

    const hijos = document.getElementById('pe-hijos');
    if ((d.grupos_bachillerato || []).length) {
      hijos.innerHTML = 'Grupos hijos: ' + d.grupos_bachillerato.map((h) =>
        '<button type="button" class="secondary" style="margin:2px;" onclick="cargarSeccion(\'grupo_pe_cuatrimestre\',\'id_grupo=' +
        h.id_grupo + '\')">' + esc(h.clave) + ' (C' + h.pe_cuatrimestre + ')</button>'
      ).join(' ');
    } else {
      hijos.textContent = 'Aún no hay grupos de bachillerato derivados.';
    }

    const hist = document.getElementById('pe-hist');
    hist.innerHTML = '';
    (d.historial || []).forEach((h) => {
      const li = document.createElement('li');
      li.textContent = (h.creado_en || '') + ' · C' + h.cuatrimestre_anterior + '→C' +
        h.cuatrimestre_nuevo + (h.bachillerato ? (' ' + h.bachillerato) : '') +
        ' · ' + (h.alumnos_afectados || 0) + ' alumnos' +
        (h.notas ? (' — ' + h.notas) : '');
      hist.appendChild(li);
    });
    if (!(d.historial || []).length) {
      hist.innerHTML = '<li style="color:#888;">Sin avances registrados.</li>';
    }
  }

  async function load() {
    const r = await fetch(api + '?action=contexto&id_grupo=' + idGrupo);
    const d = await r.json();
    if (d.status !== 'ok') {
      show(d.message || 'Error', false);
      return;
    }
    render(d);
    msg.style.display = 'none';
  }

  document.getElementById('btn-pe-init').onclick = async () => {
    const cuat = ctx && ctx.grupo ? (ctx.grupo.pe_cuatrimestre || 1) : 1;
    const fd = new FormData();
    fd.append('action', 'inicializar');
    fd.append('id_grupo', String(idGrupo));
    fd.append('cuatrimestre', String(cuat));
    const r = await fetch(api, { method: 'POST', body: fd });
    const d = await r.json();
    show(d.message || '', d.status === 'ok');
    if (d.status === 'ok') load();
  };

  document.getElementById('btn-pe-avanzar').onclick = async () => {
    if (!confirm('¿Avanzar cuatrimestre y reiniciar inscripción para cobro?')) return;
    const fd = new FormData();
    fd.append('action', 'avanzar');
    fd.append('id_grupo', String(idGrupo));
    const bach = document.getElementById('pe-bach-sel').value;
    if (bach) fd.append('bachillerato', bach);
    const r = await fetch(api, { method: 'POST', body: fd });
    const d = await r.json();
    show(d.message || '', d.status === 'ok');
    if (d.status === 'ok') load();
  };

  document.getElementById('btn-pe-dividir').onclick = async () => {
    const bach = document.getElementById('pe-div-bach').value;
    const cuat = document.getElementById('pe-div-cuat').value;
    const ids = Array.from(document.querySelectorAll('.pe-al:checked')).map((el) => parseInt(el.value, 10));
    if (!bach) { show('Elija bachillerato', false); return; }
    if (!ids.length) { show('Marque al menos un alumno', false); return; }
    if (!confirm('Mover ' + ids.length + ' alumno(s) al grupo de bachillerato ' + bach + '?')) return;
    const fd = new FormData();
    fd.append('action', 'dividir_bachillerato');
    fd.append('id_grupo', String(idGrupo));
    fd.append('bachillerato', bach);
    fd.append('cuatrimestre', cuat);
    fd.append('id_alumnos', JSON.stringify(ids));
    const r = await fetch(api, { method: 'POST', body: fd });
    const d = await r.json();
    show(d.message || '', d.status === 'ok');
    if (d.status === 'ok') load();
  };

  load();
})();
</script>
