<?php
require_once 'config/seguridad.php';
iniciar_sesion_segura();
require_once 'config/database.php';
require_once 'config/reservas.php';
require_once 'config/qr_generator.php';
require_once 'models/BilleteraModel.php';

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

// Extraer y limpiar mensajes flash (los flujos escriben en cualquiera de las dos claves).
$flash = $_SESSION['flash'] ?? $_SESSION['flash_message'] ?? null;
$flash_tipo  = is_array($flash) ? ($flash['tipo'] ?? null) : null;
$flash_texto = is_array($flash) ? ($flash['texto'] ?? null) : null;
$flash_titulo = is_array($flash) ? ($flash['titulo'] ?? null) : null;
unset($_SESSION['flash'], $_SESSION['flash_message']);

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
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Bienestar al Aprendiz | SENA</title>
    <link rel="stylesheet" href="assets/css/estilos.css?v=<?= filemtime(__DIR__ . '/assets/css/estilos.css') ?>">
    <script type="speculationrules">
    {
      "prerender": [{
        "source": "list",
        "urls": ["menu.php", "pago_efectivo.php"]
      }]
    }
    </script>
    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#0B3B1E">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="apple-touch-icon" href="assets/img/icon-192.png">
</head>
<body>

    <div class="app-container">
        <!-- Header institucional unificado (idéntico en menu.php) -->
        <header class="app-header">
            <div class="logo-container">
                <strong class="logo-sena">SENA</strong>
                <div class="logo-divider"></div>
                <div class="logo-text">
                    <span>BIENESTAR AL APRENDIZ</span>
                    <span>ALMUERZOS SUBSIDIADOS</span>
                </div>
            </div>
            <div class="header-user">
                <div class="header-user__identity">
                    <span class="header-user__greeting">Hola, <?= htmlspecialchars($nombre_usuario, ENT_QUOTES, 'UTF-8'); ?></span>
                    <span class="header-user__role">Aprendiz</span>
                </div>
                <form action="logout.php" method="POST" class="header-user__logout">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn-salir">Cerrar Sesión</button>
                </form>
            </div>
        </header>

        <?php include 'sidebar.php'; ?>

        <main class="app-main">
<!-- Aviso de pérdida de conexión (aparece tras 2 fallos consecutivos del sondeo). -->
<div id="aviso-conexion" class="alert-box alert-box-warning alert-flash" role="status" aria-live="polite" hidden>
<p class="alert-title">Sin conexión</p>
<p class="alert-text">Se perdió la conexión con el servidor. La información en pantalla puede estar desactualizada. Reintentando…</p>
</div>
            <!-- Saludo: el nombre ya vive en el header institucional -->
            <div class="greeting-section">
                <h1>Tu ficha de hoy</h1>
                <p class="date-text">JORNADA: <?= htmlspecialchars($user_jornada, ENT_QUOTES, 'UTF-8'); ?></p>
                <p class="subtitle">Tu almuerzo, sin hacer fila.</p>
            </div>

            <button id="btn-instalar-pwa" class="hidden" style="display:none; margin-bottom:16px; padding:10px 16px; background:#0B3B1E; color:#fff; border:2px solid #0F172A; font-weight:700; cursor:pointer; width:100%; max-width:320px;">📱 Instalar App en tu celular</button>

                        <?php if (isset($flash_texto) && $flash_texto !== ''): ?>
            <?php
            $clase_flash = in_array($flash_tipo, ['exito', 'success'], true) ? 'alert-box-success' : (in_array($flash_tipo, ['warning', 'info'], true) ? 'alert-box-warning' : 'alert-box-danger');
            $titulo_flash = ($flash_titulo !== null && $flash_titulo !== '')
 ? $flash_titulo
 : ($flash_tipo === 'exito'
            ? 'Operación completada'
            : (($flash_tipo === 'warning' || $flash_tipo === 'info') ? 'Aviso importante' : 'No pudimos completar la operación'));
            ?>
            <div class="alert-box alert-flash <?= $clase_flash ?>" role="alert">
            <p class="alert-title"><?= htmlspecialchars($titulo_flash, ENT_QUOTES, 'UTF-8') ?></p>
            <p class="alert-text"><?= htmlspecialchars((string) $flash_texto, ENT_QUOTES, 'UTF-8') ?></p>
            </div>
            <?php endif; ?>

            <?php if ($error_cupos): ?>
<!-- Fallo al consultar cupos: nunca se muestra «Cupos agotados» como si fuera demanda real. -->
<div class="alert-box alert-box-danger alert-flash" role="alert">
<p class="alert-title">No pudimos consultar la disponibilidad</p>
<p class="alert-text">No pudimos consultar los cupos de hoy en este momento. Intenta de nuevo en unos minutos.</p>
</div>
<?php endif; ?>

<?php if ($es_aprendiz && $billetera_disponible): ?>
            <!-- Billetera interna: saldo a favor y solicitudes de recarga -->
            <section class="wallet-card" id="billetera" aria-labelledby="wallet-title">
                <div class="wallet-card__head">
                    <div>
                        <p class="wallet-card__eyebrow">BILLETERA INTERNA</p>
                        <h2 class="wallet-card__title" id="wallet-title">Saldo disponible</h2>
                    </div>
                    <p class="wallet-card__amount" id="wallet-saldo">
                        $<?= number_format($saldo_cop, 0, ',', '.') ?>
                        <span>COP</span>
                    </p>
                </div>
                <p class="wallet-card__hint">
                    Paga tu almuerzo en 0,1 segundos, sin filas ni comisiones bancarias.
                </p>
                <details class="wallet-recharge">
                    <summary class="wallet-recharge__toggle">+ Solicitar recarga</summary>
                    <form action="solicitar_recarga.php" method="POST" class="wallet-form" enctype="multipart/form-data">
                        <?= csrf_field() ?>
                        <fieldset class="wallet-form__amounts">
                            <legend>Monto de la recarga</legend>
                            <label class="wallet-amount-option">
                                <input type="radio" name="monto_opcion" value="10000" checked>
                                <span>$10.000</span>
                            </label>
                            <label class="wallet-amount-option">
                                <input type="radio" name="monto_opcion" value="20000">
                                <span>$20.000</span>
                            </label>
                            <label class="wallet-amount-option">
                                <input type="radio" name="monto_opcion" value="personalizado">
                                <span>Otro monto</span>
                            </label>
                        </fieldset>
                        <div class="wallet-form__grid">
                            <div class="wallet-field">
                                <label for="wallet-monto">Monto personalizado (COP)</label>
                                <input type="number" id="wallet-monto" name="monto_personalizado"
                                       min="2000" max="100000" step="1000" inputmode="numeric"
                                       autocomplete="off" data-lpignore="true"
                                       placeholder="Ej. 15000" disabled>
                            </div>
                            <div class="wallet-field">
                                <label for="wallet-metodo">Método</label>
                                <select id="wallet-metodo" name="metodo" required>
                                    <option value="nequi">Nequi</option>
                                    <option value="efectivo">Efectivo en caja</option>
                                </select>
                            </div>
                            <div class="wallet-field wallet-field--full">
                                <label for="wallet-referencia">Comprobante o referencia (opcional)</label>
                                <input type="text" id="wallet-referencia" name="referencia" maxlength="100"
                                       placeholder="Código de comprobante Nequi o nota de caja">
                            </div>
                            <div class="wallet-field wallet-field--full">
                                <label for="wallet-comprobante">Adjuntar pantallazo Nequi (JPG, PNG o WebP · máx. 2 MB)</label>
                                <input type="file" id="wallet-comprobante" name="comprobante"
                                       accept="image/jpeg,image/png,image/webp" class="wallet-upload__input wallet-file-input">
                                <span id="wallet-comprobante-nombre" class="wallet-upload__filename" aria-live="polite"></span>
                            </div>
                        </div>
                        <p class="wallet-form__hint">
                            Monto entre $2.000 y $100.000 COP, múltiplo de $1.000. La recarga se acredita cuando el administrador verifica el pago.
                        </p>
                        <button type="submit" class="btn-primary btn-full">Enviar solicitud de recarga</button>
                    </form>
                </details>
                <div class="wallet-history">
                    <div class="wallet-history__head">
                        <h3>Últimas recargas</h3>
                        <span id="wallet-recargas-count"><?= count($recargas_recientes) ?> reciente(s)</span>
                    </div>
                    <div id="wallet-history-body">
                    <?php if (empty($recargas_recientes)): ?>
                        <p class="wallet-history__empty" id="wallet-history-empty">Aún no has solicitado recargas.</p>
                    <?php else: ?>
                        <ul class="wallet-history__list" id="wallet-history-list">
                            <?php foreach ($recargas_recientes as $recarga): ?>
                                <?php
                                    $estado_recarga = (string) ($recarga['estado'] ?? 'pendiente');
                                    $etiqueta_recarga = match ($estado_recarga) {
                                        'aprobada' => 'Aprobada',
                                        'rechazada' => 'Rechazada',
                                        default => 'Pendiente',
                                    };
                                    $clase_recarga = match ($estado_recarga) {
                                        'aprobada' => 'badge-success',
                                        'rechazada' => 'badge-danger',
                                        default => 'badge-warning',
                                    };
                                ?>
                                <li class="wallet-history__item">
 <div class="wallet-history__item-main">
 <p class="wallet-history__amount">$<?= number_format((int) $recarga['monto_cop'], 0, ',', '.') ?> COP</p>
 <p class="wallet-history__meta"><?= $recarga['metodo'] === 'efectivo' ? 'Efectivo en caja' : 'Nequi' ?></p>
 <?php if (!empty($recarga['referencia'])): ?>
 <p class="wallet-history__ref">Ref: <?= htmlspecialchars((string) $recarga['referencia'], ENT_QUOTES, 'UTF-8') ?></p>
 <?php endif; ?>
 <?php if (!empty($recarga['comprobante_ruta'])): ?>
 <a class="wallet-history__proof" href="ver_comprobante.php?id=<?= (int) $recarga['id'] ?>"
 target="_blank" rel="noopener noreferrer">Ver comprobante</a>
 <?php endif; ?>
 </div>
 <div class="wallet-history__item-side">
 <span class="wallet-history__fecha"><?= htmlspecialchars(date('d/m/Y H:i', strtotime((string) $recarga['creado_en'])), ENT_QUOTES, 'UTF-8') ?></span>
 <span class="badge <?= $clase_recarga ?>"><?= $etiqueta_recarga ?></span>
 </div>
 </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    </div>
                </div>
            </section>
            <?php endif; ?>

            <!-- Contador de Cupos -->
            <div class="quota-section">
                <div class="quota-header">
                    <span class="quota-label">ALMUERZO DE HOY</span>
                    <span class="quota-price">$2.000 COP</span>
                </div>
                <div class="quota-number">
                    <span class="quota-value"><?= $error_cupos ? '—' : (int) $cupos_disponibles ?></span>
                    <?php if ($error_cupos): ?>
<span class="quota-total">/ —</span>
<?php else: ?>
<span class="quota-total">/ <?= (int) $cupos_totales ?></span>
<?php endif; ?>
                    <span class="quota-text">CUPOS</span>
                </div>
                <p class="quota-desc"><?= $error_cupos ? 'DISPONIBILIDAD SIN CONFIRMAR' : 'DISPONIBLES · EN TIEMPO REAL' ?></p>
            </div>

            <?php if (!$tiene_ficha): ?>
                <?php if ($error_cupos): ?>
<button type="button" class="btn-primary btn-full" disabled>No pudimos consultar la disponibilidad</button>
<?php elseif ($cupos_disponibles > 0): ?>
                    <?php if ($puede_pagar_saldo): ?>
                        <form action="reservar.php" method="POST" style="margin-bottom: 0.75rem;">
                            <?= csrf_field() ?>
                            <input type="hidden" name="usar_saldo" value="1">
                            <button type="submit" class="btn-primary btn-full">Reservar y pagar con saldo ($2.000)</button>
                        </form>
                    <?php elseif ($bloqueo_recarga_pendiente): ?>
                        <div style="margin-bottom: 0.75rem;">
                            <button type="button" class="btn-primary btn-full" disabled style="background: #9ca3af; border-color: #9ca3af; color: #fff; cursor: not-allowed; opacity: 1;">Recarga en revisión (Espera aprobación)</button>
                        </div>
                        <form action="reservar.php" method="POST">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn-primary btn-full">Reservar ficha ahora</button>
                        </form>
                    <?php else: ?>
                        <form action="reservar.php" method="POST">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn-primary btn-full">Reservar ficha ahora</button>
                        </form>
                    <?php endif; ?>
                <?php else: ?>
                    <button type="button" class="btn-primary btn-full" disabled>Cupos agotados</button>
                <?php endif; ?>
            <?php elseif ($tiene_ficha && $estado_reserva === 'pendiente'): ?>
                <!-- Tiene reserva pendiente pero aún no pagada: opciones de pago -->
                <div class="pago-pendiente-wrap" id="pago-pendiente-saldo-wrap">
                    <?php if ($billetera_disponible): ?>
                        <div id="pago-pendiente-saldo-form" style="<?= $puede_pagar_reserva_pendiente ? '' : 'display:none;' ?>">
                            <form action="pagar_reserva_saldo.php" method="POST">
                                <?= csrf_field() ?>
                                <input type="hidden" name="reserva_id" value="<?= (int) $id_reserva_hoy ?>">
                                <button type="submit" class="btn-primary btn-full btn-pagar-saldo">Pagar con saldo ($2.000)</button>
                            </form>
                        </div>
                        <div id="pago-pendiente-saldo-bloqueado" style="<?= (!$puede_pagar_reserva_pendiente && $bloqueo_recarga_pendiente) ? '' : 'display:none;'; ?> margin-bottom: 0.5rem;">
                            <button type="button" class="btn-primary btn-full" disabled style="background: #9ca3af; border-color: #9ca3af; color: #fff; cursor: not-allowed; opacity: 1;">Recarga en revisión (Espera aprobación)</button>
                        </div>
                        <p id="pago-pendiente-saldo-insuficiente" class="text-muted" style="<?= (!$puede_pagar_reserva_pendiente && !$bloqueo_recarga_pendiente) ? '' : 'display:none;'; ?> margin: 0 0 0.5rem 0; font-size: 0.85rem;">Saldo insuficiente para pagar con billetera. Recarga tu saldo o paga en efectivo/Nequi.</p>
                    <?php endif; ?>
                    <div style="margin-top: 0.5rem;">
                        <a href="pago_efectivo.php" class="btn-outline-primary" style="display:block; text-align:center; text-decoration:none;">Pagar en efectivo / Nequi</a>
                    </div>
                </div>
            <?php endif; ?>
            
            <!-- Título de la Ficha -->
            <div class="section-title-row">
                <span>01 / TU FICHA DIGITAL</span>
            </div>

            <!-- LÓGICA PHP PARA MOSTRAR UN ESTADO U OTRO -->
            <?php if ($tiene_ficha): ?>
                
                <!-- TICKET (Si ya reservó) -->
                <div class="ticket-card" id="ticket-card">
                    <div class="ticket-top">
                        <div class="ticket-header">
                            <span class="ticket-brand">SENA / ALIMENTACIÓN</span>
                            <span class="ticket-warning ticket-warning--<?= htmlspecialchars($estado_reserva ?? 'pendiente', ENT_QUOTES, 'UTF-8') ?>" id="ticket-estado"><?= htmlspecialchars($estado_etiqueta, ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                        <h3 class="ticket-title">FICHA <?= htmlspecialchars($codigo_ficha ?? '#000', ENT_QUOTES, 'UTF-8') ?></h3>
                        <div class="ticket-info-row">
                            <span>JORNADA: <?= htmlspecialchars($user_jornada, ENT_QUOTES, 'UTF-8'); ?></span>
                            <span>$2.000</span>
                        </div>
                    </div>
                    <div class="ticket-bottom">
                        <div class="ticket-user">
                            <p class="small-label">NOMBRE COMPLETO</p>
                            <p class="user-name"><?= htmlspecialchars($nombre_usuario, ENT_QUOTES, 'UTF-8'); ?></p>
                            <p class="user-doc">DOC. <?= htmlspecialchars($user_doc, ENT_QUOTES, 'UTF-8'); ?></p>
                        </div>
                        <div class="ticket-qr-section" id="ticket-qr-section">
                            <?php if ($qr_data_uri): ?>
                                <div class="qr-container">
                                    <img src="<?= $qr_data_uri ?>" alt="Código QR de la ficha <?= htmlspecialchars($codigo_ficha ?? '', ENT_QUOTES, 'UTF-8') ?>" width="228" height="228">
                                </div>
                                <div class="qr-instructions">
                                    <p>PRESENTA TU QR<br>EN CAFETERÍA</p>
                                    <p class="qr-validity"><?= htmlspecialchars($qr_validez_texto, ENT_QUOTES, 'UTF-8') ?></p>
                                </div>
                            <?php elseif ($estado_reserva === 'entregado'): ?>
                                <div class="qr-container" style="width:228px;min-height:228px;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;padding:1.25rem;box-sizing:border-box;background:#DCFCE7;border:2px dashed #10b981;border-radius:12px;margin:0 auto;">
                                    <span style="font-size:2.5rem;line-height:1;color:#166534;">✓</span>
                                    <span style="margin-top:0.75rem;font-size:1.1rem;font-weight:800;color:#166534;line-height:1.3;">¡Almuerzo Entregado!</span>
                                    <span style="margin-top:0.35rem;font-size:0.95rem;font-weight:600;color:#166534;">Buen Provecho</span>
                                </div>
                                <div class="qr-instructions">
                                    <p style="color:#166534;font-weight:700;">ALMUERZO ENTREGADO</p>
                                    <p class="qr-validity" style="color:#15803D;">CANJEADO EN COMEDOR</p>
                                </div>
                            <?php else: ?>
                                <!-- Sin token QR en esta sesión: se muestra el código de contingencia real, no un QR falso. -->
                                <div class="qr-contingencia" role="note" aria-label="Código de contingencia de la ficha">
                                    <span class="qr-contingencia__label">Código de contingencia</span>
                                    <span class="qr-contingencia__codigo"><?= htmlspecialchars($codigo_ficha ?? '#000', ENT_QUOTES, 'UTF-8') ?></span>
                                    <span class="qr-contingencia__nota">No pudimos mostrar tu QR en esta sesión. Presenta este código en cafetería.</span>
                                </div>
                                <div class="qr-instructions">
                                    <p>QR NO DISPONIBLE<br>EN ESTA SESIÓN</p>
                                    <p class="qr-validity">USA TU CÓDIGO <?= htmlspecialchars($codigo_ficha ?? '', ENT_QUOTES, 'UTF-8') ?></p>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <p class="ticket-disclaimer">RESERVA OFICIAL DE BIENESTAR AL APRENDIZ · QR FIRMADO DIGITALMENTE.</p>

            <?php else: ?>
                
                <!-- ESTADO VACÍO (Si no ha reservado) -->
                <div class="empty-ticket-state">
                    <h3>SIN FICHA ASIGNADA HOY</h3>
                    <p>Selecciona una opción de pago arriba para generar tu código QR.</p>
                </div>

            <?php endif; ?>

            <!-- Enlace de ayuda -->
            <a href="#" class="help-link">¿Necesitas ayuda? Acércate a Bienestar al Aprendiz.</a>

        </main>
    </div>

    <script>
    (function () {
        'use strict';
        var radios = document.querySelectorAll('input[name="monto_opcion"]');
        var input = document.getElementById('wallet-monto');
        var archivo = document.getElementById('wallet-comprobante');
        var archivoNombre = document.getElementById('wallet-comprobante-nombre');
        if (archivo && archivoNombre) {
            archivo.addEventListener('change', function () {
                if (!archivo.files || !archivo.files.length) {
                    archivoNombre.textContent = '';
                    return;
                }
                archivoNombre.textContent = archivo.files[0].name;
            });
        }
        if (!radios.length || !input) {
            return;
        }
        function sincronizarMonto() {
            var elegido = document.querySelector('input[name="monto_opcion"]:checked');
            var personalizado = elegido && elegido.value === 'personalizado';
            input.disabled = !personalizado;
            input.required = personalizado;
            if (!personalizado) {
                input.value = '';
            }
        }
        radios.forEach(function (radio) {
            radio.addEventListener('change', sincronizarMonto);
        });
        sincronizarMonto();
    })();
    </script>
  <script>
  if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
      navigator.serviceWorker.register('./sw.js').catch(err => console.error('SW Error:', err));
    });
  }
  </script>
  <script>
  let deferredPrompt;
  const btnInstalar = document.getElementById('btn-instalar-pwa');
  if (btnInstalar) {
    window.addEventListener('beforeinstallprompt', (e) => {
      e.preventDefault();
      deferredPrompt = e;
      btnInstalar.classList.remove('hidden');
      btnInstalar.style.display = 'block';
    });
    btnInstalar.addEventListener('click', async () => {
      if (!deferredPrompt) return;
      deferredPrompt.prompt();
      const { outcome } = await deferredPrompt.userChoice;
      if (outcome === 'accepted') {
        btnInstalar.classList.add('hidden');
        btnInstalar.style.display = 'none';
      }
      deferredPrompt = null;
    });
  }

  // --- Sincronización en tiempo real cada 4 s (pausado si pestaña oculta) ---
  (function() {
    var POLL_MS = 4000;
    var lastSaldo = null;
    var lastReservaEstado = null;
 var fallosPoll = 0;

 function marcarFalloConexion() {
 fallosPoll++;
 if (fallosPoll < 2) return;
 var aviso = document.getElementById('aviso-conexion');
 if (aviso) aviso.hidden = false;
 }

 function marcarConexionOk() {
 fallosPoll = 0;
 var aviso = document.getElementById('aviso-conexion');
 if (aviso) aviso.hidden = true;
 }

    function esc(s) {
      return String(s == null ? '' : s)
        .replace(/&/g, '&amp;').replace(/</g, '&lt;')
        .replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

function formatearFechaRecarga(valor) {
 var texto = String(valor || '').trim();
 var partes = texto.match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/);
 if (partes) return partes[3] + '/' + partes[2] + '/' + partes[1] + ' ' + partes[4] + ':' + partes[5];
 return esc(texto);
 }

 function renderRecargas(lista) {
 var body = document.getElementById('wallet-history-body');
 var count = document.getElementById('wallet-recargas-count');
 if (count) count.textContent = lista.length + ' reciente(s)';
 if (!body) return;
 if (!lista.length) {
 body.innerHTML = '<p class="wallet-history__empty" id="wallet-history-empty">Aún no has solicitado recargas.</p>';
 return;
 }
 var html = '<ul class="wallet-history__list" id="wallet-history-list">';
 lista.forEach(function(r) {
 var estado = String(r.estado || '').toLowerCase();
 var etiqueta = estado === 'aprobada' ? 'Aprobada' : (estado === 'rechazada' ? 'Rechazada' : 'Pendiente');
 var badgeClass = estado === 'aprobada' ? 'badge-success' : (estado === 'rechazada' ? 'badge-danger' : 'badge-warning');
 var metodo = r.metodo === 'efectivo' ? 'Efectivo en caja' : 'Nequi';
 var referencia = r.referencia ? ' · Ref: ' + esc(r.referencia) : '';
 var comprobante = r.comprobante_ruta
 ? ' <a class="wallet-history__proof" href="ver_comprobante.php?id=' + Number(r.id || 0) + '" target="_blank" rel="noopener noreferrer">Ver comprobante</a>'
 : '';
 html += '<li class="wallet-history__item">' +
 '<div class="wallet-history__item-main">' +
 '<span class="wallet-history__amount">$' + Number(r.monto_cop || 0).toLocaleString('es-CO') + ' COP</span>' +
 '<span class="wallet-history__meta">' + metodo + referencia + '</span>' +
 comprobante +
 '</div>' +
 '<div class="wallet-history__item-side">' +
 '<span class="wallet-history__fecha">' + formatearFechaRecarga(r.creado_en) + '</span>' +
 '<span class="badge ' + badgeClass + '">' + etiqueta + '</span>' +
 '</div>' +
 '</li>';
 });
 html += '</ul>';
 body.innerHTML = html;
 }

    function actualizarTicket(reservaHoy) {
      var estado = String((reservaHoy && reservaHoy.estado) ? reservaHoy.estado : 'pendiente').toLowerCase();
      var ticket = document.getElementById('ticket-card');
      var badge = document.getElementById('ticket-estado');
      var qrSec = document.getElementById('ticket-qr-section');

 if (estado === 'liberado') {
 if (badge) {
 badge.className = 'ticket-warning ticket-warning--liberada';
 badge.textContent = 'LIBERADA';
 }
 if (qrSec) {
 qrSec.innerHTML = '<div class="qr-contingencia qr-contingencia--liberada" role="status" aria-live="polite">' +
 '<p class="qr-contingencia__label">FICHA LIBERADA</p>' +
 '<p class="qr-contingencia__note">Tu ficha fue liberada por límite de tiempo. Selecciona una opción de pago para reservar de nuevo.</p>' +
 '</div>';
 }
 lastReservaEstado = estado;
 return;
 }

      if (!ticket) {
        if (reservaHoy && reservaHoy.consecutivo) window.location.reload();
        return;
      }

      if (lastReservaEstado !== null && lastReservaEstado !== estado && estado !== 'entregado' && estado !== 'cancelado') {
        if (estado === 'pagado' || estado === 'pendiente') { window.location.reload(); return; }
      }
      lastReservaEstado = estado;

      if (badge) {
        badge.className = 'ticket-warning ticket-warning--' + estado;
        badge.textContent = estado === 'entregado' ? 'ENTREGADO' : (estado === 'pagado' ? 'PAGADO' : 'PENDIENTE');
      }

      if (estado === 'entregado' && qrSec) {
        qrSec.innerHTML = '<div class="qr-container" style="width:228px;min-height:228px;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;padding:1.25rem;box-sizing:border-box;background:#DCFCE7;border:2px dashed #10b981;border-radius:12px;margin:0 auto;"><span style="font-size:2.5rem;line-height:1;color:#166534;">✓</span><span style="margin-top:0.75rem;font-size:1.1rem;font-weight:800;color:#166534;line-height:1.3;">¡Almuerzo Entregado!</span><span style="margin-top:0.35rem;font-size:0.95rem;font-weight:600;color:#166534;">Buen Provecho</span></div><div class="qr-instructions"><p style="color:#166534;font-weight:700;">ALMUERZO ENTREGADO</p><p class="qr-validity" style="color:#15803D;">CANJEADO EN COMEDOR</p></div>';
      }
    }

    function actualizarSaldo(nuevoSaldo) {
      var el = document.getElementById('wallet-saldo');
      if (!el) return;
      var anterior = lastSaldo;
      lastSaldo = nuevoSaldo;
      var fmt = '$' + Number(nuevoSaldo || 0).toLocaleString('es-CO') + ' <small>COP</small>';
      if (el.innerHTML !== fmt) {
        el.innerHTML = fmt;
        if (anterior !== null && nuevoSaldo > anterior) {
          el.style.transition = 'background-color 0.4s ease';
          el.style.backgroundColor = '#dcfce7';
          setTimeout(function() { el.style.backgroundColor = ''; }, 1200);
        }
      }
    }

    function actualizarBotonPagoSaldo(json) {
      var wrap = document.getElementById('pago-pendiente-saldo-wrap');
      if (!wrap) return;
      var reserva = json.reserva_hoy || null;
      var estado = String((reserva && reserva.estado) ? reserva.estado : '').toLowerCase();
      var saldo = Number(json.saldo_cop || 0);
      var formWrap = document.getElementById('pago-pendiente-saldo-form');
      var insuf = document.getElementById('pago-pendiente-saldo-insuficiente');
      var bloqueado = document.getElementById('pago-pendiente-saldo-bloqueado');

      if (!reserva || estado !== 'pendiente') {
        wrap.style.display = 'none';
        return;
      }
      wrap.style.display = '';
      if (saldo >= 2000) {
        if (formWrap) formWrap.style.display = '';
        if (insuf) insuf.style.display = 'none';
        if (bloqueado) bloqueado.style.display = 'none';
      } else {
        if (formWrap) formWrap.style.display = 'none';
        if (bloqueado) {
          bloqueado.style.display = '';
          if (insuf) insuf.style.display = 'none';
        } else {
          if (insuf) insuf.style.display = '';
        }
      }
    }

    function poll() {
      if (document.hidden) return;
      fetch('api/v1/estado_tiempo_real.php', { method: 'GET', credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(function(r) { return r.ok ? r.json() : null; })
        .then(function(json) {
          if (!json || json.success !== true) { marcarFalloConexion(); return; }
 marcarConexionOk();
          if (typeof json.saldo_cop !== 'undefined') actualizarSaldo(Number(json.saldo_cop));
          if (json.reserva_hoy) actualizarTicket(json.reserva_hoy);
          // Actualizar visibilidad del botón de pago con saldo
          actualizarBotonPagoSaldo(json);
          if (Array.isArray(json.recargas)) renderRecargas(json.recargas);
        })
        .catch(function() { marcarFalloConexion(); });
    }

    poll();
    setInterval(poll, POLL_MS);
    document.addEventListener('visibilitychange', function() { if (!document.hidden) poll(); });
  })();
  </script>

</body>
</html>