<?php
declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

require_once BASE_PATH . '/app/Support/helpers.php';

/**
 * app/Support/ExceptionHandler.php — Manejador global de excepciones.
 *
 * Captura cualquier Throwable no manejado. El detalle real sólo se escribe en
 * error_log; al cliente nunca se le exponen trazas, rutas ni mensajes internos.
 */
final class ExceptionHandler
{
    /** Registra el manejador global de excepciones. */
    public static function register(): void
    {
        set_exception_handler([self::class, 'handle']);
    }

    /** Responde de forma segura según el tipo de petición. */
    public static function handle(Throwable $e): void
    {
        error_log(
            '[UNHANDLED EXCEPTION] ' . $e->getMessage()
            . ' in ' . $e->getFile() . ':' . $e->getLine()
        );

        // Descarta cualquier salida parcial antes de responder.
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        if (self::esPeticionApi()) {
            json([
                'success' => false,
                'error'   => 'Ocurrió un error interno en el servidor.',
                'code'    => 'SERVER_ERROR',
            ], 500);
        }

        if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) {
            require_once BASE_PATH . '/config/seguridad.php';
            iniciar_sesion_segura();
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['flash'] = [
                'tipo'  => 'danger',
                'texto' => 'Ocurrió un error interno en el servidor. Intenta nuevamente más tarde.',
            ];
            $destino = isset($_SESSION['id_usuario']) ? '/index.php' : '/login.php';
        } else {
            $destino = '/login.php';
        }

        redirect($destino);
    }

    /** Determina si la petición pertenece a la API JSON v1. */
    private static function esPeticionApi(): bool
    {
        $ruta = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        return $ruta !== '' && preg_match('#(^|/)api/v1(/|$)#', $ruta) === 1;
    }
}
