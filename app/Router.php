<?php
declare(strict_types=1);

/**
 * app/Router.php — Front Controller: rutas retrocompatibles y pipeline de middlewares.
 *
 * Se carga únicamente desde public/index.php. Mantiene las URLs históricas
 * (/login.php, /index.php, /admin_panel.php, /api/v1/*.php, ...), normaliza la
 * ruta, aplica cabeceras de seguridad y despacha a app/Controllers/.
 *
 * Pipeline obligatorio por ruta (precedencia estricta):
 *   1. AuthMiddleware  (auth)
 *   2. RoleMiddleware  (role:...)
 *   3. CsrfMiddleware  (csrf)
 * El orden se normaliza aunque la ruta los declare en otro orden.
 */

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

require_once BASE_PATH . '/config/seguridad.php';
require_once BASE_PATH . '/app/Support/helpers.php';
require_once BASE_PATH . '/app/Support/ExceptionHandler.php';
require_once BASE_PATH . '/app/Middleware/AuthMiddleware.php';
require_once BASE_PATH . '/app/Middleware/RoleMiddleware.php';
require_once BASE_PATH . '/app/Middleware/CsrfMiddleware.php';

iniciar_sesion_segura();
ExceptionHandler::register();

// Cabeceras de seguridad también cuando no hay Apache (servidor embebido).
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(self), microphone=(), geolocation=()');
    header(
        "Content-Security-Policy: default-src 'self'; base-uri 'self'; object-src 'none'; "
        . "frame-ancestors 'self'; form-action 'self'; img-src 'self' data: https://images.unsplash.com; "
        . "style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; "
        . "connect-src 'self'; manifest-src 'self'; worker-src 'self'"
    );
}

/** Responde un 404 limpio sin exponer rutas internas ni trazas. */
function responder_404(): never
{
    if (!headers_sent()) {
        http_response_code(404);
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
    }
    echo '<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Página no encontrada | SENA</title>
</head>
<body>
    <main>
        <h1>404</h1>
        <p>La página que buscas no existe o cambió de ubicación.</p>
        <p><a href="/">Volver al inicio</a></p>
    </main>
</body>
</html>';
    exit;
}

/**
 * Normaliza la lista de middlewares de una ruta a la precedencia obligatoria:
 * auth -> role -> csrf. También elimina duplicados exactos y valida los tipos.
 *
 * @param string[] $middlewares
 * @return string[]
 */
function normalizar_middlewares(array $middlewares): array
{
    $prioridad = ['auth' => 1, 'role' => 2, 'csrf' => 3];
    $normalizados = [];
    $vistos = [];

    foreach ($middlewares as $middleware) {
        if (!is_string($middleware)) {
            throw new InvalidArgumentException('Middleware inválido en la ruta.', 500);
        }

        $middleware = trim($middleware);
        if ($middleware === '') {
            continue;
        }

        $tipo = str_starts_with($middleware, 'role:') ? 'role' : $middleware;
        if (!isset($prioridad[$tipo])) {
            throw new InvalidArgumentException('Middleware desconocido: ' . $middleware, 500);
        }

        if (isset($vistos[$middleware])) {
            continue;
        }
        $vistos[$middleware] = true;

        $normalizados[] = [
            'nombre'    => $middleware,
            'prioridad' => $prioridad[$tipo],
        ];
    }

    usort(
        $normalizados,
        static fn (array $a, array $b): int => $a['prioridad'] <=> $b['prioridad']
    );

    return array_map(static fn (array $item): string => $item['nombre'], $normalizados);
}

/** Ejecuta un middleware ya normalizado. */
function ejecutar_middleware(string $middleware): void
{
    if ($middleware === 'auth') {
        AuthMiddleware::handle();
        return;
    }

    if ($middleware === 'csrf') {
        CsrfMiddleware::handle();
        return;
    }

    if (str_starts_with($middleware, 'role:')) {
        $roles = explode(',', substr($middleware, 5));
        RoleMiddleware::handle($roles);
        return;
    }

    throw new InvalidArgumentException('Middleware desconocido: ' . $middleware, 500);
}

/**
 * Bypass de simulación exclusivo para los tests de concurrencia locales.
 * Replica las condiciones del controlador de reservas: entorno local Y loopback.
 */
function router_modo_test_reserva(): bool
{
    $configFile = BASE_PATH . '/config/config.local.php';
    $config = is_file($configFile) ? require $configFile : [];
    $entorno = (string) (($config['app']['entorno'] ?? 'produccion'));

    return $entorno === 'local'
        && in_array((string) ($_SERVER['REMOTE_ADDR'] ?? ''), ['127.0.0.1', '::1'], true)
        && isset($_GET['test'])
        && $_GET['test'] === 'true';
}

// Normalización de la ruta solicitada.
$metodo = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$ruta = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
$ruta = str_replace('\\', '/', $ruta);
$ruta = (string) preg_replace('#/+#', '/', $ruta);

// Si la aplicación se sirve bajo un subdirectorio, se descuenta su prefijo.
$scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
$scriptDir  = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
// Solo se descuenta el prefijo cuando la petición la atiende realmente index.php
// (Apache con rewrite o subdirectorio). El servidor embebido expone en
// SCRIPT_NAME la ruta solicitada y no debe recortarse.
if (basename($scriptName) === 'index.php' && $ruta !== $scriptName
    && $scriptDir !== '' && $scriptDir !== '/' && str_starts_with($ruta, $scriptDir)) {
    $ruta = substr($ruta, strlen($scriptDir));
    if ($ruta === '' || $ruta === false) {
        $ruta = '/';
    }
}

if ($ruta !== '/') {
    $ruta = rtrim($ruta, '/');
    if ($ruta === '') {
        $ruta = '/';
    }
}

// Rutas privadas: jamás deben servirse por web (defensa en profundidad).
if (preg_match('#^/(config|app|views|storage|migrations|tests|backups|scripts)(/|$)#', $ruta) === 1
    || preg_match('#(^|/)\.#', $ruta) === 1) {
    responder_404();
}

// Mapa de rutas retrocompatible (URLs históricas sin cambios).
// Cada ruta declara su controlador y sus middlewares; el orden declarado no
// altera la precedencia real porque normalizar_middlewares() la garantiza.
$rutas = [
    '/'                      => ['controlador' => 'DashboardController.php', 'middlewares' => ['auth']],
    '/index.php'             => ['controlador' => 'DashboardController.php', 'middlewares' => ['auth']],

    '/login'                 => ['controlador' => 'LoginController.php', 'middlewares' => []],
    '/login.php'             => ['controlador' => 'LoginController.php', 'middlewares' => []],
    '/registro'              => ['controlador' => 'RegistroController.php', 'middlewares' => []],
    '/registro.php'          => ['controlador' => 'RegistroController.php', 'middlewares' => []],
    '/restablecer'           => ['controlador' => 'RestablecerController.php', 'middlewares' => []],
    '/restablecer.php'       => ['controlador' => 'RestablecerController.php', 'middlewares' => []],
    '/logout'                => ['controlador' => 'LogoutController.php', 'middlewares' => ['csrf']],
    '/logout.php'            => ['controlador' => 'LogoutController.php', 'middlewares' => ['csrf']],

    '/menu'                  => ['controlador' => 'MenuController.php', 'middlewares' => ['auth']],
    '/menu.php'              => ['controlador' => 'MenuController.php', 'middlewares' => ['auth']],
    '/pago_nequi.php'        => ['controlador' => 'PagoNequiController.php', 'middlewares' => ['auth']],
    '/pago_efectivo.php'     => ['controlador' => 'PagoEfectivoController.php', 'middlewares' => ['auth']],
    '/ficha_liberada.php'    => ['controlador' => 'FichaLiberadaController.php', 'middlewares' => ['auth']],
    '/ver_comprobante.php'   => ['controlador' => 'VerComprobanteController.php', 'middlewares' => []],

    // Declarados en orden histórico (csrf antes de auth) para demostrar que el
    // Router los reordena siempre a auth -> role -> csrf.
    '/reservar.php'              => ['controlador' => 'ReservarController.php', 'middlewares' => ['csrf', 'role:aprendiz', 'auth']],
    '/pagar_reserva_saldo.php'   => ['controlador' => 'PagarReservaSaldoController.php', 'middlewares' => ['auth', 'role:aprendiz', 'csrf']],
    '/solicitar_recarga.php'     => ['controlador' => 'SolicitarRecargaController.php', 'middlewares' => ['auth', 'role:aprendiz', 'csrf']],
    '/procesar_recarga.php'      => ['controlador' => 'ProcesarRecargaController.php', 'middlewares' => ['auth', 'role:administrador', 'csrf']],
    '/procesar_pago.php'         => ['controlador' => 'ProcesarPagoController.php', 'middlewares' => ['auth', 'role:administrador,cocina', 'csrf']],

    '/admin'                 => ['controlador' => 'AdminPanelController.php', 'middlewares' => ['auth', 'role:administrador,cocina']],
    '/admin_panel.php'       => ['controlador' => 'AdminPanelController.php', 'middlewares' => ['auth', 'role:administrador,cocina']],

    '/api/v1/csrf.php'               => ['controlador' => 'Api/CsrfController.php', 'middlewares' => []],
    '/api/v1/sesion.php'             => ['controlador' => 'Api/SesionController.php', 'middlewares' => []],
    '/api/v1/reservar.php'           => ['controlador' => 'Api/ReservarApiController.php', 'middlewares' => ['csrf', 'role:aprendiz', 'auth']],
    '/api/v1/canjear.php'            => ['controlador' => 'Api/CanjearController.php', 'middlewares' => ['auth', 'role:cocina,administrador', 'csrf']],
    '/api/v1/estado_tiempo_real.php' => ['controlador' => 'Api/EstadoTiempoRealController.php', 'middlewares' => ['auth']],
    '/api/v1/auditoria_listar.php'   => ['controlador' => 'Api/AuditoriaListarController.php', 'middlewares' => ['role:administrador', 'auth']],
    '/api/v1/exportar_reporte.php'   => ['controlador' => 'Api/ExportarReporteController.php', 'middlewares' => ['role:administrador', 'auth']],
];

// Alias sin extensión para los endpoints v1 (compatibilidad adicional).
foreach ($rutas as $clave => $definicion) {
    if (!str_contains($clave, '/api/v1/')) {
        continue;
    }
    $sin_extension = preg_replace('/\.php$/', '', $clave);
    if (is_string($sin_extension) && !isset($rutas[$sin_extension])) {
        $rutas[$sin_extension] = $definicion;
    }
}

if (!isset($rutas[$ruta])) {
    responder_404();
}

$definicion = $rutas[$ruta];
$controlador = BASE_PATH . '/app/Controllers/' . $definicion['controlador'];

if (!is_file($controlador)) {
    error_log('[ROUTER 404] Controlador inexistente para ' . $ruta);
    responder_404();
}

$middlewares = normalizar_middlewares($definicion['middlewares'] ?? []);

// Compatibilidad con el bypass de simulación de tests de concurrencia.
// Fuera de ese caso, GET en /reservar.php conserva la redirección histórica
// a index.php dentro del controlador (sin exigir sesión antes de tiempo).
if ($ruta === '/reservar.php') {
    if (router_modo_test_reserva()) {
        $middlewares = [];
    } elseif ($metodo !== 'POST') {
        $middlewares = array_values(array_filter(
            $middlewares,
            static fn (string $middleware): bool => $middleware === 'csrf'
        ));
    }
}

foreach ($middlewares as $middleware) {
    ejecutar_middleware($middleware);
}

require $controlador;
