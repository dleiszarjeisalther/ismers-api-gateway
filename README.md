# ISMERS API Gateway

PHP 8.2+ gateway for approved service-to-service requests. The Docker image uses PHP 8.4. See the [container deployment guide](docker/README.md) for build checks and runtime configuration.

| Environment | Gateway base URL |
| --- | --- |
| Local Herd | `http://ismers-api-gateway.test` (port 80) |
| Local Docker Compose | `http://ismers-api-gateway.test:8080` by default. Use the configured `GATEWAY_PORT` if overridden. |
| Staging | Confirm the approved test URL with the maintainer. |
| Production on HostForge | [https://gateway-gateway.hostforgeplatforms.com](https://gateway-gateway.hostforgeplatforms.com) |

Use the production base URL with [GET /health](https://gateway-gateway.hostforgeplatforms.com/health), [GET /discovery](https://gateway-gateway.hostforgeplatforms.com/discovery), `POST /oauth/token` and the gateway paths below. Use HTTPS on the public URL without appending the container port or local port. Keep client credentials on the backend.

The gateway URL tells clients where to send requests. The JWT issuer is a separate setting. Providers must verify the exact configured `GATEWAY_ISSUER` value. The code defaults to `https://api.greatsolomonmpservices.com`. Confirm the deployed issuer with the gateway owner before configuring a provider.

Provider teams can copy `gateway/TEAM_INTEGRATION_PROMPT.md` from the shared `ismers-api-documentation-team01-team10` repository. Its `gateway/README.md` contains the team directory, upstream paths, filters, limits and error contract.

## Route inventory

- `GET /health` checks the process. `GET /discovery` reports public and protected routes, subsystem status and per-route contracts. Neither endpoint opens a database connection.
- `GET /v1/metrics/catalog` forwards the public BIAS metric catalog with an optional `domain` filter. Call it without credentials. The gateway forwards no bearer token. Keep this public exception out of team route request JSON.
- `POST /oauth/token` authenticates service clients. All routes in the following table require a gateway-issued bearer token.

| Gateway method and path | Audience | Required scope |
| --- | --- | --- |
| `GET /v1/core2/integrations/bi/workforce-summary` | `core2` | `core2:workforce-summary:read` |
| `GET /v1/core2/integrations/bi/attendance-summary` | `core2` | `core2:attendance-summary:read` |
| `GET /v1/bias/summary`, `/v1/bias/kpis`, `/v1/bias/kpis/history` | `bias` | `bias:analytics:read` |
| `GET /v1/bias/forecasts`, `/v1/bias/alerts`, `/v1/bias/reports/statutory` | `bias` | `bias:analytics:read` |
| `POST /v1/bias/ingest`, `/v1/bias/ingest/batch` | `bias` | `bias:ingest:write` |

[config/routes.php](config/routes.php) defines the exact methods, destinations, scopes and query keys used for discovery, authorization and forwarding. [config/subsystems.php](config/subsystems.php) lists all ten providers. Only Core2 and BIAS have active inbound routes. A team with staged inbound routes can still receive approved credentials to call an active provider.

## Local setup

1. Copy `.env.example` to `.env` on first setup. Set distinct database passwords and verify the local upstream URLs. The example assumes Compose. For Herd, set `APP_URL=http://ismers-api-gateway.test`, the native database host and port, and readable key paths. The HTTP entry point and client CLI load missing values from `.env` only when `DB_NAME` or `DB_USER` is absent from the process environment. Existing environment values take precedence.
2. Create the signing keys once if they do not exist. Run these commands on a machine with OpenSSL.

   ```powershell
   New-Item -ItemType Directory -Force secrets | Out-Null
   if ((Test-Path secrets/gateway-jwt-private.pem) -or (Test-Path secrets/gateway-jwt-public.pem)) {
       throw "Use the existing key pair or arrange a coordinated rotation."
   }
   openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:3072 -out secrets/gateway-jwt-private.pem
   openssl pkey -in secrets/gateway-jwt-private.pem -pubout -out secrets/gateway-jwt-public.pem
   ```

3. Mount only the public key in each provider. Set the exact same issuer on the gateway and providers. The default is `https://api.greatsolomonmpservices.com` even when the local gateway uses HTTP. Use separate key pairs for local and production.
4. Check discovery for the runtime you use. For Herd, skip the Compose command and set `$gateway = 'http://ismers-api-gateway.test'`. For Compose, adjust the example port if you override `GATEWAY_PORT`.

   ```powershell
   docker compose up -d --build
   $gateway = 'http://ismers-api-gateway.test:8080'
   Invoke-RestMethod "$gateway/health"
   (Invoke-RestMethod "$gateway/discovery").contracts
   ```

   The first Compose database initialization loads [database/schema.sql](database/schema.sql). A successful health check alone does not establish token issuance or provider connectivity.

5. Provision an approved client once. This example grants BIAS access to both Core2 aggregates. Run it in a private terminal. Store the one-time secret immediately in the client backend's secret store. Never copy it into a team prompt or commit it.

   ```powershell
   docker compose exec gateway php bin/gateway-client.php create bias-core2-reader core2 'core2:workforce-summary:read,core2:attendance-summary:read'
   ```

6. Configure the BIAS server as the client with the gateway base URL, ID and secret. Use one scope per source. Core2 validates the forwarded token with `HRIS_GATEWAY_JWT_PUBLIC_KEY_FILE` and `HRIS_GATEWAY_JWT_ISSUER`. Use `limit` from 1 to 100 and follow every `next_cursor`. Attendance accepts up to 90 days inclusive per window.

### Local upstream routing

Compose maps `core2.test` and `ismers-bi.test` to the host. Verify that the configured names match the services on your machine. The only HTTP exception is `APP_ENV=local` with the Core2 destination at `core2.test`. Herd uses `/api/index.php?route=...` for Core2. The gateway adds filters to that fixed route. Production uses the clean `/api/v1/integration/bi/...` paths.

BIAS uses `https://ismers-bi.test` in the local example. The PHP runtime making the request must trust the local certificate issuer, including inside a container. Set PHP's `curl.cainfo` or install the development CA in the test runtime if needed. Keep certificate and hostname verification enabled. Check existing environment files before testing so local tokens and writes stay in the test environment.

## JWT key configuration

| Gateway runtime | Configuration |
| --- | --- |
| File keys | Set `GATEWAY_JWT_PRIVATE_KEY_FILE` and `GATEWAY_JWT_PUBLIC_KEY_FILE` to readable paths. Leave both inline PEM variables unset or empty. Compose mounts the files under `/run/secrets/`. |
| Inline keys | Inject both `GATEWAY_JWT_PRIVATE_KEY_PEM` and `GATEWAY_JWT_PUBLIC_KEY_PEM` as complete PEM values through the runtime secret store. The gateway checks for a matching RSA pair of at least 2048 bits. |

If either inline variable has a value, [TokenService](src/TokenService.php) requires the complete inline pair. A partial or invalid pair prevents signing and verification even when valid files exist. The supplied Compose configuration uses file mounts and does not pass inline PEM variables. Providers receive only the public key and issuer. Keep private keys and secret values out of documentation, logs and Git.

## Rate limits

[RateLimiter](src/RateLimiter.php) is enabled by default. Configure these values in the gateway process. The supplied Compose service does not pass through `RATE_LIMIT_*` settings from the host `.env`.

| Traffic | Maximum | Window in seconds | Counter |
| --- | --- | --- | --- |
| Token attempts | `RATE_LIMIT_TOKEN_MAX=30` | `RATE_LIMIT_TOKEN_WINDOW=60` | Source IP, before grant validation |
| Protected calls | `RATE_LIMIT_API_MAX=120` | `RATE_LIMIT_API_WINDOW=60` | Verified client ID (`sub`) across routes |
| Public GETs | Same API maximum | Same API window | Source IP, separate from token attempts |

Health, discovery and preflight are exempt. Check `RATE_LIMIT_ENABLED` and ensure the worker can write to `RATE_LIMIT_STORAGE_DIR` (default `ismers-gateway-ratelimit` under the system temp directory). Counters are file-based. Independent filesystems have separate counters. Leave `RATE_LIMIT_TRUST_PROXY` off unless a trusted proxy controls the first `X-Forwarded-For` address.

The gateway reports `X-RateLimit-Limit`, `X-RateLimit-Remaining` and `X-RateLimit-Reset` (Unix timestamp) on limit checks. On `429 rate_limit_exceeded`, respect `Retry-After` in seconds. Provider 429 responses can lack that header. Use bounded backoff for safe retries and avoid automatic replays of writes.

## Service client administration

```text
php bin/gateway-client.php create <client-id> <audience[,audience]> <scope[,scope]>
php bin/gateway-client.php rotate <client-id>
php bin/gateway-client.php revoke <client-id>
```

Use `docker compose exec gateway` before each command for Compose. Creation requires active scopes for each requested destination. The client sends a form-encoded `POST /oauth/token` with `grant_type=client_credentials`, `client_id`, `client_secret`, `audience` and `scope`. Only registered scopes for that audience and client can be issued. Access tokens default to 600 seconds and are capped at 900. Rotation and revocation affect future issuance. Previously issued tokens expire normally.

## Route access

The fixed PHP registry defaults to `access = protected` and requires an audience-prefixed scope. Discovery includes `access` per contract. Only a maintainer can register a public GET after the data owner and maintainer approve its exact paths, fields and filters. Set `'access' => 'public', 'scope' => null` explicitly. Public requests share a per-IP limit. They carry no forwarded credentials or source module header. Staging still applies.

Review provider tests for publication filters, pagination and an explicit field list. Successful JSON passes through unchanged. Keep management endpoints protected. The catalog remains the only registered public business route. Core1 jobs are an example in the shared docs and remain unregistered.

## Register a provider

1. Use the shared `gateway/GATEWAY_MAINTAINER_PROMPT.md` to review the provider's handoff and proposed `teamNN/gateway-routes.json`. Compare the exact method and path against the registry even if no request file exists. Never import submissions at runtime or infer removal from absence. Check approved client IDs, minimum fields, limits and direct-provider authorization tests. Keep an unverified provider staged.
2. Configure the server-side `<AUDIENCE>_API_BASE_URL` and verify its certificate. Never accept a target URL, host or route override from a client.
3. In an isolated test environment add the approved entry to [config/routes.php](config/routes.php). Include the exact method and path, provider audience, provider-prefixed scope, fixed upstream path and query allowlist. Use the Core2 entries as examples. Follow the access rules below. The current transport supports GET and JSON POST. Review other methods and headers separately.
4. Activation and grants require separate approval outside the route review. Enable the reviewed provider in [config/subsystems.php](config/subsystems.php) only after confirming the protection of **every** registered route for that provider. Both `enabled=true` and `requires_owner_security=false` are required. Provision only approved test grants.
5. Update the route tests, shared gateway contract and team documentation. Confirm discovery, token issuance, valid requests, rejected requests, pagination, field minimization and the consuming feature. Record the evidence before production rollout.
6. To roll back a single operation, remove its mapping and revoke affected grants. To disable an entire provider, stage the host again. Review any unexpired tokens with the provider owner.

## Verification and deployment

Run `composer install` and `composer test` locally with development dependencies. The tests use fixture keys, stubbed HTTP calls and a stubbed client lookup. Keep fixtures out of runtime configuration.

Use [.env.production.example](.env.production.example) as the deployment reference and supply real secrets through the deployment secret store. Terminate TLS at the reverse proxy and preserve the Authorization header. Browser origins are exact matches. Server-to-server clients do not require CORS.

Provider 4xx statuses remain 4xx, with reviewed error messages or a generic `upstream_rejected`. Redirects, provider 5xx responses, malformed success bodies and connection failures produce 502. Timeouts produce 504. The gateway never follows redirects. Check local PHP cURL trust and provider reachability before retrying. Avoid automatically replaying writes.
