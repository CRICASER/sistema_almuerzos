<?php
declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

require_once BASE_PATH . '/config/seguridad.php';
iniciar_sesion_segura();
require_once BASE_PATH . '/config/database.php';
require_once BASE_PATH . '/config/reservas.php';
require_once BASE_PATH . '/config/auditoria.php';
require_once BASE_PATH . '/config/qr.php';
require_once BASE_PATH . '/app/Models/BilleteraModel.php';
require_once BASE_PATH . '/app/Models/ReservaModel.php';

if (!defined('CUPO_DIARIO_DEFAULT')) {
    $envCupo = $_ENV['CUPO_DIARIO_DEFAULT'] ?? getenv('CUPO_DIARIO_DEFAULT');
    define('CUPO_DIARIO_DEFAULT', max(1, (int) ($envCupo !== false && $envCupo !== null && $envCupo !== '' ? $envCupo : 100)));
}

// Bypass de simulación exclusivo para tests de concurrencia automatizados.
// SOLO válido en entorno local Y desde loopback; en producción o IP externa se ignora.
$entorno = (string) ($config['app']['entorno'] ?? 'produccion');
$es_loopback_test = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
$es_modo_test = ($entorno === 'local')
    && $es_loopback_test
    && isset($_GET['test'])
    && $_GET['test'] === 'true';

if ($es_modo_test) {
    // Si viene un id de usuario simulado en el test, lo usamos; de lo contrario usuario 1 por defecto
    $id_test = isset($_GET['user_id']) ? (int) $_GET['user_id'] : 1;
    $_SESSION['id_usuario'] = $id_test;
    $_SESSION['usuario_nombre'] = "Aprendiz Test {$id_test}";
} else {
    // En producción o desde IP externa: ignorar por completo test/user_id.
    unset($_GET['test'], $_GET['user_id']);

    // Validar que sea petición POST en flujo regular
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Location: index.php');
        exit;
    }
    csrf_verificar();

    // Validar que el usuario esté autenticado con rol aprendiz
    if (!isset($_SESSION['id_usuario']) || ($_SESSION['rol'] ?? '') !== 'aprendiz') {
        header('Location: login.php');
        exit;
    }
}

$id_usuario = (int) $_SESSION['id_usuario'];
$fecha_hoy = date('Y-m-d');
$usar_saldo = !$es_modo_test && (($_POST['usar_saldo'] ?? '') === '1');

// Capa HTTP: delega toda la transacción atómica, FOR UPDATE, generación de QR
// y cobro de billetera a ReservaModel::crearReservaTransaccional().
try {
    $resultado = ReservaModel::crearReservaTransaccional(
        $pdo,
        $id_usuario,
        $fecha_hoy,
        '', // qrTokenHash: el modelo genera QR internamente; parámetro mantenido por contrato.
        $usar_saldo
    );

    if ($es_modo_test) {
        while (ob_get_level()) {
            ob_end_clean();
        }
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(201);
        echo json_encode([
            'success' => true,
            'reserva_id' => (int) ($resultado['id'] ?? 0),
            'consecutivo' => (int) ($resultado['consecutivo'] ?? 0),
            'codigo_ficha' => $resultado['codigo_ficha'] ?? '',
            'estado' => $resultado['estado'] ?? 'pendiente',
            'qr_token' => $resultado['qr_token'] ?? '',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $_SESSION['codigo_ficha'] = $resultado['codigo_ficha'] ?? ('#' . str_pad((string) ($resultado['consecutivo'] ?? 0), 3, '0', STR_PAD_LEFT));
    $_SESSION['qr_token'] = $resultado['qr_token'] ?? '';
    $_SESSION['qr_reserva_id'] = (int) ($resultado['id'] ?? 0);
    $_SESSION['flash_message'] = [
        'tipo' => 'exito',
        'texto' => 'Reserva realizada con éxito. Tu ficha es: ' . htmlspecialchars((string) ($_SESSION['codigo_ficha'] ?? ''), ENT_QUOTES, 'UTF-8'),
    ];
    header('Location: index.php');
    exit;
} catch (InvalidArgumentException $e) {
$mensaje = $e->getMessage();

if ($es_modo_test) {
while (ob_get_level()) {
ob_end_clean();
}
header('Content-Type: application/json; charset=utf-8');
http_response_code(400);
echo json_encode([
'success' => false,
'error' => $mensaje,
'code' => 400,
], JSON_UNESCAPED_UNICODE);
exit;
}

$_SESSION['flash_message'] = [
'tipo' => 'error',
'titulo' => 'No pudimos completar la reserva',
'texto' => $mensaje,
];
header('Location: index.php#billetera');
exit;
} catch (Throwable $e) {
    $code = (int) $e->getCode();
    $mensaje = $e->getMessage();

    if ($es_modo_test) {
        while (ob_get_level()) {
            ob_end_clean();
        }
        header('Content-Type: application/json; charset=utf-8');
        $httpCode = in_array($code, [402, 409, 422], true) ? $code : 500;
        http_response_code($httpCode);
        echo json_encode([
            'success' => false,
            'error' => $mensaje,
            'code' => $code,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    error_log('[RESERVA ERROR] ' . $mensaje);

    if ($code === 409 && $mensaje === 'Ya tienes una reserva activa para hoy') {
        $_SESSION['flash_message'] = [
            'tipo' => 'error',
            'texto' => 'Ya tienes una reserva activa para hoy. No puedes reservar otra.',
        ];
    } elseif ($code === 409) {
        $_SESSION['flash_message'] = [
            'tipo' => 'error',
            'texto' => 'Lo sentimos, los cupos para hoy están agotados.',
        ];
    } elseif ($code === 400) {
        http_response_code(400);
        $_SESSION['flash_message'] = [
            'tipo' => 'error',
            'texto' => $mensaje,
        ];
        header('Location: index.php#billetera');
        exit;
    } elseif ($code === 402) {
        $_SESSION['flash_message'] = [
            'tipo' => 'error',
            'texto' => 'Tu saldo no alcanza para pagar el almuerzo. Recarga tu billetera e inténtalo de nuevo.',
        ];
        header('Location: index.php#billetera');
        exit;
    } else {
        $_SESSION['flash_message'] = [
            'tipo' => 'error',
            'texto' => 'No se pudo completar la reserva. Intenta nuevamente.',
        ];
    }

    header('Location: index.php');
    exit;
}
