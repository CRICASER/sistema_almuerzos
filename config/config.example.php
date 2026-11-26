<?php
// ============================================================================
// PLANTILLA DE CONFIGURACIÓN DEL SISTEMA
// Proyecto: Sistema de Almuerzos Subsidiados SENA
// Copia este archivo a 'config/config.local.php' y ajusta tus credenciales locales.
// ============================================================================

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
        'cupo_maximo_diario'     => 100,
        'pago_nequi_simulado'    => true,
        'entorno'                => 'local', // 'local' o 'produccion'
    ]
];
