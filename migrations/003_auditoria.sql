-- ============================================================================
-- MIGRACIÓN 003: Tabla de auditoría de acciones sensibles
-- Base de Datos: sena_almuerzos / sena_almuerzos_test
-- Motor: MariaDB 10.4+ / MySQL 8.0+ (InnoDB)
-- ============================================================================

-- Registro de trazabilidad: inicio de sesión, registro, reservas, pagos,
-- entregas confirmadas y cierres de sesión.
--
-- IMPORTANTE: el archivo NO incluye USE <base>; la base de destino se elige
-- con el flag -d de mysql o ejecutando el USE manualmente:
--   mysql -u root -p -D sena_almuerzos < migrations/003_auditoria.sql
CREATE TABLE IF NOT EXISTS `auditoria` (
    `id`         INT AUTO_INCREMENT PRIMARY KEY,
    `id_usuario` INT NOT NULL,
    `accion`     VARCHAR(50) NOT NULL,
    `detalle`    VARCHAR(255) DEFAULT NULL,
    `ip`         VARCHAR(45) DEFAULT NULL,
    `fecha`      TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_fecha` (`fecha`),
    INDEX `idx_id_usuario_accion` (`id_usuario`, `accion`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
