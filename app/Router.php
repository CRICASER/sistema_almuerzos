<?php
declare(strict_types=1);

/**
 * app/Router.php — Mapa de rutas retrocompatible y despacho del Sistema de Almuerzos SENA.
 *
 * Se carga únicamente desde public/index.php. Mantiene las URLs históricas
 * (/login.php, /index.php, /admin_panel.php, /api/v1/*.php, ...), normaliza la
 * ruta, aplica cabeceras de seguridad y despacha a app/Controllers/.
 */

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

require_once BASE_PATH . '/config/seguridad.php';
iniciar_sesion_segura();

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
$rutas = [
    '/'                      => 'DashboardController.php',
    '/index.php'             => 'DashboardController.php',

    '/login'                 => 'LoginController.php',
    '/login.php'             => 'LoginController.php',
    '/registro'              => 'RegistroController.php',
    '/registro.php'          => 'RegistroController.php',
    '/restablecer'           => 'RestablecerController.php',
    '/restablecer.php'       => 'RestablecerController.php',
    '/logout'                => 'LogoutController.php',
    '/logout.php'            => 'LogoutController.php',

    '/menu'                  => 'MenuController.php',
    '/menu.php'              => 'MenuController.php',
    '/pago_nequi.php'        => 'PagoNequiController.php',
    '/pago_efectivo.php'     => 'PagoEfectivoController.php',
    '/ficha_liberada.php'    => 'FichaLiberadaController.php',
    '/ver_comprobante.php'   => 'VerComprobanteController.php',

    '/reservar.php'              => 'ReservarController.php',
    '/pagar_reserva_saldo.php'   => 'PagarReservaSaldoController.php',
    '/solicitar_recarga.php'     => 'SolicitarRecargaController.php',
    '/procesar_recarga.php'      => 'ProcesarRecargaController.php',
    '/procesar_pago.php'         => 'ProcesarPagoController.php',

    '/admin'                 => 'AdminPanelController.php',
    '/admin_panel.php'       => 'AdminPanelController.php',

    '/api/v1/csrf.php'               => 'Api/CsrfController.php',
    '/api/v1/sesion.php'             => 'Api/SesionController.php',
    '/api/v1/reservar.php'           => 'Api/ReservarApiController.php',
    '/api/v1/canjear.php'            => 'Api/CanjearController.php',
    '/api/v1/estado_tiempo_real.php' => 'Api/EstadoTiempoRealController.php',
    '/api/v1/auditoria_listar.php'   => 'Api/AuditoriaListarController.php',
    '/api/v1/exportar_reporte.php'   => 'Api/ExportarReporteController.php',
];

// Alias sin extensión para los endpoints v1 (compatibilidad adicional).
foreach ($rutas as $clave => $destino) {
    if (!str_contains($clave, '/api/v1/')) {
        continue;
    }
    $sin_extension = preg_replace('/\.php$/', '', $clave);
    if (is_string($sin_extension) && !isset($rutas[$sin_extension])) {
        $rutas[$sin_extension] = $destino;
    }
}

if (!isset($rutas[$ruta])) {
    responder_404();
}

$controlador = BASE_PATH . '/app/Controllers/' . $rutas[$ruta];

if (!is_file($controlador)) {
    error_log('[ROUTER 404] Controlador inexistente para ' . $ruta);
    responder_404();
}

require $controlador;
