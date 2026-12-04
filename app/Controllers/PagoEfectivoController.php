<?php
declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

require_once BASE_PATH . '/config/seguridad.php';
iniciar_sesion_segura();
if (!isset($_SESSION['usuario_nombre']) || !isset($_SESSION['id_usuario'])) {
    header("Location: login.php");
    exit;
}

// Si no tiene ficha en sesión, redirigir al index
if (empty($_SESSION['codigo_ficha']) || empty($_SESSION['id_reserva'])) {
    header("Location: index.php");
    exit;
}

$codigo_ficha = htmlspecialchars($_SESSION['codigo_ficha'], ENT_QUOTES, 'UTF-8');

require BASE_PATH . '/views/aprendiz/pago_efectivo.php';
