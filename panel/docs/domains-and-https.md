# Domains and HTTPS

AthelnOS uses a few distinct kinds of domain names. Keeping them straight makes DNS changes and certificate troubleshooting much easier.

## Panel address

The panel itself is served from the address configured as the application URL, for example `https://panel.example.com`. Sign-in, account settings, the REST API (`/api/v1`) and the MCP endpoints use this address. Set it once when installing or self-hosting; links, OAuth metadata and API base URLs are generated from it.

## Workspace addresses

Each workspace normally has a slug address on the panel domain, such as `https://panel.example.com/homelab`. The workspace slug is used in dashboard links, API paths, MCP server paths and status pages when no custom domain is connected.

## Custom workspace domains

A workspace can connect its own subdomain for the dashboard or a public status page from **Settings › Domains**. DNS points the subdomain at the target host shown by AthelnOS:

- With Cloudflare certificate management, create the `CNAME` shown on the Domains page. Proxy (orange cloud) and DNS-only records both work.
- On a self-hosted panel managing certificates directly, point the subdomain with the `CNAME` target from the page or an `A` record to the same host, and allow the panel to obtain the certificate on the first visit. Root domains such as `example.com` are not supported; use a subdomain such as `ops.example.com`.

AthelnOS verifies DNS and certificate state continuously and shows errors on the Domains page; use **Check now** after changing a record. A dashboard custom domain moves the workspace dashboard to that host for that workspace, while the canonical panel address keeps working for links, API and MCP. Status pages can use their own subdomain or a path such as `status` on a connected dashboard domain, avoiding paths reserved by the dashboard.

## App and site domains

Domains for applications deployed to machines are configured with the deploy or app's domain settings and checked separately from workspace custom domains. Point the app domain at the machine address using your DNS provider and let the app's proxy or the machine's deployment configuration obtain HTTPS. The dashboard's domain check does not manage app certificates.

## Troubleshooting HTTPS

- If a custom workspace domain stays pending, check that the DNS record name and target match the Domains page exactly and that no conflicting record exists.
- If a certificate fails in direct mode, confirm the domain resolves to the panel's public address and that ports 80 and 443 reach the panel's TLS listener.
- If sign-in or OAuth redirects to the wrong host, confirm the panel application URL uses the HTTPS address you expect and restart the panel services after changing environment configuration.
- If a status page path collides with a reserved route, choose a different subdomain or path such as `status`.

## Related documentation

- [Custom domains](/docs/guides/custom-domains) — connect and disconnect workspace and status-page domains.
- [Self-hosting AthelnOS](/docs/guides/self-hosting) — panel installation, domain, TLS and upgrades.
