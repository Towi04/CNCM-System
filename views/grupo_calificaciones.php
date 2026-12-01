<?php
require_once __DIR__ . '/../config.php';
$idGrupo = (int) ($_GET['id_grupo'] ?? 0);
if (!calificaciones_puede_capturar_grupo($pdo, $idGrupo)) {
    echo '<div class="alert">No puede capturar calificaciones de este grupo.</div>';
    return;
}

$grupo = calificaciones_cargar_grupo($pdo, $idGrupo);
if (!$grupo) {
    echo '<div class="alert">Grupo no encontrado.</div>';
    return;
}
?>
<link rel="stylesheet" href="css/admin_catalogo.css">
<link rel="stylesheet" href="css/grupo_calificaciones.css">
<link rel="stylesheet" href="css/hay_icon_buttons.css">

<div class="catalog-wrap gc-wrap">
  <div class="catalog-header">
    <h2><i class="fas fa-edit"></i> Calificaciones — <?php echo grupo_clave_html($grupo); ?></h2>
    <button type="button" class="secondary" onclick="cargarSeccion('grupos')">Volver a grupos</button>
  </div>

  <p class="gc-hint">
    Escala <strong>0–10</strong> · Mínimo aprobatorio <strong><?php echo ACADEMICO_NOTA_MINIMA; ?></strong>.
    Confirme la fase del grupo y, si prefiere, cargue promedios por CSV (una columna por fase ya presentada).
    Listening/Reading/… solo aparecen en grupos de <strong>inglés</strong>.
  </p>

  <div id="gc-fase-confirm" class="gc-fase-confirm" style="display:none;margin:12px 0;padding:12px;border:1px solid #ddd;border-radius:8px;background:#fafafa;">
    <strong>Confirmación de fase del grupo</strong>
    <p id="gc-fase-confirm-txt" style="margin:8px 0;color:#444;"></p>
    <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:end;">
      <div class="field">
        <label>Fase actual del grupo</label>
        <select id="gc-fase-actual-sel"></select>
      </div>
      <button type="button" class="secondary" id="btn-gc-set-fase">Guardar fase actual</button>
    </div>
    <p id="gc-fases-presentadas" style="margin:10px 0 0;color:#666;font-size:0.9rem;"></p>
  </div>

  <div class="catalog-toolbar">
    <div class="field">
      <label>Parcial (fase) a capturar</label>
      <select id="gc-fase"></select>
    </div>
    <button type="button" class="secondary" id="btn-gc-cargar">Cargar parcial</button>
    <button type="button" class="primary" id="btn-gc-guardar-todo">Guardar todas</button>
  </div>

  <details class="gc-csv-box" id="gc-csv-box" open style="margin:12px 0;padding:12px;border:1px solid #cfe2ff;border-radius:8px;background:#f8fbff;">
    <summary><strong>Carga rápida CSV (todas las fases)</strong> — ideal post-migración</summary>
    <p style="color:#555;margin:8px 0;">
      Formato recomendado: <code>numero_control</code> y <strong>una columna por cada fase presentada</strong>
      (ej. <code>numero_control,WINDOWS,INTERNET,WORD,EXCEL,POWERPOINT,GOOGLE WORKSPACE</code>).
      Una fila por alumno: <code>14013,7,8,7,9,10,8.5</code>.
      También se acepta el formato de una sola fase: <code>numero_control,calificacion</code>.
    </p>
    <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:8px;">
      <a class="secondary" id="gc-csv-plantilla" href="#">Descargar plantilla CSV (multi-fase)</a>
      <input type="file" id="gc-csv-file" accept=".csv,text/csv" style="max-width:260px;">
      <button type="button" class="primary" id="btn-gc-csv-import">Importar CSV</button>
    </div>
    <label for="gc-csv-text" style="display:block;margin-top:6px;">O pegue el CSV aquí</label>
    <textarea id="gc-csv-text" rows="5" style="width:100%;font-family:monospace;" placeholder="numero_control,WINDOWS,INTERNET,WORD&#10;14013,7,8,9&#10;14000,8.5,7,10"></textarea>
    <ul id="gc-csv-errores" style="color:#a00;margin:8px 0 0;padding-left:18px;"></ul>
  </details>

  <div id="gc-posicion" class="gc-posicion" style="display:none;"></div>
  <div id="gc-msg" class="catalog-alert" style="display:none;"></div>

  <details class="gc-rubrica-box" id="gc-rubrica-box" open>
    <summary><strong>Ponderación del parcial</strong> (solo inglés — suma 100%)</summary>
    <div id="gc-rubrica" class="gc-rubrica-grid"></div>
    <button type="button" class="secondary" id="btn-gc-rubrica" style="margin-top:8px;">Guardar ponderación</button>
  </details>

  <div class="gc-table-wrap">
    <div class="gc-table-actions" style="display:flex;justify-content:flex-end;margin:8px 0;">
      <button type="button" class="primary" id="btn-gc-guardar-todo-2">Guardar todas</button>
    </div>
    <table class="gc-table" id="gc-table">
      <thead>
        <tr id="gc-thead-row">
          <th>Alumno</th>
          <th>Control</th>
        </tr>
      </thead>
      <tbody id="gc-tbody">
        <tr><td colspan="8" style="color:#888;">Seleccione un parcial y pulse Cargar.</td></tr>
      </tbody>
    </table>
  </div>
</div>

<script>
(function() {
  const idGrupo = <?php echo (int) $idGrupo; ?>;
  const api = 'php/grupo_calificaciones_api.php?id_grupo=' + idGrupo;
  let rubrica = [];
  let labels = {};
  let idFase = 0;
  let esIngles = false;

  const msg = document.getElementById('gc-msg');
  function show(t, ok) {
    msg.style.display = 'block';
    msg.className = 'catalog-alert catalog-alert--' + (ok ? 'ok' : 'error');
    msg.textContent = t;
  }

  function applyModoIngles() {
    const box = document.getElementById('gc-rubrica-box');
    if (!box) return;
    box.style.display = esIngles ? '' : 'none';
    if (!esIngles) box.open = false;
  }

  function renderRubrica() {
    applyModoIngles();
    const box = document.getElementById('gc-rubrica');
    box.innerHTML = '';
    if (!esIngles) return;
    rubrica.forEach((c, i) => {
      const div = document.createElement('div');
      div.className = 'gc-rub-item';
      div.innerHTML =
        '<label>' + (labels[c.codigo] || c.codigo) + '</label>' +
        '<input type="number" min="0" max="100" step="0.1" data-idx="' + i + '" value="' + (c.peso_pct || 0) + '"> %';
      box.appendChild(div);
    });
  }

  function leerRubrica() {
    if (!esIngles) {
      return [{ codigo: 'promedio', peso_pct: 100, obligatorio: true }];
    }
    return rubrica.map((c, i) => {
      const inp = document.querySelector('#gc-rubrica input[data-idx="' + i + '"]');
      return { codigo: c.codigo, peso_pct: parseFloat(inp?.value || 0), obligatorio: !!c.obligatorio };
    });
  }

  function calcPromedio(notas) {
    if (!esIngles) {
      const v = notas.promedio;
      if (v === '' || v === null || v === undefined) return null;
      return Math.round(parseFloat(v) * 100) / 100;
    }
    let suma = 0, peso = 0;
    rubrica.forEach((c) => {
      const v = notas[c.codigo];
      if (v === '' || v === null || v === undefined) return;
      const p = parseFloat(c.peso_pct) || 0;
      suma += parseFloat(v) * p;
      peso += p;
    });
    if (peso <= 0) return null;
    return Math.round((suma / peso) * 100) / 100;
  }

  function renderTabla(alumnos) {
    const thead = document.getElementById('gc-thead-row');
    const tbody = document.getElementById('gc-tbody');
    thead.innerHTML = '';
    ['Alumno', 'Control'].forEach((t) => {
      const th = document.createElement('th');
      th.textContent = t;
      thead.appendChild(th);
    });
    rubrica.forEach((c) => {
      const th = document.createElement('th');
      th.textContent = labels[c.codigo] || c.codigo;
      thead.appendChild(th);
    });
    if (esIngles) {
      const th = document.createElement('th');
      th.textContent = 'Prom.';
      thead.appendChild(th);
    }

    tbody.innerHTML = '';
    if (!alumnos.length) {
      tbody.innerHTML = '<tr><td colspan="' + (rubrica.length + 3) + '">Sin alumnos activos en el grupo.</td></tr>';
      return;
    }
    alumnos.forEach((a) => {
      const tr = document.createElement('tr');
      if (a.en_riesgo_academico == 1) tr.className = 'gc-row--riesgo';
      let html = '<td>' + escapeHtml(a.nombre_completo) + '</td><td>' + escapeHtml(a.numero_control || '') + '</td>';
      rubrica.forEach((c) => {
        let v = '';
        if (a.notas && a.notas[c.codigo] !== undefined && a.notas[c.codigo] !== null) {
          v = a.notas[c.codigo];
        } else if (!esIngles && c.codigo === 'promedio' && a.promedio != null) {
          v = a.promedio;
        } else if (!esIngles && a.notas && a.notas.csv_promedio != null) {
          v = a.notas.csv_promedio;
        }
        html += '<td><input type="number" min="0" max="10" step="0.1" class="gc-nota" data-alumno="' + a.id_alumno + '" data-cod="' + c.codigo + '" value="' + v + '"></td>';
      });
      if (esIngles) {
        const prom = a.promedio != null ? a.promedio : '';
        const badge = a.aprobado == 1 ? 'gc-ok' : (a.aprobado == 0 ? 'gc-fail' : '');
        html += '<td class="gc-prom ' + badge + '" data-prom="' + a.id_alumno + '">' + prom + '</td>';
      }
      tr.innerHTML = html;
      tbody.appendChild(tr);
    });

    tbody.querySelectorAll('.gc-nota').forEach((inp) => {
      inp.addEventListener('input', () => {
        if (!esIngles) return;
        const idA = inp.dataset.alumno;
        const notas = {};
        tbody.querySelectorAll('.gc-nota[data-alumno="' + idA + '"]').forEach((n) => {
          notas[n.dataset.cod] = n.value;
        });
        const p = calcPromedio(notas);
        const cell = tbody.querySelector('[data-prom="' + idA + '"]');
        if (cell) {
          cell.textContent = p !== null ? p : '';
          cell.className = 'gc-prom' + (p !== null && p >= <?php echo ACADEMICO_NOTA_MINIMA; ?> ? ' gc-ok' : (p !== null ? ' gc-fail' : ''));
        }
      });
    });
  }

  function escapeHtml(s) {
    const d = document.createElement('div');
    d.textContent = s || '';
    return d.innerHTML;
  }

  function notasDeAlumno(idAlumno) {
    const notas = {};
    document.querySelectorAll('.gc-nota[data-alumno="' + idAlumno + '"]').forEach((n) => {
      if (n.value !== '') notas[n.dataset.cod] = n.value;
    });
    return notas;
  }

  function renderFaseConfirm(d) {
    const box = document.getElementById('gc-fase-confirm');
    const txt = document.getElementById('gc-fase-confirm-txt');
    const selAct = document.getElementById('gc-fase-actual-sel');
    const listEl = document.getElementById('gc-fases-presentadas');
    const ctx = d.fase_contexto || {};
    box.style.display = 'block';
    const fa = ctx.fase_actual;
    const fc = ctx.fase_calendario;
    const faLabel = fa ? ((fa.clave_fase || '') + ' — ' + (fa.nombre_fase || '')) : 'sin asignar';
    const fcLabel = fc ? ((fc.clave_fase || '') + ' — ' + (fc.nombre_fase || '')) : 'n/d';
    if (ctx.coincide_calendario) {
      txt.innerHTML = 'Fase guardada: <strong>' + escapeHtml(faLabel) +
        '</strong>. Coincide con el estimado por calendario (' + escapeHtml(fcLabel) + ').';
    } else {
      txt.innerHTML = 'Fase guardada: <strong>' + escapeHtml(faLabel) +
        '</strong>. Estimado por calendario: <strong>' + escapeHtml(fcLabel) +
        '</strong>. Revise y corrija si la migración no quedó bien.';
    }
    selAct.innerHTML = '';
    (ctx.fases || d.fases || []).forEach((f) => {
      const o = document.createElement('option');
      o.value = f.id_fase;
      o.textContent = (f.clave_fase || '') + ' — ' + (f.nombre_fase || '');
      if (f.id_fase === (ctx.id_fase_actual || d.grupo?.id_fase_actual)) o.selected = true;
      selAct.appendChild(o);
    });
    const presentes = (ctx.fases_presentadas || []).map((f) =>
      (f.clave_fase || f.nombre_fase) + (f.es_actual ? ' (actual)' : '')
    );
    listEl.textContent = presentes.length
      ? ('Fases ya presentadas / a cargar: ' + presentes.join(' · '))
      : 'Aún no hay fases presentadas listadas.';
  }

  function syncPlantillaHref() {
    const a = document.getElementById('gc-csv-plantilla');
    a.href = api + '&action=csv_plantilla_multifase';
  }

  function applyPayload(d) {
    esIngles = !!d.es_ingles;
    labels = d.criterios_labels || {};
    rubrica = d.rubrica || [];
    if (!esIngles && (!rubrica.length || rubrica.some((c) => ['listening','reading','writing','speaking','grammar','vocabulary'].includes(c.codigo)))) {
      rubrica = [{ codigo: 'promedio', peso_pct: 100, obligatorio: true }];
    }
    idFase = d.id_fase;
    renderFaseConfirm(d);
    renderRubrica();
    renderTabla(d.alumnos || []);
    syncPlantillaHref();
    const pos = d.posicion || {};
    const posEl = document.getElementById('gc-posicion');
    posEl.style.display = 'block';
    posEl.textContent = 'Sesiones lectivas: ' + (pos.semanas_lectivas || 0) +
      ' · Semana ' + (pos.semana_parcial || 1) + '/4 del parcial en curso (calendario).';
  }

  async function cargar() {
    idFase = parseInt(document.getElementById('gc-fase').value, 10);
    const r = await fetch(api + '&action=cargar&id_fase=' + idFase);
    const d = await r.json();
    if (d.status !== 'ok') { show(d.message || 'Error', false); return; }
    applyPayload(d);
    msg.style.display = 'none';
  }

  async function init() {
    const r = await fetch(api + '&action=cargar');
    const d = await r.json();
    if (d.status !== 'ok') { show(d.message || 'Error', false); return; }
    const sel = document.getElementById('gc-fase');
    sel.innerHTML = '';
    (d.fases || []).forEach((f) => {
      const o = document.createElement('option');
      o.value = f.id_fase;
      o.textContent = (f.clave_fase || '') + ' — ' + (f.nombre_fase || '');
      if (f.id_fase === d.id_fase) o.selected = true;
      sel.appendChild(o);
    });
    applyPayload(d);
  }

  document.getElementById('btn-gc-cargar').onclick = cargar;

  document.getElementById('btn-gc-set-fase').onclick = async () => {
    const idNueva = parseInt(document.getElementById('gc-fase-actual-sel').value, 10);
    const fd = new FormData();
    fd.append('action', 'set_fase_actual');
    fd.append('id_fase', String(idNueva));
    const r = await fetch(api, { method: 'POST', body: fd });
    const d = await r.json();
    show(d.message, d.status === 'ok');
    if (d.status === 'ok') init();
  };

  document.getElementById('btn-gc-csv-import').onclick = async () => {
    idFase = parseInt(document.getElementById('gc-fase').value, 10) || idFase;
    const fd = new FormData();
    fd.append('action', 'csv_import');
    fd.append('id_fase', String(idFase));
    const file = document.getElementById('gc-csv-file').files[0];
    if (file) {
      fd.append('csv_file', file);
    } else {
      fd.append('csv_text', document.getElementById('gc-csv-text').value || '');
    }
    const r = await fetch(api, { method: 'POST', body: fd });
    const d = await r.json();
    const ul = document.getElementById('gc-csv-errores');
    ul.innerHTML = '';
    (d.errores || []).slice(0, 20).forEach((e) => {
      const li = document.createElement('li');
      li.textContent = e;
      ul.appendChild(li);
    });
    show(d.message || 'Importación', d.status === 'ok');
    if (d.status === 'ok') cargar();
  };

  document.getElementById('btn-gc-rubrica').onclick = async () => {
    if (!esIngles) {
      show('La ponderación por habilidades solo aplica a inglés.', false);
      return;
    }
    rubrica = leerRubrica();
    const fd = new FormData();
    fd.append('action', 'guardar_rubrica');
    fd.append('id_fase', idFase);
    fd.append('criterios', JSON.stringify(rubrica));
    const r = await fetch(api, { method: 'POST', body: fd });
    const d = await r.json();
    show(d.message, d.status === 'ok');
  };

  async function guardarTodas() {
    rubrica = leerRubrica();
    const lote = [];
    document.querySelectorAll('#gc-tbody tr').forEach((tr) => {
      const inp = tr.querySelector('.gc-nota');
      if (!inp) return;
      const idA = parseInt(inp.dataset.alumno, 10);
      const notas = notasDeAlumno(idA);
      if (!Object.keys(notas).length) return;
      lote.push({ id_alumno: idA, notas: notas });
    });
    if (!lote.length) {
      show('Capture al menos una calificación antes de guardar.', false);
      return;
    }
    const fd = new FormData();
    fd.append('action', 'guardar_lote');
    fd.append('id_fase', idFase);
    fd.append('alumnos', JSON.stringify(lote));
    const r = await fetch(api, { method: 'POST', body: fd });
    const d = await r.json();
    show(d.message, d.status === 'ok');
    if (d.status === 'ok') cargar();
  }

  document.getElementById('btn-gc-guardar-todo').onclick = guardarTodas;
  document.getElementById('btn-gc-guardar-todo-2').onclick = guardarTodas;

  document.getElementById('gc-fase').addEventListener('change', () => {
    idFase = parseInt(document.getElementById('gc-fase').value, 10) || 0;
    syncPlantillaHref();
  });

  init();
})();
</script>
