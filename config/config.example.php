<?php
// ============================================================================
// PLANTILLA DE CONFIGURACIÓN DEL SISTEMA
// Proyecto: Sistema de Almuerzos Subsidiados SENA
// Copia este archivo a 'config/config.local.php' y ajusta tus credenciales locales.
// ============================================================================

// Fuente única de verdad para el cupo diario por defecto.
// Puede sobreescribirse con la variable de entorno CUPO_DIARIO_DEFAULT.
if (!defined('CUPO_DIARIO_DEFAULT')) {
    $envCupo = $_ENV['CUPO_DIARIO_DEFAULT'] ?? getenv('CUPO_DIARIO_DEFAULT');
    define('CUPO_DIARIO_DEFAULT', max(1, (int) ($envCupo !== false && $envCupo !== null && $envCupo !== '' ? $envCupo : 100)));
}

return [
    'db' => [
        'host'     => '127.0.0.1',
        'port'     => 3306,
        'dbname'   => 'sena_almuerzos',
        'username' => 'root',
        'password' => '',
        'charset'  => 'utf8mb4',
    ],
    'app' => [
        'timezone'               => 'America/Bogota',
        'tiempo_expiracion_min'  => 30,
        'cupo_maximo_diario'     => CUPO_DIARIO_DEFAULT,
        'pago_nequi_simulado'    => true,
        'entorno'                => 'local', // 'local' o 'produccion'
        // Código institucional requerido para el autorregistro de aprendices.
        // Déjalo vacío para cerrar por completo el registro público.
        'codigo_registro'        => 'CAMBIA_ESTE_CODIGO_SENA',
    ],
    // Clave secreta para firmar los tokens QR (HMAC-SHA256).
    // Genera la tuya con:  php -r "echo bin2hex(random_bytes(32));"
    // Debe tener 64+ caracteres hexadecimales y NUNCA subirse al repositorio.
    'qr_secret' => 'REEMPLAZA_ESTO_POR_64_CARACTERES_HEX_GENERADOS_ALEATORIAMENTE_0000',
];
