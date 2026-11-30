<?php
require_once 'config/seguridad.php';
iniciar_sesion_segura();
require_once 'config/database.php';
require_once 'config/reservas.php';
require_once 'config/auditoria.php';
require_once 'config/qr.php';
require_once 'models/BilleteraModel.php';

// Bypass de simulación exclusivo para tests de concurrencia automatizados.
// SOLO válido en entorno local Y desde loopback; en producción o IP externa se ignora.
$entorno = (string) ($config['app']['entorno'] ?? 'produccion');
$es_loopback_test = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
$es_modo_test = ($entorno === 'local')
    && $es_loopback_test
    && isset($_GET['test'])
    && $_GET['test'] === 'true';

if ($es_modo_test) {
    // Si viene un id de usuario simulado en el test, lo usamos; de lo contrario usuario 1 por defecto
    $id_test = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 1;
    $_SESSION['id_usuario'] = $id_test;
    $_SESSION['usuario_nombre'] = "Aprendiz Test {$id_test}";
} else {
    // En producción o desde IP externa: ignorar por completo test/user_id.
    unset($_GET['test'], $_GET['user_id']);

    // Validar que sea petición POST en flujo regular
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Location: index.php');
        exit;
    }
    csrf_verificar();

    // Validar que el usuario esté autenticado con rol aprendiz
    if (!isset($_SESSION['id_usuario']) || ($_SESSION['rol'] ?? '') !== 'aprendiz') {
        header('Location: login.php');
        exit;
    }
}

$id_usuario = (int)$_SESSION['id_usuario'];
$fecha_hoy  = date('Y-m-d');
$usar_saldo = !$es_modo_test && (($_POST['usar_saldo'] ?? '') === '1');

// ---------------------------------------------------------------------------
// Token QR criptográfico de la ficha
// ---------------------------------------------------------------------------
// Se genera UNA sola vez por petición: 32 bytes aleatorios (64 hex), firmados
// con HMAC-SHA256. Al cliente viaja "token.firma"; en la BD solo el hash.
// Si la clave secreta no está configurada, se aborta con un mensaje claro.
try {
    $qr_token   = qr_generar_token();
    $qr_hash    = qr_hash_token($qr_token);
    $qr_valor   = qr_construir_valor($qr_token);
} catch (RuntimeException $e) {
    error_log('[RESERVA QR ERROR] ' . $e->getMessage());
    if ($es_modo_test) {
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Firma QR no configurada']);
        exit;
    }
    $_SESSION['flash_message'] = [
        'tipo'  => 'error',
        'texto' => 'El servicio de fichas digitales no está disponible en este momento. Contacta a Bienestar al Aprendiz.'
    ];
    header('Location: index.php');
    exit;
}

$max_reintentos = 3;
$intento = 0;

while ($intento < $max_reintentos) {
    $intento++;
    try {
        $pdo->beginTransaction();

        // 0. Liberar fichas vencidas DENTRO de la transacción (antes de verificar cupos)
        //    Garantiza que los cupos liberados por timeout estén disponibles al instante.
        liberar_reservas_vencidas($pdo);

        // 1. Bloquear y verificar si el usuario ya tiene una reserva activa hoy
        $stmt_user = $pdo->prepare("
            SELECT id, codigo_ficha 
            FROM reservas 
            WHERE id_usuario = :id AND fecha = :fecha AND estado != 'liberado' 
            LIMIT 1 
            FOR UPDATE
        ");
        $stmt_user->execute([':id' => $id_usuario, ':fecha' => $fecha_hoy]);
        $reserva_existente = $stmt_user->fetch();

        if ($reserva_existente) {
            $pdo->rollBack();
            if ($es_modo_test) {
                http_response_code(409);
                header('Content-Type: application/json');
                echo json_encode(['error' => 'Ya tienes una ficha activa hoy', 'codigo' => $reserva_existente['codigo_ficha']]);
                exit;
            }
            $_SESSION['flash_message'] = [
                'tipo'  => 'error',
                'texto' => 'Ya tienes una ficha activa para hoy (' . htmlspecialchars($reserva_existente['codigo_ficha'], ENT_QUOTES, 'UTF-8') . ').'
            ];
            header('Location: index.php');
            exit;
        }

        // 2. Asegurar e inicializar la fila de control en cupos_dia para serialización atómica
        $stmt_init = $pdo->prepare("
            INSERT INTO cupos_dia (fecha, ultimo_consecutivo, cupo_maximo) 
            VALUES (:fecha, 0, 100) 
            ON DUPLICATE KEY UPDATE fecha = fecha
        ");
        $stmt_init->execute([':fecha' => $fecha_hoy]);

        // Bloquear la fila de control de hoy (serializa atómicamente a todos los que reservan en esta fecha)
        $stmt_cupos = $pdo->prepare("
            SELECT ultimo_consecutivo, cupo_maximo 
            FROM cupos_dia 
            WHERE fecha = :fecha 
            FOR UPDATE
        ");
        $stmt_cupos->execute([':fecha' => $fecha_hoy]);
        $cupo = $stmt_cupos->fetch();

        $cupo_maximo = (int)($cupo['cupo_maximo'] ?? 100);
        $ultimo_consecutivo = (int)($cupo['ultimo_consecutivo'] ?? 0);

        // Contar reservas activas reales del día (pendiente, pagado, entregado)
        $stmt_activas = $pdo->prepare("
            SELECT COUNT(*) 
            FROM reservas 
            WHERE fecha = :fecha AND estado != 'liberado'
        ");
        $stmt_activas->execute([':fecha' => $fecha_hoy]);
        $reservas_activas = (int)$stmt_activas->fetchColumn();

        if ($reservas_activas >= $cupo_maximo) {
            $pdo->rollBack();
            if ($es_modo_test) {
                http_response_code(410);
                header('Content-Type: application/json');
                echo json_encode(['error' => 'Cupos agotados por hoy']);
                exit;
            }
            $_SESSION['flash_message'] = [
                'tipo'  => 'error',
                'texto' => 'Lo sentimos, los cupos para hoy están agotados.'
            ];
            header('Location: index.php');
            exit;
        }

        // 3. Si el aprendiz eligió saldo, cobrar el almuerzo en esta misma transacción.
        $estado_inicial = 'pendiente';
        $saldo_restante = null;
        if ($usar_saldo) {
            try {
                $saldo_restante = BilleteraModel::descontarSaldoAlmuerzo($pdo, $id_usuario);
                $estado_inicial = 'pagado';
            } catch (RuntimeException $e) {
                $pdo->rollBack();
                error_log('[RESERVA SALDO ERROR] ' . $e->getMessage());
                $_SESSION['flash_message'] = [
                    'tipo' => 'error',
                    'texto' => (int) $e->getCode() === 402
                        ? 'Tu saldo no alcanza para pagar el almuerzo. Recarga tu billetera e inténtalo de nuevo.'
                        : 'No se pudo pagar con saldo. Intenta nuevamente.'
                ];
                header('Location: index.php#billetera');
                exit;
            }
        }

        $nuevo_consecutivo = $ultimo_consecutivo + 1;
        $codigo_ficha = '#' . str_pad($nuevo_consecutivo, 3, '0', STR_PAD_LEFT);

        $stmt_insert = $pdo->prepare("
            INSERT INTO reservas (id_usuario, fecha, estado, codigo_ficha, qr_token_hash) 
            VALUES (:id_usuario, :fecha, :estado, :codigo_ficha, :qr_token_hash)
        ");
        $stmt_insert->execute([
            ':id_usuario'    => $id_usuario,
            ':fecha'         => $fecha_hoy,
            ':estado'        => $estado_inicial,
            ':codigo_ficha'  => $codigo_ficha,
            ':qr_token_hash' => $qr_hash
        ]);
        $id_reserva = (int)$pdo->lastInsertId();

        // 4. Actualizar el último consecutivo en cupos_dia
        $stmt_upd = $pdo->prepare("
            UPDATE cupos_dia 
            SET ultimo_consecutivo = :nuevo 
            WHERE fecha = :fecha
        ");
        $stmt_upd->execute([
            ':nuevo' => $nuevo_consecutivo,
            ':fecha' => $fecha_hoy
        ]);

        // 5. Auditar el pago con saldo y confirmar la transacción atómica.
        if ($usar_saldo) {
            registrar_auditoria(
                $pdo,
                $id_usuario,
                'PAGO_CON_SALDO',
                'Reserva ' . $codigo_ficha . ' pagada con saldo. Saldo restante: $' .
                    number_format((int) $saldo_restante, 0, ',', '.') . ' COP.'
            );
        }
        $pdo->commit();

        // Guardar estado en sesión
        $_SESSION['tiene_ficha']  = true;
        $_SESSION['id_reserva']   = $id_reserva;
        $_SESSION['codigo_ficha'] = $codigo_ficha;
        // Valor firmado que se codifica en el QR (solo vive en la sesión)
        $_SESSION['qr_token']     = $qr_valor;
        $_SESSION['qr_reserva_id'] = $id_reserva;

        // Auditoría: reserva creada (después del commit para no alterar la transacción)
        registrar_auditoria(
            $pdo,
            $id_usuario,
            'RESERVA',
            'Reserva ' . $codigo_ficha . ' creada para ' . $fecha_hoy
        );

        if ($es_modo_test) {
            header('Content-Type: application/json');
            echo json_encode([
                'success'      => true,
                'codigo_ficha' => $codigo_ficha,
                'id_reserva'   => $id_reserva,
                'consecutivo'  => $nuevo_consecutivo,
                'qr_valor'     => $qr_valor
            ]);
            exit;
        }

        if ($usar_saldo) {
            $_SESSION['flash_message'] = [
                'tipo' => 'exito',
                'texto' => 'Pago con saldo realizado. Saldo restante: $' .
                    number_format((int) $saldo_restante, 0, ',', '.') . ' COP.',
            ];
        }

        header('Location: ' . ($usar_saldo ? 'index.php#billetera' : 'pago_efectivo.php'));
        exit;

    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $error_code = (int)($e->errorInfo[1] ?? $e->getCode());

        // Manejo de Deadlock (1213) o Lock Timeout (1205): reintentar hasta 3 veces
        if (in_array($error_code, [1213, 1205]) && $intento < $max_reintentos) {
            usleep(rand(50000, 150000)); // Espera exponencial con jitter (50ms - 150ms)
            continue;
        }

        // Violación de clave única (1062): intento duplicado bloqueado por el índice UNIQUE
        if ($error_code === 1062) {
            if ($es_modo_test) {
                http_response_code(409);
                header('Content-Type: application/json');
                echo json_encode(['error' => 'Ya tienes una reserva activa registrada']);
                exit;
            }
            $_SESSION['flash_message'] = [
                'tipo'  => 'error',
                'texto' => 'Ya tienes una ficha activa registrada para hoy.'
            ];
            header('Location: index.php');
            exit;
        }

        // Registro de error genérico en log del servidor
        error_log("[RESERVA ERROR] " . $e->getMessage());

        if ($es_modo_test) {
            http_response_code(500);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Error de base de datos en reserva']);
            exit;
        }

        $_SESSION['flash_message'] = [
            'tipo'  => 'error',
            'texto' => 'Ocurrió un error al procesar tu reserva. Intente nuevamente.'
        ];
        header('Location: index.php');
        exit;
    }
}
