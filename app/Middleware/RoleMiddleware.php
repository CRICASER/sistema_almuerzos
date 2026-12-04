<?php
declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

require_once BASE_PATH . '/app/Support/helpers.php';

/**
 * app/Middleware/RoleMiddleware.php — Prioridad 2 del pipeline.
 * Valida el rol de la sesión contra la allowlist declarada en la ruta.
 */
final class RoleMiddleware
{
    /** @param string[] $rolesPermitidos */
    public static function handle(array $rolesPermitidos): void
    {
        $rolesPermitidos = array_values(array_filter(array_map(
            static fn ($rol): string => strtolower(trim((string) $rol)),
            $rolesPermitidos
        ), static fn (string $rol): bool => $rol !== ''));

        if ($rolesPermitidos === []) {
            throw new InvalidArgumentException('RoleMiddleware requiere al menos un rol permitido.', 500);
        }

        $rolActual = (string) ($_SESSION['rol'] ?? '');

        if (isset($_SESSION['id_usuario']) && in_array($rolActual, $rolesPermitidos, true)) {
            return;
        }

        if (self::esPeticionApi()) {
            json([
                'success' => false,
                'error'   => 'Acceso denegado',
                'code'    => 'FORBIDDEN',
            ], 403);
        }

        // Vista web: devolver al panel que corresponde al rol actual.
        if (in_array($rolActual, ['administrador', 'cocina'], true)) {
            redirect('/admin_panel.php');
        }
        if ($rolActual === 'aprendiz') {
            redirect('/index.php');
        }
        redirect('/login.php');
    }

    private static function esPeticionApi(): bool
    {
        $ruta = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        return $ruta !== '' && preg_match('#(^|/)api/v1(/|$)#', $ruta) === 1;
    }
}
