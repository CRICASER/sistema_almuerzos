<?php
// ============================================================================
// CONFIGURACIÓN DE CONEXIÓN A BASE DE DATOS (PDO)
// Proyecto: Sistema de Almuerzos Subsidiados SENA
// ============================================================================

// 1. Cargar archivo de configuración local o fallback a variables de entorno
$configFile = __DIR__ . '/config.local.php';
$config = file_exists($configFile) ? require $configFile : [];

$host     = $config['db']['host']     ?? getenv('DB_HOST')     ?: '127.0.0.1';
$port     = $config['db']['port']     ?? getenv('DB_PORT')     ?: 3306;
$dbname   = $config['db']['dbname']   ?? getenv('DB_NAME')     ?: 'sena_almuerzos';
$username = $config['db']['username'] ?? getenv('DB_USER')     ?: 'root';
$password = $config['db']['password'] ?? getenv('DB_PASSWORD') ?: '';
$charset  = $config['db']['charset']  ?? getenv('DB_CHARSET')  ?: 'utf8mb4';

$timezone = $config['app']['timezone'] ?? 'America/Bogota';
date_default_timezone_set($timezone);

// Conmutación a la BD de pruebas: solo CLI o entorno local + loopback.
// En producción, ?test=true y X-Test-Env se ignoran por completo.
$entornoApp = (string) ($config['app']['entorno'] ?? 'produccion');
$ipCliente = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
$esLoopback = in_array($ipCliente, ['127.0.0.1', '::1'], true);
$permiteEntornoPruebas = PHP_SAPI === 'cli' || ($entornoApp === 'local' && $esLoopback);

$pideEntornoPruebas = (isset($_GET['test']) && $_GET['test'] === 'true')
    || (!empty($_SERVER['HTTP_X_TEST_ENV']) && $_SERVER['HTTP_X_TEST_ENV'] === 'true');

if ($pideEntornoPruebas && $permiteEntornoPruebas) {
    $dbname = 'sena_almuerzos_test';
}

$dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset={$charset}";

$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, $username, $password, $options);

    // Sincronizar zona horaria de la sesión MySQL con el offset exacto de PHP
    $ahora = new DateTime('now', new DateTimeZone($timezone));
    $offset = $ahora->format('P'); // Ej: -05:00
    $pdo->exec("SET time_zone = '{$offset}'");

} catch (PDOException $e) {
    // Registrar el error detallado en el log del servidor sin exponer secretos al usuario
    error_log("[DB CONNECTION ERROR] " . $e->getMessage());

    // Mensaje genérico institucional seguro
    if (!headers_sent()) {
        http_response_code(500);
    }
    die('
    <!DOCTYPE html>
    <html lang="es">
    <head>
        <meta charset="UTF-8">
        <title>Servicio No Disponible | SENA</title>
        <style>
            body { font-family: system-ui, -apple-system, sans-serif; background-color: #f8fafc; color: #0f172a; display: flex; align-items: center; justify-content: center; min-height: 100vh; margin: 0; }
            .error-card { background: #ffffff; border: 1px solid #cbd5e1; border-left: 4px solid #dc2626; border-radius: 8px; max-width: 500px; padding: 2rem; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05); }
            h2 { margin-top: 0; color: #7f1d1d; font-size: 1.25rem; }
            p { margin: 0; font-size: 0.95rem; line-height: 1.5; color: #475569; }
        </style>
    </head>
    <body>
        <div class="error-card">
            <h2>Servicio temporalmente no disponible</h2>
            <p>No se pudo establecer comunicación con el servidor. Si el problema persiste, contacte al administrador de Bienestar al Aprendiz.</p>
        </div>
    </body>
    </html>
    ');
}
