<?php
/**
 * scripts/build_css.php
 * ---------------------------------------------------------------------------
 * Concatena public/assets/css/modules/*.css en public/assets/css/estilos.css, en orden
 * alfabetico (01 -> 05). Escribe UTF-8 sin BOM y de forma atomica con LOCK_EX.
 *
 * Uso: php scripts/build_css.php
 */
declare(strict_types=1);

const CSS_MARKER = '/* GENERADO DESDE public/assets/css/modules/*.css - ejecutar: php scripts/build_css.php */';

$dir_modulos = __DIR__ . '/../public/assets/css/modules';
$archivo_salida = __DIR__ . '/../public/assets/css/estilos.css';

$archivos = glob($dir_modulos . '/*.css');
if ($archivos === false || $archivos === []) {
    fwrite(STDERR, "No se encontraron modulos CSS en {$dir_modulos}\n");
    exit(1);
}

sort($archivos, SORT_STRING);

$salida = CSS_MARKER . "\n\n";
$total = 0;

foreach ($archivos as $archivo) {
    $contenido = file_get_contents($archivo);
    if ($contenido === false) {
        fwrite(STDERR, "No se pudo leer {$archivo}\n");
        exit(1);
    }

    // Sin BOM: un BOM al inicio del primer modulo romperia la primera regla.
    if (str_starts_with($contenido, "\xEF\xBB\xBF")) {
        $contenido = substr($contenido, 3);
    }

    $salida .= rtrim($contenido, "\r\n") . "\n\n";
    $total++;
}

$salida = rtrim($salida, "\n") . "\n";

if (file_put_contents($archivo_salida, $salida, LOCK_EX) === false) {
    fwrite(STDERR, "No se pudo escribir {$archivo_salida}\n");
    exit(1);
}

echo "CSS generado: {$total} modulos -> {$archivo_salida}\n";
