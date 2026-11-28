<?php
require_once 'config/seguridad.php';
iniciar_sesion_segura();
require_once 'config/database.php';
require_once 'config/reservas.php';
require_once 'config/auditoria.php';
require_once 'config/qr.php';

// 1. Control de Rol: solo administradores o personal de cocina
if (!isset($_SESSION['id_usuario']) || !in_array($_SESSION['rol'] ?? '', ['administrador', 'cocina'])) {
    header('Location: login.php');
    exit;
}

// Evita que "Atrás" muestre el panel después de cerrar sesión.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$fecha_hoy = date('Y-m-d');

// ----------------------------------------------------------------------------
// Utilidades de validación (siempre dentro de una transacción abierta)
// ----------------------------------------------------------------------------

/**
 * Busca y bloquea (SELECT ... FOR UPDATE) la reserva de hoy por hash de token.
 * Debe invocarse SIEMPRE dentro de una transacción ya iniciada.
 */
function admin_bloquear_por_hash(PDO $pdo, string $hash, string $fecha): ?array
{
    $stmt = $pdo->prepare("
        SELECT id, id_usuario, codigo_ficha, estado, fecha
        FROM reservas
        WHERE qr_token_hash = :hash AND fecha = :fecha
        LIMIT 1
        FOR UPDATE
    ");
    $stmt->execute([':hash' => $hash, ':fecha' => $fecha]);
    $fila = $stmt->fetch();
    return $fila ?: null;
}

/**
 * Busca y bloquea la reserva de hoy por código de ficha (contingencia).
 */
function admin_bloquear_por_codigo(PDO $pdo, string $codigo, string $fecha): ?array
{
    $stmt = $pdo->prepare("
        SELECT id, id_usuario, codigo_ficha, estado, fecha
        FROM reservas
        WHERE codigo_ficha = :codigo AND fecha = :fecha
        LIMIT 1
        FOR UPDATE
    ");
    $stmt->execute([':codigo' => $codigo, ':fecha' => $fecha]);
    $fila = $stmt->fetch();
    return $fila ?: null;
}

/**
 * Completa la reserva con los datos del aprendiz.
 */
function admin_datos_aprendiz(PDO $pdo, array $reserva): array
{
    $stmt = $pdo->prepare("
        SELECT nombre_completo, documento, ficha, programa, jornada
        FROM usuarios
        WHERE id = :id
        LIMIT 1
    ");
    $stmt->execute([':id' => $reserva['id_usuario']]);
    $usuario = $stmt->fetch() ?: [];
    return array_merge($reserva, $usuario);
}

/**
 * Devuelve el mensaje exacto para un estado no canjeable, o null si es pagado.
 */
function admin_mensaje_estado(string $estado): ?string
{
    return match ($estado) {
        'pagado'    => null,
        'pendiente' => 'El aprendiz no ha pagado',
        'entregado' => 'Alerta: Este QR ya fue canjeado',
        default     => 'QR Inválido o Expirado',
    };
}

/**
 * Etiqueta legible de un movimiento de auditoría.
 *
 * @return array{texto: string, clase: string}
 */
function admin_etiqueta_movimiento(string $accion): array
{
    return match ($accion) {
        'QR_CANJEADO', 'ENTREGA' => ['texto' => 'FICHA CANJEADA', 'clase' => 'badge-success'],
        'RESERVA'                => ['texto' => 'RESERVA PENDIENTE', 'clase' => 'badge-warning'],
        'PAGO'                   => ['texto' => 'PAGO APROBADO', 'clase' => 'badge-info'],
        'PAGO_EXPIRADO'          => ['texto' => 'FICHA LIBERADA', 'clase' => 'badge-danger'],
        'REGISTRO'               => ['texto' => 'CUENTA CREADA', 'clase' => 'badge-neutral'],
        'INICIO_SESION'          => ['texto' => 'SESIÓN INICIADA', 'clase' => 'badge-neutral'],
        'CIERRE_SESION'          => ['texto' => 'SESIÓN CERRADA', 'clase' => 'badge-neutral'],
        default                  => ['texto' => $accion, 'clase' => 'badge-neutral'],
    };
}


// Expiración perezosa: libera fichas vencidas al entrar al panel
liberar_reservas_vencidas($pdo);
$aprendiz_validado = null;
$origen_validacion = null;

// 2. Manejo de Formularios POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verificar();

    $accion = $_POST['accion'] ?? '';

    // ------------------------------------------------------------------
    // ACCIÓN A: Validar credencial (QR firmado o código de contingencia)
    // ------------------------------------------------------------------
    if ($accion === 'validar_qr' || $accion === 'validar_codigo') {
        $es_qr = ($accion === 'validar_qr');
        $error = null;
        $validado = null;
        $codigo = '';

        if ($es_qr) {
            $valor = trim((string) ($_POST['qr_valor'] ?? ''));
            $validado = qr_validar_valor($valor);

            // 1. La firma HMAC no coincide o el formato no es válido
            if (!$validado['firma_valida']) {
                $error = 'QR Falso o Manipulado';
            }
        } else {
            $codigo = qr_normalizar_codigo((string) ($_POST['codigo_contingencia'] ?? ''));
            if ($codigo === '') {
                $error = 'QR Inválido o Expirado';
            }
        }

        if ($error !== null) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => $error];
        } else {
            try {
                $pdo->beginTransaction();

                // 2. Bloqueo pesimista: impide canjes simultáneos de la misma ficha
                $reserva = $es_qr
                    ? admin_bloquear_por_hash($pdo, $validado['hash'], $fecha_hoy)
                    : admin_bloquear_por_codigo($pdo, $codigo, $fecha_hoy);

                if (!$reserva) {
                    $pdo->rollBack();
                    $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'QR Inválido o Expirado'];
                } else {
                    $mensaje = admin_mensaje_estado($reserva['estado']);

                    if ($mensaje !== null) {
                        $pdo->rollBack();
                        $_SESSION['flash'] = [
                            'tipo'  => $reserva['estado'] === 'pendiente' ? 'warning' : 'danger',
                            'texto' => $mensaje,
                        ];
                    } else {
                        // Estado 'pagado': listo para entrega
                        $pdo->commit();
                        $aprendiz_validado = admin_datos_aprendiz($pdo, $reserva);
                        $origen_validacion = $es_qr ? 'qr' : 'codigo';
                    }
                }
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('[ADMIN VALIDAR ERROR] ' . $e->getMessage());
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Error al consultar la base de datos.'];
            }
        }
    }

    // ------------------------------------------------------------------
    // ACCIÓN B: Canjear la ficha (transacción atómica + auditoría)
    // ------------------------------------------------------------------
    elseif ($accion === 'canjear_qr' || $accion === 'canjear_codigo') {
        $es_qr = ($accion === 'canjear_qr');
        $error = null;
        $validado = null;
        $codigo = '';

        if ($es_qr) {
            $valor = trim((string) ($_POST['qr_valor'] ?? ''));
            $validado = qr_validar_valor($valor);
            if (!$validado['firma_valida']) {
                $error = 'QR Falso o Manipulado';
            }
        } else {
            $codigo = qr_normalizar_codigo((string) ($_POST['codigo_contingencia'] ?? ''));
            if ($codigo === '') {
                $error = 'QR Inválido o Expirado';
            }
        }

        if ($error !== null) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => $error];
        } else {
            try {
                // Nueva transacción exclusiva para el canje
                $pdo->beginTransaction();

                $reserva = $es_qr
                    ? admin_bloquear_por_hash($pdo, $validado['hash'], $fecha_hoy)
                    : admin_bloquear_por_codigo($pdo, $codigo, $fecha_hoy);

                if (!$reserva) {
                    $pdo->rollBack();
                    $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'QR Inválido o Expirado'];
                } else {
                    $mensaje = admin_mensaje_estado($reserva['estado']);

                    if ($mensaje !== null) {
                        $pdo->rollBack();
                        $_SESSION['flash'] = [
                            'tipo'  => $reserva['estado'] === 'pendiente' ? 'warning' : 'danger',
                            'texto' => $mensaje,
                        ];
                    } else {
                        // Transición atómica pagado -> entregado
                        $stmt = $pdo->prepare("
                            UPDATE reservas
                            SET estado = 'entregado'
                            WHERE id = :id AND fecha = :fecha AND estado = 'pagado'
                        ");
                        $stmt->execute([':id' => $reserva['id'], ':fecha' => $fecha_hoy]);

                        if ($stmt->rowCount() === 1) {
                            $datos = admin_datos_aprendiz($pdo, $reserva);

                            // Auditoría dentro de la misma transacción (nunca rompe el flujo)
                            registrar_auditoria(
                                $pdo,
                                (int) $_SESSION['id_usuario'],
                                'QR_CANJEADO',
                                'Ficha ' . $datos['codigo_ficha'] . ' entregada al aprendiz '
                                    . $datos['nombre_completo'] . ' (Doc: ' . $datos['documento'] . ')'
                            );

                            $pdo->commit();

                            $_SESSION['flash'] = [
                                'tipo'  => 'success',
                                'texto' => 'Ficha ' . $datos['codigo_ficha'] . ' entregada correctamente a '
                                    . $datos['nombre_completo'] . '.',
                            ];

                            header('Location: admin_panel.php');
                            exit;
                        }

                        $pdo->rollBack();
                        $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Alerta: Este QR ya fue canjeado'];
                    }
                }
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('[ADMIN CANJE ERROR] ' . $e->getMessage());
                $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Error al registrar la entrega en el servidor.'];
            }
        }
    }
}

// 3. Extraer y limpiar mensajes Flash
$flash = $_SESSION['flash'] ?? $_SESSION['flash_message'] ?? null;
unset($_SESSION['flash'], $_SESSION['flash_message']);

// 4. Calcular Estadísticas para el Sidebar
try {
    // Total Reservas Hoy
    $stmt_tot = $pdo->prepare("SELECT COUNT(*) FROM reservas WHERE fecha = :fecha");
    $stmt_tot->execute([':fecha' => $fecha_hoy]);
    $total_reservas = (int) $stmt_tot->fetchColumn();

    // Entregados
    $stmt_ent = $pdo->prepare("SELECT COUNT(*) FROM reservas WHERE fecha = :fecha AND estado = 'entregado'");
    $stmt_ent->execute([':fecha' => $fecha_hoy]);
    $total_entregados = (int) $stmt_ent->fetchColumn();

    // Pendientes de entrega (Pagados listos para reclamar)
    $stmt_pen = $pdo->prepare("SELECT COUNT(*) FROM reservas WHERE fecha = :fecha AND estado = 'pagado'");
    $stmt_pen->execute([':fecha' => $fecha_hoy]);
    $total_pendientes = (int) $stmt_pen->fetchColumn();

    // 5. Historial de las últimas 10 fichas de hoy (canjeadas o pendientes)
    $stmt_hist = $pdo->prepare("
        SELECT r.codigo_ficha, r.estado, u.nombre_completo
        FROM reservas r
        JOIN usuarios u ON r.id_usuario = u.id
        WHERE r.fecha = :fecha AND r.estado <> 'liberado'
        ORDER BY r.id DESC
        LIMIT 10
    ");
    $stmt_hist->execute([':fecha' => $fecha_hoy]);
    $historial = $stmt_hist->fetchAll();

    // 6. Últimos 10 movimientos de auditoría (trazabilidad del sistema)
    $stmt_aud = $pdo->prepare("
        SELECT a.accion, a.detalle, a.ip, a.fecha, u.nombre_completo
        FROM auditoria a
        LEFT JOIN usuarios u ON u.id = a.id_usuario
        ORDER BY a.id DESC
        LIMIT 10
    ");
    $stmt_aud->execute();
    $movimientos = $stmt_aud->fetchAll();

} catch (PDOException $e) {
    $total_reservas = 0;
    $total_entregados = 0;
    $total_pendientes = 0;
    $historial = [];
    $movimientos = [];
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Panel de Cafetería | SENA</title>
    <link rel="stylesheet" href="assets/css/estilos.css">
    <script type="speculationrules">
    {
      "prerender": [{
        "source": "list",
        "urls": ["index.php"]
      }]
    }
    </script>
</head>
<body>

    <div class="app-container">

        <!-- Header Institucional -->
        <header class="app-header">
            <div class="logo-container">
                <strong class="logo-sena">SENA</strong>
                <div class="logo-divider"></div>
                <div class="logo-text">
                    <span>BIENESTAR</span>
                    <span>AL APRENDIZ</span>
                </div>
            </div>
            <div style="display: flex; align-items: center; gap: var(--space-12);">
                <span class="user-badge">
                    <?= htmlspecialchars($_SESSION['usuario_nombre'] ?? 'Administrador', ENT_QUOTES, 'UTF-8') ?>
                    (<?= htmlspecialchars(strtoupper($_SESSION['rol'] ?? 'ADMIN'), ENT_QUOTES, 'UTF-8') ?>)
                </span>
                <form action="logout.php" method="POST" style="margin: 0;">
                    <?= csrf_field() ?>
                    <button type="submit" class="back-link" style="color: var(--danger-accent); background: none; border: none; font: inherit; cursor: pointer;">Cerrar Sesión</button>
                </form>
            </div>
        </header>

        <!-- Sidebar Lateral con Estadísticas -->
        <aside class="sidebar admin-sidebar">
            <div class="sidebar-header">
                <h2>Panel de Control - Cafetería</h2>
                <p style="font-size: 0.75rem; color: var(--text-secondary); margin-top: 4px;">
                    <?= date('d/m/Y') ?>
                </p>
            </div>

            <!-- Contenedores de Estadísticas (Flex en desktop / 3 columnas en móvil) -->
            <div class="stats-container">
                <div class="stat-box">
                    <span class="stat-label">Total Reservas</span>
                    <span class="stat-number"><?= $total_reservas ?></span>
                </div>

                <div class="stat-box stat-entregados">
                    <span class="stat-label">Entregados</span>
                    <span class="stat-number"><?= $total_entregados ?></span>
                </div>

                <div class="stat-box stat-pendientes">
                    <span class="stat-label">Pendientes</span>
                    <span class="stat-number"><?= $total_pendientes ?></span>
                </div>
            </div>

            <nav class="nav-sidebar">
                <a href="admin_panel.php" class="sidebar-link" style="border-left-color: var(--sena-green-dark); font-weight: 700; color: var(--sena-green-dark); background-color: var(--sena-green-surface);">Validación de Fichas</a>
            </nav>
        </aside>

        <!-- Contenido Principal -->
        <main class="app-main admin-main">

            <div class="greeting-section">
                <p class="date-text">MÓDULO DE ATENCIÓN</p>
                <h1 style="font-size: 1.75rem;">Validación de Fichas</h1>
                <p class="subtitle">Verifica el código de reserva presentado por el aprendiz antes de despachar el almuerzo.</p>
            </div>

            <!-- Mensajes Flash de Alerta -->
            <?php if ($flash): ?>
                <?php
                    $tipo = strtolower($flash['tipo']);
                    $alert_class = match($tipo) {
                        'danger', 'error' => 'alert-box-danger',
                        'warning'         => 'alert-box-warning',
                        'success', 'exito'=> 'alert-box-success',
                        default           => 'alert-box-warning'
                    };
                ?>
                <div class="<?= $alert_class ?>" style="margin-bottom: var(--space-20);">
                    <p class="alert-title">
                        <?php if ($tipo === 'danger' || $tipo === 'error'): ?>
                            ALERTA DE VALIDACIÓN
                        <?php elseif ($tipo === 'success' || $tipo === 'exito'): ?>
                            OPERACIÓN EXITOSA
                        <?php else: ?>
                            INFORMACIÓN DE LA FICHA
                        <?php endif; ?>
                    </p>
                    <p class="alert-text"><?= htmlspecialchars($flash['texto'], ENT_QUOTES, 'UTF-8') ?></p>
                </div>
            <?php endif; ?>

            <!-- Formulario de Validación de Ficha -->
            <form action="admin_panel.php" method="POST" class="scan-form" style="margin-bottom: var(--space-24);">
                <?= csrf_field() ?>

                <!-- Campo principal: QR firmado -->
                <label for="qr_valor" class="scan-label">
                    Escanear QR de la ficha
                </label>
                <div class="scan-row">
                    <input
                        type="text"
                        id="qr_valor"
                        name="qr_valor"
                        class="input-qr"
                        placeholder="Escanea o pega el código QR firmado"
                        autofocus
                        autocomplete="off"
                        autocapitalize="off"
                        spellcheck="false"
                    >
                    <button type="submit" name="accion" value="validar_qr" class="btn-primary btn-scan">
                        Validar QR
                    </button>
                </div>

                <div class="scan-divider"><span>o validación manual de contingencia</span></div>

                <!-- Campo secundario: código de ficha -->
                <label for="codigo_contingencia" class="scan-label scan-label--secondary">
                    Código de ficha (sin QR)
                </label>
                <div class="scan-row">
                    <input
                        type="text"
                        id="codigo_contingencia"
                        name="codigo_contingencia"
                        class="input-ficha"
                        placeholder="Ej: #001 o 1"
                        autocomplete="off"
                        inputmode="numeric"
                    >
                    <button type="submit" name="accion" value="validar_codigo" class="btn-outline-primary btn-scan">
                        Validar Código
                    </button>
                </div>
            </form>

            <!-- Tarjeta de Confirmación Verde (Condicional si la ficha está pagada) -->
            <?php if ($aprendiz_validado): ?>
                <div class="alert-box-success" style="border: 2px solid var(--sena-green-btn); background-color: #f0fdf4; padding: var(--space-24); border-radius: var(--radius-sm); margin-bottom: var(--space-32);">
                    <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: var(--space-16); border-bottom: 1px solid #bbf7d0; padding-bottom: var(--space-12);">
                        <div>
                            <span style="font-size: 0.75rem; font-weight: 700; text-transform: uppercase; color: var(--sena-green-dark); letter-spacing: 0.05em;">
                                ESTADO: PAGO VERIFICADO
                            </span>
                            <h2 style="font-size: 2.25rem; color: var(--sena-green-dark); margin-top: var(--space-4); line-height: 1.1;">
                                <?= htmlspecialchars($aprendiz_validado['codigo_ficha'], ENT_QUOTES, 'UTF-8') ?>
                            </h2>
                        </div>
                        <span style="background-color: var(--sena-green-btn); color: #fff; padding: var(--space-4) var(--space-12); border-radius: var(--radius-xs); font-size: 0.75rem; font-weight: 700;">
                            LISTO PARA ENTREGA
                        </span>
                    </div>

                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: var(--space-12); margin-bottom: var(--space-20);">
                        <div>
                            <p style="font-size: 0.75rem; font-weight: 600; color: var(--text-secondary); text-transform: uppercase;">Aprendiz</p>
                            <p style="font-size: 1rem; font-weight: 700; color: var(--text-primary);">
                                <?= htmlspecialchars($aprendiz_validado['nombre_completo'], ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>
                        <div>
                            <p style="font-size: 0.75rem; font-weight: 600; color: var(--text-secondary); text-transform: uppercase;">Documento</p>
                            <p style="font-size: 1rem; font-weight: 700; color: var(--text-primary); font-variant-numeric: tabular-nums;">
                                <?= htmlspecialchars($aprendiz_validado['documento'], ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>
                        <div>
                            <p style="font-size: 0.75rem; font-weight: 600; color: var(--text-secondary); text-transform: uppercase;">Ficha / Programa</p>
                            <p style="font-size: 0.875rem; font-weight: 600; color: var(--text-primary);">
                                <?= htmlspecialchars($aprendiz_validado['ficha'], ENT_QUOTES, 'UTF-8') ?> — <?= htmlspecialchars($aprendiz_validado['programa'], ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>
                        <div>
                            <p style="font-size: 0.75rem; font-weight: 600; color: var(--text-secondary); text-transform: uppercase;">Jornada</p>
                            <p style="font-size: 0.875rem; font-weight: 600; color: var(--text-primary); text-transform: capitalize;">
                                <?= htmlspecialchars($aprendiz_validado['jornada'], ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>
                    </div>

                    <!-- Formulario para Confirmar Entrega (revalida y bloquea de nuevo) -->
                    <form action="admin_panel.php" method="POST">
                        <?= csrf_field() ?>
                        <?php if ($origen_validacion === 'qr'): ?>
                            <input type="hidden" name="qr_valor" value="<?= htmlspecialchars($_POST['qr_valor'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                            <button type="submit" name="accion" value="canjear_qr" class="btn-primary btn-canjear">
                                ✓ Confirmar Entrega de Almuerzo
                            </button>
                        <?php else: ?>
                            <input type="hidden" name="codigo_contingencia" value="<?= htmlspecialchars($_POST['codigo_contingencia'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                            <button type="submit" name="accion" value="canjear_codigo" class="btn-primary btn-canjear">
                                ✓ Confirmar Entrega de Almuerzo
                            </button>
                        <?php endif; ?>
                    </form>
                </div>
            <?php endif; ?>

            <!-- Historial de Fichas Validadas Hoy -->
            <section class="history-section" style="margin-top: var(--space-24);">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: var(--space-12);">
                    <h3 style="font-size: 1.125rem; font-weight: 800; color: var(--text-primary);">
                        Fichas de Hoy
                    </h3>
                    <span style="font-size: 0.75rem; font-weight: 600; color: var(--text-secondary);">
                        Entregados: <?= $total_entregados ?>
                    </span>
                </div>

                <?php if (empty($historial)): ?>
                    <!-- Empty State -->
                    <div class="empty-state">
                        <p style="font-size: 0.9375rem; font-weight: 600; color: var(--text-secondary); margin: 0;">
                            Aún no hay fichas registradas el día de hoy
                        </p>
                    </div>
                <?php else: ?>
                    <div class="data-table-container">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Código</th>
                                    <th>Nombre del Aprendiz</th>
                                    <th>Estado</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($historial as $fila): ?>
                                    <?php
                                        $badge_estado = match ($fila['estado']) {
                                            'entregado' => ['texto' => 'CANJEADA', 'clase' => 'badge-success'],
                                            'pagado'    => ['texto' => 'LISTA (PAGADA)', 'clase' => 'badge-info'],
                                            default     => ['texto' => 'PENDIENTE', 'clase' => 'badge-warning'],
                                        };
                                    ?>
                                    <tr>
                                        <td>
                                            <strong style="font-variant-numeric: tabular-nums; color: var(--sena-green-dark);">
                                                <?= htmlspecialchars($fila['codigo_ficha'], ENT_QUOTES, 'UTF-8') ?>
                                            </strong>
                                        </td>
                                        <td><?= htmlspecialchars($fila['nombre_completo'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td>
                                            <span class="badge <?= htmlspecialchars($badge_estado['clase'], ENT_QUOTES, 'UTF-8') ?>">
                                                <?= htmlspecialchars($badge_estado['texto'], ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>

            <!-- Auditoría: Últimos Movimientos del Sistema -->
            <section class="history-section" style="margin-top: var(--space-32);">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: var(--space-12);">
                    <h3 style="font-size: 1.125rem; font-weight: 800; color: var(--text-primary);">
                        Últimos Movimientos
                    </h3>
                    <span style="font-size: 0.75rem; font-weight: 600; color: var(--text-secondary);">
                        Registro de auditoría
                    </span>
                </div>

                <?php if (empty($movimientos)): ?>
                    <!-- Empty State -->
                    <div class="empty-state">
                        <p style="font-size: 0.9375rem; font-weight: 600; color: var(--text-secondary); margin: 0;">
                            Aún no hay movimientos registrados en el sistema
                        </p>
                    </div>
                <?php else: ?>
                    <div class="data-table-container">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Fecha</th>
                                    <th>Usuario</th>
                                    <th>Resultado</th>
                                    <th>Detalle</th>
                                    <th>IP</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($movimientos as $mov): ?>
                                    <?php $etiqueta = admin_etiqueta_movimiento((string) $mov['accion']); ?>
                                    <tr>
                                        <td style="white-space: nowrap; font-variant-numeric: tabular-nums; color: var(--text-secondary);">
                                            <?= htmlspecialchars(date('d/m/Y H:i', strtotime($mov['fecha'])), ENT_QUOTES, 'UTF-8') ?>
                                        </td>
                                        <td>
                                            <?= htmlspecialchars($mov['nombre_completo'] ?? 'Sistema', ENT_QUOTES, 'UTF-8') ?>
                                        </td>
                                        <td>
                                            <span class="badge <?= htmlspecialchars($etiqueta['clase'], ENT_QUOTES, 'UTF-8') ?>">
                                                <?= htmlspecialchars($etiqueta['texto'], ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                        </td>
                                        <td style="color: var(--text-secondary);">
                                            <?= htmlspecialchars($mov['detalle'] ?? '', ENT_QUOTES, 'UTF-8') ?>
                                        </td>
                                        <td style="font-variant-numeric: tabular-nums; color: var(--text-muted);">
                                            <?= htmlspecialchars($mov['ip'] ?? '', ENT_QUOTES, 'UTF-8') ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>

        </main>

    </div>

</body>
</html>
