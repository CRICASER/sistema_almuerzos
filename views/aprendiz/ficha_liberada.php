<?php
if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Ficha Liberada | SENA</title>
    <link rel="stylesheet" href="<?= e(asset('css/estilos.css')) ?>">
    <link rel="icon" href="assets/img/icon-192.png" type="image/png">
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

        <?php require_once BASE_PATH . '/views/partials/sidebar.php'; ?>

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