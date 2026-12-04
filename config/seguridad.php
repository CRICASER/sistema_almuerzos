<?php
// ============================================================================
// MÓDULO DE SEGURIDAD: SESIONES SEGURAS Y PROTECCIÓN CSRF
// Proyecto: Sistema de Almuerzos Subsidiados SENA
// ============================================================================

/**
 * Inicia la sesión PHP con directivas estrictas de seguridad de cookies,
 * control de tiempo de inactividad (30 min) y renovación periódica de identificador.
 */
function iniciar_sesion_segura(): void {
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    // Detección robusta de HTTPS (incluye balanceadores de carga / proxies)
    $es_https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443)
        || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');

    // Configuración segura de parámetros de cookie ANTES de session_start()
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    // Refuerzo explícito de la cookie de sesión: Secure solo bajo HTTPS real,
    // para no romper el entorno local (XAMPP sobre HTTP).
    ini_set('session.cookie_secure', $es_https ? '1' : '0');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');

    session_set_cookie_params([
        'lifetime' => 0,             // Cookie de sesión (se destruye al cerrar el navegador)
        'path'     => '/',
        'domain'   => '',
        'secure'   => $es_https,     // TRUE solo en HTTPS; FALSE en HTTP localhost
        'httponly' => true,          // Inaccesible para JavaScript (mitiga XSS en robo de cookie)
        'samesite' => 'Lax'          // Protección de navegación cruzada CSRF
    ]);

    session_start();

    $ahora = time();
    $timeout_inactividad = 30 * 60; // 30 minutos de inactividad

    // 1. Control de Timeout por Inactividad (SOLO si el usuario está autenticado)
    // Evita falsos "sesión expirada" o bucles de redirección en páginas públicas como login o registro
    if (isset($_SESSION['id_usuario'])) {
        if (isset($_SESSION['ultimo_acceso']) && ($ahora - $_SESSION['ultimo_acceso'] > $timeout_inactividad)) {
            // Sesión expirada por inactividad
            $_SESSION = [];
            if (ini_get("session.use_cookies")) {
                $params = session_get_cookie_params();
                setcookie(
                    session_name(),
                    '',
                    time() - 42000,
                    $params["path"],
                    $params["domain"],
                    $params["secure"],
                    $params["httponly"]
                );
            }
            session_destroy();
            session_start();
            $_SESSION['flash_message'] = [
                'tipo'  => 'warning',
                'texto' => 'Tu sesión ha expirado por inactividad. Por favor, ingresa nuevamente.'
            ];
            header('Location: login.php');
            exit;
        }
        $_SESSION['ultimo_acceso'] = $ahora;

        // 2. Regeneración Periódica del ID de Sesión (cada 15 minutos en actividad autenticada)
        $intervalo_rotacion = 15 * 60;
        if (!isset($_SESSION['creada_en'])) {
            $_SESSION['creada_en'] = $ahora;
        } elseif ($ahora - $_SESSION['creada_en'] > $intervalo_rotacion) {
            session_regenerate_id(true);
            $_SESSION['creada_en'] = $ahora;
        }
    }
}

/**
 * Obtiene o genera el token CSRF único para la sesión actual.
 */
function csrf_token(): string {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        iniciar_sesion_segura();
    }
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Regenera y renueva el token CSRF (llamado obligatoriamente tras login y logout).
 * Elimina la posibilidad de Session Fixation de token o reuso de token pre-autenticación.
 */
function csrf_regenerar_token(): string {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        iniciar_sesion_segura();
    }
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf_token'];
}

/**
 * Renderiza el campo HTML input oculto con el token CSRF.
 */
function csrf_field(): string {
    $token = htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8');
    return '<input type="hidden" name="csrf_token" value="' . $token . '">';
}

/**
 * Escapa cualquier dato dinámico antes de imprimirlo en HTML.
 * Fuente única del proyecto: ENT_QUOTES + UTF-8 (mitiga XSS almacenado).
 */
if (!function_exists('e')) {
    function e($valor): string {
        return htmlspecialchars((string) ($valor ?? ''), ENT_QUOTES, 'UTF-8');
    }
}

/**
 * Devuelve la URL versionada de un asset público (CSS, JS, imágenes, PWA).
 *
 * Acepta rutas con o sin el prefijo "assets/" y usa filemtime() como cache
 * busting con fallback a time() si el archivo no existe. Respeta el prefijo
 * del subdirectorio cuando la aplicación no se sirve en la raíz del dominio.
 */
if (!function_exists('asset')) {
    function asset(string $ruta): string {
        $ruta = ltrim(str_replace('\\', '/', trim($ruta)), '/');
        if (!str_starts_with($ruta, 'assets/')) {
            $ruta = 'assets/' . $ruta;
        }

        $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
        $base   = rtrim(str_replace('\\', '/', dirname($script)), '/');
        if ($base === '.' || $base === '/') {
            $base = '';
        }

        $raiz     = defined('BASE_PATH') ? BASE_PATH : dirname(__DIR__);
        $absoluta = $raiz . '/public/' . $ruta;
        $version  = is_file($absoluta) ? (string) filemtime($absoluta) : (string) time();

        return $base . '/' . $ruta . '?v=' . rawurlencode($version);
    }
}

/**
 * Verifica el token CSRF y cabeceras de origen en peticiones mutantes (POST).
 * Si falla, rechaza con HTTP 403 Forbidden y redirige con mensaje flash.
 */
function csrf_verificar(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }

    if (session_status() !== PHP_SESSION_ACTIVE) {
        iniciar_sesion_segura();
    }

    // 1. Defensa en profundidad: Verificación de cabeceras Sec-Fetch-Site y Origin
    if (!empty($_SERVER['HTTP_SEC_FETCH_SITE']) && $_SERVER['HTTP_SEC_FETCH_SITE'] === 'cross-site') {
        error_log("[CSRF BLOCKED] Petición cross-site detectada vía Sec-Fetch-Site.");
        csrf_rechazar();
    }

    $host_servidor = $_SERVER['HTTP_HOST'] ?? '';
    if (!empty($_SERVER['HTTP_ORIGIN']) && !empty($host_servidor)) {
        $origen_parsed = parse_url($_SERVER['HTTP_ORIGIN'], PHP_URL_HOST);
        $host_limpio   = explode(':', $host_servidor)[0];
        if ($origen_parsed && strcasecmp($origen_parsed, $host_limpio) !== 0) {
            error_log("[CSRF BLOCKED] Origen inválido ({$origen_parsed}) no coincide con el host ({$host_limpio}).");
            csrf_rechazar();
        }
    }

    // 2. Verificación criptográfica con hash_equals() del token recibido
    $token_recibido = $_POST['csrf_token'] ?? '';
    $token_sesion   = $_SESSION['csrf_token'] ?? '';

    if (empty($token_recibido) || empty($token_sesion) || !hash_equals($token_sesion, $token_recibido)) {
        error_log("[CSRF BLOCKED] Token CSRF ausente o no coincide.");
        csrf_rechazar();
    }
}

/**
 * Manejo centralizado de rechazo CSRF: código 403 y redirección segura.
 */
function csrf_rechazar(): void {
    if (!headers_sent()) {
        http_response_code(403);
    }
    $_SESSION['flash_message'] = [
        'tipo'  => 'error',
        'texto' => 'Solicitud no autorizada o sesión caducada. Por favor, intenta de nuevo.'
    ];
    $destino = !empty($_SERVER['HTTP_REFERER']) ? $_SERVER['HTTP_REFERER'] : 'login.php';
    header("Location: {$destino}");
    exit;
}
