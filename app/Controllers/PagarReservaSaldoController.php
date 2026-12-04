<?php
declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

/**
 * Endpoint atómico para pagar una reserva pendiente usando saldo de billetera.
 * POST only (405 otherwise). Solo rol aprendiz.
 */

require_once BASE_PATH . '/config/seguridad.php';
iniciar_sesion_segura();

// --- Método POST obligatorio ---
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

// --- Control de rol: solo aprendices autenticados ---
if (!isset($_SESSION['id_usuario']) || ($_SESSION['rol'] ?? '') !== 'aprendiz') {
    header('Location: index.php');
    exit;
}

require_once BASE_PATH . '/config/database.php';
require_once BASE_PATH . '/config/rate_limit.php';
require_once BASE_PATH . '/config/auditoria.php';
require_once BASE_PATH . '/app/Models/BilleteraModel.php';

// --- Verificación CSRF (X-CSRF-Token o csrf_token) con hash_equals() ---
$token_sesion = $_SESSION['csrf_token'] ?? '';
$token_header = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
$token_post = $_POST['csrf_token'] ?? '';
$token_recibido = ($token_header !== '') ? $token_header : $token_post;
if ($token_sesion === '' || $token_recibido === '' || !hash_equals($token_sesion, $token_recibido)) {
    http_response_code(403);
    $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Token CSRF inválido. Recarga la página e intenta de nuevo.'];
    header('Location: index.php');
    exit;
}

// --- Rate limiting por IP ---
$ip = rate_limit_ip();
$rate = rate_limit_verificar('pago_reserva_saldo', $ip, 10, 600);
if (!$rate['permitido']) {
    $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'Demasiados intentos. Espera unos minutos antes de intentar de nuevo.'];
    header('Location: index.php');
    exit;
}

// --- Sanitizar reserva_id ---
$reserva_id = filter_input(INPUT_POST, 'reserva_id', FILTER_VALIDATE_INT);
if ($reserva_id === false || $reserva_id === null || $reserva_id <= 0) {
    rate_limit_registrar_fallo('pago_reserva_saldo', $ip, 600);
    $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Solicitud de pago inválida.'];
    header('Location: index.php');
    exit;
}

$fecha_hoy = date('Y-m-d');
$id_usuario = (int) $_SESSION['id_usuario'];

// --- Transacción defensiva: bloqueo y pago ---
try {
    $pdo->beginTransaction();

    // 1. Bloqueo pesimista: reserva de hoy del usuario autenticado
    $stmt = $pdo->prepare(
        'SELECT id, estado, consecutivo FROM reservas WHERE id = ? AND id_usuario = ? AND fecha = CURRENT_DATE() FOR UPDATE'
    );
    $stmt->execute([$reserva_id, $id_usuario]);
    $reserva = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$reserva) {
        $pdo->rollBack();
        rate_limit_registrar_fallo('pago_reserva_saldo', $ip, 600);
        $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'No se encontró una reserva pendiente de hoy para tu cuenta.'];
        header('Location: index.php');
        exit;
    }

    // 2. Si no está pendiente (pagado/entregado/cancelado/liberado), evitar doble cargo
    if (($reserva['estado'] ?? '') !== 'pendiente') {
        $pdo->rollBack();
        $_SESSION['flash'] = ['tipo' => 'info', 'texto' => 'Esta reserva ya fue procesada (' . htmlspecialchars((string) $reserva['estado'], ENT_QUOTES, 'UTF-8') . '). No se realizó ningún cobro.'];
        header('Location: index.php');
        exit;
    }

    // 3. Descontar saldo (atómico dentro de la transacción; lanza excepción en saldo insuficiente)
    $nuevo_saldo = BilleteraModel::descontarSaldoAlmuerzo($pdo, $id_usuario, BilleteraModel::COSTO_ALMUERZO);

    // 4. Actualizar reserva: pagada y marcada como pagada con saldo
    $stmtUp = $pdo->prepare("UPDATE reservas SET estado = 'pagado' WHERE id = ? AND estado = 'pendiente'");
    $stmtUp->execute([$reserva_id]);
    if ($stmtUp->rowCount() !== 1) {
        throw new Exception('La reserva ya fue procesada o cambió de estado.', 409);
    }

    // 5. Auditoría
    $detalle = 'Reserva #' . $reserva_id . ' pagada con saldo por usuario #' . $id_usuario . ' por $' . number_format(BilleteraModel::COSTO_ALMUERZO, 0, ',', '.') . ' COP.';
    registrar_auditoria($pdo, $id_usuario, 'PAGO_RESERVA_SALDO', $detalle);

    $pdo->commit();

    $codigo_confirmado = '#' . str_pad((string) ($reserva['consecutivo'] ?? 0), 3, '0', STR_PAD_LEFT);
$_SESSION['flash'] = [
'tipo' => 'success',
'titulo' => 'Pago confirmado',
'texto' => 'Reserva pagada con tu saldo. Tu ficha es ' . $codigo_confirmado . ' y tu saldo restante es $' . number_format((int) $nuevo_saldo, 0, ',', '.') . ' COP. Ya puedes presentar tu código QR en el comedor.'
];
    header('Location: index.php');
    exit;

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $mensaje = $e->getMessage();
    $codigo = (int) $e->getCode();
    error_log('[pagar_reserva_saldo ERROR] ' . $mensaje);

    if ($codigo === 400) {
        http_response_code(400);
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => $mensaje];
        header('Location: index.php#billetera');
        exit;
    }

    // Si fue excepción de saldo insuficiente del modelo, ya manejamos mensaje arriba
    if (str_contains($mensaje, 'Saldo insuficiente') || str_contains($mensaje, 'No se pudo descontar')) {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => $mensaje];
    } else {
        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Error inesperado al procesar el pago. Intente nuevamente.'];
    }
    header('Location: index.php#billetera');
    exit;
}