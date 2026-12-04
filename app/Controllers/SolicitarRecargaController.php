<?php
declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

// Solicitud de recarga de la billetera interna (solo aprendices).
require_once BASE_PATH . '/config/seguridad.php';
iniciar_sesion_segura();
require_once BASE_PATH . '/config/database.php';
require_once BASE_PATH . '/app/Models/BilleteraModel.php';

function volver_billetera(string $tipo, string $texto): void
{
    $_SESSION['flash_message'] = ['tipo' => $tipo, 'texto' => $texto];
    header('Location: index.php#billetera');
    exit;
}

function limpiar_comprobante_recarga(?string $ruta_absoluta): void
{
    if ($ruta_absoluta !== null && is_file($ruta_absoluta)) {
        @unlink($ruta_absoluta);
    }
}

/**
 * Valida el pantallazo opcional con MIME real, dimensiones y tamaño.
 * Calcula SHA-256 antes de mover el archivo y rechaza duplicados pendientes/aprobados.
 * Si no se adjuntó archivo devuelve [null, null, null].
 *
 * @return array{0: ?string, 1: ?string, 2: ?string}
 * @throws InvalidArgumentException|RuntimeException
 */
function guardar_comprobante_recarga(PDO $pdo): array
{
    $archivo = $_FILES['comprobante'] ?? null;
    if ($archivo === null) {
        return [null, null, null];
    }
    if (!is_array($archivo) || !isset($archivo['error']) || is_array($archivo['error'])) {
        throw new InvalidArgumentException('El archivo adjunto no es válido.');
    }

    $error = (int) $archivo['error'];
    if ($error === UPLOAD_ERR_NO_FILE) {
        return [null, null, null];
    }
    if ($error !== UPLOAD_ERR_OK) {
        $mensaje = match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'La imagen supera el tamaño máximo permitido de 2 MB.',
            UPLOAD_ERR_PARTIAL => 'La imagen se cargó de forma incompleta. Intenta de nuevo.',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION => 'No se pudo guardar la imagen. Intenta de nuevo.',
            default => 'No se pudo cargar la imagen. Intenta de nuevo.',
        };
        throw new InvalidArgumentException($mensaje);
    }

    $temporal = $archivo['tmp_name'] ?? null;
    if (!is_string($temporal) || $temporal === '' || !is_uploaded_file($temporal)) {
        throw new InvalidArgumentException('El archivo adjunto no es una subida válida.');
    }

    $tamano = filesize($temporal);
    if ($tamano === false || $tamano <= 0) {
        throw new InvalidArgumentException('La imagen está vacía o no se pudo leer.');
    }
    if ($tamano > BilleteraModel::MAX_COMPROBANTE_BYTES) {
        throw new InvalidArgumentException('La imagen supera el tamaño máximo permitido de 2 MB.');
    }

    if (!function_exists('finfo_file') || !class_exists('finfo')) {
        error_log('[COMPROBANTE] La extensión fileinfo no está disponible.');
        throw new InvalidArgumentException('No se pudo verificar la imagen. Intenta de nuevo.');
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $temporal);
    if (!is_string($mime)) {
        throw new InvalidArgumentException('No se pudo verificar el tipo de la imagen.');
    }

    $permitidos = [
        'image/jpeg' => ['extension' => 'jpg', 'tipo' => IMAGETYPE_JPEG],
        'image/png'  => ['extension' => 'png', 'tipo' => IMAGETYPE_PNG],
        'image/webp' => ['extension' => 'webp', 'tipo' => IMAGETYPE_WEBP],
    ];
    if (!isset($permitidos[$mime])) {
        throw new InvalidArgumentException('El comprobante debe ser una imagen JPG, PNG o WebP.');
    }

    $info = @getimagesize($temporal);
    if (!is_array($info) || !isset($info[0], $info[1], $info[2], $info['mime'])) {
        throw new InvalidArgumentException('El archivo no es una imagen válida.');
    }
    if ((int) $info[0] < 1 || (int) $info[1] < 1) {
        throw new InvalidArgumentException('La imagen no tiene dimensiones válidas.');
    }
    $tipo = $permitidos[$mime];
    if ((int) $info[2] !== $tipo['tipo'] || (string) $info['mime'] !== $mime) {
        throw new InvalidArgumentException('El contenido de la imagen no coincide con un formato permitido.');
    }

    $directorio = BASE_PATH . '/storage/uploads/comprobantes';
    if (!is_dir($directorio) && !@mkdir($directorio, 0750, true) && !is_dir($directorio)) {
        error_log('[COMPROBANTE] No se pudo crear el directorio privado.');
        throw new InvalidArgumentException('No se pudo guardar el comprobante. Intenta de nuevo.');
    }
    if (!is_writable($directorio)) {
        error_log('[COMPROBANTE] El directorio privado no es escribible.');
        throw new InvalidArgumentException('No se pudo guardar el comprobante. Intenta de nuevo.');
    }

    $comprobante_hash = hash_file('sha256', $temporal);
    if (!is_string($comprobante_hash) || preg_match('/^[a-f0-9]{64}$/', $comprobante_hash) !== 1) {
        throw new InvalidArgumentException('No se pudo calcular la huella del comprobante. Intenta de nuevo.');
    }

    $stmt_hash = $pdo->prepare(
        "SELECT id FROM recargas_saldo WHERE comprobante_hash = :hash AND estado IN ('pendiente', 'aprobada') LIMIT 1"
    );
    $stmt_hash->execute([':hash' => $comprobante_hash]);
    if ($stmt_hash->fetchColumn() !== false) {
        throw new RuntimeException('Este comprobante ya fue utilizado en otra solicitud de recarga.', 409);
    }

    $nombre = bin2hex(random_bytes(16)) . '.' . $tipo['extension'];
    $destino = $directorio . DIRECTORY_SEPARATOR . $nombre;
    if (!move_uploaded_file($temporal, $destino)) {
        error_log('[COMPROBANTE] move_uploaded_file falló.');
        throw new InvalidArgumentException('No se pudo guardar el comprobante. Intenta de nuevo.');
    }
    @chmod($destino, 0640);

    return ['comprobantes/' . $nombre, $destino, $comprobante_hash];
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php#billetera');
    exit;
}

csrf_verificar();

if (($_SESSION['rol'] ?? '') !== 'aprendiz' || !isset($_SESSION['id_usuario'])) {
    volver_billetera('error', 'Solo los aprendices pueden solicitar recargas.');
}

$opcion = $_POST['monto_opcion'] ?? $_POST['monto_cop'] ?? '';
$opcion = is_string($opcion) ? trim($opcion) : '';
$monto_crudo = $opcion === 'personalizado'
    ? ($_POST['monto_personalizado'] ?? '')
    : $opcion;
$monto_crudo = is_string($monto_crudo) ? trim($monto_crudo) : '';

if (!preg_match('/^\d{1,6}$/', $monto_crudo)) {
    volver_billetera('error', 'Selecciona un monto válido entre $2.000 y $100.000 COP.');
}

$metodo = $_POST['metodo'] ?? '';
$metodo = is_string($metodo) ? strtolower(trim($metodo)) : '';
$referencia = $_POST['referencia'] ?? null;
$referencia = is_string($referencia) ? trim($referencia) : null;

$comprobante_ruta = null;
$comprobante_absoluto = null;

try {
    [$comprobante_ruta, $comprobante_absoluto, $comprobante_hash] = guardar_comprobante_recarga($pdo);

    $recarga_id = BilleteraModel::solicitarRecarga(
        $pdo,
        (int) $_SESSION['id_usuario'],
        (int) $monto_crudo,
        $metodo,
        $referencia,
        $comprobante_ruta,
        $comprobante_hash
    );

    volver_billetera(
        'exito',
        'Solicitud #' . $recarga_id . ' registrada por $' . number_format((int) $monto_crudo, 0, ',', '.') .
        ' COP. Queda pendiente de revisión por el administrador.'
    );
} catch (PDOException $e) {
 limpiar_comprobante_recarga($comprobante_absoluto);
 error_log('[SOLICITAR RECARGA ERROR] ' . $e->getMessage());
 volver_billetera('error', 'No se pudo registrar la solicitud. Intenta nuevamente.');
} catch (InvalidArgumentException | RuntimeException $e) {
 limpiar_comprobante_recarga($comprobante_absoluto);
 $codigo = (int) $e->getCode();
 $es_error_negocio = $e instanceof InvalidArgumentException
 || in_array($codigo, [400, 402, 404, 409, 422, 429], true);
 if (!$es_error_negocio) {
 error_log('[SOLICITAR RECARGA ERROR] ' . $e->getMessage());
 volver_billetera('error', 'No se pudo registrar la solicitud. Intenta nuevamente.');
 }
 volver_billetera($codigo === 429 ? 'warning' : 'error', $e->getMessage());
} catch (Throwable $e) {
    limpiar_comprobante_recarga($comprobante_absoluto);
    error_log('[SOLICITAR RECARGA ERROR] ' . $e->getMessage());
    volver_billetera('error', 'No se pudo registrar la solicitud. Intenta nuevamente.');
}
