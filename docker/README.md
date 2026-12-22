# ISMERS gateway container

Use the repository root as the Docker build context. Build `Dockerfile` and leave the start command empty so Apache starts in the foreground.

## HostForge production

| Setting | Value |
| --- | --- |
| Public gateway | [https://gateway-gateway.hostforgeplatforms.com](https://gateway-gateway.hostforgeplatforms.com) |
| Internal HTTP port | `80` |
| Health probe | `GET /health` returning HTTP 200 with `status` set to `ok` and `service` set to `ismers-api-gateway` |
| Docker health check | Every 30 seconds, 5-second timeout, 10-second start period, 3 retries |

Use the public HTTPS URL without a port suffix. Port 8080 is the default local Compose mapping. Configure any separate hosting probe to use the health path. Use these public, read-only checks after deployment.

```sh
curl -fsS https://gateway-gateway.hostforgeplatforms.com/health
curl -fsS https://gateway-gateway.hostforgeplatforms.com/discovery
```

Compare the discovery response with the expected enabled contracts. Check the exact method, path, audience, scope and allowed query keys. A healthy process alone does not establish that a particular provider is enabled.

## Build and check

```sh
docker build --pull -t ismers-api-gateway:local .
```

BuildKit reuses the PHP extension and Composer dependency layers. Changing a route does not repeat the dependency install. Keep the lock file in sync with dependency changes. Rebuild the image for source changes since OPcache timestamp checks are disabled.

The build checks Apache syntax and runs [smoke tests](smoke.php) over isolated loopback. It expects `GET /health` to return 200, `POST /oauth/token` with an unsupported grant type to return 400 before any client lookup, and `GET /composer.json` to return 404. Check discovery separately after startup. A successful build does not establish token issuance, database availability or provider connectivity.

## Existing local Compose setup

Complete the [local setup](../README.md#local-setup) first. Keep the existing private key pair and local environment file. Use a separate test database and credentials.

```sh
docker compose build gateway
docker compose up -d --no-build gateway
docker compose ps
curl -fsS http://127.0.0.1:8080/health
curl -fsS http://127.0.0.1:8080/discovery
```

Use the configured `GATEWAY_PORT` if it differs from 8080. The Compose file supplies the database, storage and secret mounts. For an existing database, review schema changes separately. The MySQL initialization script runs on a new database volume only.

## Deploying the image without Compose

- Supply the names in `.env.production.example` through the host's runtime environment and secret manager. Set `APP_ENV=production`, the approved public URL, issuer, exact allowed origins and approved upstream HTTPS URLs. Keep JWT settings consistent with providers.
- Provide a reachable MySQL database with [the gateway schema](../database/schema.sql). Set `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER` and `DB_PASSWORD`. Use the gateway account. The gateway does not need MySQL root credentials.
- Mount the private and public key files read-only and set `GATEWAY_JWT_PRIVATE_KEY_FILE` and `GATEWAY_JWT_PUBLIC_KEY_FILE` to their absolute paths inside the container. Ensure the Apache worker can read them. Never pass key material through build arguments or copy local secrets into the image.
- Ensure the deployment revision contains every runtime file, including `config/routes.php`, `src/RouteRegistry.php` and `src/HttpTransport.php`. Untracked files in a developer checkout are absent from Git-based builds.
- Verify health and discovery, then check token issuance and a least-privilege request with an approved test client in staging. Keep the previous working image digest for rollback. Do not publish credentials, tokens or real records in logs.
