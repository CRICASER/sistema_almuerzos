<?php
declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

require_once BASE_PATH . '/config/seguridad.php';
iniciar_sesion_segura();

// AuthMiddleware ya exige sesión; aquí sólo se valida que exista ficha activa.
if (empty($_SESSION['codigo_ficha']) || empty($_SESSION['id_reserva'])) {
    redirect('/index.php');
}

$codigo_ficha = htmlspecialchars($_SESSION['codigo_ficha'], ENT_QUOTES, 'UTF-8');

view('aprendiz/pago_efectivo', get_defined_vars());
