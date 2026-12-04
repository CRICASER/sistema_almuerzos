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
    <title>Registro Aprendiz | SENA</title>
    <link rel="stylesheet" href="<?= e(asset('css/estilos.css')) ?>">
    <link rel="icon" href="assets/img/icon-192.png" type="image/png">
</head>
<body class="register-body">

    <!-- Header Superior -->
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

    <!-- Contenido Principal -->
    <main class="register-main container-registro">
        
        <div class="register-header">
            <p class="register-eyebrow">CREACIÓN DE CUENTA</p>
            <h1 class="form-title">Registro Aprendiz</h1>
            <p class="form-subtitle">Completa tus datos para acceder a los servicios de bienestar.</p>
        </div>

<?php $flash_sin_titulo = true; require BASE_PATH . '/views/partials/flash.php'; ?>

        <?php if ($registro_habilitado): ?>
        <!-- Formulario en Grid (2 Columnas) -->
        <form action="registro.php" method="POST" class="form-grid">
            <?= csrf_field() ?>
            
            <div class="input-group">
                <label for="nombre">NOMBRE COMPLETO</label>
                <input type="text" id="nombre" name="nombre" placeholder="Ingresa tu nombre completo" required>
            </div>

            <div class="input-group">
                <label for="documento">NÚMERO DE DOCUMENTO</label>
                <input type="text" id="documento" name="documento" placeholder="Ingresa tu número de documento" required>
            </div>

            <div class="input-group">
                <label for="ficha">NÚMERO DE FICHA</label>
                <input type="text" id="ficha" name="ficha" placeholder="Ingresa tu número de ficha" required>
            </div>

            <div class="input-group">
                <label for="programa">PROGRAMA DE FORMACIÓN</label>
                <input type="text" id="programa" name="programa" placeholder="Ingresa tu programa de formación" required>
            </div>

            <div class="input-group">
                <label>JORNADA DE FORMACIÓN</label>
                <div class="segmented-control">
                    <label class="segment-option">
                        <input type="radio" name="jornada" value="manana" checked>
                        <span>MAÑANA</span>
                    </label>
                    <label class="segment-option">
                        <input type="radio" name="jornada" value="tarde">
                        <span>TARDE</span>
                    </label>
                    <label class="segment-option">
                        <input type="radio" name="jornada" value="noche">
                        <span>NOCHE</span>
                    </label>
                </div>
            </div>

            <div class="input-group">
                <label for="password">CONTRASEÑA</label>
                <div class="pwd-field-wrap">
<input type="password" id="password" name="password" placeholder="Crea tu contraseña" autocomplete="new-password" minlength="8" required>
</div>
            </div>

            <div class="input-group">
                <label for="codigo_invitacion">CÓDIGO DE INVITACIÓN</label>
                <div class="pwd-field-wrap">
<input type="password" id="codigo_invitacion" name="codigo_invitacion" placeholder="Ingresa el código entregado por Bienestar" autocomplete="off" required>
</div>
            </div>

            <!-- Botón a lo ancho de las dos columnas -->
            <button type="submit" class="btn-primary btn-full" style="grid-column: span 2; margin-top: 1rem;">Registrarme Ahora</button>

        </form>
        <?php else: ?>
        <!-- Registro público cerrado: no se muestra el formulario -->
        <div class="alert-box-warning" style="margin-bottom: 16px;">
            <p style="margin: 0 0 12px; font-size: 0.875rem; font-weight: 600;">
                El registro público de aprendices está deshabilitado. Para crear tu cuenta, acércate al área de Bienestar al Aprendiz y solicita el código institucional.
            </p>
            <a href="login.php" class="btn-primary" style="display: inline-block; text-decoration: none;">Ir a iniciar sesión</a>
<a href="restablecer.php" class="forgot-link" style="display: inline-block; margin-top: 12px;">¿Olvidaste tu contraseña?</a>
        </div>
        <?php endif; ?>
    </main>

    <!-- Footer Inferior -->
    <footer class="desktop-footer">
        <span>SENA / BIENESTAR AL APRENDIZ</span>
        <span>REGISTRO / 02</span>
    </footer>

<script src="<?= e(asset('js/password-eye.js')) ?>"></script>
</body>
</html>