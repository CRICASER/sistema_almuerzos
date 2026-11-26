<aside class="sidebar">
    <div class="sidebar-header">
        <h2>Hola, <?= htmlspecialchars($_SESSION['usuario_nombre'] ?? 'Aprendiz', ENT_QUOTES, 'UTF-8') ?></h2>
    </div>
    <nav class="nav-sidebar">
        <a href="index.php" class="sidebar-link">Inicio</a>
        <a href="menu.php" class="sidebar-link">Menú del Día</a>
        <?php if (isset($_SESSION['tiene_ficha']) && $_SESSION['tiene_ficha']): ?>
            <a href="ficha_liberada.php" class="sidebar-link">Mi Ficha</a>
        <?php endif; ?>
        <a href="logout.php" class="sidebar-link">Cerrar Sesión</a>
    </nav>
</aside>
