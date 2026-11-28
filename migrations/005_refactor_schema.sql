-- ============================================================================
-- MIGRACIÓN 005 (REVISADA): Alinear esquema a contrato solicitado
-- - cupos_dia: id, fecha (DATE), cupos_disponibles (INT), ultimo_consecutivo (INT)
-- - reservas: id, id_usuario, fecha (DATE), estado ENUM(...), consecutivo INT, qr_token_hash VARCHAR(64), created_at DATETIME
-- - auditoria: id, id_reserva, id_operador, accion VARCHAR(50), fecha_hora DATETIME
-- Idempotente: evita fallos si se ejecuta varias veces.
-- Compatible con ejecución directa vía: mysql -u root -p < migrations/005_refactor_schema.sql
-- ============================================================================

/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE */;
/*!40101 SET SQL_MODE='NO_ENGINE_SUBSTITUTION' */;

-- ---------------------------------------------------------------------------
-- 0) Crear tablas si no existen (esquema objetivo)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `cupos_dia` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `fecha` DATE NOT NULL UNIQUE,
  `cupos_disponibles` INT NOT NULL DEFAULT 100,
  `ultimo_consecutivo` INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `reservas` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `id_usuario` INT NOT NULL,
  `fecha` DATE NOT NULL,
  `estado` ENUM('pendiente','pagado','entregado','cancelado','liberado') NOT NULL DEFAULT 'pendiente',
  `consecutivo` INT DEFAULT NULL,
  `qr_token_hash` VARCHAR(64) DEFAULT NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_reservas_fecha` (`fecha`),
  INDEX `idx_reservas_usuario` (`id_usuario`),
  INDEX `idx_reservas_qr` (`qr_token_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `auditoria` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `id_reserva` INT DEFAULT NULL,
  `id_operador` INT DEFAULT NULL,
  `accion` VARCHAR(50) NOT NULL,
  `fecha_hora` DATETIME DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_auditoria_fecha` (`fecha_hora`),
  INDEX `idx_auditoria_reserva` (`id_reserva`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 1) cupos_dia: añadir columnas/ajustar si hacen falta (idempotente)
-- ---------------------------------------------------------------------------

-- Añadir cupos_disponibles si no existe
SET @has_cupos_disponibles = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cupos_dia' AND COLUMN_NAME = 'cupos_disponibles'
);
SET @sql = IF(@has_cupos_disponibles = 0,
  'ALTER TABLE cupos_dia ADD COLUMN cupos_disponibles INT NOT NULL DEFAULT 100',
  'SELECT "cupos_disponibles exists"'
);
PREPARE stmt_cupos_disponibles FROM @sql; EXECUTE stmt_cupos_disponibles; DEALLOCATE PREPARE stmt_cupos_disponibles;

-- Añadir ultimo_consecutivo si no existe
SET @has_ultimo_consecutivo = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cupos_dia' AND COLUMN_NAME = 'ultimo_consecutivo'
);
SET @sql = IF(@has_ultimo_consecutivo = 0,
  'ALTER TABLE cupos_dia ADD COLUMN ultimo_consecutivo INT NOT NULL DEFAULT 0',
  'SELECT "ultimo_consecutivo exists"'
);
PREPARE stmt_ultimo FROM @sql; EXECUTE stmt_ultimo; DEALLOCATE PREPARE stmt_ultimo;

-- Añadir id AUTO_INCREMENT PRIMARY KEY si no existe
SET @has_id_cupos = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cupos_dia' AND COLUMN_NAME = 'id'
);
-- Determinar si ya existe PRIMARY KEY en la tabla
SET @pk_count = (
  SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cupos_dia' AND CONSTRAINT_TYPE = 'PRIMARY KEY'
);

-- Construir sentencia segura e idempotente:
-- - Si no existe columna id:
--    * Si no existe PK -> añadir id INT AUTO_INCREMENT PRIMARY KEY FIRST
--    * Si existe PK -> añadir id INT AUTO_INCREMENT UNIQUE FIRST (evita duplicar PK)
-- - Si ya existe columna id -> no hacer nada
SET @sql = IF(@has_id_cupos = 0,
  IF(@pk_count = 0,
     'ALTER TABLE cupos_dia ADD COLUMN id INT AUTO_INCREMENT PRIMARY KEY FIRST',
     'ALTER TABLE cupos_dia ADD COLUMN id INT AUTO_INCREMENT UNIQUE FIRST'
  ),
  'SELECT "id exists"'
);
PREPARE stmt_id_cupos FROM @sql; EXECUTE stmt_id_cupos; DEALLOCATE PREPARE stmt_id_cupos;

-- ---------------------------------------------------------------------------
-- 2) reservas: añadir columnas 'consecutivo', 'created_at', 'qr_token_hash' si faltan
-- ---------------------------------------------------------------------------

SET @has_consecutivo = (
 SELECT COUNT(*) FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reservas' AND COLUMN_NAME = 'consecutivo'
);
SET @sql = IF(@has_consecutivo = 0,
  'ALTER TABLE reservas ADD COLUMN consecutivo INT DEFAULT NULL AFTER estado',
  'SELECT "consecutivo exists"'
);
PREPARE stmt_res_c FROM @sql; EXECUTE stmt_res_c; DEALLOCATE PREPARE stmt_res_c;

SET @has_created_at = (
 SELECT COUNT(*) FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reservas' AND COLUMN_NAME = 'created_at'
);
SET @sql = IF(@has_created_at = 0,
  'ALTER TABLE reservas ADD COLUMN created_at DATETIME DEFAULT CURRENT_TIMESTAMP AFTER qr_token_hash',
  'SELECT "created_at exists"'
);
PREPARE stmt_res_ca FROM @sql; EXECUTE stmt_res_ca; DEALLOCATE PREPARE stmt_res_ca;

SET @has_qr_token_hash = (
 SELECT COUNT(*) FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reservas' AND COLUMN_NAME = 'qr_token_hash'
);
SET @sql = IF(@has_qr_token_hash = 0,
  'ALTER TABLE reservas ADD COLUMN qr_token_hash VARCHAR(64) DEFAULT NULL',
  'SELECT "qr_token_hash exists"'
);
PREPARE stmt_res_qr FROM @sql; EXECUTE stmt_res_qr; DEALLOCATE PREPARE stmt_res_qr;

-- Asegurar índice UNIQUE en qr_token_hash (nombrado uq_reservas_qr_token_hash)
SET @idx_exists = (
 SELECT COUNT(*) FROM information_schema.STATISTICS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reservas' AND INDEX_NAME = 'uq_reservas_qr_token_hash'
);
SET @sql = IF(@idx_exists = 0,
  'ALTER TABLE reservas ADD UNIQUE KEY uq_reservas_qr_token_hash (qr_token_hash)',
  'SELECT "uq_reservas_qr_token_hash exists"'
);
PREPARE stmt_res_idx FROM @sql; EXECUTE stmt_res_idx; DEALLOCATE PREPARE stmt_res_idx;

-- Forzar que estado incluya 'cancelado' (si la columna existe)
SET @has_estado = (
 SELECT COUNT(*) FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reservas' AND COLUMN_NAME = 'estado'
);
SET @sql = IF(@has_estado = 0,
  'SELECT "no estado column"',
  'ALTER TABLE reservas MODIFY COLUMN estado ENUM(''pendiente'',''pagado'',''entregado'',''cancelado'',''liberado'') NOT NULL DEFAULT ''pendiente'''
);
PREPARE stmt_res_estado FROM @sql; EXECUTE stmt_res_estado; DEALLOCATE PREPARE stmt_res_estado;

-- Si existe codigo_ficha y consecutivo es NULL, intentar poblar consecutivo desde dígitos de codigo_ficha
SET @has_codigo_ficha = (
 SELECT COUNT(*) FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reservas' AND COLUMN_NAME = 'codigo_ficha'
);
SET @sql = IF(@has_codigo_ficha = 0,
  'SELECT "no codigo_ficha to migrate"',
  'UPDATE reservas SET consecutivo = CAST(REGEXP_REPLACE(COALESCE(codigo_ficha,'''') , ''[^0-9]'', '''') AS UNSIGNED) WHERE consecutivo IS NULL AND codigo_ficha IS NOT NULL AND codigo_ficha <> '''' '
);
PREPARE stmt_pop_consec FROM @sql; EXECUTE stmt_pop_consec; DEALLOCATE PREPARE stmt_pop_consec;

-- Si existe columna fecha_creacion, poblar created_at desde ella cuando created_at es NULL
SET @has_fecha_creacion = (
 SELECT COUNT(*) FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reservas' AND COLUMN_NAME = 'fecha_creacion'
);
SET @sql = IF(@has_fecha_creacion = 0,
  'SELECT "no fecha_creacion to migrate"',
  'UPDATE reservas SET created_at = fecha_creacion WHERE created_at IS NULL AND fecha_creacion IS NOT NULL'
);
PREPARE stmt_pop_created FROM @sql; EXECUTE stmt_pop_created; DEALLOCATE PREPARE stmt_pop_created;

-- ---------------------------------------------------------------------------
-- 3) auditoria: añadir columnas si faltan (id_reserva, id_operador, accion, fecha_hora)
-- ---------------------------------------------------------------------------

SET @has_id_reserva = (
 SELECT COUNT(*) FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'auditoria' AND COLUMN_NAME = 'id_reserva'
);
SET @sql = IF(@has_id_reserva = 0,
  'ALTER TABLE auditoria ADD COLUMN id_reserva INT DEFAULT NULL',
  'SELECT "id_reserva exists"'
);
PREPARE stmt_a1 FROM @sql; EXECUTE stmt_a1; DEALLOCATE PREPARE stmt_a1;

SET @has_id_operador = (
 SELECT COUNT(*) FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'auditoria' AND COLUMN_NAME = 'id_operador'
);
SET @sql = IF(@has_id_operador = 0,
  'ALTER TABLE auditoria ADD COLUMN id_operador INT DEFAULT NULL',
  'SELECT "id_operador exists"'
);
PREPARE stmt_a2 FROM @sql; EXECUTE stmt_a2; DEALLOCATE PREPARE stmt_a2;

SET @has_accion = (
 SELECT COUNT(*) FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'auditoria' AND COLUMN_NAME = 'accion'
);
SET @sql = IF(@has_accion = 0,
  'ALTER TABLE auditoria ADD COLUMN accion VARCHAR(50) NOT NULL DEFAULT ''AUD''',
  'SELECT "accion exists"'
);
PREPARE stmt_a3 FROM @sql; EXECUTE stmt_a3; DEALLOCATE PREPARE stmt_a3;

SET @has_fecha_hora = (
 SELECT COUNT(*) FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'auditoria' AND COLUMN_NAME = 'fecha_hora'
);
SET @sql = IF(@has_fecha_hora = 0,
  'ALTER TABLE auditoria ADD COLUMN fecha_hora DATETIME DEFAULT CURRENT_TIMESTAMP',
  'SELECT "fecha_hora exists"'
);
PREPARE stmt_a4 FROM @sql; EXECUTE stmt_a4; DEALLOCATE PREPARE stmt_a4;

-- Si existe id_usuario en auditoria pero no id_operador, copiar para preservar historial
SET @has_id_usuario_aud = (
 SELECT COUNT(*) FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'auditoria' AND COLUMN_NAME = 'id_usuario'
);
SET @sql = IF(@has_id_usuario_aud > 0 AND @has_id_operador = 0,
  'UPDATE auditoria SET id_operador = id_usuario WHERE id_operador IS NULL',
  'SELECT "no copy needed"'
);
PREPARE stmt_a_copy FROM @sql; EXECUTE stmt_a_copy; DEALLOCATE PREPARE stmt_a_copy;

-- ---------------------------------------------------------------------------
-- 4) Consistencia final mínima: asegurar valores no nulos razonables
-- ---------------------------------------------------------------------------

-- Asegurar que cupos_disponibles no sea negativo
UPDATE cupos_dia SET cupos_disponibles = GREATEST(cupos_disponibles, 0);

-- Normalizar reservas.consecutivo nulos a 0 temporalmente (no forzamos NOT NULL)
UPDATE reservas SET consecutivo = COALESCE(consecutivo, 0) WHERE consecutivo IS NULL;

-- Mensaje final
SELECT 'MIGRATION 005 COMPLETED - OK' AS status;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
