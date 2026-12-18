# Extending IaCMan CE

An extension is a Composer package. Its service provider tags an **integration**, a class that says which environment variables configure it and what it adds to the application. The six providers shipped in `app/Integrations` go through this same contract.

The API is the `IacMan\` namespace, in `src/`. It is **0.x and not stable**: the contracts are frozen for the current work, not promised to anyone, and may change in any minor version until 1.0.

```mermaid
%%{init: {"theme": "neutral"}}%%
flowchart TB
    SP["Service provider<br/>tags the integration"]
    R["Registry<br/>reads the environment"]
    Q{"All required<br/>variables set?"}
    B["boot: commands, schedules,<br/>panel plugin, client source"]
    I["Inactive<br/>nothing declared"]
    SP --> R
    R --> Q
    Q -->|"yes"| B
    Q -->|"no"| I
```

## The contracts

- `Integration`: `key()` (lowercase, digits and `_`), `label()`, `envPrefix()` (capitals, digits and `_`; its first segment must not be that of a variable PHP fills from the request, such as `HTTP_HOST`, `REMOTE_ADDR`, `SERVER_NAME`, `CONTENT_TYPE` or `PHP_AUTH_PW`), `envFields()` (a list of `EnvField`, each secret or not, required or not, with an optional default), `multiInstance()` and `boot(IntegrationContext $context)`. `boot()` is called only when at least one instance is configured, and does no SQL and no network call.
- `CollectorIntegration extends Integration`: `collector(InstanceConfig $instance): Collector` and `billable()`. A `Collector` has one method, `discover()`, that returns a list of `DiscoveredResource` and **throws on any partial or failed answer**: `iacman:reconcile-gone` treats a returned list as complete. `currency` is stored only together with a `monthly_cost`: a collector that knows the currency but not the price leaves the cost to be typed by hand, and a new resource then starts in EUR.
- `ClientSource`: a `key()` and `clients()` that yields `DiscoveredClient` objects. The key `manual` is reserved for the clients typed in the panel.
- `IntegrationContext`, handed to `boot()`: `instances()`, `commands()`, `schedule()`, `filamentPlugin()`, `replaceResource()`, `resourceType()`, `resourceFilter()`, `clientSource()` and `salesSource()` (experimental).
- `InstanceConfig` gives the values of one instance with `get()` and `require()`. A secret is masked when the object is dumped, and the object cannot be serialized, so it cannot reach a cache, a queue or the database.

## Environment

The resolver applies the rules of [the configuration page](configuration.md): `<PREFIX>_<FIELD>`, `<PREFIX>_INSTANCES`, `<PREFIX>_<NAME>_<FIELD>` and the `_FILE` variants. An extension does not read `env()` itself: it declares its fields and receives an `InstanceConfig`. Do not copy secrets into `DiscoveredResource::$raw` or `$specs`: a collector builds `raw` from a list of the fields it needs, never by copying an API answer, and `RawRedactor` is only a second net.

## Database

An extension may add nullable columns to a table of the core, and relations to a core model with `Model::resolveRelationUsing()`. It never changes or removes a column of the core. The tables are `providers`, `resources`, `servers`, `clients`, the two pivots between them, and `users`.

## Packaging

Add the package to the image with a derived image, which needs no change to IaCMan CE: `FROM` the CE image, `composer require`, and `install-php-extensions` for any PHP extension the package needs. The CE image keeps `composer` for this. It runs as the unprivileged user `iacman`, who may write only `storage/` and `bootstrap/cache/`: a derived image runs its steps after `USER root`, gives those two folders back with `chown -R iacman:iacman`, and ends with `USER iacman`. [examples/extend](../examples/extend/README.md) has a small package (an integration, a client source and a panel page) and a Dockerfile, and `scripts/smoke-extend` proves the whole path, including that a Composer credential passed as a build secret does not reach a layer.

Register the integration in the service provider of the package:

```php
$this->app->tag([MyIntegration::class], 'iacman.integrations');
```
