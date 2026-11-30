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

require_once __DIR__ . '/../config/seguridad.php';
require_once __DIR__ . '/../config/qr.php';
require_once __DIR__ . '/BilleteraModel.php';

class ReservaModel
{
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
     * Requisitos adicionales: dentro de la transacción se verifica si el usuario
     * ya tiene una reserva activa hoy; si existe, se aborta con código 409 y
     * mensaje exacto "Ya tienes una reserva activa para hoy".
     *
     * @param PDO $pdo
     * @param int $idUsuario
     * @param string $fecha YYYY-MM-DD
     * @param string $qrTokenHash SHA-256 hex string (64)
     * @param bool $usarSaldo Si true, cobra $2.000 del saldo dentro de la misma transacción.
     * @return array Datos de la reserva creada
     * @throws Exception (402 saldo insuficiente, 409 conflicto, 500 otro)
     */
    public static function crearReservaTransaccional(PDO $pdo, int $idUsuario, string $fecha, string $qrTokenHash, bool $usarSaldo = false): array
    {
        try {
            $pdo->beginTransaction();

            // 0) Verificar si el usuario ya tiene reserva activa HOY (DENTRO de la transacción)
            $reservaExistente = self::obtenerReservaActivaHoy($pdo, $idUsuario, $fecha);
            if ($reservaExistente !== null) {
                // Abortamos con mensaje y código exacto requerido
                $pdo->rollBack();
                throw new Exception('Ya tienes una reserva activa para hoy', 409);
            }

            // 1) Asegurar fila de cupos_dia existe para la fecha (insert on duplicate)
            $stmtInit = $pdo->prepare("
                INSERT INTO cupos_dia (fecha, cupos_disponibles, ultimo_consecutivo)
                VALUES (:fecha, 100, 0)
                ON DUPLICATE KEY UPDATE fecha = VALUES(fecha)
            ");
            $stmtInit->execute([':fecha' => $fecha]);

            // 2) Bloquear fila de cupos_dia para fecha (FOR UPDATE)
            $stmt = $pdo->prepare("
                SELECT id, cupos_disponibles, ultimo_consecutivo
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

            $cuposDisponibles = (int)$fila['cupos_disponibles'];
            $ultimoConsecutivo = (int)$fila['ultimo_consecutivo'];

            if ($cuposDisponibles <= 0) {
                $pdo->rollBack();
                throw new Exception('Cupos agotados para la fecha indicada', 409);
            }

            $saldoRestante = null;
            if ($usarSaldo) {
                $saldoRestante = BilleteraModel::descontarSaldoAlmuerzo($pdo, $idUsuario);
            }

            $nuevoConsecutivo = $ultimoConsecutivo + 1;
            $nuevosCupos = $cuposDisponibles - 1;
            $codigoFicha = '#' . str_pad((string) $nuevoConsecutivo, 3, '0', STR_PAD_LEFT);

            // 3) Actualizar fila de cupos_dia
            $stmtUpd = $pdo->prepare("
                UPDATE cupos_dia
                SET ultimo_consecutivo = :nuevo_consecutivo, cupos_disponibles = :cupos_disponibles
                WHERE id = :id
            ");
            $stmtUpd->execute([
                ':nuevo_consecutivo' => $nuevoConsecutivo,
                ':cupos_disponibles' => $nuevosCupos,
                ':id' => $fila['id'],
            ]);

            // 4) Insertar reserva: 'pagado' solo si se descontó saldo; de lo contrario 'pendiente'
            // hasta que Administración/Cocina confirme el pago en caja.
            $estado = $usarSaldo ? 'pagado' : 'pendiente';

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
                ':qr_token_hash' => $qrTokenHash,
                ':created_at' => $now,
            ]);

            $idReserva = (int)$pdo->lastInsertId();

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
                'qr_token_hash' => $qrTokenHash,
                'created_at' => $now,
                'pago_con_saldo' => $usarSaldo,
                'saldo_restante' => $saldoRestante,
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $code = (int)$e->getCode();
            if (in_array($code, [402, 409, 422], true)) {
                throw new Exception($e->getMessage(), $code, $e);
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

