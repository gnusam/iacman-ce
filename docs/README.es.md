# IaCMan CE en español

IaCMan CE es un inventario autoalojado de la infraestructura que se alquila a varios proveedores: servidores, máquinas dedicadas, volúmenes, direcciones IP, dominios, balanceadores de carga y aplicaciones, con el coste de cada uno. Lee las API de los proveedores, guarda el resultado en PostgreSQL y lo muestra en un panel web en inglés, francés y español. Nunca modifica nada en un proveedor.

Versión 0.x: la API de extensión y el esquema de la base de datos pueden cambiar todavía entre versiones menores. La documentación completa está en inglés en el [README](../README.md).

La imagen publicada se construye solo para `linux/amd64`. En una máquina arm64 (Raspberry Pi, equipo Apple silicon que ejecuta contenedores Linux), construya la imagen en local con `docker compose up -d --build`, como en el inicio rápido.

## Inicio rápido

Hacen falta Docker con el plugin Compose, `git`, `openssl` y un token de API de solo lectura de un proveedor (aquí Hetzner Cloud).

```sh
git clone https://github.com/gnusam/iacman-ce.git
cd iacman-ce
cp .env.example .env
sed -i "s|^APP_KEY=.*|APP_KEY=base64:$(openssl rand -base64 32)|" .env
sed -i "s|^POSTGRES_PASSWORD=.*|POSTGRES_PASSWORD=$(openssl rand -hex 24)|" .env
```

Abra `.env`, quite el `#` delante de `HCLOUD_TOKEN=` y pegue el token después del signo igual. Si el puerto 8080 está ocupado, cambie `IACMAN_PORT` en el mismo archivo. Después:

```sh
docker compose up -d --build
docker compose exec app php artisan iacman:create-admin usted@example.com
```

El segundo comando pide una contraseña de al menos 12 caracteres, dos veces, sin mostrarla. El panel está en <http://localhost:8080/admin>. `docker compose exec app php artisan iacman:collect` lanza la primera recopilación sin esperar a la hora siguiente.

## Conviene saber

- Los secretos llegan solo por el entorno de Docker. Cada variable acepta una variante `_FILE` con la ruta de un archivo (secreto de Docker). No pase una contraseña con `docker exec -e`: se ve en `ps`; use `_FILE` o el prompt.
- No hay roles: cualquier cuenta ve y modifica todo. El acceso es un correo y una contraseña locales.
- Solo Hetzner Cloud devuelve precios; en los demás proveedores el coste se escribe a mano en el recurso, y un valor escrito nunca lo sobrescribe una recopilación.
- El bloqueo de inventario es un bloqueo consultivo de PostgreSQL: no funciona detrás de un pooler en modo transacción (PgBouncer `pool_mode = transaction`).
- El contenedor habla HTTP simple en 127.0.0.1: ponga delante un reverse proxy con TLS y declárelo en `TRUSTED_PROXIES` (vea [configuration.md](configuration.md#behind-a-reverse-proxy)).

Las variables de cada proveedor y los comandos programados están en [configuration.md](configuration.md), y cómo escribir una extensión en [extending.md](extending.md).
