<?php
declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

// Visor privado de comprobantes de recarga.
// El archivo vive en storage/uploads/comprobantes, fuera del acceso directo por URL.
require_once BASE_PATH . '/config/seguridad.php';
iniciar_sesion_segura();
require_once BASE_PATH . '/config/database.php';

function responder_comprobante(int $codigo, string $mensaje): never
{
    http_response_code($codigo);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('X-Content-Type-Options: nosniff');
    echo $mensaje;
    exit;
}

$usuarioId = (int) ($_SESSION['id_usuario'] ?? $_SESSION['usuario_id'] ?? 0);
$rol = (string) ($_SESSION['rol'] ?? '');

if ($usuarioId <= 0 || $rol === '') {
    responder_comprobante(403, 'Sesión requerida.');
}

$recarga_id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]);
if ($recarga_id === false || $recarga_id === null) {
    responder_comprobante(400, 'Solicitud inválida.');
}

try {
    $stmt = $pdo->prepare(
        'SELECT id, usuario_id, comprobante_ruta FROM recargas_saldo WHERE id = :id LIMIT 1'
    );
    $stmt->execute([':id' => $recarga_id]);
    $recarga = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('[VER COMPROBANTE ERROR] ' . $e->getMessage());
    responder_comprobante(500, 'No se pudo consultar el comprobante.');
}

if (!$recarga) {
    responder_comprobante(404, 'Comprobante no encontrado.');
}

$es_propietario = (int) $recarga['usuario_id'] === $usuarioId;
if ($rol !== 'administrador' && !$es_propietario) {
    http_response_code(403);
    responder_comprobante(403, 'No tienes permiso para ver este comprobante.');
}

$ruta_guardada = $recarga['comprobante_ruta'] ?? null;
if (!is_string($ruta_guardada) || trim($ruta_guardada) === '') {
    responder_comprobante(404, 'Esta recarga no tiene comprobante adjunto.');
}

// Normaliza y exige la ruta relativa emitida por solicitar_recarga.php.
$ruta_normalizada = str_replace('\\', '/', trim($ruta_guardada));
if (!str_starts_with($ruta_normalizada, 'comprobantes/')) {
    error_log('[VER COMPROBANTE] Ruta inválida en recarga #' . (int) $recarga['id']);
    responder_comprobante(404, 'Comprobante no encontrado.');
}

// basename elimina cualquier intento de path traversal (../, ..\, rutas absolutas).
$nombre = basename($ruta_normalizada);
if (preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $nombre) !== 1) {
    error_log('[VER COMPROBANTE] Nombre inválido en recarga #' . (int) $recarga['id']);
    responder_comprobante(404, 'Comprobante no encontrado.');
}

$directorio_base = realpath(BASE_PATH . '/storage/uploads/comprobantes');
if ($directorio_base === false || !is_dir($directorio_base)) {
    responder_comprobante(404, 'Comprobante no encontrado.');
}
$archivo = realpath($directorio_base . DIRECTORY_SEPARATOR . $nombre);
if ($archivo === false || !is_file($archivo) || !is_readable($archivo)) {
    responder_comprobante(404, 'Comprobante no encontrado.');
}

// El archivo real debe seguir dentro de storage/uploads/comprobantes (sin symlinks externos).
$prefijo_base = rtrim($directorio_base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
if (dirname($archivo) !== $directorio_base || !str_starts_with($archivo, $prefijo_base)) {
    error_log('[VER COMPROBANTE] Intento de acceso fuera del directorio privado.');
    responder_comprobante(404, 'Comprobante no encontrado.');
}

if (!function_exists('finfo_file') || !class_exists('finfo')) {
    error_log('[VER COMPROBANTE] La extensión fileinfo no está disponible.');
    responder_comprobante(500, 'No se pudo verificar el comprobante.');
}
$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = finfo_file($finfo, $archivo);
$permitidos = [
    'image/jpeg' => IMAGETYPE_JPEG,
    'image/png'  => IMAGETYPE_PNG,
    'image/webp' => IMAGETYPE_WEBP,
];
if (!is_string($mime) || !isset($permitidos[$mime])) {
    responder_comprobante(404, 'Comprobante no encontrado.');
}
$info = @getimagesize($archivo);
if (!is_array($info) || !isset($info[2], $info['mime'])
    || (int) $info[2] !== $permitidos[$mime]
    || (string) $info['mime'] !== $mime) {
    responder_comprobante(404, 'Comprobante no encontrado.');
}

$tamano = filesize($archivo);
header('Content-Type: ' . $mime);
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: inline; filename="' . $nombre . '"');
header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Referrer-Policy: no-referrer');
if ($tamano !== false) {
    header('Content-Length: ' . $tamano);
}
readfile($archivo);
exit;
