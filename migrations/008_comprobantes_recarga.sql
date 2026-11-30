-- ============================================================================
-- MIGRACIÓN 008: Comprobantes de recarga (pantallazos Nequi)
-- Proyecto: Sistema de Almuerzos Subsidiados SENA
-- ----------------------------------------------------------------------------
-- Añade recargas_saldo.comprobante_ruta, que guarda la ruta relativa privada
-- del pantallazo. El archivo vive bajo uploads/, sin acceso directo por URL,
-- y solo se sirve mediante ver_comprobante.php con control de sesión.
-- Idempotente: puede ejecutarse varias veces sin duplicar la columna.
-- No incluye sentencia de selección de base: elige la base con -D.
--   mysql -u root -p -D sena_almuerzos      < migrations/008_comprobantes_recarga.sql
--   mysql -u root -p -D sena_almuerzos_test < migrations/008_comprobantes_recarga.sql
-- ============================================================================

/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE */;
/*!40101 SET SQL_MODE='NO_ENGINE_SUBSTITUTION' */;

-- ---------------------------------------------------------------------------
-- 1) comprobante_ruta: NULL si no se adjuntó imagen; si existe, apunta a
--    'comprobantes/<32 hex>.<jpg|png|webp>' dentro de uploads/.
-- ---------------------------------------------------------------------------
SET @has_comprobante_ruta = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'recargas_saldo'
    AND COLUMN_NAME = 'comprobante_ruta'
);
SET @sql = IF(@has_comprobante_ruta = 0,
  'ALTER TABLE `recargas_saldo` ADD COLUMN `comprobante_ruta` VARCHAR(255) NULL DEFAULT NULL AFTER `referencia`',
  'SELECT "comprobante_ruta exists"'
);
PREPARE stmt_comprobante FROM @sql; EXECUTE stmt_comprobante; DEALLOCATE PREPARE stmt_comprobante;

SELECT 'MIGRATION 008 COMPROBANTES RECARGA - OK' AS status;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
