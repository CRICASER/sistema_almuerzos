<?php
require_once 'config/seguridad.php';
iniciar_sesion_segura();
require_once 'config/database.php';
require_once 'config/auditoria.php';
require_once 'config/rate_limit.php';

// El autorregistro solo se habilita si existe un código institucional real.
// Si la clave está vacía o conserva el placeholder de plantilla, el registro
// público queda cerrado por completo.
$codigo_registro     = trim((string) ($config['app']['codigo_registro'] ?? ''));
$registro_habilitado = $codigo_registro !== '' && stripos($codigo_registro, 'CAMBIA_ESTE') === false;

// Extraer y limpiar mensajes flash
$flash_tipo  = $_SESSION['flash_message']['tipo'] ?? null;
$flash_texto = $_SESSION['flash_message']['texto'] ?? null;
unset($_SESSION['flash_message']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Bloqueo temprano: si el registro público está cerrado, no se procesa nada.
    if (!$registro_habilitado) {
        $_SESSION['flash_message'] = [
            'tipo'  => 'warning',
            'texto' => 'El registro público de aprendices está deshabilitado. Solicita la creación de tu cuenta en Bienestar al Aprendiz.'
        ];
        header('Location: registro.php');
        exit;
    }

    csrf_verificar();

    // Rate limiting anti-fuerza bruta del código institucional de invitación.
    // La clave es únicamente la IP real del cliente (REMOTE_ADDR).
    $ip                = rate_limit_ip();
    $estado_rate_limit = rate_limit_verificar('registro', $ip, 5, 600);

    if (!$estado_rate_limit['permitido']) {
        $minutos_espera = max(1, (int) ceil($estado_rate_limit['espera_seg'] / 60));
        $_SESSION['flash_message'] = [
            'tipo'  => 'warning',
            'texto' => 'Demasiados intentos de registro. Por seguridad, espera '
                . $minutos_espera
                . ($minutos_espera === 1 ? ' minuto' : ' minutos')
                . ' antes de volver a intentarlo.'
        ];
        header('Location: registro.php');
        exit;
    }

    $nombre_completo   = trim($_POST['nombre'] ?? '');
    $documento         = trim($_POST['documento'] ?? '');
    $ficha             = trim($_POST['ficha'] ?? '');
    $programa          = trim($_POST['programa'] ?? '');
    $jornada           = trim($_POST['jornada'] ?? 'manana');
    $password          = trim($_POST['password'] ?? '');
    $codigo_invitacion = trim($_POST['codigo_invitacion'] ?? '');

    if (empty($nombre_completo) || empty($documento) || empty($ficha) || empty($programa) || empty($password) || $codigo_invitacion === '') {
        $_SESSION['flash_message'] = [
            'tipo'  => 'error',
            'texto' => 'Por favor completa todos los campos obligatorios.'
        ];
        header('Location: registro.php');
        exit;
    }

    // Validación del código institucional con comparación en tiempo constante.
    if (!hash_equals($codigo_registro, $codigo_invitacion)) {
        // Código incorrecto: cuenta como intento fallido para esta IP.
        rate_limit_registrar_fallo('registro', $ip, 600);

        $_SESSION['flash_message'] = [
            'tipo'  => 'error',
            'texto' => 'Código de invitación inválido. Verifica el código entregado por Bienestar al Aprendiz.'
        ];
        header('Location: registro.php');
        exit;
    }

    try {
        // Verificar si el documento ya existe
        $stmt_check = $pdo->prepare('SELECT COUNT(*) FROM usuarios WHERE documento = :documento');
        $stmt_check->execute([':documento' => $documento]);
        $existe = (int)$stmt_check->fetchColumn();

        if ($existe > 0) {
            $_SESSION['flash_message'] = [
                'tipo'  => 'error',
                'texto' => 'El documento ya está registrado.'
            ];
            header('Location: registro.php');
            exit;
        }

        // Encriptar contraseña e insertar
        $password_hash = password_hash($password, PASSWORD_BCRYPT);
        $stmt_insert = $pdo->prepare('
            INSERT INTO usuarios (documento, nombre_completo, ficha, programa, jornada, password_hash)
            VALUES (:documento, :nombre_completo, :ficha, :programa, :jornada, :password_hash)
        ');
        $stmt_insert->execute([
            ':documento'       => $documento,
            ':nombre_completo' => $nombre_completo,
            ':ficha'           => $ficha,
            ':programa'        => $programa,
            ':jornada'         => $jornada,
            ':password_hash'   => $password_hash,
        ]);

        // Auditoría: registro de nueva cuenta (id_usuario = 0: aún no hay sesión)
        registrar_auditoria(
            $pdo,
            (int) $pdo->lastInsertId(),
            'REGISTRO',
            'Cuenta creada: ' . $nombre_completo . ' / documento ' . $documento
        );

        // Registro completado: se limpia el contador de intentos de esta IP.
        rate_limit_limpiar('registro', $ip);

        $_SESSION['flash_message'] = [
            'tipo'  => 'exito',
            'texto' => 'Registro exitoso. Por favor inicie sesión.'
        ];
        header('Location: login.php');
        exit;

    } catch (PDOException $e) {
 $es_documento_duplicado = ((string) $e->getCode() === '23000') || ((int) ($e->errorInfo[1] ?? 0) === 1062);
        $_SESSION['flash_message'] = [
            'tipo'  => 'error',
            'titulo' => 'No pudimos completar el registro',
 'texto' => $es_documento_duplicado
 ? 'Ese documento ya tiene una cuenta. Inicia sesión o recupera tu contraseña.'
 : 'Error al procesar el registro. Intente nuevamente más tarde.'
        ];
        header('Location: registro.php');
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Registro Aprendiz | SENA</title>
    <link rel="stylesheet" href="assets/css/estilos.css?v=<?= filemtime(__DIR__ . '/assets/css/estilos.css') ?>">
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

        <?php if (isset($flash_texto)): ?>
            <div class="alert-box-<?= $flash_tipo === 'exito' ? 'success' : 'danger' ?>" style="margin-bottom: 16px;">
                <p style="margin: 0; font-size: 0.875rem; font-weight: 600;"><?= htmlspecialchars($flash_texto, ENT_QUOTES, 'UTF-8'); ?></p>
            </div>
        <?php endif; ?>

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

<script src="assets/js/password-eye.js?v=<?= filemtime(__DIR__ . '/assets/js/password-eye.js') ?>"></script>
</body>
</html>