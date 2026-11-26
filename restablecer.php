<?php
require_once 'config/seguridad.php';
iniciar_sesion_segura();
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Restablecer Clave | SENA</title>
    <link rel="stylesheet" href="assets/css/estilos.css">
</head>
<body class="register-body">
    <header class="desktop-header">
        <div class="logo-container">
            <strong class="logo-sena">SENA</strong>
            <div class="logo-divider"></div>
            <div class="logo-text">
                <span>BIENESTAR</span>
                <span>AL APRENDIZ</span>
            </div>
        </div>
        <a href="login.php" class="back-link-top">← Volver al ingreso</a>
    </header>

    <main class="register-main" style="text-align: center; padding: 4rem 2rem;">
        <div class="register-header" style="text-align: center;">
            <p class="register-eyebrow">RECUPERACIÓN DE CUENTA</p>
            <h1 class="form-title">Módulo en construcción</h1>
            <p class="form-subtitle">Esta funcionalidad estará habilitada próximamente.</p>
        </div>
        <a href="login.php" class="btn-primary" style="display: inline-block; max-width: 250px; text-decoration: none;">Volver al ingreso</a>
    </main>

    <footer class="desktop-footer">
        <span>SENA / BIENESTAR AL APRENDIZ</span>
        <span>RECUPERACIÓN / 03</span>
    </footer>
</body>
</html>
