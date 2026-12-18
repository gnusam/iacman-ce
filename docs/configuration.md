# Configuration

IaCMan CE is configured by environment variables only. With `compose.yaml`, they come from the `.env` file next to it, which Compose passes to the `app` and `scheduler` containers; the application never reads the file itself. `php artisan iacman:doctor --env-example` prints the template of every installed integration, and `php artisan iacman:doctor` tells what is configured and what is missing.

## Stack variables

| Variable | Default | Purpose |
|---|---|---|
| `APP_KEY` | none, required | Encrypts sessions. Generate it with `echo "base64:$(openssl rand -base64 32)"`. A container without it refuses to start. |
| `POSTGRES_PASSWORD` | none, required | Password of the bundled PostgreSQL. |
| `APP_URL` | `http://localhost:8080` | The public address of the panel. |
| `TRUSTED_PROXIES` | none: no proxy is trusted | Addresses of the reverse proxy whose `X-Forwarded-*` headers are believed: a comma-separated list of IP addresses or CIDR ranges, or `*`. See [Behind a reverse proxy](#behind-a-reverse-proxy). |
| `IACMAN_PORT` | `8080` | Host port of the panel, bound to 127.0.0.1. |
| `IACMAN_IMAGE` | `iacman:latest` | Image that `app` and `scheduler` run, for example `ghcr.io/gnusam/iacman:0.1.0`. `docker compose up -d` pulls it when it is not on the host and builds it from the `Dockerfile` only if the pull fails (or with `--build`); the published images are `linux/amd64` only. |
| `IACMAN_ENV_FILE` | `.env` | Environment file handed to the containers. |
| `APP_LOCALE` | `en` | Language of the panel before a user picks one: `en`, `fr` or `es`. Each user can change it from the user menu. |
| `APP_THEME` | the first theme | Colour theme before a user picks one, and on the sign-in page: `classic`, `ocean` or `orchid`. An unknown value, or a theme removed since a user chose it, gives the first theme. See [Themes](#themes). |
| `LOG_STACK`, `LOG_LEVEL` | `daily,stderr`, `info` | Where and how much the application logs. Logs are written to the `logs` volume. |

### Writing values in `.env`

Compose parses `.env` before the containers see it, and it changes some values on the way. An unquoted `$name` is replaced by the variable of that name, or by nothing when there is none, and an unquoted value stops at ` #` (a space, then `#`): the rest is taken for a comment. Double quotes keep ` #` but still replace `$name`. Single quotes keep the value exactly as written, so a value that contains `$`, ` #` or a quote goes between single quotes:

```sh
HCLOUD_TOKEN='pa$word #1'
```

An apostrophe inside a single-quoted value is written `\'` (checked with Compose 5.5.1). To avoid the question for an integration secret, put it in a file and use the `_FILE` variant: the file is read as it is, minus the whitespace around it. `APP_KEY` and `POSTGRES_PASSWORD` have no `_FILE` variant; the values the documentation generates (`openssl rand -base64 32` and `openssl rand -hex 24`) contain none of these characters.

## Integrations

An integration is **active** as soon as every one of its required variables is set, and **inactive** otherwise. An inactive integration adds no menu entry, no command and no schedule, and leaves nothing in the database. A variable ending in `_FILE` replaces the variable without the suffix: it holds the absolute path of a file whose content is the value. The application runs as the user `iacman`, uid 1000, not as root: the file must be readable by that uid (a Compose secret keeps the owner and mode of the file on the host).

| Integration | Variables (S = secret, O = optional) |
|---|---|
| Hetzner Cloud | `HCLOUD_TOKEN` S |
| Hetzner Robot | `HETZNER_ROBOT_USER`, `HETZNER_ROBOT_PASSWORD` S |
| OVHcloud | `OVH_APP_KEY` S, `OVH_APP_SECRET` S, `OVH_CONSUMER_KEY` S, `OVH_ENDPOINT` O (default `ovh-eu`), `OVH_HTTP_PROXY` O |
| Gandi | `GANDI_TOKEN` S, `GANDI_SHARING_ID` O |
| Contabo | `CONTABO_CLIENT_ID`, `CONTABO_CLIENT_SECRET` S, `CONTABO_API_USER`, `CONTABO_API_PASSWORD` S |
| Dokploy | `DOKPLOY_URL`, `DOKPLOY_API_KEY` S, `DOKPLOY_SERVER` O |

Give each integration the least access it needs: a read-only token wherever the provider offers one. IaCMan CE only reads.

### Access each integration needs

Every call below is a `GET`. **A call that the provider refuses fails the whole collection of that account**, not only the resource type it was meant for: nothing is stored for it, the previous inventory stays as it was, and the error is logged and printed by `iacman:collect`. A credential that lacks one of these rights is better replaced than worked around.

| Integration | Calls | Access to grant |
|---|---|---|
| Hetzner Cloud | `/v1/pricing`, `/v1/servers`, `/v1/volumes`, `/v1/load_balancers`, `/v1/floating_ips`, `/v1/primary_ips` | A project API token with the **Read** permission. |
| Hetzner Robot | `/server`, `/ip`, `/storagebox` | A web service user. The Robot documentation describes no read-only scope for it. |
| OVHcloud | `/vps`, `/vps/{name}`, `/vps/{name}/serviceInfos`, `/vps/{name}/ips`, `/dedicated/server`, `/dedicated/server/{name}`, `/dedicated/server/{name}/serviceInfos`, `/domain`, `/domain/{name}/serviceInfos`, `/me` | A consumer key whose access rules allow `GET` on `/vps`, `/dedicated/server`, `/domain` (each with its `/*`) and `/me`. |
| Gandi | `/v5/domain/domains`, `/v5/certificate/issued-certs` | A personal access token that can see the domain names and the certificates of the organization, or of the one `GANDI_SHARING_ID` names. |
| Contabo | `/v1/compute/instances`, after an OAuth2 login with the four variables | An API user that can list the compute instances of the account. |
| Dokploy | `/api/project.all`, `/api/compose.one`, `/api/application.one` | An API key of a user who can see every project: `project.all` lists only the projects its user may open. |

Storage Boxes of Hetzner Robot are the exception that the API itself imposes: the Robot documentation says that `GET /storagebox` still answers but only for the included BX10 (100 GB) boxes, the others having moved to Hetzner Console. The other Storage Boxes of an account do not appear in the inventory, and IaCMan CE does not read the Hetzner Console API, where they are now managed.

### Several accounts of one provider

Every integration accepts several instances, for example two Hetzner Cloud projects or two Gandi accounts. List their names in `<PREFIX>_INSTANCES`, then give each named instance its own variables, `<PREFIX>_<NAME>_<FIELD>`. The first instance, `default`, keeps the plain names.

```sh
HCLOUD_INSTANCES=default,second
HCLOUD_TOKEN=token-of-the-first-project
HCLOUD_SECOND_TOKEN=token-of-the-second-project
```

An instance name uses lowercase letters, digits and `-`; in a variable name, `-` becomes `_` and the name is in capitals (`eu-west` gives `HCLOUD_EU_WEST_TOKEN`). The provider appears in the panel as `hetzner-cloud` for `default` and `hetzner-cloud-second` for `second`. A value that is not a list of names, a JSON for example, is reported by `iacman:doctor` rather than ignored.

## Themes

The panel ships three colour themes, `classic` (the original indigo), `ocean` and `orchid`. Each user picks one from the **Theme** entry of the user menu, which shows the colours of every theme and marks the active one; the choice is stored on the account and applies from the next page. It is independent of the light, dark or system mode of the panel, which works with every theme. The success, warning, danger and info colours do not change with the theme.

A user who has not picked a theme, and the sign-in page, get `APP_THEME`. When it is unset or names no theme, or when the theme a user picked has been removed since, the first theme of `config/themes.php` applies.

### Adding a theme

Themes are the entries of `config/themes.php`, a key and the Filament colours of the theme. Adding a theme is adding an entry, with no other code:

```php
'harbor' => [
    'colors' => ['primary' => Color::Blue, 'gray' => Color::Neutral],
],
```

`primary` and `gray` are the two that matter; a value is a palette of `Filament\Support\Colors\Color` or a single colour (`'#2563eb'`) from which Filament derives one. The name shown in the menu is `theme.names.<key>` of `lang/<locale>/core.php`; a theme without one shows its key, capitalised (`Harbor`). Keep the text of a primary button readable: the buttons of every theme must reach a 4.5:1 contrast in light and dark mode, which the stock Tailwind palettes do not all do for the 500 and 600 shades (see the comment in `config/themes.php`; `tests/Feature/ThemeTest.php` checks it).

To provide your own file without touching the sources, copy `config/themes.php` from the CE sources, edit it, and put it in a derived image, the way [docs/extending.md](extending.md#packaging) adds a package. The file replaces the stock one, so keep the entries you want to keep:

```dockerfile
FROM ghcr.io/gnusam/iacman:0.1.0
USER root
COPY themes.php /app/config/themes.php
USER iacman
```

The translations of the names go the same way, in `lang/<locale>/core.php`, or are left out.

## The administrator account

`php artisan iacman:create-admin <email>` creates an account, and `--reset` sets a new password on an existing one: it is the way back in when a password is lost, since there is no reset by mail. The password is asked at a hidden prompt, twice, and must have 12 characters or more. For a script, `IACMAN_ADMIN_PASSWORD_FILE` points to a file that holds it; `IACMAN_ADMIN_PASSWORD` also works but puts the password where a process list shows it, so avoid it on a command line.

## Scheduled work

The `scheduler` container runs `schedule:work`. Each command takes a short overlap mutex, so that a run that is still going is not started twice.

| When | Command | What it does |
|---|---|---|
| every hour, minute 0 | `iacman:collect` | Asks every active provider what it hosts and refreshes the inventory. Exits with 1 if at least one provider failed, after treating the others. |
| every hour, minute 2 | `iacman:reconcile-gone` | Marks as decommissioned the resources a provider no longer returns. It does nothing for a provider without a successful collection in the last 2 hours, and skips a provider that would lose most of its inventory at once (`--force` with the provider key overrides that, `--dry-run` lists without writing). |
| every hour, minute 5 | `iacman:link-servers` | Creates a logical server for each discovered machine that has none. |
| daily, 05:00 | `iacman:sync-clients` | Only when an installed package declares a client source. |

The clients you type in the panel are never touched by `iacman:sync-clients`.

A cost you typed or took from an invoice is never overwritten by a collection from an API that has no price.

## Volumes and backups

`dbdata` holds the PostgreSQL data and `logs` holds `storage/logs`. Back up the database with `docker compose exec db pg_dump -U iacman iacman > iacman.sql`.

## Behind a reverse proxy

The panel listens on plain HTTP on 127.0.0.1. Terminate TLS in a reverse proxy on the same host, forward to `127.0.0.1:IACMAN_PORT`, and set `APP_URL` to the public address.

The application then learns from the `X-Forwarded-Proto`, `X-Forwarded-Host`, `X-Forwarded-Port` and `X-Forwarded-For` headers that the browser speaks HTTPS, under which name, and from which address. It believes them only from the addresses listed in `TRUSTED_PROXIES`. Without it, the panel builds `http://` links on an HTTPS page, which the browser blocks as mixed content, its session cookie lacks the `Secure` flag, and every visitor shares the proxy address, which is also the key of the login rate limit (5 attempts a minute per address).

```sh
# The proxy is the only thing that can reach the port, as with compose.yaml, which binds it to 127.0.0.1
TRUSTED_PROXIES=*
# Otherwise, the addresses the proxy connects from
TRUSTED_PROXIES=10.0.12.5,10.0.13.0/24
```

`*` trusts whatever connects to the container, so use it only when nothing but the proxy can reach the port: anyone else could claim to be on HTTPS, under another name, or come from any address and dodge the login rate limit. Docker hides the real peer: a proxy on the host reaches a published port through the gateway of the compose network, not from 127.0.0.1, and a proxy in a container connects from its own address on a network it shares with IaCMan. The proxy must write the address it saw as the last entry of `X-Forwarded-For`, not merely pass on what the client sent: Caddy and Traefik do by default, nginx with `$proxy_add_x_forwarded_for`.
