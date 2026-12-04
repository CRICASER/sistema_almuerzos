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
<title>Restablecer Clave | SENA</title>
<link rel="stylesheet" href="<?= e(asset('css/estilos.css')) ?>">
    <link rel="icon" href="assets/img/icon-192.png" type="image/png">
</head>
<body class="register-body restablecer-body">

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

<main class="register-main restablecer-main container-registro">

<div class="register-header">
<p class="register-eyebrow">RECUPERACIÓN DE CUENTA</p>
<h1 class="form-title">Restablecer Contraseña</h1>
<p class="form-subtitle">Valida tus datos institucionales para crear una nueva contraseña de acceso.</p>
</div>

<div class="sr-only" role="status" aria-live="polite"><?= $anuncio_a11y ?></div>

<?php $flash_sin_titulo = true; require BASE_PATH . '/views/partials/flash.php'; ?>

<div class="restablecer-card">
<form action="restablecer.php" method="POST" class="form-grid form-grid-restablecer" autocomplete="off">
<?= csrf_field() ?>

<div class="input-group">
<label for="documento">NÚMERO DE DOCUMENTO</label>
<input type="text" id="documento" name="documento" placeholder="Ingresa tu número de documento" value="<?= $valor_documento ?>" inputmode="numeric" autocomplete="username" maxlength="20" required>
</div>

<div class="input-group">
<label for="ficha">NÚMERO DE FICHA</label>
<input type="text" id="ficha" name="ficha" placeholder="Ingresa tu número de ficha" value="<?= $valor_ficha ?>" inputmode="numeric" autocomplete="off" maxlength="30" required>
</div>

<div class="input-group">
<label for="codigo_registro">CÓDIGO INSTITUCIONAL</label>
<input type="text" id="codigo_registro" name="codigo_registro" placeholder="Código entregado por Bienestar" autocomplete="off" autocapitalize="characters" spellcheck="false" required>
<p class="campo-ayuda">Código de invitación entregado por Bienestar SENA.</p>
</div>

<div class="input-group">
<label for="nueva_password">NUEVA CONTRASEÑA</label>
<div class="pwd-field-wrap">
<input type="password" id="nueva_password" name="nueva_password" placeholder="Mínimo 8 caracteres" autocomplete="new-password" minlength="8" maxlength="72" required>
</div>
<p class="campo-ayuda">Mínimo 8 caracteres. Usa letras, números y símbolos.</p>
</div>

<button type="submit" class="btn-primary btn-full btn-restablecer">Restablecer contraseña</button>
</form>

<p class="restablecer-aviso"><strong>Seguridad:</strong> por políticas institucionales solo se admiten 5 intentos cada 10 minutos por equipo. Si no recuerdas tus datos, acércate al área de Bienestar al Aprendiz.</p>
</div>
</main>

<footer class="desktop-footer">
<span>SENA / BIENESTAR AL APRENDIZ</span>
<span>RECUPERACIÓN / 03</span>
</footer>

<script src="<?= e(asset('js/password-eye.js')) ?>"></script>
</body>
</html>