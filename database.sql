-- ============================================================================
-- BASE DE DATOS: Sistema de Almuerzos Subsidiados SENA
-- Servidor: MySQL / MariaDB (XAMPP)
-- ============================================================================

CREATE DATABASE IF NOT EXISTS `sena_almuerzos` 
CHARACTER SET utf8mb4 
COLLATE utf8mb4_unicode_ci;

USE `sena_almuerzos`;

-- ----------------------------------------------------------------------------
-- 1. TABLA: usuarios
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `usuarios` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `documento` VARCHAR(20) NOT NULL UNIQUE,
    `nombre_completo` VARCHAR(120) NOT NULL,
    `ficha` VARCHAR(30) NOT NULL,
    `programa` VARCHAR(150) NOT NULL,
    `jornada` ENUM('manana', 'tarde', 'noche') NOT NULL DEFAULT 'manana',
    `password_hash` VARCHAR(255) NOT NULL,
    `saldo_cop` INT UNSIGNED NOT NULL DEFAULT 0,
    `rol` ENUM('aprendiz', 'administrador', 'cocina') NOT NULL DEFAULT 'aprendiz',
    `estado` ENUM('activo', 'inactivo') NOT NULL DEFAULT 'activo',
    `fecha_registro` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2. TABLA: reservas
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `reservas` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `id_usuario` INT NOT NULL,
    `fecha` DATE NOT NULL,
    `estado` ENUM('pendiente', 'pagado', 'entregado', 'cancelado', 'liberado') NOT NULL DEFAULT 'pendiente',
    `codigo_ficha` VARCHAR(20) NOT NULL,
    `qr_token_hash` VARCHAR(64) NOT NULL,
    `fecha_creacion` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_reservas_usuario` 
        FOREIGN KEY (`id_usuario`) 
        REFERENCES `usuarios` (`id`) 
        ON DELETE CASCADE 
        ON UPDATE CASCADE,
    UNIQUE KEY `uq_reservas_qr_token_hash` (`qr_token_hash`),
    INDEX `idx_fecha_estado` (`fecha`, `estado`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. TABLA: recargas_saldo (billetera interna)
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `recargas_saldo` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `usuario_id` INT NOT NULL,
    `monto_cop` INT UNSIGNED NOT NULL,
    `metodo` ENUM('nequi', 'efectivo') NOT NULL DEFAULT 'nequi',
    `referencia` VARCHAR(100) NULL,
    `comprobante_ruta` VARCHAR(255) NULL DEFAULT NULL,
    `comprobante_hash` CHAR(64) NULL DEFAULT NULL,
    `estado` ENUM('pendiente', 'aprobada', 'rechazada') NOT NULL DEFAULT 'pendiente',
    `aprobado_por` INT NULL,
    `creado_en` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `procesado_en` DATETIME NULL,
    INDEX `idx_recargas_estado_fecha` (`estado`, `creado_en`),
    INDEX `idx_recargas_usuario_fecha` (`usuario_id`, `creado_en`),
    UNIQUE KEY `uq_recargas_comprobante_hash` (`comprobante_hash`),
    CONSTRAINT `fk_recargas_usuario`
        FOREIGN KEY (`usuario_id`)
        REFERENCES `usuarios` (`id`)
        ON DELETE CASCADE
        ON UPDATE CASCADE,
    CONSTRAINT `fk_recargas_aprobador`
        FOREIGN KEY (`aprobado_por`)
        REFERENCES `usuarios` (`id`)
        ON DELETE SET NULL
        ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ----------------------------------------------------------------------------
-- 4. TABLA: cupos_dia
-- ----------------------------------------------------------------------------
-- Tabla de control de cupos diarios. Un registro por fecha con el cupo máximo
-- disponible y el último consecutivo asignado. Si no existe fila para la fecha
-- actual, el cupo por defecto se toma de CUPO_DIARIO_DEFAULT (100 por defecto).
CREATE TABLE IF NOT EXISTS `cupos_dia` (
    `fecha` DATE PRIMARY KEY,
    `ultimo_consecutivo` INT NOT NULL DEFAULT 0,
    `cupo_maximo` INT NOT NULL DEFAULT 100
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ----------------------------------------------------------------------------
-- 5. TABLA: auditoria
-- ----------------------------------------------------------------------------
-- Tabla de auditoría de acciones sensibles.
-- Registro de trazabilidad: inicio de sesión, registro, reservas, pagos,
-- entregas confirmadas y cierres de sesión.
CREATE TABLE IF NOT EXISTS `auditoria` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `id_usuario` INT NOT NULL,
    `accion` VARCHAR(50) NOT NULL,
    `detalle` VARCHAR(255) DEFAULT NULL,
    `ip` VARCHAR(45) DEFAULT NULL,
    `fecha` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_fecha` (`fecha`),
    INDEX `idx_id_usuario_accion` (`id_usuario`, `accion`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

