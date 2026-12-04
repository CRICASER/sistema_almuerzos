<?php
// Navegación del aprendiz: el estado activo se deduce de la página actual.
$sidebar_pagina = basename($_SERVER['PHP_SELF'] ?? 'index.php');

$sidebar_enlaces = [
    ['archivo' => 'index.php', 'texto' => 'Inicio'],
    ['archivo' => 'menu.php',  'texto' => 'Menú del Día'],
];

if (!empty($_SESSION['tiene_ficha'])) {
    $sidebar_enlaces[] = ['archivo' => 'ficha_liberada.php', 'texto' => 'Mi Ficha'];
}
?>
<aside class="sidebar" aria-label="Navegación del aprendiz">
    <p class="sidebar-label">Navegación</p>
    <nav class="nav-sidebar">
        <?php foreach ($sidebar_enlaces as $enlace): ?>
            <?php $activo = $sidebar_pagina === $enlace['archivo']; ?>
            <a href="<?= htmlspecialchars($enlace['archivo'], ENT_QUOTES, 'UTF-8') ?>"
               class="sidebar-link<?= $activo ? ' sidebar-link--active' : '' ?>"<?= $activo ? ' aria-current="page"' : '' ?>><?= htmlspecialchars($enlace['texto'], ENT_QUOTES, 'UTF-8') ?></a>
        <?php endforeach; ?>
    </nav>
</aside>
