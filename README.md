# ISMERS API Gateway

PHP 8.2+ gateway for approved service-to-service requests. The Docker image uses PHP 8.4. See the [container deployment guide](docker/README.md) for build checks and runtime configuration.

| Environment | Gateway base URL |
| --- | --- |
| Local Herd / Compose | `http://ismers-api-gateway.test:8080` |
| Production on HostForge | [https://gateway-gateway.hostforgeplatforms.com](https://gateway-gateway.hostforgeplatforms.com) |

Use the production base URL with [GET /health](https://gateway-gateway.hostforgeplatforms.com/health), [GET /discovery](https://gateway-gateway.hostforgeplatforms.com/discovery), `POST /oauth/token` and the gateway paths below. Use HTTPS on the public URL without appending the container port or local port. Keep client credentials on the backend.

The gateway URL tells clients where to send requests. The JWT issuer is a separate setting. Providers must verify the exact configured `GATEWAY_ISSUER` value. The code defaults to `https://api.greatsolomonmpservices.com`. Confirm the deployed issuer with the gateway owner before configuring a provider.

## Current routes

Public: GET /health, GET /discovery, and GET /v1/metrics/catalog.

Protected routes require a short-lived RS256 bearer token issued by POST /oauth/token:

| Gateway route | Audience | Scope | Upstream |
| --- | --- | --- | --- |
| GET /v1/core2/integrations/bi/workforce-summary | core2 | core2:workforce-summary:read | Core2 aggregate workforce feed |
| GET /v1/core2/integrations/bi/attendance-summary | core2 | core2:attendance-summary:read | Core2 aggregate attendance feed |
| GET /v1/bias/summary, /kpis, /kpis/history, /forecasts, /alerts, /reports/statutory | bias | bias:analytics:read | BI analytics API |
| POST /v1/bias/ingest, /ingest/batch | bias | bias:ingest:write | BI ingestion API |

The configured subsystem hosts are core1, core2, edcb, core4, fm, scim, ftm, fam, bias, and crm under greatsolomonmpservices.com. Core1 is staged until its owner validates gateway tokens or restricts direct ingress. The seven other undocumented routes remain staged.

## Local setup

1. Copy .env.example to .env, set strong distinct database passwords, and create the two RSA key files listed there. Local Compose publishes the gateway at `http://ismers-api-gateway.test:8080` and resolves Core2’s Herd host `core2.test` through the host gateway. The local HTTP upstream is accepted only when `APP_ENV=local` and only for Core2 at `core2.test`. In PowerShell, use:

   ~~~powershell
   New-Item -ItemType Directory -Force secrets | Out-Null
   openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:3072 -out secrets/gateway-jwt-private.pem
   openssl pkey -in secrets/gateway-jwt-private.pem -pubout -out secrets/gateway-jwt-public.pem
   ~~~

   Keep the private key outside version control and mount the matching public key in Core2 and BI.
2. Run docker compose up -d --build. MySQL creates the gateway client table on first initialization.
3. Create a service client inside the container, for example:

   ~~~powershell
   docker compose exec gateway php bin/gateway-client.php create bias-core2-reader core2 core2:workforce-summary:read,core2:attendance-summary:read
   ~~~

4. Copy the one-time client secret into BI’s encrypted API credential field. Configure each BI source with its gateway endpoint, client ID, client secret, and the matching scope.

Client commands:

~~~powershell
docker compose exec gateway php bin/gateway-client.php create <client-id> <audience[,audience]> <scope[,scope]>
docker compose exec gateway php bin/gateway-client.php rotate <client-id>
docker compose exec gateway php bin/gateway-client.php revoke <client-id>
~~~

Access tokens last ten minutes by default and can be configured up to fifteen minutes. Revoking a client stops new issuance; already issued tokens expire within that limit.

## Deployment notes

- Copy `.env.production.example` to the deployment environment file and supply real secrets through the deployment secret store. It lists all ten production subsystem URLs; staged routes remain disabled until their owners meet the security requirements.
- Terminate HTTPS at HostForge and forward requests to the gateway container on port 80. Use `GET /health` for the hosting probe.
- Put the gateway signing private key in the host’s secret store. Configure Core2 and BI with only the public key and issuer URL.
- Keep upstream URLs fixed in environment configuration. Proxy routes are an explicit allowlist and redirects are disabled.
- CORS is an exact-origin browser policy. The BI server-to-server connector does not rely on CORS.
- No business route should be enabled until its subsystem validates gateway tokens itself or its ingress is restricted to the gateway.
