<?php
declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

/**
 * api/v1/sesion.php
 *
 * Endpoint de consulta del estado de la sesion activa. Permite al frontend
 * React determinar si hay usuario autenticado y que rol tiene, para aplicar
 * guardas de navegacion antes de renderizar las vistas.
 *
 * Solo acepta GET. Nunca devuelve informacion sensible mas alla del nombre,
 * identificador y rol del usuario ya autenticado en la sesion.
 */

// Asegurar salida JSON pura
while (ob_get_level()) {
    ob_end_clean();
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

require_once BASE_PATH . '/config/seguridad.php';

iniciar_sesion_segura();

// Endpoint de lectura: cualquier metodo distinto de GET se rechaza.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode([
        'success' => false,
        'error' => 'Método no permitido',
        'code' => 'METHOD_NOT_ALLOWED',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!isset($_SESSION['id_usuario'])) {
    http_response_code(401);
    echo json_encode([
        'success' => true,
        'data' => [
            'autenticado' => false,
        ],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// El login.php legacy guarda 'usuario_nombre'; se acepta tambien
// 'nombre_completo' por si otro flujo de autenticacion lo establece.
$nombre = $_SESSION['nombre_completo'] ?? ($_SESSION['usuario_nombre'] ?? ($_SESSION['nombre'] ?? ''));

http_response_code(200);
echo json_encode([
    'success' => true,
    'data' => [
        'autenticado' => true,
        'id_usuario' => (int) $_SESSION['id_usuario'],
        'nombre' => (string) $nombre,
        'rol' => (string) ($_SESSION['rol'] ?? 'aprendiz'),
    ],
], JSON_UNESCAPED_UNICODE);
