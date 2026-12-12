<p align="center">
  <img alt="" src="./.github/assets/athelnos-mark.svg" width="56" height="56">
</p>

<h1 align="center">AthelnOS Panel</h1>

<p align="center"><strong>Your Linux fleet, one self-hosted control plane.</strong></p>

<p align="center">
  Deploy apps, monitor services, and manage backups without moving your servers.
</p>

<p align="center">
  <a href="#self-hosting">Self-hosting</a> ·
  <a href="./docs">Documentation</a> ·
  <a href="#local-development">Development</a> ·
  <a href="https://github.com/4nk41/athelnos-panel/actions/workflows/ci.yml">CI runs</a>
</p>

<p align="center">
  <a href="./.github/assets/dashboard.png"><img alt="Demo dashboard showing fleet health, alerts, CPU, security updates, and backups" src="./.github/assets/dashboard.png" width="960"></a>
  <br><sub>Simulated fleet data · <a href="./.github/assets/dashboard.png">Open the full-resolution screenshot</a></sub>
</p>

## What you can do

- **Manage your fleet.** Connect Linux servers, group them by location, and track CPU, memory, disk usage, and updates.
- **Deploy and automate.** Deploy services from Git or a template, attach domains with HTTPS, and run workflows on a schedule, on a push, or by hand.
- **Monitor and recover.** Set up uptime checks, incident alerts, status pages, scheduled backups, and service logs.
- **Give teams the right access.** Use separate workspaces, custom roles, SSO, SCIM, two-factor sign-in, and audit logs.
- **Connect your tools.** Use the API or MCP server to work with your fleet from your own tools.

This private repository contains the panel your team uses. Every managed server runs [athelnosd](https://github.com/4nk41/athelnos-daemon), which connects out to your panel. Your servers stay with your provider, on your account.

## Self-hosting

Use a Linux server with ports `80` and `443` for the panel and `8443` for the gateway. Point a domain such as `panel.example.com` at it, or see the [options for running without a domain](docs/self-hosting.md#without-a-domain). The installer uses a private GHCR image by default, so you'll need access to it or a [local image build](docs/self-hosting.md#building-the-panel-yourself).

From a checkout on the server:

```sh
git clone https://github.com/4nk41/athelnos-panel.git
cd athelnos-panel
sudo bash docker/self-hosted/install.sh
```

1. Follow the prompts and note the setup code. You can show it again with `athelnos-panel setup-code`.
2. Open the panel in your browser, enter the code, and finish creating your account.
3. Go to **Machines → Connect machine** to enroll your first server.

The [self-hosting guide](docs/self-hosting.md) covers manual installs, upgrades, backups, and telemetry, which is off by default.

## Local development

You need PHP 8.4, Composer, Node 22 and npm. SQLite works out of the box.

```sh
composer setup   # install, .env, key, migrate, build
composer dev     # the panel, queue worker, logs and Vite together
```

To use `http://athelnos.localhost:8000`, set:

```dotenv
APP_URL=http://athelnos.localhost:8000
APP_DOMAIN=athelnos.localhost
SESSION_DOMAIN=.athelnos.localhost
```

[CONTRIBUTING.md](.github/CONTRIBUTING.md) has the full setup, the tests and checks CI runs, and how pull requests are reviewed. On Linux, [docker/dev](docker/dev/README.md) runs it all in Docker.

## Help and contributing

- [Discussions](https://github.com/4nk41/athelnos-panel/discussions) for questions and ideas; [Issues](https://github.com/4nk41/athelnos-panel/issues/new/choose) for bugs.
- [Security policy](.github/SECURITY.md) for private vulnerability reports.
- [Contributing guide](.github/CONTRIBUTING.md) and [Code of Conduct](.github/CODE_OF_CONDUCT.md). External pull requests are not accepted.

## License

AthelnOS is proprietary. See [LICENSE](LICENSE).
