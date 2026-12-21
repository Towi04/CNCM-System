<?php
require_once __DIR__ . '/../config.php';
if (!asistencia_puede_ver_puntualidad()) {
    echo '<div class="alert">No tiene permiso para ver puntualidad del personal.</div>';
    return;
}

$idPlantel = plantel_id_activo();
$fecha = trim($_GET['fecha'] ?? date('Y-m-d'));
$lista = asistencia_lista_puntualidad_dia($pdo, $idPlantel, $fecha);

$codigoClass = [
    '10_min_antes' => 'punt-ok',
    'a_la_hora' => 'punt-ok',
    '5_min_tarde' => 'punt-warn',
    'mas_5_tarde' => 'punt-bad',
    'sin_registro' => 'punt-bad',
    'sin_horario' => 'punt-neutral',
];
?>
<link rel="stylesheet" href="css/asistencia.css">

<div class="asist-wrap">
  <h2><i class="fas fa-clock"></i> Puntualidad del personal (HAY)</h2>
  <p style="color:#666;">Entrada registrada en el lector fijo vs primera clase del día (profesores y personal del plantel).</p>

  <div class="asist-toolbar">
    <div>
      <label>Fecha</label>
      <input type="date" id="punt-fecha" value="<?php echo htmlspecialchars($fecha); ?>">
    </div>
    <div>
      <button type="button" class="primary" id="btn-punt-filtrar">Actualizar</button>
    </div>
    <div>
      <button type="button" class="secondary" id="btn-punt-csv" title="Descargar CSV del registro">
        <i class="fas fa-file-csv"></i> Descargar CSV
      </button>
    </div>
    <div>
      <button type="button" onclick="cargarSeccion('asistencia')">Asistencias</button>
    </div>
  </div>

  <table class="asist-punt-tabla">
    <thead>
        <tr>
          <th>Persona</th>
          <th>Rol</th>
          <th>PIN huella</th>
          <th>Primera clase</th>
          <th>Entrada</th>
          <th>Salida</th>
          <th>Resultado</th>
          <th>Min.</th>
        </tr>
    </thead>
    <tbody>
      <?php if (empty($lista)): ?>
        <tr><td colspan="8">No hay personal con checada configurada en este plantel.</td></tr>
      <?php else: ?>
        <?php foreach ($lista as $r):
          $cls = $codigoClass[$r['codigo']] ?? 'punt-neutral';
        ?>
        <tr>
          <td><?php echo htmlspecialchars($r['nombre'] . ' ' . $r['apellido']); ?></td>
          <td><?php echo htmlspecialchars(rbac_etiqueta_rol($r['rol'] ?? '')); ?></td>
          <td><?php echo htmlspecialchars($r['codigo_huella'] ?? '—'); ?></td>
          <td><?php echo $r['hora_esperada'] ? asistencia_format_hora($r['hora_esperada']) : '—'; ?></td>
          <td><?php echo $r['hora_llegada'] ? asistencia_format_hora($r['hora_llegada']) : '—'; ?></td>
          <td><?php echo !empty($r['hora_salida']) ? asistencia_format_hora($r['hora_salida']) : '—'; ?></td>
          <td><span class="asist-punt-badge <?php echo $cls; ?>"><?php echo htmlspecialchars($r['etiqueta']); ?></span></td>
          <td><?php echo $r['minutos'] !== null ? (int) $r['minutos'] : '—'; ?></td>
        </tr>
        <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>
</div>

<script>
(function () {
  document.getElementById('btn-punt-filtrar')?.addEventListener('click', () => {
    const f = document.getElementById('punt-fecha').value;
    cargarSeccion('asistencia_puntualidad', new URLSearchParams({ fecha: f }));
  });

  document.getElementById('btn-punt-csv')?.addEventListener('click', () => {
    const hoy = document.getElementById('punt-fecha')?.value || new Date().toISOString().slice(0, 10);
    const modoRaw = window.prompt(
      '¿Qué desea incluir en el CSV?\n\n1 = Solo horario de entrada\n2 = Solo horario de salida\n3 = Entrada y salida (ambas)',
      '3'
    );
    if (modoRaw === null) return;
    const m = String(modoRaw).trim().toLowerCase();
    let modo = 'ambas';
    if (m === '1' || m === 'entrada' || m.indexOf('entr') === 0) modo = 'entrada';
    else if (m === '2' || m === 'salida' || m.indexOf('sal') === 0) modo = 'salida';
    else if (m === '3' || m === 'ambas' || m.indexOf('amb') === 0) modo = 'ambas';
    else {
      alert('Opción no válida. Use 1, 2 o 3.');
      return;
    }

    const desdeDef = hoy.slice(0, 8) + '01';
    const desde = window.prompt('Fecha inicial (AAAA-MM-DD):', desdeDef);
    if (desde === null) return;
    const hasta = window.prompt('Fecha final (AAAA-MM-DD):', hoy);
    if (hasta === null) return;

    const reFecha = /^\d{4}-\d{2}-\d{2}$/;
    if (!reFecha.test(String(desde).trim()) || !reFecha.test(String(hasta).trim())) {
      alert('Fechas inválidas. Use el formato AAAA-MM-DD.');
      return;
    }

    const url = new URL(
      <?php echo json_encode(hay_asset_url('php/asistencia_puntualidad_csv.php'), JSON_UNESCAPED_UNICODE); ?>,
      window.location.href
    );
    url.searchParams.set('desde', String(desde).trim());
    url.searchParams.set('hasta', String(hasta).trim());
    url.searchParams.set('modo', modo);
    window.open(url.toString(), '_blank', 'noopener');
  });
})();
</script>
