<?php
declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

require_once BASE_PATH . '/config/seguridad.php';
iniciar_sesion_segura();
if (!isset($_SESSION['usuario_nombre'])) {
    header("Location: login.php");
    exit;
}

$nombre_usuario = (string) $_SESSION['usuario_nombre'];

// Fecha legible del menú: solo presentación, sin lógica de negocio.
$dias_semana = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];
$meses       = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio',
                'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
$fecha_menu  = $dias_semana[(int) date('w')] . ' ' . (int) date('j') . ' de ' . $meses[(int) date('n') - 1];

require BASE_PATH . '/views/aprendiz/menu.php';
