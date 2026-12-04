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

// El autorregistro solo se habilita si existe un código institucional real.
// Si la clave está vacía o conserva el placeholder de plantilla, el registro
// público queda cerrado por completo.
$codigo_registro     = trim((string) ($config['app']['codigo_registro'] ?? ''));
$registro_habilitado = $codigo_registro !== '' && stripos($codigo_registro, 'CAMBIA_ESTE') === false;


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

require BASE_PATH . '/views/auth/registro.php';
