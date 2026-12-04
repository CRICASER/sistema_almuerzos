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
    <title>Ingreso Aprendiz | SENA</title>
    <!-- El CSS va AQUÍ, dentro del head, y solo una vez -->
    <link rel="stylesheet" href="<?= e(asset('css/estilos.css')) ?>">
    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#0B3B1E">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="apple-touch-icon" href="assets/img/icon-192.png">
    <link rel="icon" href="assets/img/icon-192.png" type="image/png">
</head>
<body class="login-body">

    <div class="split-layout">
        
        <!-- COLUMNA IZQUIERDA: Branding -->
        <div class="brand-panel">
            <header class="brand-header">
                <div class="logo-container">
                    <strong class="logo-sena">SENA</strong>
                    <div class="logo-divider"></div>
                    <div class="logo-text">
                        <span>BIENESTAR</span>
                        <span>AL APRENDIZ</span>
                    </div>
                </div>
            </header>

            <aside class="brand-content">
                <p class="brand-eyebrow">BIENESTAR / APOYO ALIMENTARIO</p>
                <h1 class="brand-title">Almuerzos<br>Subsidiados ·<br>$2.000 COP</h1>
                <span class="brand-tag">RESERVA DIGITAL SIN FILAS</span>
            </aside>

            <!-- Tarjeta de la Cuchara -->
            <div class="brand-reminder-card">
                <img src="assets/img/cuchara.png" alt="Ilustración cuchara" class="reminder-graphic">
                <div class="reminder-info">
                    <p class="reminder-eyebrow">RECORDATORIO</p>
                    <h3>No olvides<br>tu cuchara.</h3>
                    <p class="reminder-small">RECORDATORIO · TRAE TU<br>CUCHARA AL COMEDOR</p>
                </div>
            </div>

            <footer class="brand-footer">
                <span>SENA / BIENESTAR AL APRENDIZ</span>
                <span>01 - 62</span>
            </footer>
        </div>

        <!-- COLUMNA DERECHA: Formulario -->
        <div class="form-panel">
            <header class="form-top-nav">
                <span>PORTAL DE SERVICIOS / APRENDICES</span>
            </header>

            <main class="form-content-wrapper">
                <div class="form-inner">
                    <h1 class="form-title">Ingreso Aprendiz</h1>
                    <p class="form-subtitle">Tu bienestar empieza aquí.</p>

<?php $flash_titulo_defecto = 'No pudimos iniciar sesión'; $flash_tight = true; require BASE_PATH . '/views/partials/flash.php'; ?>

                    <form action="login.php" method="POST" class="form-desktop">
                        <?= csrf_field() ?>
                        <div class="input-group">
                            <label for="documento">NÚMERO DE DOCUMENTO</label>
                            <input type="text" id="documento" name="documento" placeholder="Ingresa tu número de documento" required>
                        </div>

                        <div class="input-group">
                            <label for="password">CONTRASEÑA SOFÍA PLUS</label>
                            <div class="pwd-field-wrap">
<input type="password" id="password" name="password" placeholder="Ingresa tu contraseña" autocomplete="current-password" required>
</div>
                        </div>

                        <div class="forgot-password-row">
                            <a href="restablecer.php" class="forgot-link">¿Olvidaste tu contraseña?</a>
                        </div>

                        <button type="submit" class="btn-primary btn-full">Ingresar al Sistema</button>
                    </form>

                    <div class="register-row">
                        <p>¿No tienes cuenta? <a href="registro.php">Regístrate aquí</a></p>
                    </div>
                </div>
            </main>

            <footer class="form-footer">
                <span>ACCESO CON CREDENCIALES SOFÍA PLUS</span>
            </footer>
            <button id="btn-instalar-pwa" class="hidden" style="display:none; margin-top:16px; padding:10px 16px; background:#0B3B1E; color:#fff; border:2px solid #0F172A; font-weight:700; cursor:pointer; width:100%;">📱 Instalar App en tu celular</button>
        </div>

    </div>

  <script>
  // Limpieza de cachés PWA en la página de login (zona segura post-logout)
  if ('caches' in window) {
    caches.keys().then(keys => {
      keys.forEach(key => caches.delete(key));
    }).catch(() => {});
  }
  if ('serviceWorker' in navigator) {
    navigator.serviceWorker.getRegistrations().then(registrations => {
      registrations.forEach(reg => reg.unregister());
    }).catch(() => {});
  }
  </script>
  <script>
  if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
      navigator.serviceWorker.register('./sw.js').catch(err => console.error('SW Error:', err));
    });
  }
  </script>
  <script>
  let deferredPrompt;
  const btnInstalar = document.getElementById('btn-instalar-pwa');
  if (btnInstalar) {
    window.addEventListener('beforeinstallprompt', (e) => {
      e.preventDefault();
      deferredPrompt = e;
      btnInstalar.classList.remove('hidden');
      btnInstalar.style.display = 'block';
    });
    btnInstalar.addEventListener('click', async () => {
      if (!deferredPrompt) return;
      deferredPrompt.prompt();
      const { outcome } = await deferredPrompt.userChoice;
      if (outcome === 'accepted') {
        btnInstalar.classList.add('hidden');
        btnInstalar.style.display = 'none';
      }
      deferredPrompt = null;
    });
  }
  </script>

<script src="<?= e(asset('js/password-eye.js')) ?>"></script>
</body>
</html>