<?php
// ============================================================================
// MÓDULO DE AUDITORÍA: TRAZABILIDAD DE ACCIONES SENSIBLES
// Proyecto: Sistema de Almuerzos Subsidiados SENA
// ============================================================================

/**
 * Registra una acción sensible en la tabla `auditoria`.
 *
 * La auditoría NUNCA debe interrumpir el flujo principal del usuario: si el
 * INSERT falla (tabla inexistente, BD caída, timeout, etc.) el error se silencia
 * y el proceso continúa con normalidad.
 *
 * NUNCA usa NOW() en SQL: la fecha la genera el TIMESTAMP de MySQL con la
 * zona horaria de sesión ya sincronizada por config/database.php.
 *
 * @param PDO    $pdo        Conexión PDO activa.
 * @param int    $id_usuario Usuario que ejecuta la acción.
 * @param string $accion     Código de la acción (INICIO_SESION, PAGO, etc.).
 * @param string $detalle    Texto descriptivo breve del evento.
 * @return bool              true si se registró, false si se silenció el error.
 */
function registrar_auditoria(PDO $pdo, int $id_usuario, string $accion, string $detalle): bool
{
    try {
        // IP del cliente (IPv4 o IPv6, VARCHAR(45))
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'desconocida';

        // Acotar el detalle para no exceder el tamaño de la columna
        $detalle = mb_substr($detalle, 0, 255);

        $stmt = $pdo->prepare("
            INSERT INTO auditoria (id_usuario, accion, detalle, ip)
            VALUES (:id_usuario, :accion, :detalle, :ip)
        ");
        $stmt->execute([
            ':id_usuario' => $id_usuario,
            ':accion'     => $accion,
            ':detalle'    => $detalle,
            ':ip'         => $ip,
        ]);

        return true;

    } catch (PDOException $e) {
        // Silenciar el error: la auditoría es un PLUS, nunca un bloqueante.
        error_log("[AUDITORIA WARN] " . $e->getMessage());
        return false;
    }
}
