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
    <title>Menú de Hoy | SENA</title>
    <link rel="stylesheet" href="assets/css/estilos.css">
    <script type="speculationrules">
    {
      "prerender": [{
        "source": "list",
        "urls": ["index.php", "ficha_liberada.php"]
      }]
    }
    </script>
</head>
<body>

    <div class="app-container">
        
        <!-- Header con Volver y Fecha/Precio -->
        <header class="app-header-simple flex-between">
            <a href="index.php" class="back-link">← Volver</a>
            <span class="header-info-text">FECHA: MIÉRCOLES 18 NOV · $2.000 COP</span>
        </header>

        <?php include 'sidebar.php'; ?>

        <main class="app-main">
            <!-- Título -->
            <div class="page-header">
                <h1 class="page-title">Menú de Hoy</h1>
                <p class="page-subtitle">MINUTA OFICIAL ·<br>BIENESTAR AL APRENDIZ</p>
            </div>

            <!-- Imagen del Almuerzo -->
            <div class="menu-image-container">
                <span class="badge-foto">FOTO REAL DEL DÍA</span>
                <!-- Imagen de referencia (puedes cambiarla por una tuya) -->
                <img src="https://images.unsplash.com/photo-1546069901-ba9599a7e63c?q=80&w=1000&auto=format&fit=crop" alt="Almuerzo del día" class="menu-image">
            </div>
            <p class="image-disclaimer">VISTA PREVIA · IMAGEN GENERADA DE REFERENCIA</p>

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
            <a href="pago_efectivo.php" class="btn-primary" style="display:block; text-align:center; text-decoration:none;">Reservar Este Almuerzo</a>

        </main>
    </div>

</body>
</html>