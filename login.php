<?php
require_once 'config/seguridad.php';
iniciar_sesion_segura();
require_once 'config/database.php';
require_once 'config/auditoria.php';
require_once 'config/rate_limit.php';

// Si el usuario ya está autenticado, redirigir según su rol
if (isset($_SESSION['id_usuario'])) {
    if (in_array($_SESSION['rol'] ?? '', ['administrador', 'cocina'])) {
        header('Location: admin_panel.php');
    } else {
        header('Location: index.php');
    }
    exit;
}

// Extraer y limpiar mensajes flash (acepta ambos formatos de sesión).
$flash = $_SESSION['flash'] ?? $_SESSION['flash_message'] ?? null;
$flash_tipo = is_array($flash) ? ($flash['tipo'] ?? null) : null;
$flash_texto = is_array($flash) ? ($flash['texto'] ?? null) : null;
$flash_titulo = is_array($flash) ? ($flash['titulo'] ?? null) : null;
unset($_SESSION['flash'], $_SESSION['flash_message']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verificar();

    $documento = trim($_POST['documento'] ?? '');
    $password  = trim($_POST['password'] ?? '');

    if (empty($documento) || empty($password)) {
        $_SESSION['flash_message'] = [
            'tipo'  => 'error',
            'texto' => 'Por favor ingresa tu documento y contraseña.'
        ];
        header('Location: login.php');
        exit;
    }

    // Rate limiting anti-fuerza bruta: la clave combina la IP real del cliente
    // (REMOTE_ADDR, nunca X-Forwarded-For) con el documento intentado.
    $ip                = rate_limit_ip();
    $clave_rate_limit  = $ip . '|' . $documento;
    $estado_rate_limit = rate_limit_verificar('login', $clave_rate_limit, 5, 600);

    if (!$estado_rate_limit['permitido']) {
        $minutos_espera = max(1, (int) ceil($estado_rate_limit['espera_seg'] / 60));
        $_SESSION['flash_message'] = [
            'tipo'  => 'error',
            'texto' => 'Demasiados intentos fallidos. Por seguridad, espera '
                . $minutos_espera
                . ($minutos_espera === 1 ? ' minuto' : ' minutos')
                . ' antes de volver a intentarlo.'
        ];
        header('Location: login.php');
        exit;
    }

    try {
        $stmt = $pdo->prepare('SELECT * FROM usuarios WHERE documento = :documento AND estado = "activo" LIMIT 1');
        $stmt->execute([':documento' => $documento]);
        $usuario = $stmt->fetch();

        if ($usuario && password_verify($password, $usuario['password_hash'])) {
            // Credenciales válidas: el contador de fallos de esta IP/documento se reinicia.
            rate_limit_limpiar('login', $clave_rate_limit);

            session_regenerate_id(true);
            csrf_regenerar_token(); // Renueva el token CSRF para el nuevo estado autenticado

            // Rehash automático si el algoritmo o costo ha cambiado
            if (password_needs_rehash($usuario['password_hash'], PASSWORD_DEFAULT)) {
                $nuevo_hash = password_hash($password, PASSWORD_DEFAULT);
                $stmt_rehash = $pdo->prepare('UPDATE usuarios SET password_hash = :hash WHERE id = :id');
                $stmt_rehash->execute([':hash' => $nuevo_hash, ':id' => $usuario['id']]);
            }

            $_SESSION['id_usuario']     = $usuario['id'];
            $_SESSION['usuario_nombre'] = $usuario['nombre_completo'];
            $_SESSION['documento']      = $usuario['documento'];
            $_SESSION['rol']            = $usuario['rol'];

            // Auditoría: inicio de sesión exitoso
            registrar_auditoria(
                $pdo,
                (int) $usuario['id'],
                'INICIO_SESION',
                'Ingreso exitoso de ' . $usuario['nombre_completo'] . ' (rol: ' . $usuario['rol'] . ')'
            );
            
            // Verificamos si ya tiene reserva activa hoy
            $fecha_hoy = date('Y-m-d');
            $stmt_reserva = $pdo->prepare('SELECT id, codigo_ficha FROM reservas WHERE id_usuario = :id_usuario AND fecha = :fecha AND estado != "liberado" LIMIT 1');
            $stmt_reserva->execute([
                ':id_usuario' => $usuario['id'],
                ':fecha'      => $fecha_hoy
            ]);
            $reserva_activa = $stmt_reserva->fetch();
            $_SESSION['tiene_ficha'] = $reserva_activa ? true : false;
            if ($reserva_activa) {
                $_SESSION['codigo_ficha'] = $reserva_activa['codigo_ficha'];
                $_SESSION['id_reserva']   = $reserva_activa['id'];
            }

            if (in_array($_SESSION['rol'], ['administrador', 'cocina'])) {
                header('Location: admin_panel.php');
            } else {
                header('Location: index.php');
            }
            exit;
        } else {
            // Credenciales inválidas (incluido un documento inexistente): se
            // registra el fallo para frenar el ataque de fuerza bruta.
            rate_limit_registrar_fallo('login', $clave_rate_limit, 600);

            $_SESSION['flash_message'] = [
                'tipo'  => 'error',
                'texto' => 'Documento o contraseña incorrectos.'
            ];
            header('Location: login.php');
            exit;
        }
    } catch (PDOException $e) {
        $_SESSION['flash_message'] = [
            'tipo'  => 'error',
            'texto' => 'Ocurrió un error en el servidor al intentar iniciar sesión.'
        ];
        header('Location: login.php');
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Ingreso Aprendiz | SENA</title>
    <!-- El CSS va AQUÍ, dentro del head, y solo una vez -->
    <link rel="stylesheet" href="assets/css/estilos.css?v=<?= filemtime(__DIR__ . '/assets/css/estilos.css') ?>">
    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#0B3B1E">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="apple-touch-icon" href="assets/img/icon-192.png">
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

                    <?php if (isset($flash_texto) && $flash_texto !== ''): ?>
 <?php
 $clase_flash = in_array($flash_tipo, ['exito', 'success'], true) ? 'alert-box-success' : (in_array($flash_tipo, ['warning', 'info'], true) ? 'alert-box-warning' : 'alert-box-danger');
 $titulo_flash = ($flash_titulo !== null && $flash_titulo !== '')
 ? $flash_titulo
 : (in_array($flash_tipo, ['exito', 'success'], true) ? 'Operación completada' : (in_array($flash_tipo, ['warning', 'info'], true) ? 'Aviso importante' : 'No pudimos iniciar sesión'));
 ?>
                        <div class="alert-box alert-flash alert-box--tight <?= $clase_flash ?>" role="alert">
                            <p class="alert-title"><?= htmlspecialchars($titulo_flash, ENT_QUOTES, 'UTF-8') ?></p>
 <p class="alert-text"><?= htmlspecialchars((string) $flash_texto, ENT_QUOTES, 'UTF-8') ?></p>
                        </div>
                    <?php endif; ?>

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

<script src="assets/js/password-eye.js?v=<?= filemtime(__DIR__ . '/assets/js/password-eye.js') ?>"></script>
</body>
</html>