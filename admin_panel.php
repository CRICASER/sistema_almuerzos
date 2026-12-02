<?php
require_once 'config/seguridad.php';
iniciar_sesion_segura();
require_once 'config/database.php';
require_once 'config/reservas.php';
require_once 'config/auditoria.php';
require_once 'config/qr.php';
require_once 'models/BilleteraModel.php';

// 1. Control de Rol: solo administradores o personal de cocina
if (!isset($_SESSION['id_usuario']) || !in_array($_SESSION['rol'] ?? '', ['administrador', 'cocina'])) {
    header('Location: login.php');
    exit;
}

$es_admin = (($_SESSION['rol'] ?? '') === 'administrador');

// Evita que "Atrás" muestre el panel después de cerrar sesión.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$fecha_hoy = date('Y-m-d');

$TABS_ADMIN = ['tab-escaner', 'tab-caja', 'tab-recargas', 'tab-analitica', 'tab-auditoria'];

function admin_tab_valida(string $tab, bool $es_admin): string
{
    global $TABS_ADMIN;
    $tab = trim($tab);
    if (!in_array($tab, $TABS_ADMIN, true)) {
        return 'tab-escaner';
    }
    if (!$es_admin && $tab !== 'tab-escaner') {
        return 'tab-escaner';
    }
    return $tab;
}

function admin_redirect_tab(string $tab = ''): never
{
    global $es_admin;
    $destino = admin_tab_valida($tab, $es_admin);
    header('Location: admin_panel.php#' . $destino);
    exit;
}

$tab_post = admin_tab_valida((string) ($_POST['current_tab'] ?? ''), $es_admin);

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
        'PAGO_CON_SALDO'         => ['texto' => 'PAGO CON SALDO', 'clase' => 'badge-info'],
        'RECARGA_APROBADA'       => ['texto' => 'RECARGA APROBADA', 'clase' => 'badge-success'],
        'RECARGA_RECHAZADA'      => ['texto' => 'RECARGA RECHAZADA', 'clase' => 'badge-danger'],
        'PAGO_EXPIRADO'          => ['texto' => 'FICHA LIBERADA', 'clase' => 'badge-danger'],
        'REGISTRO'               => ['texto' => 'CUENTA CREADA', 'clase' => 'badge-neutral'],
        'INICIO_SESION'          => ['texto' => 'SESIÓN INICIADA', 'clase' => 'badge-neutral'],
        'CIERRE_SESION'          => ['texto' => 'SESIÓN CERRADA', 'clase' => 'badge-neutral'],
        default                  => ['texto' => $accion, 'clase' => 'badge-neutral'],
    };
}


/**
 * Limpia el término de búsqueda que llega por GET.
 *
 * - Recorta espacios y limita a 80 caracteres (protege el LIKE y el input).
 * - Descarta caracteres de control (saltos de línea, tabs) que romperían el
 *   atributo value y el propio patrón de búsqueda.
 * - Devuelve '' si la cadena no es UTF-8 válido: nunca se busca basura binaria.
 */
function admin_texto_busqueda(string $valor): string
{
    if (!mb_check_encoding($valor, 'UTF-8')) {
        return '';
    }

    $valor = trim($valor);
    $valor = mb_substr($valor, 0, 80, 'UTF-8');

    return (string) preg_replace('/[\x00-\x1F\x7F]/', '', $valor);
}

/**
 * Escapa los comodines de LIKE para que el usuario busque TEXTO LITERAL.
 *
 * En MySQL solo '%' y '_' son comodines; '*' es un carácter normal y se
 * conserva tal cual (buscar "*" encuentra el asterisco literal). El carácter
 * de escape es '!' y las consultas declaran ESCAPE '!', de modo que el
 * patrón no depende de sql_mode (NO_BACKSLASH_ESCAPES).
 */
function admin_escapar_like(string $valor): string
{
    // El orden importa: primero se duplica el propio carácter de escape.
    return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $valor);
}

/**
 * Lee de la URL un número de página validado (entero >= 1, por defecto 1).
 *
 * filter_input devuelve null si el parámetro no existe y false si no pasa el
 * filtro; en ambos casos se trabaja sobre la primera página.
 */
function admin_pagina_solicitada(string $parametro): int
{
    $valor = filter_input(INPUT_GET, $parametro, FILTER_VALIDATE_INT, [
        'options' => [
            'default'   => 1,
            'min_range' => 1,
        ],
    ]);

    return ($valor === null || $valor === false) ? 1 : (int) $valor;
}

/**
 * Construye la URL del listado conservando los filtros y la paginación
 * actuales (buscar, pagina, pagina_aud). Solo se sobrescriben las claves
 * recibidas en $cambios, de ahí que se use http_build_query().
 */
function admin_url_listado(array $cambios = []): string
{
    $parametros = $_GET;

    foreach ($cambios as $clave => $valor) {
        if ($valor === null) {
            unset($parametros[$clave]);
        } else {
            $parametros[$clave] = $valor;
        }
    }

    // Descarta claves no escalares o vacías (p. ej. buscar[]=x) para no
    // generar URLs extrañas ni avisos de conversión.
    foreach ($parametros as $clave => $valor) {
        if (!is_scalar($valor) || (string) $valor === '') {
            unset($parametros[$clave]);
        }
    }

    $cadena = http_build_query($parametros);

    return 'admin_panel.php' . ($cadena !== '' ? '?' . $cadena : '');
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
    // ACCIÓN: Confirmar pago en caja (Admin/Cocina)
    // ------------------------------------------------------------------
    elseif ($accion === 'confirmar_pago') {
        $rol_actual = (string) ($_SESSION['rol'] ?? '');
        if (!in_array($rol_actual, ['administrador', 'cocina'], true)) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'No tienes permiso para confirmar pagos.'];
            header('Location: admin_panel.php');
            exit;
        }

        $id_reserva = (int) ($_POST['id_reserva'] ?? 0);
        if ($id_reserva <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Reserva inválida.'];
            header('Location: admin_panel.php');
            exit;
        }

        try {
            $stmtPago = $pdo->prepare(
                "UPDATE reservas SET estado = 'pagado' WHERE id = :id AND estado = 'pendiente'"
            );
            $stmtPago->execute([':id' => $id_reserva]);

            if ($stmtPago->rowCount() > 0) {
                registrar_auditoria(
                    $pdo,
                    (int) ($_SESSION['id_usuario'] ?? 0),
                    'CONFIRMAR_PAGO_CAJA',
                    'Pago confirmado en caja para reserva ID ' . $id_reserva . ' por ' . $rol_actual . '.'
                );
                $_SESSION['flash'] = ['tipo' => 'success', 'texto' => 'Pago confirmado correctamente. La reserva ahora está pagada.'];
            } else {
                $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'No se pudo confirmar el pago: la reserva no existe, no está pendiente o ya fue procesada.'];
            }
        } catch (Throwable $e) {
            error_log('[ADMIN CONFIRMAR_PAGO] ' . $e->getMessage());
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Error al confirmar el pago.'];
        }

        header('Location: admin_panel.php');
        exit;
    }

    // ------------------------------------------------------------------
    // ACCIÓN: Confirmar pago en caja para reserva pendiente (admin-only)
    // ------------------------------------------------------------------
    elseif ($accion === 'pago_caja_confirmar') {
        if (!$es_admin) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Solo administradores pueden confirmar pagos en caja.'];
            header('Location: admin_panel.php');
            exit;
        }
        $id_reserva = (int) ($_POST['id_reserva'] ?? 0);
        if ($id_reserva <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Reserva inválida.'];
            header('Location: admin_panel.php');
            exit;
        }
        try {
            $stmt = $pdo->prepare("UPDATE reservas SET estado = 'pagado' WHERE id = :id AND fecha = :fecha AND estado = 'pendiente'");
            $stmt->execute([':id' => $id_reserva, ':fecha' => $fecha_hoy]);
            if ($stmt->rowCount() === 1) {
                registrar_auditoria(
                    $pdo,
                    (int) ($_SESSION['id_usuario'] ?? 0),
                    'PAGO_CAJA_CONFIRMADO',
                    'Pago en caja confirmado para reserva ID ' . $id_reserva . ' (fecha ' . $fecha_hoy . ').'
                );
                $_SESSION['flash'] = ['tipo' => 'success', 'texto' => 'Pago confirmado. La reserva ahora está pagada.'];
            } else {
                $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'No se pudo confirmar: la reserva no está pendiente o no es de hoy.'];
            }
        } catch (Throwable $e) {
            error_log('[ADMIN PAGO_CAJA_CONFIRMAR] ' . $e->getMessage());
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Error al confirmar el pago en caja.'];
        }
        header('Location: admin_panel.php#pendientes-caja');
        exit;
    }

    // ------------------------------------------------------------------
    // ACCIÓN: Liberar/cancelar reserva pendiente en caja (admin-only)
    // ------------------------------------------------------------------
    elseif ($accion === 'pago_caja_liberar') {
        if (!$es_admin) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Solo administradores pueden liberar reservas.'];
            header('Location: admin_panel.php');
            exit;
        }
        $id_reserva = (int) ($_POST['id_reserva'] ?? 0);
        if ($id_reserva <= 0) {
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Reserva inválida.'];
            header('Location: admin_panel.php');
            exit;
        }
        try {
            $stmt = $pdo->prepare("UPDATE reservas SET estado = 'liberado' WHERE id = :id AND fecha = :fecha AND estado = 'pendiente'");
            $stmt->execute([':id' => $id_reserva, ':fecha' => $fecha_hoy]);
            if ($stmt->rowCount() === 1) {
                registrar_auditoria(
                    $pdo,
                    (int) ($_SESSION['id_usuario'] ?? 0),
                    'RESERVA_LIBERADA_ADMIN',
                    'Reserva ID ' . $id_reserva . ' liberada por administrador (fecha ' . $fecha_hoy . ').'
                );
                $_SESSION['flash'] = ['tipo' => 'success', 'texto' => 'Reserva liberada. El cupo quedó disponible.'];
            } else {
                $_SESSION['flash'] = ['tipo' => 'warning', 'texto' => 'No se pudo liberar: la reserva no está pendiente o no es de hoy.'];
            }
        } catch (Throwable $e) {
            error_log('[ADMIN PAGO_CAJA_LIBERAR] ' . $e->getMessage());
            $_SESSION['flash'] = ['tipo' => 'danger', 'texto' => 'Error al liberar la reserva.'];
        }
        header('Location: admin_panel.php#pendientes-caja');
        exit;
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

// 4. Filtros de búsqueda y parámetros de paginación
//
// Un único campo "buscar" alimenta los dos listados (fichas de hoy y
// auditoría). El término se limpia y sus comodines de LIKE se escapan para
// que el usuario busque texto literal, no patrones.
// Si llega como array (?buscar[]=x) se ignora: nunca se busca con basura.
$buscar_crudo    = is_string($_GET['buscar'] ?? null) ? $_GET['buscar'] : '';
$buscar_texto    = admin_texto_busqueda($buscar_crudo);
$hay_filtro      = ($buscar_texto !== '');
$patron_busqueda = '%' . admin_escapar_like($buscar_texto) . '%';

// 20 registros por página en cada listado.
$por_pagina = 20;

// Paginación de "Fichas de Hoy" (se acota al total real más abajo).
$pagina          = admin_pagina_solicitada('pagina');
$total_registros = 0;
$total_paginas   = 1;
$offset          = 0;

// Paginación de "Últimos Movimientos" (tabla auditoría, misma vista).
$pagina_aud        = admin_pagina_solicitada('pagina_aud');
$total_auditoria   = 0;
$total_paginas_aud = 1;
$offset_aud        = 0;

$historial   = [];
$movimientos = [];

// Filtros dinámicos. Cada columna usa un placeholder propio (:buscar1..3)
// porque con ATTR_EMULATE_PREPARES desactivado no se puede repetir el mismo
// parámetro nombrado en una consulta: MySQL respondería SQLSTATE[HY093].
// ESCAPE '!' fija el carácter de escape de forma explícita, así el patrón no
// depende de sql_mode (NO_BACKSLASH_ESCAPES).
$filtro_fichas = $hay_filtro ? "
            AND (
                r.codigo_ficha LIKE :buscar1 ESCAPE '!'
                OR u.nombre_completo LIKE :buscar2 ESCAPE '!'
                OR r.estado LIKE :buscar3 ESCAPE '!'
            )" : '';

$filtro_auditoria = $hay_filtro ? "
            AND (
                a.accion LIKE :buscar1 ESCAPE '!'
                OR a.detalle LIKE :buscar2 ESCAPE '!'
                OR u.nombre_completo LIKE :buscar3 ESCAPE '!'
            )" : '';

// 5. Estadísticas del sidebar y listados paginados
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

    // 6. Fichas de hoy: COUNT con exactamente los mismos filtros que el listado.
    $stmt_hist_count = $pdo->prepare("
        SELECT COUNT(*)
        FROM reservas r
        JOIN usuarios u ON r.id_usuario = u.id
        WHERE r.fecha = :fecha AND r.estado <> 'liberado'
        {$filtro_fichas}
    ");
    $stmt_hist_count->bindValue(':fecha', $fecha_hoy, PDO::PARAM_STR);
    if ($hay_filtro) {
        $stmt_hist_count->bindValue(':buscar1', $patron_busqueda, PDO::PARAM_STR);
        $stmt_hist_count->bindValue(':buscar2', $patron_busqueda, PDO::PARAM_STR);
        $stmt_hist_count->bindValue(':buscar3', $patron_busqueda, PDO::PARAM_STR);
    }
    $stmt_hist_count->execute();
    $total_registros = (int) $stmt_hist_count->fetchColumn();

    // Total de páginas y acotado de la página pedida ANTES de calcular el offset.
    $total_paginas = max(1, (int) ceil($total_registros / $por_pagina));
    $pagina        = min($pagina, $total_paginas);
    $offset        = ($pagina - 1) * $por_pagina;

    // 7. Página actual del historial de fichas.
    //    LIMIT/OFFSET se vinculan SIEMPRE con PARAM_INT: con
    //    ATTR_EMULATE_PREPARES desactivado MySQL recibe LIMIT ? OFFSET ? y
    //    los enteros deben llegar tipados como enteros.
    $stmt_hist = $pdo->prepare("
        SELECT r.codigo_ficha, r.estado, u.nombre_completo
        FROM reservas r
        JOIN usuarios u ON r.id_usuario = u.id
        WHERE r.fecha = :fecha AND r.estado <> 'liberado'
        {$filtro_fichas}
        ORDER BY r.id DESC
        LIMIT :limit OFFSET :offset
    ");
    $stmt_hist->bindValue(':fecha', $fecha_hoy, PDO::PARAM_STR);
    if ($hay_filtro) {
        $stmt_hist->bindValue(':buscar1', $patron_busqueda, PDO::PARAM_STR);
        $stmt_hist->bindValue(':buscar2', $patron_busqueda, PDO::PARAM_STR);
        $stmt_hist->bindValue(':buscar3', $patron_busqueda, PDO::PARAM_STR);
    }
    $stmt_hist->bindValue(':limit', $por_pagina, PDO::PARAM_INT);
    $stmt_hist->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt_hist->execute();
    $historial = $stmt_hist->fetchAll();

    // 8. Auditoría: mismo esquema de conteo + página (tabla separada, con su
    //    propio parámetro pagina_aud y sus propios placeholders únicos).
    $stmt_aud_count = $pdo->prepare("
        SELECT COUNT(*)
        FROM auditoria a
        LEFT JOIN usuarios u ON u.id = a.id_usuario
        WHERE 1 = 1
        {$filtro_auditoria}
    ");
    if ($hay_filtro) {
        $stmt_aud_count->bindValue(':buscar1', $patron_busqueda, PDO::PARAM_STR);
        $stmt_aud_count->bindValue(':buscar2', $patron_busqueda, PDO::PARAM_STR);
        $stmt_aud_count->bindValue(':buscar3', $patron_busqueda, PDO::PARAM_STR);
    }
    $stmt_aud_count->execute();
    $total_auditoria = (int) $stmt_aud_count->fetchColumn();

    $total_paginas_aud = max(1, (int) ceil($total_auditoria / $por_pagina));
    $pagina_aud        = min($pagina_aud, $total_paginas_aud);
    $offset_aud        = ($pagina_aud - 1) * $por_pagina;

    $stmt_aud = $pdo->prepare("
        SELECT a.accion, a.detalle, a.ip, a.fecha, u.nombre_completo
        FROM auditoria a
        LEFT JOIN usuarios u ON u.id = a.id_usuario
        WHERE 1 = 1
        {$filtro_auditoria}
        ORDER BY a.id DESC
        LIMIT :limit OFFSET :offset
    ");
    if ($hay_filtro) {
        $stmt_aud->bindValue(':buscar1', $patron_busqueda, PDO::PARAM_STR);
        $stmt_aud->bindValue(':buscar2', $patron_busqueda, PDO::PARAM_STR);
        $stmt_aud->bindValue(':buscar3', $patron_busqueda, PDO::PARAM_STR);
    }
    $stmt_aud->bindValue(':limit', $por_pagina, PDO::PARAM_INT);
    $stmt_aud->bindValue(':offset', $offset_aud, PDO::PARAM_INT);
    $stmt_aud->execute();
    $movimientos = $stmt_aud->fetchAll();

} catch (PDOException $e) {
    // La vista debe seguir renderizando aunque falle el listado: se dejan
    // los valores neutros para que la paginación muestre "Página 1 de 1".
    $total_reservas = 0;
    $total_entregados = 0;
    $total_pendientes = 0;
    $historial = [];
    $movimientos = [];
    $total_registros = 0;
    $total_paginas = 1;
    $pagina = 1;
    $offset = 0;
    $total_auditoria = 0;
    $total_paginas_aud = 1;
    $pagina_aud = 1;
    $offset_aud = 0;
}

// Analítica del día (solo admin): entregas por hora, modalidad de pago y recaudado confirmado.
$entregas_por_hora = array_fill(0, 24, 0);
$modalidad_pago = ['saldo' => 0, 'otros' => 0];
$total_recaudado = 0;
$precio_almuerzo = class_exists('BilleteraModel') ? (int) BilleteraModel::COSTO_ALMUERZO : 2000;
if ($es_admin) {
    try {
        // Entregas por hora: usa entregado_en si existe; fallback a created_at/fecha_creacion.
        $colHora = null;
        foreach (['entregado_en', 'created_at', 'fecha_creacion'] as $candidato) {
            $stmtCol = $pdo->prepare("
                SELECT COUNT(*)
                FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reservas' AND COLUMN_NAME = :col
            ");
            $stmtCol->execute([':col' => $candidato]);
            if ((int) $stmtCol->fetchColumn() > 0) {
                $colHora = $candidato;
                break;
            }
        }
        if ($colHora !== null) {
            $sqlHora = "
                SELECT HOUR(`{$colHora}`) AS hora, COUNT(*) AS total
                FROM reservas
                WHERE fecha = :fecha AND estado = 'entregado' AND `{$colHora}` IS NOT NULL
                GROUP BY HOUR(`{$colHora}`)
                ORDER BY hora ASC
            ";
            $stmtHora = $pdo->prepare($sqlHora);
            $stmtHora->execute([':fecha' => $fecha_hoy]);
            foreach ($stmtHora->fetchAll(PDO::FETCH_ASSOC) as $filaHora) {
                $h = (int) ($filaHora['hora'] ?? -1);
                if ($h >= 0 && $h <= 23) {
                    $entregas_por_hora[$h] = (int) ($filaHora['total'] ?? 0);
                }
            }
        }

        // Modalidad de pago: usar_saldo si existe; fallback por estado confirmado.
        $tieneUsarSaldo = false;
        $stmtColSaldo = $pdo->prepare("
            SELECT COUNT(*)
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reservas' AND COLUMN_NAME = 'usar_saldo'
        ");
        $stmtColSaldo->execute();
        $tieneUsarSaldo = ((int) $stmtColSaldo->fetchColumn() > 0);

        if ($tieneUsarSaldo) {
            $stmtMod = $pdo->prepare("
                SELECT
                    SUM(CASE WHEN usar_saldo = 1 THEN 1 ELSE 0 END) AS saldo,
                    SUM(CASE WHEN usar_saldo = 0 OR usar_saldo IS NULL THEN 1 ELSE 0 END) AS otros
                FROM reservas
                WHERE fecha = :fecha AND estado IN ('pagado', 'entregado')
            ");
        } else {
            $stmtMod = $pdo->prepare("
                SELECT 0 AS saldo, COUNT(*) AS otros
                FROM reservas
                WHERE fecha = :fecha AND estado IN ('pagado', 'entregado')
            ");
        }
        $stmtMod->execute([':fecha' => $fecha_hoy]);
        $mod = $stmtMod->fetch(PDO::FETCH_ASSOC) ?: [];
        $modalidad_pago['saldo'] = (int) ($mod['saldo'] ?? 0);
        $modalidad_pago['otros'] = (int) ($mod['otros'] ?? 0);

        $stmtRec = $pdo->prepare("
            SELECT COUNT(*)
            FROM reservas
            WHERE fecha = :fecha AND estado IN ('pagado', 'entregado')
        ");
        $stmtRec->execute([':fecha' => $fecha_hoy]);
        $total_recaudado = ((int) $stmtRec->fetchColumn()) * $precio_almuerzo;
    } catch (Throwable $e) {
        error_log('[ADMIN ANALITICA ERROR] ' . $e->getMessage());
    }
}

// Recargas pendientes: consulta independiente para que un fallo de la tabla
// no tumbe las fichas ni la auditoría del panel.
$recargas_pendientes = [];
if ($es_admin) {
    try {
        $recargas_pendientes = BilleteraModel::listarRecargasPendientes($pdo, 50);
    } catch (Throwable $e) {
        error_log('[ADMIN RECARGAS ERROR] ' . $e->getMessage());
    }
}
$total_recargas_pendientes = count($recargas_pendientes);

// Aliases/derivados para la pestaña Analítica
$chart_horas_labels = array_map(function($h){ return sprintf('%02d:00', $h); }, range(0,23));
$chart_horas_valores = array_values($entregas_por_hora);
$chart_mod_labels = ['Saldo', 'Otros'];
$chart_mod_valores = [(int)($modalidad_pago['saldo'] ?? 0), (int)($modalidad_pago['otros'] ?? 0)];
if (!isset($total_cancelados)) {
    try {
        $stmt_can = $pdo->prepare("SELECT COUNT(*) FROM reservas WHERE fecha = :fecha AND estado = 'cancelado'");
        $stmt_can->execute([':fecha' => $fecha_hoy]);
        $total_cancelados = (int) $stmt_can->fetchColumn();
    } catch (Throwable $e) { $total_cancelados = 0; }
}
if (!isset($total_saldo_recargado_hoy)) {
    try {
        $stmt_sr = $pdo->prepare("SELECT COALESCE(SUM(monto),0) FROM recargas_billetera WHERE DATE(fecha_solicitud) = :fecha AND estado = 'aprobada'");
        $stmt_sr->execute([':fecha' => $fecha_hoy]);
        $total_saldo_recargado_hoy = (float) $stmt_sr->fetchColumn();
    } catch (Throwable $e) { $total_saldo_recargado_hoy = 0; }
}

// Reservas pendientes de pago en caja (hoy) - solo admin
$reservas_pendientes_caja = [];
if ($es_admin) {
    try {
        $stmtPendCaja = $pdo->prepare("
            SELECT r.id, r.codigo_ficha, r.hora_reserva, r.estado,
                   u.nombre_completo, u.documento, u.ficha AS ficha_aprendiz
            FROM reservas r
            INNER JOIN usuarios u ON r.id_usuario = u.id_usuario
            WHERE r.fecha = :fecha AND r.estado = 'pendiente'
            ORDER BY r.hora_reserva ASC, r.id ASC
        ");
        $stmtPendCaja->execute([':fecha' => $fecha_hoy]);
        $reservas_pendientes_caja = $stmtPendCaja->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        error_log('[ADMIN PENDIENTES CAJA ERROR] ' . $e->getMessage());
        $reservas_pendientes_caja = [];
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Panel de Cafetería | SENA</title>
    <link rel="stylesheet" href="assets/css/estilos.css?v=<?= filemtime(__DIR__ . '/assets/css/estilos.css') ?>">
    <script type="speculationrules">
    {
      "prerender": [{
        "source": "list",
        "urls": ["index.php"]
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

    <div class="app-container admin-panel">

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
                    <button type="submit" class="back-link" style="color: #FFFFFF !important; background: transparent; border: 1px solid rgba(255,255,255,0.35); font: inherit; font-weight: 600; cursor: pointer; padding: 6px 12px; border-radius: 6px;">Cerrar Sesión</button>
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
                    <span class="stat-number" id="stat-total"><?= $total_reservas ?></span>
                </div>

                <div class="stat-box stat-entregados">
                    <span class="stat-label">Entregados</span>
                    <span class="stat-number" id="stat-entregados"><?= $total_entregados ?></span>
                </div>

                <div class="stat-box stat-pendientes">
                    <span class="stat-label">Pendientes</span>
                    <span class="stat-number" id="stat-pendientes"><?= $total_pendientes ?></span>
                </div>
            </div>

            <nav class="nav-sidebar admin-tab-nav" aria-label="Módulos del panel">
                <a href="#tab-escaner" class="sidebar-link admin-tab-link is-active" data-tab="tab-escaner">
                    <span>Escáner QR</span>
                </a>
                <?php if ($es_admin): ?>
                    <a href="#tab-caja" class="sidebar-link admin-tab-link" data-tab="tab-caja">
                        <span>Caja</span>
                        <span class="admin-tab-badge" id="badge-caja"><?= count($reservas_pendientes_caja) ?></span>
                    </a>
                    <a href="#tab-recargas" class="sidebar-link admin-tab-link" data-tab="tab-recargas">
                        <span>Recargas</span>
                        <span class="admin-tab-badge" id="badge-recargas"><?= $total_recargas_pendientes ?></span>
                    </a>
                    <a href="#tab-analitica" class="sidebar-link admin-tab-link" data-tab="tab-analitica">
                        <span>Analítica</span>
                    </a>
                    <a href="#tab-auditoria" class="sidebar-link admin-tab-link" data-tab="tab-auditoria">
                        <span>Auditoría</span>
                    </a>
                <?php endif; ?>
            </nav>
        </aside>

        <!-- Navegación móvil sincronizada (visible solo en <= 900px) -->
        <nav class="admin-mobile-tabs" aria-label="Módulos del panel (móvil)">
            <a href="#tab-escaner" class="sidebar-link admin-tab-link is-active" data-tab="tab-escaner">
                <span>Escáner QR</span>
            </a>
            <?php if ($es_admin): ?>
                <a href="#tab-caja" class="sidebar-link admin-tab-link" data-tab="tab-caja">
                    <span>Caja</span>
                    <span class="admin-tab-badge"><?= count($reservas_pendientes_caja) ?></span>
                </a>
                <a href="#tab-recargas" class="sidebar-link admin-tab-link" data-tab="tab-recargas">
                    <span>Recargas</span>
                    <span class="admin-tab-badge"><?= $total_recargas_pendientes ?></span>
                </a>
                <a href="#tab-analitica" class="sidebar-link admin-tab-link" data-tab="tab-analitica">
                    <span>Analítica</span>
                </a>
                <a href="#tab-auditoria" class="sidebar-link admin-tab-link" data-tab="tab-auditoria">
                    <span>Auditoría</span>
                </a>
            <?php endif; ?>
        </nav>

        <!-- Contenido Principal -->
        <main class="app-main admin-main">

            <div class="greeting-section">
                <p class="date-text">MÓDULO DE ATENCIÓN</p>
                <h1>Validación de Fichas</h1>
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

            <div id="tab-escaner" class="admin-tab-panel is-active" role="tabpanel">
            <!-- Estación de Validación QR para Cocina -->
            <section id="qr-station" class="qr-station-section" aria-labelledby="qr-station-title">
                <div class="qr-station-card">
                    <div class="qr-station-header">
                        <div>
                            <p class="qr-station-kicker">COCINA · TURNO ACTUAL</p>
                            <h2 id="qr-station-title" class="qr-station-title">Estación de Validación QR</h2>
                            <p class="qr-station-subtitle">Escanea el código QR del aprendiz para validar y registrar la entrega en tiempo real.</p>
                        </div>
                        <div class="qr-station-controls">
                            <button type="button" id="btn-activar-camara" class="btn-primary qr-btn">Activar Cámara</button>
                            <button type="button" id="btn-detener-camara" class="btn-outline-primary qr-btn" style="display:none;">Detener Cámara</button>
                        </div>
                    </div>

                    <div class="qr-station-body">
                        <div class="qr-reader-wrap">
                            <div id="qr-reader" class="qr-reader" aria-label="Lector de código QR"></div>
                            <p class="qr-reader-hint">Apunta la cámara trasera al código QR del comprobante.</p>
                        </div>

                        <div class="qr-manual-wrap">
                            <label for="qr-manual-input" class="qr-manual-label">Respaldo manual / pistola láser</label>
                            <p class="qr-manual-help">Pega o escanea la cadena firmada del QR y presiona Validar.</p>
                            <div class="qr-manual-row">
                                <input
                                    type="text"
                                    id="qr-manual-input"
                                    class="input-qr qr-manual-input"
                                    placeholder="Pega aquí el token QR firmado"
                                    autocomplete="off"
                                    autocapitalize="off"
                                    spellcheck="false"
                                >
                                <button type="button" id="btn-validar-manual" class="btn-primary qr-btn">Validar</button>
                            </div>
                        </div>
                    </div>

                    <div id="qr-feedback" class="qr-feedback" aria-live="polite" aria-atomic="true"></div>
                </div>
            </section>

            <!-- Historial de Fichas Validadas Hoy -->
            <section class="history-section">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: var(--space-12);">
                    <h3><?= $es_cocina ? 'Historial de Entregas de la Jornada Actual' : 'Fichas de Hoy' ?></h3>
                    <span style="font-size: 0.75rem; font-weight: 600; color: var(--text-secondary);">
                        Entregados: <?= $total_entregados ?>
                    </span>
                </div>

                <?php if (empty($historial)): ?>
                    <!-- Empty State (distingue "sin datos" de "sin resultados") -->
                    <div class="empty-state empty-state--vacio">
                        <?php if ($hay_filtro): ?>
                            <p style="font-size: 0.9375rem; font-weight: 700; color: var(--text-primary); margin: 0 0 var(--space-8);">
                                No se encontraron resultados para la búsqueda
                            </p>
                            <p style="font-size: 0.875rem; font-weight: 500; color: var(--text-secondary); margin: 0;">
                                Ninguna ficha de hoy coincide con “<?= htmlspecialchars($buscar_texto, ENT_QUOTES, 'UTF-8') ?>”.
                                <a href="admin_panel.php" style="color: var(--sena-green-dark); font-weight: 700;">Limpiar filtro</a>
                            </p>
                        <?php else: ?>
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true" style="width: 48px; height: 48px; color: #CBD5E1; margin: 0 auto 16px auto; display: block;">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                            </svg>
                            <p class="empty-state__title">No hay fichas registradas</p>
                            <p class="empty-state__text">Las validaciones del día aparecerán aquí.</p>
                        <?php endif; ?>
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

                <?php if ($total_paginas > 1): ?>
                    <nav class="pagination" aria-label="Paginación de fichas de hoy">
                        <?php if ($pagina > 1): ?>
                            <a class="pagination__link" rel="prev" href="<?= htmlspecialchars(admin_url_listado(['pagina' => $pagina - 1]), ENT_QUOTES, 'UTF-8') ?>">« Anterior</a>
                        <?php else: ?>
                            <span class="pagination__link pagination__link--disabled" aria-disabled="true">« Anterior</span>
                        <?php endif; ?>

                        <span class="pagination__info">
                            Página <?= (int) $pagina ?> de <?= (int) $total_paginas ?> · <?= (int) $total_registros ?> fichas
                        </span>

                        <?php if ($pagina < $total_paginas): ?>
                            <a class="pagination__link" rel="next" href="<?= htmlspecialchars(admin_url_listado(['pagina' => $pagina + 1]), ENT_QUOTES, 'UTF-8') ?>">Siguiente »</a>
                        <?php else: ?>
                            <span class="pagination__link pagination__link--disabled" aria-disabled="true">Siguiente »</span>
                        <?php endif; ?>
                    </nav>
                <?php endif; ?>
            </section>
            </div><!-- /tab-escaner -->


            <?php if ($es_admin): ?>
            <!-- Recargas de saldo: aprobación o rechazo exclusivo del administrador -->
            <div id="tab-caja" class="admin-tab-panel" role="tabpanel">
            <!-- Sección: Reservas Pendientes de Pago en Caja (Hoy) - Solo Administradores -->
            <?php if ($es_admin): ?>
            <section class="history-section" id="pendientes-caja">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: var(--space-12);">
                    <h3>Reservas Pendientes de Pago en Caja (Hoy)</h3>
                    <span style="font-size: 0.75rem; font-weight: 600; color: var(--text-secondary);">
                        <?= count($reservas_pendientes_caja) ?> en espera
                    </span>
                </div>
                <?php if (empty($reservas_pendientes_caja)): ?>
                    <div class="empty-state empty-state--vacio">
                        <p class="empty-state__title">No hay reservas pendientes de pago en caja hoy</p>
                        <p class="empty-state__text">Las reservas con estado pendiente de hoy aparecerán aquí.</p>
                    </div>
                <?php else: ?>
                    <div class="data-table-container">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Documento</th>
                                    <th>Nombre</th>
                                    <th>Ficha</th>
                                    <th>Hora Reserva</th>
                                    <th>Acción</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($reservas_pendientes_caja as $r): ?>
                                    <tr>
                                        <td><?= htmlspecialchars((string) ($r['documento'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars((string) ($r['nombre_completo'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars((string) ($r['ficha_aprendiz'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars(date('H:i', strtotime((string) ($r['hora_reserva'] ?? ''))), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td>
                                            <form action="admin_panel.php" method="POST" style="display:inline-block;" onsubmit="return confirm('¿Confirmar este pago?')">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="id_reserva" value="<?= (int) ($r['id'] ?? 0) ?>">
                                                <button type="submit" name="accion" value="pago_caja_confirmar" class="btn-primary" style="font-size:0.75rem;">Confirmar Pago</button>
                                            </form>
                                            <form action="admin_panel.php" method="POST" style="display:inline-block;" onsubmit="return confirm('¿Liberar cupo?')">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="id_reserva" value="<?= (int) ($r['id'] ?? 0) ?>">
                                                <button type="submit" name="accion" value="pago_caja_liberar" class="btn-outline-primary" style="font-size:0.75rem;">Liberar</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
                        </div><!-- /tab-caja -->
<?php endif; ?>

            <?php if ($es_admin): ?>
            <div id="tab-recargas" class="admin-tab-panel" role="tabpanel">
            <section class="history-section" id="recargas-saldo">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: var(--space-12);">
                    <h3>Recargas de Saldo</h3>
                    <span style="font-size: 0.75rem; font-weight: 600; color: var(--text-secondary);">
                        Pendientes: <span id="recargas-header-count"><?= $total_recargas_pendientes ?></span>
                    </span>
                </div>

                <?php if (empty($recargas_pendientes)): ?>
                    <div class="empty-state empty-state--vacio">
                        <p class="empty-state__title">No hay recargas pendientes</p>
                        <p class="empty-state__text">Las solicitudes de los aprendices aparecerán aquí para su aprobación.</p>
                    </div>
                <?php else: ?>
                    <div class="data-table-container">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Aprendiz</th>
                                    <th>Monto</th>
                                    <th>Método</th>
                                    <th>Referencia</th>
                                    <th>Fecha</th>
                                    <th>Estado</th>
                                    <th>Aprobado por</th>
                                    <th>Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recargas_pendientes as $recarga): ?>
                                    <?php
                                        $estado_r = (string) ($recarga['estado'] ?? 'pendiente');
                                        $es_pendiente_r = ($estado_r === 'pendiente');
                                        $estado_r_class = $estado_r === 'aprobada' ? 'status-badge--success' : ($estado_r === 'rechazada' ? 'status-badge--danger' : 'status-badge--warning');
                                        $estado_r_label = $estado_r === 'aprobada' ? 'Aprobada' : ($estado_r === 'rechazada' ? 'Rechazada' : 'Pendiente');
                                    ?>
                                    <tr>
                                        <td>
                                            <strong><?= htmlspecialchars((string) $recarga['nombre_completo'], ENT_QUOTES, 'UTF-8') ?></strong><br>
                                            <span style="font-size: 0.75rem; color: var(--text-secondary);">
                                                DOC. <?= htmlspecialchars((string) $recarga['documento'], ENT_QUOTES, 'UTF-8') ?>
                                                · Saldo: $<?= number_format((int) $recarga['saldo_cop'], 0, ',', '.') ?>
                                            </span>
                                        </td>
                                        <td style="font-weight: 700; font-variant-numeric: tabular-nums;">
                                            $<?= number_format((int) $recarga['monto_cop'], 0, ',', '.') ?> COP
                                        </td>
                                        <td><?= ($recarga['metodo'] ?? '') === 'efectivo' ? 'Efectivo en caja' : htmlspecialchars((string) ($recarga['metodo'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td style="max-width: 180px; word-break: break-word;">
                                            <?= !empty($recarga['referencia']) ? htmlspecialchars((string) $recarga['referencia'], ENT_QUOTES, 'UTF-8') : '—' ?>
                                            <?php if (!empty($recarga['comprobante_ruta'])): ?>
                                                <a class="comprobante-link" href="ver_comprobante.php?id=<?= (int) $recarga['id'] ?>"
                                                   target="_blank" rel="noopener noreferrer">Ver pantallazo</a>
                                            <?php endif; ?>
                                        </td>
                                        <td style="white-space: nowrap;">
                                            <?php if (!empty($recarga['creado_en'])): ?>
                                                <?= htmlspecialchars(date('d/m/Y h:i A', strtotime((string) $recarga['creado_en'])), ENT_QUOTES, 'UTF-8') ?>
                                            <?php else: ?>
                                                —
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="status-badge <?= $estado_r_class ?>">
                                                <?= $estado_r_label ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php if (!empty($recarga['aprobador_nombre'])): ?>
                                                <?= htmlspecialchars((string) $recarga['aprobador_nombre'], ENT_QUOTES, 'UTF-8') ?>
                                                <?php if (!empty($recarga['procesado_en'])): ?>
                                                    <br><span style="font-size:0.75rem;color:var(--text-secondary);"><?= htmlspecialchars(date('d/m/Y h:i A', strtotime((string) $recarga['procesado_en'])), ENT_QUOTES, 'UTF-8') ?></span>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <span style="color: var(--text-secondary);">—</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($es_pendiente_r): ?>
                                                <form method="POST" action="procesar_recarga.php" class="recarga-acciones">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="recarga_id" value="<?= (int) $recarga['id'] ?>">
                                                    <button type="submit" name="accion" value="aprobar" class="btn-primary recarga-acciones__btn">Aprobar</button>
                                                    <button type="submit" name="accion" value="rechazar" class="btn-outline-primary recarga-acciones__btn recarga-acciones__btn--rechazar">Rechazar</button>
                                                </form>
                                            <?php elseif ($estado_r === 'aprobada'): ?>
                                                <span class="status-badge status-badge--success">✓ Aprobada</span>
                                            <?php else: ?>
                                                <span class="status-badge status-badge--danger">✗ Rechazada</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
                        </div><!-- /tab-recargas -->
<?php endif; ?>


            <div id="tab-analitica" class="admin-tab-panel" role="tabpanel">
                <?php if ($es_admin): ?>
                <section class="history-section" aria-labelledby="analytics-title">
                    <div class="section-header">
                        <div class="section-header__left">
                            <h2 id="analytics-title" class="section-title">Estadísticas de Hoy</h2>
                        </div>
                        <div class="section-header__right">
                            <button type="button" class="btn btn-sm btn-outline-primary" id="btn-export-analytics-csv">Exportar CSV</button>
                        </div>
                    </div>
                    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;margin-bottom:20px;">
                        <div class="card" style="padding:16px;"><div style="font-size:.8rem;color:#666;">Entregados</div><div style="font-size:1.6rem;font-weight:700;"><?= (int)($total_entregados ?? 0) ?></div></div>
                        <div class="card" style="padding:16px;"><div style="font-size:.8rem;color:#666;">Pendientes</div><div style="font-size:1.6rem;font-weight:700;"><?= (int)($total_pendientes ?? 0) ?></div></div>
                        <div class="card" style="padding:16px;"><div style="font-size:.8rem;color:#666;">Cancelados</div><div style="font-size:1.6rem;font-weight:700;"><?= (int)($total_cancelados ?? 0) ?></div></div>
                        <div class="card" style="padding:16px;"><div style="font-size:.8rem;color:#666;">Saldo recargado hoy</div><div style="font-size:1.6rem;font-weight:700;">$<?= number_format((float)($total_saldo_recargado_hoy ?? 0), 0, ',', '.') ?></div></div>
                    </div>
                    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:16px;">
                        <div class="card" style="padding:16px;"><h3 style="margin:0 0 12px;font-size:.9rem;">Entregas por hora</h3><div style="position:relative;height:260px;"><canvas id="chart-entregas-hora"></canvas></div></div>
                        <div class="card" style="padding:16px;"><h3 style="margin:0 0 12px;font-size:.9rem;">Modalidad de pago</h3><div style="position:relative;height:260px;"><canvas id="chart-modalidad-pago"></canvas></div></div>
                    </div>
                </section>
                <!-- charts initialized by bottom script -->
                <?php endif; ?>
            </div><!-- /tab-analitica -->

            <div id="tab-auditoria" class="admin-tab-panel" role="tabpanel">
            <!-- Auditoría: Últimos Movimientos del Sistema -->
            <section class="history-section">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: var(--space-12);">
                    <h3>Últimos Movimientos</h3>
                    <span style="font-size: 0.75rem; font-weight: 600; color: var(--text-secondary);">
                        Registro de auditoría
                    </span>
                </div>

                <?php if (empty($movimientos)): ?>
                    <!-- Empty State (distingue "sin datos" de "sin resultados") -->
                    <div class="empty-state empty-state--vacio">
                        <?php if ($hay_filtro): ?>
                            <p style="font-size: 0.9375rem; font-weight: 700; color: var(--text-primary); margin: 0 0 var(--space-8);">
                                No se encontraron resultados para la búsqueda
                            </p>
                            <p style="font-size: 0.875rem; font-weight: 500; color: var(--text-secondary); margin: 0;">
                                Ningún movimiento de auditoría coincide con “<?= htmlspecialchars($buscar_texto, ENT_QUOTES, 'UTF-8') ?>”.
                                <a href="admin_panel.php" style="color: var(--sena-green-dark); font-weight: 700;">Limpiar filtro</a>
                            </p>
                        <?php else: ?>
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true" style="width: 48px; height: 48px; color: #CBD5E1; margin: 0 auto 16px auto; display: block;">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                            </svg>
                            <p class="empty-state__title">No hay movimientos registrados</p>
                            <p class="empty-state__text">La actividad del sistema aparecerá aquí.</p>
                        <?php endif; ?>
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

                <?php if ($total_paginas_aud > 1): ?>
                    <nav class="pagination" aria-label="Paginación de movimientos de auditoría">
                        <?php if ($pagina_aud > 1): ?>
                            <a class="pagination__link" rel="prev" href="<?= htmlspecialchars(admin_url_listado(['pagina_aud' => $pagina_aud - 1]), ENT_QUOTES, 'UTF-8') ?>">« Anterior</a>
                        <?php else: ?>
                            <span class="pagination__link pagination__link--disabled" aria-disabled="true">« Anterior</span>
                        <?php endif; ?>

                        <span class="pagination__info">
                            Página <?= (int) $pagina_aud ?> de <?= (int) $total_paginas_aud ?> · <?= (int) $total_auditoria ?> movimientos
                        </span>

                        <?php if ($pagina_aud < $total_paginas_aud): ?>
                            <a class="pagination__link" rel="next" href="<?= htmlspecialchars(admin_url_listado(['pagina_aud' => $pagina_aud + 1]), ENT_QUOTES, 'UTF-8') ?>">Siguiente »</a>
                        <?php else: ?>
                            <span class="pagination__link pagination__link--disabled" aria-disabled="true">Siguiente »</span>
                        <?php endif; ?>
                    </nav>
                <?php endif; ?>
            </section>
            <?php endif; ?>
            </div><!-- /tab-auditoria -->

                </main>

    </div>

    <!-- Buscador: debounce de 300 ms antes de filtrar en el servidor -->
    <script>
    (function () {
        'use strict';

        var input = document.getElementById('buscador');
        if (!input) {
            return;
        }

        var DEBOUNCE_MS = 300;
        var temporizador = null;

        // Al cargar con un filtro activo: foco y cursor al final, para que el
        // usuario pueda seguir escribiendo donde se quedó.
        if (input.value.trim() !== '') {
            input.focus();
            var fin = input.value.length;
            try {
                input.setSelectionRange(fin, fin);
            } catch (error) {
                // Algunos tipos de input no admiten setSelectionRange; el foco basta.
            }
        }

        function aplicarFiltro() {
            // Toda búsqueda nueva reinicia la paginación de ambos listados a 1.
            var destino = 'admin_panel.php?buscar=' + encodeURIComponent(input.value.trim())
                + '&pagina=1&pagina_aud=1';
            window.location.assign(destino);
        }

        // Debounce: solo se navega cuando el usuario deja de escribir 300 ms.
        input.addEventListener('input', function () {
            window.clearTimeout(temporizador);
            temporizador = window.setTimeout(aplicarFiltro, DEBOUNCE_MS);
        });

        // Enter envía el formulario GET al instante: se cancela el temporizador
        // pendiente para no lanzar dos navegaciones seguidas.
        if (input.form) {
            input.form.addEventListener('submit', function () {
                window.clearTimeout(temporizador);
            });
        }
    })();
    </script>
  <style>
    .qr-station-card{background:var(--surface,#fff);border:2px solid var(--border,#E2E8F0);border-radius:16px;padding:var(--space-24);margin-bottom:var(--space-24);box-shadow:0 4px 12px rgba(0,0,0,.05)}
    .qr-station-header{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap;margin-bottom:20px}
    .qr-station-kicker{margin:0 0 4px;font-size:.75rem;font-weight:700;letter-spacing:.04em;color:var(--sena-green-dark,#39A900);text-transform:uppercase}
    .qr-station-title{margin:0;font-size:1.5rem;color:var(--sena-green-dark,#2d8600)}
    .qr-station-subtitle{margin:6px 0 0;font-size:.875rem;color:var(--text-secondary,#475569);max-width:60ch}
    .qr-station-controls{display:flex;gap:8px;flex-wrap:wrap}
    .qr-btn{min-width:160px}
    .qr-station-body{display:flex;flex-direction:column;gap:24px}
    .qr-reader-wrap{max-width:520px;width:100%;margin:0 auto}
    .qr-reader{width:100%;max-width:560px;aspect-ratio:4/3;min-height:300px;border-radius:8px;overflow:hidden;background:#0f172a}
    .qr-reader video,.qr-reader img{border-radius:8px}
    .qr-reader-hint{margin:8px 0 0;font-size:.8125rem;color:var(--text-secondary,#475569)}
    .qr-manual-wrap{background:#f8fafc;border:1px solid var(--border,#E2E8F0);border-radius:12px;padding:16px}
    .qr-manual-label{display:block;font-size:.8125rem;font-weight:700;color:var(--text-primary,#0f172a);margin-bottom:4px}
    .qr-manual-help{margin:0 0 12px;font-size:.8125rem;color:var(--text-secondary,#475569)}
    .qr-manual-row{display:flex;gap:0.5rem;flex-wrap:wrap}
    .qr-manual-input{flex:1;min-width:220px}
    .qr-feedback{margin-top:16px;padding:14px 16px;border-radius:10px;font-size:.9375rem;font-weight:600;display:none}
    .qr-feedback.is-visible{display:block}
    .qr-feedback--success{background:#DCFCE7;color:#0B3B1E;border:1px solid #16A34A}
    .qr-feedback--error{background:#FEE2E2;color:#991B1B;border:1px solid #DC2626}
    .qr-feedback--info{background:#eff6ff;color:#1e40af;border:1px solid #bfdbfe}
    .qr-feedback--warn{background:#FEF3C7;color:#92400E;border:2px solid #F59E0B}
    .qr-feedback__title{font-size:1rem;font-weight:800;margin:0 0 4px;line-height:1.3}
    .qr-feedback__detail{font-size:.9375rem;font-weight:600;margin-top:2px}
    .qr-feedback__meta{font-size:.8125rem;font-weight:500;margin-top:6px;opacity:.95}
    @media (max-width:900px){.qr-station-body{flex-direction:column}.qr-reader-wrap{max-width:none}}
    @media (max-width:480px){.qr-btn{width:100%;min-width:0}}
  </style>
  <script src="assets/js/html5-qrcode.min.js"></script>
  <script>
  (function() {
    var station = document.getElementById('qr-station');
    if (!station) return;
    var btnActivar = document.getElementById('btn-activar-camara');
    var btnDetener = document.getElementById('btn-detener-camara');
    var btnManual = document.getElementById('btn-validar-manual');
    var inputManual = document.getElementById('qr-manual-input');
    var feedback = document.getElementById('qr-feedback');
    var readerId = 'qr-reader';
    var html5QrCode = null;
    var cameraActive = false;
    var processing = false;
    var lastScanValue = '';
    var lastScanAt = 0;
    var COOLDOWN_MS = 2500;
    // Memoria anti-rebote de éxitos: si el mismo token se valida bien, no se
    // vuelve a llamar al servidor durante 15 segundos.
    var lastSuccessToken = null;
    var lastSuccessTime = 0;
    var ANTI_REBOTE_MS = 15000;

    function beepInfo() {
      try {
        var Ctx = window.AudioContext || window.webkitAudioContext;
        if (!Ctx) return;
        var ctx = new Ctx();
        function tone(startMs, freq, durMs) {
          var osc = ctx.createOscillator();
          var gain = ctx.createGain();
          osc.type = 'sine';
          osc.frequency.value = freq;
          gain.gain.value = 0.06;
          osc.connect(gain);
          gain.connect(ctx.destination);
          osc.start(ctx.currentTime + startMs/1000);
          osc.stop(ctx.currentTime + (startMs + durMs)/1000);
        }
        tone(0, 523, 120);
        tone(180, 523, 120);
        setTimeout(function(){ try { ctx.close(); } catch(e){} }, 480);
      } catch(e) {}
    }

    function mostrarYaEscaneado() {
      feedback.className = 'qr-feedback is-visible qr-feedback--warn';
      feedback.style.background = '#FEF3C7';
      feedback.style.borderColor = '#F59E0B';
      feedback.style.color = '#92400E';
      feedback.innerHTML = '';
      var t = document.createElement('div');
      t.className = 'qr-feedback__title';
      t.textContent = 'ℹ️ CÓDIGO QR YA ESCANEADO';
      feedback.appendChild(t);
      var d = document.createElement('div');
      d.className = 'qr-feedback__detail';
      d.textContent = 'Este almuerzo ya fue entregado hoy.';
      feedback.appendChild(d);
      if (navigator.vibrate) { try { navigator.vibrate(100); } catch(e){} }
      beepInfo();
    }

    function showFeedback(type, title, detail, metaHtml) {
      feedback.className = 'qr-feedback is-visible qr-feedback--' + type;
      feedback.style.background = '';
      feedback.style.borderColor = '';
      feedback.style.color = '';
      feedback.innerHTML = '';
      var t = document.createElement('div');
      t.className = 'qr-feedback__title';
      t.textContent = title;
      feedback.appendChild(t);
      if (detail) {
        var d = document.createElement('div');
        d.className = 'qr-feedback__detail';
        d.textContent = detail;
        feedback.appendChild(d);
      }
      if (metaHtml) {
        var m = document.createElement('div');
        m.className = 'qr-feedback__meta';
        m.innerHTML = metaHtml;
        feedback.appendChild(m);
      }
    }

    function setProcessing(state) {
      processing = state;
      if (btnManual) { btnManual.disabled = state; btnManual.textContent = state ? 'Validando...' : 'Validar'; }
      if (inputManual) { inputManual.disabled = state; }
    }

    function beepSuccess() {
      try {
        var Ctx = window.AudioContext || window.webkitAudioContext;
        if (!Ctx) return;
        var ctx = new Ctx();
        var osc = ctx.createOscillator();
        var gain = ctx.createGain();
        osc.type = 'sine';
        osc.frequency.value = 880;
        gain.gain.value = 0.08;
        osc.connect(gain);
        gain.connect(ctx.destination);
        osc.start();
        setTimeout(function(){ osc.stop(); ctx.close(); }, 150);
      } catch(e) {}
    }

    function beepError() {
      try {
        var Ctx = window.AudioContext || window.webkitAudioContext;
        if (!Ctx) return;
        var ctx = new Ctx();
        function tone(startMs, freq, durMs) {
          var osc = ctx.createOscillator();
          var gain = ctx.createGain();
          osc.type = 'sine';
          osc.frequency.value = freq;
          gain.gain.value = 0.08;
          osc.connect(gain);
          gain.connect(ctx.destination);
          osc.start(ctx.currentTime + startMs/1000);
          osc.stop(ctx.currentTime + (startMs + durMs)/1000);
        }
        tone(0, 220, 150);
        tone(220, 220, 150);
        setTimeout(function(){ try { ctx.close(); } catch(e){} }, 500);
      } catch(e) {}
    }

    function escapeHtml(s) {
      return String(s == null ? '' : s)
        .replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')
        .replace(/"/g,'&quot;').replace(/'/g,'&#39;');
    }

    function prependDeliveryRow(d) {
      var table = document.querySelector('.history-section .data-table tbody');
      if (!table) {
        var container = document.querySelector('.history-section .table-container');
        if (container) {
          container.innerHTML = '<table class="data-table"><thead><tr><th>Estado</th><th>Código</th><th>Aprendiz</th><th>Jornada</th><th>Hora</th></tr></thead><tbody></tbody></table>';
          table = container.querySelector('tbody');
        }
      }
      if (!table) return;
      var empty = document.querySelector('.history-section .empty-state');
      if (empty) {
        var c = empty.closest('.table-container') || empty.parentNode;
        c.innerHTML = '<table class="data-table"><thead><tr><th>Estado</th><th>Código</th><th>Aprendiz</th><th>Jornada</th><th>Hora</th></tr></thead><tbody></tbody></table>';
        table = c.querySelector('tbody');
      }
      var tr = document.createElement('tr');
      tr.style.backgroundColor = '#f0fdf4';
      function mkTd(html, style, text) {
        var cell = document.createElement('td');
        if (style) cell.setAttribute('style', style);
        if (html) cell.innerHTML = html; else cell.textContent = text || '';
        return cell;
      }
      tr.appendChild(mkTd('<span style="display:inline-block;padding:4px 8px;border-radius:9999px;background:rgba(57,169,0,.1);color:var(--sena-green-dark);font-size:.75rem;font-weight:700;">Entregado</span>', null, null));
      tr.appendChild(mkTd(null, 'font-weight:700;', '#' + String(d.consecutivo || '')));
      tr.appendChild(mkTd(null, null, d.aprendiz || ''));
      tr.appendChild(mkTd(null, null, d.jornada || '—'));
      tr.appendChild(mkTd(null, 'font-variant-numeric:tabular-nums;', d.hora || ''));
      table.insertBefore(tr, table.firstChild);
    }

    function canjearQr(qrValor) {
      var now = Date.now();
      if (processing) return;
      if (qrValor === lastScanValue && (now - lastScanAt) < COOLDOWN_MS) return;
      if ((now - lastScanAt) < COOLDOWN_MS) return;
      // Anti-rebote tras éxito: el mismo código validado hace menos de 15 s se
      // omite silenciosamente, sin fetch ni tarjetas nuevas.
      if (lastSuccessToken !== null && qrValor === lastSuccessToken && (now - lastSuccessTime) < ANTI_REBOTE_MS) return;
      processing = true;
      lastScanValue = qrValor;
      lastScanAt = now;
      setProcessing(true);
      showFeedback('info', 'Validando firma QR...', 'Validando firma del código QR en el servidor.');
      fetch('api/v1/canjear.php', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': <?php echo json_encode(csrf_token(), JSON_UNESCAPED_UNICODE); ?>
        },
        body: JSON.stringify({ qr_signed_token: qrValor })
      }).then(function(res) {
        return res.json().catch(function(){ return null; }).then(function(json){ return { ok: res.ok, status: res.status, json: json }; });
      }).then(function(result) {
        var json = result.json || {};
        if (result.ok && json.success) {
          var d = json.data || {};
          var nombre = d.aprendiz || 'Aprendiz';
          var documento = d.documento ? ('Doc: ' + d.documento) : '';
          var programa = d.programa ? ('Programa: ' + d.programa) : '';
          var consecutivo = d.consecutivo ? ('Consecutivo: #' + d.consecutivo) : '';
          var hora = d.hora ? ('Hora: ' + d.hora) : '';
          var meta = [documento, programa, consecutivo, hora].filter(Boolean).map(escapeHtml).join(' · ');
          showFeedback('success', '✅ QR AUTÉNTICO · ALMUERZO ENTREGADO', nombre, meta);
          lastSuccessToken = qrValor;
          lastSuccessTime = Date.now();
          if (navigator.vibrate) { try { navigator.vibrate(200); } catch(e){} }
          beepSuccess();
          prependDeliveryRow(d);
          if (inputManual && inputManual.value.trim() === qrValor.trim()) inputManual.value = '';
        } else if (!result.ok && result.status === 409) {
          // Ya entregada (ALREADY_REDEEMED): tarjeta informativa ámbar, no roja.
          mostrarYaEscaneado();
          lastSuccessToken = qrValor;
          lastSuccessTime = Date.now();
          if (inputManual && inputManual.value.trim() === qrValor.trim()) inputManual.value = '';
        } else {
          // Rojo reservado para firma HMAC inválida (422), reserva no pagada o
          // token manipulado; cualquier otro error de validación.
          var motivo = json.error || json.code || ('Error HTTP ' + result.status);
          showFeedback('error', '❌ QR RECHAZADO', String(motivo), '');
          if (navigator.vibrate) { try { navigator.vibrate([150, 80, 150]); } catch(e){} }
          beepError();
        }
      }).catch(function() {
        showFeedback('error', '❌ QR RECHAZADO', 'Error de conexión al validar el QR.', '');
        if (navigator.vibrate) { try { navigator.vibrate([150, 80, 150]); } catch(e){} }
        beepError();
      }).then(function() {
        var elapsed = Date.now() - now;
        var wait = COOLDOWN_MS - elapsed;
        setTimeout(function(){ setProcessing(false); }, wait > 0 ? wait : 0);
      });
    }

    function startCamera() {
      if (cameraActive) return;
      if (typeof Html5Qrcode === 'undefined') {
        showFeedback('error', 'No se pudo cargar el lector QR.', 'Verifica que assets/js/html5-qrcode.min.js esté disponible.');
        return;
      }

      function computeQrBox(viewfinderWidth, viewfinderHeight) {
        var minEdge = Math.min(viewfinderWidth, viewfinderHeight);
        var size = Math.floor(minEdge * 0.85);
        return { width: size, height: size };
      }

      function onScanSuccess(decodedText) {
        canjearQr(decodedText);
      }

      function onScanFailure() {}

      var hdCameraConfig = {
        facingMode: "environment",
        width: { ideal: 1280 },
        height: { ideal: 720 },
        advanced: [{ focusMode: "continuous" }]
      };
      var fallbackCameraConfig = { facingMode: "environment" };
      var scanConfig = {
        fps: 25,
        disableFlip: true,
        qrbox: computeQrBox
      };

      function startWithConfig(cameraConfig, allowFallback) {
        html5QrCode = new Html5Qrcode(readerId, {
          experimentalFeatures: { useBarCodeDetectorIfSupported: true },
          verbose: false
        });
        return html5QrCode.start(cameraConfig, scanConfig, onScanSuccess, onScanFailure)
          .then(function() {
            cameraActive = true;
            btnActivar.style.display = 'none';
            btnDetener.style.display = '';
            showFeedback('info', 'Cámara activa.', 'Apunta al código QR del comprobante.');
          })
          .catch(function(err) {
            var stopPromise = Promise.resolve();
            try {
              if (html5QrCode && cameraActive) {
                stopPromise = html5QrCode.stop().then(function() { return html5QrCode.clear(); }).catch(function() { try { html5QrCode.clear(); } catch(e) {} });
              } else if (html5QrCode) {
                try { html5QrCode.clear(); } catch(e) {}
              }
            } catch(e) {}
            return stopPromise.then(function() {
              cameraActive = false;
              html5QrCode = null;
              if (allowFallback) {
                return startWithConfig(fallbackCameraConfig, false);
              }
              btnActivar.style.display = '';
              btnDetener.style.display = 'none';
              var detail = (err && err.name) ? (err.name + (err.message ? ': ' + err.message : '')) : 'Verifica permisos del navegador.';
              showFeedback('error', 'No se pudo activar la cámara.', detail);
            });
          });
      }

      startWithConfig(hdCameraConfig, true);
    }

    function stopCamera() {
      if (!html5QrCode || !cameraActive) {
        cameraActive = false;
        btnActivar.style.display = '';
        btnDetener.style.display = 'none';
        return;
      }
      html5QrCode.stop().then(function() { return html5QrCode.clear(); }).catch(function(){}).then(function() {
        cameraActive = false;
        html5QrCode = null;
        btnActivar.style.display = '';
        btnDetener.style.display = 'none';
        showFeedback('info', 'Cámara detenida.', 'Puedes activarla nuevamente cuando lo necesites.');
      });
    }

    if (btnActivar) btnActivar.addEventListener('click', startCamera);
    if (btnDetener) btnDetener.addEventListener('click', stopCamera);
    if (btnManual) btnManual.addEventListener('click', function() {
      var val = inputManual ? inputManual.value.trim() : '';
      if (!val) { showFeedback('error', 'Ingresa un código QR para validar.', 'Pega la cadena firmada del comprobante.'); if (inputManual) inputManual.focus(); return; }
      canjearQr(val);
    });
    if (inputManual) inputManual.addEventListener('keydown', function(e) {
      if (e.key === 'Enter') { e.preventDefault(); if (btnManual) btnManual.click(); }
    });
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
  (function() {
    // Encuesta de estado en tiempo real cada 4 s. Se pausa cuando la pestaña
    // está oculta (document.hidden === true) y se reanuda al volver.
    var POLL_MS = 4000;
    var timer = null;
    var actualizando = false;

    function esRolConContadores() {
      var el = document.getElementById('stat-total');
      return !!el;
    }

    function estanEditandoInput() {
      var a = document.activeElement;
      return !!(a && (a.tagName === 'INPUT' || a.tagName === 'TEXTAREA' || a.tagName === 'SELECT') && a.type !== 'submit');
    }

    function setTexto(id, valor) {
      var el = document.getElementById(id);
      if (el && el.textContent !== String(valor)) el.textContent = String(valor);
    }

    function renderRecargasPendientes(lista) {
      if (!Array.isArray(lista)) return;
      var section = document.getElementById('recargas-saldo');
      if (!section) return;
      var total = lista.length;
      setTexto('recargas-header-count', total);
      setTexto('sidebar-recargas-count', total);

      // Si el administrador está editando un input, no tocar el DOM de la
      // sección para no robar el foco; solo actualizar los contadores.
      if (estanEditandoInput()) return;

      var contenedor = section.querySelector('.data-table-container');
      var vacio = section.querySelector('.empty-state');
      if (total === 0) {
        if (contenedor) contenedor.remove();
        if (!vacio) {
          section.insertAdjacentHTML('beforeend',
            '<div class="empty-state empty-state--vacio">' +
            '<p class="empty-state__title">No hay recargas pendientes</p>' +
            '<p class="empty-state__text">Las solicitudes de los aprendices aparecerán aquí para su aprobación.</p>' +
            '</div>');
        }
        return;
      }
      if (vacio) vacio.remove();
      var filasActuales = section.querySelectorAll('tbody tr').length;
      if (contenedor && filasActuales === total) {
        // Mismo número de pendientes: solo refrescar el contador de la cabecera.
        return;
      }
      if (contenedor && contenedor.dataset.pollSnap === String(total)) return;
      if (contenedor) contenedor.remove();

      var csrfAttr = document.querySelector('.recarga-acciones input[type=hidden][name=csrftoken], .recarga-acciones input[type=hidden][name=codigo_csrf]');
      var csrfValue = csrfAttr ? csrfAttr.getAttribute('value') : (window.CSRF_TOKEN || '');
      var csrfName = csrfAttr ? (csrfAttr.getAttribute('name') || 'csrftoken') : 'csrftoken';

      var html = '<div class="data-table-container"><table class="data-table"><thead><tr>' +
        '<th>Aprendiz</th><th>Monto</th><th>Método</th><th>Referencia</th><th>Fecha</th><th>Estado</th><th>Aprobado por</th><th>Acciones</th>' +
        '</tr></thead><tbody>';
      lista.forEach(function(r) {
        var doc = r.documento ? 'DOC. ' + escapeHtmlHtml(r.documento) : '';
        var saldo = '$' + Number(r.saldo_cop || 0).toLocaleString('es-CO');
        var ref = r.referencia ? escapeHtmlHtml(r.referencia) : '—';
        if (r.comprobante_ruta) {
          ref += ' <a class="comprobante-link" href="ver_comprobante.php?id=' + Number(r.id || 0) + '" target="_blank" rel="noopener noreferrer">Ver pantallazo</a>';
        }
        var fecha = r.creado_en ? escapeHtmlHtml(r.creado_en) : '';
        var estado = escapeHtmlHtml(r.estado || 'pendiente');
        var estadoClass = estado === 'aprobada' ? 'status-badge--success' : (estado === 'rechazada' ? 'status-badge--danger' : 'status-badge--warning');
        var estadoLabel = estado === 'aprobada' ? 'Aprobada' : (estado === 'rechazada' ? 'Rechazada' : 'Pendiente');
        var aprobador = '';
        if (r.aprobador_nombre) {
          aprobador = escapeHtmlHtml(r.aprobador_nombre);
          if (r.procesado_en) {
            aprobador += '<br><span style="font-size:0.75rem;color:var(--text-secondary);">' + escapeHtmlHtml(r.procesado_en) + '</span>';
          }
        } else {
          aprobador = '<span style="color: var(--text-secondary);">—</span>';
        }
        var accion = '';
        if (estado === 'pendiente') {
          accion = '<form method="POST" action="procesar_recarga.php" class="recarga-acciones">' +
            '<input type="hidden" name="' + escapeHtmlHtml(csrfName) + '" value="' + escapeHtmlHtml(csrfValue) + '">' +
            '<input type="hidden" name="recarga_id" value="' + Number(r.id || 0) + '">' +
            '<button type="submit" name="accion" value="aprobar" class="btn-primary recarga-acciones__btn">Aprobar</button>' +
            '<button type="submit" name="accion" value="rechazar" class="btn-outline-primary recarga-acciones__btn recarga-acciones__btn--rechazar">Rechazar</button>' +
          '</form>';
        } else if (estado === 'aprobada') {
          accion = '<span class="status-badge status-badge--success">✓ Aprobada</span>';
        } else {
          accion = '<span class="status-badge status-badge--danger">✗ Rechazada</span>';
        }
        html += '<tr>' +
          '<td><strong>' + escapeHtmlHtml(r.nombre_completo || '') + '</strong><br>' +
          '<span style="font-size:0.75rem;color:var(--text-secondary);">' + doc + ' · Saldo: ' + saldo + '</span></td>' +
          '<td><strong>$' + Number(r.monto_cop || 0).toLocaleString('es-CO') + '</strong></td>' +
          '<td>' + (r.metodo === 'efectivo' ? 'Efectivo en caja' : escapeHtmlHtml(r.metodo || '—')) + '</td>' +
          '<td>' + ref + '</td>' +
          '<td>' + fecha + '</td>' +
          '<td><span class="status-badge ' + estadoClass + '">' + estadoLabel + '</span></td>' +
          '<td>' + aprobador + '</td>' +
          '<td>' + accion + '</td>' +
        '</tr>';
      });
      html += '</tbody></table></div>';
      var nuevo = document.createElement('div');
      nuevo.innerHTML = html;
      var nodo = nuevo.firstElementChild;
      nodo.dataset.pollSnap = String(total);
      section.appendChild(nodo);
    }

    function escapeHtmlHtml(s) {
      return String(s == null ? '' : s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
    }
    function escapeAttr(s) { return escapeHtmlHtml(s); }

    function encuesta() {
      if (actualizando) return;
      actualizando = true;
      fetch('api/v1/estado_tiempo_real.php', {
        method: 'GET',
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json' }
      })
        .then(function(res) {
          if (!res.ok) throw new Error('HTTP ' + res.status);
          return res.json();
        })
        .then(function(json) {
          if (!json || json.success !== true) return;
          if (esRolConContadores() && json.contadores) {
            setTexto('stat-total', json.contadores.total);
            setTexto('stat-entregados', json.contadores.entregados);
            setTexto('stat-pendientes', json.contadores.pendientes);
          }
          if (json.recargas_pendientes) {
            renderRecargasPendientes(json.recargas_pendientes);
          }
        })
        .catch(function() { /* silencio: reintento en el próximo ciclo */ })
        .then(function() { actualizando = false; });
    }

    function iniciar() {
      if (timer) return;
      timer = setInterval(function() {
        if (document.hidden === true) return;
        encuesta();
      }, POLL_MS);
      document.addEventListener('visibilitychange', function() {
        if (document.hidden === false) encuesta();
      });
      encuesta();
    }

    iniciar();
  })();
  </script>

    <!-- Tab switching via hash and panel visibility -->
    <script>
    document.addEventListener('DOMContentLoaded', function() {
        // Hilfestellung: TABS ADMIN WHITELIST
        var TABS_ADMIN = ['tab-escaner','tab-caja','tab-recargas','tab-analitica','tab-auditoria'];
        
        function activateTab(tabId) {
            // Validar en whitelist
            if (!TABS_ADMIN.includes(tabId)) tabId = 'tab-escaner';
            
            // Actualizar links
            document.querySelectorAll('.admin-tab-link').forEach(function(l) {
                l.classList.toggle('is-active', l.getAttribute('data-tab')===tabId);
                l.setAttribute('aria-selected', l.getAttribute('data-tab')===tabId);
            });
            // Actualizar paneles
            document.querySelectorAll('.admin-tab-panel').forEach(function(p) {
                p.classList.remove('is-active','d-block');
                p.style.display = 'none';
            });
            var target = document.getElementById(tabId);
            if (target) { target.classList.add('is-active'); target.style.display = 'block'; }
            
            // history.replaceState sin recargar
            history.replaceState(null, '', '#'+tabId);
        }
        
        // Click handlers en la barra de tabs
        document.querySelectorAll('.admin-tab-link').forEach(function(link) {
            link.addEventListener('click', function(e) {
                var tid = this.getAttribute('data-tab');
                activateTab(tid);
                e.preventDefault();
            });
        });
        
        // Al cargar, activar pestaña según hash
        var hash = window.location.hash;
        if (hash) {
            var btn = document.querySelector('a[data-tab="'+hash.slice(1)+'"]');
            if (btn) activateTab(hash.slice(1));
            else history.replaceState(null, '', '#tab-escaner');
        } else {
            // Fallback: primero link activo
            var first = document.querySelector('.admin-tab-link.is-active');
            if (!first) activateTab('tab-escaner');
        }
    });
    </script>

    <!-- Buscador global: filtrado cliente sin recargar -->
    <script>
    (function(){
        'use strict';
        var input = document.getElementById('buscador');
        if (!input) return;
        
        var debounceTimeout = null;
        
        function filtrarFilas(){
            var termino = input.value.trim().toLowerCase();
            var tablas = document.querySelectorAll('.data-table tbody tr');
            tablas.forEach(function(fila){
                var texto = fila.textContent.toLowerCase();
                if (texto.includes(termino)){
                    fila.style.display = '';
                } else {
                    fila.style.display = 'none';
                }
            });
        }
        
        input.addEventListener('input', function(){
            if (debounceTimeout) clearTimeout(debounceTimeout);
            debounceTimeout = setTimeout(filtrarFilas, 300);
        });
        
        var limpiarBtn = document.getElementById('buscador-limpiar');
        if (limpiarBtn) limpiarBtn.addEventListener('click', function(){
            input.value = '';
            filtrarFilas();
        });
        
        // Enter no submit
        if (input.form) input.form.addEventListener('submit', function(e){ e.preventDefault(); });
    })();
    </script>

    <script src="assets/js/chart.umd.min.js"></script>
    <!-- Resize charts when analytics tab is activated -->
    <script>
    (function(){
        var horaLabels = <?= json_encode($chart_horas_labels ?? []) ?>;
        var horaData = <?= json_encode($chart_horas_valores ?? []) ?>;
        var modLabels = <?= json_encode($chart_mod_labels ?? ['Efectivo','Saldo']) ?>;
        var modData = <?= json_encode($chart_mod_valores ?? [0,0]) ?>;
        
        var chartHora=null, chartMod=null;
        
        function buildCharts(){
            if (typeof Chart==='undefined') return;
            var ctxH = document.getElementById('chart-entregas-hora');
            var ctxM = document.getElementById('chart-modalidad-pago');
            if (ctxH && !chartHora){
                chartHora = new Chart(ctxH, {
                    type: 'bar',
                    data: { labels: horaLabels, datasets: [{ label: 'Entregas', data: horaData, backgroundColor: 'rgba(53,162,235,0.5)', borderColor: 'rgba(53,162,235,1)', borderWidth: 1 }] },
                    options: { responsive: true, maintainAspectRatio: false, scales: { y: { beginAtZero: true, ticks: { precision: 0 } } } }
                });
            }
            if (ctxM && !chartMod){
                chartMod = new Chart(ctxM, {
                    type: 'doughnut',
                    data: { labels: modLabels, datasets: [{ data: modData, backgroundColor: ['#35a2eb','#ffc107','#28a745','#dc3545'] }] },
                    options: { responsive: true, maintainAspectRatio: false }
                });
            }
        }
        function resizeCharts(){
            if (chartHora) chartHora.resize();
            if (chartMod) chartMod.resize();
        }
        
        // Cuando se muestre la pestaña analytics, redibujar
        document.querySelectorAll('.admin-tab-link').forEach(function(l){
            l.addEventListener('click', function(){
                setTimeout(function(){
                    buildCharts();
                    resizeCharts();
                }, 50);
            });
        });
        
        if (document.readyState==='loading'){
            document.addEventListener('DOMContentLoaded', buildCharts);
        } else {
            buildCharts();
        }
    })();
    </script>

    <style>
    /* Ajustes móviles del panel admin: en <=900px la barra móvil reemplaza al nav lateral */
    @media (max-width: 900px) {
      .admin-sidebar .sidebar-header,
      .admin-sidebar .nav-sidebar { display: none !important; }
      .admin-sidebar { padding: var(--space-12, 12px) var(--space-16, 16px); border-right: none; border-bottom: 1px solid var(--border-color, #E2E8F0); background: #FFFFFF; min-height: 0; }
      .admin-sidebar .stats-container { display: flex !important; }
      .app-main { padding: var(--space-16, 16px); }
    }
    </style>


    <script>
    (function(){
        var btn = document.getElementById('btn-export-analytics-csv');
        if (!btn) return;
        btn.addEventListener('click', function(){
            var rows = [
                ['Métrica','Valor'],
                ['Entregados', <?= (int)($total_entregados ?? 0) ?>],
                ['Pendientes', <?= (int)($total_pendientes ?? 0) ?>],
                ['Cancelados', <?= (int)($total_cancelados ?? 0) ?>],
                ['Saldo recargado hoy', <?= json_encode((float)($total_saldo_recargado_hoy ?? 0)) ?>],
                [],
                ['Hora','Entregas']
            ];
            var horas = <?= json_encode($chart_horas_labels ?? []) ?>;
            var vals = <?= json_encode($chart_horas_valores ?? []) ?>;
            for (var i=0;i<horas.length;i++){ rows.push([horas[i], vals[i]]); }
            var csv = rows.map(function(r){ return r.map(function(c){ var v=String(c==null?'':c); return '"'+v.replace(/"/g,'""')+'"'; }).join(','); }).join('
');
            var blob = new Blob([csv], {type:'text/csv;charset=utf-8;'});
            var a = document.createElement('a');
            a.href = URL.createObjectURL(blob);
            a.download = 'analitica_<?= htmlspecialchars($fecha_hoy ?? date('Y-m-d'), ENT_QUOTES, 'UTF-8') ?>.csv';
            document.body.appendChild(a); a.click(); document.body.removeChild(a);
        });
    })();
    </script>
</body>
</html>
