<?php
// ============================================================================
// FUNCIONES DE GESTIÓN DE RESERVAS
// Proyecto: Sistema de Almuerzos Subsidiados SENA
// ============================================================================

/**
 * Libera las reservas 'pendiente' cuya fecha_creacion supere el límite de
 * tiempo configurado en TIEMPO_EXPIRACION_MIN (config.local.php ► app.tiempo_expiracion_min).
 *
 * Se llama al inicio de index.php, admin_panel.php y dentro de la transacción
 * de reservar.php. Es segura para llamarse concurrentemente: InnoDB bloquea
 * a nivel de fila, por lo que dos procesos simultáneos no duplicarán el UPDATE.
 *
 * NUNCA usa NOW() o CURDATE() en SQL: la fecha límite se calcula en PHP
 * y se pasa como parámetro enlazado.
 *
 * @param  PDO $pdo  Conexión PDO activa (puede apuntar a la BD real o a la de test).
 * @return int       Número de filas que pasaron a estado 'liberado'.
 */
function liberar_reservas_vencidas(PDO $pdo): int
{
    // Leer tiempo de expiración desde la configuración (valor ya cargado por database.php)
    $configFile = __DIR__ . '/config.local.php';
    $cfg = file_exists($configFile) ? require $configFile : [];
    $minutos = (int) ($cfg['app']['tiempo_expiracion_min'] ?? 30);

    // Calcular el límite en PHP — las reglas del proyecto prohíben NOW() en SQL
    $limite = date('Y-m-d H:i:s', strtotime("-{$minutos} minutes"));

    $stmt = $pdo->prepare("
        UPDATE reservas
        SET    estado = 'liberado'
        WHERE  estado = 'pendiente'
        AND    fecha_creacion < :limite
    ");
    $stmt->execute([':limite' => $limite]);

    return (int) $stmt->rowCount();
}
