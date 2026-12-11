<p align="center">
  <a href="https://github.com/4nk41/athelnos-panel">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset=".github/assets/logo-dark-mode.svg">
      <img alt="AthelnOS" src=".github/assets/logo-light-mode.svg" width="72">
    </picture>
  </a>
</p>

<h1 align="center">AthelnOS panel</h1>

<p align="center">One place to run the Linux servers you already own.</p>

<p align="center">
  <a href="https://github.com/4nk41/athelnos-panel/actions/workflows/ci.yml"><img alt="CI" src="https://img.shields.io/github/actions/workflow/status/4nk41/athelnos-panel/ci.yml?branch=main&style=flat-square&label=CI"></a>
  <a href=".github/CODE_OF_CONDUCT.md"><img alt="Contributor Covenant v2.1 adopted" src="https://img.shields.io/badge/Contributor%20Covenant-v2.1%20adopted-ff69b4?style=flat-square"></a>
</p>

<p align="center">
  <a href="https://github.com/4nk41/athelnos-panel"><img alt="The AthelnOS dashboard: machines, services, uptime and average CPU, what needs a look, the busiest machines, security and backups" src=".github/assets/dashboard.png" width="900"></a>
</p>

AthelnOS runs the Linux servers you already own from one place. Connect a VPS from any provider with one command, then deploy apps, sites and databases, watch them, back them up and fix them, without living in a terminal. Your servers stay with your provider, on your account.

This repo is the panel, the web app you and your team work in. Each server runs [athelnosd](https://github.com/4nk41/athelnos-daemon), a small daemon the panel talks to. This is a private fork of the AthelnOS panel.

## What's in it

- **Machines**: connect a server with one command, see CPU, memory and disk, and install updates.
- **Services and projects**: deploy from Git or a template, with domains and HTTPS, and copy a project to a test environment before it goes live.
- **Backups, monitors and logs**: scheduled backups, uptime checks with alerts, status pages, and every service's logs in one place.
- **Workflows**: run steps on a schedule, on a push or by hand, like deploy, check and promote.
- **Teams**: members, roles, two-factor sign-in and an activity log.
- **AI and the API**: an MCP server and an API, so your own tools and assistants can work with your servers.

## Self-hosting

You need a Linux server with Docker, ports 80, 443 and 8443 open, and a domain like `panel.example.com` with an A record pointing at the server. No domain yet? Press Enter when it asks and the panel answers on a name made from the server's IP address; `athelnos-panel domain panel.example.com` moves it to your own later.

Then run the installer from a checkout on the server:

```sh
git clone https://github.com/4nk41/athelnos-panel.git
cd athelnos-panel
sudo bash docker/self-hosted/install.sh
```

It asks for the domain and your email (or pass them: `sudo bash docker/self-hosted/install.sh --domain=panel.example.com --email=you@example.com`), installs Docker if it's missing, runs the image (`ghcr.io/4nk41/athelnos-panel`) and prints a setup code. Open `https://panel.example.com`, enter it, and the installer walks you through email and your first account. `athelnos-panel setup-code` shows the code again if you lose it.

Then connect your servers from Machines › Connect machine. Each one runs [athelnosd](https://github.com/4nk41/athelnos-daemon), the open source daemon, which connects out to your panel on port 8443.

[docs/self-hosting.md](docs/self-hosting.md) covers the rest: building the panel yourself, installing without Docker, upgrades, backups, connecting machines, and the optional anonymous daily ping (and how to leave it off).

## License

AthelnOS is proprietary. See [LICENSE](LICENSE).

This fork builds the panel only. It does not include the upstream commercial edition package. Single sign-on, SCIM and custom roles are free.

## Development

You need PHP 8.4, Composer, Node 22 and npm. SQLite works out of the box.

```sh
composer setup   # install, .env, key, migrate, build
composer dev     # the panel, queue worker, logs and Vite together
```

Workspaces live on subdomains, so set these in `.env` and open `http://athelnos.localhost:8000`:

```dotenv
APP_URL=http://athelnos.localhost:8000
APP_DOMAIN=athelnos.localhost
SESSION_DOMAIN=.athelnos.localhost
```

[CONTRIBUTING.md](.github/CONTRIBUTING.md) has the full setup, the tests and checks CI runs, and how pull requests are reviewed. On Linux, [docker/dev](docker/dev/README.md) runs it all in Docker.

## Help and contributing

- Docs: [docs](docs)
- Questions and ideas: [Discussions](https://github.com/4nk41/athelnos-panel/discussions)
- Bugs: [Issues](https://github.com/4nk41/athelnos-panel/issues/new/choose)

Found a security problem? Please don't open an issue; follow [SECURITY.md](.github/SECURITY.md).

Before you open a pull request, read [CONTRIBUTING.md](.github/CONTRIBUTING.md). This is a private fork; external pull requests are not accepted.
