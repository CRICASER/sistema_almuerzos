<?php
declare(strict_types=1);

/**
 * models/ReservaModel.php
 *
 * Capa de persistencia para reservas. Implementa métodos atómicos
 * con SELECT ... FOR UPDATE para preservar integridad en concurrencia.
 *
 * Requiere que $pdo (PDO) sea provisto por config/database.php cuando se use.
 */

require_once __DIR__ . '/../../config/seguridad.php';
require_once __DIR__ . '/../../config/qr.php';
require_once __DIR__ . '/../../config/reservas.php';
require_once __DIR__ . '/../../config/auditoria.php';
require_once __DIR__ . '/BilleteraModel.php';

if (!defined('CUPO_DIARIO_DEFAULT')) {
    $envCupo = $_ENV['CUPO_DIARIO_DEFAULT'] ?? getenv('CUPO_DIARIO_DEFAULT');
    define('CUPO_DIARIO_DEFAULT', max(1, (int) ($envCupo !== false && $envCupo !== null && $envCupo !== '' ? $envCupo : 100)));
}

class ReservaModel
{
    public const MAX_INTENTOS_DEADLOCK = 3;

    /**
     * Obtiene la reserva activa del usuario para la fecha indicada (si existe).
     *
     * @param PDO $pdo
     * @param int $idUsuario
     * @param string $fecha Formato 'YYYY-MM-DD'
     * @return array|null
     * @throws Exception on DB error
     */
    public static function obtenerReservaActivaHoy(PDO $pdo, int $idUsuario, string $fecha): ?array
    {
        try {
            $sql = "
                SELECT id, id_usuario, fecha, estado, consecutivo, qr_token_hash, created_at
                FROM reservas
                WHERE id_usuario = :id_usuario AND fecha = :fecha AND estado != 'cancelado'
                ORDER BY id DESC
                LIMIT 1
            ";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([':id_usuario' => $idUsuario, ':fecha' => $fecha]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ?: null;
        } catch (Throwable $e) {
            throw new Exception('Error al consultar reserva activa: ' . $e->getMessage(), 500, $e);
        }
    }

    /**
     * Crea una reserva de forma transaccional (serializable por fila de cupos).
     *
     * Reintenta hasta MAX_INTENTOS_DEADLOCK veces cuando InnoDB aborta por
     * deadlock (1213 / SQLSTATE 40001), con espera progresiva. El intento real
     * vive en crearReservaTransaccionalIntento().
     *
     * @param PDO $pdo
     * @param int $idUsuario
     * @param string $fecha YYYY-MM-DD
     * @param string $qrTokenHash SHA-256 hex string (64). Se acepta por compatibilidad de firma;
     *                            el modelo genera su propio token/valor firmado internamente.
     * @param bool $usarSaldo Si true, cobra $2.000 del saldo dentro de la misma transacción.
     * @return array Datos de la reserva creada
     * @throws Exception (402 saldo insuficiente, 409 conflicto, 503 deadlock agotado, 500 otro)
     */
    public static function crearReservaTransaccional(PDO $pdo, int $idUsuario, string $fecha, string $qrTokenHash, bool $usarSaldo = false): array
    {
        $intento = 0;
        while (true) {
            $intento++;
            try {
                return self::crearReservaTransaccionalIntento($pdo, $idUsuario, $fecha, $qrTokenHash, $usarSaldo);
            } catch (Throwable $e) {
                $esDeadlock = self::esDeadlock($e);
                if ($intento < self::MAX_INTENTOS_DEADLOCK && $esDeadlock) {
                    error_log('[RESERVA DEADLOCK RETRY] intento ' . $intento . ' de ' . self::MAX_INTENTOS_DEADLOCK . ': ' . $e->getMessage());
                    usleep($intento * 50000);
                    continue;
                }
                if ($esDeadlock) {
                    error_log('[RESERVA DEADLOCK AGOTADO] ' . $e->getMessage());
                    throw new Exception('El sistema está recibiendo muchas solicitudes al mismo tiempo. Intenta de nuevo en unos segundos.', 503, $e);
                }
                throw $e;
            }
        }
    }

    /**
     * Recorre la cadena de excepciones para detectar un deadlock de InnoDB.
     */
    private static function esDeadlock(Throwable $e): bool
    {
        $actual = $e;
        $profundidad = 0;
        while ($actual !== null && $profundidad < 10) {
            $codigo = (string) $actual->getCode();
            $driverCode = ($actual instanceof PDOException) ? (int) ($actual->errorInfo[1] ?? 0) : 0;
            $mensaje = $actual->getMessage();
            if ($codigo === '40001'
                || $driverCode === 1213
                || stripos($mensaje, 'Deadlock found') !== false
                || stripos($mensaje, 'Serialization failure') !== false) {
                return true;
            }
            $actual = $actual->getPrevious();
            $profundidad++;
        }
        return false;
    }

    /**
     * Detecta la violación del UNIQUE de reserva activa, sin confundirla con
     * otros índices únicos (código de ficha o token QR).
     */
    private static function esViolacionUnicoReservaActiva(Throwable $e): bool
    {
        $actual = $e;
        $profundidad = 0;
        while ($actual !== null && $profundidad < 10) {
            if ($actual instanceof PDOException
                && (string) $actual->getCode() === '23000'
                && (int) ($actual->errorInfo[1] ?? 0) === 1062) {
                $mensaje = $actual->getMessage();
                if (stripos($mensaje, 'uq_reservas_fecha_usuario_activa') !== false
                    || stripos($mensaje, 'uq_reservas_usuario_activa_dia') !== false) {
                    return true;
                }
            }
            $actual = $actual->getPrevious();
            $profundidad++;
        }
        return false;
    }

    /**
     * Un intento transaccional de creación de reserva.
     *
     * @throws Exception
     */
    private static function crearReservaTransaccionalIntento(PDO $pdo, int $idUsuario, string $fecha, string $qrTokenHash, bool $usarSaldo = false): array
    {
        try {
            $pdo->beginTransaction();

            // 0) Liberar fichas vencidas dentro de la transacción para exponer cupos al instante.
            liberar_reservas_vencidas($pdo);

            // 1) Verificar si el usuario ya tiene reserva activa HOY (DENTRO de la transacción).
            $stmtUser = $pdo->prepare("
                SELECT id, codigo_ficha
                FROM reservas
                WHERE id_usuario = :id AND fecha = :fecha AND estado != 'liberado'
                LIMIT 1
                FOR UPDATE
            ");
            $stmtUser->execute([':id' => $idUsuario, ':fecha' => $fecha]);
            $reservaExistente = $stmtUser->fetch(PDO::FETCH_ASSOC);
            if ($reservaExistente) {
                $pdo->rollBack();
                throw new Exception('Ya tienes una reserva activa para hoy', 409);
            }

            // 2) Asegurar fila de cupos_dia para la fecha (cupo por defecto configurable).
            $cupoDefecto = (int) CUPO_DIARIO_DEFAULT;
            try {
                $stmtInit = $pdo->prepare("
                    INSERT INTO cupos_dia (fecha, ultimo_consecutivo, cupo_maximo)
                    VALUES (:fecha, 0, :cupo)
                    ON DUPLICATE KEY UPDATE fecha = fecha
                ");
                $stmtInit->execute([':fecha' => $fecha, ':cupo' => $cupoDefecto]);
            } catch (PDOException $e) {
                $stmtInit = $pdo->prepare("
                    INSERT INTO cupos_dia (fecha, ultimo_consecutivo, cupos_disponibles)
                    VALUES (:fecha, 0, :cupo)
                    ON DUPLICATE KEY UPDATE fecha = fecha
                ");
                $stmtInit->execute([':fecha' => $fecha, ':cupo' => $cupoDefecto]);
            }

            // 3) Bloquear fila de cupos_dia (FOR UPDATE) - serializa reservas del día.
            $stmt = $pdo->prepare("
                SELECT *
                FROM cupos_dia
                WHERE fecha = :fecha
                LIMIT 1
                FOR UPDATE
            ");
            $stmt->execute([':fecha' => $fecha]);
            $fila = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$fila) {
                $pdo->rollBack();
                throw new Exception('Error inicializando control de cupos', 500);
            }

            $cupoMaximo = (int) ($fila['cupo_maximo'] ?? $fila['cupos_disponibles'] ?? $cupoDefecto);
            $ultimoConsecutivo = (int) ($fila['ultimo_consecutivo'] ?? 0);

            // 4) Contar reservas activas reales del día.
            $stmtActivas = $pdo->prepare("
                SELECT COUNT(*)
                FROM reservas
                WHERE fecha = :fecha AND estado != 'liberado'
            ");
            $stmtActivas->execute([':fecha' => $fecha]);
            $reservasActivas = (int) $stmtActivas->fetchColumn();
            if ($reservasActivas >= $cupoMaximo) {
                $pdo->rollBack();
                throw new Exception('Cupos agotados para la fecha indicada', 409);
            }

            // 5) Cobro atómico con saldo (si aplica).
            $saldoRestante = null;
            $estado = 'pendiente';
            if ($usarSaldo) {
                $saldoRestante = BilleteraModel::descontarSaldoAlmuerzo($pdo, $idUsuario);
                $estado = 'pagado';
            }

            // 6) Generar QR criptográfico dentro de la transacción de negocio.
            $qrToken = qr_generar_token();
            $qrValor = qr_construir_valor($qrToken);
            $qrHash  = qr_hash_token($qrToken);

            $nuevoConsecutivo = $ultimoConsecutivo + 1;
            $codigoFicha = '#' . str_pad((string) $nuevoConsecutivo, 3, '0', STR_PAD_LEFT);
            $now = date('Y-m-d H:i:s');

            // 7) Insertar reserva (con fallback para esquemas sin usar_saldo/consecutivo/codigo_ficha/created_at).
            try {
                $stmtIns = $pdo->prepare("
                    INSERT INTO reservas (id_usuario, fecha, estado, consecutivo, codigo_ficha, qr_token_hash, usar_saldo, created_at)
                    VALUES (:id_usuario, :fecha, :estado, :consecutivo, :codigo_ficha, :qr_token_hash, :usar_saldo, :created_at)
                ");
                $stmtIns->execute([
                    ':id_usuario' => $idUsuario,
                    ':fecha' => $fecha,
                    ':estado' => $estado,
                    ':consecutivo' => $nuevoConsecutivo,
                    ':codigo_ficha' => $codigoFicha,
                    ':qr_token_hash' => $qrHash,
                    ':usar_saldo' => $usarSaldo ? 1 : 0,
                    ':created_at' => $now,
                ]);
            } catch (PDOException $e) {
                try {
                    $stmtIns = $pdo->prepare("
                        INSERT INTO reservas (id_usuario, fecha, estado, consecutivo, codigo_ficha, qr_token_hash, created_at)
                        VALUES (:id_usuario, :fecha, :estado, :consecutivo, :codigo_ficha, :qr_token_hash, :created_at)
                    ");
                    $stmtIns->execute([
                        ':id_usuario' => $idUsuario,
                        ':fecha' => $fecha,
                        ':estado' => $estado,
                        ':consecutivo' => $nuevoConsecutivo,
                        ':codigo_ficha' => $codigoFicha,
                        ':qr_token_hash' => $qrHash,
                        ':created_at' => $now,
                    ]);
                } catch (PDOException $e2) {
                    $stmtIns = $pdo->prepare("
                        INSERT INTO reservas (id_usuario, fecha, estado, qr_token_hash)
                        VALUES (:id_usuario, :fecha, :estado, :qr_token_hash)
                    ");
                    $stmtIns->execute([
                        ':id_usuario' => $idUsuario,
                        ':fecha' => $fecha,
                        ':estado' => $estado,
                        ':qr_token_hash' => $qrHash,
                    ]);
                }
            }

            $idReserva = (int) $pdo->lastInsertId();

            // 8) Actualizar consecutivo en cupos_dia.
            $stmtUpd = $pdo->prepare("UPDATE cupos_dia SET ultimo_consecutivo = :nuevo WHERE fecha = :fecha");
            $stmtUpd->execute([':nuevo' => $nuevoConsecutivo, ':fecha' => $fecha]);

            if ($usarSaldo) {
                registrar_auditoria(
                    $pdo,
                    $idUsuario,
                    'PAGO_CON_SALDO',
                    'Reserva ' . $codigoFicha . ' pagada con saldo. Saldo restante: $' .
                        number_format((int) $saldoRestante, 0, ',', '.') . ' COP.'
                );
            }

            $pdo->commit();

            return [
                'id' => $idReserva,
                'id_usuario' => $idUsuario,
                'fecha' => $fecha,
                'estado' => $estado,
                'consecutivo' => $nuevoConsecutivo,
                'codigo_ficha' => $codigoFicha,
                'qr_token_hash' => $qrHash,
                'qr_token' => $qrValor,
                'created_at' => $now,
                'pago_con_saldo' => $usarSaldo,
                'saldo_restante' => $saldoRestante,
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $code = (int) $e->getCode();
            if (in_array($code, [400, 402, 409, 422], true)) {
                throw new Exception($e->getMessage(), $code, $e);
            }
            if (self::esViolacionUnicoReservaActiva($e)) {
                error_log('[RESERVA UNIQUE ACTIVA] ' . $e->getMessage());
                throw new Exception('Ya tienes una reserva activa para hoy', 409, $e);
            }
            error_log('[RESERVA MODEL ERROR] ' . $e->getMessage());
            throw new Exception('Error creando la reserva.', 500, $e);
        }
    }

    /**
     * Canjea (entrega) una reserva identificada por qr_token_hash de forma transaccional.
     *
     * - Bloquea la fila de reservas con FOR UPDATE
     * - Valida estado 'pagado'
     * - Actualiza a 'entregado' y registra auditoría
     *
     * @param PDO $pdo
     * @param string $qrTokenHash SHA-256 hex
     * @param int $idOperador
     * @return array Resultado del canje
     * @throws Exception (404 not found, 409 already delivered, 422 invalid state, 500 other)
     */
    public static function canjearQRTransaccional(PDO $pdo, string $qrTokenHash, int $idOperador): array
    {
        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare("
                SELECT id, id_usuario, fecha, estado, consecutivo
                FROM reservas
                WHERE qr_token_hash = :hash
                LIMIT 1
                FOR UPDATE
            ");
            $stmt->execute([':hash' => $qrTokenHash]);
            $reserva = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$reserva) {
                $pdo->rollBack();
                throw new Exception('QR Inválido o Expirado', 404);
            }

            $estado = (string)$reserva['estado'];

            if ($estado === 'entregado') {
                $pdo->rollBack();
                throw new Exception('Esta reserva ya fue entregada', 409);
            }

            if ($estado !== 'pagado') {
                $pdo->rollBack();
                throw new Exception('La reserva no está en estado pagado', 422);
            }

            // Actualizar estado a 'entregado'
            $stmtUpd = $pdo->prepare("
                UPDATE reservas
                SET estado = 'entregado'
                WHERE id = :id
            ");
            $stmtUpd->execute([':id' => $reserva['id']]);

            // Registrar auditoría
            $stmtAud = $pdo->prepare("
                INSERT INTO auditoria (id_usuario, id_reserva, id_operador, accion, fecha_hora)
                VALUES (:id_usuario, :id_reserva, :id_operador, :accion, :fecha_hora)
            ");
            $now = (new DateTime())->format('Y-m-d H:i:s');
            $stmtAud->execute([
                ':id_usuario' => (int) $reserva['id_usuario'],
                ':id_reserva' => $reserva['id'],
                ':id_operador' => $idOperador,
                ':accion' => 'QR_CANJEADO',
                ':fecha_hora' => $now,
            ]);

            $pdo->commit();

            return [
                'reservaId' => (int)$reserva['id'],
                'id_usuario' => (int)$reserva['id_usuario'],
                'consecutivo' => isset($reserva['consecutivo']) ? (int)$reserva['consecutivo'] : 0,
                'nuevoEstado' => 'entregado',
                'timestamp' => $now,
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $code = (int)$e->getCode();
            if (in_array($code, [404, 409, 422], true)) {
                throw new Exception($e->getMessage(), $code, $e);
            }
            throw new Exception('Error al canjear reserva: ' . $e->getMessage(), 500, $e);
        }
    }
}
