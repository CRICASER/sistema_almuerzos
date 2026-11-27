<?php
// ============================================================================
// GENERADOR DE CÓDIGOS QR EN PHP PURO (SIN GD, SIN COMPOSER, SIN APIs)
// Proyecto: Sistema de Almuerzos Subsidiados SENA
// ============================================================================
//
// Implementación autónoma del estándar ISO/IEC 18004:
//   - Modo BYTE (8 bits) para datos UTF-8
//   - Corrección de errores Reed-Solomon, nivel M (~15%)
//   - Selección automática de versión (1..20) según el tamaño del payload
//   - Selección de la máscara óptima por puntuación de penalización
//   - Salida PNG real construida byte a byte con zlib (gzcompress) + CRC32
//
// No requiere la extensión GD: el PNG se arma manualmente con funciones
// nativas de PHP (pack / gzcompress / crc32). Funciona en PHP 8 con zlib.
//
// Uso:
//   $b64 = qr_generar_png_base64($texto, 6, 4);   // escala 6, borde 4
//   $uri = qr_data_uri($texto);                  // "data:image/png;base64,..."
// ============================================================================

/**
 * Buffer de bits auxiliar para construir el flujo de datos del QR.
 */
final class QrBitBuffer
{
    /** @var int[] Bits (0/1) en orden de escritura. */
    private array $bits = [];

    public function appendBits(int $valor, int $longitud): void
    {
        for ($i = $longitud - 1; $i >= 0; $i--) {
            $this->bits[] = ($valor >> $i) & 1;
        }
    }

    public function longitud(): int
    {
        return count($this->bits);
    }

    /**
     * Empaqueta los bits en bytes (rellenando con ceros el último byte).
     *
     * @return int[]
     */
    public function aBytes(): array
    {
        $bytes = [];
        $total = count($this->bits);
        for ($i = 0; $i < $total; $i += 8) {
            $byte = 0;
            for ($j = 0; $j < 8; $j++) {
                $byte = ($byte << 1) | ($this->bits[$i + $j] ?? 0);
            }
            $bytes[] = $byte;
        }
        return $bytes;
    }
}

/**
 * Codificador QR completo (modo byte, nivel de corrección M).
 */
final class QrEncoder
{
    /** Total de codewords (datos + corrección) por versión. */
    private const TOTAL_CODEWORDS = [
        0, 26, 44, 70, 100, 134, 172, 196, 242, 292, 346,
        404, 466, 532, 581, 655, 733, 815, 901, 991, 1085,
    ];

    /** Codewords de corrección por bloque, nivel M. */
    private const ECC_POR_BLOQUE = [
        0, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26,
        30, 22, 22, 24, 24, 28, 28, 26, 26, 26,
    ];

    /** Número de bloques Reed-Solomon, nivel M. */
    private const NUM_BLOQUES = [
        0, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5,
        5, 8, 9, 9, 10, 10, 11, 13, 14, 16,
    ];

    /** Coordenadas de los patrones de alineación por versión. */
    private const POS_ALINEACION = [
        1  => [],
        2  => [6, 18],
        3  => [6, 22],
        4  => [6, 26],
        5  => [6, 30],
        6  => [6, 34],
        7  => [6, 22, 38],
        8  => [6, 24, 42],
        9  => [6, 26, 46],
        10 => [6, 28, 50],
        11 => [6, 30, 54],
        12 => [6, 32, 58],
        13 => [6, 34, 62],
        14 => [6, 26, 46, 66],
        15 => [6, 26, 48, 70],
        16 => [6, 26, 50, 74],
        17 => [6, 30, 54, 78],
        18 => [6, 30, 56, 82],
        19 => [6, 30, 58, 86],
        20 => [6, 34, 62, 90],
    ];

    // Pesos de las cuatro reglas de penalización de máscara.
    private const PENALIZACION_N1 = 3;
    private const PENALIZACION_N2 = 3;
    private const PENALIZACION_N3 = 40;
    private const PENALIZACION_N4 = 10;

    private string $texto;
    private int $version;
    private int $tamano;
    /** @var array<int, array<int, bool>> */
    private array $modulos;
    /** @var array<int, array<int, bool>> */
    private array $esFuncion;

    /**
     * @param string   $texto          Contenido a codificar.
     * @param int|null $forzarVersion  Fuerza una versión concreta (solo pruebas).
     * @param int|null $forzarMascara  Fuerza una máscara 0..7 (solo pruebas).
     */
    public function __construct(string $texto, ?int $forzarVersion = null, ?int $forzarMascara = null)
    {
        $this->texto   = $texto;
        $this->version = $forzarVersion ?? $this->elegirVersion(strlen($texto));
        $this->tamano  = $this->version * 4 + 17;

        $this->modulos   = [];
        $this->esFuncion = [];
        for ($y = 0; $y < $this->tamano; $y++) {
            $this->modulos[]   = array_fill(0, $this->tamano, false);
            $this->esFuncion[] = array_fill(0, $this->tamano, false);
        }

        $this->dibujarPatronesFuncionales();
        $this->dibujarCodewords($this->agregarEccEIntercalar($this->codificarDatos()));

        // Elegir la máscara con menor penalización (mejor legibilidad).
        if ($forzarMascara !== null) {
            $this->aplicarMascara($forzarMascara);
            $this->dibujarBitsFormato($forzarMascara);
            return;
        }

        $mejorMascara = 0;
        $menorPenalizacion = PHP_INT_MAX;
        for ($mascara = 0; $mascara < 8; $mascara++) {
            $this->aplicarMascara($mascara);
            $this->dibujarBitsFormato($mascara);
            $penalizacion = $this->puntuacionPenalizacion();
            if ($penalizacion < $menorPenalizacion) {
                $menorPenalizacion = $penalizacion;
                $mejorMascara      = $mascara;
            }
            $this->aplicarMascara($mascara); // Deshacer (XOR es involutivo)
        }
        $this->aplicarMascara($mejorMascara);
        $this->dibujarBitsFormato($mejorMascara);
    }

    public function tamano(): int
    {
        return $this->tamano;
    }

    public function esOscuro(int $x, int $y): bool
    {
        return $this->modulos[$y][$x];
    }

    // ------------------------------------------------------------------------
    // Selección de versión y capacidad
    // ------------------------------------------------------------------------

    private function codewordsDatos(int $version): int
    {
        return self::TOTAL_CODEWORDS[$version]
            - self::ECC_POR_BLOQUE[$version] * self::NUM_BLOQUES[$version];
    }

    private function elegirVersion(int $longitudBytes): int
    {
        for ($version = 1; $version <= 20; $version++) {
            $bitsCabecera = 4 + ($version <= 9 ? 8 : 16);
            $necesario    = $bitsCabecera + $longitudBytes * 8;
            if ($necesario <= $this->codewordsDatos($version) * 8) {
                return $version;
            }
        }
        throw new RuntimeException('El contenido es demasiado largo para un código QR (máx. versión 20).');
    }

    // ------------------------------------------------------------------------
    // Codificación de datos (modo byte)
    // ------------------------------------------------------------------------

    /**
     * @return int[] Codewords de datos (sin corrección de errores).
     */
    private function codificarDatos(): array
    {
        $bb = new QrBitBuffer();

        // Indicador de modo BYTE = 0100
        $bb->appendBits(0x4, 4);

        // Contador de caracteres: 8 bits (v1-9) o 16 bits (v10+)
        $bitsContador = $this->version <= 9 ? 8 : 16;
        $bb->appendBits(strlen($this->texto), $bitsContador);

        // Datos en modo byte
        for ($i = 0, $n = strlen($this->texto); $i < $n; $i++) {
            $bb->appendBits(ord($this->texto[$i]), 8);
        }

        $capacidadBits = $this->codewordsDatos($this->version) * 8;

        // Terminador: hasta 4 bits en cero
        $bb->appendBits(0, min(4, $capacidadBits - $bb->longitud()));

        // Relleno hasta el límite de byte
        $bb->appendBits(0, (8 - $bb->longitud() % 8) % 8);

        // Bytes de relleno alternos 0xEC / 0x11
        for ($relleno = 0xEC; $bb->longitud() < $capacidadBits; $relleno ^= 0xEC ^ 0x11) {
            $bb->appendBits($relleno, 8);
        }

        return $bb->aBytes();
    }

    // ------------------------------------------------------------------------
    // Reed-Solomon (GF(256), polinomio 0x11D)
    // ------------------------------------------------------------------------

    private function multiplicarGF(int $x, int $y): int
    {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = ($z << 1) ^ ((($z >> 7) & 1) * 0x11D);
            $z ^= ((($y >> $i) & 1) * $x);
        }
        return $z & 0xFF;
    }

    /**
     * @return int[] Divisor de Reed-Solomon (polinomio generador).
     */
    private function divisorReedSolomon(int $grado): array
    {
        $resultado = array_fill(0, $grado, 0);
        $resultado[$grado - 1] = 1;

        $raiz = 1;
        for ($i = 0; $i < $grado; $i++) {
            for ($j = 0; $j < count($resultado); $j++) {
                $resultado[$j] = $this->multiplicarGF($resultado[$j], $raiz);
                if ($j + 1 < count($resultado)) {
                    $resultado[$j] ^= $resultado[$j + 1];
                }
            }
            $raiz = $this->multiplicarGF($raiz, 0x02);
        }
        return $resultado;
    }

    /**
     * @param int[] $datos
     * @param int[] $divisor
     * @return int[] Resto de la división (codewords de corrección).
     */
    private function restoReedSolomon(array $datos, array $divisor): array
    {
        $resultado = array_fill(0, count($divisor), 0);

        foreach ($datos as $byte) {
            $factor = $byte ^ $resultado[0];
            array_shift($resultado);
            $resultado[] = 0;

            for ($i = 0; $i < count($divisor); $i++) {
                $resultado[$i] ^= $this->multiplicarGF($divisor[$i], $factor);
            }
        }
        return $resultado;
    }

    /**
     * Añade la corrección de errores e intercala los bloques según el estándar.
     *
     * @param  int[] $datos
     * @return int[] Codewords finales listos para colocar en la matriz.
     */
    private function agregarEccEIntercalar(array $datos): array
    {
        $numBloques     = self::NUM_BLOQUES[$this->version];
        $eccPorBloque   = self::ECC_POR_BLOQUE[$this->version];
        $totalCodewords = self::TOTAL_CODEWORDS[$this->version];
        $bloquesCortos  = $numBloques - $totalCodewords % $numBloques;
        $longBloqueCorto = intdiv($totalCodewords, $numBloques);

        $divisor = $this->divisorReedSolomon($eccPorBloque);

        $bloques = [];
        $k = 0;
        for ($i = 0; $i < $numBloques; $i++) {
            $longDatos = $longBloqueCorto - $eccPorBloque + ($i < $bloquesCortos ? 0 : 1);
            $datosBloque = array_slice($datos, $k, $longDatos);
            $k += $longDatos;

            $ecc = $this->restoReedSolomon($datosBloque, $divisor);

            // Los bloques cortos reciben un byte ficticio para uniformar la
            // longitud durante el intercalado (se omite al reconstruir).
            if ($i < $bloquesCortos) {
                $datosBloque[] = 0;
            }
            $bloques[] = array_merge($datosBloque, $ecc);
        }

        // Intercalado de bloques
        $resultado = [];
        $longBloque = count($bloques[0]);
        for ($i = 0; $i < $longBloque; $i++) {
            foreach ($bloques as $j => $bloque) {
                if ($i !== $longBloqueCorto - $eccPorBloque || $j >= $bloquesCortos) {
                    $resultado[] = $bloque[$i];
                }
            }
        }
        return $resultado;
    }

    // ------------------------------------------------------------------------
    // Patrones funcionales
    // ------------------------------------------------------------------------

    private function establecerFuncion(int $x, int $y, bool $oscuro): void
    {
        $this->modulos[$y][$x]   = $oscuro;
        $this->esFuncion[$y][$x] = true;
    }

    private function dibujarPatronesFuncionales(): void
    {
        // Patrones de sincronización (fila 6 y columna 6)
        for ($i = 0; $i < $this->tamano; $i++) {
            $this->establecerFuncion(6, $i, $i % 2 === 0);
            $this->establecerFuncion($i, 6, $i % 2 === 0);
        }

        // Tres patrones de búsqueda (esquinas)
        $this->dibujarPatronBusqueda(3, 3);
        $this->dibujarPatronBusqueda($this->tamano - 4, 3);
        $this->dibujarPatronBusqueda(3, $this->tamano - 4);

        // Patrones de alineación
        $pos = self::POS_ALINEACION[$this->version];
        $n   = count($pos);
        for ($i = 0; $i < $n; $i++) {
            for ($j = 0; $j < $n; $j++) {
                // No se dibujan sobre las tres esquinas de búsqueda
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $n - 1) || ($i === $n - 1 && $j === 0)) {
                    continue;
                }
                $this->dibujarPatronAlineacion($pos[$i], $pos[$j]);
            }
        }

        // Reservar los módulos de formato (máscara 0 provisional)
        $this->dibujarBitsFormato(0);
        $this->dibujarBitsVersion();
    }

    private function dibujarPatronBusqueda(int $x, int $y): void
    {
        for ($dy = -4; $dy <= 4; $dy++) {
            for ($dx = -4; $dx <= 4; $dx++) {
                $dist = max(abs($dx), abs($dy));
                $xx = $x + $dx;
                $yy = $y + $dy;
                if ($xx >= 0 && $xx < $this->tamano && $yy >= 0 && $yy < $this->tamano) {
                    $this->establecerFuncion($xx, $yy, $dist !== 2 && $dist !== 4);
                }
            }
        }
    }

    private function dibujarPatronAlineacion(int $x, int $y): void
    {
        for ($dy = -2; $dy <= 2; $dy++) {
            for ($dx = -2; $dx <= 2; $dx++) {
                $this->establecerFuncion($x + $dx, $y + $dy, max(abs($dx), abs($dy)) !== 1);
            }
        }
    }

    /**
     * Dibuja la información de formato (nivel M + máscara) en sus dos copias.
     */
    private function dibujarBitsFormato(int $mascara): void
    {
        // Nivel M = 00 en los 2 bits de nivel de corrección.
        $datos = (0x00 << 3) | $mascara;

        // BCH(15,5) con polinomio 0x537
        $resto = $datos;
        for ($i = 0; $i < 10; $i++) {
            $resto = ($resto << 1) ^ ((($resto >> 9) & 1) * 0x537);
        }
        $bits = (($datos << 10) | $resto) ^ 0x5412;

        $bit = fn(int $i): bool => (($bits >> $i) & 1) !== 0;

        // Primera copia (alrededor de la esquina superior izquierda)
        for ($i = 0; $i <= 5; $i++) {
            $this->establecerFuncion(8, $i, $bit($i));
        }
        $this->establecerFuncion(8, 7, $bit(6));
        $this->establecerFuncion(8, 8, $bit(7));
        $this->establecerFuncion(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            $this->establecerFuncion(14 - $i, 8, $bit($i));
        }

        // Segunda copia (esquina inferior izquierda y superior derecha)
        for ($i = 0; $i < 8; $i++) {
            $this->establecerFuncion($this->tamano - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->establecerFuncion(8, $this->tamano - 15 + $i, $bit($i));
        }

        // Módulo oscuro obligatorio
        $this->establecerFuncion(8, $this->tamano - 8, true);
    }

    /**
     * Dibuja la información de versión (solo para versión >= 7).
     */
    private function dibujarBitsVersion(): void
    {
        if ($this->version < 7) {
            return;
        }

        // BCH(18,6) con polinomio 0x1F25
        $resto = $this->version;
        for ($i = 0; $i < 12; $i++) {
            $resto = ($resto << 1) ^ ((($resto >> 11) & 1) * 0x1F25);
        }
        $bits = ($this->version << 12) | $resto;

        for ($i = 0; $i < 18; $i++) {
            $oscuro = (($bits >> $i) & 1) !== 0;
            $a = $this->tamano - 11 + $i % 3;
            $b = intdiv($i, 3);
            $this->establecerFuncion($a, $b, $oscuro);
            $this->establecerFuncion($b, $a, $oscuro);
        }
    }

    // ------------------------------------------------------------------------
    // Colocación de datos
    // ------------------------------------------------------------------------

    /**
     * @param int[] $datos Codewords finales.
     */
    private function dibujarCodewords(array $datos): void
    {
        $indiceBit = 0;
        $totalBits = count($datos) * 8;

        for ($derecha = $this->tamano - 1; $derecha >= 1; $derecha -= 2) {
            if ($derecha === 6) {
                $derecha = 5; // Saltar la columna de sincronización
            }
            for ($vert = 0; $vert < $this->tamano; $vert++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $derecha - $j;
                    $haciaArriba = ((($derecha + 1) & 2) === 0);
                    $y = $haciaArriba ? $this->tamano - 1 - $vert : $vert;

                    if (!$this->esFuncion[$y][$x] && $indiceBit < $totalBits) {
                        $byte = $datos[$indiceBit >> 3];
                        $bit  = ($byte >> (7 - ($indiceBit & 7))) & 1;
                        $this->modulos[$y][$x] = $bit !== 0;
                        $indiceBit++;
                    }
                }
            }
        }
    }

    // ------------------------------------------------------------------------
    // Máscaras
    // ------------------------------------------------------------------------

    private function aplicarMascara(int $mascara): void
    {
        for ($y = 0; $y < $this->tamano; $y++) {
            for ($x = 0; $x < $this->tamano; $x++) {
                if ($this->esFuncion[$y][$x]) {
                    continue;
                }
                $invertir = match ($mascara) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => ($x * $y) % 2 + ($x * $y) % 3 === 0,
                    6 => (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0,
                    7 => ((($x + $y) % 2) + ($x * $y) % 3) % 2 === 0,
                };
                if ($invertir) {
                    $this->modulos[$y][$x] = !$this->modulos[$y][$x];
                }
            }
        }
    }

    // ------------------------------------------------------------------------
    // Puntuación de penalización (las 4 reglas del estándar)
    // ------------------------------------------------------------------------

    private function puntuacionPenalizacion(): int
    {
        $resultado = 0;

        // Regla 1 y 3 por filas
        for ($y = 0; $y < $this->tamano; $y++) {
            $colorRacha = false;
            $longRacha  = 0;
            $historial  = array_fill(0, 7, 0);

            for ($x = 0; $x < $this->tamano; $x++) {
                if ($this->modulos[$y][$x] === $colorRacha) {
                    $longRacha++;
                    if ($longRacha === 5) {
                        $resultado += self::PENALIZACION_N1;
                    } elseif ($longRacha > 5) {
                        $resultado++;
                    }
                } else {
                    $this->agregarHistorial($longRacha, $historial);
                    if (!$colorRacha) {
                        $resultado += $this->contarPatronesBusqueda($historial) * self::PENALIZACION_N3;
                    }
                    $colorRacha = $this->modulos[$y][$x];
                    $longRacha  = 1;
                }
            }
            $resultado += $this->terminarYContar($colorRacha, $longRacha, $historial) * self::PENALIZACION_N3;
        }

        // Regla 1 y 3 por columnas
        for ($x = 0; $x < $this->tamano; $x++) {
            $colorRacha = false;
            $longRacha  = 0;
            $historial  = array_fill(0, 7, 0);

            for ($y = 0; $y < $this->tamano; $y++) {
                if ($this->modulos[$y][$x] === $colorRacha) {
                    $longRacha++;
                    if ($longRacha === 5) {
                        $resultado += self::PENALIZACION_N1;
                    } elseif ($longRacha > 5) {
                        $resultado++;
                    }
                } else {
                    $this->agregarHistorial($longRacha, $historial);
                    if (!$colorRacha) {
                        $resultado += $this->contarPatronesBusqueda($historial) * self::PENALIZACION_N3;
                    }
                    $colorRacha = $this->modulos[$y][$x];
                    $longRacha  = 1;
                }
            }
            $resultado += $this->terminarYContar($colorRacha, $longRacha, $historial) * self::PENALIZACION_N3;
        }

        // Regla 2: bloques 2x2 del mismo color
        for ($y = 0; $y < $this->tamano - 1; $y++) {
            for ($x = 0; $x < $this->tamano - 1; $x++) {
                $color = $this->modulos[$y][$x];
                if ($color === $this->modulos[$y][$x + 1]
                    && $color === $this->modulos[$y + 1][$x]
                    && $color === $this->modulos[$y + 1][$x + 1]) {
                    $resultado += self::PENALIZACION_N2;
                }
            }
        }

        // Regla 4: balance entre módulos oscuros y claros
        $oscuros = 0;
        foreach ($this->modulos as $fila) {
            foreach ($fila as $modulo) {
                if ($modulo) {
                    $oscuros++;
                }
            }
        }
        $total = $this->tamano * $this->tamano;
        $k = intdiv(abs($oscuros * 20 - $total * 10) + $total - 1, $total) - 1;
        $resultado += $k * self::PENALIZACION_N4;

        return $resultado;
    }

    /**
     * @param int[] $historial
     */
    private function agregarHistorial(int $longRacha, array &$historial): void
    {
        if ($historial[0] === 0) {
            $longRacha += $this->tamano; // Añadir borde claro inicial
        }
        array_pop($historial);
        array_unshift($historial, $longRacha);
    }

    /**
     * @param int[] $historial
     */
    private function contarPatronesBusqueda(array $historial): int
    {
        $n    = $historial[1];
        $core = $n > 0
            && $historial[2] === $n
            && $historial[3] === $n * 3
            && $historial[4] === $n
            && $historial[5] === $n;

        $cuenta = 0;
        if ($core && $historial[0] >= $n * 4 && $historial[6] >= $n) {
            $cuenta++;
        }
        if ($core && $historial[6] >= $n * 4 && $historial[0] >= $n) {
            $cuenta++;
        }
        return $cuenta;
    }

    /**
     * @param int[] $historial
     */
    private function terminarYContar(bool $colorRacha, int $longRacha, array &$historial): int
    {
        if ($colorRacha) {
            $this->agregarHistorial($longRacha, $historial);
            $longRacha = 0;
        }
        $longRacha += $this->tamano; // Borde claro final
        $this->agregarHistorial($longRacha, $historial);
        return $this->contarPatronesBusqueda($historial);
    }
}

// ----------------------------------------------------------------------------
// Serialización a PNG (sin GD)
// ----------------------------------------------------------------------------

/**
 * Construye un chunk PNG (longitud + tipo + datos + CRC32).
 */
function qr_png_chunk(string $tipo, string $datos): string
{
    $contenido = $tipo . $datos;
    return pack('N', strlen($datos)) . $contenido . pack('N', crc32($contenido));
}

/**
 * Genera la imagen PNG del código QR como binario.
 *
 * @param string $texto  Contenido a codificar.
 * @param int    $escala Píxeles por módulo (por defecto 6).
 * @param int    $borde  Módulos de margen en blanco (mínimo recomendado 4).
 */
function qr_generar_png(string $texto, int $escala = 6, int $borde = 4): string
{
    $qr     = new QrEncoder($texto);
    $tamano = $qr->tamano();
    $dim    = ($tamano + $borde * 2) * $escala;

    // Datos crudos: escala de grises de 8 bits (0 = negro, 255 = blanco).
    // Cada scanline lleva 1 byte de filtro (0 = None) + $dim bytes de píxel.
    $crudo = '';
    for ($py = 0; $py < $dim; $py++) {
        $fila = "\x00"; // Filtro None
        $my   = intdiv($py, $escala) - $borde;
        for ($px = 0; $px < $dim; $px++) {
            $mx = intdiv($px, $escala) - $borde;
            $oscuro = ($mx >= 0 && $mx < $tamano && $my >= 0 && $my < $tamano)
                ? $qr->esOscuro($mx, $my)
                : false;
            $fila .= $oscuro ? "\x00" : "\xFF";
        }
        $crudo .= $fila;
    }

    $png  = "\x89PNG\r\n\x1a\n";
    // IHDR: ancho, alto, 8 bits, color type 0 (grayscale), sin filtro ni entrelazado
    $png .= qr_png_chunk('IHDR', pack('N2', $dim, $dim) . "\x08\x00\x00\x00\x00");
    $png .= qr_png_chunk('IDAT', gzcompress($crudo, 9));
    $png .= qr_png_chunk('IEND', '');

    return $png;
}

/**
 * Genera el QR y devuelve el PNG codificado en Base64 (sin prefijo data:).
 */
function qr_generar_png_base64(string $texto, int $escala = 6, int $borde = 4): string
{
    return base64_encode(qr_generar_png($texto, $escala, $borde));
}

/**
 * Genera el atributo src completo listo para incrustar en el HTML.
 */
function qr_data_uri(string $texto, int $escala = 6, int $borde = 4): string
{
    return 'data:image/png;base64,' . qr_generar_png_base64($texto, $escala, $borde);
}
