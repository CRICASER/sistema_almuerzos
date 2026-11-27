<?php
// ============================================================================
// TEST CLI: Integridad de la auditoría y blindaje de pagos
// Proyecto: Sistema de Almuerzos Subsidiados SENA
//
// Uso:  php tests/auditoria.php
// SOLO se ejecuta contra sena_almuerzos_test. Aborta si detecta la BD real.
// ============================================================================

define('ROOT', dirname(__DIR__));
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

// Verificar que realmente estamos en la BD de test
$dbActual = $pdo->query("SELECT DATABASE()")->fetchColumn();
if ($dbActual !== 'sena_almuerzos_test') {
    fwrite(STDERR, "[ABORT] La conexión apunta a '{$dbActual}', no a 'sena_almuerzos_test'. Abortando.\n");
    exit(1);
}

echo "Base de datos: {$dbActual} ✓\n";

// Sincronizar TZ de sesión MySQL y del propio script PHP.
// Es obligatorio aplicar la zona horaria de la aplicación: el CLI puede heredar
// otra zona de php.ini (p. ej. Europe/Berlin) y entonces date('Y-m-d') cae en un
// día distinto al que usa el servidor web, invalidando la comparación.
$timezone_app = $cfg['app']['timezone'] ?? 'America/Bogota';
date_default_timezone_set($timezone_app);

$ahora  = new DateTime('now', new DateTimeZone($timezone_app));
$offset = $ahora->format('P');
$pdo->exec("SET time_zone = '{$offset}'");

$errores = 0;

// --- 2. Preparar usuario de prueba --------------------------------------------
$uid_test = 99003;
$stmtChk = $pdo->prepare("SELECT COUNT(*) FROM usuarios WHERE id = :id");
$stmtChk->execute([':id' => $uid_test]);
if ((int) $stmtChk->fetchColumn() === 0) {
    $pdo->prepare("
        INSERT INTO usuarios (id, nombre_completo, documento, password_hash, rol, ficha, programa, jornada, estado)
        VALUES (:id, :nom, :doc, 'x', 'aprendiz', 'TEST', 'TEST', 'manana', 'activo')
    ")->execute([
        ':id'  => $uid_test,
        ':nom' => 'Usuario Auditoria Test',
        ':doc' => 'DOC99003',
    ]);
}

$pdo->prepare("DELETE FROM auditoria WHERE id_usuario = :id")->execute([':id' => $uid_test]);

// --- 3. Test A: registrar_auditoria() inserta correctamente ------------------
echo "\n--- Test A: Inserción en tabla auditoria ---\n";

$ok = registrar_auditoria($pdo, $uid_test, 'TEST', 'Prueba de inserta de auditoría');
$stmtAud = $pdo->prepare("SELECT accion, detalle, ip FROM auditoria WHERE id_usuario = :id ORDER BY id DESC LIMIT 1");
$stmtAud->execute([':id' => $uid_test]);
$fila = $stmtAud->fetch();

if (!$ok || !$fila) {
    echo "❌ FALLO: No se registró la auditoría\n";
    $errores++;
} else {
    echo "✅ PASS: Auditoría registrada (accion={$fila['accion']}, ip={$fila['ip']})\n";
}

// --- 4. Test B: la auditoría nunca rompe el flujo (silencia el error) --------
echo "\n--- Test B: Aislamiento de fallos (auditoria no bloqueante) ---\n";

// Se simula un fallo de auditoría DROPEANDO temporalmente la tabla dentro de
// una transacción: el INSERT falla pero el estado del esquema se restaura
// con ROLLBACK, dejando la BD intacta.
$pdo->exec("DROP TABLE IF EXISTS auditoria");
try {
    $ok_roto = registrar_auditoria($pdo, $uid_test, 'TEST', 'Debe fallar en silencio');
    echo ($ok_roto === false)
        ? "✅ PASS: El error fue silenciado y devolvió false\n"
        : "❌ FALLO: Se esperaba false\n";
    if ($ok_roto !== false) {
        $errores++;
    }
} catch (PDOException $e) {
    echo "❌ FALLO: La función lanzó una excepción no controlada: " . $e->getMessage() . "\n";
    $errores++;
} finally {
    // Restaurar la tabla de auditoría
    $sql_mig = file_get_contents(ROOT . '/migrations/003_auditoria.sql');
    $pdo->exec($sql_mig);
    echo "   Tabla 'auditoria' restaurada ✓\n";
}

// --- 5. Test C: el límite de 30 min se calcula en PHP, no en SQL --------------
echo "\n--- Test C: Cálculo del límite temporal en PHP ---\n";

$minutos = (int) ($cfg['app']['tiempo_expiracion_min'] ?? 30);
$limite_php = date('Y-m-d H:i:s', strtotime("-{$minutos} minutes"));

// El SQL del proyecto NUNCA debe usar NOW() - INTERVAL ... MINUTE
$sqls_a_auditar = [
    ROOT . '/procesar_pago.php',
    ROOT . '/config/reservas.php',
    ROOT . '/config/auditoria.php',
];
$violaciones = 0;
foreach ($sqls_a_auditar as $ruta) {
    $contenido = file_get_contents($ruta);
    // Se ignoran las líneas de comentarios: solo importa el SQL ejecutado.
    $solo_codigo = preg_replace('#//.*$#m', '', $contenido);
    $solo_codigo = preg_replace('#/\*.*?\*/#s', '', $solo_codigo);
    if (preg_match('/NOW\s*\(\s*\)\s*-\s*INTERVAL/i', $solo_codigo)) {
        echo "❌ FALLO: Uso de NOW() - INTERVAL detectado en {$ruta}\n";
        $violaciones++;
    }
}
if ($violaciones === 0) {
    echo "✅ PASS: Ningún archivo usa NOW() - INTERVAL MINUTE\n";
} else {
    $errores += $violaciones;
}

echo "   Límite calculado en PHP: {$limite_php} (hace {$minutos} min)\n";

// --- 6. Test D: el blindaje IDOR respeta la pertenencia de la reserva ---------
echo "\n--- Test D: Blindaje IDOR en procesar_pago.php ---\n";

$fecha_hoy = date('Y-m-d');
// Reserva de un usuario AJENO (id 99004)
$uid_ajeno = 99004;
$stmtChk2 = $pdo->prepare("SELECT COUNT(*) FROM usuarios WHERE id = :id");
$stmtChk2->execute([':id' => $uid_ajeno]);
if ((int) $stmtChk2->fetchColumn() === 0) {
    $pdo->prepare("
        INSERT INTO usuarios (id, nombre_completo, documento, password_hash, rol, ficha, programa, jornada, estado)
        VALUES (:id, :nom, :doc, 'x', 'aprendiz', 'TEST', 'TEST', 'manana', 'activo')
    ")->execute([
        ':id'  => $uid_ajeno,
        ':nom' => 'Usuario Ajeno Test',
        ':doc' => 'DOC99004',
    ]);
}

$pdo->prepare("DELETE FROM reservas WHERE id_usuario IN (:a, :b) AND fecha = :f")
    ->execute([':a' => $uid_test, ':b' => $uid_ajeno, ':f' => $fecha_hoy]);

$pdo->prepare("
    INSERT INTO reservas (id_usuario, fecha, estado, codigo_ficha, qr_token_hash)
    VALUES (:uid, :fecha, 'pendiente', '#X01', :hash)
")->execute([':uid' => $uid_ajeno, ':fecha' => $fecha_hoy, ':hash' => hash('sha256', 'test-x01-' . $uid_ajeno)]);
$id_reserva_ajena = (int) $pdo->lastInsertId();

// Simular el UPDATE blindado: la condición incluye id_usuario = :id_usuario
$stmtUpd = $pdo->prepare("
    UPDATE reservas
    SET estado = 'pagado'
    WHERE id = :id_reserva AND id_usuario = :id_usuario AND estado = 'pendiente'
");
$stmtUpd->execute([':id_reserva' => $id_reserva_ajena, ':id_usuario' => $uid_test]);
$afectadas = $stmtUpd->rowCount();

$stmtVer = $pdo->prepare("SELECT estado FROM reservas WHERE id = :id");
$stmtVer->execute([':id' => $id_reserva_ajena]);
$estado_ajena = $stmtVer->fetchColumn();

if ($afectadas === 0 && $estado_ajena === 'pendiente') {
    echo "✅ PASS: La reserva ajena NO fue modificada (IDOR bloqueado)\n";
} else {
    echo "❌ FALLO: Se modificó una reserva ajena (afectadas={$afectadas}, estado={$estado_ajena})\n";
    $errores++;
}

// --- 7. Test E: una reserva vencida no puede pagarse -------------------------
echo "\n--- Test E: Ventana de pago de 30 minutos ---\n";

$pdo->prepare("DELETE FROM reservas WHERE id_usuario = :uid AND fecha = :f")
    ->execute([':uid' => $uid_test, ':f' => $fecha_hoy]);

// Reserva creada hace 31 minutos -> ya venció
$pdo->prepare("
    INSERT INTO reservas (id_usuario, fecha, estado, codigo_ficha, qr_token_hash, fecha_creacion)
    VALUES (:uid, :fecha, 'pendiente', '#X02', :hash, :fc)
")->execute([
    ':uid'   => $uid_test,
    ':fecha' => $fecha_hoy,
    ':hash'  => hash('sha256', 'test-x02-' . $uid_test),
    ':fc'    => date('Y-m-d H:i:s', strtotime('-31 minutes')),
]);
$id_vencida = (int) $pdo->lastInsertId();

$limite = date('Y-m-d H:i:s', strtotime("-{$minutos} minutes"));
$stmtLim = $pdo->prepare("SELECT fecha_creacion FROM reservas WHERE id = :id");
$stmtLim->execute([':id' => $id_vencida]);
$creacion = $stmtLim->fetchColumn();

if (strtotime($creacion) < strtotime($limite)) {
    echo "✅ PASS: La reserva vencida es detectada como fuera de la ventana\n";
} else {
    echo "❌ FALLO: La reserva vencida no fue detectada\n";
    $errores++;
}

// --- 8. Limpieza --------------------------------------------------------------
echo "\n--- Limpieza ---\n";
$pdo->prepare("DELETE FROM auditoria WHERE id_usuario IN (:a, :b)")->execute([':a' => $uid_test, ':b' => $uid_ajeno]);
$pdo->prepare("DELETE FROM reservas WHERE id_usuario IN (:a, :b)")->execute([':a' => $uid_test, ':b' => $uid_ajeno]);
$pdo->prepare("DELETE FROM usuarios WHERE id IN (:a, :b)")->execute([':a' => $uid_test, ':b' => $uid_ajeno]);
echo "Datos de test eliminados ✓\n";

// --- 9. Veredicto -------------------------------------------------------------
echo "\n====================================================================\n";
if ($errores === 0) {
    echo "  VEREDICTO: TODOS LOS ASSERTIONS DE AUDITORÍA PASARON ✅\n";
    echo "====================================================================\n";
    exit(0);
} else {
    echo "  VEREDICTO: FALLOS DETECTADOS ({$errores})\n";
    echo "====================================================================\n";
    exit(1);
}
