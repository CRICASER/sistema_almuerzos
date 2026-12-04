<?php
declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

/**
 * Endpoint de exportación CSV de reservas (solo administrador).
 *
 * GET params:
 * - desde=YYYY-MM-DD (opcional, default: hoy)
 * - hasta=YYYY-MM-DD (opcional, default: hoy)
 */
require_once BASE_PATH . '/config/seguridad.php';
iniciar_sesion_segura();
require_once BASE_PATH . '/config/database.php';

if (!isset($_SESSION['id_usuario']) || (($_SESSION['rol'] ?? '') !== 'administrador')) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Acceso denegado.';
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Método no permitido.';
    exit;
}

function csv_safe($value): string
{
    $str = (string) ($value ?? '');
    // Prevención de inyección de fórmulas en Excel/Sheets.
    if ($str !== '' && preg_match('/^[=\+\-@\t\r]/', $str)) {
        $str = "'" . $str;
    }
    return $str;
}

function fecha_valida(?string $fecha): ?string
{
    if (!is_string($fecha) || $fecha === '') {
        return null;
    }
    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $fecha);
    $errors = DateTimeImmutable::getLastErrors();
    if (!$dt || ($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0) {
        return null;
    }
    return $dt->format('Y-m-d');
}

$hoy = date('Y-m-d');
$desde = fecha_valida($_GET['desde'] ?? null) ?? $hoy;
$hasta = fecha_valida($_GET['hasta'] ?? null) ?? $hoy;
if ($desde > $hasta) {
    [$desde, $hasta] = [$hasta, $desde];
}

// Detectar columnas opcionales para compatibilidad con esquemas.
$tieneUsarSaldo = false;
$tieneEntregadoEn = false;
try {
    $stmtCols = $pdo->prepare("
        SELECT COLUMN_NAME
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'reservas'
          AND COLUMN_NAME IN ('usar_saldo', 'entregado_en')
    ");
    $stmtCols->execute();
    $cols = $stmtCols->fetchAll(PDO::FETCH_COLUMN) ?: [];
    $tieneUsarSaldo = in_array('usar_saldo', $cols, true);
    $tieneEntregadoEn = in_array('entregado_en', $cols, true);
} catch (Throwable $e) {
    error_log('[EXPORT CSV COLS ERROR] ' . $e->getMessage());
}

$selectHoraEntrega = $tieneEntregadoEn
    ? "DATE_FORMAT(r.entregado_en, '%H:%i:%s') AS hora_entrega"
    : "'' AS hora_entrega";
$selectMetodo = $tieneUsarSaldo
    ? "CASE WHEN r.usar_saldo = 1 THEN 'Saldo' ELSE 'Otro' END AS metodo_pago"
    : "'No disponible' AS metodo_pago";

$sql = "
    SELECT
        r.fecha,
        u.documento,
        u.nombre_completo AS nombre,
        u.programa,
        r.estado,
        {$selectHoraEntrega},
        {$selectMetodo}
    FROM reservas r
    INNER JOIN usuarios u ON u.id = r.id_usuario
    WHERE r.fecha BETWEEN :desde AND :hasta
    ORDER BY r.fecha ASC, r.id ASC
";

try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':desde' => $desde, ':hasta' => $hasta]);
} catch (Throwable $e) {
    error_log('[EXPORT CSV QUERY ERROR] ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'No se pudo generar el reporte.';
    exit;
}

$filename = 'reporte_reservas_' . $desde . '_a_' . $hasta . '.csv';
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Pragma: no-cache');
header('Expires: 0');
header('X-Content-Type-Options: nosniff');

// UTF-8 BOM para compatibilidad con Excel.
echo "\xEF\xBB\xBF";

$out = fopen('php://output', 'w');
fputcsv($out, ['Fecha', 'Documento', 'Nombre', 'Programa', 'Estado', 'Hora de entrega', 'Metodo de pago']);

while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    fputcsv($out, [
        csv_safe($row['fecha'] ?? ''),
        csv_safe($row['documento'] ?? ''),
        csv_safe($row['nombre'] ?? ''),
        csv_safe($row['programa'] ?? ''),
        csv_safe($row['estado'] ?? ''),
        csv_safe($row['hora_entrega'] ?? ''),
        csv_safe($row['metodo_pago'] ?? ''),
    ]);
}

fclose($out);
exit;
