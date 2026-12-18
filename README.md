# IaCMan CE

IaCMan CE is a self-hosted inventory of the infrastructure you rent from several providers: servers, dedicated machines, volumes, IP addresses, domains, load balancers and applications, in one place, with what each of them costs.

It reads your providers through their APIs, keeps what it finds in a PostgreSQL database and shows it in a web panel in English, French and Spanish, with three colour themes each user can switch between (and more you can add, see [docs/configuration.md](docs/configuration.md#themes)). It notices when a resource disappears from a provider, groups the machines of one host into logical servers, and adds up the monthly cost per currency and per provider. It never changes anything at a provider: it only reads.

![The dashboard: monthly cost, active resources, unknown costs and cost by provider](docs/images/dashboard.jpg)

![The list of resources, each with its type, its provider and what it costs](docs/images/resources.jpg)

The fleet in these screenshots is made up.

```mermaid
%%{init: {"theme": "neutral"}}%%
flowchart LR
    P["Your providers<br/>read-only APIs<br/>Hetzner, OVHcloud, Gandi<br/>Contabo, Dokploy"]
    subgraph STACK["Compose stack"]
        S["scheduler<br/>collects every hour"]
        D[("PostgreSQL")]
        A["app<br/>web panel"]
        S --> D
        A --> D
    end
    U["You"]
    P --> S
    U --> A
```

## Status

Version 0.x. The code works and is tested, but the extension API (the `IacMan\` namespace) and the database schema may still change between minor versions. Pin the image to a version, read the release notes before upgrading, and back up the database.

The published image is built for `linux/amd64` only. On an arm64 machine (a Raspberry Pi, an Apple silicon host running Linux containers), build the image locally with `docker compose up -d --build`, as in the quick start.

## What it does not do

- **No roles.** Every account can see and change everything. Give an account only to people you trust with the whole inventory. Sign-in is a local email and password; there is no registration page and no password reset by mail.
- **Few prices.** Only Hetzner Cloud returns what a resource costs. For the other providers the cost is typed by hand on the resource, and a cost you typed is never overwritten by a later collection. Reading the providers' electronic invoices is on the [roadmap](#roadmap).
- **No HTTPS by itself.** The application speaks plain HTTP on 127.0.0.1. Put a reverse proxy with TLS in front of it before exposing it, and list it in `TRUSTED_PROXIES` (see [docs/configuration.md](docs/configuration.md#behind-a-reverse-proxy)).
- **No currency conversion.** Amounts are added per currency.

## Roadmap

Planned, without a date:

- **Cost reconciliation from electronic invoices.** Import the structured invoices of your providers (Factur-X / ZUGFeRD, UBL and CII, the formats behind the European standard EN 16931), match their lines with the resources of the inventory, and show the gaps: a resource without a cost, an invoiced line without a resource, an amount that differs from the one on record. It targets the providers whose API returns no price. A cost you typed will still not be overwritten without your agreement.

## Quick start

You need Docker with the Compose plugin, `git` and `openssl`, and a read-only API token from one provider. This starts the stack with Hetzner Cloud; the other providers are listed in [docs/configuration.md](docs/configuration.md).

```sh
git clone https://github.com/gnusam/iacman-ce.git
cd iacman-ce
cp .env.example .env
sed -i.bak "s|^APP_KEY=.*|APP_KEY=base64:$(openssl rand -base64 32)|" .env
sed -i.bak "s|^POSTGRES_PASSWORD=.*|POSTGRES_PASSWORD=$(openssl rand -hex 24)|" .env
rm .env.bak
```

Open `.env`, remove the `#` in front of `HCLOUD_TOKEN=` and paste your token after the equals sign. If port 8080 is taken on your machine, change `IACMAN_PORT` in the same file. Then:

```sh
docker compose up -d --build
docker compose exec app php artisan iacman:create-admin you@example.com
```

The second command asks for a password of at least 12 characters, twice, without showing it. Open <http://localhost:8080/admin> (or your `IACMAN_PORT`), sign in, and run the first collection instead of waiting for the hour:

```sh
docker compose exec app php artisan iacman:collect
```

`docker compose exec app php artisan iacman:doctor` lists the integrations, the instances that are configured and the variables that are missing, without ever printing a value.

### Run the published image instead of building it

Set `IACMAN_IMAGE` in `.env` and leave out `--build`:

```sh
echo 'IACMAN_IMAGE=ghcr.io/gnusam/iacman:0.1.0' >> .env
docker compose up -d
```

Compose pulls the image and builds nothing. If it cannot pull it (a wrong tag, no network, an arm64 host, see Status), it falls back to building from the source: a `Building` line in the output tells which one happened. Pin a version tag rather than `latest`.

## Secrets

- **Secrets reach the application through the environment of the container, nothing else.** They are read when needed and are never written to the configuration cache, to a log, or to the database. The `.env` file is not read by the application: Compose hands it to the containers as environment variables.
- **Every integration variable also accepts a `_FILE` variant** that holds the path of a file, for Docker or Kubernetes secrets: `HCLOUD_TOKEN_FILE=/run/secrets/hcloud_token`. `APP_KEY` and `POSTGRES_PASSWORD` do not: they are read from `.env`.
- **Do not pass a password with `docker exec -e` or `docker compose exec -e`.** The value is visible in the process list of the host (`ps`) and in the shell history. The administrator password is asked at a hidden prompt; in a script, use `IACMAN_ADMIN_PASSWORD_FILE` with a file that is read-only for its owner, never `IACMAN_ADMIN_PASSWORD` on a command line.
- Compose keeps the database password in `.env`, which should be readable by you only (`chmod 600 .env`).

## Database

The collector and the reconciliation share a lock so that they never write the inventory at the same time. It is a PostgreSQL advisory lock held by a session of its own, which means that **it does not work through a connection pooler in transaction mode** (PgBouncer with `pool_mode = transaction`, for example): the lock would be released between two statements. Connect IaCMan CE to PostgreSQL directly, or through a pooler in session mode. The bundled `db` service needs no pooler.

## Upgrading

Pull or rebuild the image and run `docker compose up -d`. The web container applies the migrations when it starts. Back up first: `docker compose exec db pg_dump -U iacman iacman > iacman.sql`.

## Going further

- [Configuration](docs/configuration.md): every variable, several accounts of one provider, the scheduled commands, the volumes.
- [Extending](docs/extending.md): add an integration with a package and a derived image. A runnable example is in [examples/extend](examples/extend/README.md).
- [Security policy](SECURITY.md).
- In other languages: [French](docs/README.fr.md) and [Spanish](docs/README.es.md).

## Contributing

```sh
scripts/test            # the test suite, inside the development stack
scripts/scan-public     # secrets, addresses and internal terms, in the tree and in the history
scripts/smoke           # builds the production image and starts compose.yaml
scripts/smoke-extend    # builds the extension example on top of it
```

Development runs in Docker only: `docker compose -f compose.dev.yaml up -d --build`, then `docker compose -f compose.dev.yaml exec app composer install`.

## License

MIT, see [LICENSE](LICENSE).
