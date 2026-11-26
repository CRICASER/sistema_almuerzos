-- ============================================================================
-- MIGRACIÓN 001: Cupos por día, concurrencia y unicidad de reservas
-- Base de Datos: sena_almuerzos / sena_almuerzos_test
-- Motor: MariaDB 10.4+ / MySQL 8.0+ (InnoDB)
-- ============================================================================

-- 1. Tabla cupos_dia para serialización atómica de reservas por fecha
CREATE TABLE IF NOT EXISTS `cupos_dia` (
    `fecha` DATE PRIMARY KEY,
    `ultimo_consecutivo` INT NOT NULL DEFAULT 0,
    `cupo_maximo` INT NOT NULL DEFAULT 100
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Columna generada STORED para unicidad de reservas activas
-- Si estado != 'liberado', toma id_usuario; si es 'liberado', es NULL (no colisiona en UNIQUE)
-- MariaDB 10.4 permite ADD COLUMN IF NOT EXISTS
ALTER TABLE `reservas` 
ADD COLUMN IF NOT EXISTS `usuario_reserva_activa` INT GENERATED ALWAYS AS (
    CASE WHEN `estado` != 'liberado' THEN `id_usuario` ELSE NULL END
) STORED;

-- 3. Índices UNIQUE como red de seguridad estricta
-- Índice 1: No pueden existir dos fichas con el mismo código en la misma fecha
SET @existe_idx1 = (
    SELECT COUNT(*) FROM information_schema.STATISTICS 
    WHERE TABLE_SCHEMA = DATABASE() 
      AND TABLE_NAME = 'reservas' 
      AND INDEX_NAME = 'uq_reservas_fecha_codigo'
);

SET @sql_idx1 = IF(@existe_idx1 = 0, 
    'ALTER TABLE `reservas` ADD UNIQUE KEY `uq_reservas_fecha_codigo` (`fecha`, `codigo_ficha`)', 
    'SELECT "Index uq_reservas_fecha_codigo already exists"'
);
PREPARE stmt1 FROM @sql_idx1;
EXECUTE stmt1;
DEALLOCATE PREPARE stmt1;

-- Índice 2: Un usuario solo puede tener UNA reserva activa por día
SET @existe_idx2 = (
    SELECT COUNT(*) FROM information_schema.STATISTICS 
    WHERE TABLE_SCHEMA = DATABASE() 
      AND TABLE_NAME = 'reservas' 
      AND INDEX_NAME = 'uq_reservas_fecha_usuario_activa'
);

SET @sql_idx2 = IF(@existe_idx2 = 0, 
    'ALTER TABLE `reservas` ADD UNIQUE KEY `uq_reservas_fecha_usuario_activa` (`fecha`, `usuario_reserva_activa`)', 
    'SELECT "Index uq_reservas_fecha_usuario_activa already exists"'
);
PREPARE stmt2 FROM @sql_idx2;
EXECUTE stmt2;
DEALLOCATE PREPARE stmt2;
