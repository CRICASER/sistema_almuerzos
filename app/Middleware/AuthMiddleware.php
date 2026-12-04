<?php
declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

require_once BASE_PATH . '/app/Support/helpers.php';

/**
 * app/Middleware/AuthMiddleware.php — Prioridad 1 del pipeline.
 * Exige sesión autenticada antes de cualquier otro middleware.
 */
final class AuthMiddleware
{
    public static function handle(): void
    {
        if (isset($_SESSION['id_usuario'])) {
            return;
        }

        if (self::esPeticionApi()) {
            json([
                'success' => false,
                'error'   => 'No autenticado',
                'code'    => 'UNAUTHORIZED',
            ], 401);
        }

        redirect('/login.php');
    }

    private static function esPeticionApi(): bool
    {
        $ruta = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        return $ruta !== '' && preg_match('#(^|/)api/v1(/|$)#', $ruta) === 1;
    }
}
