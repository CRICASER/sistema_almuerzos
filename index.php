<?php
require_once 'config/seguridad.php';
iniciar_sesion_segura();
require_once 'config/database.php';
require_once 'config/reservas.php';

// Si alguien intenta entrar directo a index.php sin loguearse, lo devolvemos al login
if (!isset($_SESSION['usuario_nombre']) || !isset($_SESSION['id_usuario'])) {
    header("Location: login.php");
    exit;
}

$id_usuario     = (int)$_SESSION['id_usuario'];
$nombre_usuario = $_SESSION['usuario_nombre'];

// Expiración perezosa: libera las fichas pendientes que superaron el límite de tiempo
liberar_reservas_vencidas($pdo);

// Extraer y limpiar mensajes flash
$flash_tipo  = $_SESSION['flash_message']['tipo'] ?? null;
$flash_texto = $_SESSION['flash_message']['texto'] ?? null;
unset($_SESSION['flash_message']);

$fecha_hoy = date('Y-m-d');
$cupos_disponibles = 100;
$tiene_ficha = false;
$codigo_ficha = null;
$estado_reserva = null;
$user_doc = $_SESSION['documento'] ?? '';
$user_jornada = 'MAÑANA';

try {
    // 1. Calcular cupos disponibles reales
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM reservas WHERE fecha = :fecha AND estado != 'liberado'");
    $stmt->execute([':fecha' => $fecha_hoy]);
    $reservas_hoy = (int)$stmt->fetchColumn();
    $cupos_disponibles = max(0, 100 - $reservas_hoy);

    // 2. Verificar si el usuario tiene reserva activa hoy
    $stmt_res = $pdo->prepare("SELECT * FROM reservas WHERE id_usuario = :id_usuario AND fecha = :fecha AND estado != 'liberado' ORDER BY id DESC LIMIT 1");
    $stmt_res->execute([':id_usuario' => $id_usuario, ':fecha' => $fecha_hoy]);
    $reserva = $stmt_res->fetch();

    if ($reserva) {
        $tiene_ficha = true;
        $codigo_ficha = $reserva['codigo_ficha'];
        $estado_reserva = $reserva['estado'];
        $_SESSION['tiene_ficha']  = true;
        $_SESSION['id_reserva']   = $reserva['id'];
        $_SESSION['codigo_ficha'] = $codigo_ficha;
    } else {
        $tiene_ficha = false;
        $_SESSION['tiene_ficha'] = false;
        unset($_SESSION['id_reserva'], $_SESSION['codigo_ficha']);
    }

    // 3. Traer datos complementarios del usuario
    $stmt_u = $pdo->prepare("SELECT documento, jornada, nombre_completo FROM usuarios WHERE id = :id");
    $stmt_u->execute([':id' => $id_usuario]);
    $u_data = $stmt_u->fetch();
    if ($u_data) {
        $user_doc = $u_data['documento'];
        $user_jornada = strtoupper($u_data['jornada']);
        $nombre_usuario = $u_data['nombre_completo'];
    }

} catch (PDOException $e) {
    $cupos_disponibles = 0;
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Bienestar al Aprendiz | SENA</title>
    <link rel="stylesheet" href="assets/css/estilos.css">
    <script type="speculationrules">
    {
      "prerender": [{
        "source": "list",
        "urls": ["menu.php", "pago_efectivo.php"]
      }]
    }
    </script>
</head>
<body>

    <div class="app-container">
        <!-- Header -->
        <header class="app-header">
            <div class="logo-container">
                <strong class="logo-sena">SENA</strong>
                <div class="logo-divider"></div>
                <div class="logo-text">
                    <span>BIENESTAR AL APRENDIZ</span>
                    <span>ALMUERZOS SUBSIDIADOS</span>
                </div>
            </div>
            <a href="logout.php" class="btn-salir">Salir</a>
        </header>

        <?php include 'sidebar.php'; ?>

        <main class="app-main">
            <!-- Saludo -->
            <div class="greeting-section">
                <h1>Hola, <?= htmlspecialchars($nombre_usuario, ENT_QUOTES, 'UTF-8'); ?></h1>
                <p class="date-text">JORNADA: <?= htmlspecialchars($user_jornada, ENT_QUOTES, 'UTF-8'); ?></p>
                <p class="subtitle">Tu almuerzo, sin hacer fila.</p>
            </div>

            <?php if (isset($flash_texto)): ?>
                <div class="alert-box-<?= $flash_tipo === 'exito' ? 'success' : 'danger' ?>" style="margin-bottom: 16px;">
                    <p style="margin: 0; font-size: 0.875rem; font-weight: 600;"><?= htmlspecialchars($flash_texto, ENT_QUOTES, 'UTF-8'); ?></p>
                </div>
            <?php endif; ?>

            <!-- Contador de Cupos -->
            <div class="quota-section">
                <div class="quota-header">
                    <span class="quota-label">ALMUERZO DE HOY</span>
                    <span class="quota-price">$2.000 COP</span>
                </div>
                <div class="quota-number">
                    <?= $cupos_disponibles ?> <span class="quota-total">/ 100</span> <span class="quota-text">CUPOS</span>
                </div>
                <p class="quota-desc">DISPONIBLES · EN TIEMPO REAL</p>
            </div>

            <?php if (!$tiene_ficha): ?>
                <?php if ($cupos_disponibles > 0): ?>
                    <form action="reservar.php" method="POST" style="margin-bottom: 1.5rem;">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn-primary btn-full">Reservar Ficha Ahora</button>
                    </form>
                <?php else: ?>
                    <button type="button" class="btn-dark btn-full" disabled style="opacity: 0.5; cursor: not-allowed; margin-bottom: 1.5rem;">Cupos Agotados por Hoy</button>
                <?php endif; ?>
            <?php else: ?>
                <?php if ($estado_reserva === 'pendiente'): ?>
                    <a href="pago_efectivo.php" class="btn-outline-primary" style="display:block; text-align:center; text-decoration:none; margin-bottom: 1.5rem;">Completar Pago de tu Ficha (<?= htmlspecialchars($codigo_ficha, ENT_QUOTES, 'UTF-8') ?>)</a>
                <?php endif; ?>
            <?php endif; ?>
            
            <!-- Título de la Ficha -->
            <div class="section-title-row">
                <span>01 / TU FICHA DIGITAL</span>
            </div>

            <!-- LÓGICA PHP PARA MOSTRAR UN ESTADO U OTRO -->
            <?php if ($tiene_ficha): ?>
                
                <!-- TICKET (Si ya reservó) -->
                <div class="ticket-card">
                    <div class="ticket-top">
                        <div class="ticket-header">
                            <span class="ticket-brand">SENA / ALIMENTACIÓN</span>
                            <span class="ticket-warning"><?= $estado_reserva === 'pagado' ? 'PAGADO' : 'PENDIENTE DE PAGO' ?></span>
                        </div>
                        <h3 class="ticket-title">FICHA <?= htmlspecialchars($codigo_ficha ?? '#000', ENT_QUOTES, 'UTF-8') ?></h3>
                        <div class="ticket-info-row">
                            <span>JORNADA: <?= htmlspecialchars($user_jornada, ENT_QUOTES, 'UTF-8'); ?></span>
                            <span>$2.000</span>
                        </div>
                    </div>
                    <div class="ticket-bottom">
                        <div class="ticket-user">
                            <p class="small-label">NOMBRE COMPLETO</p>
                            <p class="user-name"><?= htmlspecialchars($nombre_usuario, ENT_QUOTES, 'UTF-8'); ?></p>
                            <p class="user-doc">DOC. <?= htmlspecialchars($user_doc, ENT_QUOTES, 'UTF-8'); ?></p>
                        </div>
                        <div class="ticket-qr-section">
                            <div class="qr-container">
                                <img src="https://api.qrserver.com/v1/create-qr-code/?size=100x100&data=Ficha<?= urlencode(str_replace('#', '', $codigo_ficha ?? '')) ?>" alt="Código QR">
                            </div>
                            <div class="qr-instructions">
                                <p>PRESENTA TU QR<br>EN CAFETERÍA</p>
                                <p class="qr-validity"><?= $estado_reserva === 'pagado' ? 'PAGO VERIFICADO' : 'PAGO PENDIENTE' ?></p>
                            </div>
                        </div>
                    </div>
                </div>
                <p class="ticket-disclaimer">RESERVA OFICIAL DE BIENESTAR AL APRENDIZ.</p>

            <?php else: ?>
                
                <!-- ESTADO VACÍO (Si no ha reservado) -->
                <div class="empty-ticket-state">
                    <h3>SIN FICHA ASIGNADA HOY</h3>
                    <p>Presiona Reservar Ficha Ahora para generar tu pase digital y código QR</p>
                </div>

            <?php endif; ?>

            <!-- Enlace de ayuda -->
            <a href="#" class="help-link">¿Necesitas ayuda? Acércate a Bienestar al Aprendiz.</a>

        </main>
    </div>

</body>
</html>