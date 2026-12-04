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

// 1. Validar que sea petición POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

// 2. Validar token CSRF (obligatorio en toda mutación)
csrf_verificar();

// 3. Validar autenticación y reserva en sesión
if (!isset($_SESSION['id_usuario']) || !isset($_SESSION['id_reserva'])) {
    header('Location: index.php');
    exit;
}

$id_usuario = (int) $_SESSION['id_usuario'];
$id_reserva = (int) $_SESSION['id_reserva'];

// Allowlist explícita: solo administrador y cocina pueden procesar pagos automáticos.
$rol = $_SESSION['rol'] ?? '';
if (!in_array($rol, ['administrador', 'cocina'], true)) {
    $_SESSION['flash_message'] = [
        'tipo'  => 'error',
        'texto' => 'No tiene permisos para acceder a esta sección.'
    ];
    header('Location: index.php');
    exit;
}

try {
    // 4. Blindaje IDOR: cargar la reserva validando que pertenezca al usuario
    //    de la sesión. Nunca se actualiza una reserva ajena.
    $stmt = $pdo->prepare("
        SELECT id, codigo_ficha, estado, fecha_creacion
        FROM reservas
        WHERE id = :id_reserva AND id_usuario = :id_usuario
        LIMIT 1
    ");
    $stmt->execute([
        ':id_reserva' => $id_reserva,
        ':id_usuario' => $id_usuario
    ]);
    $reserva = $stmt->fetch();

    // Reserva inexistente o de otro usuario: se descarta silenciosamente
    if (!$reserva) {
        $_SESSION['flash_message'] = [
            'tipo'  => 'error',
            'texto' => 'No encontramos una reserva activa asociada a tu cuenta. Vuelve a la pantalla principal y reserva tu almuerzo.'
        ];
        header('Location: index.php');
        exit;
    }

    // 5. Validar estado actual: solo se puede pagar una reserva 'pendiente'
    if ($reserva['estado'] === 'liberado') {
        $_SESSION['flash_message'] = [
            'tipo'  => 'error',
            'texto' => 'Tu ficha fue liberada por límite de tiempo. Reserva de nuevo.'
        ];
        header('Location: ficha_liberada.php');
        exit;
    }

    if ($reserva['estado'] !== 'pendiente') {
        $_SESSION['flash_message'] = [
            'tipo'  => 'exito',
            'texto' => 'Tu ficha ya se encuentra pagada. Presenta tu QR en la cafetería.'
        ];
        header('Location: index.php');
        exit;
    }

    // 6. Validar la ventana temporal de pago.
    //    El límite se calcula EN PHP (nunca NOW() - INTERVAL en SQL) usando el
    //    valor configurado en app.tiempo_expiracion_min.
    $configFile = BASE_PATH . '/config/config.local.php';
    $cfg        = file_exists($configFile) ? require $configFile : [];
    $minutos    = (int) ($cfg['app']['tiempo_expiracion_min'] ?? 30);

    $limite_pago = date('Y-m-d H:i:s', strtotime("-{$minutos} minutes"));
    $creacion    = $reserva['fecha_creacion'];

    if (strtotime($creacion) < strtotime($limite_pago)) {
        // La ficha venció por tiempo sin pago: se libera y se informa al usuario
        $stmt_lib = $pdo->prepare("
            UPDATE reservas
            SET estado = 'liberado'
            WHERE id = :id AND id_usuario = :id_usuario AND estado = 'pendiente'
        ");
        $stmt_lib->execute([
            ':id'         => $id_reserva,
            ':id_usuario' => $id_usuario
        ]);

        registrar_auditoria(
            $pdo,
            $id_usuario,
            'PAGO_EXPIRADO',
            'Intento de pago fuera de la ventana de ' . $minutos . ' min para la ficha ' . $reserva['codigo_ficha']
        );

        $_SESSION['flash_message'] = [
            'tipo'  => 'error',
            'texto' => 'Se agotó el tiempo límite de pago. Tu ficha fue liberada.'
        ];
        header('Location: ficha_liberada.php');
        exit;
    }

    // 7. Marcar la reserva como pagada (con ownership y estado como condiciones)
    $stmt_pago = $pdo->prepare("
        UPDATE reservas
        SET estado = 'pagado'
        WHERE id = :id_reserva AND id_usuario = :id_usuario AND estado = 'pendiente'
    ");
    $stmt_pago->execute([
        ':id_reserva' => $id_reserva,
        ':id_usuario' => $id_usuario
    ]);

    if ($stmt_pago->rowCount() > 0) {
        // Auditoría: pago confirmado
        registrar_auditoria(
            $pdo,
            $id_usuario,
            'PAGO',
            'Pago confirmado de la ficha ' . $reserva['codigo_ficha'] . ' ($2.000 COP)'
        );

        $_SESSION['flash_message'] = [
            'tipo'  => 'exito',
            'titulo' => 'Pago confirmado',
 'texto' => '¡Pago confirmado con éxito! Tu almuerzo ha sido reservado.'
        ];
        $_SESSION['tiene_ficha'] = true;
    } else {
        // La reserva cambió de estado entre la lectura y la actualización
        $_SESSION['flash_message'] = [
            'tipo'  => 'warning',
            'texto' => 'No se pudo confirmar el pago porque el estado de tu ficha cambió.'
        ];
    }

    header('Location: index.php');
    exit;

} catch (PDOException $e) {
    error_log("[PAGO ERROR] " . $e->getMessage());
    $_SESSION['flash_message'] = [
        'tipo'  => 'error',
        'texto' => 'Error al procesar el pago. Por favor intenta de nuevo.'
    ];
    header('Location: index.php');
    exit;
}
