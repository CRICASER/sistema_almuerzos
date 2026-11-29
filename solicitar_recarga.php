<?php
declare(strict_types=1);

// Solicitud de recarga de la billetera interna (solo aprendices).
require_once __DIR__ . '/config/seguridad.php';
iniciar_sesion_segura();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/models/BilleteraModel.php';

function volver_billetera(string $tipo, string $texto): void
{
    $_SESSION['flash_message'] = ['tipo' => $tipo, 'texto' => $texto];
    header('Location: index.php#billetera');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php#billetera');
    exit;
}

csrf_verificar();

if (($_SESSION['rol'] ?? '') !== 'aprendiz' || !isset($_SESSION['id_usuario'])) {
    volver_billetera('error', 'Solo los aprendices pueden solicitar recargas.');
}

$opcion = $_POST['monto_opcion'] ?? $_POST['monto_cop'] ?? '';
$opcion = is_string($opcion) ? trim($opcion) : '';
$monto_crudo = $opcion === 'personalizado'
    ? ($_POST['monto_personalizado'] ?? '')
    : $opcion;
$monto_crudo = is_string($monto_crudo) ? trim($monto_crudo) : '';

if (!preg_match('/^\d{1,6}$/', $monto_crudo)) {
    volver_billetera('error', 'Selecciona un monto válido entre $2.000 y $100.000 COP.');
}

$metodo = $_POST['metodo'] ?? '';
$metodo = is_string($metodo) ? strtolower(trim($metodo)) : '';
$referencia = $_POST['referencia'] ?? null;
$referencia = is_string($referencia) ? trim($referencia) : null;

try {
    $recarga_id = BilleteraModel::solicitarRecarga(
        $pdo,
        (int) $_SESSION['id_usuario'],
        (int) $monto_crudo,
        $metodo,
        $referencia
    );

    volver_billetera(
        'exito',
        'Solicitud #' . $recarga_id . ' registrada por $' . number_format((int) $monto_crudo, 0, ',', '.') .
        ' COP. Queda pendiente de revisión por el administrador.'
    );
} catch (InvalidArgumentException $e) {
    volver_billetera('error', $e->getMessage());
} catch (RuntimeException $e) {
    if ((int) $e->getCode() === 429) {
        volver_billetera('warning', $e->getMessage());
    }
    error_log('[SOLICITAR RECARGA ERROR] ' . $e->getMessage());
    volver_billetera('error', 'No se pudo registrar la solicitud. Intenta nuevamente.');
} catch (Throwable $e) {
    error_log('[SOLICITAR RECARGA ERROR] ' . $e->getMessage());
    volver_billetera('error', 'No se pudo registrar la solicitud. Intenta nuevamente.');
}
