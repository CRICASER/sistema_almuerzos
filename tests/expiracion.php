<?php
// ============================================================================
// TEST CLI: Expiración perezosa de reservas
// Proyecto: Sistema de Almuerzos Subsidiados SENA
//
// Uso:  php tests/expiracion.php
// SOLO se ejecuta contra sena_almuerzos_test. Aborta si detecta la BD real.
// ============================================================================

define('ROOT', dirname(__DIR__));
require_once ROOT . '/config/reservas.php';

// --- 1. Conexión directa a sena_almuerzos_test (nunca la real) ---------------
$configFile = ROOT . '/config/config.local.php';
$cfg        = file_exists($configFile) ? require $configFile : [];

$host     = $cfg['db']['host']     ?? '127.0.0.1';
$port     = $cfg['db']['port']     ?? 3306;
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

// --- 2. Preparar IDs de test sin colisión con datos reales -------------------
// Usamos IDs de usuario 99001 y 99002; si no existen en 'usuarios', los creamos temporalmente.
$fecha_hoy = date('Y-m-d');
$ids_test  = [99001, 99002];
$ids_creados_usuarios = [];

foreach ($ids_test as $uid) {
    $existe = (int) $pdo->prepare("SELECT COUNT(*) FROM usuarios WHERE id = :id")
                        ->execute([':id' => $uid]) && true;
    // Re-check correctamente
    $stmtChk = $pdo->prepare("SELECT COUNT(*) FROM usuarios WHERE id = :id");
    $stmtChk->execute([':id' => $uid]);
    if ((int)$stmtChk->fetchColumn() === 0) {
        $pdo->prepare("
            INSERT INTO usuarios (id, nombre_completo, documento, password_hash, rol, ficha, programa, jornada, estado)
            VALUES (:id, :nom, :doc, 'x', 'aprendiz', 'TEST', 'TEST', 'manana', 'activo')
        ")->execute([
            ':id'  => $uid,
            ':nom' => "Usuario Test {$uid}",
            ':doc' => "DOC{$uid}",
        ]);
        $ids_creados_usuarios[] = $uid;
    }
}

// Limpiar posibles reservas anteriores del test para hoy
$pdo->prepare("DELETE FROM reservas WHERE id_usuario IN (99001, 99002) AND fecha = :fecha")
    ->execute([':fecha' => $fecha_hoy]);

// --- 3. Insertar dos reservas de prueba --------------------------------------
// Reserva A: creada hace 31 minutos → DEBE ser liberada
$limite_vencida = date('Y-m-d H:i:s', strtotime('-31 minutes'));
// Reserva B: creada hace 10 minutos → debe permanecer 'pendiente'
$limite_vigente = date('Y-m-d H:i:s', strtotime('-10 minutes'));

$pdo->prepare("
    INSERT INTO reservas (id_usuario, fecha, estado, codigo_ficha, qr_token_hash, fecha_creacion)
    VALUES (:uid, :fecha, 'pendiente', '#T01', :hash, :fc)
")->execute([':uid' => 99001, ':fecha' => $fecha_hoy, ':hash' => hash('sha256', 'test-t01-99001'), ':fc' => $limite_vencida]);
$id_A = (int) $pdo->lastInsertId();

$pdo->prepare("
    INSERT INTO reservas (id_usuario, fecha, estado, codigo_ficha, qr_token_hash, fecha_creacion)
    VALUES (:uid, :fecha, 'pendiente', '#T02', :hash, :fc)
")->execute([':uid' => 99002, ':fecha' => $fecha_hoy, ':hash' => hash('sha256', 'test-t02-99002'), ':fc' => $limite_vigente]);
$id_B = (int) $pdo->lastInsertId();

echo "Reserva A (vencida, id={$id_A}, fc={$limite_vencida}) insertada.\n";
echo "Reserva B (vigente, id={$id_B}, fc={$limite_vigente}) insertada.\n";

// --- 4. Llamar a liberar_reservas_vencidas() ---------------------------------
$liberadas = liberar_reservas_vencidas($pdo);

// --- 5. Verificar resultados --------------------------------------------------
$stmtA = $pdo->prepare("SELECT estado FROM reservas WHERE id = :id");
$stmtA->execute([':id' => $id_A]);
$estadoA = $stmtA->fetchColumn();

$stmtB = $pdo->prepare("SELECT estado FROM reservas WHERE id = :id");
$stmtB->execute([':id' => $id_B]);
$estadoB = $stmtB->fetchColumn();

$errores = 0;

echo "\n--- Resultados ---\n";
echo "liberar_reservas_vencidas() devolvió: {$liberadas} (Esperado: 1)\n";
echo "Estado reserva A (vencida): {$estadoA} (Esperado: liberado)\n";
echo "Estado reserva B (vigente): {$estadoB} (Esperado: pendiente)\n\n";

if ($liberadas !== 1) {
    echo "❌ FALLO: rowCount esperado 1, recibido {$liberadas}\n";
    $errores++;
}
if ($estadoA !== 'liberado') {
    echo "❌ FALLO: Reserva A debía quedar 'liberado', está '{$estadoA}'\n";
    $errores++;
}
if ($estadoB !== 'pendiente') {
    echo "❌ FALLO: Reserva B debía quedar 'pendiente', está '{$estadoB}'\n";
    $errores++;
}

if ($errores === 0) {
    echo "✅ TODOS LOS ASSERTIONS PASARON\n";
} else {
    echo "Total fallos: {$errores}\n";
}

// --- 6. Limpieza --------------------------------------------------------------
$pdo->prepare("DELETE FROM reservas WHERE id IN (:a, :b)")
    ->execute([':a' => $id_A, ':b' => $id_B]);

foreach ($ids_creados_usuarios as $uid) {
    $pdo->prepare("DELETE FROM usuarios WHERE id = :id")->execute([':id' => $uid]);
}

echo "Datos de test eliminados ✓\n";

exit($errores > 0 ? 1 : 0);
