-- ============================================================================
-- MIGRACIÓN 010: Unificar cupos_dia en cupo_maximo (fuente única de verdad)
-- Base de Datos: sena_almuerzos / sena_almuerzos_test
-- Motor: MariaDB 10.4+ / MySQL 8.0+ (InnoDB)
-- Idempotente: segura para ejecutar múltiples veces.
-- ============================================================================

-- 1. Si existe cupos_disponibles y NO existe cupo_maximo, renombrar/migrar.
SET @db := DATABASE();
SET @has_cupos_disp := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db
      AND TABLE_NAME = 'cupos_dia'
      AND COLUMN_NAME = 'cupos_disponibles'
);
SET @has_cupo_max := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db
      AND TABLE_NAME = 'cupos_dia'
      AND COLUMN_NAME = 'cupo_maximo'
);

SET @sql_rename := IF(
    @has_cupos_disp > 0 AND @has_cupo_max = 0,
    'ALTER TABLE `cupos_dia` CHANGE COLUMN `cupos_disponibles` `cupo_maximo` INT NOT NULL DEFAULT 100',
    'SELECT "010: cupos_disponibles->cupo_maximo no requerido"'
);
PREPARE stmt FROM @sql_rename;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2. Si no existe cupo_maximo (tabla antigua sin ninguna de las dos), agregarlo.
SET @has_cupo_max2 := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db
      AND TABLE_NAME = 'cupos_dia'
      AND COLUMN_NAME = 'cupo_maximo'
);
SET @sql_add := IF(
    @has_cupo_max2 = 0,
    'ALTER TABLE `cupos_dia` ADD COLUMN `cupo_maximo` INT NOT NULL DEFAULT 100 AFTER `ultimo_consecutivo`',
    'SELECT "010: cupo_maximo ya existe"'
);
PREPARE stmt2 FROM @sql_add;
EXECUTE stmt2;
DEALLOCATE PREPARE stmt2;

-- 3. Asegurar DEFAULT 100 en cupo_maximo (idempotente).
ALTER TABLE `cupos_dia`
    MODIFY COLUMN `cupo_maximo` INT NOT NULL DEFAULT 100;

-- 4. Normalizar filas existentes con cupo_maximo NULL/0 solo si fuera el caso
--    (MODIFY NOT NULL lo impide; esto es defensivo para valores 0 heredados).
UPDATE `cupos_dia`
SET `cupo_maximo` = 100
WHERE `cupo_maximo` IS NULL OR `cupo_maximo` <= 0;
