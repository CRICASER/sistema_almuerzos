<?php
require_once 'config/seguridad.php';
iniciar_sesion_segura();
require_once 'config/database.php';

// Validar que sea petición POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

csrf_verificar();

// Validar que el usuario esté autenticado
if (!isset($_SESSION['id_usuario'])) {
    header('Location: login.php');
    exit;
}

$id_usuario = (int)$_SESSION['id_usuario'];
$fecha_hoy  = date('Y-m-d');

try {
    // 1. Comprobar si el usuario ya tiene una reserva activa hoy
    $stmt = $pdo->prepare("SELECT id, codigo_ficha FROM reservas WHERE id_usuario = :id AND fecha = :fecha AND estado != 'liberado' LIMIT 1");
    $stmt->execute([':id' => $id_usuario, ':fecha' => $fecha_hoy]);
    $reserva_existente = $stmt->fetch();

    if ($reserva_existente) {
        $_SESSION['flash_message'] = [
            'tipo'  => 'error',
            'texto' => 'Ya tienes una ficha activa para hoy (' . htmlspecialchars($reserva_existente['codigo_ficha'], ENT_QUOTES, 'UTF-8') . ').'
        ];
        header('Location: index.php');
        exit;
    }

    // 2. Comprobar cupos disponibles (máximo 100)
    $stmt_cupos = $pdo->prepare("SELECT COUNT(*) FROM reservas WHERE fecha = :fecha AND estado != 'liberado'");
    $stmt_cupos->execute([':fecha' => $fecha_hoy]);
    $reservas_hoy = (int)$stmt_cupos->fetchColumn();

    if ($reservas_hoy >= 100) {
        $_SESSION['flash_message'] = [
            'tipo'  => 'error',
            'texto' => 'Lo sentimos, los cupos para hoy están agotados.'
        ];
        header('Location: index.php');
        exit;
    }

    // 3. Generar código de ficha consecutivo para la fecha actual
    $stmt_totales = $pdo->prepare("SELECT COUNT(*) FROM reservas WHERE fecha = :fecha");
    $stmt_totales->execute([':fecha' => $fecha_hoy]);
    $consecutivo = (int)$stmt_totales->fetchColumn() + 1;
    $codigo_ficha = '#' . str_pad($consecutivo, 3, '0', STR_PAD_LEFT);

    // 4. Insertar la reserva en estado pendiente
    $stmt_insert = $pdo->prepare("INSERT INTO reservas (id_usuario, fecha, estado, codigo_ficha) VALUES (:id_usuario, :fecha, 'pendiente', :codigo_ficha)");
    $stmt_insert->execute([
        ':id_usuario'   => $id_usuario,
        ':fecha'        => $fecha_hoy,
        ':codigo_ficha' => $codigo_ficha
    ]);
    $id_reserva = (int)$pdo->lastInsertId();

    // 5. Guardar estado en sesión
    $_SESSION['tiene_ficha']  = true;
    $_SESSION['id_reserva']   = $id_reserva;
    $_SESSION['codigo_ficha'] = $codigo_ficha;

    // 6. Redirigir al flujo de pago
    header('Location: pago_efectivo.php');
    exit;

} catch (PDOException $e) {
    $_SESSION['flash_message'] = [
        'tipo'  => 'error',
        'texto' => 'Ocurrió un error al procesar tu reserva. Intente nuevamente.'
    ];
    header('Location: index.php');
    exit;
}
