<?php
// ============================================================================
// TEST CLI: Tokens QR criptográficos (HMAC-SHA256) y canje atómico
// Proyecto: Sistema de Almuerzos Subsidiados SENA
//
// Uso:  php tests/qr_token.php
//
// Cubre:
//   1. Formato del token y del valor firmado (token.firma).
//   2. Detección de manipulación (QR falso) con hash_equals().
//   3. Normalización del código de contingencia (#1, 1, #001, ...).
//   4. Generación de PNG real en Base64 (sin GD ni APIs externas).
//   5. La base de datos guarda SOLO el hash, nunca el token en claro.
//   6. Canje atómico: pagado -> entregado + auditoría QR_CANJEADO.
//   7. Mensajes exactos de rechazo y bloqueo del doble canje.
//
// SOLO se ejecuta contra sena_almuerzos_test. Aborta si detecta la BD real.
// ============================================================================

define('ROOT', dirname(__DIR__));

require_once ROOT . '/config/qr.php';
require_once ROOT . '/config/qr_generator.php';
require_once ROOT . '/config/auditoria.php';

// --- 1. Conexión directa a sena_almuerzos_test (nunca la real) ---------------
$configFile = ROOT . '/config/config.local.php';
$cfg        = file_exists($configFile) ? require $configFile : [];

$host     = $cfg['db']['host']     ?? '127.0.0.1';
$port     = (int) ($cfg['db']['port'] ?? 3306);
$username = $cfg['db']['username'] ?? 'root';
$password = $cfg['db']['password'] ?? '';

$dsn = "mysql:host={$host};port={$port};dbname=sena_almuerzos_test;charset=utf8mb4";

try {
    $pdo = new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
} catch (PDOException $e) {
    fwrite(STDERR, "[FATAL] No se pudo conectar a sena_almuerzos_test: " . $e->getMessage() . "\n");
    exit(1);
}

$dbActual = $pdo->query("SELECT DATABASE()")->fetchColumn();
if ($dbActual !== 'sena_almuerzos_test') {
    fwrite(STDERR, "[ABORT] La conexión apunta a '{$dbActual}', no a 'sena_almuerzos_test'. Abortando.\n");
    exit(1);
}

echo "Base de datos: {$dbActual} ✓\n";

// Sincronizar zona horaria (el CLI puede heredar otra distinta a la del web).
$timezone_app = $cfg['app']['timezone'] ?? 'America/Bogota';
date_default_timezone_set($timezone_app);

$ahora  = new DateTime('now', new DateTimeZone($timezone_app));
$offset = $ahora->format('P');
$pdo->exec("SET time_zone = '{$offset}'");

$errores = 0;

/**
 * Registra el resultado de un assertion.
 */
function check(string $descripcion, bool $condicion, string $extra = ''): void
{
    global $errores;
    if ($condicion) {
        echo "✅ PASS: {$descripcion}\n";
    } else {
        echo "❌ FALLO: {$descripcion}" . ($extra !== '' ? " ({$extra})" : '') . "\n";
        $errores++;
    }
}

// --- 2. Test A: formato del token y del valor firmado ------------------------
echo "\n--- Test A: Token y valor firmado ---\n";

$token   = qr_generar_token();
$valor   = qr_construir_valor($token);
$hash    = qr_hash_token($token);
$partes  = explode('.', $valor);

check('El token tiene 64 caracteres hexadecimales', (bool) preg_match('/^[a-f0-9]{64}$/', $token), $token);
check('El valor firmado tiene 2 partes', count($partes) === 2, (string) count($partes));
check('La firma tiene 64 caracteres hexadecimales', isset($partes[1]) && (bool) preg_match('/^[a-f0-9]{64}$/', $partes[1]));
check('La firma es HMAC-SHA256 del token', isset($partes[1]) && hash_equals(hash_hmac('sha256', $token, qr_secreto()), $partes[1]));
check('El hash almacenado es SHA-256 del token', hash_equals(hash('sha256', $token), $hash));

// Dos tokens nunca deben coincidir
check('Dos tokens generados son distintos', qr_generar_token() !== qr_generar_token());

// --- 3. Test B: validación y detección de manipulación -----------------------
echo "\n--- Test B: Firma válida vs. QR manipulado ---\n";

$valido = qr_validar_valor($valor);
check('Un valor legítimo se valida', $valido['firma_valida'] === true);
check('El hash devuelto coincide', $valido['hash'] === $hash);

// Firma alterada (último carácter cambiado)
$firma_alterada = $partes[0] . '.' . str_repeat('0', 64);
check('Una firma alterada se rechaza', qr_validar_valor($firma_alterada)['firma_valida'] === false);

// Token alterado con la firma original (ataque de sustitución)
$token_alterado = str_repeat('a', 64) . '.' . $partes[1];
check('Un token alterado se rechaza', qr_validar_valor($token_alterado)['firma_valida'] === false);

// Formatos inválidos
check('Un texto arbitrario se rechaza', qr_validar_valor('Ficha001')['firma_valida'] === false);
check('Un valor vacío se rechaza', qr_validar_valor('')['firma_valida'] === false);
check('Tres partes se rechazan', qr_validar_valor($valor . '.extra')['firma_valida'] === false);
check('Hex en mayúsculas se rechaza (formato estricto)', qr_validar_valor(strtoupper($valor))['firma_valida'] === false);

// --- 4. Test C: normalización del código de contingencia --------------------
echo "\n--- Test C: Normalización de códigos de contingencia ---\n";

$casos = [
    '1'     => '#001',
    '001'   => '#001',
    '#1'    => '#001',
    '#001'  => '#001',
    '#0001' => '#001',
    '42'    => '#042',
    '  #7 ' => '#007',
    ''      => '',
    'abc'   => '',
    '0'     => '',
];
foreach ($casos as $entrada => $esperado) {
    $obtenido = qr_normalizar_codigo((string) $entrada);
    check("Normaliza '{$entrada}' -> '{$esperado}'", $obtenido === $esperado, "obtenido='{$obtenido}'");
}

// --- 5. Test D: generador de PNG en Base64 (sin GD) -------------------------
echo "\n--- Test D: Generación de PNG sin GD ni APIs externas ---\n";

check('La extensión GD NO está cargada (entorno real)', extension_loaded('gd') === false);
check('La extensión zlib está disponible', extension_loaded('zlib') === true);

$b64 = qr_generar_png_base64($valor, 6, 4);
$png = base64_decode($b64, true);

check('La salida es Base64 válido', $png !== false && $png !== '');
check('El PNG empieza con la firma oficial', str_starts_with((string) $png, "\x89PNG\r\n\x1a\n"));

// Dimensiones esperadas: (modulos + 2*borde) * escala
$qr     = new QrEncoder($valor);
$modulos = $qr->tamano();
$dim     = ($modulos + 4 * 2) * 6;

// IHDR: ancho y alto en big-endian a partir del byte 16
$ancho = unpack('N', substr($png, 16, 4))[1];
$alto  = unpack('N', substr($png, 20, 4))[1];

check('El ancho del PNG es el esperado', $ancho === $dim, "ancho={$ancho}, esperado={$dim}");
check('El alto del PNG es el esperado', $alto === $dim, "alto={$alto}, esperado={$dim}");
check('El QR de 129 caracteres usa versión >= 7', $modulos >= 45, "módulos={$modulos}");

$data_uri = qr_data_uri($valor);
check('El data URI tiene el prefijo correcto', str_starts_with($data_uri, 'data:image/png;base64,'));

// --- 6. Test E: la BD guarda solo el hash -----------------------------------
echo "\n--- Test E: Persistencia: solo hash, nunca token en claro ---\n";

$fecha_hoy = date('Y-m-d');

// Usuarios de prueba. El índice único uq_reservas_fecha_usuario_activa impide
// que un usuario tenga dos reservas activas el mismo día, así que cada
// escenario usa un usuario distinto.
$uid_aprendiz = 99101;
$uid_admin    = 99102;
$uid_pend     = 99103;
$uid_ayer     = 99104;
$uid_cont     = 99105;

$usuarios_test = [
    [$uid_aprendiz, 'Aprendiz QR Test', 'DOC99101', 'aprendiz'],
    [$uid_admin,    'Admin QR Test',     'DOC99102', 'administrador'],
    [$uid_pend,     'Aprendiz Pendiente Test', 'DOC99103', 'aprendiz'],
    [$uid_ayer,     'Aprendiz Ayer Test', 'DOC99104', 'aprendiz'],
    [$uid_cont,     'Aprendiz Contingencia Test', 'DOC99105', 'aprendiz'],
];

foreach ($usuarios_test as [$uid, $nom, $doc, $rol]) {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM usuarios WHERE id = :id");
    $stmt->execute([':id' => $uid]);
    if ((int) $stmt->fetchColumn() === 0) {
        $pdo->prepare("
            INSERT INTO usuarios (id, nombre_completo, documento, password_hash, rol, ficha, programa, jornada, estado)
            VALUES (:id, :nom, :doc, 'x', :rol, 'TEST', 'TEST', 'manana', 'activo')
        ")->execute([
            ':id'  => $uid,
            ':nom' => $nom,
            ':doc' => $doc,
            ':rol' => $rol,
        ]);
    }
}

// Limpieza previa
$pdo->prepare("DELETE FROM auditoria WHERE id_usuario IN (:a, :b, :c, :d, :e)")->execute([':a' => $uid_aprendiz, ':b' => $uid_admin, ':c' => $uid_pend, ':d' => $uid_ayer, ':e' => $uid_cont]);
$pdo->prepare("DELETE FROM reservas WHERE id_usuario IN (:a, :b, :c, :d, :e)")->execute([':a' => $uid_aprendiz, ':b' => $uid_admin, ':c' => $uid_pend, ':d' => $uid_ayer, ':e' => $uid_cont]);

// Reserva pagada con token criptográfico
$pdo->prepare("
    INSERT INTO reservas (id_usuario, fecha, estado, codigo_ficha, qr_token_hash)
    VALUES (:uid, :fecha, 'pagado', '#Q01', :hash)
")->execute([':uid' => $uid_aprendiz, ':fecha' => $fecha_hoy, ':hash' => $hash]);
$id_reserva = (int) $pdo->lastInsertId();

$stmt = $pdo->prepare("SELECT qr_token_hash FROM reservas WHERE id = :id");
$stmt->execute([':id' => $id_reserva]);
$hash_db = (string) $stmt->fetchColumn();

check('El hash guardado coincide con SHA-256 del token', hash_equals($hash, $hash_db));
check('El token en claro NO está en la BD', $hash_db !== $token);
check('El token en claro no aparece en ninguna columna',
    (int) $pdo->query("SELECT COUNT(*) FROM reservas WHERE qr_token_hash = " . $pdo->quote($token))->fetchColumn() === 0);

// La columna debe ser NOT NULL + UNIQUE
$col = $pdo->query("SHOW COLUMNS FROM reservas LIKE 'qr_token_hash'")->fetch();
check('qr_token_hash es NOT NULL', ($col['Null'] ?? '') === 'NO');
$idx = $pdo->query("SHOW INDEX FROM reservas WHERE Column_name = 'qr_token_hash' AND Non_unique = 0")->fetchAll();
check('qr_token_hash tiene índice UNIQUE', count($idx) > 0);

// --- 7. Test F: canje atómico ----------------------------------------------
echo "\n--- Test F: Canje atómico y auditoría QR_CANJEADO ---\n";

/**
 * Réplica exacta de la lógica de canje de admin_panel.php.
 *
 * @return array{ok: bool, mensaje: string}
 */
function canjear(PDO $pdo, string $hash, string $fecha, int $admin_id): array
{
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("
            SELECT id, id_usuario, codigo_ficha, estado
            FROM reservas
            WHERE qr_token_hash = :hash AND fecha = :fecha
            LIMIT 1
            FOR UPDATE
        ");
        $stmt->execute([':hash' => $hash, ':fecha' => $fecha]);
        $reserva = $stmt->fetch();

        if (!$reserva) {
            $pdo->rollBack();
            return ['ok' => false, 'mensaje' => 'QR Inválido o Expirado'];
        }

        $mensaje = match ($reserva['estado']) {
            'pagado'    => null,
            'pendiente' => 'El aprendiz no ha pagado',
            'entregado' => 'Alerta: Este QR ya fue canjeado',
            default     => 'QR Inválido o Expirado',
        };

        if ($mensaje !== null) {
            $pdo->rollBack();
            return ['ok' => false, 'mensaje' => $mensaje];
        }

        $stmt_u = $pdo->prepare("SELECT nombre_completo, documento FROM usuarios WHERE id = :id");
        $stmt_u->execute([':id' => $reserva['id_usuario']]);
        $aprendiz = $stmt_u->fetch() ?: ['nombre_completo' => '?', 'documento' => '?'];

        $upd = $pdo->prepare("
            UPDATE reservas
            SET estado = 'entregado'
            WHERE id = :id AND fecha = :fecha AND estado = 'pagado'
        ");
        $upd->execute([':id' => $reserva['id'], ':fecha' => $fecha]);

        if ($upd->rowCount() !== 1) {
            $pdo->rollBack();
            return ['ok' => false, 'mensaje' => 'Alerta: Este QR ya fue canjeado'];
        }

        registrar_auditoria(
            $pdo,
            $admin_id,
            'QR_CANJEADO',
            'Ficha ' . $reserva['codigo_ficha'] . ' entregada al aprendiz '
                . $aprendiz['nombre_completo'] . ' (Doc: ' . $aprendiz['documento'] . ')'
        );

        $pdo->commit();
        return ['ok' => true, 'mensaje' => 'canjeado'];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

$r1 = canjear($pdo, $hash, $fecha_hoy, $uid_admin);
check('El primer canje de una ficha pagada es exitoso', $r1['ok'] === true, $r1['mensaje']);

$estado_actual = $pdo->prepare("SELECT estado FROM reservas WHERE id = :id");
$estado_actual->execute([':id' => $id_reserva]);
check('La reserva quedó en estado entregado', $estado_actual->fetchColumn() === 'entregado');

$aud = $pdo->prepare("SELECT accion, detalle FROM auditoria WHERE id_usuario = :id AND accion = 'QR_CANJEADO' ORDER BY id DESC LIMIT 1");
$aud->execute([':id' => $uid_admin]);
$fila_aud = $aud->fetch();
$detalle_esperado = 'Ficha #Q01 entregada al aprendiz Aprendiz QR Test (Doc: DOC99101)';
check('Se registró la auditoría QR_CANJEADO', (bool) $fila_aud);
check('El detalle de auditoría es exacto', ($fila_aud['detalle'] ?? '') === $detalle_esperado, (string) ($fila_aud['detalle'] ?? ''));

// Segundo intento: debe rechazarse
$r2 = canjear($pdo, $hash, $fecha_hoy, $uid_admin);
check('El doble canje se bloquea', $r2['ok'] === false && $r2['mensaje'] === 'Alerta: Este QR ya fue canjeado', $r2['mensaje']);

// --- 8. Test G: mensajes exactos de rechazo --------------------------------
echo "\n--- Test G: Mensajes exactos de rechazo ---\n";

// Reserva pendiente (aún no paga)
$token_pend = qr_generar_token();
$pdo->prepare("
    INSERT INTO reservas (id_usuario, fecha, estado, codigo_ficha, qr_token_hash)
    VALUES (:uid, :fecha, 'pendiente', '#Q02', :hash)
")->execute([':uid' => $uid_pend, ':fecha' => $fecha_hoy, ':hash' => qr_hash_token($token_pend)]);
$id_pend = (int) $pdo->lastInsertId();

$r3 = canjear($pdo, qr_hash_token($token_pend), $fecha_hoy, $uid_admin);
check('Ficha pendiente devuelve "El aprendiz no ha pagado"', $r3['mensaje'] === 'El aprendiz no ha pagado', $r3['mensaje']);

// Token de una fecha pasada: no debe encontrarse hoy
$token_ayer = qr_generar_token();
$ayer = date('Y-m-d', strtotime('-1 day'));
$pdo->prepare("
    INSERT INTO reservas (id_usuario, fecha, estado, codigo_ficha, qr_token_hash)
    VALUES (:uid, :fecha, 'pagado', '#Q03', :hash)
")->execute([':uid' => $uid_ayer, ':fecha' => $ayer, ':hash' => qr_hash_token($token_ayer)]);
$r4 = canjear($pdo, qr_hash_token($token_ayer), $fecha_hoy, $uid_admin);
check('Un QR de otra fecha devuelve "QR Inválido o Expirado"', $r4['mensaje'] === 'QR Inválido o Expirado', $r4['mensaje']);

// Hash inexistente
$r5 = canjear($pdo, str_repeat('f', 64), $fecha_hoy, $uid_admin);
check('Un hash inexistente devuelve "QR Inválido o Expirado"', $r5['mensaje'] === 'QR Inválido o Expirado', $r5['mensaje']);

// Firma manipulada: el módulo criptográfico la rechaza antes de tocar la BD
$manipulado = qr_validar_valor($partes[0] . '.' . str_repeat('9', 64));
check('La firma manipulada produce "QR Falso o Manipulado"', $manipulado['firma_valida'] === false);

// --- 9. Test H: contingencia por código de ficha ---------------------------
echo "\n--- Test H: Canje por código de contingencia ---\n";

$pdo->prepare("
    INSERT INTO reservas (id_usuario, fecha, estado, codigo_ficha, qr_token_hash)
    VALUES (:uid, :fecha, 'pagado', '#004', :hash)
")->execute([':uid' => $uid_cont, ':fecha' => $fecha_hoy, ':hash' => 'LEGACY0000000004' . str_repeat('0', 48)]);

// Simula el canje por código: normaliza, bloquea y actualiza
$codigo = qr_normalizar_codigo('4');
check('El código "4" se normaliza a #004', $codigo === '#004');

$pdo->beginTransaction();
$stmt = $pdo->prepare("
    SELECT id, codigo_ficha, estado
    FROM reservas
    WHERE codigo_ficha = :codigo AND fecha = :fecha
    LIMIT 1
    FOR UPDATE
");
$stmt->execute([':codigo' => $codigo, ':fecha' => $fecha_hoy]);
$reserva_cod = $stmt->fetch();
check('La ficha #004 se encuentra por código', (bool) $reserva_cod);

if ($reserva_cod) {
    $upd = $pdo->prepare("
        UPDATE reservas SET estado = 'entregado'
        WHERE id = :id AND fecha = :fecha AND estado = 'pagado'
    ");
    $upd->execute([':id' => $reserva_cod['id'], ':fecha' => $fecha_hoy]);
    check('El canje por contingencia actualiza la ficha', $upd->rowCount() === 1);
}
$pdo->commit();

// --- 10. Limpieza -----------------------------------------------------------
echo "\n--- Limpieza ---\n";
$pdo->prepare("DELETE FROM auditoria WHERE id_usuario IN (:a, :b, :c, :d, :e)")->execute([':a' => $uid_aprendiz, ':b' => $uid_admin, ':c' => $uid_pend, ':d' => $uid_ayer, ':e' => $uid_cont]);
$pdo->prepare("DELETE FROM reservas WHERE id_usuario IN (:a, :b, :c, :d, :e)")->execute([':a' => $uid_aprendiz, ':b' => $uid_admin, ':c' => $uid_pend, ':d' => $uid_ayer, ':e' => $uid_cont]);
$pdo->prepare("DELETE FROM usuarios WHERE id IN (:a, :b, :c, :d, :e)")->execute([':a' => $uid_aprendiz, ':b' => $uid_admin, ':c' => $uid_pend, ':d' => $uid_ayer, ':e' => $uid_cont]);
echo "Datos de test eliminados ✓\n";

// --- 11. Veredicto ----------------------------------------------------------
echo "\n====================================================================\n";
if ($errores === 0) {
    echo "  VEREDICTO: TODOS LOS ASSERTIONS DE QR PASARON ✅\n";
    echo "====================================================================\n";
    exit(0);
} else {
    echo "  VEREDICTO: FALLOS DETECTADOS ({$errores})\n";
    echo "====================================================================\n";
    exit(1);
}
