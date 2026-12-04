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
require_once BASE_PATH . '/config/auditoria.php';
require_once BASE_PATH . '/config/qr.php';
require_once BASE_PATH . '/app/Models/BilleteraModel.php';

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
        $stmt_sr = $pdo->prepare("SELECT COALESCE(SUM(monto_cop), 0) FROM recargas_saldo WHERE DATE(creado_en) = :fecha AND estado = 'aprobada'");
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

require BASE_PATH . '/views/admin/panel.php';
