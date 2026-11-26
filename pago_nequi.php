<?php
require_once 'config/seguridad.php';
iniciar_sesion_segura();
if (!isset($_SESSION['usuario_nombre']) || !isset($_SESSION['id_usuario'])) {
    header("Location: login.php");
    exit;
}

// Si no tiene ficha en sesión, redirigir al index
if (empty($_SESSION['codigo_ficha']) || empty($_SESSION['id_reserva'])) {
    header("Location: index.php");
    exit;
}

$codigo_ficha = htmlspecialchars($_SESSION['codigo_ficha'], ENT_QUOTES, 'UTF-8');
$qr_data = urlencode("NequiPagoSena_" . str_replace('#', '', $codigo_ficha));
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pagar con Nequi | SENA</title>
    <link rel="stylesheet" href="assets/css/estilos.css">
</head>
<body>

    <div class="app-container">
        
        <header class="app-header-simple">
            <a href="index.php" class="back-link">← Volver al inicio</a>
        </header>

        <?php include 'sidebar.php'; ?>

        <main class="app-main">
            
            <!-- Caja de Advertencia (Igual que en efectivo) -->
            <div class="alert-box-warning alert-banner">
                <p class="alert-title">TIEMPO LÍMITE DE PAGO: 29:45 MIN</p>
                <p class="alert-text">SI NO PAGAS EN 30 MIN, LA FICHA <?= $codigo_ficha ?> SE LIBERA AUTOMÁTICAMENTE</p>
            </div>

            <!-- Título Principal -->
            <div class="page-header">
                <h1 class="page-title" style="font-size: 2.2rem; margin-bottom: 0.2rem;">Completar Pago ·<br>$2.000 COP</h1>
                <p class="page-subtitle" style="margin-bottom: 2rem;">VENTANA DE COMPRA HABILITADA:<br>08:00 AM - 09:00 AM</p>
            </div>

                        <!-- Control Segmentado (Pestañas) -->
            <div class="segmented-control mb-4">
                <label class="segment-option">
                    <!-- Este está checked, no hace falta onclick -->
                    <input type="radio" name="metodo_pago" value="nequi" checked>
                    <span>QR NEQUI</span>
                </label>
                <label class="segment-option">
                    <!-- AGREGAMOS EL ONCLICK AQUÍ -->
                    <input type="radio" name="metodo_pago" value="efectivo" onclick="window.location.href='pago_efectivo.php'">
                    <span>EFECTIVO EN CAJA</span>
                </label>
            </div>

            <!-- Sección del Código QR -->
            <div class="qr-payment-section">
                <!-- Contenedor blanco para el QR -->
                <div class="qr-box">
                    <!-- Usamos una API para generar un QR real con el código de ficha dinámico -->
                    <img src="https://api.qrserver.com/v1/create-qr-code/?size=200x200&data=<?= $qr_data ?>" alt="Código QR Nequi">
                </div>
                
                <p class="qr-phone">300 123 4567 · COCINA SENA</p>
                <p class="qr-disclaimer">QR DE DEMOSTRACIÓN · NO REALIZAR PAGOS</p>
            </div>

            <!-- Botones de Acción (Formulario POST seguro) -->
            <form action="procesar_pago.php" method="POST" style="margin-top: 1rem; margin-bottom: 0.5rem;">
                <?= csrf_field() ?>
                <button type="submit" class="btn-outline-primary" style="width: 100%;">Subir Comprobante / Ya Pagué</button>
            </form>
            
            <p class="helper-text">
                Si pagas en efectivo, acércate a bienestar al aprendiz antes de 30 min para que el administrador active tu ficha.
            </p>

            <a href="index.php" class="btn-text-danger" style="text-align: left;">Cancelar Reserva Ahora</a>

        </main>
    </div>

</body>
</html>