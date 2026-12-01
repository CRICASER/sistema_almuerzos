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
                <?php if ($es_admin): ?>
                    <a href="#recargas-saldo" class="sidebar-link">
                        Recargas de Saldo (<?= $total_recargas_pendientes ?>)
                    </a>
                <?php endif; ?>
            </nav>
        </aside>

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

            <!-- Formulario de Validación de Ficha -->
            <form action="admin_panel.php" method="POST" class="scan-form">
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

            <!-- Buscador con debounce (300 ms): filtra fichas de hoy y auditoría -->
            <form action="admin_panel.php" method="GET" class="search-bar" role="search">
                <label for="buscador" class="search-bar__label">Buscar en fichas y auditoría</label>
                <div class="search-bar__row">
                    <input
                        type="text"
                        id="buscador"
                        name="buscar"
                        class="form-control"
                        value="<?= htmlspecialchars($buscar_texto, ENT_QUOTES, 'UTF-8') ?>"
                        placeholder="Código de ficha, aprendiz, estado o detalle"
                        autocomplete="off"
                        autocapitalize="off"
                        spellcheck="false"
                        maxlength="80"
                    >
                    <button type="submit" class="btn-outline-primary search-bar__submit">Buscar</button>
                    <?php if ($hay_filtro): ?>
                        <a href="admin_panel.php" class="btn-outline-primary search-bar__clear">Limpiar</a>
                    <?php endif; ?>
                </div>
                <?php if ($hay_filtro): ?>
                    <p class="search-bar__hint">
                        Filtro activo: “<?= htmlspecialchars($buscar_texto, ENT_QUOTES, 'UTF-8') ?>”
                        · <?= (int) $total_registros ?> ficha(s) y <?= (int) $total_auditoria ?> movimiento(s)
                    </p>
                <?php endif; ?>
            </form>

            <?php if ($es_admin): ?>
            <!-- Dashboard de Analítica (solo admin) -->
            <section class="history-section" aria-labelledby="analytics-title">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: var(--space-12); gap: 12px; flex-wrap: wrap;">
                    <div>
                        <h3 id="analytics-title" style="margin: 0;">Analítica de Hoy</h3>
                        <span style="font-size: 0.75rem; font-weight: 600; color: var(--text-secondary);">
                            <?= htmlspecialchars($fecha_hoy, ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    </div>
                    <a href="api/v1/exportar_reporte.php" class="btn-outline-primary" style="text-decoration: none; display: inline-flex; align-items: center; gap: 8px;">
                        Exportar Reporte CSV
                    </a>
                </div>

                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: var(--space-16); margin-bottom: var(--space-16);">
                    <div class="stat-card" style="background: var(--surface, #fff); border: 1px solid var(--border, #E2E8F0); border-radius: 12px; padding: 16px;">
                        <p style="font-size: 0.75rem; font-weight: 700; color: var(--text-secondary); text-transform: uppercase; margin: 0 0 8px;">Total recaudado confirmado</p>
                        <p style="font-size: 1.75rem; font-weight: 800; color: var(--sena-green-dark, #2d6a2f); margin: 0; font-variant-numeric: tabular-nums;">
                            $<?= number_format((int) $total_recaudado, 0, ',', '.') ?>
                        </p>
                        <p style="font-size: 0.75rem; color: var(--text-secondary); margin: 8px 0 0;">
                            Estados pagado/entregado × $<?= number_format((int) $precio_almuerzo, 0, ',', '.') ?>
                        </p>
                    </div>
                </div>

                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: var(--space-16);">
                    <div style="background: var(--surface, #fff); border: 1px solid var(--border, #E2E8F0); border-radius: 12px; padding: 16px;">
                        <h4 style="margin: 0 0 12px; font-size: 0.875rem; color: var(--text-primary);">Entregas por hora</h4>
                        <div style="position: relative; height: 220px;">
                            <canvas id="chart-entregas-hora" aria-label="Gráfico de entregas por hora" role="img"></canvas>
                        </div>
                    </div>
                    <div style="background: var(--surface, #fff); border: 1px solid var(--border, #E2E8F0); border-radius: 12px; padding: 16px;">
                        <h4 style="margin: 0 0 12px; font-size: 0.875rem; color: var(--text-primary);">Modalidad de pago</h4>
                        <div style="position: relative; height: 220px;">
                            <canvas id="chart-modalidad-pago" aria-label="Gráfico de modalidad de pago" role="img"></canvas>
                        </div>
                    </div>
                </div>
            </section>

            <script src="assets/js/chart.umd.min.js"></script>
            <script>
            (function () {
                'use strict';
                if (typeof Chart === 'undefined') { return; }
                var entregasPorHora = <?= json_encode(array_values($entregas_por_hora), JSON_UNESCAPED_UNICODE) ?>;
                var modalidadPago = <?= json_encode($modalidad_pago, JSON_UNESCAPED_UNICODE) ?>;
                var labelsHora = [];
                for (var i = 0; i < 24; i++) { labelsHora.push(String(i).padStart(2, '0') + ':00'); }

                var ctxHora = document.getElementById('chart-entregas-hora');
                if (ctxHora) {
                    new Chart(ctxHora, {
                        type: 'bar',
                        data: {
                            labels: labelsHora,
                            datasets: [{
                                label: 'Entregas',
                                data: entregasPorHora,
                                backgroundColor: 'rgba(57, 169, 0, 0.65)',
                                borderColor: 'rgba(57, 169, 0, 1)',
                                borderWidth: 1
                            }]
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            scales: {
                                y: { beginAtZero: true, ticks: { precision: 0 } }
                            }
                        }
                    });
                }

                var ctxModalidad = document.getElementById('chart-modalidad-pago');
                if (ctxModalidad) {
                    new Chart(ctxModalidad, {
                        type: 'doughnut',
                        data: {
                            labels: ['Saldo', 'Otros'],
                            datasets: [{
                                data: [Number(modalidadPago.saldo || 0), Number(modalidadPago.otros || 0)],
                                backgroundColor: ['rgba(57, 169, 0, 0.75)', 'rgba(148, 163, 184, 0.75)'],
                                borderColor: ['#39A900', '#94A3B8'],
                                borderWidth: 1
                            }]
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false
                        }
                    });
                }
            })();
            </script>
            <?php endif; ?>

            <!-- Historial de Fichas Validadas Hoy -->
            <section class="history-section">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: var(--space-12);">
                    <h3>Fichas de Hoy</h3>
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

            <?php if ($es_admin): ?>
            <!-- Recargas de saldo: aprobación o rechazo exclusivo del administrador -->
            <section class="history-section" id="recargas-saldo">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: var(--space-12);">
                    <h3>Recargas de Saldo</h3>
                    <span style="font-size: 0.75rem; font-weight: 600; color: var(--text-secondary);">
                        Pendientes: <?= $total_recargas_pendientes ?>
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
                                    <th>Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recargas_pendientes as $recarga): ?>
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
                                        <td><?= $recarga['metodo'] === 'efectivo' ? 'Efectivo en caja' : 'Nequi' ?></td>
                                        <td style="max-width: 180px; word-break: break-word;">
                                            <?= !empty($recarga['referencia']) ? htmlspecialchars((string) $recarga['referencia'], ENT_QUOTES, 'UTF-8') : '—' ?>
                                            <?php if (!empty($recarga['comprobante_ruta'])): ?>
                                                <a class="comprobante-link" href="ver_comprobante.php?id=<?= (int) $recarga['id'] ?>"
                                                   target="_blank" rel="noopener noreferrer">Ver pantallazo</a>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= htmlspecialchars(date('d/m/Y H:i', strtotime((string) $recarga['creado_en'])), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td>
                                            <form action="procesar_recarga.php" method="POST" class="recarga-acciones">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="recarga_id" value="<?= (int) $recarga['id'] ?>">
                                                <button type="submit" name="accion" value="aprobar" class="btn-primary recarga-acciones__btn">Aprobar</button>
                                                <button type="submit" name="accion" value="rechazar" class="btn-outline-primary recarga-acciones__btn recarga-acciones__btn--rechazar">Rechazar</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
            <?php endif; ?>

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
  <script>
  if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
      navigator.serviceWorker.register('./sw.js').catch(err => console.error('SW Error:', err));
    });
  }
  </script>

</body>
</html>
