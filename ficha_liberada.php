<?php
require_once 'config/seguridad.php';
iniciar_sesion_segura();
if (!isset($_SESSION['usuario_nombre'])) {
    header("Location: login.php");
    exit;
}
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

        <?php include 'sidebar.php'; ?>

        <main class="app-main">
            
            <!-- Texto de Estado -->
            <p class="status-text-red">ESTADO: TIEMPO AGOTADO</p>

            <!-- Caja de Error (Ficha Liberada) -->
            <div class="alert-box-danger">
                <h1 class="danger-title">Ficha #034<br>Liberada</h1>
                <p class="danger-text">SE SUPERÓ EL LÍMITE DE 30 MINUTOS SIN CONFIRMAR EL PAGO</p>
            </div>

            <!-- Detalles del Ticket -->
            <div class="details-container">
                <div class="detail-row">
                    <span class="detail-label">HORA DE RESERVA:</span>
                    <span class="detail-value">09:00 AM</span>
                </div>
                <div class="detail-row">
                    <span class="detail-label">HORA DE EXPIRACIÓN:</span>
                    <span class="detail-value">09:15 AM</span>
                </div>
                <div class="detail-row">
                    <span class="detail-label">MÉTODO SELECCIONADO:</span>
                    <span class="detail-value">QR NEQUI<br><small>(SIN COMPROBANTE)</small></span>
                </div>
                <div class="detail-row" style="border-bottom: none;">
                    <span class="detail-label">CUPOS ACTUALES<br>DISPONIBLES:</span>
                    <span class="detail-value-large">19 / 100</span>
                </div>
            </div>

            <!-- Botón de Acción (Verde Oscuro) -->
            <button class="btn-dark" onclick="window.location.href='index.php'">Volver a Intentar Reserva</button>

        </main>
    </div>

</body>
</html>
