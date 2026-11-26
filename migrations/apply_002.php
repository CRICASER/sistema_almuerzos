<?php
// Aplica migrations/002_indice_expiracion.sql a la BD indicada como argumento.
// Uso:
//   php apply_002.php sena_almuerzos_test
//   php apply_002.php sena_almuerzos

$bd = $argv[1] ?? null;
if (!$bd || !in_array($bd, ['sena_almuerzos_test', 'sena_almuerzos'])) {
    fwrite(STDERR, "Uso: php apply_002.php [sena_almuerzos_test|sena_almuerzos]\n");
    exit(1);
}

$configFile = __DIR__ . '/../config/config.local.php';
$cfg        = file_exists($configFile) ? require $configFile : [];
$host       = $cfg['db']['host']     ?? '127.0.0.1';
$port       = $cfg['db']['port']     ?? 3306;
$username   = $cfg['db']['username'] ?? 'root';
$password   = $cfg['db']['password'] ?? '';

$pdo = new PDO(
    "mysql:host={$host};port={$port};dbname={$bd};charset=utf8mb4",
    $username, $password,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => true]
);

echo "Conectado a: {$bd}\n";

// Verificar si el índice ya existe
$stmtChk = $pdo->prepare("
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE table_schema = :bd AND table_name = 'reservas' AND index_name = 'idx_estado_fecha_creacion'
");
$stmtChk->execute([':bd' => $bd]);
$existe = (int) $stmtChk->fetchColumn();

if ($existe > 0) {
    echo "Índice 'idx_estado_fecha_creacion' ya existe en '{$bd}'. Nada que hacer.\n";
} else {
    $pdo->exec("ALTER TABLE reservas ADD INDEX idx_estado_fecha_creacion (estado, fecha_creacion)");
    echo "Índice 'idx_estado_fecha_creacion' creado exitosamente en '{$bd}'.\n";
}

echo "Migración 002 completada ✓\n";
