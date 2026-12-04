<?php
/**
 * views/partials/flash.php
 * ---------------------------------------------------------------------------
 * Alerta flash reutilizable. Lee $_SESSION['flash'] (o el legado
 * $_SESSION['flash_message']), lo consume y, si hay mensaje, lo muestra.
 *
 * Variables opcionales que la vista puede definir antes del include:
 *   $flash_modo           'banner' (por defecto) | 'admin'
 *   $flash_sin_titulo     true para mostrar solo el texto (registro/restablecer)
 *   $flash_tight          true para añadir alert-box--tight (login)
 *   $flash_titulo_defecto título cuando el mensaje no trae uno
 */
$flash_sesion = $_SESSION['flash'] ?? $_SESSION['flash_message'] ?? null;
unset($_SESSION['flash'], $_SESSION['flash_message']);

if (is_array($flash_sesion)) {
    if (!isset($flash_tipo) || $flash_tipo === null) {
        $flash_tipo = $flash_sesion['tipo'] ?? null;
    }
    if (!isset($flash_texto) || !is_string($flash_texto) || $flash_texto === '') {
        $flash_texto = $flash_sesion['texto'] ?? null;
    }
    if (!isset($flash_titulo) || $flash_titulo === null) {
        $flash_titulo = $flash_sesion['titulo'] ?? null;
    }
}

$flash_tipo   = $flash_tipo ?? null;
$flash_texto  = $flash_texto ?? null;
$flash_titulo = $flash_titulo ?? null;

if (!is_string($flash_texto) || trim($flash_texto) === '') {
    return;
}

$flash_tipo           = is_string($flash_tipo) ? strtolower($flash_tipo) : '';
$flash_modo           = $flash_modo ?? 'banner';
$flash_sin_titulo     = !empty($flash_sin_titulo);
$flash_tight          = !empty($flash_tight);
$flash_titulo_defecto = $flash_titulo_defecto ?? 'No pudimos completar la operación';

if ($flash_modo === 'admin') {
    $clase_flash = match ($flash_tipo) {
        'danger', 'error'  => 'alert-box-danger',
        'warning'          => 'alert-box-warning',
        'success', 'exito' => 'alert-box-success',
        default            => 'alert-box-warning',
    };
    $titulo_flash = match ($flash_tipo) {
        'danger', 'error'  => 'ALERTA DE VALIDACIÓN',
        'success', 'exito' => 'OPERACIÓN EXITOSA',
        default            => 'INFORMACIÓN DE LA FICHA',
    };
} else {
    $clase_flash = in_array($flash_tipo, ['exito', 'success'], true)
        ? 'alert-box-success'
        : (in_array($flash_tipo, ['warning', 'info'], true) ? 'alert-box-warning' : 'alert-box-danger');
    $titulo_flash = ($flash_titulo !== null && $flash_titulo !== '')
        ? $flash_titulo
        : (in_array($flash_tipo, ['exito', 'success'], true)
            ? 'Operación completada'
            : (in_array($flash_tipo, ['warning', 'info'], true) ? 'Aviso importante' : $flash_titulo_defecto));
}
$flash_clases = 'alert-box alert-flash' . ($flash_tight ? ' alert-box--tight' : '') . ' ' . $clase_flash;
?>
<div class="<?= $flash_clases ?>" role="alert">
    <?php if (!$flash_sin_titulo): ?>
        <p class="alert-title"><?= htmlspecialchars($titulo_flash, ENT_QUOTES, 'UTF-8') ?></p>
    <?php endif; ?>
    <p class="alert-text"><?= htmlspecialchars($flash_texto, ENT_QUOTES, 'UTF-8') ?></p>
</div>
