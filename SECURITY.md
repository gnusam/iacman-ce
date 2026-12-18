# Security policy

## Supported versions

IaCMan CE is at version 0.x. Only the latest release receives security fixes.

## Reporting a vulnerability

Do not open a public issue for a vulnerability. Use the private reporting of the repository: the **Security** tab, then **Report a vulnerability**. Include the version or image tag, what you did, and what you saw. Never include a real token or password: a description is enough.

The project is maintained by one person, so there is no guaranteed response time. A report is acknowledged, a confirmed one is fixed in a new release, and the release notes say what was fixed.

## What the application assumes

- **Secrets come from the environment of the container.** They are read at run time and are kept out of the configuration cache, the logs and the database, including the `raw` column of a resource. A third-party package that reads `env()` on its own is outside this guarantee.
- **What you typed at a provider is inventory.** Names, labels, tags and descriptions are stored and shown as the provider returns them. A secret written there is masked only when something gives it away (a name such as `password` or `root_pw`, a `key=value` form, the shape of a known token), not when it sits under a neutral label: keep secrets out of them.
- **There are no roles.** Every account has full access to the inventory. Create accounts only for people who may see everything.
- **There is no TLS in the container.** Put a reverse proxy with TLS in front of it. The compose file binds the panel to 127.0.0.1 for that reason. The `X-Forwarded-*` headers are believed only from the addresses in `TRUSTED_PROXIES`, none by default.
- **Integration tokens should be read-only** wherever the provider offers it. IaCMan CE only reads from the providers.
- **The inventory lock needs a direct PostgreSQL connection**, or a pooler in session mode, not transaction mode.

## Reports that are in scope

A secret reaching a log, the database, the configuration cache or an error page; an access to the panel without signing in; an injection; a way to make the application write to a provider; a flaw in the image or in `compose.yaml` that exposes a service beyond 127.0.0.1.
