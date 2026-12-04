<?php
declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

require_once BASE_PATH . '/config/seguridad.php';
iniciar_sesion_segura();
require_once BASE_PATH . '/config/database.php';
require_once BASE_PATH . '/config/auditoria.php';

// Speculation Rules y seguridad: el logout DEBE ser POST con token CSRF.
// Cualquier acceso directo (GET, enlace, prerender) se manda SIEMPRE al login,
// nunca a una vista protegida como index.php.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('/login.php');
}

// CsrfMiddleware ya validó el token de esta mutación POST.

// Auditoría: registrar el cierre de sesión ANTES de destruir la sesión,
// conservando el id del usuario que la estaba usando.
if (isset($_SESSION['id_usuario'])) {
    registrar_auditoria(
        $pdo,
        (int) $_SESSION['id_usuario'],
        'CIERRE_SESION',
        'Cierre de sesión de ' . ($_SESSION['usuario_nombre'] ?? 'usuario desconocido')
    );
}

// 1. Vaciar todas las variables de sesión
session_unset();
$_SESSION = [];

// 2. Eliminar la cookie de sesión del navegador
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 3600, '/');
    setcookie(
        session_name(),
        '',
        time() - 3600,
        $params['path'],
        $params['domain'],
        $params['secure'],
        $params['httponly']
    );
}

// 3. Invalidar la sesión en el servidor
session_destroy();

// 4. Redirección estricta al login (jamás a index.php)
redirect('/login.php');
