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

// Validar autenticación y reserva en sesión
if (!isset($_SESSION['id_usuario']) || !isset($_SESSION['id_reserva'])) {
    header('Location: index.php');
    exit;
}

$id_usuario = (int)$_SESSION['id_usuario'];
$id_reserva = (int)$_SESSION['id_reserva'];

try {
    // Actualizar la reserva a pagado únicamente para este usuario
    $stmt = $pdo->prepare("UPDATE reservas SET estado = 'pagado' WHERE id = :id_reserva AND id_usuario = :id_usuario");
    $stmt->execute([
        ':id_reserva' => $id_reserva,
        ':id_usuario' => $id_usuario
    ]);

    $_SESSION['flash_message'] = [
        'tipo'  => 'exito',
        'texto' => '¡Pago confirmado con éxito! Tu almuerzo ha sido reservado.'
    ];
    $_SESSION['tiene_ficha'] = true;

    header('Location: index.php');
    exit;

} catch (PDOException $e) {
    $_SESSION['flash_message'] = [
        'tipo'  => 'error',
        'texto' => 'Error al procesar el pago. Por favor intenta de nuevo.'
    ];
    header('Location: index.php');
    exit;
}
