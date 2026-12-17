# Extending IaCMan CE with a derived image

This folder shows how a package that is not part of the public repository is added to IaCMan CE: a derived image that starts `FROM` the CE image and runs `composer require`. The package here, `acme-sample`, is a minimal example that declares an integration, a client source and a panel page.

```mermaid
flowchart LR
    CE["CE image"] --> D["Derived image: composer require acme/iacman-sample"]
    P["acme-sample package"] --> D
    D --> R["Integration acme_sample, active when ACME_SAMPLE_TOKEN is set"]
```

## Build and run

Build the CE image from the repository root, then the derived image from this folder:

```sh
docker build --tag iacman:latest .
docker build --build-arg BASE_IMAGE=iacman:latest --tag iacman-extended examples/extend
```

Run the stack of `compose.yaml` with `IACMAN_IMAGE=iacman-extended` in the `.env` file. Without `ACME_SAMPLE_TOKEN`, `php artisan iacman:doctor` lists `acme_sample` as not configured and the package adds no menu, no command and no schedule. With it, `iacman:sync-clients` creates the two fictitious clients and the page appears at `/admin/acme-sample`.

## What a package contains

- A service provider, found by Laravel through `extra.laravel.providers` in `composer.json`, that tags its integration: `$this->app->tag([AcmeSampleIntegration::class], 'iacman.integrations')`.
- An integration class that implements `IacMan\Contracts\Integration` and declares what it adds in `boot()`, which runs only when the integration is configured.

## Private registry and PHP extensions

The Dockerfile explains, in comments, the variant for a package served by a private Composer registry (the credentials are a BuildKit secret, never in a layer) and the place to install a PHP extension.

## Check it

`scripts/smoke-extend` builds both images, starts a throwaway stack and checks the points above, plus that a canary credential passed as a build secret is in no layer.
