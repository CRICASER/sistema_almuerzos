<?php
declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

/**
 * api/v1/csrf.php
 *
 * Bootstrap del token CSRF para el frontend React. Devuelve el token de la
 * sesión activa (o genera uno nuevo si aún no existe) en el envelope JSON v1.
 * Solo acepta GET.
 */

// Salida JSON pura: descarta cualquier buffer previo.
while (ob_get_level()) {
    ob_end_clean();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

// Endpoint de lectura: cualquier método distinto de GET se rechaza.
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

require_once BASE_PATH . '/config/seguridad.php';

iniciar_sesion_segura();

// Garantiza un token de 64 hex aunque la sesión se haya inicializado sin él.
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

echo json_encode([
    'success' => true,
    'data' => [
        'csrf_token' => $_SESSION['csrf_token'],
    ],
], JSON_UNESCAPED_UNICODE);
