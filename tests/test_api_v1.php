<?php
declare(strict_types=1);

/**
 * Suite E2E de la API REST v1 (sistema_almuerzos).
 *
 * PHP 8.1+ | cURL nativo | Sesiones PHP inyectadas en disco (compatibles con Apache/XAMPP)
 *
 * Ejecución: php.exe tests/test_api_v1.php
 */

require_once __DIR__ . '/../config/database.php';

const BASE_URL        = 'http://127.0.0.1/sistema_almuerzos';
const CSRF_TOKEN_TEST = 'csrf_token_test_12345678901234567890';
const NOMBRE_USUARIO  = 'Aprendiz Test';
const NOMBRE_COCINA   = 'Cocina Test';

/**
 * Devuelve la instancia PDO conectada a la base de datos de pruebas.
 *
 * config/database.php se carga siempre (es requisito del proyecto), pero su
 * configuracion local puede apuntar a la base de datos de produccion. Por eso
 * se reconstruye la conexion sobre 'sena_almuerzos_test' reutilizando las
 * mismas credenciales, y en caso de fallo se recurre a la instancia original.
 */
function obtener_pdo_pruebas(): PDO
{
    global $pdo;

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        fwrite(STDERR, "ERROR: config/database.php no expuso una instancia PDO valida.\n");
        exit(1);
    }

    $dbActual = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    if ($dbActual === 'sena_almuerzos_test') {
        return $pdo;
    }

    $configFile = __DIR__ . '/../config/config.local.php';
    $cfg = is_file($configFile) ? (array)require $configFile : [];

    $host     = $cfg['db']['host']     ?? getenv('DB_HOST')     ?: '127.0.0.1';
    $port     = $cfg['db']['port']     ?? getenv('DB_PORT')     ?: 3306;
    $username = $cfg['db']['username'] ?? getenv('DB_USER')     ?: 'root';
    $password = $cfg['db']['password'] ?? getenv('DB_PASSWORD') ?: '';
    $charset  = $cfg['db']['charset']  ?? getenv('DB_CHARSET')  ?: 'utf8mb4';

    $dsn = "mysql:host={$host};port={$port};dbname=sena_almuerzos_test;charset={$charset}";

    try {
        $pdoPruebas = new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    } catch (PDOException $e) {
        fwrite(STDERR, "ERROR: no se pudo conectar a 'sena_almuerzos_test': " . $e->getMessage() . PHP_EOL);
        fwrite(STDERR, "Verifique que la base de datos de pruebas exista en MariaDB.\n");
        exit(1);
    }

    $zona = $cfg['app']['timezone'] ?? 'America/Bogota';
    try {
        $offset = (new DateTime('now', new DateTimeZone($zona)))->format('P');
        $pdoPruebas->exec("SET time_zone = '{$offset}'");
    } catch (Throwable $e) {
        // El ajuste de zona horaria no es critico para las pruebas.
    }

    return $pdoPruebas;
}

/**
 * Detecta el directorio de sesiones used por Apache/XAMPP para poder escribir
 * archivos de sesion legibles por el servidor web.
 */
function directorio_sesiones_apache(): string
{
    $candidatos = [];

    $iniPath = getenv('PHPRC');
    if (is_string($iniPath) && $iniPath !== '') {
        $candidatos[] = rtrim($iniPath, "\\/") . DIRECTORY_SEPARATOR . 'php.ini';
    }
    $candidatos[] = 'C:\\xampp\\php\\php.ini';
    $candidatos[] = 'C:\\xampp\\php\\php.ini-production';
    $candidatos[] = 'C:\\xampp\\php\\php.ini-development';

    foreach ($candidatos as $ini) {
        if (!is_file($ini) || !is_readable($ini)) {
            continue;
        }
        $contenido = (string)@file_get_contents($ini);
        if (preg_match('/^\s*session\.save_path\s*=\s*"?([^"\r\n]+)"?/mi', $contenido, $m)) {
            $ruta = trim($m[1]);
            if ($ruta !== '' && is_dir($ruta) && is_writable($ruta)) {
                return $ruta;
            }
        }
    }

    if (is_dir('C:\\xampp\\tmp') && is_writable('C:\\xampp\\tmp')) {
        return 'C:\\xampp\\tmp';
    }

    return (string)sys_get_temp_dir();
}

/**
 * Genera un identificador de sesion PHP valido:
 * - Solo caracteres admitidos por PHP: [A-Za-z0-9,-]
 * - Longitud igual a session.sid_length (26 por defecto en XAMPP)
 */
function generar_id_sesion(string $prefijo): string
{
    $prefijo = preg_replace('/[^A-Za-z0-9,-]/', '', $prefijo) ?? '';
    $prefijo = substr($prefijo, 0, 12);

    $longitudObjetivo = 26;
    $ini = '';
    $rutaIni = (string)@ini_get('cfg_file_path');
    if ($rutaIni !== '' && is_file($rutaIni)) {
        $ini = (string)@file_get_contents($rutaIni);
    }
    if ($ini === '' && is_file('C:\\xampp\\php\\php.ini')) {
        $ini = (string)@file_get_contents('C:\\xampp\\php\\php.ini');
    }
    if (is_string($ini) && preg_match('/^\s*session\.sid_length\s*=\s*(\d+)/mi', $ini, $m)) {
        $longitudObjetivo = max(1, (int)$m[1]);
    }

    $alfabeto = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
    $restante = max(0, $longitudObjetivo - strlen($prefijo));

    $aleatorio = '';
    for ($i = 0; $i < $restante; $i++) {
        $aleatorio .= $alfabeto[random_int(0, strlen($alfabeto) - 1)];
    }

    return $prefijo . $aleatorio;
}

/**
 * Serializa un valor al formato interno del handler de sesiones "files" de PHP.
 */
function serializar_sesion_php(mixed $valor): string
{
    if (is_bool($valor)) {
        return 'b:' . ($valor ? '1' : '0') . ';';
    }
    if (is_int($valor)) {
        return 'i:' . $valor . ';';
    }
    if (is_float($valor)) {
        return 'd:' . $valor . ';';
    }
    if ($valor === null) {
        return 'N;';
    }
    if (is_string($valor)) {
        return 's:' . strlen($valor) . ':"' . $valor . '";';
    }
    if (is_array($valor)) {
        $salida = '';
        foreach ($valor as $clave => $item) {
            $salida .= $clave . '|' . serializar_sesion_php($item);
        }
        return $salida;
    }
    return 'b:0;';
}

/**
 * Crea un archivo de sesion PHP en disco con el formato nativo del handler
 * "files", usando el mismo session.save_path que Apache/XAMPP.
 *
 * Se escribe el archivo directamente (sin session_start()) para evitar el
 * error "Session ini settings cannot be changed after headers have already
 * been sent" en ejecucion CLI, y para que el servidor web pueda leer la
 * sesion aunque session.use_strict_mode este activo en Apache.
 */
function crear_sesion_prueba(string $idSesion, int $idUsuario, string $rol): string
{
    $dir = directorio_sesiones_apache();

    $datos = [
        'id_usuario'    => $idUsuario,
        'usuario_id'    => $idUsuario,
        'rol'           => $rol,
        'csrf_token'    => CSRF_TOKEN_TEST,
        'creada_en'     => time(),
        'ultimo_acceso' => time(),
    ];

    $contenido = '';
    foreach ($datos as $clave => $valor) {
        $contenido .= $clave . '|' . serializar_sesion_php($valor);
    }

    $archivo = $dir . DIRECTORY_SEPARATOR . 'sess_' . $idSesion;
    if (@file_put_contents($archivo, $contenido) === false) {
        fwrite(STDERR, "ERROR: no se pudo escribir el archivo de sesion '{$archivo}'.\n");
        exit(1);
    }

    // Verificacion: el archivo debe existir y ser legible por el servidor web.
    if (!is_file($archivo) || !is_readable($archivo)) {
        fwrite(STDERR, "ERROR: el archivo de sesion '{$archivo}' no es legible.\n");
        exit(1);
    }

    return $idSesion;
}

/**
 * Elimina fisicamente los archivos de sesion generados por la suite.
 */
function eliminar_sesion_prueba(string $idSesion): void
{
    if ($idSesion === '') {
        return;
    }
    $dir = directorio_sesiones_apache();
    @unlink($dir . DIRECTORY_SEPARATOR . 'sess_' . $idSesion);
}

/**
 * Elimina los usuarios de prueba (seeding defensivo) y devuelve sus IDs.
 * @return array{aprendiz:int,cocina:int}
 */
function sembrar_usuarios_prueba(PDO $pdo): array
{
    $hash = password_hash('123456', PASSWORD_BCRYPT);

    $stmt = $pdo->prepare(
        "SELECT id FROM usuarios WHERE documento = :documento LIMIT 1"
    );

    $usuarios = [
        'aprendiz' => ['documento' => '1000000000', 'nombre' => NOMBRE_USUARIO, 'rol' => 'aprendiz'],
        'cocina'   => ['documento' => '9000000000', 'nombre' => NOMBRE_COCINA,  'rol' => 'cocina'],
    ];

    $ids = [];
    foreach ($usuarios as $clave => $datos) {
        $stmt->execute([':documento' => $datos['documento']]);
        $id = $stmt->fetchColumn();

        if ($id === false || $id === null) {
            $ins = $pdo->prepare(
                "INSERT INTO usuarios (documento, nombre_completo, password_hash, rol, estado)
                 VALUES (:documento, :nombre, :password_hash, :rol, 'activo')"
            );
            $ins->execute([
                ':documento'     => $datos['documento'],
                ':nombre'        => $datos['nombre'],
                ':password_hash' => $hash,
                ':rol'           => $datos['rol'],
            ]);
            $id = $pdo->lastInsertId();
        } else {
            $upd = $pdo->prepare(
                "UPDATE usuarios
                    SET nombre_completo = :nombre,
                        password_hash = :password_hash,
                        rol = :rol,
                        estado = 'activo'
                  WHERE id = :id"
            );
            $upd->execute([
                ':nombre'        => $datos['nombre'],
                ':password_hash' => $hash,
                ':rol'           => $datos['rol'],
                ':id'            => (int)$id,
            ]);
        }

        $ids[$clave] = (int)$id;
    }

    return $ids;
}

/**
 * Ejecuta una peticion HTTP con cURL nativo.
 *
 * @param string      $url        URL destino
 * @param string      $metodo     Metodo HTTP
 * @param string|null $body       Cuerpo ya serializado (JSON puro o form-urlencoded)
 * @param array       $headers    Cabeceras adicionales
 * @param string      $sessionId  Identificador de sesion PHP a enviar en la cookie
 *
 * @return array{status:int,body:array,raw:string,error:string}
 */
function peticion_curl(
    string $url,
    string $metodo = 'GET',
    ?string $body = null,
    array $headers = [],
    string $sessionId = ''
): array {
    $ch = curl_init();
    if ($ch === false) {
        return ['status' => 0, 'body' => [], 'raw' => '', 'error' => 'curl_init fallo'];
    }

    $cabeceras = [];
    foreach ($headers as $nombre => $valor) {
        $cabeceras[] = is_int($nombre) ? (string)$valor : "{$nombre}: {$valor}";
    }
    if ($sessionId !== '') {
        $cabeceras[] = "Cookie: PHPSESSID={$sessionId}";
    }

    $opciones = [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => false,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
    ];

    $metodo = strtoupper($metodo);
    if ($metodo === 'POST') {
        $opciones[CURLOPT_POST] = true;
        $opciones[CURLOPT_POSTFIELDS] = $body ?? '';
    } elseif ($metodo !== 'GET') {
        $opciones[CURLOPT_CUSTOMREQUEST] = $metodo;
        if ($body !== null) {
            $opciones[CURLOPT_POSTFIELDS] = $body;
        }
    }

    if (!empty($cabeceras)) {
        $opciones[CURLOPT_HTTPHEADER] = $cabeceras;
    }

    curl_setopt_array($ch, $opciones);

    $raw = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    $json = [];
    if (is_string($raw) && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $json = $decoded;
        }
    }

    return [
        'status' => $httpCode,
        'body'   => $json,
        'raw'    => is_string($raw) ? $raw : '',
        'error'  => $error,
    ];
}

function registrar_paso(string $nombre): void
{
    echo "[PASS] {$nombre}\n";
}

function registrar_fallo(string $nombre, string $detalle = ''): void
{
    echo "[FAIL] {$nombre}" . ($detalle !== '' ? " - {$detalle}" : '') . "\n";
}

/**
 * Construye el detalle legible de una respuesta fallida.
 */
function detalle_respuesta(array $respuesta): string
{
    $cuerpo = $respuesta['body'];
    $texto = !empty($cuerpo) ? (string)json_encode($cuerpo, JSON_UNESCAPED_UNICODE) : '';
    if ($texto === '') {
        $texto = substr((string)$respuesta['raw'], 0, 300);
    }
    $err = (string)$respuesta['error'];
    if ($err !== '') {
        $texto = trim($texto . ' cURL: ' . $err);
    }
    return trim($texto . ' httpCode=' . (int)$respuesta['status']);
}

// ============================================================================
// SETUP
// ============================================================================

$pdo = obtener_pdo_pruebas();
$directorioSesiones = directorio_sesiones_apache();
$idSessAprendiz = '';
$idSessCocina = '';
$tokenFirmado = '';
$passed = 0;
$failed = 0;

try {
    echo "== Setup ==\n";
    echo "Base de datos: sena_almuerzos_test\n";
    echo "Directorio de sesiones: {$directorioSesiones}\n\n";

    // Limpieza idempotente + siembra de cupos del dia
    $pdo->exec("DELETE FROM reservas WHERE fecha = CURRENT_DATE()");
    $pdo->exec("DELETE FROM auditoria WHERE fecha_hora >= CONCAT(CURRENT_DATE(), ' 00:00:00')");
    $pdo->exec("DELETE FROM cupos_dia WHERE fecha = CURRENT_DATE()");
    $pdo->exec("INSERT INTO cupos_dia (fecha, cupos_disponibles, ultimo_consecutivo) VALUES (CURRENT_DATE(), 50, 0)");

    // Seeding de usuarios de prueba (aprendiz y cocina)
    $idsUsuarios = sembrar_usuarios_prueba($pdo);
    echo "Usuario aprendiz de prueba: id={$idsUsuarios['aprendiz']} documento=1000000000\n";
    echo "Usuario cocina de prueba:   id={$idsUsuarios['cocina']} documento=9000000000\n\n";

    // Inyeccion de sesiones PHP nativas en el almacenamiento de Apache.
    // Los IDs deben cumplir el formato aceptado por PHP: [A-Za-z0-9,-] y la
    // longitud maxima configurada en session.sid_length.
    $idSessAprendiz = crear_sesion_prueba(
        generar_id_sesion('tsesap_'),
        $idsUsuarios['aprendiz'],
        'aprendiz'
    );
    $idSessCocina = crear_sesion_prueba(
        generar_id_sesion('tsesc_'),
        $idsUsuarios['cocina'],
        'cocina'
    );
    echo "Sesion aprendiz: {$idSessAprendiz}\n";
    echo "Sesion cocina:   {$idSessCocina}\n\n";

    // Cabeceras comunes: X-Test-Env enruta la BD del servidor a sena_almuerzos_test
    $cabecerasComunes = [
        'Accept'       => 'application/json',
        'X-Test-Env'   => 'true',
        'X-Requested-With' => 'XMLHttpRequest',
    ];

    // -----------------------------------------------------------------------
    // Test 1: Reserva Exitosa
    // -----------------------------------------------------------------------
    echo "== Test 1: Reserva Exitosa ==\n";
    $respuesta1 = peticion_curl(
        BASE_URL . '/api/v1/reservar.php',
        'POST',
        json_encode([], JSON_UNESCAPED_UNICODE),
        array_merge($cabecerasComunes, [
            'Content-Type'  => 'application/json',
            'X-CSRF-Token'  => CSRF_TOKEN_TEST,
        ]),
        $idSessAprendiz
    );
    $httpCode1 = (int)$respuesta1['status'];
    $json1 = $respuesta1['body'];

    if ($httpCode1 === 201 && isset($json1['success']) && $json1['success'] === true) {
        $tokenFirmado = (string)($json1['data']['qr_token'] ?? '');
        // C-02: la reserva se crea como 'pendiente' cuando no se usa saldo.
        // Para que el flujo de canje (Test 3) funcione, confirmamos el pago en BD.
        $idReservaTest1 = (int)($json1['data']['reservaId'] ?? $json1['data']['id_reserva'] ?? $json1['data']['id'] ?? 0);
        if ($idReservaTest1 > 0) {
            $stmtPagoTest = $pdo->prepare("UPDATE reservas SET estado = 'pagado' WHERE id = :id AND estado = 'pendiente'");
            $stmtPagoTest->execute([':id' => $idReservaTest1]);
        } else {
            $pdo->exec("UPDATE reservas SET estado = 'pagado' WHERE fecha = CURRENT_DATE() AND estado = 'pendiente' AND id_usuario = " . (int)$idsUsuarios['aprendiz']);
        }
        registrar_paso('Test 1: Reserva Exitosa (HTTP 201, success=true)');
        $passed++;
    } else {
        registrar_fallo('Test 1: Reserva Exitosa (HTTP 201, success=true)', detalle_respuesta($respuesta1));
        $failed++;
    }

    // -----------------------------------------------------------------------
    // Test 2: Prevencion de Reserva Duplicada
    // -----------------------------------------------------------------------
    echo "== Test 2: Prevencion de Reserva Duplicada ==\n";
    $respuesta2 = peticion_curl(
        BASE_URL . '/api/v1/reservar.php',
        'POST',
        json_encode([], JSON_UNESCAPED_UNICODE),
        array_merge($cabecerasComunes, [
            'Content-Type'  => 'application/json',
            'X-CSRF-Token'  => CSRF_TOKEN_TEST,
        ]),
        $idSessAprendiz
    );
    $httpCode2 = (int)$respuesta2['status'];
    $json2 = $respuesta2['body'];

    if ($httpCode2 === 409 && isset($json2['code']) && $json2['code'] === 'ALREADY_RESERVED') {
        registrar_paso('Test 2: Reserva Duplicada bloqueada (HTTP 409, ALREADY_RESERVED)');
        $passed++;
    } else {
        registrar_fallo('Test 2: Reserva Duplicada bloqueada (HTTP 409, ALREADY_RESERVED)', detalle_respuesta($respuesta2));
        $failed++;
    }

    // -----------------------------------------------------------------------
    // Test 3: Canje Exitoso en Cocina
    // -----------------------------------------------------------------------
    echo "== Test 3: Canje Exitoso por Cocina ==\n";
    $payloadCanje = json_encode(['qr_signed_token' => $tokenFirmado], JSON_UNESCAPED_UNICODE);
    $respuesta3 = peticion_curl(
        BASE_URL . '/api/v1/canjear.php',
        'POST',
        (string)$payloadCanje,
        array_merge($cabecerasComunes, [
            'Content-Type'  => 'application/json',
            'X-CSRF-Token'  => CSRF_TOKEN_TEST,
        ]),
        $idSessCocina
    );
    $httpCode3 = (int)$respuesta3['status'];
    $json3 = $respuesta3['body'];

    if (
        $httpCode3 === 200
        && isset($json3['success']) && $json3['success'] === true
        && isset($json3['data']['nuevoEstado']) && $json3['data']['nuevoEstado'] === 'entregado'
    ) {
        registrar_paso('Test 3: Canje exitoso por Cocina (HTTP 200, estado=entregado)');
        $passed++;
    } else {
        registrar_fallo('Test 3: Canje exitoso por Cocina (HTTP 200, estado=entregado)', detalle_respuesta($respuesta3));
        $failed++;
    }

    // -----------------------------------------------------------------------
    // Test 4a: Bloqueo de Doble Canje
    // -----------------------------------------------------------------------
    echo "== Test 4a: Bloqueo de Doble Canje ==\n";
    $respuesta4a = peticion_curl(
        BASE_URL . '/api/v1/canjear.php',
        'POST',
        (string)$payloadCanje,
        array_merge($cabecerasComunes, [
            'Content-Type'  => 'application/json',
            'X-CSRF-Token'  => CSRF_TOKEN_TEST,
        ]),
        $idSessCocina
    );
    $httpCode4a = (int)$respuesta4a['status'];
    $json4a = $respuesta4a['body'];

    if ($httpCode4a === 409 && isset($json4a['code']) && $json4a['code'] === 'ALREADY_REDEEMED') {
        registrar_paso('Test 4a: Doble canje bloqueado (HTTP 409, ALREADY_REDEEMED)');
        $passed++;
    } else {
        registrar_fallo('Test 4a: Doble canje bloqueado (HTTP 409, ALREADY_REDEEMED)', detalle_respuesta($respuesta4a));
        $failed++;
    }

    // -----------------------------------------------------------------------
    // Test 4b: Token Manipulado
    // -----------------------------------------------------------------------
    echo "== Test 4b: Rechazo de Token Manipulado ==\n";
    $payloadManipulado = json_encode(['qr_signed_token' => 'token_falso.firma_invalida'], JSON_UNESCAPED_UNICODE);
    $respuesta4b = peticion_curl(
        BASE_URL . '/api/v1/canjear.php',
        'POST',
        (string)$payloadManipulado,
        array_merge($cabecerasComunes, [
            'Content-Type'  => 'application/json',
            'X-CSRF-Token'  => CSRF_TOKEN_TEST,
        ]),
        $idSessCocina
    );
    $httpCode4b = (int)$respuesta4b['status'];
    $json4b = $respuesta4b['body'];

    if ($httpCode4b === 422 && isset($json4b['code']) && $json4b['code'] === 'INVALID_SIGNATURE') {
        registrar_paso('Test 4b: Token manipulado rechazado (HTTP 422, INVALID_SIGNATURE)');
        $passed++;
    } else {
        registrar_fallo('Test 4b: Token manipulado rechazado (HTTP 422, INVALID_SIGNATURE)', detalle_respuesta($respuesta4b));
        $failed++;
    }
} catch (Throwable $e) {
    registrar_fallo('Ejecucion de la suite', get_class($e) . ': ' . $e->getMessage());
    $failed++;
} finally {
    // -----------------------------------------------------------------------
    // Teardown garantizado
    // -----------------------------------------------------------------------
    try {
        $pdo->exec("DELETE FROM reservas WHERE fecha = CURRENT_DATE()");
        $pdo->exec("DELETE FROM auditoria WHERE fecha_hora >= CONCAT(CURRENT_DATE(), ' 00:00:00')");
    } catch (Throwable $e) {
        fwrite(STDERR, "WARN: limpieza de base de datos falló: " . $e->getMessage() . PHP_EOL);
    }

    eliminar_sesion_prueba($idSessAprendiz);
    eliminar_sesion_prueba($idSessCocina);

    $total = $passed + $failed;
    echo "\n====================================\n";
    echo " Suite E2E API v1 - Resumen\n";
    echo "====================================\n";
    echo " Assertions ejecutadas: {$total}\n";
    echo " Aprobadas [PASS]:      {$passed}\n";
    echo " Fallidas  [FAIL]:      {$failed}\n";
    echo "====================================\n";

    exit($failed === 0 ? 0 : 1);
}
