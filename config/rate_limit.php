<?php
// ============================================================================
// MÓDULO DE RATE LIMITING ANTI-FUERZA BRUTA
// Proyecto: Sistema de Almuerzos Subsidiados SENA
// ----------------------------------------------------------------------------
// Limita los intentos fallidos por acción y clave: por ejemplo, el login por
// IP + documento y el registro por IP. El estado vive en archivos JSON dentro
// de sys_get_temp_dir(), protegidos con flock() en modo exclusivo.
//
// POR QUÉ flock():
//   Si dos peticiones simultáneas leen el mismo contador, lo incrementan y
//   escriben una sola vez, el atacante gana un intento gratis. El bloqueo
//   exclusivo serializa el ciclo leer -> modificar -> escribir.
//
// TOLERANCIA A FALLOS:
//   Un archivo ausente, vacío o con JSON corrupto se interpreta como "sin
//   intentos" y se sobrescribe. Si el sistema de archivos no está disponible,
//   el limitador deja pasar la petición (fail-open) y lo registra en el log:
//   es preferible un login disponible a un login roto.
//
// PRIVACIDAD:
//   El nombre del archivo usa hash('sha256', clave), nunca el documento en
//   claro, y se prefija con el nombre del proyecto para no colisionar con
//   otros sistemas que compartan el directorio temporal.
// ============================================================================

const RATE_LIMIT_PREFIJO       = 'sena_almuerzos_rl_';
const RATE_LIMIT_MAX_REGISTROS = 200;

/**
 * Devuelve la IP del cliente para usar como clave del limitador.
 *
 * Se usa SIEMPRE $_SERVER['REMOTE_ADDR']. No se confía en X-Forwarded-For:
 * cualquier cliente puede enviar esa cabecera y falsificar su IP para evadir
 * el bloqueo. Si el sistema se despliega detrás de un proxy inverso, la IP
 * que se limita es la del proxy; para leer la IP real habría que validar
 * REMOTE_ADDR contra una lista explícita de proxies de confianza.
 */
function rate_limit_ip(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';

    if (is_string($ip) && $ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
        return $ip;
    }

    return 'desconocida';
}

/**
 * Ruta del archivo de estado para una acción y clave concretas.
 */
function rate_limit_archivo(string $accion, string $clave): string
{
    $accion_segura = strtolower((string) preg_replace('/[^A-Za-z0-9_]+/', '_', $accion));
    if ($accion_segura === '') {
        $accion_segura = 'accion';
    }

    $huella = hash('sha256', $accion . '|' . $clave);

    return rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR
        . RATE_LIMIT_PREFIJO
        . $accion_segura
        . '_'
        . $huella
        . '.json';
}

/**
 * Lee el estado desde un manejador ya bloqueado.
 *
 * @return int[]|null Lista de marcas de tiempo, o null si el archivo está
 *                    vacío o el JSON es inválido/corrupto.
 */
function rate_limit_leer($handle): ?array
{
    rewind($handle);
    $contenido = stream_get_contents($handle);

    if ($contenido === false || trim($contenido) === '') {
        return null;
    }

    $datos = json_decode($contenido, true);
    if (!is_array($datos)) {
        return null;
    }

    $intentos = [];
    foreach ($datos as $valor) {
        if (is_int($valor) || (is_string($valor) && preg_match('/^[0-9]+$/', $valor) === 1)) {
            $marca = (int) $valor;
            if ($marca > 0) {
                $intentos[] = $marca;
            }
        }
    }

    return $intentos;
}

/**
 * Descarta los intentos fuera de la ventana y los ordena del más antiguo al
 * más reciente (rate_limit_verificar necesita el más antiguo para calcular
 * cuánto falta para desbloquear).
 *
 * @param int[] $intentos
 * @return int[]
 */
function rate_limit_vigentes(array $intentos, int $ventana_seg): array
{
    $limite = time() - max(1, $ventana_seg);
    $vigentes = [];

    foreach ($intentos as $marca) {
        if ($marca > $limite) {
            $vigentes[] = (int) $marca;
        }
    }

    sort($vigentes);

    return $vigentes;
}

/**
 * Sobrescribe el archivo con el estado serializado, sin recrear el inodo.
 * Debe llamarse con el bloqueo exclusivo ya tomado.
 *
 * @param resource $handle
 * @param int[]    $intentos
 */
function rate_limit_guardar($handle, array $intentos): void
{
    $json = json_encode(array_values($intentos), JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        $json = '[]';
    }

    rewind($handle);
    fwrite($handle, $json);
    ftruncate($handle, strlen($json));
    fflush($handle);
}

/**
 * Comprueba si una acción sigue permitida para una clave.
 *
 * @return array{permitido: bool, espera_seg: int}
 */
function rate_limit_verificar(string $accion, string $clave, int $max_intentos = 5, int $ventana_seg = 600): array
{
    $max_intentos = max(1, $max_intentos);
    $ventana_seg  = max(1, $ventana_seg);

    $handle = @fopen(rate_limit_archivo($accion, $clave), 'c+');

    if ($handle === false) {
        error_log('[RATE LIMIT WARN] No se pudo abrir el estado para la acción "' . $accion . '". Se permite la petición.');
        return ['permitido' => true, 'espera_seg' => 0];
    }

    try {
        if (!flock($handle, LOCK_EX)) {
            error_log('[RATE LIMIT WARN] No se pudo bloquear el estado para la acción "' . $accion . '". Se permite la petición.');
            return ['permitido' => true, 'espera_seg' => 0];
        }

        $intentos = rate_limit_vigentes(rate_limit_leer($handle) ?? [], $ventana_seg);

        // Reescribe el estado depurado: si el archivo estaba corrupto, esto lo
        // repara sin abortar el flujo de login o registro.
        rate_limit_guardar($handle, $intentos);

        if (count($intentos) < $max_intentos) {
            return ['permitido' => true, 'espera_seg' => 0];
        }

        // La ventana se libera cuando expira el intento más antiguo.
        $espera = ($intentos[0] + $ventana_seg) - time();
        if ($espera < 0) {
            $espera = 0;
        }

        return ['permitido' => false, 'espera_seg' => $espera];

    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/**
 * Registra un intento fallido y limpia los registros expirados.
 */
function rate_limit_registrar_fallo(string $accion, string $clave, int $ventana_seg = 600): void
{
    $ventana_seg = max(1, $ventana_seg);

    $handle = @fopen(rate_limit_archivo($accion, $clave), 'c+');

    if ($handle === false) {
        error_log('[RATE LIMIT WARN] No se pudo abrir el estado para registrar un fallo de "' . $accion . '".');
        return;
    }

    try {
        if (!flock($handle, LOCK_EX)) {
            error_log('[RATE LIMIT WARN] No se pudo bloquear el estado para registrar un fallo de "' . $accion . '".');
            return;
        }

        $intentos   = rate_limit_vigentes(rate_limit_leer($handle) ?? [], $ventana_seg);
        $intentos[] = time();

        // Tope defensivo: la ventana ya acota el crecimiento, pero así el
        // archivo nunca puede medrar sin límite ante ráfagas anómalas.
        if (count($intentos) > RATE_LIMIT_MAX_REGISTROS) {
            $intentos = array_slice($intentos, -RATE_LIMIT_MAX_REGISTROS);
        }

        rate_limit_guardar($handle, $intentos);

    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/**
 * Borra el contador de una acción y clave (login o registro exitoso).
 *
 * Se vacía el contenido en lugar de eliminar el archivo: borrarlo mientras
 * otro proceso lo tiene abierto provocaría que su escritura se pierda en un
 * inodo sin nombre. Un array vacío deja el contador en cero sin esa carrera.
 */
function rate_limit_limpiar(string $accion, string $clave): void
{
    $archivo = rate_limit_archivo($accion, $clave);

    if (!is_file($archivo)) {
        return;
    }

    $handle = @fopen($archivo, 'c+');

    if ($handle === false) {
        error_log('[RATE LIMIT WARN] No se pudo abrir el estado para limpiar "' . $accion . '".');
        return;
    }

    try {
        if (!flock($handle, LOCK_EX)) {
            return;
        }

        rate_limit_guardar($handle, []);

    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}
