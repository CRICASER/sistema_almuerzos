<?php
declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

// Aprobación/rechazo de recargas: exclusivo del rol administrador.
require_once BASE_PATH . '/config/seguridad.php';
iniciar_sesion_segura();
require_once BASE_PATH . '/config/database.php';
require_once BASE_PATH . '/app/Models/BilleteraModel.php';

function volver_recargas(string $tipo, string $texto): void
{
    $_SESSION['flash'] = ['tipo' => $tipo, 'texto' => $texto];
    header('Location: admin_panel.php#recargas-saldo');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: admin_panel.php');
    exit;
}

csrf_verificar();

if (($_SESSION['rol'] ?? '') !== 'administrador' || !isset($_SESSION['id_usuario'])) {
    volver_recargas('danger', 'Acceso denegado: solo un administrador puede procesar recargas.');
}

$recarga_id = filter_input(INPUT_POST, 'recarga_id', FILTER_VALIDATE_INT);
$accion = $_POST['accion'] ?? '';
$accion = is_string($accion) ? strtolower(trim($accion)) : '';

if (!$recarga_id || $recarga_id < 1 || !in_array($accion, ['aprobar', 'rechazar'], true)) {
    volver_recargas('danger', 'Solicitud de recarga inválida.');
}

try {
    $resultado = BilleteraModel::procesarRecarga(
        $pdo,
        (int) $recarga_id,
        (int) $_SESSION['id_usuario'],
        $accion
    );

    $monto = '$' . number_format((int) $resultado['monto_cop'], 0, ',', '.') . ' COP';
    if ($resultado['estado'] === 'aprobada') {
        volver_recargas(
            'success',
            'Recarga #' . $resultado['recarga_id'] . ' aprobada por ' . $monto .
            '. Nuevo saldo del aprendiz: $' . number_format((int) $resultado['saldo_cop'], 0, ',', '.') . ' COP.'
        );
    }
    volver_recargas('success', 'Recarga #' . $resultado['recarga_id'] . ' rechazada. No se modificó el saldo.');
} catch (InvalidArgumentException $e) {
    volver_recargas('danger', $e->getMessage());
} catch (RuntimeException $e) {
    $codigo = (int) $e->getCode();
    if (in_array($codigo, [400, 402, 404, 409], true)) {
        volver_recargas('warning', $e->getMessage());
    }
    error_log('[PROCESAR RECARGA ERROR] ' . $e->getMessage());
    volver_recargas('danger', 'No se pudo procesar la recarga. Intenta nuevamente.');
} catch (Throwable $e) {
    error_log('[PROCESAR RECARGA ERROR] ' . $e->getMessage());
    volver_recargas('danger', 'No se pudo procesar la recarga. Intenta nuevamente.');
}
