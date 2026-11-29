-- ============================================================================
-- MIGRACIÓN 007: Billetera interna (saldo a favor)
-- Proyecto: Sistema de Almuerzos Subsidiados SENA
-- ----------------------------------------------------------------------------
-- Añade usuarios.saldo_cop y crea recargas_saldo con sus índices.
-- Idempotente: puede ejecutarse varias veces sin duplicar columna ni tabla.
-- No incluye USE: elige la base con -D o con USE antes de ejecutar.
--   mysql -u root -p -D sena_almuerzos      < migrations/007_billetera_interna.sql
--   mysql -u root -p -D sena_almuerzos_test < migrations/007_billetera_interna.sql
-- ============================================================================

/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE */;
/*!40101 SET SQL_MODE='NO_ENGINE_SUBSTITUTION' */;

-- ---------------------------------------------------------------------------
-- 1) usuarios.saldo_cop: saldo disponible en pesos colombianos.
-- ---------------------------------------------------------------------------
SET @has_saldo_cop = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'usuarios'
    AND COLUMN_NAME = 'saldo_cop'
);
SET @sql = IF(@has_saldo_cop = 0,
  'ALTER TABLE `usuarios` ADD COLUMN `saldo_cop` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `password_hash`',
  'SELECT "saldo_cop exists"'
);
PREPARE stmt_saldo FROM @sql; EXECUTE stmt_saldo; DEALLOCATE PREPARE stmt_saldo;

-- ---------------------------------------------------------------------------
-- 2) recargas_saldo: solicitudes de recarga y su aprobación administrativa.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `recargas_saldo` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `usuario_id` INT NOT NULL,
  `monto_cop` INT UNSIGNED NOT NULL,
  `metodo` ENUM('nequi', 'efectivo') NOT NULL DEFAULT 'nequi',
  `referencia` VARCHAR(100) NULL,
  `estado` ENUM('pendiente', 'aprobada', 'rechazada') NOT NULL DEFAULT 'pendiente',
  `aprobado_por` INT NULL,
  `creado_en` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `procesado_en` DATETIME NULL,
  INDEX `idx_recargas_estado_fecha` (`estado`, `creado_en`),
  INDEX `idx_recargas_usuario_fecha` (`usuario_id`, `creado_en`),
  CONSTRAINT `fk_recargas_usuario`
    FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_recargas_aprobador`
    FOREIGN KEY (`aprobado_por`) REFERENCES `usuarios` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Índices por si la tabla ya existía de una ejecución parcial anterior.
SET @idx_recargas_estado = (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'recargas_saldo'
    AND INDEX_NAME = 'idx_recargas_estado_fecha'
);
SET @sql = IF(@idx_recargas_estado = 0,
  'ALTER TABLE `recargas_saldo` ADD INDEX `idx_recargas_estado_fecha` (`estado`, `creado_en`)',
  'SELECT "idx_recargas_estado_fecha exists"'
);
PREPARE stmt_idx_estado FROM @sql; EXECUTE stmt_idx_estado; DEALLOCATE PREPARE stmt_idx_estado;

SET @idx_recargas_usuario = (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'recargas_saldo'
    AND INDEX_NAME = 'idx_recargas_usuario_fecha'
);
SET @sql = IF(@idx_recargas_usuario = 0,
  'ALTER TABLE `recargas_saldo` ADD INDEX `idx_recargas_usuario_fecha` (`usuario_id`, `creado_en`)',
  'SELECT "idx_recargas_usuario_fecha exists"'
);
PREPARE stmt_idx_usuario FROM @sql; EXECUTE stmt_idx_usuario; DEALLOCATE PREPARE stmt_idx_usuario;

SELECT 'MIGRATION 007 BILLETERA INTERNA - OK' AS status;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
