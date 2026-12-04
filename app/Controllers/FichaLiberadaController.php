<?php
declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

require_once BASE_PATH . '/config/seguridad.php';
iniciar_sesion_segura();
require_once BASE_PATH . '/config/database.php';

// Solo usuarios autenticados pueden ver esta página
if (!isset($_SESSION['id_usuario'])) {
    header("Location: login.php");
    exit;
}

$id_usuario = (int) $_SESSION['id_usuario'];
$fecha_hoy  = date('Y-m-d');

$reserva_liberada   = null;
$cupos_disponibles  = 0;

try {
    // Buscar la última reserva 'liberado' del usuario para hoy
    $stmt = $pdo->prepare("
        SELECT codigo_ficha, fecha_creacion
        FROM   reservas
        WHERE  id_usuario = :id
        AND    fecha       = :fecha
        AND    estado      = 'liberado'
        ORDER  BY id DESC
        LIMIT  1
    ");
    $stmt->execute([':id' => $id_usuario, ':fecha' => $fecha_hoy]);
    $reserva_liberada = $stmt->fetch();

    // Si no hay reserva liberada para este usuario hoy, no tiene sentido estar aquí
    if (!$reserva_liberada) {
        header("Location: index.php");
        exit;
    }

    // Calcular cupos disponibles en tiempo real
    $stmt_cupos = $pdo->prepare("
        SELECT COUNT(*)
        FROM   reservas
        WHERE  fecha   = :fecha
        AND    estado != 'liberado'
    ");
    $stmt_cupos->execute([':fecha' => $fecha_hoy]);
    $reservas_activas  = (int) $stmt_cupos->fetchColumn();

    // Leer cupo máximo desde cupos_dia si existe, o usar 100 por defecto
    $stmt_max = $pdo->prepare("SELECT cupo_maximo FROM cupos_dia WHERE fecha = :fecha");
    $stmt_max->execute([':fecha' => $fecha_hoy]);
    $cupo_max = (int) ($stmt_max->fetchColumn() ?: 100);

    $cupos_disponibles = max(0, $cupo_max - $reservas_activas);

} catch (PDOException $e) {
    error_log("[FICHA_LIBERADA ERROR] " . $e->getMessage());
    // Si hay error de BD, redirigir al inicio en lugar de mostrar datos vacíos
    header("Location: index.php");
    exit;
}

// Calcular hora de expiración (creacion + tiempo configurado)
$configFile = BASE_PATH . '/config/config.local.php';
$cfg        = file_exists($configFile) ? require $configFile : [];
$minutos    = (int) ($cfg['app']['tiempo_expiracion_min'] ?? 30);

$ts_creacion   = strtotime($reserva_liberada['fecha_creacion']);
$ts_expiracion = $ts_creacion + ($minutos * 60);

$hora_reserva   = date('h:i A', $ts_creacion);
$hora_expiracion = date('h:i A', $ts_expiracion);
$codigo_ficha   = $reserva_liberada['codigo_ficha'];

require BASE_PATH . '/views/aprendiz/ficha_liberada.php';
