# Mi Pastel

Sistema web para registrar pedidos de pasteles de tienda y de clientes, consultar ventas y llevar el control diario
de inventario y gastos de cada sucursal. La aplicación está construida con Laravel 13 y PHP 8.3, y se puede instalar
como aplicación web progresiva (PWA) en teléfonos y tablets.

## Funciones

- Registro de pedidos normales y pedidos personalizados de clientes, con foto de referencia.
- Datos del cliente, teléfono, pagos con fecha y responsable, saldo y estados pendiente, entregado o cancelado.
- Control diario de inventario, gastos, ingresos, pagos y devoluciones por sucursal.
- Reportes PDF, auditoría de cambios y administración del catálogo de productos y precios.
- Interfaz adaptable a celulares, protegida por sesión y roles.

## Roles

- **Administrador:** consulta pedidos de todas las sucursales, configura precios y productos, administra usuarios,
  revisa controles diarios, reportes y auditoría.
- **Sucursal:** registra pedidos y su control diario; solo consulta y modifica los datos de su sucursal.

## Requisitos

- PHP 8.3 con `pdo_mysql`, `mbstring`, `gd`, `zip` e `intl`.
- Composer 2.
- MySQL 8 o MariaDB compatible.
- Node.js y npm para compilar los recursos locales.

## Instalación local

```bash
composer install
php -r "file_exists('.env') || copy('.env.example', '.env');"
php artisan key:generate
```

Configura en `.env` la conexión de base de datos `DB_*` y `ADMIN_EMAIL`. Puedes definir `ADMIN_PASSWORD`; si la dejas
vacía, el seeder genera una contraseña temporal y la muestra una sola vez. Luego ejecuta:

```bash
php artisan migrate --seed
php artisan storage:link
npm install
npm run build
php artisan serve
```

La aplicación estará en `http://127.0.0.1:8000`. No uses las credenciales de desarrollo en un entorno compartido.

## Comandos útiles

```bash
php artisan test                  # suite automática
php artisan mipastel:usuarios     # crea cuentas de sucursal; muestra cada clave una sola vez
php artisan mipastel:clave        # pide el correo y restablece una clave
php artisan mipastel:clave usuario@ejemplo.com
php artisan migrate --force       # aplicar migraciones en producción
```

El panel de administrador también permite crear usuarios y restablecer sus contraseñas desde **Administración →
Usuarios**. Comparte las contraseñas temporales de manera segura.

## Despliegue y respaldos

La guía de publicación en Railway, configuración de fotos persistentes, variables de entorno y mantenimiento está en
[DEPLOY.md](DEPLOY.md). La guía incluye el procedimiento de respaldo automático en Railway y una exportación manual
semanal de MySQL.

Las pruebas se ejecutan localmente con `php artisan test` y automáticamente en cada push y pull request mediante
[GitHub Actions](.github/workflows/tests.yml).
