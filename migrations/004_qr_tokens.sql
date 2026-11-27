-- ============================================================================
-- MIGRACIÓN 004: Tokens QR criptográficos (hash SHA-256) por reserva
-- Base de Datos: sena_almuerzos / sena_almuerzos_test
-- Motor: MariaDB 10.4+ / MySQL 8.0+ (InnoDB)
-- ============================================================================
--
-- Cada reserva recibe un token opaco de 32 bytes (64 hex) generado con
-- random_bytes(). Ese token NUNCA se almacena en claro: la base de datos
-- guarda únicamente su hash SHA-256, que es irreversible.
--
-- El QR físico contiene el valor firmado: <token_hex>.<hmac_sha256_hex>
-- La firma se valida en el servidor con hash_equals() y, si es válida,
-- el token se hashea para buscar la reserva por qr_token_hash.
--
-- IMPORTANTE: el archivo NO incluye USE <base>; la base de destino se elige
-- con el flag -D de mysql o ejecutando el USE manualmente:
--   mysql -u root -p -D sena_almuerzos < migrations/004_qr_tokens.sql

-- ---------------------------------------------------------------------------
-- Paso 1: columna del hash del token (nullable durante la transición)
-- ---------------------------------------------------------------------------
-- Se añade NULLABLE para poder poblar las filas históricas de forma
-- controlada. En el Paso 3 se rellenan y en el Paso 4 se vuelve NOT NULL.
ALTER TABLE `reservas`
    ADD COLUMN `qr_token_hash` VARCHAR(64) NULL
    AFTER `codigo_ficha`;

-- ---------------------------------------------------------------------------
-- Paso 2: índice único para la búsqueda por token
-- ---------------------------------------------------------------------------
-- UNIQUE garantiza que dos reservas nunca compartan token. Además accelerate
-- el SELECT ... FOR UPDATE del canje. MySQL/MariaDB permiten múltiples NULL
-- en columnas UNIQUE, por lo que las filas aún sin hash no chocan entre sí.
ALTER TABLE `reservas`
    ADD UNIQUE KEY `uq_reservas_qr_token_hash` (`qr_token_hash`);

-- ---------------------------------------------------------------------------
-- Paso 3: poblar las reservas preexistentes
-- ---------------------------------------------------------------------------
-- Las reservas históricas no tienen token criptográfico válido. Se les asigna
-- un hash placeholder determinista y único (derivado de su id) para poder
-- aplicar el NOT NULL sin colisiones. Nótese que un placeholder NO es un
-- token válido: nunca podrá superarse la verificación HMAC, por lo que esas
-- fichas solo son canjeables mediante el CÓDIGO DE CONTINGENCIA (#001).
--
-- El SHA2 de CONCAT genera 64 caracteres hexadecimales. Como la columna es
-- VARCHAR(64), se recorta a 48 caracteres y se antepone 'LEGACY' + id (16
-- caracteres) para no exceder el ancho y garantizar unicidad (el id forma
-- parte del valor, así que dos filas nunca pueden coincidir).
UPDATE `reservas`
SET `qr_token_hash` = CONCAT(
        'LEGACY',
        LPAD(`id`, 10, '0'),
        LEFT(SHA2(CONCAT('legacy-token-', `id`, '-', `codigo_ficha`, '-', `fecha`), 256), 48)
    )
WHERE `qr_token_hash` IS NULL;

-- ---------------------------------------------------------------------------
-- Paso 4: volver a NOT NULL (integridad estricta)
-- ---------------------------------------------------------------------------
ALTER TABLE `reservas`
    MODIFY COLUMN `qr_token_hash` VARCHAR(64) NOT NULL;

-- ============================================================================
-- VERIFICACIÓN SUGERIDA
--   DESCRIBE reservas;
--   SELECT id, codigo_ficha, estado, LEFT(qr_token_hash, 16) AS hash FROM reservas;
-- ============================================================================
