# AthelnOS API

The AthelnOS REST API gives your scripts and tools the same workspace actions as the dashboard and MCP. It is scoped to one workspace and is served under `/api/v1`.

## Create a key

Open **Settings › API** and create a key for yourself:

- **Read** lets the key see machines, services, monitors, status pages, workflows, backups, logs, team members and recent activity. It needs no extra workspace permission.
- **Write** lets the key make changes your role allows, such as deploys, service actions, monitor changes and settings updates.
- **Run commands** also lets the key run shell commands inside managed containers. The owner of the key must have two-factor authentication enabled, and the console must be unlocked.

Each user can keep up to 20 active API keys in a workspace. Copy the secret when it is shown: AthelnOS stores only its prefix, so it cannot be shown again. Revoke a key from the same page when it is no longer needed; revocation takes effect immediately.

## Authenticate requests

Send the key as a bearer token:

```http
Authorization: Bearer YOUR_API_KEY
```

The base URL is your panel URL followed by `/api/v1`. The workspace comes from the key, so you do not pass a workspace id or slug. Keys are bound to one workspace and cannot be used against another workspace.

Keys use scopes `workspace:read`, `workspace:write` and `workspace:commands`. A key created with write access includes read access; command access requires write access. A key never grants more than the role of the person who created it.

## Discover endpoints

Fetch the OpenAPI 3.1 document from:

```http
GET /api/v1/openapi.json
```

The response lists the routes enabled on your install, their parameters, scopes and descriptions. The human-readable endpoint list is in the [API reference](/docs/reference/api-reference).

Useful starting points:

```http
GET /api/v1/workspace
GET /api/v1/machines
GET /api/v1/monitors
GET /api/v1/deploys
```

The same checks run for every request. Requests against a real workspace can change machines, so test destructive calls carefully and keep keys out of source control.

## Responses and errors

Successful calls return JSON with the result under `data`:

```json
{
    "data": {}
}
```

Errors use an `error` object with a stable `type` and a plain-language `message`. Common HTTP statuses are:

| Status | Meaning                                                                           |
| ------ | --------------------------------------------------------------------------------- |
| `401`  | No API key, or the key is invalid or revoked.                                     |
| `403`  | The key's access or its owner's workspace role does not allow the action.         |
| `404`  | The resource does not exist in this workspace.                                    |
| `422`  | The arguments are invalid or the action cannot run yet. The message explains why. |
| `429`  | Too many requests this minute. Use `Retry-After` before retrying.                 |

Rate limits are configurable per workspace and shown on the Settings › API page. Do not retry destructive requests blindly after a timeout; check the result first.

## Related documentation

- [API reference](/docs/reference/api-reference) — endpoint list grouped by area.
- [Connect an AI app](/docs/guides/ai-apps) — MCP and OAuth for interactive AI clients.
- [Self-hosting AthelnOS](/docs/guides/self-hosting) — panel configuration and upgrades.
