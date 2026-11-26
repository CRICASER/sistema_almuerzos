<?php
require_once 'config/seguridad.php';
iniciar_sesion_segura();
require_once 'config/database.php';
require_once 'config/auditoria.php';

// Speculation Rules y seguridad: logout DEBE ser estrictamente POST con token CSRF
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: index.php");
    exit;
}

csrf_verificar();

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

// Vaciar datos de sesión
$_SESSION = [];

// Eliminar cookie de sesión
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params["path"],
        $params["domain"],
        $params["secure"],
        $params["httponly"]
    );
}

session_destroy();
header("Location: login.php");
exit;
