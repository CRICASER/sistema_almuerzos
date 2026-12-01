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
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Completar Pago | SENA</title>
    <link rel="stylesheet" href="assets/css/estilos.css">
</head>
<body>

    <div class="app-container">
        
        <header class="app-header-simple">
            <a href="index.php" class="back-link">← Volver al inicio</a>
        </header>

        <?php include 'sidebar.php'; ?>

        <main class="app-main">
            
            <!-- Caja de Advertencia / Tiempo Límite -->
            <div class="alert-box-warning alert-banner">
                <p class="alert-title">TIEMPO LÍMITE DE PAGO: 29:45 MIN</p>
                <p class="alert-text">SI NO PAGAS EN 30 MIN, LA FICHA <?= $codigo_ficha ?> SE LIBERA AUTOMÁTICAMENTE.</p>
            </div>

            <div class="alert-banner" style="background: #fff3cd; border: 1px solid #ffc107; color: #856404; padding: 1rem; border-radius: 8px; margin-bottom: 1.5rem;">
                <p style="margin:0; font-weight:700;">Estado: Pendiente de pago en caja</p>
                <p style="margin:0.5rem 0 0;">Tu reserva permanece <strong>Pendiente de pago en caja</strong> hasta que un operador o administrador confirme la recepción del pago en el punto autorizado. Presenta tu documento o código de ficha y espera la confirmación.</p>
            </div>

            <!-- Título Principal -->
            <div class="page-header">
                <h1 class="page-title" style="font-size: 2.2rem; margin-bottom: 0.2rem;">Completar Pago ·<br>$2.000 COP</h1>
                <p class="page-subtitle" style="margin-bottom: 2rem;">VENTANA DE COMPRA HABILITADA:<br>08:00 AM - 11:30 AM</p>
            </div>

                        <!-- Control Segmentado (Pestañas) -->
            <div class="segmented-control mb-4">
                <label class="segment-option">
                    <!-- AGREGAMOS EL ONCLICK AQUÍ -->
                    <input type="radio" name="metodo_pago" value="nequi" onclick="window.location.href='pago_nequi.php'">
                    <span>QR NEQUI</span>
                </label>
                <label class="segment-option">
                    <!-- Este está checked, no hace falta onclick -->
                    <input type="radio" name="metodo_pago" value="efectivo" checked>
                    <span>EFECTIVO EN CAJA</span>
                </label>
            </div>

            <!-- Tarjeta de Instrucciones de Pago -->
            <div class="payment-card">
                <p class="payment-label">CÓDIGO EN CAJA:</p>
                <h2 class="payment-code"><?= $codigo_ficha ?></h2>
                
                <hr class="divider">
                
                <p class="payment-label">MONTO EXACTO</p>
                <h2 class="payment-amount">$2.000 <span style="font-size: 1rem;">COP</span></h2>
                
                <hr class="divider">
                
                <p class="payment-instructions">
                    Acércate al punto de pago de la cafetería, dicta tu número de documento o ficha <?= $codigo_ficha ?> y espera a que el operador o administrador confirme tu pago. <strong>La reserva seguirá Pendiente de pago en caja hasta esa aprobación.</strong>
                </p>
            </div>

            <!-- Botones de Acción -->
            <form action="procesar_pago.php" method="POST" style="margin-bottom: 0.5rem;">
                <?= csrf_field() ?>
                <button type="submit" class="btn-outline-primary" style="width: 100%;">Ya pagué en caja (solicitar confirmación)</button>
            </form>
            <a href="index.php" class="btn-text-danger">Cancelar Reserva Ahora</a>

        </main>
    </div>

</body>
</html>