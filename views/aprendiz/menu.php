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
    <title>Menú de Hoy | SENA</title>
    <link rel="stylesheet" href="<?= e(asset('css/estilos.css')) ?>">
    <script type="speculationrules">
    {
      "prerender": [{
        "source": "list",
        "urls": ["index.php"]
      }]
    }
    </script>
    <link rel="icon" href="assets/img/icon-192.png" type="image/png">
</head>
<body>

    <div class="app-container">

        <!-- Header institucional unificado (idéntico en index.php) -->
        <header class="app-header">
            <div class="logo-container">
                <strong class="logo-sena">SENA</strong>
                <div class="logo-divider"></div>
                <div class="logo-text">
                    <span>BIENESTAR AL APRENDIZ</span>
                    <span>ALMUERZOS SUBSIDIADOS</span>
                </div>
            </div>
            <div class="header-user">
                <div class="header-user__identity">
                    <span class="header-user__greeting">Hola, <?= htmlspecialchars($nombre_usuario, ENT_QUOTES, 'UTF-8'); ?></span>
                    <span class="header-user__role">Aprendiz</span>
                </div>
                <form action="logout.php" method="POST" class="header-user__logout">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn-salir">Cerrar Sesión</button>
                </form>
            </div>
        </header>

        <?php require_once BASE_PATH . '/views/partials/sidebar.php'; ?>

        <main class="app-main">
            <!-- Título -->
            <div class="page-header">
                <h1 class="page-title">Menú de Hoy</h1>
                <p class="page-subtitle">MINUTA OFICIAL · BIENESTAR AL APRENDIZ</p>
                <p class="menu-meta">
                    <span><?= htmlspecialchars($fecha_menu, ENT_QUOTES, 'UTF-8'); ?></span>
                    <span class="menu-meta__price">$2.000 COP</span>
                </p>
            </div>

            <!-- Imagen del Almuerzo -->
            <div class="menu-image-container">
                <span class="badge-foto">FOTO REAL DEL DÍA</span>
                <img src="https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=1000&auto=format&fit=crop" alt="Almuerzo del día" class="menu-image">
            </div>

            <!-- Lista de Ingredientes -->
            <ul class="menu-list">
                <li>
                    <span class="menu-label">PROTEÍNA:</span>
                    <span class="menu-value">Pechuga a la plancha (150g)</span>
                </li>
                <li>
                    <span class="menu-label">PRINCIPIO:</span>
                    <span class="menu-value">Lentejas guisadas</span>
                </li>
                <li>
                    <span class="menu-label">ACOMPAÑAMIENTO:</span>
                    <span class="menu-value">Arroz blanco y tajada madura</span>
                </li>
                <li>
                    <span class="menu-label">BEBIDA:</span>
                    <span class="menu-value">Jugo natural de guayaba</span>
                </li>
            </ul>

            <!-- Botón de Reserva -->
            <a href="pago_efectivo.php" class="btn-primary btn-full">Reservar este almuerzo</a>

        </main>
    </div>

</body>
</html>