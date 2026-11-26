-- ============================================================================
-- Migración 002: Índice compuesto para acelerar la expiración perezosa
-- Proyecto: Sistema de Almuerzos Subsidiados SENA
-- Idempotente: solo crea el índice si no existe ya.
-- ============================================================================

-- El UPDATE de liberar_reservas_vencidas filtra por (estado, fecha_creacion).
-- Este índice cubre esa condición y evita un full-table scan en cada request.

SET @indice_existe = (
    SELECT COUNT(*) 
    FROM   information_schema.STATISTICS
    WHERE  table_schema = DATABASE()
    AND    table_name   = 'reservas'
    AND    index_name   = 'idx_estado_fecha_creacion'
);

SET @sql = IF(
    @indice_existe = 0,
    'ALTER TABLE reservas ADD INDEX idx_estado_fecha_creacion (estado, fecha_creacion)',
    'SELECT ''Índice idx_estado_fecha_creacion ya existe, se omite.'''
);

PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
