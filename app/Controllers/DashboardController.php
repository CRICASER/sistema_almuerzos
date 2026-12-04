<?php
declare(strict_types=1);

if (!defined('BASE_PATH')) {
    http_response_code(404);
    exit;
}

require_once BASE_PATH . '/config/seguridad.php';
iniciar_sesion_segura();
require_once BASE_PATH . '/config/database.php';
require_once BASE_PATH . '/config/reservas.php';
require_once BASE_PATH . '/config/qr_generator.php';
require_once BASE_PATH . '/app/Models/BilleteraModel.php';

// Bloqueo de seguridad: index.php es una vista protegida y no se sirve sin sesión.
if (!isset($_SESSION['id_usuario']) || !isset($_SESSION['rol'])) {
    header("Location: login.php");
    exit;
}

// Redirección para rol cocina: siempre ir al panel de administración
if (($_SESSION['rol'] ?? '') === 'cocina') {
    header('Location: admin_panel.php');
    exit;
}

// Evita que "Atrás" muestre la vista después de cerrar sesión.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$id_usuario     = (int)$_SESSION['id_usuario'];
$nombre_usuario = $_SESSION['usuario_nombre'];
$es_aprendiz    = (($_SESSION['rol'] ?? '') === 'aprendiz');
$billetera_disponible = false;
$saldo_cop = 0;
$recargas_recientes = [];

// Expiración perezosa: libera las fichas pendientes que superaron el límite de tiempo
liberar_reservas_vencidas($pdo);


$fecha_hoy = date('Y-m-d');
$cupo = null;
$cupo_maximo_bd = null;
$cupos_totales = max(1, (int) ($config['app']['cupo_maximo_diario'] ?? (defined('CUPO_DIARIO_DEFAULT') ? CUPO_DIARIO_DEFAULT : 100)));
$cupos_disponibles = $cupos_totales;
$error_cupos = false;
$tiene_ficha = false;
$codigo_ficha = null;
$estado_reserva = null;
$id_reserva_hoy = 0;
$qr_valor = null;
$qr_data_uri = null;
$user_doc = $_SESSION['documento'] ?? '';
$user_jornada = 'MAÑANA';

// Leer el total de cupos del día sin alterar la consulta transaccional de reservas.
// Se admiten tanto cupos_totales como el nombre legado cupo_maximo.
try {
    $stmt_cupo = $pdo->prepare("SELECT * FROM cupos_dia WHERE fecha = :fecha LIMIT 1");
    $stmt_cupo->execute([':fecha' => $fecha_hoy]);
    $cupo = $stmt_cupo->fetch() ?: null;
    if (is_array($cupo)) {
        $total_cupos = $cupo['cupo_maximo'] ?? $cupo['cupos_totales'] ?? null;
        if ($total_cupos !== null && $total_cupos !== '') {
            $cupos_totales = max(0, (int) $total_cupos);
            $cupo_maximo_bd = $cupos_totales;
        }
    }
    $cupos_disponibles = $cupos_totales;
} catch (PDOException $e) {
    $error_cupos = true;
 error_log('[CUPOS INDEX ERROR] ' . $e->getMessage());
}

try {
    // 1. Calcular cupos disponibles reales
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM reservas WHERE fecha = :fecha AND estado != 'liberado'");
    $stmt->execute([':fecha' => $fecha_hoy]);
    $reservas_hoy = (int)$stmt->fetchColumn();

    // 2. Verificar si el usuario tiene reserva activa hoy
    $stmt_res = $pdo->prepare("SELECT * FROM reservas WHERE id_usuario = :id_usuario AND fecha = :fecha AND estado != 'liberado' ORDER BY id DESC LIMIT 1");
    $stmt_res->execute([':id_usuario' => $id_usuario, ':fecha' => $fecha_hoy]);
    $reserva = $stmt_res->fetch();

    if ($reserva) {
        $tiene_ficha = true;
        $codigo_ficha = $reserva['codigo_ficha'];
        $estado_reserva = $reserva['estado'];
        $id_reserva_hoy = (int) ($reserva['id'] ?? 0);
        $_SESSION['tiene_ficha']  = true;
        $_SESSION['id_reserva']   = $reserva['id'];
        $_SESSION['codigo_ficha'] = $codigo_ficha;

        // El token firmado solo existe en la sesión donde se creó la ficha.
        // Si la sesión se perdió (logout, otro dispositivo), no se puede
        // reconstruir desde la BD: solo se guarda su hash. En ese caso el
        // aprendiz presenta el código de ficha (contingencia).
        if (!empty($_SESSION['qr_token'])
            && (int) ($_SESSION['qr_reserva_id'] ?? 0) === (int) $reserva['id']) {
            $qr_valor = $_SESSION['qr_token'];
        }
    } else {
        $tiene_ficha = false;
        $_SESSION['tiene_ficha'] = false;
        unset($_SESSION['id_reserva'], $_SESSION['codigo_ficha'], $_SESSION['qr_token'], $_SESSION['qr_reserva_id']);
    }

    // 3. Traer datos complementarios del usuario
    $stmt_u = $pdo->prepare("SELECT documento, jornada, nombre_completo FROM usuarios WHERE id = :id");
    $stmt_u->execute([':id' => $id_usuario]);
    $u_data = $stmt_u->fetch();
    if ($u_data) {
        $user_doc = $u_data['documento'];
        $user_jornada = mb_strtoupper((string) $u_data['jornada'], 'UTF-8');
        if ($user_jornada === 'MANANA') {
            $user_jornada = 'MAÑANA';
        }
        $nombre_usuario = $u_data['nombre_completo'];
    }

    // Si la BD maneja 100 cupos diarios (50 mañana + 50 tarde), el panel
    // muestra solo la cuota de la jornada del aprendiz. Si la configuración
    // ya define 50, se conserva directamente.
    $jornada_actual = strtoupper((string) $user_jornada);
    if ($cupo_maximo_bd === 100 && in_array($jornada_actual, ['MANANA', 'MAÑANA', 'TARDE'], true)) {
        $cupos_totales = 50;
    }
    $cupos_disponibles = max(0, $cupos_totales - $reservas_hoy);

} catch (PDOException $e) {
    $cupos_disponibles = 0;
 $error_cupos = true;
 error_log('[DASHBOARD INDEX ERROR] ' . $e->getMessage());
}

// La billetera se consulta aparte: si la migración 007 aún no está aplicada,
// el resto del panel sigue funcionando y se conserva el flujo de pago normal.
$tiene_recarga_pendiente = false;
if ($es_aprendiz) {
    try {
        $saldo_cop = BilleteraModel::obtenerSaldo($pdo, $id_usuario);
        $recargas_recientes = BilleteraModel::listarHistorialUsuario($pdo, $id_usuario, 5);
        $tiene_recarga_pendiente = BilleteraModel::tieneRecargaPendiente($pdo, $id_usuario);
        $billetera_disponible = true;
    } catch (Throwable $e) {
        error_log('[BILLETERA INDEX ERROR] ' . $e->getMessage());
    }
}

$bloqueo_recarga_pendiente = $billetera_disponible
    && $tiene_recarga_pendiente
    && $saldo_cop < BilleteraModel::COSTO_ALMUERZO;
$puede_pagar_saldo = $billetera_disponible && !$tiene_ficha && $cupos_disponibles > 0 && $saldo_cop >= 2000;

// Pago con saldo si hay reserva pendiente de hoy (para saldos recargados o recién habilitados)
$puede_pagar_reserva_pendiente = $es_aprendiz && $tiene_ficha && $estado_reserva === 'pendiente' && $saldo_cop >= 2000 && $id_reserva_hoy > 0;

// Generar el QR como PNG en Base64 (sin APIs externas ni GD).
// Solo mientras la ficha sea válida y el token viva en esta sesión.
if ($tiene_ficha && !empty($qr_valor) && in_array($estado_reserva, ['pendiente', 'pagado'], true)) {
    try {
        // Escala 4 => módulo de 4 px reales; se muestra a tamaño natural (228 px
        // para la versión 8) para que la cámara del móvil lo lea nítido.
        $qr_data_uri = qr_data_uri($qr_valor, 4, 4);
    } catch (Throwable $e) {
        error_log('[QR GENERATION ERROR] ' . $e->getMessage());
        $qr_data_uri = null;
    }
}

// Etiquetas legibles del estado de la ficha
$estado_etiqueta = match ($estado_reserva) {
    'pagado'    => 'PAGADO',
    'entregado' => 'ENTREGADO',
    default     => 'PENDIENTE DE PAGO',
};

$qr_validez_texto = match ($estado_reserva) {
    'pagado'    => 'PAGO VERIFICADO',
    'entregado' => 'FICHA ENTREGADA',
    default     => 'PAGO PENDIENTE',
};

require BASE_PATH . '/views/aprendiz/dashboard.php';
