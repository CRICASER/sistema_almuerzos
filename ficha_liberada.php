<?php
require_once 'config/seguridad.php';
iniciar_sesion_segura();
require_once 'config/database.php';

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
$configFile = __DIR__ . '/config/config.local.php';
$cfg        = file_exists($configFile) ? require $configFile : [];
$minutos    = (int) ($cfg['app']['tiempo_expiracion_min'] ?? 30);

$ts_creacion   = strtotime($reserva_liberada['fecha_creacion']);
$ts_expiracion = $ts_creacion + ($minutos * 60);

$hora_reserva   = date('h:i A', $ts_creacion);
$hora_expiracion = date('h:i A', $ts_expiracion);
$codigo_ficha   = $reserva_liberada['codigo_ficha'];
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Ficha Liberada | SENA</title>
    <link rel="stylesheet" href="assets/css/estilos.css">
</head>
<body>

    <div class="app-container">
        
        <!-- Header Simplificado -->
        <header class="app-header-simple">
            <div class="logo-container">
                <strong class="logo-sena">SENA</strong>
                <div class="logo-divider"></div>
                <div class="logo-text">
                    <span>BIENESTAR AL APRENDIZ</span>
                </div>
            </div>
        </header>

        <?php require_once __DIR__ . '/views/partials/sidebar.php'; ?>

        <main class="app-main">
            
            <!-- Texto de Estado -->
            <p class="status-text-red">ESTADO: TIEMPO AGOTADO</p>

            <!-- Caja de Error (Ficha Liberada) -->
            <div class="alert-box-danger">
                <h1 class="danger-title"><?= htmlspecialchars($codigo_ficha, ENT_QUOTES, 'UTF-8') ?><br>Liberada</h1>
                <p class="danger-text">SE SUPERÓ EL LÍMITE DE <?= (int)$minutos ?> MINUTOS SIN CONFIRMAR EL PAGO</p>
            </div>

            <!-- Detalles del Ticket -->
            <div class="details-container">
                <div class="detail-row">
                    <span class="detail-label">HORA DE RESERVA:</span>
                    <span class="detail-value"><?= htmlspecialchars($hora_reserva, ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <div class="detail-row">
                    <span class="detail-label">HORA DE EXPIRACIÓN:</span>
                    <span class="detail-value"><?= htmlspecialchars($hora_expiracion, ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <div class="detail-row" style="border-bottom: none;">
                    <span class="detail-label">CUPOS ACTUALES<br>DISPONIBLES:</span>
                    <span class="detail-value-large"><?= $cupos_disponibles ?> / <?= $cupo_max ?></span>
                </div>
            </div>

            <!-- Botón de Acción -->
            <button class="btn-dark" onclick="window.location.href='index.php'">Volver a Intentar Reserva</button>

        </main>
    </div>

</body>
</html>
