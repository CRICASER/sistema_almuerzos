-- ============================================================================
-- MIGRACIÓN 006: Reconciliación del ENUM de estado con el flujo legacy
-- Proyecto: Sistema de Almuerzos Subsidiados SENA
-- ----------------------------------------------------------------------------
-- Incluye 'liberado' para no romper la expiración perezosa, las vistas de
-- administración ni la columna generada usuario_reserva_activa.
--
-- Idempotente: MODIFY COLUMN puede re-ejecutarse sin perder registros.
-- Ejecución:
--   mysql -u root -D sena_almuerzos      < migrations/006_fix_enum_liberado.sql
--   mysql -u root -D sena_almuerzos_test < migrations/006_fix_enum_liberado.sql
-- ============================================================================

ALTER TABLE `reservas`
    MODIFY COLUMN `estado`
    ENUM('pendiente', 'pagado', 'entregado', 'cancelado', 'liberado')
    NOT NULL DEFAULT 'pendiente';
