<?php
declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

require_once BASE_PATH . '/config/seguridad.php';
iniciar_sesion_segura();
require_once BASE_PATH . '/config/auditoria.php';
require_once BASE_PATH . '/config/rate_limit.php';

// ============================================================================
// RECUPERACIÓN DE CONTRASEÑA INSTITUCIONAL
// Proyecto: Sistema de Almuerzos Subsidiados SENA
// ----------------------------------------------------------------------------
// Flujo: CSRF + rate limit por IP -> código institucional (hash_equals) ->
// consulta PDO preparada por documento y ficha -> password_hash(BCRYPT) ->
// auditoría PASSWORD_RESTABLECIDO -> redirección a login con mensaje flash.
// Cualquier fallo de credenciales devuelve un único mensaje genérico para no
// revelar cuál de los datos institucionales es incorrecto.
// ============================================================================

$mensaje_generico = 'Los datos institucionales no coinciden. Verifica tu documento, ficha y código de invitación.';

// Mensajes flash pendientes: CSRF rechazado, redirecciones internas o avisos.
$flash_tipo = null;
$flash_texto = null;
if (isset($_SESSION['flash_message']) && is_array($_SESSION['flash_message'])) {
$flash_tipo = $_SESSION['flash_message']['tipo'] ?? null;
$flash_texto = $_SESSION['flash_message']['texto'] ?? null;
unset($_SESSION['flash_message']);
}

// Configuración institucional sin conexión a MySQL: en GET se sirve la vista con
// cero consultas y la conexión PDO solo se abre al procesar una petición POST.
$config_cargado = is_file(BASE_PATH . '/config/config.local.php') ? require BASE_PATH . '/config/config.local.php' : [];
$config = is_array($config_cargado) ? $config_cargado : [];

// Código institucional configurado. Si está vacío o conserva el placeholder de
// la plantilla, la recuperación queda cerrada y ningún código lo valida.
$codigo_registro = trim((string) ($config['app']['codigo_registro'] ?? ''));
$restablecer_habilitado = $codigo_registro !== '' && stripos($codigo_registro, 'CAMBIA_ESTE') === false;

// Valores conservados en el formulario tras un error (nunca la contraseña).
$valor_documento = '';
$valor_ficha = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
// Conexión PDO (aborta con una página 500 genérica si la base no responde).
require_once BASE_PATH . '/config/database.php';

// 1. Token CSRF: csrf_verificar() responde 403 y redirige si no coincide.
csrf_verificar();

// 2. Rate limiting por IP real (REMOTE_ADDR, nunca X-Forwarded-For).
$ip = rate_limit_ip();
$estado_rate_limit = rate_limit_verificar('restablecer_pass', $ip, 5, 600);

if (!$estado_rate_limit['permitido']) {
rate_limit_registrar_fallo('restablecer_pass', $ip);

$minutos_espera = max(1, (int) ceil($estado_rate_limit['espera_seg'] / 60));
$flash_tipo = 'error';
$flash_texto = 'Demasiados intentos de recuperación. Por seguridad, espera '
. $minutos_espera
. ($minutos_espera === 1 ? ' minuto' : ' minutos')
. ' antes de volver a intentarlo.';
} elseif (!$restablecer_habilitado) {
rate_limit_registrar_fallo('restablecer_pass', $ip);

$flash_tipo = 'error';
$flash_texto = 'La recuperación de contraseña no está habilitada. Acércate al área de Bienestar al Aprendiz.';
} else {
$valor_documento = trim((string) ($_POST['documento'] ?? ''));
$valor_ficha = trim((string) ($_POST['ficha'] ?? ''));
$codigo_enviado = trim((string) ($_POST['codigo_registro'] ?? ''));
// La contraseña no se recorta: los espacios son caracteres válidos.
$nueva_password = (string) ($_POST['nueva_password'] ?? '');

$datos_completos = $valor_documento !== ''
&& $valor_ficha !== ''
&& $codigo_enviado !== ''
&& $nueva_password !== '';

$codigo_valido = false;
if ($codigo_enviado !== '') {
$codigo_valido = hash_equals($codigo_registro, $codigo_enviado);
}

// BCRYPT usa un máximo efectivo de 72 bytes: se rechaza lo que exceda ese tope.
$password_valida = strlen($nueva_password) >= 8 && strlen($nueva_password) <= 72;

if (!$datos_completos || !$codigo_valido || !$password_valida) {
rate_limit_registrar_fallo('restablecer_pass', $ip);

$flash_tipo = 'error';
if ($datos_completos && $codigo_valido && !$password_valida) {
$flash_texto = 'La nueva contraseña debe tener entre 8 y 72 caracteres.';
} else {
$flash_texto = $mensaje_generico;
}
} else {
$usuario = false;
$fallo_interno = false;

try {
// 3. Consulta PDO preparada: solo aprendices activos con documento y ficha exactos.
$stmt = $pdo->prepare('SELECT id, documento, ficha FROM usuarios WHERE documento = :doc AND ficha = :ficha AND estado = \'activo\' LIMIT 1;');
$stmt->execute([
':doc' => $valor_documento,
':ficha' => $valor_ficha,
]);
$usuario = $stmt->fetch();
} catch (PDOException $e) {
error_log('[RESTABLECER ERROR] ' . $e->getMessage());
$fallo_interno = true;
}

if ($fallo_interno) {
$flash_tipo = 'error';
$flash_texto = 'Ocurrió un error en el servidor. Intenta nuevamente más tarde.';
} elseif (!$usuario) {
rate_limit_registrar_fallo('restablecer_pass', $ip);

$flash_tipo = 'error';
$flash_texto = $mensaje_generico;
} else {
// 4. Coincidencia: se fija la contraseña con BCRYPT y se deja traza de auditoría.
$id_usuario = (int) $usuario['id'];
$hash_password = password_hash($nueva_password, PASSWORD_BCRYPT);
$exito = false;

try {
$stmt_actualizar = $pdo->prepare('UPDATE usuarios SET password_hash = :hash WHERE id = :id;');
$stmt_actualizar->execute([
':hash' => $hash_password,
':id' => $id_usuario,
]);
$exito = $stmt_actualizar->rowCount() > 0;
} catch (PDOException $e) {
error_log('[RESTABLECER ERROR] ' . $e->getMessage());
$exito = false;
}

if ($exito) {
registrar_auditoria(
$pdo,
$id_usuario,
'PASSWORD_RESTABLECIDO',
'Contraseña restablecida por autoservicio institucional (documento ' . $usuario['documento'] . ')'
);

rate_limit_limpiar('restablecer_pass', $ip);

// Se descarta la sesión de recuperación y se emite un token CSRF nuevo.
session_regenerate_id(true);
csrf_regenerar_token();

$_SESSION['flash_message'] = [
'tipo' => 'exito',
'texto' => '¡Tu contraseña ha sido restablecida con éxito! Ya puedes iniciar sesión.'
];

header('Location: login.php');
exit;
}

$flash_tipo = 'error';
$flash_texto = 'No fue posible actualizar la contraseña. Intenta nuevamente más tarde.';
}
}

// Un intento más puede haber agotado la ventana: se informa el bloqueo.
$estado_rate_limit = rate_limit_verificar('restablecer_pass', $ip, 5, 600);
if (!$estado_rate_limit['permitido']) {
$minutos_espera = max(1, (int) ceil($estado_rate_limit['espera_seg'] / 60));
$flash_tipo = 'error';
$flash_texto = 'Demasiados intentos de recuperación. Por seguridad, espera '
. $minutos_espera
. ($minutos_espera === 1 ? ' minuto' : ' minutos')
. ' antes de volver a intentarlo.';
}
}
}

$clase_alerta = $flash_tipo === 'exito' ? 'alert-box-success' : 'alert-box-danger';
$anuncio_a11y = is_string($flash_texto) ? htmlspecialchars($flash_texto, ENT_QUOTES, 'UTF-8') : '';
$valor_documento = htmlspecialchars($valor_documento, ENT_QUOTES, 'UTF-8');
$valor_ficha = htmlspecialchars($valor_ficha, ENT_QUOTES, 'UTF-8');

require BASE_PATH . '/views/auth/restablecer.php';
