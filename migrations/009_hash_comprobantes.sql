-- ============================================================================
-- MIGRACIÓN 009: Hash SHA-256 de comprobantes de recarga (idempotente)
-- Proyecto: Sistema de Almuerzos Subsidiados SENA
-- ----------------------------------------------------------------------------
-- Añade comprobante_hash para detectar pantallazos reutilizados en recargas.
-- Idempotente: solo aplica cambios si la columna/índice no existen.
-- NO incluye sentencia USE.
-- ============================================================================

SET @db_name := DATABASE();

-- Columna comprobante_hash
SET @col_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db_name
      AND TABLE_NAME = 'recargas_saldo'
      AND COLUMN_NAME = 'comprobante_hash'
);
SET @sql_col := IF(
    @col_exists = 0,
    'ALTER TABLE `recargas_saldo` ADD COLUMN `comprobante_hash` CHAR(64) NULL DEFAULT NULL AFTER `comprobante_ruta`',
    'SELECT ''Columna comprobante_hash ya existe'''
);
PREPARE stmt_col FROM @sql_col;
EXECUTE stmt_col;
DEALLOCATE PREPARE stmt_col;

-- Índice único para comprobante_hash (permite múltiples NULL en MySQL/InnoDB)
SET @idx_exists := (
    SELECT COUNT(*)
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = @db_name
      AND TABLE_NAME = 'recargas_saldo'
      AND INDEX_NAME = 'uq_recargas_comprobante_hash'
);
SET @sql_idx := IF(
    @idx_exists = 0,
    'ALTER TABLE `recargas_saldo` ADD UNIQUE KEY `uq_recargas_comprobante_hash` (`comprobante_hash`)',
    'SELECT ''Índice uq_recargas_comprobante_hash ya existe'''
);
PREPARE stmt_idx FROM @sql_idx;
EXECUTE stmt_idx;
DEALLOCATE PREPARE stmt_idx;
