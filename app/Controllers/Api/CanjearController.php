<?php
declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

// Asegurar salida JSON pura
while (ob_get_level()) {
    ob_end_clean();
}
header('Content-Type: application/json; charset=utf-8');

require_once BASE_PATH . '/config/seguridad.php';
require_once BASE_PATH . '/config/database.php';
require_once BASE_PATH . '/config/qr.php';
require_once BASE_PATH . '/app/Models/ReservaModel.php';

iniciar_sesion_segura();

try {
    // Método POST obligatorio
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Método no permitido', 'code' => 'METHOD_NOT_ALLOWED'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Leer JSON payload (un body vacio se trata como objeto vacio).
    $raw = file_get_contents('php://input');
    $payload = json_decode((string)$raw, true);
    if (!is_array($payload)) {
        $payload = [];
    }

    // Autenticación
    if (!isset($_SESSION['id_usuario'])) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Sesión no iniciada', 'code' => 'UNAUTHORIZED'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Validación CSRF: preferir cabecera X-CSRF-Token, luego payload JSON, luego $_POST.
    // Se valida antes de consumir recursos para que una peticion sin token
    // valido no pueda ejecutar ninguna operacion.
    $csrfHeader = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $csrfBody = $payload['csrf_token'] ?? ($_POST['csrf_token'] ?? '');
    $csrfToken = $csrfHeader !== '' ? $csrfHeader : $csrfBody;
    $sessionCsrf = $_SESSION['csrf_token'] ?? '';

    if (empty($csrfToken) || empty($sessionCsrf) || !hash_equals((string)$sessionCsrf, (string)$csrfToken)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Token CSRF inválido o ausente', 'code' => 'CSRF_INVALID'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Rol autorizado para canjear
    $rol = $_SESSION['rol'] ?? '';
    if (!in_array($rol, ['cocina', 'administrador'], true)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Acceso denegado: Rol no autorizado para canjear', 'code' => 'FORBIDDEN'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $idOperador = (int) $_SESSION['id_usuario'];

    // Validar input
    $qrSigned = trim((string)($payload['qr_signed_token'] ?? ''));
    if ($qrSigned === '') {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'Token QR requerido', 'code' => 'MISSING_QR'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Validar firma HMAC-SHA256 en tiempo constante con helper qr_validar_valor()
    $validado = qr_validar_valor($qrSigned);
    if (!is_array($validado) || empty($validado['firma_valida'])) {
        http_response_code(422);
        echo json_encode(['success' => false, 'error' => 'QR Falso o Manipulado', 'code' => 'INVALID_SIGNATURE'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $qrHash = (string)($validado['hash'] ?? '');

    // Intentar canjear transaccionalmente
    try {
        $resultado = ReservaModel::canjearQRTransaccional($pdo, $qrHash, $idOperador);
        http_response_code(200);
        echo json_encode(['success' => true, 'data' => $resultado], JSON_UNESCAPED_UNICODE);
        exit;
    } catch (Exception $e) {
        $codeEx = (int)$e->getCode();
        $msg = $e->getMessage();
        if ($codeEx === 404) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => $msg, 'code' => 'NOT_FOUND'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if ($codeEx === 409) {
            http_response_code(409);
            echo json_encode(['success' => false, 'error' => $msg, 'code' => 'ALREADY_REDEEMED'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if ($codeEx === 422) {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => $msg, 'code' => 'INVALID_STATE'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Error al canjear', 'code' => 'SERVER_ERROR'], JSON_UNESCAPED_UNICODE);
        exit;
    }

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Error interno del servidor', 'code' => 'SERVER_ERROR'], JSON_UNESCAPED_UNICODE);
    exit;
}

