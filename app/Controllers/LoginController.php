<?php
declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

require_once BASE_PATH . '/config/seguridad.php';
iniciar_sesion_segura();
require_once BASE_PATH . '/config/database.php';
require_once BASE_PATH . '/config/auditoria.php';
require_once BASE_PATH . '/config/rate_limit.php';

// Si el usuario ya está autenticado, redirigir según su rol
if (isset($_SESSION['id_usuario'])) {
    if (in_array($_SESSION['rol'] ?? '', ['administrador', 'cocina'])) {
        header('Location: admin_panel.php');
    } else {
        header('Location: index.php');
    }
    exit;
}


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

require BASE_PATH . '/views/auth/login.php';
