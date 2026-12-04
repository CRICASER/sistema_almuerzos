<?php
declare(strict_types=1);

/**
 * Pruebas de la billetera interna sin conexión a MySQL.
 * Ejecutar: C:\xampp\php\php.exe tests\test_billetera.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Estas pruebas solo se ejecutan por CLI.\n");
}

define('ROOT', dirname(__DIR__));
require_once ROOT . '/app/Models/BilleteraModel.php';
require_once ROOT . '/app/Models/ReservaModel.php';

$pruebas = 0;
$fallos = 0;

function check(bool $condicion, string $mensaje): void
{
    if (!$condicion) {
        throw new RuntimeException($mensaje);
    }
}

function probar(string $nombre, callable $fn): void
{
    global $pruebas, $fallos;
    $pruebas++;
    try {
        $fn();
        echo "[OK]    " . $nombre . "\n";
    } catch (Throwable $e) {
        $fallos++;
        echo "[FALLO] " . $nombre . ": " . $e->getMessage() . "\n";
    }
}

function esperarInvalidacion(callable $fn, string $mensaje): void
{
    try {
        $fn();
    } catch (InvalidArgumentException $e) {
        return;
    }
    throw new RuntimeException($mensaje . ' (no lanzó InvalidArgumentException)');
}

function esperarCodigo(callable $fn, int $codigo, string $mensaje): void
{
    try {
        $fn();
    } catch (RuntimeException $e) {
        check((int) $e->getCode() === $codigo, $mensaje . ' (código ' . $e->getCode() . ')');
        return;
    }
    throw new RuntimeException($mensaje . ' (no lanzó RuntimeException)');
}

function fuente(string $archivo): string
{
    $contenido = file_get_contents(ROOT . '/' . $archivo);
    check($contenido !== false, 'No se pudo leer ' . $archivo);
    return (string) $contenido;
}

function fuenteVista(string $controlador, string $vista): string
{
    return fuente($controlador) . "\n" . fuente($vista);
}

function fuenteMetodo(string $clase, string $metodo): string
{
    $r = new ReflectionMethod($clase, $metodo);
    $lineas = file($r->getFileName());
    check($lineas !== false, 'No se pudo leer la clase ' . $clase);
    return implode('', array_slice(
        $lineas,
        $r->getStartLine() - 1,
        $r->getEndLine() - $r->getStartLine() + 1
    ));
}

probar('Constantes monetarias y límites', function (): void {
    check(BilleteraModel::MONTO_MINIMO === 2000, 'MONTO_MINIMO debe ser 2000');
    check(BilleteraModel::MONTO_MAXIMO === 100000, 'MONTO_MAXIMO debe ser 100000');
    check(BilleteraModel::PASO_MONTO === 1000, 'PASO_MONTO debe ser 1000');
    check(BilleteraModel::MAX_PENDIENTES === 3, 'MAX_PENDIENTES debe ser 3');
    check(BilleteraModel::COSTO_ALMUERZO === 2000, 'COSTO_ALMUERZO debe ser 2000');
});

probar('Montos válidos e inválidos', function (): void {
    foreach ([2000, 3000, 10000, 100000] as $monto) {
        BilleteraModel::validarMonto($monto);
    }
    foreach ([0, 1999, 2001, 2500, 100001, 150000, -1000] as $monto) {
        esperarInvalidacion(
            fn () => BilleteraModel::validarMonto($monto),
            'El monto ' . $monto . ' debe rechazarse'
        );
    }
});

probar('Métodos, acciones y estado pendiente', function (): void {
    BilleteraModel::validarMetodo('nequi');
    BilleteraModel::validarMetodo('efectivo');
    esperarInvalidacion(fn () => BilleteraModel::validarMetodo('tarjeta'), 'Método inválido');
    esperarInvalidacion(fn () => BilleteraModel::validarMetodo('NEQUI'), 'Método debe ser exacto');

    BilleteraModel::validarAccion('aprobar');
    BilleteraModel::validarAccion('rechazar');
    esperarInvalidacion(fn () => BilleteraModel::validarAccion('cancelar'), 'Acción inválida');

    BilleteraModel::validarEstadoPendiente('pendiente');
    foreach (['aprobada', 'rechazada', ''] as $estado) {
        esperarCodigo(
            fn () => BilleteraModel::validarEstadoPendiente($estado),
            409,
            'El estado ' . $estado . ' no debe procesarse dos veces'
        );
    }
});

probar('Ruta de comprobante y límite de 2 MB', function (): void {
    check(BilleteraModel::MAX_COMPROBANTE_BYTES === 2 * 1024 * 1024, 'El máximo debe ser 2 MB');
    check(BilleteraModel::validarComprobanteRuta(null) === null, 'Sin archivo debe ser null');
    check(BilleteraModel::validarComprobanteRuta('') === null, 'Ruta vacía debe ser null');

    $valida = 'comprobantes/' . str_repeat('a', 32) . '.webp';
    check(BilleteraModel::validarComprobanteRuta($valida) === $valida, 'Acepta la ruta generada');

    $invalidas = [
        '../config.php',
        'comprobantes/../config.php',
        '/etc/passwd',
        'comprobantes/' . str_repeat('a', 32) . '.php',
        'comprobantes/' . str_repeat('A', 32) . '.jpg',
        'comprobantes/' . str_repeat('a', 31) . '.jpg',
    ];
    foreach ($invalidas as $ruta) {
        esperarInvalidacion(
            fn () => BilleteraModel::validarComprobanteRuta($ruta),
            'La ruta ' . $ruta . ' debe rechazarse'
        );
    }
});

probar('Saldo suficiente y prevención de saldo negativo', function (): void {
    check(BilleteraModel::calcularSaldoTrasConsumo(2000) === 0, 'Saldo exacto debe quedar en 0');
    check(BilleteraModel::calcularSaldoTrasConsumo(5000) === 3000, 'Saldo debe disminuir 2000');
    check(BilleteraModel::calcularSaldoTrasConsumo(2000) >= 0, 'El saldo nunca puede ser negativo');
    esperarCodigo(fn () => BilleteraModel::calcularSaldoTrasConsumo(1999), 402, 'Saldo insuficiente');
    esperarCodigo(fn () => BilleteraModel::calcularSaldoTrasConsumo(0), 402, 'Saldo cero es insuficiente');
    esperarInvalidacion(
        fn () => BilleteraModel::calcularSaldoTrasConsumo(5000, 0),
        'El costo debe ser positivo'
    );
});
function tipoParam(ReflectionParameter $parametro): string
{
    $tipo = $parametro->getType();
    return $tipo instanceof ReflectionNamedType ? $tipo->getName() : '';
}

probar('Firmas públicas exigidas por la misión', function (): void {
    $metodos = [
        'validarComprobanteHash' => 1,
        'obtenerSaldo' => 2,
        'solicitarRecarga' => 7,
        'procesarRecarga' => 4,
        'listarRecargasPendientes' => 2,
        'listarHistorialUsuario' => 3,
        'descontarSaldoAlmuerzo' => 3,
    ];
    foreach ($metodos as $nombre => $cantidad) {
        $r = new ReflectionMethod(BilleteraModel::class, $nombre);
        check($r->isPublic() && $r->isStatic(), $nombre . ' debe ser público y estático');
        check($r->getNumberOfParameters() === $cantidad, $nombre . ' tiene parámetros incorrectos');
    }

    $r = new ReflectionMethod(BilleteraModel::class, 'obtenerSaldo');
    $p = $r->getParameters();
    check(tipoParam($p[0]) === 'PDO' && tipoParam($p[1]) === 'int', 'obtenerSaldo(PDO, int)');
    check((string) $r->getReturnType() === 'int', 'obtenerSaldo debe devolver int');

    $r = new ReflectionMethod(BilleteraModel::class, 'solicitarRecarga');
    $p = $r->getParameters();
    check(tipoParam($p[2]) === 'int' && tipoParam($p[3]) === 'string', 'solicitarRecarga tipos');
    check(tipoParam($p[4]) === 'string' && $p[4]->allowsNull(), 'referencia debe ser ?string');
    check(tipoParam($p[5]) === 'string' && $p[5]->allowsNull(), 'comprobante_ruta debe ser ?string');
    check($p[5]->isDefaultValueAvailable() && $p[5]->getDefaultValue() === null, 'comprobante_ruta debe ser opcional');
    check(tipoParam($p[6]) === 'string' && $p[6]->allowsNull(), 'comprobante_hash debe ser ?string');
    check($p[6]->isDefaultValueAvailable() && $p[6]->getDefaultValue() === null, 'comprobante_hash debe ser opcional');
    check((string) $r->getReturnType() === 'int', 'solicitarRecarga debe devolver int');

    $r = new ReflectionMethod(BilleteraModel::class, 'procesarRecarga');
    $p = $r->getParameters();
    check(tipoParam($p[1]) === 'int' && tipoParam($p[2]) === 'int', 'procesarRecarga ids int');
    check(tipoParam($p[3]) === 'string', 'procesarRecarga acción string');
    check((string) $r->getReturnType() === 'array', 'procesarRecarga debe devolver array');

    $r = new ReflectionMethod(BilleteraModel::class, 'listarRecargasPendientes');
    $p = $r->getParameters();
    check($p[1]->isDefaultValueAvailable() && $p[1]->getDefaultValue() === 50, 'límite por defecto 50');

    $r = new ReflectionMethod(BilleteraModel::class, 'listarHistorialUsuario');
    $p = $r->getParameters();
    check($p[2]->isDefaultValueAvailable() && $p[2]->getDefaultValue() === 10, 'historial por defecto 10');

    $r = new ReflectionMethod(BilleteraModel::class, 'descontarSaldoAlmuerzo');
    $p = $r->getParameters();
    check($p[2]->isDefaultValueAvailable() && $p[2]->getDefaultValue() === 2000, 'costo por defecto 2000');

    $r = new ReflectionMethod(ReservaModel::class, 'crearReservaTransaccional');
    $p = $r->getParameters();
    check($r->getNumberOfParameters() === 5, 'La reserva debe aceptar usarSaldo');
    check($p[4]->getName() === 'usarSaldo', 'Quinto parámetro debe ser usarSaldo');
    check(tipoParam($p[4]) === 'bool', 'usarSaldo debe ser bool');
    check($p[4]->isDefaultValueAvailable() && $p[4]->getDefaultValue() === false, 'usarSaldo debe ser opcional');
});
probar('Atomicidad, bloqueos y consultas preparadas', function (): void {
    $fuente = fuente('app/Models/BilleteraModel.php');
    foreach (['beginTransaction', 'FOR UPDATE', 'prepare(', 'commit(', 'rollBack', 'RECARGA_APROBADA', 'RECARGA_RECHAZADA'] as $patron) {
        check(str_contains($fuente, $patron), 'Falta el patrón ' . $patron);
    }
    check(!str_contains($fuente, 'mysqli'), 'La billetera no debe usar mysqli');
    check(!str_contains($fuente, '->query('), 'La billetera no debe usar query() sin preparar');

    $procesar = fuenteMetodo(BilleteraModel::class, 'procesarRecarga');
    check(substr_count($procesar, 'beginTransaction') === 1, 'procesarRecarga abre una transacción');
    check(substr_count($procesar, 'commit(') === 1, 'procesarRecarga confirma una vez');
    check(substr_count($procesar, 'rollBack') === 1, 'procesarRecarga revierte ante error');
    check(substr_count($procesar, 'FOR UPDATE') >= 2, 'procesarRecarga bloquea recarga y usuario');
    check(str_contains($procesar, 'aprobado_por = :admin_id'), 'Registra el administrador aprobador');
    check(str_contains($procesar, 'procesado_en = NOW()'), 'Registra la fecha de procesamiento');
    check(str_contains($procesar, "estado = :pendiente"), 'El UPDATE exige estado pendiente');
    check(str_contains($procesar, 'rowCount() !== 1'), 'Impide la doble aprobación');
    check(str_contains($procesar, 'self::validarMonto($monto_cop)'), 'Revalida el monto guardado antes de acreditar');

    $descontar = fuenteMetodo(BilleteraModel::class, 'descontarSaldoAlmuerzo');
    check(!str_contains($descontar, 'beginTransaction'), 'El descuento no abre transacción');
    check(!str_contains($descontar, '->commit('), 'El descuento no cierra transacción');
    check(str_contains($descontar, 'inTransaction'), 'El descuento exige transacción del llamador');
    check(str_contains($descontar, 'FOR UPDATE'), 'El descuento bloquea la fila del usuario');
    check(str_contains($descontar, 'saldo_cop >= :costo'), 'El descuento no permite saldo negativo');

    $solicitar = fuenteMetodo(BilleteraModel::class, 'solicitarRecarga');
    check(str_contains($solicitar, 'MAX_PENDIENTES'), 'Limita las solicitudes pendientes');
    check(str_contains($solicitar, 'FOR UPDATE'), 'Bloquea al usuario al solicitar');
    check(str_contains($solicitar, 'prepare('), 'Usa consultas preparadas');
    check(str_contains($solicitar, 'comprobante_ruta'), 'Persiste la ruta del comprobante');
    check(str_contains($solicitar, 'validarComprobanteRuta'), 'Valida la ruta antes de insertar');

    $historial = fuenteMetodo(BilleteraModel::class, 'listarRecargasPendientes');
    check(str_contains($historial, 'JOIN usuarios'), 'Incluye datos del aprendiz');
    check(str_contains($historial, "estado = 'pendiente'"), 'Solo lista pendientes');
});

probar('Integración atómica con el flujo de reservas', function (): void {
    $reserva = fuente('app/Models/ReservaModel.php');
    check(str_contains($reserva, 'descontarSaldoAlmuerzo'), 'ReservaModel descuenta saldo');
    check(str_contains($reserva, 'PAGO_CON_SALDO'), 'ReservaModel audita el pago con saldo');
    check(str_contains($reserva, '$usarSaldo'), 'ReservaModel recibe usarSaldo');
    check(str_contains($reserva, 'in_array($code, [400, 402, 409, 422], true)'), 'ReservaModel conserva el código 402');

    $reservar = fuente('app/Controllers/ReservarController.php');
    check(str_contains($reservar, 'usar_saldo'), 'reservar.php lee usar_saldo');
    check(str_contains($reservar, "!== 'aprendiz'"), 'reservar.php exige rol aprendiz');
    check(str_contains($reservar, 'ReservaModel::crearReservaTransaccional'), 'reservar.php delega la transacción y el cobro a ReservaModel::crearReservaTransaccional');
    check(str_contains($reservar, "'pagado'") || str_contains($reserva, "'pagado'"), 'La reserva con saldo nace pagada');
    check(str_contains($reservar, "'pendiente'") || str_contains($reserva, "'pendiente'"), 'El flujo tradicional conserva pendiente');
    check(str_contains($reservar, 'PAGO_CON_SALDO') || str_contains($reserva, 'PAGO_CON_SALDO'), 'reservar.php audita el pago');
    check(str_contains($reservar, 'rollBack') || str_contains($reserva, 'rollBack'), 'ReservaModel revierte si falla el cobro');
    check(str_contains($reservar, "index.php#billetera"), 'Redirige a la billetera tras pagar');

    $api = fuente('app/Controllers/Api/ReservarApiController.php');
    check(str_contains($api, 'usarSaldoRaw'), 'La API lee usar_saldo');
    check(str_contains($api, 'INSUFFICIENT_BALANCE'), 'La API devuelve 402 por saldo insuficiente');
    check(str_contains($api, 'pagoConSaldo'), 'La API informa el pago con saldo');
});

probar('Endpoints con CSRF y control de rol', function (): void {
    $solicitar = fuente('app/Controllers/SolicitarRecargaController.php');
    check(str_contains($solicitar, 'csrf_verificar()'), 'solicitar_recarga exige CSRF');
    check(str_contains($solicitar, "'aprendiz'"), 'solicitar_recarga exige aprendiz');
    check(str_contains($solicitar, 'BilleteraModel::solicitarRecarga'), 'Llama al modelo');
    check(str_contains($solicitar, 'monto_personalizado'), 'Acepta monto personalizado');
    check(str_contains($solicitar, 'index.php#billetera'), 'Vuelve a la billetera');
    check(str_contains($solicitar, 'UPLOAD_ERR_NO_FILE'), 'Sin archivo no falla');
    check(str_contains($solicitar, 'UPLOAD_ERR_OK'), 'Exige subida correcta');
    check(str_contains($solicitar, 'is_uploaded_file'), 'Verifica que sea una subida real');
    check(!str_contains($solicitar, "\$archivo['type']"), 'No confía en el MIME del cliente');
    check(str_contains($solicitar, 'MAX_COMPROBANTE_BYTES'), 'Aplica el límite de tamaño');
    check(str_contains($solicitar, 'finfo_file'), 'Detecta el MIME real con finfo_file');
    check(str_contains($solicitar, 'getimagesize'), 'Valida dimensiones reales');
    foreach (['image/jpeg', 'image/png', 'image/webp'] as $mime) {
        check(str_contains($solicitar, $mime), 'Permite el MIME ' . $mime);
    }
    check(str_contains($solicitar, 'bin2hex(random_bytes(16))'), 'Nombre aleatorio criptográfico');
    check(str_contains($solicitar, 'move_uploaded_file'), 'Mueve la subida validada');
    check(str_contains($solicitar, 'comprobantes/'), 'Guarda la ruta relativa segura');
    check(str_contains($solicitar, "BASE_PATH . '/storage/uploads/comprobantes'"), 'Guarda dentro de storage/uploads/comprobantes');
    check(str_contains($solicitar, 'unlink'), 'Borra el archivo si falla la inserción');

    $procesar = fuente('app/Controllers/ProcesarRecargaController.php');
    check(str_contains($procesar, 'csrf_verificar()'), 'procesar_recarga exige CSRF');
    check(str_contains($procesar, "'administrador'"), 'procesar_recarga exige administrador');
    check(str_contains($procesar, 'BilleteraModel::procesarRecarga'), 'Llama al modelo');
    check(str_contains($procesar, "['aprobar', 'rechazar']"), 'Solo permite aprobar o rechazar');
    check(!str_contains($procesar, "'cocina'"), 'Cocina no puede aprobar recargas');
});

probar('Visor privado: anti-IDOR y path traversal', function (): void {
    $ver = fuente('app/Controllers/VerComprobanteController.php');
    check(str_contains($ver, 'http_response_code(403)'), 'Deniega con HTTP 403');
    check(str_contains($ver, "rol !== 'administrador'"), 'Permite al administrador');
    check(str_contains($ver, "(int) \$recarga['usuario_id']"), 'Permite solo al propietario');
    check(str_contains($ver, "\$_SESSION['usuario_id']"), 'Usa el usuario de la sesión');
    check(str_contains($ver, 'prepare('), 'Consulta con prepared statement');
    check(str_contains($ver, 'filter_input(INPUT_GET'), 'Valida el id de la URL');
    check(!str_contains($ver, '$_GET'), 'No lee $_GET directamente');
    check(str_contains($ver, 'basename('), 'Elimina componentes de ruta');
    check(str_contains($ver, 'realpath('), 'Resuelve la ruta real');
    check(str_contains($ver, "BASE_PATH . '/storage/uploads/comprobantes'"), 'Limita la base a storage/uploads/comprobantes');
    check(str_contains($ver, 'dirname($archivo) !== $directorio_base'), 'Impide symlinks externos');
    check(str_contains($ver, 'readfile('), 'Sirve el archivo con readfile');
    check(str_contains($ver, 'X-Content-Type-Options: nosniff'), 'Evita MIME sniffing');
    check(str_contains($ver, 'Content-Disposition: inline'), 'Fuerza visualización inline');
    check(str_contains($ver, "header('Content-Type: ' . \$mime)"), 'Envía el MIME detectado');
    check(!str_contains($ver, 'move_uploaded_file'), 'El visor no sube archivos');
});

probar('Interfaz de aprendiz y de administrador', function (): void {
    $index = fuenteVista('app/Controllers/DashboardController.php', 'views/aprendiz/dashboard.php');
    check(str_contains($index, 'id="billetera"'), 'Tarjeta de billetera visible');
    check(str_contains($index, "e(asset('css/estilos.css'))"), 'CSS versionado con el helper asset()');
    check(!str_contains($index, 'filemtime('), 'Sin filemtime manual en la vista');
    check(!str_contains($index, 'href="assets/css/estilos.css'), 'Sin enlace de CSS estático');
    check(str_contains($index, 'Reservar y pagar con saldo ($2.000)'), 'Botón de pago con saldo en Sentence Case');
    check(str_contains($index, 'Pagar en efectivo / Nequi'), 'Botón alternativo en Sentence Case');
    check(str_contains($index, 'Selecciona una opción de pago arriba para generar tu código QR.'), 'Texto de estado vacío actualizado');
    check(str_contains($index, "cupo['cupo_maximo']"), 'Lee cupo_maximo de cupos_dia');
    check(str_contains($index, "cupo['cupos_totales']"), 'Mantiene compatibilidad con cupos_totales');
    check(str_contains($index, 'cupo_maximo_diario'), 'Usa la configuración como fallback');
    check(str_contains($index, '$cupo_maximo_bd === 100'), 'Detecta la cuota diaria de 100');
    check(str_contains($index, 'MANANA'), 'Contempla la jornada de la mañana');
    check(str_contains($index, 'TARDE'), 'Contempla la jornada de la tarde');
    check(str_contains($index, '$cupos_totales = 50;'), 'Divide 100 entre las dos jornadas');
    check(str_contains($index, '<span class="quota-total">/ <?= (int) $cupos_totales ?></span>'), 'Denominador de cupos dinámico');
    check(!str_contains($index, '<span class="quota-total">/ 100</span>'), 'Sin denominador fijo en el HTML');
    check(str_contains($index, 'name="usar_saldo"'), 'Envía usar_saldo=1');
    check(str_contains($index, 'solicitar_recarga.php'), 'Formulario de recarga conectado');
    check(str_contains($index, 'wallet-history'), 'Muestra historial reciente');
    check(str_contains($index, 'number_format($saldo_cop'), 'Formatea el saldo');
    check(str_contains($index, 'csrf_field()'), 'Formularios con CSRF');
    check(str_contains($index, 'enctype="multipart/form-data"'), 'Formulario multipart');
    check(str_contains($index, 'autocomplete="off"'), 'Monto sin autocompletado');
    check(str_contains($index, 'data-lpignore="true"'), 'Monto sin iconos del gestor de contraseñas');
    check(str_contains($index, 'wallet-file-input'), 'Clase del input de archivo');
    check(str_contains($index, 'name="comprobante"'), 'Campo de archivo');
    check(str_contains($index, 'accept="image/jpeg,image/png,image/webp"'), 'Acepta solo imágenes');
    check(str_contains($index, 'wallet-comprobante-nombre'), 'Vista previa del nombre');
    check(str_contains($index, 'id="wallet-comprobante-nombre" class="wallet-upload__filename" aria-live="polite"></span>'), 'Estado de archivo vacío inicialmente');
    check(!str_contains($index, 'Ningún archivo seleccionado'), 'Sin texto inicial duplicado del archivo');
    check(str_contains($index, 'ver_comprobante.php?id='), 'Enlace al comprobante');
    check(str_contains($index, 'rel="noopener noreferrer"'), 'Enlace sin opener');

    $admin = fuenteVista('app/Controllers/AdminPanelController.php', 'views/admin/panel.php');
    check(str_contains($admin, 'id="recargas-saldo"'), 'Sección de recargas');
    check(str_contains($admin, 'procesar_recarga.php'), 'Acciones conectadas al endpoint');
    check(str_contains($admin, 'value="aprobar"'), 'Botón Aprobar');
    check(str_contains($admin, 'value="rechazar"'), 'Botón Rechazar');
    check(str_contains($admin, 'csrf_field()'), 'Acciones con CSRF');
    check(str_contains($admin, 'ver_comprobante.php?id='), 'Enlace al pantallazo');
    check(str_contains($admin, 'rel="noopener noreferrer"'), 'Abre el pantallazo sin opener');
});

probar('Migración, esquema base y estilos', function (): void {
    $migracion = fuente('migrations/007_billetera_interna.sql');
    check(stripos($migracion, 'CREATE TABLE IF NOT EXISTS `recargas_saldo`') !== false, 'Crea recargas_saldo');
    check(str_contains($migracion, 'saldo_cop'), 'Agrega saldo_cop');
    check(str_contains($migracion, 'INT UNSIGNED NOT NULL DEFAULT 0'), 'Saldo entero no negativo');
    check(str_contains($migracion, "ENUM('pendiente', 'aprobada', 'rechazada')"), 'Estados de recarga');
    check(str_contains($migracion, 'FOREIGN KEY'), 'Integridad referencial');
    check(str_contains($migracion, 'idx_recargas_estado_fecha'), 'Índice de estados');

    $migracion008 = fuente('migrations/008_comprobantes_recarga.sql');
    check(str_contains($migracion008, 'comprobante_ruta'), 'Agrega comprobante_ruta');
    check(str_contains($migracion008, 'VARCHAR(255) NULL DEFAULT NULL'), 'Columna nullable de 255');
    check(stripos($migracion008, 'AFTER `referencia`') !== false, 'Ubica la columna tras referencia');
    check(preg_match('/^\s*USE\s+/mi', $migracion008) === 0, 'La migración no incluye USE');

    $migracion009 = fuente('migrations/009_hash_comprobantes.sql');
    check(str_contains($migracion009, 'comprobante_hash'), 'Migración 009 agrega comprobante_hash');
    check(str_contains($migracion009, 'uq_recargas_comprobante_hash'), 'Migración 009 crea índice único');
    check(stripos($migracion009, 'INFORMATION_SCHEMA.COLUMNS') !== false, 'Migración 009 idempotente');
    check(preg_match('/^\s*USE\s+/mi', $migracion009) === 0, 'Migración 009 no incluye USE');

    $base = fuente('database.sql');
    check(str_contains($base, 'comprobante_hash'), 'database.sql incluye comprobante_hash');
    check(str_contains($base, 'uq_recargas_comprobante_hash'), 'database.sql incluye índice único de hash');

    $htaccess = fuente('storage/uploads/.htaccess');
    check(str_contains($htaccess, 'Require all denied'), 'uploads/.htaccess niega acceso directo');
    check(str_contains($htaccess, 'php_flag engine off'), 'Desactiva el motor PHP');
    check(str_contains($htaccess, '<IfModule mod_php.c>'), 'Regla dentro de mod_php.c');
    check(str_contains($htaccess, 'Options -Indexes -ExecCGI'), 'Sin índices ni CGI');
    check(!str_contains($htaccess, 'Require all granted'), 'No abre el directorio');
    check(!str_contains($htaccess, 'php_flag engine on'), 'No habilita PHP');

    $gitignore = fuente('.gitignore');
    check(str_contains($gitignore, 'uploads/comprobantes/*'), 'Ignora comprobantes reales');
    check(str_contains($gitignore, '!storage/uploads/comprobantes/.gitkeep'), 'Conserva .gitkeep');
    check(is_file(ROOT . '/storage/uploads/comprobantes/.gitkeep'), 'Existe storage/uploads/comprobantes/.gitkeep');

    $base = fuente('database.sql');
    check(str_contains($base, 'saldo_cop'), 'Instalación nueva incluye saldo_cop');
    check(str_contains($base, 'recargas_saldo'), 'Instalación nueva incluye recargas_saldo');
    check(str_contains($base, 'comprobante_ruta'), 'Instalación nueva incluye comprobante_ruta');

    $css = fuente('public/assets/css/estilos.css');
    foreach (['.wallet-card', '.wallet-form', '.wallet-history', '.recarga-acciones', '.wallet-upload__input', '.wallet-history__proof', '.comprobante-link'] as $clase) {
        check(str_contains($css, $clase), 'Falta el estilo ' . $clase);
    }
    check(preg_match('/\.wallet-card\s*\{[^}]*background-color:\s*#0B3B1E;/i', $css) === 1, 'Billetera en verde institucional sólido');
    check(preg_match('/\.wallet-card\s*\{[^}]*box-shadow:\s*none;/i', $css) === 1, 'Tarjeta plana sin sombra');
    check(!str_contains($css, 'linear-gradient'), 'Sin degradados en la tarjeta');
    check(str_contains($css, 'input[type="file"].wallet-upload__input::file-selector-button'), 'Estiliza el botón del archivo');
    check(str_contains($css, 'font-size: 0;'), 'Oculta el texto nativo del archivo');
    check(str_contains($css, 'padding: 8px 16px;'), 'Padding del botón del archivo');
    check(str_contains($css, 'border-radius: 8px;'), 'Radio del botón del archivo');
    check(preg_match('/#wallet-monto\s*\{[^}]*background-image:\s*none;/i', $css) === 1, 'Campo de monto personalizado limpio');
    check(str_contains($css, 'background: #0B3B1E !important;'), 'Fuerza el fondo sólido con prioridad');
    check(str_contains($css, 'box-shadow: none !important;'), 'Fuerza la tarjeta plana');
    check(str_contains($css, 'padding: 24px !important;'), 'Devuelve aire a la tarjeta');
    check(str_contains($css, 'color: transparent !important;'), 'Oculta el texto nativo del archivo');
    check(str_contains($css, 'font-size: 0.875rem !important;'), 'Restaura el texto del botón de archivo');
    check(str_contains($css, 'padding: 10px 16px !important;'), 'Padding final del botón de archivo');
    check(str_contains($css, 'background-color: #F0FDF4 !important;'), 'Hover del botón de archivo');
    check(str_contains($css, 'appearance: textfield !important;'), 'Elimina flechas nativas del monto');
    check(str_contains($css, '#wallet-monto::-webkit-inner-spin-button'), 'Oculta spinners de WebKit');

    $configExample = fuente('config/config.example.php');
    check(str_contains($configExample, "'cupo_maximo_diario'") && (str_contains($configExample, 'CUPO_DIARIO_DEFAULT') || str_contains($configExample, '=> 100')), 'Configuración de ejemplo usa CUPO_DIARIO_DEFAULT / 100 cupos');
});

probar('Validación de hash de comprobante', function (): void {
    check(BilleteraModel::validarComprobanteHash(null) === null, 'Hash null permitido');
    check(BilleteraModel::validarComprobanteHash('') === null, 'Hash vacío permitido');
    $hash = str_repeat('a', 64);
    check(BilleteraModel::validarComprobanteHash($hash) === $hash, 'Hash SHA-256 válido');
    check(BilleteraModel::validarComprobanteHash(strtoupper($hash)) === $hash, 'Hash se normaliza a minúsculas');
    esperarCodigo(fn () => BilleteraModel::validarComprobanteHash('xyz'), 400, 'Hash inválido rechazado');
    esperarCodigo(fn () => BilleteraModel::validarComprobanteHash(str_repeat('a', 63)), 400, 'Hash corto rechazado');
});

probar('Deduplicación de comprobante por hash en BD de prueba', function (): void {
    $config = require __DIR__ . '/../config/database.php';
    $cfg = $config['db'] ?? [];
    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        $cfg['host'] ?? '127.0.0.1', $cfg['port'] ?? '3306', $cfg['database'] ?? 'sena_almuerzos_test');
    try {
        $pdo = new PDO($dsn, $cfg['username'] ?? 'root', $cfg['password'] ?? '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    } catch (Throwable $e) {
        echo "  [OMITIDO] BD de prueba no disponible: " . $e->getMessage() . "\n";
        return;
    }

    $dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    if (stripos($dbName, 'test') === false) {
        throw new RuntimeException('ABORTADO: la BD no parece de prueba: ' . $dbName);
    }

    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach (['recargas_saldo', 'usuarios'] as $tabla) {
        $pdo->exec("DROP TABLE IF EXISTS `$tabla`");
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');

    $pdo->exec("CREATE TABLE usuarios (
        id INT AUTO_INCREMENT PRIMARY KEY,
        nombre VARCHAR(100) NOT NULL,
        email VARCHAR(150) NOT NULL,
        password VARCHAR(255) NOT NULL,
        rol ENUM('aprendiz','administrador') NOT NULL DEFAULT 'aprendiz',
        saldo_cop INT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE recargas_saldo (
        id INT AUTO_INCREMENT PRIMARY KEY,
        usuario_id INT NOT NULL,
        monto_cop INT NOT NULL,
        metodo ENUM('nequi','efectivo') NOT NULL,
        referencia VARCHAR(100) NULL,
        comprobante_ruta VARCHAR(255) NULL,
        comprobante_hash CHAR(64) NULL DEFAULT NULL,
        estado ENUM('pendiente','aprobada','rechazada') NOT NULL DEFAULT 'pendiente',
        aprobado_por INT NULL,
        creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        procesado_en DATETIME NULL,
        UNIQUE KEY uq_recargas_comprobante_hash (comprobante_hash)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->prepare("INSERT INTO usuarios (nombre,email,password,rol,saldo_cop) VALUES ('Aprendiz','a@test.local','x','aprendiz',0),('Admin','admin@test.local','x','administrador',0)")->execute();
    $usuarioId = 1;
    $adminId = 2;

    $hashNuevo = hash('sha256', 'comprobante-nuevo');
    $id1 = BilleteraModel::solicitarRecarga($pdo, $usuarioId, 5000, 'nequi', 'REF1', 'comprobantes/' . str_repeat('a', 32) . '.webp', $hashNuevo);
    check($id1 > 0, 'Primera solicitud con hash nuevo aceptada');

    $stmt = $pdo->prepare('SELECT comprobante_hash FROM recargas_saldo WHERE id = :id');
    $stmt->execute([':id' => $id1]);
    check($stmt->fetchColumn() === $hashNuevo, 'Modelo guarda comprobante_hash');

    // Duplicado con solicitud pendiente debe rechazarse
    esperarCodigo(
        fn () => BilleteraModel::solicitarRecarga($pdo, $usuarioId, 5000, 'nequi', 'REF2', 'comprobantes/' . str_repeat('b', 32) . '.webp', $hashNuevo),
        409,
        'Hash duplicado pendiente rechazado'
    );

    // Aprobar la primera y verificar que un hash aprobado también se rechaza
    $pdo->prepare("UPDATE recargas_saldo SET estado='aprobada', aprobado_por=:admin, procesado_en=NOW() WHERE id=:id")
        ->execute([':admin' => $adminId, ':id' => $id1]);
    esperarCodigo(
        fn () => BilleteraModel::solicitarRecarga($pdo, $usuarioId, 5000, 'nequi', 'REF3', 'comprobantes/' . str_repeat('c', 32) . '.webp', $hashNuevo),
        409,
        'Hash duplicado aprobado rechazado'
    );

    // Hash diferente debe aceptarse
    $hashOtro = hash('sha256', 'comprobante-otro');
    $id2 = BilleteraModel::solicitarRecarga($pdo, $usuarioId, 5000, 'nequi', 'REF4', 'comprobantes/' . str_repeat('d', 32) . '.webp', $hashOtro);
    check($id2 > 0, 'Solicitud con hash diferente aceptada');
});

probar('Regresión: tabla admin de recargas muestra estado, aprobador y acciones condicionales', function (): void {
    $admin = fuenteVista('app/Controllers/AdminPanelController.php', 'views/admin/panel.php');
    check(str_contains($admin, '<th>Estado</th>'), 'admin_panel.php tiene columna Estado en recargas');
    check(str_contains($admin, '<th>Aprobado por</th>'), 'admin_panel.php tiene columna Aprobado por en recargas');
    check(str_contains($admin, "status-badge--warning"), 'admin_panel.php mapea estado pendiente a badge warning');
    check(str_contains($admin, "status-badge--success"), 'admin_panel.php mapea estado aprobada a badge success');
    check(str_contains($admin, "status-badge--danger"), 'admin_panel.php mapea estado rechazada a badge danger');
    check(str_contains($admin, 'aprobador_nombre'), 'admin_panel.php renderiza aprobador_nombre');
    check(str_contains($admin, 'procesado_en'), 'admin_panel.php renderiza procesado_en');
    check(str_contains($admin, 'action="procesar_recarga.php"'), 'admin_panel.php envía acciones de recarga a procesar_recarga.php');
    check(str_contains($admin, 'value="aprobar"'), 'admin_panel.php conserva acción aprobar');
    check(str_contains($admin, 'value="rechazar"'), 'admin_panel.php conserva acción rechazar');
    check(str_contains($admin, "r.aprobador_nombre"), 'JS de recargas usa aprobador_nombre');
    check(str_contains($admin, "r.procesado_en"), 'JS de recargas usa procesado_en');
    check(str_contains($admin, '<th>Estado</th><th>Aprobado por</th><th>Acciones</th>'), 'JS de recargas renderiza cabeceras nuevas');
    check(str_contains($admin, 'No hay recargas pendientes'), 'admin_panel.php conserva empty state de recargas');
});

probar('Sintaxis PHP de los archivos modificados', function (): void {
    check(function_exists('exec'), 'La prueba requiere exec() para php -l');
    $archivos = [
        'public/index.php',
        'app/Router.php',
        'app/Support/helpers.php',
        'app/Support/ExceptionHandler.php',
        'app/Middleware/AuthMiddleware.php',
        'app/Middleware/RoleMiddleware.php',
        'app/Middleware/CsrfMiddleware.php',
        'app/Models/BilleteraModel.php',
        'app/Models/ReservaModel.php',
        'app/Controllers/DashboardController.php',
        'app/Controllers/AdminPanelController.php',
        'app/Controllers/LoginController.php',
        'app/Controllers/RegistroController.php',
        'app/Controllers/RestablecerController.php',
        'app/Controllers/MenuController.php',
        'app/Controllers/PagoNequiController.php',
        'app/Controllers/PagoEfectivoController.php',
        'app/Controllers/FichaLiberadaController.php',
        'app/Controllers/ReservarController.php',
        'app/Controllers/PagarReservaSaldoController.php',
        'app/Controllers/SolicitarRecargaController.php',
        'app/Controllers/ProcesarRecargaController.php',
        'app/Controllers/ProcesarPagoController.php',
        'app/Controllers/VerComprobanteController.php',
        'app/Controllers/LogoutController.php',
        'app/Controllers/Api/CsrfController.php',
        'app/Controllers/Api/SesionController.php',
        'app/Controllers/Api/ReservarApiController.php',
        'app/Controllers/Api/CanjearController.php',
        'app/Controllers/Api/EstadoTiempoRealController.php',
        'app/Controllers/Api/AuditoriaListarController.php',
        'app/Controllers/Api/ExportarReporteController.php',
        'views/auth/login.php',
        'views/auth/registro.php',
        'views/auth/restablecer.php',
        'views/aprendiz/dashboard.php',
        'views/aprendiz/menu.php',
        'views/aprendiz/pago_nequi.php',
        'views/aprendiz/pago_efectivo.php',
        'views/aprendiz/ficha_liberada.php',
        'views/admin/panel.php',
        'views/partials/flash.php',
        'views/partials/sidebar.php',
        'tests/test_billetera.php',
    ];
    foreach ($archivos as $archivo) {
        $ruta = ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $archivo);
        $salida = [];
        $codigo = 0;
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($ruta) . ' 2>&1', $salida, $codigo);
        check($codigo === 0, $archivo . ' no pasa php -l: ' . implode(' ', $salida));
    }
});

echo "\n" . $pruebas . ' pruebas ejecutadas, ' . $fallos . " fallos.\n";
exit($fallos === 0 ? 0 : 1);
