<?php
// ============================================================================
// MÓDULO QR CRIPTOGRÁFICO: TOKENS FIRMADOS (HMAC-SHA256)
// Proyecto: Sistema de Almuerzos Subsidiados SENA
// ============================================================================

/**
 * Módulo de tickets criptográficos para el QR de las fichas.
 *
 * MODELO DE SEGURIDAD
 * -------------------
 * 1. En el servidor se genera un token opaco de 32 bytes con random_bytes().
 * 2. Ese token se firma con HMAC-SHA256 usando la clave secreta del servidor.
 * 3. El valor que viaja DENTRO del QR es "<token_hex>.<firma_hex>".
 * 4. En la base de datos se guarda ÚNICAMENTE hash('sha256', $token).
 *    Si alguien lee la BD, no puede reconstruir ningún QR válido.
 * 5. Al validar, se recalcula la firma y se compara con hash_equals()
 *    (comparación en tiempo constante, sin fugas por temporización).
 * 6. Solo tras validar la firma se busca la reserva por qr_token_hash.
 *
 * La clave secreta NUNCA se expone al cliente ni se guarda en la base de datos:
 * vive en config/config.local.php (ignorado por Git).
 */

define('QR_TOKEN_BYTES', 32);
define('QR_SEPARADOR', '.');

/**
 * Obtiene la clave secreta de firma desde la configuración local.
 *
 * @throws RuntimeException Si la clave no existe o es demasiado débil.
 */
function qr_secreto(): string
{
    static $secreto = null;

    if ($secreto !== null) {
        return $secreto;
    }

    $configFile = __DIR__ . '/config.local.php';
    $cfg        = file_exists($configFile) ? require $configFile : [];

    $secreto = (string) ($cfg['qr_secret'] ?? '');

    if ($secreto === '') {
        error_log('[QR ERROR] No se encontró "qr_secret" en config/config.local.php.');
        throw new RuntimeException('La clave secreta de firma QR no está configurada.');
    }

    // Rechaza el placeholder de config.example.php: si se copió sin editar,
    // cualquiera podría forjar QR válidos con una clave pública y conocida.
    if (strpos($secreto, 'REEMPLAZA_ESTO') === 0) {
        throw new RuntimeException('La clave QR sigue siendo el placeholder de ejemplo.');
    }

    // La clave debe ser hex de al menos 32 bytes (64 caracteres) de entropía real.
    if (strlen($secreto) < 64) {
        error_log('[QR ERROR] "qr_secret" es demasiado corta (' . strlen($secreto) . ' caracteres).');
        throw new RuntimeException('La clave secreta de firma QR es demasiado débil.');
    }

    return $secreto;
}

/**
 * Genera la firma HMAC-SHA256 de un token en bruto.
 */
function qr_firmar_token(string $token): string
{
    return hash_hmac('sha256', $token, qr_secreto());
}

/**
 * Genera un token opaco aleatorio de 32 bytes en hexadecimal (64 caracteres).
 */
function qr_generar_token(): string
{
    return bin2hex(random_bytes(QR_TOKEN_BYTES));
}

/**
 * Construye el valor firmado que se codifica en el QR: "<token>.<firma>".
 */
function qr_construir_valor(string $token): string
{
    return $token . QR_SEPARADOR . qr_firmar_token($token);
}

/**
 * Calcula el hash SHA-256 que se almacena en la base de datos.
 */
function qr_hash_token(string $token): string
{
    return hash('sha256', $token);
}

/**
 * Valida un valor firmado escaneado.
 *
 * @param  string $valor_recibido Texto completo leído del QR.
 * @return array{token: string, hash: string, firma_valida: bool}
 *         - token:       token en bruto si la firma es válida, '' si no.
 *         - hash:        hash SHA-256 del token, '' si la firma no es válida.
 *         - firma_valida: true solo si la HMAC coincide en tiempo constante.
 */
function qr_validar_valor(string $valor_recibido): array
{
    $fallo = ['token' => '', 'hash' => '', 'firma_valida' => false];

    $valor_recibido = trim($valor_recibido);
    if ($valor_recibido === '') {
        return $fallo;
    }

    // El formato esperado es exactamente token.firma con 64 hex cada parte.
    $partes = explode(QR_SEPARADOR, $valor_recibido);
    if (count($partes) !== 2) {
        return $fallo;
    }

    [$token, $firma] = $partes;

    if (!preg_match('/^[a-f0-9]{64}$/', $token) || !preg_match('/^[a-f0-9]{64}$/', $firma)) {
        return $fallo;
    }

    // Comparación en tiempo constante: evita que un atacante mida el tiempo
    // de respuesta para adivinar byte a byte la firma legítima.
    if (!hash_equals(qr_firmar_token($token), $firma)) {
        return $fallo;
    }

    return [
        'token'        => $token,
        'hash'         => qr_hash_token($token),
        'firma_valida' => true,
    ];
}

/**
 * Indica si un texto tiene la forma de un token firmado (token.firma).
 * Se usa para decidir en el panel si la entrada es un QR o un código corto.
 */
function qr_es_valor_firmado(string $texto): bool
{
    $partes = explode(QR_SEPARADOR, trim($texto));
    if (count($partes) !== 2) {
        return false;
    }
    return (bool) preg_match('/^[a-f0-9]{64}$/', $partes[0])
        && (bool) preg_match('/^[a-f0-9]{64}$/', $partes[1]);
}

/**
 * Normaliza el código de ficha corto escrito por el administrador.
 * Acepta "1", "001", "#1", "#001" y devuelve siempre "#001".
 */
function qr_normalizar_codigo(string $codigo): string
{
    $codigo = trim($codigo);

    if ($codigo === '') {
        return '';
    }

    // Elimina cualquier prefijo no numérico y conserva los dígitos.
    if (preg_match('/(\d+)/', $codigo, $m)) {
        $numero = (int) $m[1];
        if ($numero > 0) {
            return sprintf('#%03d', $numero);
        }
    }

    return '';
}
