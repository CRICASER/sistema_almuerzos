<?php
declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

/**
 * app/Support/helpers.php — Helpers de respuesta del Front Controller.
 *
 * Centraliza la salida de vistas, JSON y redirecciones para eliminar el
 * boilerplate repetido en los controladores. Todas las funciones están
 * protegidas con function_exists() para permitir su reutilización segura.
 */

if (!function_exists('view')) {
    /**
     * Carga una plantilla de views/ con los datos indicados.
     * EXTR_SKIP evita que $data sobrescriba variables internas del helper.
     */
    function view(string $template, array $data = []): void
    {
        $archivo = BASE_PATH . '/views/' . ltrim($template, '/') . '.php';
        if (!is_file($archivo)) {
            throw new RuntimeException('Vista no encontrada.', 500);
        }

        extract($data, EXTR_SKIP);
        require $archivo;
    }
}

if (!function_exists('json')) {
    /**
     * Responde JSON con el envelope y el código HTTP indicados.
     */
    function json(array $payload, int $status = 200): void
    {
        http_response_code($status);
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
        exit;
    }
}

if (!function_exists('redirect')) {
    /**
     * Redirige con Location y detiene la petición.
     */
    function redirect(string $url): void
    {
        if (!headers_sent()) {
            header('Location: ' . $url);
        }
        exit;
    }
}
