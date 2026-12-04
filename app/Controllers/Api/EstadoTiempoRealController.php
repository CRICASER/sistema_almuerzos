<?php
declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

/**
 * api/v1/estado_tiempo_real.php
 * Endpoint de solo lectura para el estado en tiempo real del sistema de almuerzos.
 *
 * GET-only (405 si no es GET). Verifica la sesión con iniciar_sesion_segura()
 * (401 si no hay sesión) y responde JSON sin caché.
 *
 * Solo se consultan columnas que existen en el esquema de producción de
 * `reservas`: (id, id_usuario, fecha, estado, consecutivo, qr_token_hash,
 * created_at, usuario_reserva_activa). Pedir `codigo_ficha`, `hora_reserva`,
 * `hora_canje` o `entregado_en` lanzaría PDOException y dejaría el panel sin
 * datos.
 */

while (ob_get_level()) {
    ob_end_clean();
}
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');
header('X-Content-Type-Options: nosniff');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'error' => 'Método no permitido',
        'code' => 'METHOD_NOT_ALLOWED',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

require_once BASE_PATH . '/config/seguridad.php';
require_once BASE_PATH . '/config/database.php';
require_once BASE_PATH . '/app/Models/BilleteraModel.php';
require_once BASE_PATH . '/app/Models/ReservaModel.php';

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
$esPersonal = in_array($rol, ['administrador', 'cocina'], true);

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
$fichas_hoy = [];
$pendientes_caja = [];

// ---------------------------------------------------------------------------
// Datos del aprendiz autenticado (saldo, reserva de hoy e historial).
// ---------------------------------------------------------------------------
if (!$esPersonal) {
    try {
     $saldo_cop = (int) BilleteraModel::obtenerSaldo($pdo, $idUsuario);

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
            $reserva_hoy = [
                'estado' => (string) ($reserva['estado'] ?? 'pendiente'),
                'consecutivo' => isset($reserva['consecutivo']) ? (int) $reserva['consecutivo'] : null,
                // El esquema real no tiene `entregado_en`; se conserva la clave en
                // null para no romper a los consumidores del endpoint.
                'entregado_en' => null,
            ];
        }

        $recargas = BilleteraModel::listarHistorialUsuario($pdo, $idUsuario, 5);
    } catch (Throwable $e) {
        error_log('[estado_tiempo_real aprendiz ERROR] ' . $e->getMessage());
    }
}

// ---------------------------------------------------------------------------
// Bloque de cocina/administración: contadores, fichas del día y caja.
// ---------------------------------------------------------------------------
if ($esPersonal) {
// En el panel de personal nadie consume el saldo: se evita esa consulta
// por ciclo de sondeo y el JSON sigue llevando la clave en 0.

// Una sola consulta agregada en lugar de tres COUNT(*) seguidos.
try {
        // COALESCE evita que SUM() devuelva NULL cuando el día aún no tiene
        // reservas: el JSON debe llevar números, no null.
        $stmtCont = $pdo->prepare("
        SELECT
        COUNT(*) AS total,
        COALESCE(SUM(estado = 'entregado'), 0) AS entregados,
        COALESCE(SUM(estado = 'pagado'), 0) AS pendientes
        FROM reservas
        WHERE fecha = :fecha
        ");
        $stmtCont->execute([':fecha' => $fechaHoy]);
        $filaCont = $stmtCont->fetch(PDO::FETCH_ASSOC) ?: [];
        $contadores['total'] = (int) ($filaCont['total'] ?? 0);
        $contadores['entregados'] = (int) ($filaCont['entregados'] ?? 0);
        $contadores['pendientes'] = (int) ($filaCont['pendientes'] ?? 0);
    } catch (Throwable $e) {
        error_log('[estado_tiempo_real contadores ERROR] ' . $e->getMessage());
    }

    // Fichas de hoy: alimenta la tabla del panel sin recargar la página.
    try {
        $stmtFichas = $pdo->prepare("
            SELECT r.id, r.consecutivo, r.estado, TIME(r.created_at) AS hora, u.nombre_completo
            FROM reservas r
            INNER JOIN usuarios u ON u.id = r.id_usuario
            WHERE r.fecha = :fecha AND r.estado IN ('entregado', 'pagado')
            ORDER BY (r.estado = 'entregado') DESC, r.id DESC
            LIMIT 100
        ");
        $stmtFichas->execute([':fecha' => $fechaHoy]);
        $fichas_hoy = $stmtFichas->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        error_log('[estado_tiempo_real fichas ERROR] ' . $e->getMessage());
        $fichas_hoy = [];
    }

    if ($rol === 'administrador') {
        try {
            $recargas_pendientes = BilleteraModel::listarRecargasPendientes($pdo, 50);
        } catch (Throwable $e) {
            error_log('[estado_tiempo_real recargas ERROR] ' . $e->getMessage());
            $recargas_pendientes = [];
        }

        // Pendientes de pago en caja: misma consulta que el panel usa al
        // renderizar, para que el polling pinte exactamente lo mismo.
        try {
            $stmtCaja = $pdo->prepare("
                SELECT r.id, r.consecutivo, r.estado,
                       TIME(r.created_at) AS hora_reserva,
                       u.nombre_completo, u.documento, u.ficha AS ficha_aprendiz
                FROM reservas r
                INNER JOIN usuarios u ON u.id = r.id_usuario
                WHERE r.fecha = :fecha AND r.estado = 'pendiente'
                ORDER BY (r.created_at IS NULL), r.created_at ASC, r.id ASC
                LIMIT 100
            ");
            $stmtCaja->execute([':fecha' => $fechaHoy]);
            $pendientes_caja = $stmtCaja->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            error_log('[estado_tiempo_real caja ERROR] ' . $e->getMessage());
            $pendientes_caja = [];
        }

         // Los movimientos se derivan de las fichas ya cargadas: una consulta
         // menos por ciclo de sondeo (cada 4 s) sin cambiar el resultado, porque
         // ORDER BY r.id DESC coincide con el orden de fichas_hoy.
         $ultimos_movimientos = array_slice($fichas_hoy, 0, 10);
    }
}

$response = [
    'success' => true,
    'saldo_cop' => $saldo_cop,
    'reserva_hoy' => $reserva_hoy,
    'recargas' => $recargas,
    'contadores' => $contadores,
    'recargas_pendientes' => ($rol === 'administrador') ? $recargas_pendientes : [],
    'ultimos_movimientos' => $ultimos_movimientos,
    'fichas_hoy' => $fichas_hoy,
    'pendientes_caja' => ($rol === 'administrador') ? $pendientes_caja : [],
];

http_response_code(200);
echo json_encode($response, JSON_UNESCAPED_UNICODE);
