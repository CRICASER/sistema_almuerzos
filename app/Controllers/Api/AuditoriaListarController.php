<?php
declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

/**
 * api/v1/auditoria_listar.php
 *
 * Listado paginado de la auditoría por categoría. Solo lectura (GET) y
 * exclusivo para administradores. Devuelve JSON puro.
 */

while (ob_get_level()) {
    ob_end_clean();
}

require_once BASE_PATH . '/config/seguridad.php';
iniciar_sesion_segura();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['success' => false, 'error' => 'Método no permitido'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Solo el rol administrador puede consultar la auditoría completa.
if (($_SESSION['rol'] ?? '') !== 'administrador') {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Acceso denegado'], JSON_UNESCAPED_UNICODE);
    die();
}

require_once BASE_PATH . '/config/database.php';

$categorias_validas = ['sesiones', 'recargas', 'canjes'];
$cat_crudo = is_string($_GET['cat_aud'] ?? null) ? $_GET['cat_aud'] : '';
$cat_aud = in_array($cat_crudo, $categorias_validas, true) ? $cat_crudo : 'sesiones';

$pagina = filter_input(INPUT_GET, 'pagina', FILTER_VALIDATE_INT, [
    'options' => ['default' => 1, 'min_range' => 1],
]);
$pagina = ($pagina === null || $pagina === false) ? 1 : (int) $pagina;
$por_pagina = 10;

// Búsqueda literal y acotada (los comodines de LIKE se escapan con '!').
$buscar_crudo = is_string($_GET['buscar'] ?? null) ? $_GET['buscar'] : '';
$buscar_texto = mb_check_encoding($buscar_crudo, 'UTF-8') ? trim($buscar_crudo) : '';
$buscar_texto = mb_substr($buscar_texto, 0, 80, 'UTF-8');
$buscar_texto = (string) preg_replace('/[\x00-\x1F\x7F]/', '', $buscar_texto);
$hay_filtro = $buscar_texto !== '';
$patron_busqueda = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $buscar_texto) . '%';

/**
 * Condición SQL estática para cada categoría (lista blanca, sin entrada
 * del usuario). Cubre los códigos históricos y los prefijos documentados.
 */
function aud_condicion_categoria(string $categoria): string
{
    return match ($categoria) {
        'recargas' => "(a.accion LIKE 'RECARGA%')",
        'canjes' => "(a.accion LIKE 'RESERVA%' OR a.accion LIKE 'CANJE%' OR a.accion LIKE 'QR%' OR a.accion LIKE 'PAGO%' OR a.accion LIKE 'LIBERAD%' OR a.accion LIKE 'CONFIRMAR_PAGO%')",
        default => "(a.accion LIKE 'LOGIN%' OR a.accion LIKE 'INICIO_SESION%' OR a.accion LIKE 'SESION%' OR a.accion LIKE 'CIERRE_SESION%' OR a.accion LIKE 'LOGOUT%' OR a.accion LIKE 'PASSWORD%' OR a.accion LIKE 'RATE_LIMIT%' OR a.accion LIKE 'BLOQUEO%' OR a.accion LIKE 'REGISTRO%')",
    };
}

/** Etiqueta legible y clase del badge para un código de acción. */
function aud_etiqueta_movimiento(string $accion): array
{
    return match ($accion) {
        'QR_CANJEADO', 'ENTREGA' => ['texto' => 'FICHA CANJEADA', 'clase' => 'badge-success'],
        'RESERVA' => ['texto' => 'RESERVA PENDIENTE', 'clase' => 'badge-warning'],
        'PAGO' => ['texto' => 'PAGO APROBADO', 'clase' => 'badge-info'],
        'PAGO_CON_SALDO' => ['texto' => 'PAGO CON SALDO', 'clase' => 'badge-info'],
        'RECARGA_APROBADA' => ['texto' => 'RECARGA APROBADA', 'clase' => 'badge-success'],
        'RECARGA_RECHAZADA' => ['texto' => 'RECARGA RECHAZADA', 'clase' => 'badge-danger'],
        'PAGO_EXPIRADO' => ['texto' => 'FICHA LIBERADA', 'clase' => 'badge-danger'],
        'REGISTRO' => ['texto' => 'CUENTA CREADA', 'clase' => 'badge-neutral'],
        'INICIO_SESION' => ['texto' => 'SESIÓN INICIADA', 'clase' => 'badge-neutral'],
        'CIERRE_SESION' => ['texto' => 'SESIÓN CERRADA', 'clase' => 'badge-neutral'],
        default => ['texto' => $accion, 'clase' => 'badge-neutral'],
    };
}

$filtro_busqueda = $hay_filtro ? " AND (a.accion LIKE :buscar1 ESCAPE '!' OR a.detalle LIKE :buscar2 ESCAPE '!' OR u.nombre_completo LIKE :buscar3 ESCAPE '!')" : '';

$condiciones = [
    'sesiones' => aud_condicion_categoria('sesiones'),
    'recargas' => aud_condicion_categoria('recargas'),
    'canjes' => aud_condicion_categoria('canjes'),
];

try {
    $stmt_conteos = $pdo->prepare("
        SELECT
            SUM(CASE WHEN {$condiciones['sesiones']} THEN 1 ELSE 0 END) AS sesiones,
            SUM(CASE WHEN {$condiciones['recargas']} THEN 1 ELSE 0 END) AS recargas,
            SUM(CASE WHEN {$condiciones['canjes']} THEN 1 ELSE 0 END) AS canjes
        FROM auditoria a
        LEFT JOIN usuarios u ON u.id = a.id_usuario
        WHERE 1 = 1
        {$filtro_busqueda}
    ");
    if ($hay_filtro) {
        $stmt_conteos->bindValue(':buscar1', $patron_busqueda, PDO::PARAM_STR);
        $stmt_conteos->bindValue(':buscar2', $patron_busqueda, PDO::PARAM_STR);
        $stmt_conteos->bindValue(':buscar3', $patron_busqueda, PDO::PARAM_STR);
    }
    $stmt_conteos->execute();
    $fila_conteos = $stmt_conteos->fetch() ?: [];

    $conteos = [
        'sesiones' => (int) ($fila_conteos['sesiones'] ?? 0),
        'recargas' => (int) ($fila_conteos['recargas'] ?? 0),
        'canjes' => (int) ($fila_conteos['canjes'] ?? 0),
    ];
    $total_registros = (int) ($conteos[$cat_aud] ?? 0);
    $total_paginas = max(1, (int) ceil($total_registros / $por_pagina));
    $pagina = min($pagina, $total_paginas);
    $offset = ($pagina - 1) * $por_pagina;

    $condicion_categoria = $condiciones[$cat_aud] ?? $condiciones['sesiones'];
    $stmt = $pdo->prepare("
        SELECT a.accion, a.detalle, a.ip, a.fecha, u.nombre_completo
        FROM auditoria a
        LEFT JOIN usuarios u ON u.id = a.id_usuario
        WHERE 1 = 1
        AND {$condicion_categoria}
        {$filtro_busqueda}
        ORDER BY a.id DESC
        LIMIT :limit OFFSET :offset
    ");
    if ($hay_filtro) {
        $stmt->bindValue(':buscar1', $patron_busqueda, PDO::PARAM_STR);
        $stmt->bindValue(':buscar2', $patron_busqueda, PDO::PARAM_STR);
        $stmt->bindValue(':buscar3', $patron_busqueda, PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $por_pagina, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $filas = [];
    foreach ($stmt->fetchAll() as $fila) {
        $accion = (string) ($fila['accion'] ?? '');
        $etiqueta = aud_etiqueta_movimiento($accion);
        $fecha_cruda = (string) ($fila['fecha'] ?? '');
        $timestamp = $fecha_cruda !== '' ? strtotime($fecha_cruda) : false;
        $filas[] = [
            'accion' => $accion,
            'detalle' => (string) ($fila['detalle'] ?? ''),
            'ip' => (string) ($fila['ip'] ?? ''),
            'fecha' => $timestamp !== false ? date('d/m/Y H:i', $timestamp) : $fecha_cruda,
            'nombre_completo' => (string) ($fila['nombre_completo'] ?? 'Sistema'),
            'etiqueta' => $etiqueta['texto'],
            'clase' => $etiqueta['clase'],
        ];
    }

    echo json_encode([
        'success' => true,
        'filas' => $filas,
        'pagina' => $pagina,
        'total_paginas' => $total_paginas,
        'total_registros' => $total_registros,
        'conteos' => $conteos,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (PDOException $e) {
    error_log('[AUDITORIA LISTAR ERROR] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'No se pudo consultar la auditoría'], JSON_UNESCAPED_UNICODE);
}
