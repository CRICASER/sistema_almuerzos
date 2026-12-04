<?php
declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

// Limpieza de buffers para asegurar salida JSON pura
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
    // Método permitido (auth -> role:aprendiz -> csrf ya validados en el Router).
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        json(['success' => false, 'error' => 'Método no permitido', 'code' => 'METHOD_NOT_ALLOWED'], 405);
    }

    $idUsuario = (int) $_SESSION['id_usuario'];

    // Leer payload raw JSON si existe
    $raw = file_get_contents('php://input');
    $json = json_decode($raw, true);
    if (!is_array($json)) {
        $json = [];
    }

    // El modelo genera el QR criptográfico internamente dentro de la transacción.
    // Pasamos cadena vacía por compatibilidad de firma; el modelo provee el token.
    $qrTokenHash = '';

    $fechaHoy = date('Y-m-d');
    $usarSaldoRaw = $json['usar_saldo'] ?? ($_POST['usar_saldo'] ?? false);
    $usarSaldo = ($usarSaldoRaw === true || $usarSaldoRaw === 1 || $usarSaldoRaw === '1');

    try {
        $reserva = ReservaModel::crearReservaTransaccional($pdo, $idUsuario, $fechaHoy, $qrTokenHash, $usarSaldo);
    } catch (Exception $e) {
        $codeEx = (int)$e->getCode();
        $msg = $e->getMessage();
        if ($codeEx === 400) {
            json([
                'success' => false,
                'error' => $msg,
                'code' => 'RECARGA_PENDIENTE',
            ], 400);
        }
        if ($codeEx === 402) {
            json([
                'success' => false,
                'error' => $msg,
                'code' => 'INSUFFICIENT_BALANCE',
            ], 402);
        }
        if ($codeEx === 409) {
            // Distinguir entre "Ya tienes..." y "Cupos agotados" por mensaje esperado
            $label = stripos($msg, 'Ya tienes') !== false ? 'ALREADY_RESERVED' : 'NO_CUPOS';
            json(['success' => false, 'error' => $msg, 'code' => $label], 409);
        }
        json(['success' => false, 'error' => 'Error creando la reserva', 'code' => 'SERVER_ERROR'], 500);
    }

    // Usar el token QR generado por el modelo dentro de la transacción.
    $qrDataUri = '';
    if (isset($reserva['qr_token']) && $reserva['qr_token'] !== '') {
        try {
            $qrDataUri = qr_data_uri($reserva['qr_token'], 6, 4);
        } catch (Throwable $e) {
            $qrDataUri = 'data:application/octet-stream;base64,' . base64_encode($reserva['qr_token']);
        }
    }

    // Actualizar sesión
    $_SESSION['tiene_ficha'] = true;
    $_SESSION['id_reserva'] = (int)$reserva['id'];
    $_SESSION['codigo_ficha'] = '#' . str_pad((string)$reserva['consecutivo'], 3, '0', STR_PAD_LEFT);
    $_SESSION['qr_token'] = $reserva['qr_token'] ?? '';
    $_SESSION['qr_reserva_id'] = (int)$reserva['id'];

    // Responder
    json([
        'success' => true,
        'data' => [
            'reservaId' => (int)$reserva['id'],
            'consecutivo' => (int)$reserva['consecutivo'],
            'fecha' => $reserva['fecha'],
            'estado' => $reserva['estado'],
            'qrBase64' => $qrDataUri,
            'qr_token' => $reserva['qr_token'] ?? '',
            'pagoConSaldo' => (bool) ($reserva['pago_con_saldo'] ?? false),
            'saldoRestante' => $reserva['saldo_restante'] ?? null,
        ]
    ], 201);

} catch (Throwable $e) {
    error_log('[RESERVAR API ERROR] ' . $e->getMessage());
    json(['success' => false, 'error' => 'Error interno del servidor', 'code' => 'SERVER_ERROR'], 500);
}


