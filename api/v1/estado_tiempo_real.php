<?php
declare(strict_types=1);

/**
 * api/v1/estado_tiempo_real.php
 * Endpoint de solo lectura para estado en tiempo real del sistema de almuerzos.
 * GET-only; 405 si no es GET.
 * Verifica sesión con iniciar_sesion_segura(); 401 si no hay sesión.
 * Retorna JSON con encabezados de no-cache.
 */

while (ob_get_level()) {
    ob_end_clean();
}
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error' => 'Método no permitido',
        'code' => 'METHOD_NOT_ALLOWED',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once __DIR__ . '/../../config/seguridad.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../models/BilleteraModel.php';
require_once __DIR__ . '/../../models/ReservaModel.php';

iniciar_sesion_segura();

if (!isset($_SESSION['id_usuario'])) {
    http_response_code(401);
    echo json_encode([
        'success' => false,
        'error' => 'No autorizado',
        'code' => 'UNAUTHORIZED',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$rol = strtolower((string) ($_SESSION['rol'] ?? ''));
$idUsuario = (int) $_SESSION['id_usuario'];
$fechaHoy = date('Y-m-d');

$saldo_cop = 0;
$reserva_hoy = [
    'estado' => 'pendiente',
    'consecutivo' => null,
    'entregado_en' => null,
];
$recargas = [];
$contadores = [
    'total' => 0,
    'entregados' => 0,
    'pendientes' => 0,
];
$recargas_pendientes = [];
$ultimos_movimientos = [];

try {
    $saldo_cop = (int) BilleteraModel::obtenerSaldo($pdo, $idUsuario);

    // Reserva activa de hoy con entregado_en (columna opcional en algunos esquemas).
    $reserva = null;
    try {
        $stmtRes = $pdo->prepare("
            SELECT estado, consecutivo, entregado_en
            FROM reservas
            WHERE id_usuario = :id_usuario AND fecha = :fecha AND estado != 'cancelado'
            ORDER BY id DESC
            LIMIT 1
        ");
        $stmtRes->execute([':id_usuario' => $idUsuario, ':fecha' => $fechaHoy]);
        $reserva = $stmtRes->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        $stmtRes = $pdo->prepare("
            SELECT estado, consecutivo
            FROM reservas
            WHERE id_usuario = :id_usuario AND fecha = :fecha AND estado != 'cancelado'
            ORDER BY id DESC
            LIMIT 1
        ");
        $stmtRes->execute([':id_usuario' => $idUsuario, ':fecha' => $fechaHoy]);
        $reserva = $stmtRes->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($reserva) {
            $reserva['entregado_en'] = null;
        }
    }

    if ($reserva) {
        $reserva_hoy = [
            'estado' => (string) ($reserva['estado'] ?? 'pendiente'),
            'consecutivo' => isset($reserva['consecutivo']) ? (int) $reserva['consecutivo'] : null,
            'entregado_en' => $reserva['entregado_en'] ?? null,
        ];
    }

    $recargas = BilleteraModel::listarHistorialUsuario($pdo, $idUsuario, 5);
} catch (Throwable $e) {
    error_log('[estado_tiempo_real aprendiz ERROR] ' . $e->getMessage());
}

if ($rol === 'administrador') {
    try {
        $stmtTot = $pdo->prepare("SELECT COUNT(*) FROM reservas WHERE fecha = :fecha");
        $stmtTot->execute([':fecha' => $fechaHoy]);
        $contadores['total'] = (int) $stmtTot->fetchColumn();

        $stmtEnt = $pdo->prepare("SELECT COUNT(*) FROM reservas WHERE fecha = :fecha AND estado = 'entregado'");
        $stmtEnt->execute([':fecha' => $fechaHoy]);
        $contadores['entregados'] = (int) $stmtEnt->fetchColumn();

        $stmtPen = $pdo->prepare("SELECT COUNT(*) FROM reservas WHERE fecha = :fecha AND estado = 'pagado'");
        $stmtPen->execute([':fecha' => $fechaHoy]);
        $contadores['pendientes'] = (int) $stmtPen->fetchColumn();

        $recargas_pendientes = BilleteraModel::listarRecargasPendientes($pdo, 50);

        try {
            $stmtMove = $pdo->prepare("
                SELECT r.id, r.codigo_ficha, r.estado, u.nombre_completo, r.fecha, r.entregado_en
                FROM reservas r
                JOIN usuarios u ON r.id_usuario = u.id
                WHERE r.fecha = :fecha
                ORDER BY r.id DESC
                LIMIT 10
            ");
            $stmtMove->execute([':fecha' => $fechaHoy]);
            $ultimos_movimientos = $stmtMove->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $stmtMove = $pdo->prepare("
                SELECT r.id, r.codigo_ficha, r.estado, u.nombre_completo, r.fecha
                FROM reservas r
                JOIN usuarios u ON r.id_usuario = u.id
                WHERE r.fecha = :fecha
                ORDER BY r.id DESC
                LIMIT 10
            ");
            $stmtMove->execute([':fecha' => $fechaHoy]);
            $ultimos_movimientos = $stmtMove->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Throwable $e) {
        error_log('[estado_tiempo_real admin ERROR] ' . $e->getMessage());
    }
} elseif ($rol === 'cocina') {
    // Cocina recibe contadores pero recargas_pendientes debe ser [] por política.
    try {
        $stmtTot = $pdo->prepare("SELECT COUNT(*) FROM reservas WHERE fecha = :fecha");
        $stmtTot->execute([':fecha' => $fechaHoy]);
        $contadores['total'] = (int) $stmtTot->fetchColumn();

        $stmtEnt = $pdo->prepare("SELECT COUNT(*) FROM reservas WHERE fecha = :fecha AND estado = 'entregado'");
        $stmtEnt->execute([':fecha' => $fechaHoy]);
        $contadores['entregados'] = (int) $stmtEnt->fetchColumn();

        $stmtPen = $pdo->prepare("SELECT COUNT(*) FROM reservas WHERE fecha = :fecha AND estado = 'pagado'");
        $stmtPen->execute([':fecha' => $fechaHoy]);
        $contadores['pendientes'] = (int) $stmtPen->fetchColumn();
    } catch (Throwable $e) {
        error_log('[estado_tiempo_real cocina ERROR] ' . $e->getMessage());
    }
    $recargas_pendientes = [];
}

$response = [
    'success' => true,
    'saldo_cop' => $saldo_cop,
    'reserva_hoy' => $reserva_hoy,
    'recargas' => $recargas,
    'contadores' => $contadores,
    'recargas_pendientes' => ($rol === 'administrador') ? $recargas_pendientes : [],
    'ultimos_movimientos' => $ultimos_movimientos,
];

http_response_code(200);
echo json_encode($response, JSON_UNESCAPED_UNICODE);