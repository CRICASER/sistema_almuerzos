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
// Cocina ve el mismo panel con otro enfoque: entregas de la jornada y sin caja.
$es_cocina = (($_SESSION['rol'] ?? '') === 'cocina');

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

/**
 * ¿La petición POST llegó desde el panel por fetch()?
 *
 * El panel envía X-Requested-With: XMLHttpRequest en sus envíos asíncronos.
 * Un formulario HTML normal (o un cliente sin esa cabecera) nunca es tratado
 * como AJAX, por lo que el flujo clásico con redirección sigue intacto.
 */
function admin_es_ajax(): bool
{
return strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
}

/**
 * Responde una acción POST del panel y termina la petición.
 *
 * - AJAX: JSON (200) con el resultado y la URL de descuento del flujo.
 * - HTML: 303 See Other hacia el destino (PRG), para que el navegador
 *   continúe con GET y el formulario no se reenvíe al recargar.
 *
 * @param array<string, mixed> $payload Datos adicionales del resultado
 */
function admin_responder_post(array $payload, string $destino): never
{
if (admin_es_ajax()) {
$payload['success'] = !empty($payload['success']);
$payload['redirect'] = $destino;
if (!headers_sent()) {
http_response_code(200);
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
}
echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
exit;
}

if (!headers_sent()) {
http_response_code(303);
header('Location: ' . $destino);
}
exit;
}

$tab_post = admin_tab_valida((string) ($_POST['current_tab'] ?? ''), $es_admin);

// ----------------------------------------------------------------------------
// Utilidades de validación (siempre dentro de una transacción abierta)
// ----------------------------------------------------------------------------

/**
* Código visible de la ficha (#001) derivado del consecutivo real.
*
* El esquema de producción de `reservas` no tiene `codigo_ficha`: el código
* que ve el aprendiz es el consecutivo del día con tres dígitos. Si el
* consecutivo no se pudo asignar (esquema mínimo), se usa el id de reserva
* para que la ficha siga siendo identificable y única.
*/
function admin_codigo_ficha(int $consecutivo, int $id_reserva = 0): string
{
$numero = $consecutivo > 0 ? $consecutivo : $id_reserva;
return sprintf('#%03d', max(0, $numero));
}

/**
* Busca y bloquea (SELECT ... FOR UPDATE) la reserva de hoy por hash de token.
* Debe invocarse SIEMPRE dentro de una transacción ya iniciada.
*
* Solo se leen columnas reales de `reservas`; pedir `codigo_ficha` lanzaría
* PDOException y bloquearía toda la validación en producción.
*/
function admin_bloquear_por_hash(PDO $pdo, string $hash, string $fecha): ?array
{
$stmt = $pdo->prepare("
SELECT id, id_usuario, consecutivo, estado, fecha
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
* Busca y bloquea la reserva de hoy por código de contingencia (#012).
*
* El esquema real no expone `codigo_ficha`; el código impreso es el
* consecutivo del día, así que la búsqueda se hace sobre esa columna
* numérica (índice natural del día), nunca sobre texto libre.
*/
function admin_bloquear_por_codigo(PDO $pdo, string $codigo, string $fecha): ?array
{
$numero = (int) preg_replace('/\D+/', '', $codigo);
if ($numero <= 0) {
return null;
}

$stmt = $pdo->prepare("
SELECT id, id_usuario, consecutivo, estado, fecha
FROM reservas
WHERE consecutivo = :consecutivo AND fecha = :fecha
LIMIT 1
FOR UPDATE
");
$stmt->execute([':consecutivo' => $numero, ':fecha' => $fecha]);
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

/**
 * Categoría de auditoría solicitada; siempre cae en 'sesiones' si no es válida.
 */
function admin_categoria_auditoria(string $valor): string
{
    return in_array($valor, ['sesiones', 'recargas', 'canjes'], true) ? $valor : 'sesiones';
}

/**
 * Condición SQL de una categoría de auditoría.
 *
 * La categoría proviene de una lista blanca, así que el fragmento es
 * estático y no depende de entrada del usuario. Los patrones cubren tanto
 * los códigos históricos (INICIO_SESION, QR_CANJEADO) como los prefijos
 * documentados (LOGIN, QR_, PAGO_).
 */
function admin_condicion_auditoria(string $categoria): string
{
    return match ($categoria) {
        'recargas' => "(a.accion LIKE 'RECARGA%')",
        'canjes' => "(a.accion LIKE 'RESERVA%' OR a.accion LIKE 'CANJE%' OR a.accion LIKE 'QR%' OR a.accion LIKE 'PAGO%' OR a.accion LIKE 'LIBERAD%' OR a.accion LIKE 'CONFIRMAR_PAGO%')",
        default => "(a.accion LIKE 'LOGIN%' OR a.accion LIKE 'INICIO_SESION%' OR a.accion LIKE 'SESION%' OR a.accion LIKE 'CIERRE_SESION%' OR a.accion LIKE 'LOGOUT%' OR a.accion LIKE 'PASSWORD%' OR a.accion LIKE 'RATE_LIMIT%' OR a.accion LIKE 'BLOQUEO%' OR a.accion LIKE 'REGISTRO%')",
    };
}
// Expiración perezosa: libera fichas vencidas al entrar al panel.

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
                        $codigo_ficha = admin_codigo_ficha((int) ($datos['consecutivo'] ?? 0), (int) ($datos['id'] ?? 0));

                        // Auditoría dentro de la misma transacción (nunca rompe el flujo)
                        registrar_auditoria(
                        $pdo,
                        (int) $_SESSION['id_usuario'],
                        'QR_CANJEADO',
                        'Ficha ' . $codigo_ficha . ' entregada al aprendiz '
                        . $datos['nombre_completo'] . ' (Doc: ' . $datos['documento'] . ')',
                        );

                        $pdo->commit();

                        $_SESSION['flash'] = [
                        'tipo' => 'success',
                        'texto' => 'Ficha ' . $codigo_ficha . ' entregada correctamente a '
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
// Categoría activa de la auditoría (lista blanca; por defecto sesiones).
$cat_aud = admin_categoria_auditoria(is_string($_GET['cat_aud'] ?? null) ? $_GET['cat_aud'] : 'sesiones');
$conteos_aud = ['sesiones' => 0, 'recargas' => 0, 'canjes' => 0];

// 20 registros por página en Fichas de Hoy; 10 en Auditoría.
$por_pagina = 20;
$por_pagina_aud = 10;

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

$error_indicadores = false;

// Filtros dinámicos. Cada columna usa un placeholder propio (:buscar1..3)
// porque con ATTR_EMULATE_PREPARES desactivado no se puede repetir el mismo
// parámetro nombrado en una consulta: MySQL respondería SQLSTATE[HY093].
// ESCAPE '!' fija el carácter de escape de forma explícita, así el patrón no
// depende de sql_mode (NO_BACKSLASH_ESCAPES).
// El código visible de la ficha es el consecutivo del día (#001). Se compara
// como texto para que "001" y "1" encuentren exactamente la misma ficha.
$filtro_fichas = $hay_filtro ? "
AND (
CAST(r.consecutivo AS CHAR) LIKE :buscar1 ESCAPE '!'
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
    // Columnas reales del esquema: el código de la ficha se deriva de
    // `consecutivo` (no existe `codigo_ficha` en producción).
    $stmt_hist = $pdo->prepare("
    SELECT r.id, r.consecutivo, r.estado, u.nombre_completo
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

// 8. Auditoría: una categoría activa y 10 movimientos por página.
$condiciones_aud = [
    'sesiones' => admin_condicion_auditoria('sesiones'),
    'recargas' => admin_condicion_auditoria('recargas'),
    'canjes' => admin_condicion_auditoria('canjes'),
];

$stmt_aud_conteos = $pdo->prepare("
SELECT
    SUM(CASE WHEN {$condiciones_aud['sesiones']} THEN 1 ELSE 0 END) AS sesiones,
    SUM(CASE WHEN {$condiciones_aud['recargas']} THEN 1 ELSE 0 END) AS recargas,
    SUM(CASE WHEN {$condiciones_aud['canjes']} THEN 1 ELSE 0 END) AS canjes
FROM auditoria a
LEFT JOIN usuarios u ON u.id = a.id_usuario
WHERE 1 = 1
{$filtro_auditoria}
");
if ($hay_filtro) {
    $stmt_aud_conteos->bindValue(':buscar1', $patron_busqueda, PDO::PARAM_STR);
    $stmt_aud_conteos->bindValue(':buscar2', $patron_busqueda, PDO::PARAM_STR);
    $stmt_aud_conteos->bindValue(':buscar3', $patron_busqueda, PDO::PARAM_STR);
}
$stmt_aud_conteos->execute();
$fila_conteos = $stmt_aud_conteos->fetch() ?: [];
$conteos_aud = [
    'sesiones' => (int) ($fila_conteos['sesiones'] ?? 0),
    'recargas' => (int) ($fila_conteos['recargas'] ?? 0),
    'canjes' => (int) ($fila_conteos['canjes'] ?? 0),
];
$total_auditoria = (int) ($conteos_aud[$cat_aud] ?? 0);

$total_paginas_aud = max(1, (int) ceil($total_auditoria / $por_pagina_aud));
$pagina_aud = min($pagina_aud, $total_paginas_aud);
$offset_aud = ($pagina_aud - 1) * $por_pagina_aud;

$cond_cat_aud = $condiciones_aud[$cat_aud] ?? $condiciones_aud['sesiones'];
$stmt_aud = $pdo->prepare("
SELECT a.accion, a.detalle, a.ip, a.fecha, u.nombre_completo
FROM auditoria a
LEFT JOIN usuarios u ON u.id = a.id_usuario
WHERE 1 = 1
AND {$cond_cat_aud}
{$filtro_auditoria}
ORDER BY a.id DESC
LIMIT :limit OFFSET :offset
");
if ($hay_filtro) {
    $stmt_aud->bindValue(':buscar1', $patron_busqueda, PDO::PARAM_STR);
    $stmt_aud->bindValue(':buscar2', $patron_busqueda, PDO::PARAM_STR);
    $stmt_aud->bindValue(':buscar3', $patron_busqueda, PDO::PARAM_STR);
}
$stmt_aud->bindValue(':limit', $por_pagina_aud, PDO::PARAM_INT);
$stmt_aud->bindValue(':offset', $offset_aud, PDO::PARAM_INT);
$stmt_aud->execute();
$movimientos = $stmt_aud->fetchAll();
} catch (PDOException $e) {
    $error_indicadores = true;
 error_log('[DASHBOARD ADMIN ERROR] ' . $e->getMessage());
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
// 1) Columnas opcionales del esquema: UNA sola consulta a
// information_schema en lugar de una por columna candidata (antes se
// pagaban hasta cuatro idas y vueltas antes de dibujar el panel).
$columnas_reservas = [];
try {
$stmtCols = $pdo->prepare("
SELECT COLUMN_NAME
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'reservas'
");
$stmtCols->execute();
foreach ($stmtCols->fetchAll(PDO::FETCH_COLUMN) as $nombre_col) {
$columnas_reservas[strtolower((string) $nombre_col)] = true;
}
} catch (Throwable $e) {
error_log('[ADMIN ANALITICA COLUMNAS] ' . $e->getMessage());
}
$tieneColumna = static function (string $nombre) use ($columnas_reservas): bool {
return isset($columnas_reservas[strtolower($nombre)]);
};

// 2) Entregas por hora: created_at es la marca real del esquema;
// entregado_en/fecha_creacion solo se usan si la columna existe.
$colHora = null;
foreach (['entregado_en', 'created_at', 'fecha_creacion'] as $candidato) {
if ($tieneColumna($candidato)) {
$colHora = $candidato;
break;
}
}
        if ($colHora !== null) {
        $colHoraSeguro = preg_replace('/[^a-z0-9_]/', '', strtolower($colHora));
        $sqlHora = "
        SELECT HOUR(`{$colHoraSeguro}`) AS hora, COUNT(*) AS total
        FROM reservas
        WHERE fecha = :fecha AND estado = 'entregado' AND `{$colHoraSeguro}` IS NOT NULL
        GROUP BY HOUR(`{$colHoraSeguro}`)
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

        // 3) Modalidad de pago y recaudo en UNA sola consulta: antes se hacían
        // dos recorridos completos de las mismas filas del día.
        $tieneUsarSaldo = $tieneColumna('usar_saldo');
        if ($tieneUsarSaldo) {
        $stmtMod = $pdo->prepare("
        SELECT
        SUM(CASE WHEN usar_saldo = 1 THEN 1 ELSE 0 END) AS saldo,
        SUM(CASE WHEN usar_saldo = 0 OR usar_saldo IS NULL THEN 1 ELSE 0 END) AS otros,
        COUNT(*) AS confirmadas
        FROM reservas
        WHERE fecha = :fecha AND estado IN ('pagado', 'entregado')
        ");
        } else {
        // Esquema real: sin `usar_saldo` el pago con saldo se deduce de la
        // auditoría del día; el resto se liquida como pago en caja.
        $stmtMod = $pdo->prepare("
        SELECT
        LEAST(COUNT(*),
        (SELECT COUNT(*) FROM auditoria WHERE accion = 'PAGO_CON_SALDO' AND DATE(fecha) = :fecha_aud)
        ) AS saldo,
        COUNT(*) AS otros,
        COUNT(*) AS confirmadas
        FROM reservas
        WHERE fecha = :fecha AND estado IN ('pagado', 'entregado')
        ");
        }
        $stmtMod->execute($tieneUsarSaldo ? [':fecha' => $fecha_hoy] : [':fecha' => $fecha_hoy, ':fecha_aud' => $fecha_hoy]);
        $mod = $stmtMod->fetch(PDO::FETCH_ASSOC) ?: [];
        $modalidad_pago['saldo'] = (int) ($mod['saldo'] ?? 0);
        $modalidad_pago['otros'] = (int) ($mod['otros'] ?? 0);
        $total_recaudado = ((int) ($mod['confirmadas'] ?? 0)) * $precio_almuerzo;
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
        // BUG S5 corregido: `r.hora_reserva` y `usuarios.id_usuario` no existen en
        // el esquema real (usuarios usa `id` y reservas guarda la hora en
        // `created_at`). Con las columnas equivocadas la pestaña Caja lanzaba
        // PDOException y se quedaba vacía; ahora carga con una sola consulta.
        $stmtPendCaja = $pdo->prepare("
        SELECT r.id, r.consecutivo, r.estado,
        TIME(r.created_at) AS hora_reserva,
        u.nombre_completo, u.documento, u.ficha AS ficha_aprendiz
        FROM reservas r
        INNER JOIN usuarios u ON u.id = r.id_usuario
        WHERE r.fecha = :fecha AND r.estado = 'pendiente'
        ORDER BY (r.created_at IS NULL), r.created_at ASC, r.id ASC
        ");
        $stmtPendCaja->execute([':fecha' => $fecha_hoy]);
        $reservas_pendientes_caja = $stmtPendCaja->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
    error_log('[ADMIN PENDIENTES CAJA ERROR] ' . $e->getMessage());
    $reservas_pendientes_caja = [];
    }
    }

    // Fichas de hoy para la actualización instantánea del navegador.
    //
    // La API de canje devuelve id y consecutivo, pero no el nombre del aprendiz;
    // este índice (una sola consulta, acotada a las fichas pagadas/entregadas del
    // día) permite pintar la fila en el mismo tick en que llega el 200 OK, sin
    // una segunda petición ni recargar la página.
    $fichas_hoy_index = [];
    try {
    $stmtFichasLive = $pdo->prepare("
    SELECT r.id, r.consecutivo, r.estado, u.nombre_completo
    FROM reservas r
    INNER JOIN usuarios u ON u.id = r.id_usuario
    WHERE r.fecha = :fecha AND r.estado IN ('entregado', 'pagado')
    ORDER BY (r.estado = 'entregado') DESC, r.id DESC
    LIMIT 100
    ");
    $stmtFichasLive->execute([':fecha' => $fecha_hoy]);
    foreach ($stmtFichasLive->fetchAll(PDO::FETCH_ASSOC) as $ficha_live) {
    $entrada_live = [
    'n' => (string) ($ficha_live['nombre_completo'] ?? ''),
    'c' => (int) ($ficha_live['consecutivo'] ?? 0),
    'e' => (string) ($ficha_live['estado'] ?? ''),
    ];
    $fichas_hoy_index['id:' . (int) $ficha_live['id']] = $entrada_live;
    if ($entrada_live['c'] > 0) {
    $fichas_hoy_index['c:' . $entrada_live['c']] = $entrada_live;
    }
    }
    unset($ficha_live, $entrada_live);
    } catch (Throwable $e) {
    error_log('[ADMIN FICHAS HOY ERROR] ' . $e->getMessage());
    }
    ?>
<!DOCTYPE html>
<html lang="es">
<head>
 <meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="csrf-token" content="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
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

        <?php
        // Badges del menú: ámbar mientras hay trabajo pendiente, neutro en cero.
        $badge_caja_n = count($reservas_pendientes_caja);
        $badge_recargas_n = (int) $total_recargas_pendientes;
        $clase_badge_menu = static function (int $n): string {
            return 'admin-tab-badge ' . ($n > 0 ? 'is-alerta' : 'is-cero');
        };
        ?>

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
                        <span class="<?= $clase_badge_menu($badge_caja_n) ?>" id="badge-caja"><?= $badge_caja_n ?></span>
                    </a>
                    <a href="#tab-recargas" class="sidebar-link admin-tab-link" data-tab="tab-recargas">
                        <span>Recargas</span>
                        <span class="<?= $clase_badge_menu($badge_recargas_n) ?>" id="badge-recargas"><?= $badge_recargas_n ?></span>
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
                    <span class="<?= $clase_badge_menu($badge_caja_n) ?>" data-badge-menu="caja"><?= $badge_caja_n ?></span>
                </a>
                <a href="#tab-recargas" class="sidebar-link admin-tab-link" data-tab="tab-recargas">
                    <span>Recargas</span>
                    <span class="<?= $clase_badge_menu($badge_recargas_n) ?>" data-badge-menu="recargas"><?= $badge_recargas_n ?></span>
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
<!-- Aviso de pérdida de conexión durante el sondeo de la cola de fichas. -->
<div id="aviso-conexion" class="alert-box alert-box-warning alert-flash alert-box--tight" role="status" aria-live="polite" hidden>
<p class="alert-title">Sin conexión</p>
<p class="alert-text">No se pudo actualizar la cola de fichas. Verifica la conexión.</p>
</div>

            <div class="greeting-section" id="encabezado-modulo">
                <p class="date-text" id="encabezado-kicker">MÓDULO DE ATENCIÓN</p>
                <h1 id="encabezado-titulo">Validación de Fichas</h1>
                <p class="subtitle" id="encabezado-subtitulo">Verifica el código de reserva presentado por el aprendiz antes de despachar el almuerzo.</p>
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
                <div class="alert-box alert-flash <?= $alert_class ?>" role="alert">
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

           <?php if ($error_indicadores): ?>
<!-- Fallo al cargar métricas: los valores se muestran en cero y no son reales. -->
<div class="alert-box alert-box-danger alert-flash" role="alert">
<p class="alert-title">No pudimos cargar los indicadores</p>
<p class="alert-text">No se pudieron cargar los indicadores del día. Los valores mostrados no son reales. Recarga la página; si el problema continúa, reporta el caso a soporte.</p>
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
                            <button type="button" id="btn-detener-camara" class="btn-outline-primary qr-btn" hidden>Detener Cámara</button>
                        </div>
                    </div>

                    <div class="qr-station-body">
                <div class="qr-reader-wrap">
                    <div class="qr-reader-viewport">
                        <div id="qr-reader" class="qr-reader" aria-label="Lector de código QR"></div>
                        <div class="qr-reticle" aria-hidden="true">
                            <span class="qr-reticle__corner qr-reticle__corner--tl"></span>
                            <span class="qr-reticle__corner qr-reticle__corner--tr"></span>
                            <span class="qr-reticle__corner qr-reticle__corner--bl"></span>
                            <span class="qr-reticle__corner qr-reticle__corner--br"></span>
                        </div>
                    </div>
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
            <section class="history-section" id="fichas-hoy" data-fichas-hoy>
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: var(--space-12);">
                    <h3><?= $es_cocina ? 'Historial de Entregas de la Jornada Actual' : 'Fichas de Hoy' ?></h3>
                    <span style="font-size: 0.75rem; font-weight: 600; color: var(--text-secondary);">
                    Entregados: <span id="fichas-hoy-entregados"><?= (int) $total_entregados ?></span>
                    </span>
                </div>

                <div id="fichas-hoy-zona">
                <?php if (empty($historial)): ?>
                <!-- Empty State (distingue "sin datos" de "sin resultados") -->
                <div class="empty-state empty-state--vacio" id="fichas-hoy-vacio"<?= $hay_filtro ? ' data-sin-resultados="1"' : '' ?>>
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
                            <tbody id="fichas-hoy-body">
                            <?php foreach ($historial as $fila): ?>
                                    <?php
                                    $badge_estado = match ($fila['estado']) {
                                    'entregado' => ['texto' => 'CANJEADA', 'clase' => 'badge-success'],
                                    'pagado' => ['texto' => 'LISTA (PAGADA)', 'clase' => 'badge-info'],
                                    default => ['texto' => 'PENDIENTE', 'clase' => 'badge-warning'],
                                    };
                                    $ficha_actual = admin_codigo_ficha((int) ($fila['consecutivo'] ?? 0), (int) ($fila['id'] ?? 0));
                                    ?>
                                    <tr data-reserva-id="<?= (int) ($fila['id'] ?? 0) ?>" data-consecutivo="<?= (int) ($fila['consecutivo'] ?? 0) ?>" data-nombre="<?= htmlspecialchars((string) $fila['nombre_completo'], ENT_QUOTES, 'UTF-8') ?>" data-busqueda="<?= htmlspecialchars(strtolower($ficha_actual . ' ' . $fila['nombre_completo'] . ' ' . $fila['estado']), ENT_QUOTES, 'UTF-8') ?>" data-ficha="<?= htmlspecialchars($ficha_actual, ENT_QUOTES, 'UTF-8') ?>" data-estado="<?= htmlspecialchars((string) $fila['estado'], ENT_QUOTES, 'UTF-8') ?>">
                                    <td>
                                    <strong style="font-variant-numeric: tabular-nums; color: var(--sena-green-dark);">
                                    <?= htmlspecialchars(admin_codigo_ficha((int) ($fila['consecutivo'] ?? 0), (int) ($fila['id'] ?? 0)), ENT_QUOTES, 'UTF-8') ?>
                                    </strong>
                                    </td>
                                    <td><?= htmlspecialchars($fila['nombre_completo'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>
                                    <span class="badge <?= htmlspecialchars($badge_estado['clase'], ENT_QUOTES, 'UTF-8') ?>" data-estado-badge>
                                    <?= htmlspecialchars($badge_estado['texto'], ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                    </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                            </table>
                            </div>
                            <?php endif; ?>
                            </div><!-- /#fichas-hoy-zona -->

                            <!-- Plantilla de la tabla: permite materializarla al instante cuando aún se
                            muestra el estado vacío, sin duplicar el marcado en JavaScript. -->
                            <template id="fichas-hoy-plantilla">
                            <div class="data-table-container">
                            <table class="data-table">
                            <thead>
                            <tr>
                            <th>Código</th>
                            <th>Nombre del Aprendiz</th>
                            <th>Estado</th>
                            </tr>
                            </thead>
                            <tbody></tbody>
                            </table>
                            </div>
                            </template>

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
            <section class="history-section" id="pendientes-caja" data-poll="caja" data-csrf="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: var(--space-12);">
            <h3>Reservas Pendientes de Pago en Caja (Hoy)</h3>
            <span style="font-size: 0.75rem; font-weight: 600; color: var(--text-secondary);">
            <span id="caja-header-count"><?= count($reservas_pendientes_caja) ?></span> en espera
            </span>
            </div>
            <div id="caja-zona">
                <?php if (empty($reservas_pendientes_caja)): ?>
                <div class="empty-state empty-state--vacio" id="caja-vacio">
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
                            <tbody id="caja-body">
                            <?php foreach ($reservas_pendientes_caja as $r): ?>
                            <?php
                            // TIME(created_at) ya viene como HH:MM:SS; si la reserva no tuviera hora
                            // se muestra un guion en lugar de una fecha inventada por strtotime('').
                            $hora_reserva_txt = (string) ($r['hora_reserva'] ?? '');
                            $hora_reserva_txt = $hora_reserva_txt !== '' && strtotime($hora_reserva_txt) !== false
                            ? date('H:i', strtotime($hora_reserva_txt))
                            : '—';
                            $hora_reserva_txt = substr($hora_reserva_txt, 0, 5);
                            ?>
                            <tr data-reserva-id="<?= (int) ($r['id'] ?? 0) ?>" data-hora="<?= htmlspecialchars($hora_reserva_txt, ENT_QUOTES, 'UTF-8') ?>">
                            <td class="caja-documento" data-label="Documento"><?= htmlspecialchars((string) ($r['documento'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="caja-nombre" data-label="Nombre"><?= htmlspecialchars((string) ($r['nombre_completo'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="caja-ficha" data-label="Ficha"><?= htmlspecialchars((string) ($r['ficha_aprendiz'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                            <td data-label="Hora reserva"><?= htmlspecialchars($hora_reserva_txt, ENT_QUOTES, 'UTF-8') ?></td>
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
                            </div><!-- /#caja-zona -->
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
                    <div class="data-table-container table-responsive">
                        <table class="data-table">
                            <?php /* Consolidación de 8 a 5 columnas: las cabeceras previas <th>Estado</th><th>Aprobado por</th><th>Acciones</th> se integran ahora en «Estado / Aprobado por» (4.ª) y «Acciones» (5.ª). */ ?>
                            <thead>
                                <tr>
                                    <th>Aprendiz</th>
                                    <th>Monto / Método</th>
                                    <th>Comprobante</th>
                                    <th>Estado / Aprobado por</th>
                                    <th>Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recargas_pendientes as $recarga): ?>
                                    <?php
                                        $estado_r = (string) ($recarga['estado'] ?? 'pendiente');
                                        $es_pendiente_r = ($estado_r === 'pendiente');
                                        $metodo_r = (string) ($recarga['metodo'] ?? '');
                                        $estado_r_class = $estado_r === 'aprobada' ? 'status-badge--success' : ($estado_r === 'rechazada' ? 'status-badge--danger' : 'status-badge--warning');
                                        $estado_r_label = $estado_r === 'aprobada' ? 'Aprobada' : ($estado_r === 'rechazada' ? 'Rechazada' : 'Pendiente');
                                        $metodo_r_label = $metodo_r === 'efectivo' ? 'Efectivo en caja' : ($metodo_r === 'nequi' ? 'Nequi' : ($metodo_r !== '' ? $metodo_r : '—'));
                                    ?>
                                        <tr>
                                            <td class="celda-aprendiz" data-label="Aprendiz">
                                                <strong class="celda-aprendiz__nombre" title="<?= htmlspecialchars((string) $recarga['nombre_completo'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) $recarga['nombre_completo'], ENT_QUOTES, 'UTF-8') ?></strong><br>
                                                <span class="celda-aprendiz__doc">
                                                    DOC. <?= htmlspecialchars((string) $recarga['documento'], ENT_QUOTES, 'UTF-8') ?>
                                                    · Saldo: $<?= number_format((int) $recarga['saldo_cop'], 0, ',', '.') ?>
                                                </span>
                                            </td>
                                            <td class="recarga-monto-metodo" data-label="Monto / Método">
                                                <strong class="recarga-monto">$<?= number_format((int) $recarga['monto_cop'], 0, ',', '.') ?> COP</strong>
                                                <span class="recarga-metodo"><?= htmlspecialchars($metodo_r_label, ENT_QUOTES, 'UTF-8') ?></span>
                                            </td>
                                            <td class="recarga-comprobante" data-label="Comprobante">
                                                <?php if (!empty($recarga['comprobante_ruta'])): ?>
                                                    <a class="comprobante-link" href="ver_comprobante.php?id=<?= (int) $recarga['id'] ?>" target="_blank" rel="noopener noreferrer" title="<?= !empty($recarga['referencia']) ? 'Referencia: ' . htmlspecialchars((string) $recarga['referencia'], ENT_QUOTES, 'UTF-8') : 'Ver comprobante' ?>">Ver pantallazo</a>
                                                <?php else: ?>
                                                    <span class="recarga-vacio">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="recarga-estado" data-label="Estado / Aprobado por">
                                                <span class="status-badge <?= $estado_r_class ?>"><?= $estado_r_label ?></span>
                                                <?php if (!empty($recarga['creado_en'])): ?>
                                                    <span class="recarga-fecha"><?= htmlspecialchars(date('d/m/Y h:i A', strtotime((string) $recarga['creado_en'])), ENT_QUOTES, 'UTF-8') ?></span>
                                                <?php endif; ?>
                                                <?php if (!empty($recarga['aprobador_nombre'])): ?>
                                                    <span class="recarga-aprobador">Aprobado por: <span class="recarga-aprobador__nombre"><?= htmlspecialchars((string) $recarga['aprobador_nombre'], ENT_QUOTES, 'UTF-8') ?></span></span>
                                                    <?php if (!empty($recarga['procesado_en'])): ?>
                                                        <span class="recarga-aprobador__fecha"><?= htmlspecialchars(date('d/m/Y h:i A', strtotime((string) $recarga['procesado_en'])), ENT_QUOTES, 'UTF-8') ?></span>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                            </td>
                                            <td class="recarga-celda-acciones" data-label="Acciones">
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
                <button type="button" class="btn btn-sm btn-outline-primary" id="btn-export-analytics-csv" title="Descargar la analítica del día en formato CSV"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg><span>Exportar CSV</span></button>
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

<div class="audit-cats" role="tablist" aria-label="Categorías de auditoría">
<?php $etiquetas_cat_aud = ['sesiones' => 'Sesiones', 'recargas' => 'Recargas', 'canjes' => 'Canjes']; ?>
<?php foreach ($etiquetas_cat_aud as $cat_clave => $cat_nombre): ?>
<button type="button" class="audit-cat<?= $cat_aud === $cat_clave ? ' is-active' : '' ?>"
data-cat-aud="<?= htmlspecialchars($cat_clave, ENT_QUOTES, 'UTF-8') ?>"
role="tab" aria-selected="<?= $cat_aud === $cat_clave ? 'true' : 'false' ?>">
<span><?= htmlspecialchars($cat_nombre, ENT_QUOTES, 'UTF-8') ?></span>
<span class="audit-cat__count" data-count-aud="<?= htmlspecialchars($cat_clave, ENT_QUOTES, 'UTF-8') ?>"><?= (int) ($conteos_aud[$cat_clave] ?? 0) ?></span>
</button>
<?php endforeach; ?>
</div>

<div class="data-table-container" id="auditoria-tabla-container" data-cat-aud="<?= htmlspecialchars($cat_aud, ENT_QUOTES, 'UTF-8') ?>">
<table class="data-table" id="auditoria-tabla">
<thead>
<tr>
<th>Fecha</th>
<th>Usuario</th>
<th>Resultado</th>
<th>Detalle</th>
<th class="td-ip">IP</th>
</tr>
</thead>
<tbody id="auditoria-tbody">
<?php if (empty($movimientos)): ?>
<tr class="audit-empty-row"><td colspan="5" class="audit-empty-cell">No hay movimientos en esta categoría</td></tr>
<?php else: ?>
<?php foreach ($movimientos as $mov): ?>
<?php $etiqueta = admin_etiqueta_movimiento((string) $mov['accion']); ?>
<tr>
<td data-label="Fecha" style="white-space: nowrap; font-variant-numeric: tabular-nums; color: var(--text-secondary);">
<?= htmlspecialchars(date('d/m/Y H:i', strtotime($mov['fecha'])), ENT_QUOTES, 'UTF-8') ?>
</td>
<td data-label="Usuario">
<?= htmlspecialchars($mov['nombre_completo'] ?? 'Sistema', ENT_QUOTES, 'UTF-8') ?>
</td>
<td data-label="Acción">
<span class="badge <?= htmlspecialchars($etiqueta['clase'], ENT_QUOTES, 'UTF-8') ?>">
<?= htmlspecialchars($etiqueta['texto'], ENT_QUOTES, 'UTF-8') ?>
</span>
</td>
<td data-label="Detalle" style="color: var(--text-secondary);">
<?= htmlspecialchars($mov['detalle'] ?? '', ENT_QUOTES, 'UTF-8') ?>
</td>
<td class="td-ip" data-label="IP">
<?= htmlspecialchars($mov['ip'] ?? '', ENT_QUOTES, 'UTF-8') ?>
</td>
</tr>
<?php endforeach; ?>
<?php endif; ?>
</tbody>
</table>
</div>

<nav class="pagination" id="auditoria-paginacion" data-pagina="<?= (int) $pagina_aud ?>" aria-label="Paginación de movimientos de auditoría"<?= $total_paginas_aud <= 1 ? ' hidden' : '' ?>>
<a class="pagination__link<?= $pagina_aud <= 1 ? ' pagination__link--disabled' : '' ?>" id="auditoria-prev" rel="prev"
href="<?= htmlspecialchars(admin_url_listado(['pagina_aud' => max(1, $pagina_aud - 1), 'cat_aud' => $cat_aud]), ENT_QUOTES, 'UTF-8') ?>"
<?= $pagina_aud <= 1 ? 'aria-disabled="true" tabindex="-1"' : '' ?>>« Anterior</a>

<span class="pagination__info" id="auditoria-info">
Página <?= (int) $pagina_aud ?> de <?= (int) $total_paginas_aud ?> · <?= (int) $total_auditoria ?> movimientos
</span>

<a class="pagination__link<?= $pagina_aud >= $total_paginas_aud ? ' pagination__link--disabled' : '' ?>" id="auditoria-next" rel="next"
href="<?= htmlspecialchars(admin_url_listado(['pagina_aud' => min($total_paginas_aud, $pagina_aud + 1), 'cat_aud' => $cat_aud]), ENT_QUOTES, 'UTF-8') ?>"
<?= $pagina_aud >= $total_paginas_aud ? 'aria-disabled="true" tabindex="-1"' : '' ?>>Siguiente »</a>
</nav>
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
  // En Auditoría el filtrado es AJAX: este script no debe navegar.
  var tabAud = document.getElementById('tab-auditoria');
  if (tabAud && tabAud.classList.contains('is-active')) {
    return;
  }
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
.qr-reader-viewport{position:relative;width:100%;max-width:560px}
    .qr-reader{width:100%;max-width:560px;aspect-ratio:4/3;min-height:300px;border-radius:8px;overflow:hidden;background:#0f172a}
    .qr-reader video,.qr-reader img{border-radius:8px}
.qr-reticle{position:absolute;inset:12%;pointer-events:none;border-radius:12px}
.qr-reticle__corner{position:absolute;width:34px;height:34px;border:0 solid #FFFFFF;filter:drop-shadow(0 0 2px rgba(11,59,30,.7))}
.qr-reticle__corner--tl{top:0;left:0;border-top-width:4px;border-left-width:4px;border-top-left-radius:12px}
.qr-reticle__corner--tr{top:0;right:0;border-top-width:4px;border-right-width:4px;border-top-right-radius:12px}
.qr-reticle__corner--bl{bottom:0;left:0;border-bottom-width:4px;border-left-width:4px;border-bottom-left-radius:12px}
.qr-reticle__corner--br{bottom:0;right:0;border-bottom-width:4px;border-right-width:4px;border-bottom-right-radius:12px}
.qr-reader-viewport:not(:has(video)) .qr-reticle{opacity:.55}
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
<script>
// Índice consecutivo → aprendiz generado en el servidor. Permite completar el
// nombre en la fila instantánea: api/v1/canjear.php solo devuelve IDs.
window.ADMIN_FICHAS_HOY = <?= json_encode($fichas_hoy_index, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>

<script>
// ===========================================================================
// MÓDULO: "FICHAS DE HOY" EN VIVO
// Exporta window.AdminFichasHoy y lo consume el escáner (0 ms) y el polling.
// ===========================================================================
(function () {
    'use strict';
        // ---------------------------------------------------------------------------
        // 'Fichas de Hoy': actualización instantánea (0 ms) en el navegador.
        //
        // Se usa una tarjeta de clase única con MutationObserver para marcar las
        // filas nuevas, así una sola animación de entrada sirve tanto para la
        // inserción del escáner como para el polling de 4 s. Nunca se toca
        // document.activeElement: los inputs del operador conservan su foco.
        // ---------------------------------------------------------------------------
        var FICHAS_HOY_MARCA = 'flash-inserted';
        var fichasHoyObserver = null;

        function fichasHoyZona() {
        return document.getElementById('fichas-hoy-zona');
        }

        function fichasHoyBody() {
        return document.getElementById('fichas-hoy-body');
        }

        function fichasHoyVacio() {
        return document.getElementById('fichas-hoy-vacio');
        }

        function fichasHoyConFiltro() {
        var vacio = fichasHoyVacio();
        return !!(vacio && vacio.getAttribute('data-sin-resultados') === '1');
        }

        function ajustarEntregadosDeHoy(delta) {
        // La tabla puede estar paginada, así que el contador no se recalcula desde
        // el DOM: se incrementa y el polling lo reafirma con el total del servidor.
        var el = document.getElementById('fichas-hoy-entregados');
        if (!el) return;
        var actual = parseInt(el.textContent, 10);
        if (isNaN(actual)) actual = 0;
        el.textContent = String(Math.max(0, actual + delta));
        }


        function formatearConsecutivo(valor) {
        var numero = parseInt(valor, 10);
        if (isNaN(numero) || numero < 0) numero = 0;
        return '#' + String(numero).padStart(3, '0');
        }

        function normalizarEstado(estado) {
        var e = String(estado == null ? '' : estado).toLowerCase();
        if (e === 'entregado') return 'entregado';
        if (e === 'pagado') return 'pagado';
        return 'pendiente';
        }

        function escaparHtml(texto) {
        return String(texto == null ? '' : texto)
        .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }

        function etiquetaEstado(estado) {
        if (estado === 'entregado') return { texto: 'CANJEADA', clase: 'badge-success' };
        if (estado === 'pagado') return { texto: 'LISTA (PAGADA)', clase: 'badge-info' };
        return { texto: 'PENDIENTE', clase: 'badge-warning' };
        }

        function animarFilaNueva(tr) {
        if (!tr) return;
        tr.classList.remove(FICHAS_HOY_MARCA);
        // Leer offsetWidth fuerza el reflow: así la animación se reinicia aunque la
        // fila ya estuviera pintada (p. ej. al actualizar un badge existente).
        void tr.offsetWidth;
        tr.classList.add(FICHAS_HOY_MARCA);
        }

        function inicializarZonaFichas() {
        var zona = fichasHoyZona();
        if (!zona) return;
        if (fichasHoyObserver) return;
        if (typeof MutationObserver !== 'function') return;
        fichasHoyObserver = new MutationObserver(function(registros) {
        for (var i = 0; i < registros.length; i++) {
        var nodos = registros[i].addedNodes || [];
        for (var j = 0; j < nodos.length; j++) {
        var nodo = nodos[j];
        if (nodo && nodo.nodeType === 1 && nodo.tagName === 'TR' && !nodo.classList.contains(FICHAS_HOY_MARCA)) {
        animarFilaNueva(nodo);
        }
        }
        }
        });
        fichasHoyObserver.observe(zona, { childList: true, subtree: true });
        }

        function crearFilaFicha(consecutivo, nombre, estado) {
        var estadoNorm = normalizarEstado(estado);
        var etiqueta = etiquetaEstado(estadoNorm);
        var ficha = formatearConsecutivo(consecutivo);
        var tr = document.createElement('tr');
        tr.setAttribute('data-consecutivo', String(parseInt(consecutivo, 10) || 0));
        tr.setAttribute('data-reserva-id', '');
        tr.setAttribute('data-nombre', nombre || '');
        tr.setAttribute('data-ficha', ficha);
        tr.setAttribute('data-estado', estadoNorm);
        tr.setAttribute('data-busqueda', (ficha + ' ' + (nombre || '') + ' ' + estadoNorm).toLowerCase());

        var tdCodigo = document.createElement('td');
        var strong = document.createElement('strong');
        strong.setAttribute('style', 'font-variant-numeric: tabular-nums; color: var(--sena-green-dark);');
        strong.textContent = ficha;
        tdCodigo.appendChild(strong);

        var tdNombre = document.createElement('td');
        tdNombre.textContent = nombre || 'Aprendiz';

        var tdEstado = document.createElement('td');
        var badge = document.createElement('span');
        badge.className = 'badge ' + etiqueta.clase;
        badge.setAttribute('data-estado-badge', '');
        badge.textContent = etiqueta.texto;
        tdEstado.appendChild(badge);

        tr.appendChild(tdCodigo);
        tr.appendChild(tdNombre);
        tr.appendChild(tdEstado);
        return tr;
        }

        function crearTablaFichas() {
        var body = fichasHoyBody();
        if (body) return body;
        var zona = fichasHoyZona();
        if (!zona) return null;
        var plantilla = document.getElementById('fichas-hoy-plantilla');
        if (!plantilla || !plantilla.content || !plantilla.content.firstElementChild) return null;
        // Solo se materializa cuando el servidor no pintó tabla: si existiera,
        // fichasHoyBody() ya la habría devuelto arriba.
        var contenedor = plantilla.content.firstElementChild.cloneNode(true);
        // El id se asigna al materializar: dentro del <template> inert no existe.
        var tbodyNuevo = contenedor.querySelector('tbody');
        if (tbodyNuevo) tbodyNuevo.id = 'fichas-hoy-body';
        var previos = zona.querySelectorAll('.empty-state, .data-table-container');
        Array.prototype.forEach.call(previos, function (nodo) {
        if (nodo.parentNode) nodo.parentNode.removeChild(nodo);
        });
        zona.appendChild(contenedor);
        return tbodyNuevo;
        }

        function buscarFilaFicha(info) {
        var body = fichasHoyBody();
        if (!body) return null;
        if (info.id > 0) {
        var porId = body.querySelector('tr[data-reserva-id="' + info.id + '"]');
        if (porId) return porId;
        }
        if (info.consecutivo > 0) {
        var todas = body.querySelectorAll('tr[data-consecutivo]');
        for (var i = 0; i < todas.length; i++) {
        if (parseInt(todas[i].getAttribute('data-consecutivo'), 10) === info.consecutivo) return todas[i];
        }
        }
        return null;
        }

        function aplicarEstadoFila(tr, estado) {
        var estadoNorm = normalizarEstado(estado);
        var etiqueta = etiquetaEstado(estadoNorm);
        var badge = tr.querySelector('[data-estado-badge]') || tr.querySelector('.badge');
        if (badge) {
        badge.className = 'badge ' + etiqueta.clase;
        badge.setAttribute('data-estado-badge', '');
        if (badge.textContent !== etiqueta.texto) badge.textContent = etiqueta.texto;
        }
        if (tr.getAttribute('data-estado') !== estadoNorm) {
        tr.setAttribute('data-estado', estadoNorm);
        var ficha = tr.getAttribute('data-ficha') || '';
        var nombre = tr.getAttribute('data-nombre') || '';
        tr.setAttribute('data-busqueda', (ficha + ' ' + nombre + ' ' + estadoNorm).toLowerCase());
        }
        }

        function insertarFilaFicha(tr) {
        var body = crearTablaFichas();
        if (!body) return null;
        if (!(tr instanceof HTMLTableRowElement)) return null;
        body.insertBefore(tr, body.firstChild);
        return tr;
        }

        function registrarFichaValidada(reservaId, consecutivo, nombre, indiceFichas, estado) {
        var data = indiceFichas || {};
        var estadoFinal = normalizarEstado(estado || 'entregado');
        var refId = reservaId || (data.id || data.reservaId || 0);
        var refConsecutivo = consecutivo || (data.consecutivo || 0);
        var nombreFinal = nombre || data.nombre_completo || data.aprendiz || data.nombre || '';

        // El nombre se completa desde el índice del servidor: api/v1/canjear.php solo
        // devuelve id y consecutivo.
        if (!nombreFinal && refId && indiceFichas && indiceFichas['id:' + refId]) {
        nombreFinal = indiceFichas['id:' + refId].n || '';
        }
        if (!nombreFinal && refConsecutivo && indiceFichas && indiceFichas['c:' + refConsecutivo]) {
        nombreFinal = indiceFichas['c:' + refConsecutivo].n || '';
        }

        var existente = buscarFilaFicha({ id: Number(refId) || 0, consecutivo: Number(refConsecutivo) || 0 });
        if (existente) {
        aplicarEstadoFila(existente, estadoFinal);
        if (nombreFinal && (existente.getAttribute('data-nombre') || '') === '') {
        existente.setAttribute('data-nombre', nombreFinal);
        var celdaNombre = existente.children[1];
        if (celdaNombre) celdaNombre.textContent = nombreFinal;
        }
        animarFilaNueva(existente);
        return existente;
        }

        var tr = crearFilaFicha(refConsecutivo, nombreFinal, estadoFinal);
        if (refId) tr.setAttribute('data-reserva-id', String(Number(refId)));
        return insertarFilaFicha(tr);
        }



        function verificarVacioFichas() {
        var body = fichasHoyBody();
        var zona = fichasHoyZona();
        if (!body || !zona) return;
        if (body.querySelector('tr[data-consecutivo]')) return;
        var contenedor = zona.querySelector('.data-table-container');
        if (contenedor) contenedor.remove();
        if (zona.querySelector('.empty-state')) return;
        var vacio = document.createElement('div');
        vacio.className = 'empty-state empty-state--vacio';
        vacio.id = 'fichas-hoy-vacio';
        var titulo = document.createElement('p');
        titulo.className = 'empty-state__title';
        titulo.textContent = 'No hay fichas registradas';
        var texto = document.createElement('p');
        texto.className = 'empty-state__text';
        texto.textContent = 'Las validaciones del día aparecerán aquí.';
        vacio.appendChild(titulo);
        vacio.appendChild(texto);
        zona.appendChild(vacio);
        }

        function sincronizarFichasDesdeServidor(lista) {
        if (!Array.isArray(lista)) return;
        var zona = fichasHoyZona();
        if (!zona) return;
        // Con un filtro activo la tabla muestra un subconjunto del servidor: no se
        // mezcla con el listado completo del polling.
        if (fichasHoyConFiltro()) return;
        if (!lista.length && !fichasHoyBody()) return;
        var body = fichasHoyBody();
        if (!body) body = crearTablaFichas();
        if (!body) return;

        // Con paginación (>1 página) el listado del servidor solo trae una parte:
        // se actualizan e insertan filas, pero nunca se elimina ninguna, para no
        // borrar fichas que pertenecen a otras páginas.
        var paginado = !!document.querySelector('.pagination');
        var vistos = {};

        lista.forEach(function(item) {
        if (!item) return;
        var info = {
        id: parseInt(item.id, 10) || 0,
        consecutivo: parseInt(item.consecutivo, 10) || 0
        };
        var nombre = item.nombre_completo || item.nombre || '';
        var estado = normalizarEstado(item.estado);
        if (info.id) vistos[String(info.id)] = true;
        var tr = buscarFilaFicha(info);
        if (!tr) {
        var nueva = crearFilaFicha(info.consecutivo, nombre, estado);
        if (info.id) nueva.setAttribute('data-reserva-id', String(info.id));
        insertarFilaFicha(nueva);
        return;
        }
        aplicarEstadoFila(tr, estado);
        if (nombre && tr.getAttribute('data-nombre') !== nombre) {
        tr.setAttribute('data-nombre', nombre);
        var celdaNombre = tr.children[1];
        if (celdaNombre) celdaNombre.textContent = nombre;
        }
        });

        // Reconciliación de bajas: una ficha 'pagado' que el servidor ya no lista
        // (p. ej. reserva liberada en caja) desaparece; los contadores los fija el
        // servidor en fijarContadoresServidor().
        // Con 100 fichas se alcanzó el LIMIT de la consulta: podría faltar alguna.
        if (paginado || lista.length >= 100) return;
        var servidor = {};
        lista.forEach(function (item) { if (item && item.id) servidor[String(parseInt(item.id, 10))] = true; });
        Array.prototype.slice.call(body.querySelectorAll('tr[data-reserva-id]')).forEach(function (tr) {
        var clave = tr.getAttribute('data-reserva-id') || '';
        if (!clave) return;
        if (!servidor[clave] && tr.parentNode) tr.parentNode.removeChild(tr);
        });
        if (!body.querySelector('tr[data-consecutivo]')) {
        // Sin filas, se vuelve al estado vacío que ya trae el template del servidor.
        verificarVacioFichas();
        }
        }

        function fijarContadoresServidor(contadores) {
        if (!contadores) return;
        fijarContadorEstadistica('stat-total', contadores.total);
        fijarContadorEstadistica('stat-entregados', contadores.entregados);
        fijarContadorEstadistica('stat-pendientes', contadores.pendientes);
        var entregadosHoy = document.getElementById('fichas-hoy-entregados');
        if (entregadosHoy) {
        var n = parseInt(contadores.entregados, 10);
        if (isNaN(n) || n < 0) n = 0;
        if (entregadosHoy.textContent !== String(n)) entregadosHoy.textContent = String(n);
        }
        }

        function fijarContadorEstadistica(id, valor) {
        var el = document.getElementById(id);
        if (!el) return;
        var numero = parseInt(valor, 10);
        if (isNaN(numero) || numero < 0) numero = 0;
        if (el.textContent !== String(numero)) el.textContent = String(numero);
        }

        function fijarContadorCaja(valor) {
        var el = document.getElementById('caja-header-count');
        var numero = parseInt(valor, 10);
        if (isNaN(numero) || numero < 0) numero = 0;
        if (el) el.textContent = String(numero);
        }

        // ---------------------------------------------------------------------------
        // 'Pendientes en Caja': sincronización en vivo sin robar el foco.
        // ---------------------------------------------------------------------------
        function normalizarHora(valor) {
        var texto = String(valor == null ? '' : valor);
        if (texto.length >= 5) return texto.slice(0, 5);
        return texto;
        }

        function crearFilaCaja(fila) {
        var csrf = document.getElementById('pendientes-caja');
        var token = csrf ? (csrf.getAttribute('data-csrf') || '') : '';
        var tr = document.createElement('tr');
        var idReserva = parseInt(fila.id, 10) || 0;
        tr.setAttribute('data-reserva-id', String(idReserva));
        tr.setAttribute('data-hora', normalizarHora(fila.hora_reserva));

        function celda(texto, clase) {
        var td = document.createElement('td');
        if (clase) td.className = clase;
        td.textContent = texto == null ? '' : String(texto);
        return td;
        }

        tr.appendChild(celda(fila.documento, 'caja-documento'));
        tr.appendChild(celda(fila.nombre_completo, 'caja-nombre'));
        tr.appendChild(celda(fila.ficha_aprendiz, 'caja-ficha'));
        tr.appendChild(celda(normalizarHora(fila.hora_reserva) || '—', null));

        var tdAcciones = document.createElement('td');
        tdAcciones.innerHTML = '<form action="admin_panel.php" method="POST" style="display:inline-block;" data-confirmar="¿Confirmar este pago?">' +
        '<input type="hidden" name="csrf_token" value="' + escaparHtml(token) + '">' +
        '<input type="hidden" name="id_reserva" value="' + idReserva + '">' +
        '<button type="submit" name="accion" value="pago_caja_confirmar" class="btn-primary" style="font-size:0.75rem;">Confirmar Pago</button>' +
        '</form> ' +
        '<form action="admin_panel.php" method="POST" style="display:inline-block;" data-confirmar="¿Liberar cupo?">' +
        '<input type="hidden" name="csrf_token" value="' + escaparHtml(token) + '">' +
        '<input type="hidden" name="id_reserva" value="' + idReserva + '">' +
        '<button type="submit" name="accion" value="pago_caja_liberar" class="btn-outline-primary" style="font-size:0.75rem;">Liberar</button>' +
        '</form>';
        tr.appendChild(tdAcciones);
        return tr;
        }

        function crearTablaCaja() {
        var body = document.getElementById('caja-body');
        if (body) return body;
        var zona = document.getElementById('caja-zona');
        if (!zona) return null;
        var vacio = document.getElementById('caja-vacio');
        if (vacio) vacio.remove();
        var contenedor = document.createElement('div');
        contenedor.className = 'data-table-container';
        contenedor.innerHTML = '<table class="data-table"><thead><tr><th>Documento</th><th>Nombre</th>' +
        '<th>Ficha</th><th>Hora Reserva</th><th>Acción</th></tr></thead>' +
        '<tbody></tbody></table>';
        zona.appendChild(contenedor);
        var tbodyNuevo = contenedor.querySelector('tbody');
        if (tbodyNuevo) tbodyNuevo.id = 'caja-body';
        return tbodyNuevo;
        }

        function restaurarVacioCaja() {
        var zona = document.getElementById('caja-zona');
        if (!zona) return;
        var contenedor = zona.querySelector('.data-table-container');
        if (contenedor) contenedor.remove();
        if (document.getElementById('caja-vacio')) return;
        var vacio = document.createElement('div');
        vacio.className = 'empty-state empty-state--vacio';
        vacio.id = 'caja-vacio';
        var titulo = document.createElement('p');
        titulo.className = 'empty-state__title';
        titulo.textContent = 'No hay reservas pendientes de pago en caja hoy';
        var texto = document.createElement('p');
        texto.className = 'empty-state__text';
        texto.textContent = 'Las reservas con estado pendiente de hoy aparecerán aquí.';
        vacio.appendChild(titulo);
        vacio.appendChild(texto);
        zona.appendChild(vacio);
        }

        var firmaCaja = null;

        function sincronizarCaja(filas) {
        var zona = document.getElementById('caja-zona');
        if (!zona) return;
        var lista = Array.isArray(filas) ? filas : [];
        fijarContadorCaja(lista.length);

        // Nunca se repinta mientras el operador interactúa dentro de la zona.
        if (zona.contains(document.activeElement)) return;

        var firma = lista.map(function(fila) { return String(parseInt(fila.id, 10) || 0); }).join(',') + '|' + lista.length;
        if (firma === firmaCaja && (lista.length === 0) === !zona.querySelector('.data-table-container')) return;
        firmaCaja = firma;

        if (!lista.length) {
        restaurarVacioCaja();
        return;
        }
        var body = crearTablaCaja();
        if (!body) return;

        // Se reconcilia por data-reserva-id conservando el nodo de las filas que ya
        // están en pantalla: el formulario pulsado no se reemplaza.
        var existentes = {};
        Array.prototype.slice.call(body.querySelectorAll('tr[data-reserva-id]')).forEach(function(tr) {
        existentes[tr.getAttribute('data-reserva-id')] = tr;
        });
        var anterior = null;
        var vistos = {};
        lista.forEach(function(fila) {
        var clave = String(parseInt(fila.id, 10) || 0);
        var tr = existentes[clave] || crearFilaCaja(fila);
        delete existentes[clave];
        vistos[clave] = true;
        if (anterior === null) {
        body.insertBefore(tr, body.firstChild);
        } else {
        anterior.parentNode.insertBefore(tr, anterior.nextSibling);
        }
        anterior = tr;
        });
        Object.keys(existentes).forEach(function(clave) {
        if (!vistos[clave] && existentes[clave].parentNode) existentes[clave].parentNode.removeChild(existentes[clave]);
        });
        }

        function ajustarContadorEstadistica(id, delta) {
        var el = document.getElementById(id);
        if (!el) return;
        var actual = parseInt(el.textContent, 10);
        if (isNaN(actual)) actual = 0;
        fijarContadorEstadistica(id, Math.max(0, actual + delta));
        }

        function procesarEntregaEnPantalla(respuesta) {
        var info = respuesta && respuesta.info ? respuesta.info : {};
        var indice = respuesta && respuesta.indice ? respuesta.indice : null;
        var consecutivo = Number(info.consecutivo || 0);
        var reservaId = Number(info.id || info.reservaId || 0);
        var nombre = info.nombre || info.nombre_completo || info.aprendiz || '';

        var previa = buscarFilaFicha({ id: reservaId, consecutivo: consecutivo });
        var estadoPrevio = previa ? (previa.getAttribute('data-estado') || 'pagado') : 'pagado';
        var fila = registrarFichaValidada(reservaId, consecutivo, nombre, indice, 'entregado');

        // Contadores superiores: la reserva pasa de 'pagado' a 'entregado', así que
        // Entregados +1 y Pendientes -1 (con piso en 0). Si la ficha ya aparecía
        // como CANJEADA (doble escaneo, anti-rebote vencido) no se mueve nada.
        if (estadoPrevio !== 'entregado') {
        ajustarContadorEstadistica('stat-entregados', 1);
        ajustarContadorEstadistica('stat-pendientes', -1);
        ajustarEntregadosDeHoy(1);
        }
        return fila;
        }



        // Confirmación de las acciones de caja creadas dinámicamente: el marcado
        // lleva data-confirmar y aquí se pide confirmación antes del POST.
        document.addEventListener('submit', function (evento) {
        var form = evento.target;
        if (!form || form.nodeName !== 'FORM') return;
        var mensaje = form.getAttribute('data-confirmar');
        if (mensaje && !window.confirm(mensaje)) evento.preventDefault();
        }, true);

        // API compartida con el polling de 4 s (script independiente).
        window.AdminFichasHoy = {
        registrarEntrega: procesarEntregaEnPantalla,
        sincronizarFichas: sincronizarFichasDesdeServidor,
        sincronizarCaja: sincronizarCaja,
        fijarContadores: fijarContadoresServidor
        };

        if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', inicializarZonaFichas);
        } else {
        inicializarZonaFichas();
        }
})();
</script>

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
          var d = json.data || json || {};
          var nombre = d.aprendiz || d.nombre_completo || d.nombre || 'Aprendiz';
          var documento = d.documento ? ('Doc: ' + d.documento) : '';
          var programa = d.programa ? ('Programa: ' + d.programa) : '';
          var consecutivo = d.consecutivo ? ('Consecutivo: #' + d.consecutivo) : '';
          var hora = d.hora ? ('Hora: ' + d.hora) : '';
          var meta = [documento, programa, consecutivo, hora].filter(Boolean).map(function (texto) {
          return String(texto).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
          }).join(' · ');
          showFeedback('success', '✅ QR AUTÉNTICO · ALMUERZO ENTREGADO', nombre, meta);
          lastSuccessToken = qrValor;
          lastSuccessTime = Date.now();
          if (navigator.vibrate) { try { navigator.vibrate(200); } catch(e){} }
          beepSuccess();
          // 0 ms: la fila de "Fichas de Hoy" y sus contadores se pintan en el
          // mismo tick del 200 OK, sin recargar ni volver a consultar el servidor.
          if (window.AdminFichasHoy) {
          window.AdminFichasHoy.registrarEntrega({
          info: {
          consecutivo: d.consecutivo || 0,
          id: d.reservaId || d.id || 0,
          reservaId: d.reservaId || d.id || 0,
          nombre: nombre === 'Aprendiz' ? '' : nombre
          },
          indice: window.ADMIN_FICHAS_HOY || null
          });
          }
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
          console.warn('[QR] Validación rechazada:', { code: json.code, error: json.error, status: result.status });
 var mensajeQr = 'No se pudo validar el QR. Verifica tu conexión e intenta de nuevo; si persiste, registra el canje manualmente con el código de la ficha.';
          showFeedback('error', '❌ QR RECHAZADO', mensajeQr, '');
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
        console.warn('[QR] Lector no disponible: assets/js/html5-qrcode.min.js');
 showFeedback('error', 'No se pudo cargar el lector QR.', 'No se pudo cargar el lector de QR. Recarga la página; si el problema continúa, registra el canje con el código de la ficha.');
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
            btnActivar.hidden = true;
            btnDetener.hidden = false;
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
              btnActivar.hidden = false;
              btnDetener.hidden = true;
              var detail;
 if (err && err.name === 'NotAllowedError') {
 detail = 'Permiso de cámara bloqueado en el navegador. Habilítalo o registra el canje manualmente con el código de la ficha.';
 } else if (err && err.name === 'NotFoundError') {
 detail = 'No se detectó ninguna cámara. Registra el canje manualmente con el código de la ficha.';
 } else {
 detail = 'No se pudo activar la cámara.';
 }
 console.warn('[QR] Error de cámara:', err);
              showFeedback('error', 'No se pudo activar la cámara.', detail);
            });
          });
      }

      startWithConfig(hdCameraConfig, true);
    }

    function stopCamera() {
      if (!html5QrCode || !cameraActive) {
        cameraActive = false;
        btnActivar.hidden = false;
        btnDetener.hidden = true;
        return;
      }
      html5QrCode.stop().then(function() { return html5QrCode.clear(); }).catch(function(){}).then(function() {
        cameraActive = false;
        html5QrCode = null;
        btnActivar.hidden = false;
        btnDetener.hidden = true;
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
        fijarBadgeMenu('recargas', total);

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

 var csrfMeta = document.querySelector('meta[name="csrf-token"]');
 var csrfAttr = document.querySelector('.recarga-acciones input[type=hidden][name=csrf_token], .recarga-acciones input[type=hidden][name=csrftoken], .recarga-acciones input[type=hidden][name=codigo_csrf]');
 var csrfValue = csrfAttr ? csrfAttr.getAttribute('value') : (csrfMeta ? csrfMeta.getAttribute('content') : (window.CSRF_TOKEN || ''));
 var csrfName = csrfAttr ? (csrfAttr.getAttribute('name') || 'csrf_token') : 'csrf_token';

 var html = '<div class="data-table-container table-responsive"><table class="data-table"><thead><tr>' +
 '<th>Aprendiz</th><th>Monto / Método</th><th>Comprobante</th><th>Estado / Aprobado por</th><th>Acciones</th>' +
 '</tr></thead><tbody>';
 lista.forEach(function(r) {
 var doc = r.documento ? 'DOC. ' + escapeHtmlHtml(r.documento) : '';
 var saldo = '$' + Number(r.saldo_cop || 0).toLocaleString('es-CO');
 var metodo = r.metodo === 'efectivo' ? 'Efectivo en caja' : (r.metodo === 'nequi' ? 'Nequi' : escapeHtmlHtml(r.metodo || '—'));
 var fecha = r.creado_en ? escapeHtmlHtml(r.creado_en) : '';
 var estado = escapeHtmlHtml(r.estado || 'pendiente');
 var estadoClass = estado === 'aprobada' ? 'status-badge--success' : (estado === 'rechazada' ? 'status-badge--danger' : 'status-badge--warning');
 var estadoLabel = estado === 'aprobada' ? 'Aprobada' : (estado === 'rechazada' ? 'Rechazada' : 'Pendiente');
 var comprobante = '<span class="recarga-vacio">—</span>';
 if (r.comprobante_ruta) {
 comprobante = '<a class="comprobante-link" href="ver_comprobante.php?id=' + Number(r.id || 0) + '" target="_blank" rel="noopener noreferrer"' +
 (r.referencia ? ' title="Referencia: ' + escapeAttr(r.referencia) + '"' : '') + '>Ver pantallazo</a>';
 }
 var aprobador = '';
 if (r.aprobador_nombre) {
 aprobador = '<span class="recarga-aprobador">Aprobado por: <span class="recarga-aprobador__nombre">' + escapeHtmlHtml(r.aprobador_nombre) + '</span></span>';
 if (r.procesado_en) {
 aprobador += '<span class="recarga-aprobador__fecha">' + escapeHtmlHtml(r.procesado_en) + '</span>';
 }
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
 '<td class="celda-aprendiz" data-label="Aprendiz"><strong class="celda-aprendiz__nombre" title="' + escapeAttr(r.nombre_completo || '') + '">' + escapeHtmlHtml(r.nombre_completo || '') + '</strong><br>' +
 '<span class="celda-aprendiz__doc">' + doc + ' · Saldo: ' + saldo + '</span></td>' +
 '<td class="recarga-monto-metodo" data-label="Monto / Método"><strong class="recarga-monto">$' + Number(r.monto_cop || 0).toLocaleString('es-CO') + ' COP</strong>' +
 '<span class="recarga-metodo">' + metodo + '</span></td>' +
 '<td class="recarga-comprobante" data-label="Comprobante">' + comprobante + '</td>' +
 '<td class="recarga-estado" data-label="Estado / Aprobado por"><span class="status-badge ' + estadoClass + '">' + estadoLabel + '</span>' +
 (fecha ? '<span class="recarga-fecha">' + fecha + '</span>' : '') +
 aprobador + '</td>' +
 '<td class="recarga-celda-acciones" data-label="Acciones">' + accion + '</td>' +
 '</tr>';
 });
      var nuevo = document.createElement('div');
      nuevo.innerHTML = html;
      var nodo = nuevo.firstElementChild;
      nodo.dataset.pollSnap = String(total);
      section.appendChild(nodo);
    }

        // Los badges del menú comparten la semántica ámbar/neutro del servidor.
        function fijarBadgeMenu(clave, valor) {
            var n = Math.max(0, parseInt(valor, 10) || 0);
            var nodos = document.querySelectorAll(
                clave === 'caja' ? '#badge-caja, [data-badge-menu="caja"]' : '#badge-recargas, [data-badge-menu="recargas"]'
            );
            Array.prototype.forEach.call(nodos, function (badge) {
                if (badge.textContent !== String(n)) badge.textContent = String(n);
                badge.classList.toggle('is-alerta', n > 0);
                badge.classList.toggle('is-cero', n === 0);
            });
        }

    function escapeHtmlHtml(s) {
      return String(s == null ? '' : s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
    }
    function escapeAttr(s) { return escapeHtmlHtml(s); }

    function encuesta() {
    if (actualizando) return;
    actualizando = true;
    // Corte a los 8 s: una petición colgada no debe congelar la encuesta.
    var control = (typeof AbortController === 'function') ? new AbortController() : null;
    var corte = control ? setTimeout(function () { try { control.abort(); } catch (e) {} }, 8000) : null;
    fetch('api/v1/estado_tiempo_real.php', {
    method: 'GET',
    credentials: 'same-origin',
    cache: 'no-store',
    headers: { 'Accept': 'application/json' },
    signal: control ? control.signal : undefined
    })
    .then(function(res) {
    if (!res.ok) throw new Error('HTTP ' + res.status);
    return res.json();
    })
    .then(function(json) {
    if (!json || json.success !== true) { marcarFalloConexion(); return; }
 marcarConexionOk();
    // 'Fichas de Hoy' y 'Pendientes en Caja' se reconcilian en sitio; ninguna
    // de estas funciones toca document.activeElement.
    var live = window.AdminFichasHoy || null;
    if (live) {
    if (esRolConContadores()) live.fijarContadores(json.contadores);
    if (json.fichas_hoy) live.sincronizarFichas(json.fichas_hoy);
    if (json.pendientes_caja) live.sincronizarCaja(json.pendientes_caja);
            if (Array.isArray(json.pendientes_caja)) fijarBadgeMenu('caja', json.pendientes_caja.length);
    }
    if (json.recargas_pendientes) {
    renderRecargasPendientes(json.recargas_pendientes);
    }
    })
    .catch(function() { marcarFalloConexion(); })
    .then(function() {
    if (corte) clearTimeout(corte);
    actualizando = false;
    });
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

    <!-- Anti doble envío: un POST en curso bloquea el resto de botones del mismo
         formulario y rotula el pulsado como "Procesando...". El botón que envía
         NO se desactiva (disabled omitiría su name=accion en el POST): se marca
         con la clase .is-procesando (opacity .7 + pointer-events:none). -->
    <script>
    (function () {
    'use strict';

    var TIMEOUT_MS = 20000;

    function restaurar(form) {
    if (!form) return;
    form.removeAttribute('data-procesando');
    var marcados = form.querySelectorAll('[data-procesando-btn]');
    Array.prototype.forEach.call(marcados, function (boton) {
    boton.classList.remove('is-procesando');
    boton.removeAttribute('aria-busy');
    boton.removeAttribute('data-procesando-btn');
    if (boton.hasAttribute('data-texto-original')) {
    if (boton.nodeName === 'INPUT') {
    boton.value = boton.getAttribute('data-texto-original');
    } else {
    boton.textContent = boton.getAttribute('data-texto-original');
    }
    boton.removeAttribute('data-texto-original');
    }
    });
    var bloqueados = form.querySelectorAll('[data-bloqueado]');
    Array.prototype.forEach.call(bloqueados, function (boton) {
    boton.disabled = false;
    boton.removeAttribute('data-bloqueado');
    });
    }

    document.addEventListener('submit', function (evento) {
    var form = evento.target;
    if (!form || form.nodeName !== 'FORM') return;
    if (String(form.getAttribute('method') || 'get').toLowerCase() !== 'post') return;
    // Confirmaciones canceladas o handlers que abortan el envío.
    if (evento.defaultPrevented) return;
    if (form.getAttribute('data-procesando') === '1') {
    evento.preventDefault();
    return;
    }
    var destino = form.getAttribute('target');
    if (destino && destino !== '_self') return;

    // Se engancha un handler ligado al formulario para restaurar el estado si el
    // usuario cancela un confirm() posterior; en ese caso el submit se aborta.
    form.addEventListener('submit', function interno(e) {
    form.removeEventListener('submit', interno, false);
    if (e.defaultPrevented) restaurar(form);
    }, false);
    form.setAttribute('data-procesando', '1');
    var pulsado = evento.submitter || null;
    var botones = form.querySelectorAll('button[type="submit"], input[type="submit"]');
    Array.prototype.forEach.call(botones, function (boton, indice) {
    if (!pulsado && indice === 0) pulsado = boton;
    if (boton === pulsado) {
    boton.setAttribute('data-procesando-btn', '1');
    boton.setAttribute('aria-busy', 'true');
    boton.classList.add('is-procesando');
    if (boton.nodeName === 'INPUT') {
    boton.setAttribute('data-texto-original', boton.value);
    boton.value = 'Procesando...';
    } else {
    boton.setAttribute('data-texto-original', boton.textContent);
    boton.textContent = 'Procesando...';
    }
    } else if (boton !== pulsado) {
    boton.disabled = true;
    boton.setAttribute('data-bloqueado', '1');
    }
    });
    window.setTimeout(function () { restaurar(form); }, TIMEOUT_MS);
    }, false);

    // Al volver con el botón Atrás (bfcache) el formulario puede seguir marcado:
    // se devuelve a su estado normal para que no quede "Procesando...".
    window.addEventListener('pageshow', function (evento) {
    if (!evento.persisted) return;
    var marcados = document.querySelectorAll('form[data-procesando]');
    Array.prototype.forEach.call(marcados, restaurar);
    });
    })();
    </script>

    <!-- Pestañas + encabezado dinámico: hash, aria-selected y título del módulo -->
    <script>
    (function () {
        'use strict';

        var TABS_ADMIN = ['tab-escaner', 'tab-caja', 'tab-recargas', 'tab-analitica', 'tab-auditoria'];

        // Cada pestaña define el rubro y el título del encabezado principal. Se
        // conservan separados (kicker + h1) para no romper la jerarquía visual.
        var ENCABEZADOS = {
            'tab-escaner': {
                kicker: 'MÓDULO DE ATENCIÓN',
                titulo: 'Validación de Fichas',
                subtitulo: 'Verifica el código de reserva presentado por el aprendiz antes de despachar el almuerzo.'
            },
            'tab-caja': {
                kicker: 'GESTIÓN DE CAJA',
                titulo: 'Reservas Pendientes',
                subtitulo: 'Confirmación y cobro de almuerzos en efectivo o Nequi directo.'
            },
            'tab-recargas': {
                kicker: 'BILLETERA INTERNA',
                titulo: 'Solicitudes de Recarga',
                subtitulo: 'Revisión y aprobación de comprobantes de saldo para aprendices.'
            },
            'tab-analitica': {
                kicker: 'REPORTES Y ESTADÍSTICAS',
                titulo: 'Métricas del Servicio',
                subtitulo: 'Rendimiento de entregas, horas pico y canales de pago de hoy.'
            },
            'tab-auditoria': {
                kicker: 'SEGURIDAD Y AUDITORÍA',
                titulo: 'Registro de Eventos',
                subtitulo: 'Trazabilidad detallada de inicios de sesión, recargas y canjes.'
            }
        };

        function fijarTexto(id, texto) {
            var el = document.getElementById(id);
            if (el && el.textContent !== texto) el.textContent = texto;
        }

        function actualizarEncabezado(tabId) {
            var datos = ENCABEZADOS[tabId] || ENCABEZADOS['tab-escaner'];
            fijarTexto('encabezado-kicker', datos.kicker);
            fijarTexto('encabezado-titulo', datos.titulo);
            fijarTexto('encabezado-subtitulo', datos.subtitulo);
            document.title = datos.titulo + ' | Panel de Cafetería | SENA';
        }

        function activateTab(tabId) {
            // Whitelist + existencia real del panel: cocina no tiene todos los tabs.
            if (TABS_ADMIN.indexOf(tabId) === -1 || !document.getElementById(tabId)) tabId = 'tab-escaner';

            document.querySelectorAll(".admin-tab-link").forEach(function (link) {
                var activo = link.getAttribute("data-tab") === tabId;
                link.classList.toggle("is-active", activo);
                link.setAttribute("aria-selected", activo ? "true" : "false");
            });

            document.querySelectorAll(".admin-tab-panel").forEach(function (panel) {
                panel.classList.remove("is-active", "d-block");
                panel.style.display = "none";
            });

            var target = document.getElementById(tabId);
            if (target) {
                target.classList.add("is-active");
                target.style.display = "block";
            }

            actualizarEncabezado(tabId);

            if (window.location.hash !== "#" + tabId) {
                history.replaceState(null, "", "#" + tabId);
            }
        }

        document.querySelectorAll(".admin-tab-link").forEach(function (link) {
            link.addEventListener("click", function (evento) {
                evento.preventDefault();
                activateTab(this.getAttribute("data-tab"));
            });
        });

        // Atrás/Adelante del navegador sobre el hash: el encabezado se resincroniza.
        window.addEventListener("hashchange", function () {
            activateTab(String(window.location.hash || "").replace(/^#/, ""));
        });

        // Carga inicial: hash válido > enlace activo del servidor > escáner.
        var hashInicial = String(window.location.hash || "").replace(/^#/, "");
        if (TABS_ADMIN.indexOf(hashInicial) === -1) {
            var primero = document.querySelector(".admin-tab-link.is-active");
            var tabActivo = primero ? primero.getAttribute("data-tab") : "";
            hashInicial = TABS_ADMIN.indexOf(tabActivo) !== -1 ? tabActivo : "tab-escaner";
        }
        activateTab(hashInicial);
    })();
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

        // El backend puede mandar 2 o 3 canales segun el dia. Estos son los
        // nombres que llegan en los labels (minusculas, sin tildes).
        var COLOR_CANAL = {
            'saldo': '#0B3B1E',
            'nequi': '#2E7D32',
            'efectivo': '#F39C12'
        };
        var COLORES_RESPALDO = ["#64748B", "#0EA5E9", "#F59E0B", "#8B5CF6"];

        function colorPorCanal(etiqueta, indice) {
            var clave = String(etiqueta == null ? "" : etiqueta)
                .toLowerCase()
                .normalize("NFD")
                .replace(/[\u0300-\u036f]/g, "")
                .replace(/[^a-z]/g, "");
            if (COLOR_CANAL[clave]) return COLOR_CANAL[clave];
            if (clave.indexOf('saldo') === 0 || clave.indexOf('billetera') === 0) return COLOR_CANAL.saldo;
            if (clave.indexOf('nequi') !== -1) return COLOR_CANAL.nequi;
            if (clave.indexOf('efectivo') !== -1 || clave.indexOf('caja') !== -1) return COLOR_CANAL.efectivo;
            return COLORES_RESPALDO[indice % COLORES_RESPALDO.length];
        }

        function construirCharts(){
            if (typeof Chart === 'undefined') return;
            var ctxH = document.getElementById('chart-entregas-hora');
            var ctxM = document.getElementById('chart-modalidad-pago');

            if (ctxH && !chartHora) {
                chartHora = new Chart(ctxH, {
                    type: 'bar',
                    data: {
                        labels: horaLabels,
                        datasets: [{
                            label: 'Entregas',
                            data: horaData,
                            backgroundColor: 'rgba(11, 59, 30, 0.72)',
                            borderColor: '#0B3B1E',
                            borderWidth: 1,
                            borderRadius: 4,
                            barThickness: 16
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        layout: {
                            // Holgura inferior: las etiquetas de hora no se recortan.
                            padding: { top: 8, right: 8, bottom: 24, left: 4 }
                        },
                        plugins: {
                            legend: { display: false },
                            tooltip: {
                                backgroundColor: "rgba(15, 23, 42, 0.94)",
                                titleColor: "#F8FAFC",
                                bodyColor: "#E2E8F0",
                                borderColor: "#334155",
                                borderWidth: 1,
                                cornerRadius: 6,
                                padding: 10,
                                displayColors: false,
                                callbacks: {
                                    label: function (contexto) {
                                        var valor = Number(contexto.parsed.y || 0);
                                        return valor + (valor === 1 ? ' entrega' : ' entregas');
                                    }
                                }
                            }
                        },
                        scales: {
                            x: {
                                grid: { display: false },
                                ticks: {
                                    autoSkip: true,
                                    maxRotation: 0,
                                    minRotation: 0,
                                    color: "#64748B",
                                    font: { size: 11 }
                                }
                            },
                            y: {
                                beginAtZero: true,
                                grid: { color: "rgba(148, 163, 184, 0.25)" },
                                ticks: { precision: 0, color: "#64748B" }
                            }
                        }
                    }
                });
            }

            if (ctxM && !chartMod) {
                var etiquetas = Array.isArray(modLabels) ? modLabels : [];
                var colores = etiquetas.map(function (etiqueta, indice) {
                    return colorPorCanal(etiqueta, indice);
                });
                if (!colores.length) colores = [COLOR_CANAL.saldo];
                chartMod = new Chart(ctxM, {
                    type: 'doughnut',
                    data: {
                        labels: etiquetas,
                        datasets: [{
                            data: modData,
                            backgroundColor: colores,
                            borderColor: "#FFFFFF",
                            borderWidth: 2,
                            hoverOffset: 4
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        cutout: "62%",
                        layout: { padding: { top: 4, right: 8, bottom: 4, left: 8 } },
                        plugins: {
                            legend: {
                                position: "bottom",
                                labels: { boxWidth: 12, boxHeight: 12, usePointStyle: true, color: "#334155" }
                            },
                            tooltip: {
                                backgroundColor: "rgba(15, 23, 42, 0.94)",
                                titleColor: "#F8FAFC",
                                bodyColor: "#E2E8F0",
                                borderColor: "#334155",
                                borderWidth: 1,
                                cornerRadius: 6,
                                padding: 10,
                                callbacks: {
                                    label: function (contexto) {
                                        var total = contexto.dataset.data.reduce(function (a, b) {
                                            return a + Number(b || 0);
                                        }, 0);
                                        var valor = Number(contexto.parsed || 0);
                                        var pct = total > 0 ? Math.round((valor / total) * 100) : 0;
                                        return " " + contexto.label + ": " + valor + " (" + pct + "%)";
                                    }
                                }
                            }
                        }
                    }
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
                    construirCharts();
                    resizeCharts();
                }, 50);
            });
        });
        
        if (document.readyState==='loading'){
            document.addEventListener('DOMContentLoaded', construirCharts);
        } else {
            construirCharts();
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
            // El salto de línea del CSV debe ser un escape (\n) dentro de la cadena:
            // un salto real en el fuente rompía la sintaxis de todo el bloque <script>.
            var csv = rows.map(function(r){ return r.map(function(c){ var v=String(c==null?'':c); return '"'+v.replace(/"/g,'""')+'"'; }).join(','); }).join('\n');
            var blob = new Blob([csv], {type:'text/csv;charset=utf-8;'});
            var a = document.createElement('a');
            a.href = URL.createObjectURL(blob);
            a.download = 'analitica_<?= htmlspecialchars($fecha_hoy ?? date('Y-m-d'), ENT_QUOTES, 'UTF-8') ?>.csv';
            document.body.appendChild(a); a.click(); document.body.removeChild(a);
        });
    })();
</script>
<script>
document.addEventListener('DOMContentLoaded', function () {
  'use strict';

  var contenedor = document.getElementById('auditoria-tabla-container');
  var tbody = document.getElementById('auditoria-tbody');
  if (!contenedor || !tbody) return;

  var nav = document.getElementById('auditoria-paginacion');
  var info = document.getElementById('auditoria-info');
  var prev = document.getElementById('auditoria-prev');
  var next = document.getElementById('auditoria-next');
  var buscador = document.getElementById('buscador');
  var botonesCat = document.querySelectorAll('.audit-cat');

  var catActual = contenedor.getAttribute('data-cat-aud') || 'sesiones';
  var paginaActual = parseInt((nav && nav.getAttribute('data-pagina')) || '1', 10);
  if (!paginaActual || paginaActual < 1) paginaActual = 1;
  var controlador = null;
  var temporizador = null;

  function escapeHTML(valor) {
    var mapa = {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'};
    return String(valor == null ? '' : valor).replace(/[&<>"']/g, function (c) {
      return mapa[c];
    });
  }

  function tabAuditoriaActiva() {
    var tab = document.getElementById('tab-auditoria');
    return !!(tab && tab.classList.contains('is-active'));
  }

  function urlListado(pagina) {
    var params = new URLSearchParams();
    params.set('cat_aud', catActual);
    if (pagina > 1) params.set('pagina_aud', String(pagina));
    var q = buscador ? buscador.value.trim() : '';
    if (q) params.set('buscar', q);
    return 'admin_panel.php?' + params.toString() + '#tab-auditoria';
  }

  function actualizarURL() {
    try {
      history.replaceState(null, '', urlListado(paginaActual));
    } catch (error) {
      // Navegadores sin History API: la vista sigue funcionando.
    }
  }

  function marcarCategoria(categoria) {
    Array.prototype.forEach.call(botonesCat, function (boton) {
      var activa = boton.getAttribute('data-cat-aud') === categoria;
      boton.classList.toggle('is-active', activa);
      boton.setAttribute('aria-selected', activa ? 'true' : 'false');
    });
  }

  function pintarConteos(conteos) {
    Object.keys(conteos || {}).forEach(function (clave) {
      var badge = document.querySelector('[data-count-aud="' + clave + '"]');
      if (badge) badge.textContent = String(Number(conteos[clave]) || 0);
    });
  }

  function pintarFilas(filas) {
    if (!filas.length) {
      tbody.innerHTML = '<tr class="audit-empty-row"><td colspan="5" class="audit-empty-cell">No hay movimientos en esta categoría</td></tr>';
      return;
    }
    var html = '';
    filas.forEach(function (fila) {
      var clase = escapeHTML(fila.clase || 'badge-neutral');
      html += '<tr>' +
        '<td data-label="Fecha" style="white-space:nowrap;font-variant-numeric:tabular-nums;color:var(--text-secondary);">' + escapeHTML(fila.fecha) + '</td>' +
        '<td data-label="Usuario">' + escapeHTML(fila.nombre_completo || 'Sistema') + '</td>' +
        '<td data-label="Acción"><span class="badge ' + clase + '">' + escapeHTML(fila.etiqueta || fila.accion) + '</span></td>' +
        '<td data-label="Detalle" style="color:var(--text-secondary);">' + escapeHTML(fila.detalle) + '</td>' +
        '<td class="td-ip" data-label="IP">' + escapeHTML(fila.ip) + '</td>' +
      '</tr>';
    });
    tbody.innerHTML = html;
  }

  function marcarBoton(boton, deshabilitado) {
    if (!boton) return;
    if (deshabilitado) {
      boton.classList.add('pagination__link--disabled');
      boton.setAttribute('aria-disabled', 'true');
      boton.setAttribute('tabindex', '-1');
    } else {
      boton.classList.remove('pagination__link--disabled');
      boton.removeAttribute('aria-disabled');
      boton.removeAttribute('tabindex');
    }
  }

  function pintarPaginacion(datos) {
    var totalPaginas = Math.max(1, Number(datos.total_paginas) || 1);
    var totalRegistros = Number(datos.total_registros) || 0;
    paginaActual = Math.max(1, Number(datos.pagina) || 1);

    if (info) {
      info.textContent = 'Página ' + paginaActual + ' de ' + totalPaginas + ' · ' + totalRegistros + ' movimientos';
    }
    if (nav) {
      nav.hidden = totalPaginas <= 1;
      nav.setAttribute('data-pagina', String(paginaActual));
    }
    marcarBoton(prev, paginaActual <= 1);
    marcarBoton(next, paginaActual >= totalPaginas);
    if (prev) prev.setAttribute('href', urlListado(Math.max(1, paginaActual - 1)));
    if (next) next.setAttribute('href', urlListado(Math.min(totalPaginas, paginaActual + 1)));
  }

  function cargar(categoria, pagina) {
    if (controlador) controlador.abort();
    var miControlador = new AbortController();
  catActual = categoria;
  marcarCategoria(categoria);
  contenedor.setAttribute('data-cat-aud', categoria);
    controlador = miControlador;

    var params = new URLSearchParams();
    params.set('cat_aud', categoria);
    params.set('pagina', String(pagina));
    var q = buscador ? buscador.value.trim() : '';
    if (q) params.set('buscar', q);

    contenedor.setAttribute('aria-busy', 'true');
    fetch('api/v1/auditoria_listar.php?' + params.toString(), {
      method: 'GET',
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json' },
      signal: miControlador.signal
    }).then(function (respuesta) {
      if (!respuesta.ok) throw new Error('HTTP ' + respuesta.status);
      return respuesta.json();
    }).then(function (datos) {
      if (!datos || datos.success !== true) throw new Error('Respuesta inválida');
      catActual = categoria;
      paginaActual = Math.max(1, Number(datos.pagina) || 1);
      pintarConteos(datos.conteos || {});
      pintarFilas(datos.filas || []);
      pintarPaginacion(datos);
      marcarCategoria(catActual);
      contenedor.setAttribute('data-cat-aud', catActual);
      actualizarURL();
      if (controlador === miControlador) contenedor.removeAttribute('aria-busy');
    }).catch(function (error) {
      if (error && error.name === 'AbortError') return;
      tbody.innerHTML = '<tr class="audit-empty-row"><td colspan="5" class="audit-empty-cell">No se pudo cargar la auditoría. Intenta de nuevo.</td></tr>';
      if (controlador === miControlador) contenedor.removeAttribute('aria-busy');
    });
  }

  Array.prototype.forEach.call(botonesCat, function (boton) {
    boton.addEventListener('click', function (evento) {
      evento.preventDefault();
      var categoria = boton.getAttribute('data-cat-aud');
      if (!categoria) return;
      window.clearTimeout(temporizador);
      cargar(categoria, 1);
    });
  });

  if (prev) {
    prev.addEventListener('click', function (evento) {
      evento.preventDefault();
      if (prev.getAttribute('aria-disabled') === 'true') return;
      cargar(catActual, Math.max(1, paginaActual - 1));
    });
  }

  if (next) {
    next.addEventListener('click', function (evento) {
      evento.preventDefault();
      if (next.getAttribute('aria-disabled') === 'true') return;
      cargar(catActual, paginaActual + 1);
    });
  }

  if (buscador) {
    buscador.addEventListener('input', function () {
      if (!tabAuditoriaActiva()) return;
      window.clearTimeout(temporizador);
      temporizador = window.setTimeout(function () {
        cargar(catActual, 1);
      }, 300);
    });

    if (buscador.form) {
      buscador.form.addEventListener('submit', function (evento) {
        if (!tabAuditoriaActiva()) return;
        evento.preventDefault();
        window.clearTimeout(temporizador);
        cargar(catActual, 1);
      });
    }
  }

  // El conmutador de pestañas reescribe el hash: restauramos ?cat_aud.
  Array.prototype.forEach.call(document.querySelectorAll('.admin-tab-link[data-tab="tab-auditoria"]'), function (enlace) {
    enlace.addEventListener('click', function () {
      window.setTimeout(actualizarURL, 0);
    });
  });
});
</script>
</body>
</html>
