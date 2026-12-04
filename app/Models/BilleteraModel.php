<?php
declare(strict_types=1);

// BILLETERA INTERNA: saldo a favor, recargas y cobro atómico del almuerzo.
// Todas las operaciones monetarias usan PDO, prepared statements y FOR UPDATE.

require_once __DIR__ . '/../../config/auditoria.php';

final class BilleteraModel
{
    public const MONTO_MINIMO = 2000;
    public const MONTO_MAXIMO = 100000;
    public const PASO_MONTO = 1000;
    public const MAX_PENDIENTES = 3;
    public const COSTO_ALMUERZO = 2000;
    public const MAX_COMPROBANTE_BYTES = 2 * 1024 * 1024;

    /** @throws InvalidArgumentException */
    public static function validarMonto(int $monto_cop): void
    {
        if ($monto_cop < self::MONTO_MINIMO || $monto_cop > self::MONTO_MAXIMO) {
            throw new InvalidArgumentException(
                'El monto debe estar entre $2.000 y $100.000 COP.'
            );
        }
        if ($monto_cop % self::PASO_MONTO !== 0) {
            throw new InvalidArgumentException('El monto debe ser múltiplo de $1.000 COP.');
        }
    }

    /** @throws InvalidArgumentException */
    public static function validarMetodo(string $metodo): void
    {
        if (!in_array($metodo, ['nequi', 'efectivo'], true)) {
            throw new InvalidArgumentException('El método de recarga no es válido.');
        }
    }

    /**
     * Solo acepta la ruta relativa generada por solicitar_recarga.php.
     * Rechaza rutas absolutas, '..', separadores inesperados y extensiones
     * que no correspondan a una imagen permitida.
     *
     * @throws InvalidArgumentException
     */
    public static function validarComprobanteRuta(?string $comprobante_ruta): ?string
    {
        if ($comprobante_ruta === null || trim($comprobante_ruta) === '') {
            return null;
        }
        $comprobante_ruta = str_replace('\\', '/', trim($comprobante_ruta));
        if (preg_match('#^comprobantes/[a-f0-9]{32}\.(jpg|png|webp)$#', $comprobante_ruta) !== 1) {
            throw new InvalidArgumentException('La ruta del comprobante no es válida.');
        }
        return $comprobante_ruta;
    }

    /** @throws InvalidArgumentException */
    public static function validarAccion(string $accion): void
    {
        if (!in_array($accion, ['aprobar', 'rechazar'], true)) {
            throw new InvalidArgumentException('La acción solicitada no es válida.');
        }
    }

    /** @throws RuntimeException */
    public static function validarEstadoPendiente(string $estado): void
    {
        if ($estado !== 'pendiente') {
            throw new RuntimeException('La recarga ya fue procesada.', 409);
        }
    }

    /** @throws InvalidArgumentException|RuntimeException */
    public static function validarSaldoSuficiente(int $saldo_cop, int $costo_cop = self::COSTO_ALMUERZO): void
    {
        if ($costo_cop <= 0) {
            throw new InvalidArgumentException('El costo del almuerzo debe ser mayor que cero.');
        }
        if ($saldo_cop < $costo_cop) {
            throw new RuntimeException('Saldo insuficiente para pagar el almuerzo.', 402);
        }
    }

    /** @throws RuntimeException */
    public static function calcularSaldoTrasConsumo(int $saldo_cop, int $costo_cop = self::COSTO_ALMUERZO): int
    {
        self::validarSaldoSuficiente($saldo_cop, $costo_cop);
        return $saldo_cop - $costo_cop;
    }

    public static function tieneRecargaPendiente(PDO $pdo, int $usuario_id): bool
    {
        $stmt = $pdo->prepare(
            "SELECT 1 FROM recargas_saldo WHERE usuario_id = :usuario_id AND estado = 'pendiente' LIMIT 1"
        );
        $stmt->execute([':usuario_id' => $usuario_id]);
        return $stmt->fetchColumn() !== false;
    }

    public static function obtenerSaldo(PDO $pdo, int $usuario_id): int
    {
        $stmt = $pdo->prepare('SELECT saldo_cop FROM usuarios WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $usuario_id]);
        $saldo = $stmt->fetchColumn();
        return $saldo === false ? 0 : (int) $saldo;
    }

    /**
     * Valida un hash SHA-256 hex (64 chars) o null.
     *
     * @throws InvalidArgumentException
     */
    public static function validarComprobanteHash(?string $comprobante_hash): ?string
    {
        if ($comprobante_hash === null || trim($comprobante_hash) === '') {
            return null;
        }
        $comprobante_hash = strtolower(trim($comprobante_hash));
        if (preg_match('/^[a-f0-9]{64}$/', $comprobante_hash) !== 1) {
            throw new RuntimeException('El hash del comprobante no es válido.', 400);
        }
        return $comprobante_hash;
    }

    /**
     * Crea una solicitud pendiente. Bloquea la fila del usuario para que dos
     * solicitudes simultáneas no superen el máximo de 3 pendientes.
     *
     * @throws InvalidArgumentException|RuntimeException
     */
    public static function solicitarRecarga(
        PDO $pdo,
        int $usuario_id,
        int $monto_cop,
        string $metodo,
        ?string $referencia,
        ?string $comprobante_ruta = null,
        ?string $comprobante_hash = null
    ): int {
        $metodo = strtolower(trim($metodo));
        self::validarMonto($monto_cop);
        self::validarMetodo($metodo);

        $referencia = $referencia !== null ? trim($referencia) : null;
        if ($referencia === '') {
            $referencia = null;
        }
        if ($referencia !== null && mb_strlen($referencia) > 100) {
            throw new InvalidArgumentException('La referencia no puede superar 100 caracteres.');
        }
        $comprobante_ruta = self::validarComprobanteRuta($comprobante_ruta);
        $comprobante_hash = self::validarComprobanteHash($comprobante_hash);

        try {
            $pdo->beginTransaction();

            $stmt_usuario = $pdo->prepare('SELECT id FROM usuarios WHERE id = :id LIMIT 1 FOR UPDATE');
            $stmt_usuario->execute([':id' => $usuario_id]);
            if ($stmt_usuario->fetchColumn() === false) {
                throw new RuntimeException('El usuario no existe.', 404);
            }

            $stmt_pendientes = $pdo->prepare(
                "SELECT COUNT(*) FROM recargas_saldo WHERE usuario_id = :id AND estado = 'pendiente'"
            );
            $stmt_pendientes->execute([':id' => $usuario_id]);
            if ((int) $stmt_pendientes->fetchColumn() >= self::MAX_PENDIENTES) {
                throw new RuntimeException('Tienes 3 solicitudes pendientes. Espera a que sean revisadas.', 429);
            }

            if ($comprobante_hash !== null) {
                $stmt_hash = $pdo->prepare(
                    "SELECT id FROM recargas_saldo WHERE comprobante_hash = :hash AND estado IN ('pendiente', 'aprobada') LIMIT 1"
                );
                $stmt_hash->execute([':hash' => $comprobante_hash]);
                if ($stmt_hash->fetchColumn() !== false) {
                    throw new RuntimeException('Este comprobante ya fue utilizado en otra solicitud de recarga.', 409);
                }
            }

            $stmt_insert = $pdo->prepare(
                'INSERT INTO recargas_saldo (usuario_id, monto_cop, metodo, referencia, comprobante_ruta, comprobante_hash) ' .
                'VALUES (:usuario_id, :monto_cop, :metodo, :referencia, :comprobante_ruta, :comprobante_hash)'
            );
            $stmt_insert->execute([
                ':usuario_id' => $usuario_id,
                ':monto_cop' => $monto_cop,
                ':metodo' => $metodo,
                ':referencia' => $referencia,
                ':comprobante_ruta' => $comprobante_ruta,
                ':comprobante_hash' => $comprobante_hash,
            ]);

            $recarga_id = (int) $pdo->lastInsertId();
            $pdo->commit();
            return $recarga_id;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof InvalidArgumentException) {
                throw $e;
            }
            $codigo = (int) $e->getCode();
            if (in_array($codigo, [404, 409, 422, 429], true)) {
                throw $e;
            }
            error_log('[BILLETERA SOLICITAR ERROR] ' . $e->getMessage());
            throw new RuntimeException('No se pudo registrar la solicitud de recarga.', 500, $e);
        }
    }

    public static function listarRecargasPendientes(PDO $pdo, int $limite = 50): array
    {
        $limite = max(1, min(100, $limite));
        $stmt = $pdo->prepare(
            'SELECT r.id, r.usuario_id, r.monto_cop, r.metodo, r.referencia, r.comprobante_ruta, ' .
            'r.estado, r.creado_en, r.aprobado_por, r.procesado_en, ' .
            'u.nombre_completo, u.documento, u.saldo_cop, ua.nombre_completo AS aprobador_nombre ' .
            'FROM recargas_saldo r ' .
            'INNER JOIN usuarios u ON u.id = r.usuario_id ' .
            'LEFT JOIN usuarios ua ON ua.id = r.aprobado_por ' .
            "WHERE r.estado = 'pendiente' " .
            "   OR (r.estado IN ('aprobada','rechazada') AND r.procesado_en >= DATE_SUB(NOW(), INTERVAL 7 DAY)) " .
            'ORDER BY (r.estado = \'pendiente\') DESC, r.creado_en DESC ' .
            'LIMIT :limite'
        );
        $stmt->bindValue(':limite', $limite, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function procesarRecarga(PDO $pdo, int $recarga_id, int $admin_id, string $accion): array
    {
        $accion = strtolower(trim($accion));
        self::validarAccion($accion);

        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare(
                'SELECT id, usuario_id, monto_cop, estado FROM recargas_saldo WHERE id = :id LIMIT 1 FOR UPDATE'
            );
            $stmt->execute([':id' => $recarga_id]);
            $recarga = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$recarga) {
                throw new RuntimeException('La recarga no existe.', 404);
            }
            self::validarEstadoPendiente((string) $recarga['estado']);
            $usuario_id = (int) $recarga['usuario_id'];
            $monto_cop = (int) $recarga['monto_cop'];
            if ($accion === 'aprobar') {
                self::validarMonto($monto_cop);
            }
            $stmt = $pdo->prepare('SELECT saldo_cop FROM usuarios WHERE id = :id LIMIT 1 FOR UPDATE');
            $stmt->execute([':id' => $usuario_id]);
            $saldo_actual = $stmt->fetchColumn();
            if ($saldo_actual === false) {
                throw new RuntimeException('El usuario de la recarga no existe.', 404);
            }
            $nuevo_estado = $accion === 'aprobar' ? 'aprobada' : 'rechazada';
            $nuevo_saldo = (int) $saldo_actual;
            if ($accion === 'aprobar') {
                $nuevo_saldo += $monto_cop;
                $sql_saldo = 'UPDATE usuarios SET saldo_cop = :nuevo_saldo WHERE id = :id';
                $stmt = $pdo->prepare($sql_saldo);
                $stmt->execute([':nuevo_saldo' => $nuevo_saldo, ':id' => $usuario_id]);
                if ($stmt->rowCount() !== 1) {
                    throw new RuntimeException('No se pudo acreditar el saldo.', 409);
                }
            }
            $stmt = $pdo->prepare('UPDATE recargas_saldo SET estado = :estado, aprobado_por = :admin_id, procesado_en = NOW() WHERE id = :id AND estado = :pendiente');
            $stmt->execute([':estado' => $nuevo_estado, ':admin_id' => $admin_id, ':id' => $recarga_id, ':pendiente' => 'pendiente']);
            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('La recarga ya fue procesada.', 409);
            }
            $evento = $accion === 'aprobar' ? 'RECARGA_APROBADA' : 'RECARGA_RECHAZADA';
            $detalle = 'Recarga #' . $recarga_id . ' ' . $nuevo_estado . ' para usuario #' . $usuario_id .
                '. Monto: $' . number_format($monto_cop, 0, ',', '.') . ' COP. Administrador: #' . $admin_id . '.';
            registrar_auditoria($pdo, $admin_id, $evento, $detalle);
            $pdo->commit();

            return [
                'recarga_id' => $recarga_id,
                'usuario_id' => $usuario_id,
                'monto_cop' => $monto_cop,
                'estado' => $nuevo_estado,
                'saldo_cop' => $nuevo_saldo,
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($e instanceof InvalidArgumentException) {
                throw $e;
            }
            $codigo = (int) $e->getCode();
            if (in_array($codigo, [402, 404, 409, 422, 429], true)) {
                throw $e;
            }
            error_log('[BILLETERA PROCESAR ERROR] ' . $e->getMessage());
            throw new RuntimeException('No se pudo procesar la recarga.', 500, $e);
        }
    }

    public static function listarHistorialUsuario(PDO $pdo, int $usuario_id, int $limite = 10): array
    {
        $limite = max(1, min(50, $limite));
        $stmt = $pdo->prepare(
            'SELECT id, monto_cop, metodo, referencia, comprobante_ruta, estado, creado_en, procesado_en ' .
            'FROM recargas_saldo WHERE usuario_id = :usuario_id ORDER BY id DESC LIMIT :limite'
        );
        $stmt->bindValue(':usuario_id', $usuario_id, PDO::PARAM_INT);
        $stmt->bindValue(':limite', $limite, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Descuenta el almuerzo dentro de la transacción de reserva del llamador.
     * No abre ni cierra transacción para que cupo, saldo y reserva sean atómicos.
     *
     * @throws InvalidArgumentException|LogicException|RuntimeException
     */
    public static function descontarSaldoAlmuerzo(PDO $pdo, int $usuario_id, int $costo_cop = self::COSTO_ALMUERZO): int
    {
        if (!$pdo->inTransaction()) {
            throw new LogicException('El descuento de saldo requiere una transacción activa.');
        }
        if ($costo_cop <= 0) {
            throw new InvalidArgumentException('El costo del almuerzo debe ser mayor que cero.');
        }
        $stmt = $pdo->prepare('SELECT saldo_cop FROM usuarios WHERE id = :id LIMIT 1 FOR UPDATE');
        $stmt->execute([':id' => $usuario_id]);
        $saldo_actual = $stmt->fetchColumn();
        if ($saldo_actual === false) {
            throw new RuntimeException('El usuario no existe.', 404);
        }
        $saldo_actual_int = (int) $saldo_actual;
        if ($saldo_actual_int < $costo_cop && self::tieneRecargaPendiente($pdo, $usuario_id)) {
            throw new RuntimeException(
                'Tienes una recarga en proceso. Espera a que sea aprobada para pagar con saldo.',
                400
            );
        }
        $nuevo_saldo = self::calcularSaldoTrasConsumo($saldo_actual_int, $costo_cop);
        $stmt = $pdo->prepare('UPDATE usuarios SET saldo_cop = :nuevo_saldo WHERE id = :id AND saldo_cop >= :costo');
        $stmt->execute([':nuevo_saldo' => $nuevo_saldo, ':id' => $usuario_id, ':costo' => $costo_cop]);
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('No se pudo descontar el saldo.', 409);
        }
        return $nuevo_saldo;
    }
}
