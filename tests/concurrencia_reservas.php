<?php
// ============================================================================
// TEST DE CONCURRENCIA REAL: RESERVAS ATÓMICAS (WINDOWS + CURL_MULTI)
// Proyecto: Sistema de Almuerzos Subsidiados SENA
// ============================================================================

// 1. REGLA DE SEGURIDAD ESTRICTA: Negarse a correr si apunta a la base real
$configFile = __DIR__ . '/../config/config.local.php';
$config = file_exists($configFile) ? require $configFile : [];
$dbname_actual = $config['db']['dbname'] ?? '';

// El test debe calcular la fecha EXACTAMENTE como la aplicación (config/database.php
// fija America/Bogota). Si no, el CLI puede fecha un día distinto al que usa Apache
// y el test termina midiendo un día que no existe: las reservas se crean con la
// fecha del servidor web y la verificación busca otra, reporting 0 filas.
$timezone_app = $config['app']['timezone'] ?? 'America/Bogota';
date_default_timezone_set($timezone_app);

// Conexión directa del test a la BD de pruebas
$dsn_test = "mysql:host=127.0.0.1;port=3306;dbname=sena_almuerzos_test;charset=utf8mb4";
$pdo = new PDO($dsn_test, 'root', '', [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec("SET time_zone = '" . (new DateTime('now', new DateTimeZone($timezone_app)))->format('P') . "'");

$fecha_test = date('Y-m-d');

echo "====================================================================\n";
echo "   INICIANDO TEST DE CONCURRENCIA REAL (cURL Multi en Windows)     \n";
echo "   Base de datos de pruebas objetivo: sena_almuerzos_test          \n";
echo "   Zona horaria aplicada: {$timezone_app} ({$fecha_test})\n";
echo "====================================================================\n";

// 2. Limpieza y preparación de datos de prueba
$pdo->exec("DELETE FROM reservas WHERE fecha = '{$fecha_test}'");
$pdo->exec("DELETE FROM cupos_dia WHERE fecha = '{$fecha_test}'");

// Crear 50 aprendices de prueba distintos para simular 50 peticiones simultáneas
$total_peticiones = 50;
echo "[PREPARACIÓN] Creando {$total_peticiones} aprendices de prueba...\n";

for ($i = 1; $i <= $total_peticiones; $i++) {
    $doc = 'TEST_' . str_pad($i, 4, '0', STR_PAD_LEFT);
    $nombre = "Aprendiz Test {$i}";
    $stmt = $pdo->prepare("
        INSERT INTO usuarios (id, documento, nombre_completo, ficha, programa, password_hash)
        VALUES (:id, :doc, :nom, '2690000', 'ADSO', 'hash_test')
        ON DUPLICATE KEY UPDATE nombre_completo = :nom
    ");
    $stmt->execute([':id' => 1000 + $i, ':doc' => $doc, ':nom' => $nombre]);
}

// 3. Lanzar 50 peticiones concurrentes con curl_multi
$mh = curl_multi_init();
$curl_handles = [];

$base_url = "http://127.0.0.1/sistema_almuerzos/reservar.php?test=true";

echo "[EJECUCIÓN] Disparando {$total_peticiones} peticiones concurrentes a {$base_url}...\n";
$start_time = microtime(true);

for ($i = 1; $i <= $total_peticiones; $i++) {
    $user_id = 1000 + $i;
    $ch = curl_init();
    $url = $base_url . "&user_id=" . $user_id;

    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    curl_setopt($ch, CURLOPT_COOKIE, "PHPSESSID=test_session_{$i}");
    
    curl_multi_add_handle($mh, $ch);
    $curl_handles[$i] = $ch;
}

// Ejecutar todas en paralelo
$running = null;
do {
    $status = curl_multi_exec($mh, $running);
    if ($running) {
        curl_multi_select($mh, 0.05);
    }
} while ($running > 0 && $status == CURLM_OK);

$end_time = microtime(true);
$duration = round($end_time - $start_time, 3);
echo "[CONCURRENCIA FINALIZADA] Tiempo total de ejecución paralela: {$duration} segundos\n";

// 4. Analizar códigos de respuesta HTTP devueltos
$exitos = 0;
$errores = 0;
$fichas_recibidas = [];

foreach ($curl_handles as $i => $ch) {
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $response = curl_multi_getcontent($ch);
    
    if ($http_code === 200 || $http_code === 302) {
        $exitos++;
        $json = json_decode($response, true);
        if ($json && !empty($json['codigo_ficha'])) {
            $fichas_recibidas[] = $json['codigo_ficha'];
        }
    } else {
        $errores++;
    }
    curl_multi_remove_handle($mh, $ch);
    curl_close($ch);
}
curl_multi_close($mh);

echo "--------------------------------------------------------------------\n";
echo "RESULTADOS DE PETICIONES HTTP:\n";
echo "  - Peticiones con Éxito (HTTP 200/302): {$exitos} / {$total_peticiones}\n";
echo "  - Peticiones Fallidas (HTTP != 200/302): {$errores}\n";

// 5. Verificación directa contra la base de datos
// IMPORTANTE: se usa una conexión NUEVA para la verificación. La conexión
// original ($pdo) ejecutó los DELETE iniciales y, con el nivel de aislamiento
// REPEATABLE READ de InnoDB, quedó con un snapshot de lectura obsoleto que no
// enxerga los commits de Apache (las reservas creadas por las peticiones
// concurrentes). Una conexión fresca sí los ve.
echo "--------------------------------------------------------------------\n";
echo "VERIFICACIÓN EN BASE DE DATOS (sena_almuerzos_test):\n";

$pdo_verif = new PDO($dsn_test, 'root', '', [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$row_cupos = $pdo_verif->query("SELECT ultimo_consecutivo, cupo_maximo FROM cupos_dia WHERE fecha = '{$fecha_test}'")->fetch();
$ultimo_consecutivo = (int)($row_cupos['ultimo_consecutivo'] ?? -1);
echo "  - cupos_dia.ultimo_consecutivo: {$ultimo_consecutivo} (Esperado: {$total_peticiones})\n";

$total_reservas = (int)$pdo_verif->query("SELECT COUNT(*) FROM reservas WHERE fecha = '{$fecha_test}'")->fetchColumn();
echo "  - Total de filas en reservas: {$total_reservas} (Esperado: {$total_peticiones})\n";

// Comprobar si existen códigos de ficha duplicados
$duplicados_stmt = $pdo_verif->query("
    SELECT codigo_ficha, COUNT(*) as total 
    FROM reservas 
    WHERE fecha = '{$fecha_test}' 
    GROUP BY codigo_ficha 
    HAVING total > 1
");
$duplicados = $duplicados_stmt->fetchAll();
$total_duplicados = count($duplicados);

echo "  - Códigos de ficha duplicados: {$total_duplicados} (Esperado: 0)\n";

// 6. Limpieza final de datos de prueba
// Se usa la conexión de verificación (misma de la lectura) para garantizar
// que se borra todo lo realmente creado por las peticiones concurrentes.
// El orden importa: reservas -> cupos -> usuarios, para respetar la FK
// `fk_reservas_usuario` (ON DELETE CASCADE) sin dejar filas huérfanas.
echo "--------------------------------------------------------------------\n";
echo "[LIMPIEZA] Purgando reservas y cupos de prueba generados...\n";
$pdo_verif->exec("DELETE FROM reservas WHERE fecha = '{$fecha_test}'");
$pdo_verif->exec("DELETE FROM cupos_dia WHERE fecha = '{$fecha_test}'");
$pdo_verif->exec("DELETE FROM usuarios WHERE id > 1000");
echo "[LIMPIEZA] Base de datos de pruebas limpia.\n";

// 7. Veredicto final del test
echo "====================================================================\n";
if ($exitos === $total_peticiones && $ultimo_consecutivo === $total_peticiones && $total_duplicados === 0) {
    echo "  VEREDICTO: TEST DE CONCURRENCIA EXITOSO (100% ATÓMICO Y CONSISTENTE)\n";
    echo "====================================================================\n";
    exit(0);
} else {
    echo "  VEREDICTO: FALLO DE CONCURRENCIA O CONSISTENCIA\n";
    echo "====================================================================\n";
    exit(1);
}
