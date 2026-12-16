# Custom domains

Give a workspace a memorable address for its dashboard and public status pages. Custom domains replace the workspace's AthelnOS subdomain in the browser; the API and MCP server keep their canonical addresses.

## Before you start

Open **Settings › Domains** in the workspace. Custom domains are available when the install or plan allows them:

- On a self-hosted install, the **License** page explains how to switch to the official image and add a key.
- On a hosted workspace, custom domains come with the **Scale** plan.

You need permission to manage workspace settings to connect or disconnect a domain.

## Connect a domain

1. Choose **Connect** and pick **Dashboard** or **Status page**.
2. For a dashboard, enter a subdomain such as `ops.example.com`.
3. For a status page, enter its own subdomain, or choose a path such as `status` on a dashboard domain that is already connected.
4. At your DNS provider, create the record shown on the page. Usually this is a `CNAME` to the target host displayed by AthelnOS.
5. Leave the page open or click **Check now**. AthelnOS keeps checking pending domains and moves the domain to active once DNS is in place.

Use a subdomain you control, such as `ops.example.com` or `status.example.com`. Root domains such as `example.com` are not supported. During direct, non-Cloudflare setup, a subdomain can point with a `CNAME` or with an `A` record to the same address; the panel obtains the TLS certificate the first time the domain is visited.

When Cloudflare is managing certificates, a proxied (orange cloud) `CNAME` and a DNS-only record both work. When the panel issues certificates directly, allow the DNS change to settle before expecting HTTPS to complete.

## What happens after verification

- The dashboard opens at the connected domain for that workspace. AthelnOS keeps the workspace slug on its own domain working for links and redirects.
- The API and MCP endpoints stay on the canonical panel address and are not moved by a dashboard custom domain.
- A status page can use its own subdomain or a path on the dashboard domain. Paths such as `status` must not collide with paths AthelnOS reserves for the dashboard, API, MCP, login, settings and similar routes.
- A private status page stays private to workspace members. Visitors see that it is private and are offered sign-in instead of the page content.

The page checks DNS and certificate state by itself and shows any DNS or certificate error next to the row. Click **Check now** after fixing a record.

## Disconnect a domain

Choose **Disconnect** and confirm. The workspace immediately falls back to its AthelnOS subdomain, and the custom address stops serving that workspace. You can connect the same domain again later.

## Related documentation

- [Domains and HTTPS](/docs/guides/domains-and-https) — how workspace domains, certificates and app domains fit together.
- [Self-hosting AthelnOS](/docs/guides/self-hosting) — panel domain, TLS and reverse proxy configuration.
