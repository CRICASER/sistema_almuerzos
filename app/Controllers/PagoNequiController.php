<?php
declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

require_once BASE_PATH . '/config/seguridad.php';
iniciar_sesion_segura();
require_once BASE_PATH . '/config/qr_generator.php';

// AuthMiddleware ya exige sesión; aquí sólo se valida que exista ficha activa.
if (empty($_SESSION['codigo_ficha']) || empty($_SESSION['id_reserva'])) {
    redirect('/index.php');
}

$codigo_ficha = htmlspecialchars($_SESSION['codigo_ficha'], ENT_QUOTES, 'UTF-8');

// QR criptográfico de la ficha: mismo token firmado que en index.php.
$qr_data_uri = null;
if (!empty($_SESSION['qr_token'])
    && (int) ($_SESSION['qr_reserva_id'] ?? 0) === (int) $_SESSION['id_reserva']) {
    try {
        $qr_data_uri = qr_data_uri($_SESSION['qr_token'], 8, 4);
    } catch (Throwable $e) {
        error_log('[QR GENERATION ERROR] ' . $e->getMessage());
        $qr_data_uri = null;
    }
}

view('aprendiz/pago_nequi', get_defined_vars());
