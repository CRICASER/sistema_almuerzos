Misión C-01 a C-03 completadas exitosamente.

**C-01** (`reservar.php`): Backdoor `?test=true` ahora solo funciona en entorno local+loopback. En producción/external IP se ignora y se exige POST+CSRF+rol aprendiz.

**C-02** (`models/ReservaModel.php`): El estado inicial ya no viene hardcodeado como `'pagado'`. Si `$usarSaldo === true` → `'pagado'`; si `$usarSaldo === false` → `'pendiente'` (hasta que Admin/Cocina confirme).

**C-03** (`procesar_pago.php` + `pago_efectivo.php` + `admin_panel.php`):
- Aprendices ya no pueden auto-confirmar su propio pago (redirige a caja).
- `pago_efectivo.php` avisa claramente que el pago en efectivo requiere confirmación de Administración o Cocina en caja.
- `admin_panel.php` ahora tiene acción POST `confirmar_pago` protegida por rol admin|cocina + csrf, que actualiza `reservas SET estado='pagado' WHERE id=:id AND estado='pendiente'` y registra auditoría.

**Tests**: Todos los `php -l` pasan con 0 errores. Los tests de integración requieren conexión a MySQL (`sena_almuerzos_test`) que no está disponible en este entorno, consistente con la directiva "No te conectes a MySQL".