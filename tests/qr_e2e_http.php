<?php
// ============================================================================
// TEST END-TO-END POR HTTP REAL: FLUJO COMPLETO DEL QR FIRMADO
// Proyecto: Sistema de Almuerzos Subsidiados SENA
// ============================================================================
// Recorre el flujo real contra Apache: login del administrador, panel de
// escaneo, login del aprendiz, reserva, ficha con QR embebido, validacion del
// token firmado, canje atomico, auditoria y rechazo de peticiones sin CSRF.
//
// IMPORTANTE: el token firmado solo vive en la sesion del servidor. Para
// obtenerlo sin alterar codigo de produccion se reutiliza el modo JSON ya
// existente en reservar.php (?test=true), que ejecuta EXACTAMENTE la misma
// ruta de codigo (misma generacion de token, misma firma y mismo INSERT).
// Despues se comprueba que hash('sha256', token) == qr_token_hash guardado en
// la base de datos, lo que demuestra que el token entregado es el mismo que
// llego al aprendiz y que la persistencia es solo el hash.
// ============================================================================

// 1. Configuracion: zona horaria de la aplicacion y base de pruebas
$configFile = __DIR__ . '/../config/config.local.php';
$config = file_exists($configFile) ? require $configFile : [];

$timezone_app = $config['app']['timezone'] ?? 'America/Bogota';
date_default_timezone_set($timezone_app);

$base_url = $config['app']['base_url'] ?? 'http://127.0.0.1/sistema_almuerzos';

$dsn_test = "mysql:host=127.0.0.1;port=3306;dbname=sena_almuerzos_test;charset=utf8mb4";
$pdo = new PDO($dsn_test, 'root', '', [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$fecha_test = date('Y-m-d');

echo "====================================================================\n";
echo "      TEST END-TO-END HTTP: FLUJO COMPLETO DEL QR FIRMADO        \n";
echo "====================================================================\n";
echo "  Base de pruebas objetivo : sena_almuerzos_test\n";
echo "  Zona horaria aplicada    : {$timezone_app} ({$fecha_test})\n";
echo "  Servidor bajo prueba     : {$base_url}\n";
echo "====================================================================\n\n";

// ---------------------------------------------------------------------------
// 2. Utilidades
// ---------------------------------------------------------------------------
$assertions = 0;
$fallos     = 0;

function check($descripcion, $condicion, $extra = '')
{
    global $assertions, $fallos;
    $assertions++;
    if ($condicion) {
        echo "PASS  [{$assertions}] {$descripcion}\n";
    } else {
        $fallos++;
        echo "FALLO [{$assertions}] {$descripcion}" . ($extra !== '' ? " ({$extra})" : '') . "\n";
    }
}

function seccion($titulo)
{
    echo "\n--- {$titulo} ---\n";
}

function http_req($method, $url, $post = null, $jar = null, array $headers = [])
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEJAR      => $jar,
        CURLOPT_COOKIEFILE     => $jar,
        CURLOPT_TIMEOUT        => 30,
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($post) ? http_build_query($post) : '');
    }
    if ($headers) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    }
    $body  = curl_exec($ch);
    $code  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $redir = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
    $error = curl_error($ch);
    curl_close($ch);
    return ['code' => $code, 'body' => (string) $body, 'redir' => $redir, 'error' => $error];
}

function csrf_of($html)
{
    if (preg_match('/name=["\']csrf_token["\'][^>]*value=["\']([^"\']+)["\']/i', $html, $m)) {
        return $m[1];
    }
    return '';
}

// ---------------------------------------------------------------------------
// 3. Datos de prueba
// ---------------------------------------------------------------------------
$doc_admin = '900000001';
$doc_alum  = '900000002';
$doc_alum2 = '900000003';
$clave     = 'E2eClave#2026';
$docs      = [$doc_admin, $doc_alum, $doc_alum2];

$limpiar = function () use ($pdo, $docs) {
    $ph = implode(',', array_fill(0, count($docs), '?'));
    $pdo->prepare("DELETE FROM auditoria WHERE id_usuario IN (SELECT id FROM usuarios WHERE documento IN ({$ph}))")->execute($docs);
    $pdo->prepare("DELETE FROM reservas WHERE id_usuario IN (SELECT id FROM usuarios WHERE documento IN ({$ph}))")->execute($docs);
    $pdo->prepare("DELETE FROM usuarios WHERE documento IN ({$ph})")->execute($docs);
};
$limpiar();

$hash = password_hash($clave, PASSWORD_DEFAULT);
$pdo->prepare("INSERT INTO usuarios (documento, nombre_completo, password_hash, rol, estado) VALUES (?,?,?,?,?)")
    ->execute([$doc_admin, 'Admin E2E', $hash, 'administrador', 'activo']);
$pdo->prepare("INSERT INTO usuarios (documento, nombre_completo, password_hash, rol, estado) VALUES (?,?,?,?,?)")
    ->execute([$doc_alum, 'Aprendiz E2E', $hash, 'aprendiz', 'activo']);
$pdo->prepare("INSERT INTO usuarios (documento, nombre_completo, password_hash, rol, estado) VALUES (?,?,?,?,?)")
    ->execute([$doc_alum2, 'Aprendiz E2E 2', $hash, 'aprendiz', 'activo']);

$id_alum2 = (int) $pdo->query("SELECT id FROM usuarios WHERE documento = '{$doc_alum2}'")->fetchColumn();

// La cabecera X-TEST-ENV enruta a Apache hacia sena_almuerzos_test.
$hdr = ['X-TEST-ENV: true'];

$jar_admin = tempnam(sys_get_temp_dir(), 'e2e_admin_');
$jar_alum  = tempnam(sys_get_temp_dir(), 'e2e_alum_');

// ---------------------------------------------------------------------------
// 4. El servidor web debe estar disponible
// ---------------------------------------------------------------------------
$r = http_req('GET', "{$base_url}/login.php", null, $jar_admin, $hdr);
if ($r['code'] !== 200) {
    echo "FALLO: el servidor web no respondio en {$base_url} (HTTP {$r['code']}).\n";
    echo "        Inicia Apache en XAMPP y vuelve a ejecutar el test.\n";
    exit(1);
}

// ---------------------------------------------------------------------------
// 5. Login del administrador
// ---------------------------------------------------------------------------
seccion('A. Login del administrador');
$r = http_req('GET', "{$base_url}/login.php", null, $jar_admin, $hdr);
$csrf = csrf_of($r['body']);
check('El formulario de login entrega token CSRF', $csrf !== '');

$r = http_req('POST', "{$base_url}/login.php", [
    'documento'  => $doc_admin,
    'password'   => $clave,
    'csrf_token' => $csrf,
], $jar_admin, $hdr);
check('El login del administrador responde 302', $r['code'] === 302, "HTTP {$r['code']}");

// ---------------------------------------------------------------------------
// 6. Panel administrativo
// ---------------------------------------------------------------------------
seccion('B. Panel administrativo');
$r = http_req('GET', "{$base_url}/admin_panel.php", null, $jar_admin, $hdr);
check('El panel administrativo carga con sesion valida', $r['code'] === 200 && strpos($r['body'], 'Validaci') !== false, "HTTP {$r['code']}");
check('El panel incluye el campo principal qr_valor', strpos($r['body'], 'qr_valor') !== false);
check('El panel incluye el campo de contingencia codigo_contingencia', strpos($r['body'], 'codigo_contingencia') !== false);
check('El panel muestra la seccion de ultimos movimientos', strpos($r['body'], 'ltimos Movimientos') !== false);
$csrf_admin = csrf_of($r['body']);
check('El panel entrega token CSRF para el POST', $csrf_admin !== '');

// ---------------------------------------------------------------------------
// 7. QR manipulado
// ---------------------------------------------------------------------------
seccion('C. QR manipulado');
$r = http_req('POST', "{$base_url}/admin_panel.php", [
    'accion'     => 'validar_qr',
    'qr_valor'   => str_repeat('a', 64) . '.' . str_repeat('b', 64),
    'csrf_token' => $csrf_admin,
], $jar_admin, $hdr);
check('Un token manipulado muestra "QR Falso o Manipulado"', strpos($r['body'], 'QR Falso o Manipulado') !== false);

// ---------------------------------------------------------------------------
// 8. Flujo real del aprendiz
// ---------------------------------------------------------------------------
seccion('D. Flujo real del aprendiz (HTML)');
$r = http_req('GET', "{$base_url}/login.php", null, $jar_alum, $hdr);
$r = http_req('POST', "{$base_url}/login.php", [
    'documento'  => $doc_alum,
    'password'   => $clave,
    'csrf_token' => csrf_of($r['body']),
], $jar_alum, $hdr);
check('El login del aprendiz responde 302', $r['code'] === 302, "HTTP {$r['code']}");

$r = http_req('GET', "{$base_url}/index.php", null, $jar_alum, $hdr);
check('La portada del aprendiz carga', $r['code'] === 200, "HTTP {$r['code']}");
check('Se ofrece el boton de reserva', strpos($r['body'], 'Reservar Ficha') !== false);

$r = http_req('POST', "{$base_url}/reservar.php", ['csrf_token' => csrf_of($r['body'])], $jar_alum, $hdr);
check('La reserva por flujo real responde 302', $r['code'] === 302, "HTTP {$r['code']}");

$r = http_req('GET', "{$base_url}/index.php", null, $jar_alum, $hdr);
check('La ficha muestra un codigo visual numerico', preg_match('/#\d{3}/', $r['body']) === 1);
check('El QR se embebe como PNG Base64', strpos($r['body'], 'data:image/png;base64,') !== false);
check('No se usa ninguna API externa de QR', strpos($r['body'], 'qrserver.com') === false);

// ---------------------------------------------------------------------------
// 9. Token firmado y persistencia solo-hash
// ---------------------------------------------------------------------------
seccion('E. Token firmado y persistencia');
$r = http_req('POST', "{$base_url}/reservar.php?test=true&user_id={$id_alum2}", null, $jar_alum, $hdr);
$json = json_decode($r['body'], true);
$qr_valor = $json['qr_valor'] ?? '';
check('La API de test devuelve el token firmado', $qr_valor !== '', substr(strip_tags($r['body']), 0, 120));
check('El token tiene el formato token.firma (64.64 hex)', preg_match('/^[a-f0-9]{64}\.[a-f0-9]{64}$/', $qr_valor) === 1);

if ($qr_valor === '') {
    echo "\nNo se puede continuar sin token firmado.\n";
    $limpiar();
    exit(1);
}

$token = explode('.', $qr_valor)[0];
$stmt = $pdo->prepare("SELECT id, codigo_ficha, estado, qr_token_hash FROM reservas WHERE id = ?");
$stmt->execute([(int) $json['id_reserva']]);
$reserva = $stmt->fetch();
$id_reserva = (int) $reserva['id'];

check('La BD no contiene el token en claro', strpos($reserva['qr_token_hash'], $token) === false);
check('hash(sha256, token) coincide con qr_token_hash', hash('sha256', $token) === $reserva['qr_token_hash']);
check('qr_token_hash mide 64 caracteres', strlen($reserva['qr_token_hash']) === 64);

// ---------------------------------------------------------------------------
// 10. Validacion del token firmado
// ---------------------------------------------------------------------------
seccion('F. Validacion del token firmado');
$r = http_req('POST', "{$base_url}/admin_panel.php", [
    'accion'     => 'validar_qr',
    'qr_valor'   => $qr_valor,
    'csrf_token' => $csrf_admin,
], $jar_admin, $hdr);
check('Una ficha sin pagar indica "El aprendiz no ha pagado"', strpos($r['body'], 'El aprendiz no ha pagado') !== false);

$pdo->prepare("UPDATE reservas SET estado = 'pagado' WHERE id = ?")->execute([$id_reserva]);

$r = http_req('POST', "{$base_url}/admin_panel.php", [
    'accion'     => 'validar_qr',
    'qr_valor'   => $qr_valor,
    'csrf_token' => $csrf_admin,
], $jar_admin, $hdr);
check('Una ficha pagada muestra la tarjeta verde', stripos($r['body'], 'ticket--ok') !== false || stripos($r['body'], 'alert-box-success') !== false);

// ---------------------------------------------------------------------------
// 11. Canje atomico
// ---------------------------------------------------------------------------
seccion('G. Canje atomico');
$r = http_req('POST', "{$base_url}/admin_panel.php", [
    'accion'     => 'canjear_qr',
    'qr_valor'   => $qr_valor,
    'csrf_token' => $csrf_admin,
], $jar_admin, $hdr);
check('El canje responde 302 (PRG)', $r['code'] === 302, "HTTP {$r['code']}");

$estado = $pdo->query("SELECT estado FROM reservas WHERE id = {$id_reserva}")->fetchColumn();
check('La reserva queda en estado "entregado"', $estado === 'entregado', "estado: {$estado}");

$aud = $pdo->query("SELECT detalle FROM auditoria WHERE accion = 'QR_CANJEADO' ORDER BY id DESC LIMIT 1")->fetch();
check('Se registra la auditoria QR_CANJEADO', (bool) $aud);
check('La auditoria identifica la ficha entregada', $aud && strpos($aud['detalle'], $reserva['codigo_ficha']) !== false, $aud ? $aud['detalle'] : '');
check('La auditoria incluye el documento del aprendiz', $aud && strpos($aud['detalle'], 'Doc:') !== false);

$r = http_req('POST', "{$base_url}/admin_panel.php", [
    'accion'     => 'canjear_qr',
    'qr_valor'   => $qr_valor,
    'csrf_token' => $csrf_admin,
], $jar_admin, $hdr);
check('Un segundo canje alerta "ya fue canjeado"', strpos($r['body'], 'ya fue canjeado') !== false);

// ---------------------------------------------------------------------------
// 12. Codigo de contingencia
// ---------------------------------------------------------------------------
seccion('H. Codigo de contingencia');
$r = http_req('POST', "{$base_url}/admin_panel.php", [
    'accion'              => 'validar_codigo',
    'codigo_contingencia' => '#999999',
    'csrf_token'          => $csrf_admin,
], $jar_admin, $hdr);
check('Un codigo inexistente indica "QR Inválido o Expirado"', strpos($r['body'], 'QR Inv') !== false);

// ---------------------------------------------------------------------------
// 13. CSRF obligatorio
// ---------------------------------------------------------------------------
seccion('I. CSRF obligatorio');
$r = http_req('POST', "{$base_url}/admin_panel.php", [
    'accion'   => 'validar_qr',
    'qr_valor' => str_repeat('a', 64) . '.' . str_repeat('b', 64),
], $jar_admin, $hdr);
check('Un POST sin CSRF es rechazado', $r['code'] !== 200, "HTTP {$r['code']}");

// ---------------------------------------------------------------------------
// 14. Limpieza
// ---------------------------------------------------------------------------
seccion('Limpieza');
$limpiar();
@unlink($jar_admin);
@unlink($jar_alum);
echo "Datos de prueba eliminados de sena_almuerzos_test\n";

echo "\n====================================================================\n";
if ($fallos === 0) {
    echo "  VEREDICTO: TODOS LOS ASSERTIONS DEL E2E HTTP PASARON ({$assertions})\n";
    echo "====================================================================\n";
    exit(0);
} else {
    echo "  VEREDICTO: {$fallos} FALLOS de {$assertions} assertions\n";
    echo "====================================================================\n";
    exit(1);
}
