<?php
declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

require_once BASE_PATH . '/app/Support/helpers.php';

/**
 * app/Middleware/CsrfMiddleware.php — Prioridad 3 del pipeline.
 * Protege todas las mutaciones POST con el token CSRF de la sesión.
 */
final class CsrfMiddleware
{
    public static function handle(): void
    {
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            return;
        }

        if (!self::esPeticionApi()) {
            // En web se conserva el rechazo centralizado existente (flash + 403).
            csrf_verificar();
            return;
        }

        $tokenSesion = (string) ($_SESSION['csrf_token'] ?? '');
        $tokenHeader = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        $tokenPost   = (string) ($_POST['csrf_token'] ?? '');
        $tokenRecibido = $tokenHeader !== '' ? $tokenHeader : $tokenPost;

        $crossSite = ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site';

        if ($crossSite || $tokenSesion === '' || $tokenRecibido === ''
            || !hash_equals($tokenSesion, $tokenRecibido)) {
            json([
                'success' => false,
                'error'   => 'Token CSRF inválido o ausente',
                'code'    => 'INVALID_CSRF',
            ], 403);
        }
    }

    private static function esPeticionApi(): bool
    {
        $ruta = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        return $ruta !== '' && preg_match('#(^|/)api/v1(/|$)#', $ruta) === 1;
    }
}
