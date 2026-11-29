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
require_once ROOT . '/models/BilleteraModel.php';
require_once ROOT . '/models/ReservaModel.php';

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
        'obtenerSaldo' => 2,
        'solicitarRecarga' => 5,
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
    $fuente = fuente('models/BilleteraModel.php');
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

    $historial = fuenteMetodo(BilleteraModel::class, 'listarRecargasPendientes');
    check(str_contains($historial, 'JOIN usuarios'), 'Incluye datos del aprendiz');
    check(str_contains($historial, "estado = 'pendiente'"), 'Solo lista pendientes');
});

probar('Integración atómica con el flujo de reservas', function (): void {
    $reserva = fuente('models/ReservaModel.php');
    check(str_contains($reserva, 'descontarSaldoAlmuerzo'), 'ReservaModel descuenta saldo');
    check(str_contains($reserva, 'PAGO_CON_SALDO'), 'ReservaModel audita el pago con saldo');
    check(str_contains($reserva, '$usarSaldo'), 'ReservaModel recibe usarSaldo');
    check(str_contains($reserva, 'in_array($code, [402, 409, 422], true)'), 'ReservaModel conserva el código 402');

    $reservar = fuente('reservar.php');
    check(str_contains($reservar, 'usar_saldo'), 'reservar.php lee usar_saldo');
    check(str_contains($reservar, "!== 'aprendiz'"), 'reservar.php exige rol aprendiz');
    check(str_contains($reservar, 'descontarSaldoAlmuerzo'), 'reservar.php descuenta en su transacción');
    check(str_contains($reservar, "'pagado'"), 'La reserva con saldo nace pagada');
    check(str_contains($reservar, "'pendiente'"), 'El flujo tradicional conserva pendiente');
    check(str_contains($reservar, 'PAGO_CON_SALDO'), 'reservar.php audita el pago');
    check(str_contains($reservar, 'rollBack'), 'reservar.php revierte si falla el cobro');
    check(str_contains($reservar, "index.php#billetera"), 'Redirige a la billetera tras pagar');

    $api = fuente('api/v1/reservar.php');
    check(str_contains($api, 'usarSaldoRaw'), 'La API lee usar_saldo');
    check(str_contains($api, 'INSUFFICIENT_BALANCE'), 'La API devuelve 402 por saldo insuficiente');
    check(str_contains($api, 'pagoConSaldo'), 'La API informa el pago con saldo');
});

probar('Endpoints con CSRF y control de rol', function (): void {
    $solicitar = fuente('solicitar_recarga.php');
    check(str_contains($solicitar, 'csrf_verificar()'), 'solicitar_recarga exige CSRF');
    check(str_contains($solicitar, "'aprendiz'"), 'solicitar_recarga exige aprendiz');
    check(str_contains($solicitar, 'BilleteraModel::solicitarRecarga'), 'Llama al modelo');
    check(str_contains($solicitar, 'monto_personalizado'), 'Acepta monto personalizado');
    check(str_contains($solicitar, 'index.php#billetera'), 'Vuelve a la billetera');

    $procesar = fuente('procesar_recarga.php');
    check(str_contains($procesar, 'csrf_verificar()'), 'procesar_recarga exige CSRF');
    check(str_contains($procesar, "'administrador'"), 'procesar_recarga exige administrador');
    check(str_contains($procesar, 'BilleteraModel::procesarRecarga'), 'Llama al modelo');
    check(str_contains($procesar, "['aprobar', 'rechazar']"), 'Solo permite aprobar o rechazar');
    check(!str_contains($procesar, "'cocina'"), 'Cocina no puede aprobar recargas');
});

probar('Interfaz de aprendiz y de administrador', function (): void {
    $index = fuente('index.php');
    check(str_contains($index, 'id="billetera"'), 'Tarjeta de billetera visible');
    check(str_contains($index, 'Reservar y Pagar con Saldo'), 'Botón de pago con saldo');
    check(str_contains($index, 'name="usar_saldo"'), 'Envía usar_saldo=1');
    check(str_contains($index, 'solicitar_recarga.php'), 'Formulario de recarga conectado');
    check(str_contains($index, 'wallet-history'), 'Muestra historial reciente');
    check(str_contains($index, 'number_format($saldo_cop'), 'Formatea el saldo');
    check(str_contains($index, 'csrf_field()'), 'Formularios con CSRF');

    $admin = fuente('admin_panel.php');
    check(str_contains($admin, 'id="recargas-saldo"'), 'Sección de recargas');
    check(str_contains($admin, 'procesar_recarga.php'), 'Acciones conectadas al endpoint');
    check(str_contains($admin, 'value="aprobar"'), 'Botón Aprobar');
    check(str_contains($admin, 'value="rechazar"'), 'Botón Rechazar');
    check(str_contains($admin, 'csrf_field()'), 'Acciones con CSRF');
});

probar('Migración, esquema base y estilos', function (): void {
    $migracion = fuente('migrations/007_billetera_interna.sql');
    check(stripos($migracion, 'CREATE TABLE IF NOT EXISTS `recargas_saldo`') !== false, 'Crea recargas_saldo');
    check(str_contains($migracion, 'saldo_cop'), 'Agrega saldo_cop');
    check(str_contains($migracion, 'INT UNSIGNED NOT NULL DEFAULT 0'), 'Saldo entero no negativo');
    check(str_contains($migracion, "ENUM('pendiente', 'aprobada', 'rechazada')"), 'Estados de recarga');
    check(str_contains($migracion, 'FOREIGN KEY'), 'Integridad referencial');
    check(str_contains($migracion, 'idx_recargas_estado_fecha'), 'Índice de estados');

    $base = fuente('database.sql');
    check(str_contains($base, 'saldo_cop'), 'Instalación nueva incluye saldo_cop');
    check(str_contains($base, 'recargas_saldo'), 'Instalación nueva incluye recargas_saldo');

    $css = fuente('assets/css/estilos.css');
    foreach (['.wallet-card', '.wallet-form', '.wallet-history', '.recarga-acciones'] as $clase) {
        check(str_contains($css, $clase), 'Falta el estilo ' . $clase);
    }
});

echo "\n" . $pruebas . ' pruebas ejecutadas, ' . $fallos . " fallos.\n";
exit($fallos === 0 ? 0 : 1);
