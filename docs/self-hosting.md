# Self-hosting AthelnOS

You can run the AthelnOS panel on your own server, with Docker. It's the same panel as serveros.com, without the billing: every workspace on your install is active, with no plan, trial or card. You pay for the server; AthelnOS costs nothing.

## Editions

|                                                 | What's in it                                                                                  | License                                                                                                                  |
| ----------------------------------------------- | --------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------ |
| The official image (`ghcr.io/serveroshq/panel`) | The open source panel, plus the paid features in the commercial `serveroshq/panel-ee` package | The panel is AGPL-3.0; panel-ee is under its own commercial license and runs as the free edition until you add a license |
| Built from source (`serveroshq/panel`)          | The community edition: the open source panel only, with no paid code                          | AGPL-3.0                                                                                                                 |

The install script uses the official image. Without a license key it works exactly like the community edition: the same features and limits. Single sign-on, SCIM and custom roles are free. The paid features (your own domains, your own log storage and one status page for all your machines) turn on when you paste a key in Settings › License. There's nothing to reinstall or download.

Built from source, Settings › License says it's the community edition and how to switch: set `ATHELNOS_IMAGE=ghcr.io/serveroshq/panel:latest` in `/opt/athelnos/.env` (or run the install script again with `--image=ghcr.io/serveroshq/panel`), then `athelnos-panel upgrade` (it backs up first; `docker compose pull && docker compose up -d` in `/opt/athelnos` does the same without the backup). Your data stays. Then paste the key in the same place.

## What you need

- A Linux server you can reach from the internet, with 2 CPUs, 4 GB of memory and 20 GB of disk to start with. Any distribution Docker runs on is fine.
- A domain for the panel, like `panel.example.com`, and access to its DNS.
- Ports 80 and 443 open (the panel, with free Let's Encrypt certificates) and 8443 (where your machines connect).

On a home network with no public domain, see [On a home network without a domain](#on-a-home-network-without-a-domain) instead.

The panel answers on the domain, and each workspace at a path on it (`panel.example.com/acme`). So before you install, add one DNS record pointing at the server:

| Type | Name                | Value                |
| ---- | ------------------- | -------------------- |
| A    | `panel.example.com` | the server's address |

(Add an AAAA record too if the server has IPv6.) That one record is all it needs: there's no wildcard record to add. The certificate is made the first time someone visits, so there's nothing to set up for it.

No domain yet? Install without one (below) and the panel answers on a name made from the server's IP address, like `203-0-113-10.sslip.io`, until you [give it your own](#without-a-domain). To open workspaces on a different name, see [Workspace addresses](#workspace-addresses).

## Installing

Installing has two parts: putting AthelnOS on the server, then setting it up in your browser with the web installer. Until it's set up, every page of the panel opens the installer, and the installer asks first for a **setup code**: a one-time code only someone who can get into the server can see. Once you finish, the installer is gone for good and the code stops working.

### With your AI app

AthelnOS has an MCP server for installing it, at `https://serveros.com/mcp`, with no account. Add it to Claude Code (or any app that takes a remote MCP server):

```sh
claude mcp add --transport http athelnos https://serveros.com/mcp
```

Then ask: "Install AthelnOS on my server." It asks where (a server you reach over SSH, the server you're on, or this computer to try it), the domain and an email, checks the server, your DNS and your firewall from the internet, shows you the install command before it runs it, and checks the panel answers afterwards. Your AI app runs the commands over your own SSH access; passwords and tokens never go through the chat.

### With Docker (recommended)

On the server:

```sh
curl -fsSL https://serveros.com/panel.sh | sudo bash
```

That runs the official image. It asks for the panel's domain and your email; to give them up front, end the command with `sudo bash -s -- --domain=panel.example.com --email=you@example.com`. To read the script first, it's [docker/self-hosted/install.sh](../docker/self-hosted/install.sh); it does the same from a checkout (`sudo bash docker/self-hosted/install.sh --domain=… --email=…`).

To run the community edition instead, build it on the server (see [Building the community edition yourself](#building-the-community-edition-yourself)) and point the script at it with `--image` and `--version` (any name and tag you built it as). The build needs a clean export of the daemon repository as the named `daemon` build context; the full recipe is below. In short:

```sh
# Run from the fork's panel checkout, with ../daemon at the intended release.
daemon_tree="$(mktemp -d)"
git -C ../daemon archive --format=tar HEAD | tar -x -C "$daemon_tree"
docker buildx build --build-context daemon="$daemon_tree" \
  --build-arg APP_URL=https://panel.example.com \
  --build-arg APP_DOMAIN=panel.example.com \
  -f docker/self-hosted/Dockerfile -t athelnos/panel:dev .
rm -rf "$daemon_tree"
sudo bash docker/self-hosted/install.sh --domain=panel.example.com --email=you@example.com --image=athelnos/panel --version=dev
```

#### Without a domain

Press Enter when the script asks for the domain, or give it the server's IP address (`--domain=203.0.113.10`). Run where nobody can be asked, like a server template's first boot, it does the same by itself and needs no email. The panel then answers on a name made from the server's address, like `https://203-0-113-10.sslip.io`. [sslip.io](https://sslip.io) is a free service that points such a name at the address in it, so there's no DNS to set up. The certificate still comes from Let's Encrypt, which limits how many it gives out for sslip.io names each week across everyone who uses them, so now and then it takes a while to arrive.

When you have a domain, add an A record for it pointing at the server, then run:

```sh
athelnos-panel domain panel.example.com you@example.com
```

It restarts the panel on the new name and makes the gateway a certificate for it. Everyone signs in again at the new address. Do it before you connect machines if you can: a machine connected on the old name may need connecting again from Machines › Connect machine.

To see whether a server is ready first, without changing anything: `curl -fsSL https://serveros.com/panel.sh | bash -s -- --check`. It prints the system, memory, disk, Docker, which of ports 80, 443 and 8443 are taken, and the server's public address.

The script installs Docker if it isn't there, writes the settings to `/opt/athelnos/.env` (with new keys and passwords), starts AthelnOS and waits for it to answer. It takes a few minutes the first time. Its last lines show the setup code.

Then open `https://panel.example.com`, enter the code, and go through the steps:

1. **Server check.** Docker has everything, so it's all green.
2. **Database.** The install brings its own PostgreSQL, already set up, so this one is done for you.
3. **Address.** Set by the install (`--domain`). The installer checks that it points at the server.
4. **Email.** Your SMTP server, with a test email before it's saved. You can skip it and come back to it later in `/opt/athelnos/.env` (see [Email](#email)).
5. **Your account and first workspace.** You're the owner of the install. Your account doesn't need its email checked, so you can sign in before email is set up.
6. **Finish.** You land in your workspace, on a short welcome: what you run, what your machines collect, and the command to connect your first one. There's no plan step.

#### Setting it up from a script

A server template, or anything else that installs AthelnOS with nobody at a browser, can do the web installer's part with one command once the install script has finished:

```sh
printf '%s' "$PASSWORD" | athelnos-panel artisan install:owner --email=you@example.com --name="Your Name"
```

It makes the owner's account and their first workspace (named after them, or `--workspace="Acme"`), and the install is set up: the address sends people to sign in, not to the installer. Email stays as `.env` has it, so set it up there (see [Email](#email)) or later.

The password is read from standard input, so it never shows in the process list. One line ending at its end is dropped, so `echo` works too. It's held to the same rules as the panel's own forms: 12 to 128 characters, with upper and lower case letters, a number and a symbol, and not one found in a known data leak.

What it exits with tells a script what happened:

| Exit | Meaning                                                                                |
| ---- | -------------------------------------------------------------------------------------- |
| `0`  | The owner and workspace are made.                                                      |
| `1`  | Something else is wrong, like a missing or bad `--email` or `--name`. Nothing is made. |
| `2`  | The password was refused. The reasons are printed. Nothing is made.                    |
| `3`  | The install is set up already. Nothing changes, so running it twice is safe.           |

To change a password later, without the reset email:

```sh
printf '%s' "$PASSWORD" | athelnos-panel artisan user:password you@example.com
```

Same rules, and `2` when the password is refused (`1` when no account uses that email). The account is signed out everywhere, and two-factor stays as it was. On a plain server both are `php artisan install:owner` and `php artisan user:password`.

### On a plain server

This runs the code you check out, so it's the community edition: the paid features only come with the official image, which runs with Docker.

You'll need PHP 8.4 (with the bcmath, ctype, curl, dom, fileinfo, intl, mbstring, openssl, pdo, tokenizer, xml and zip extensions, and pdo_pgsql for PostgreSQL), Composer, Node 22, a web server (nginx with PHP-FPM, or Caddy) and a database: PostgreSQL is best, MySQL, MariaDB and SQLite work too.

1. Put the code in place and build it, as root or a deploy user, not the web server's user:

    ```sh
    git clone https://github.com/serveroshq/panel.git /var/www/athelnos && cd /var/www/athelnos
    composer install --no-dev --optimize-autoloader
    npm ci && npm run build
    cp .env.example .env
    sed -i 's/^APP_ENV=.*/APP_ENV=production/; s/^APP_DEBUG=.*/APP_DEBUG=false/' .env
    ```

    A checkout is the self-hosted edition unless `.env` says otherwise (`ATHELNOS_EDITION=self-hosted` is the default).

2. Let PHP write `storage`, `bootstrap/cache` and `.env` (the installer saves its settings there):

    ```sh
    chown -R www-data:www-data storage bootstrap/cache .env
    ```

    That's all PHP needs to write. Leave the rest of the code owned by root or the deploy user, so the web server can't change it. Run updates as that user too, as in [Upgrading](#upgrading): `bootstrap/cache` belongs to the web server's user now, so Composer skips its scripts and `php artisan package:discover` runs as `www-data`.

3. Point the web server at `/var/www/athelnos/public`, for `panel.example.com`, with HTTPS. With Caddy:

    ```
    panel.example.com {
        root * /var/www/athelnos/public
        php_fastcgi unix//run/php/php8.4-fpm.sock
        file_server
    }
    ```

    (With nginx, use certbot the same way.)

4. Make an empty database and a user for it, for example on PostgreSQL:

    ```sh
    sudo -u postgres createuser --pwprompt athelnos
    sudo -u postgres createdb --owner=athelnos athelnos
    ```

5. Keep a queue worker running (a systemd service running `php artisan queue:work --tries=3` in `/var/www/athelnos`), and add the scheduler to the web server user's crontab:

    ```
    * * * * * cd /var/www/athelnos && php artisan schedule:run >> /dev/null 2>&1
    ```

6. Get the setup code, as the web server's user:

    ```sh
    sudo -u www-data php artisan install:code
    ```

7. Open `https://panel.example.com`, enter the code and go through the steps. The server check says what's missing, with the fix. In the database step you pick PostgreSQL, MySQL or MariaDB, or SQLite, the installer tries the connection, saves it to `.env` and sets up the tables, with a bar as it goes. The address step saves `APP_URL` and checks it points here. Email and your account are as with Docker.

If there's no `APP_KEY` in `.env`, the installer makes one first. It only ever changes its own settings in `.env` (the database, the address and email), keeping every other line as it was, and leaves the file readable by its owner only. Run `php artisan` as the web server's user from then on.

### Behind a Cloudflare Tunnel

If you'd rather not open ports 80 and 443, the panel can sit behind a [Cloudflare Tunnel](https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/). cloudflared runs next to the panel, carries its traffic from Cloudflare, and Cloudflare does HTTPS.

Machines are the exception. They connect to the gateway with their own certificates, which Cloudflare's proxy can't pass on, so the gateway needs a name of its own that points straight at the server, with port 8443 open to your machines.

1. In Cloudflare, open Networking › Tunnels and create a tunnel with Cloudflared. Copy the token from its install command (the long string after `--token`).
2. Add a DNS record for the gateway, DNS only (grey cloud): an A record for `gateway.example.com` with the server's address.
3. Install with the token and the gateway's name:

    ```sh
    sudo bash docker/self-hosted/install.sh --domain=panel.example.com \
        --tunnel-token=eyJhIjoi... --gateway-host=gateway.example.com
    ```

    There's no `--email` to give: Let's Encrypt isn't used.

4. In the tunnel's Routes, add a published application for `panel.example.com` with the service URL `http://web:80`. Cloudflare adds its DNS record. Check the full hostname before you save: a route on the bare domain takes over whatever that domain serves now.

Then open `https://panel.example.com` and set it up as usual. The address step checks the tunnel and the gateway's name.

The script adds this to `/opt/athelnos/.env`:

| Setting                                                | What it does                                                                            |
| ------------------------------------------------------ | --------------------------------------------------------------------------------------- |
| `ATHELNOS_TUNNEL=cloudflare`                           | Plain HTTP serves the panel, and the visitor's address comes from Cloudflare's headers. |
| `CLOUDFLARE_TUNNEL_TOKEN`                              | The tunnel's token, for the `cloudflared` container.                                    |
| `COMPOSE_PROFILES=tunnel`                              | Starts the `cloudflared` container.                                                     |
| `ATHELNOS_GATEWAY_HOST`                                | Where machines connect, and the name on the gateway's certificate.                      |
| `HTTP_PORT`, `HTTPS_PORT`                              | `127.0.0.1:18080` and `127.0.0.1:18443`: the panel only listens on the server itself.   |
| `CADDY_GLOBAL_OPTIONS=local_certs`, `GATEWAY_PANEL_CA` | The gateway reaches the panel inside Docker with Caddy's own certificate.               |

Three things to know:

- Settings › General shows whether the tunnel is connected, from cloudflared's ready check (`http://cloudflared:20241/ready`; `ATHELNOS_TUNNEL_READY_URL` changes it).
- Workspaces open at a path on the panel's domain (`panel.example.com/acme`), so Cloudflare's free certificate covers them.
- To move an existing install behind a tunnel, run the script again with `--tunnel-token` and `--gateway-host`. Machines connected before then use the old gateway name, so connect them again from Machines › Connect machine.

### Your machines' apps behind a tunnel

A machine can serve its apps through a Cloudflare Tunnel too, so it needs no open ports for them. Open the machine's Settings, find Cloudflare Tunnel, and paste a tunnel's token (or its whole install command). AthelnOS installs cloudflared on the machine from Cloudflare's package repository and runs it as the `athelnos-tunnel` service, with the token kept root-only in `/etc/athelnos/tunnel.env`. The panel doesn't keep the token once the machine has it.

The machine's proxy then answers each app's domain over plain HTTP, since Cloudflare does HTTPS. In the tunnel's Routes, add a published application for each app's domain, or one wildcard like `*.example.com`, with the service URL `http://localhost:80`. Deploy apps with their domain as usual. Taking the tunnel off stops cloudflared, and the apps get their own certificates again.

This needs the daemon at v0.1.1-pre.37 or later on the machine, with Caddy as its proxy (the default) or nginx.

### On a home network without a domain

A panel on your own network, like a homelab server on `192.168.1.20`, can't get certificates from Let's Encrypt, which checks the name from the internet. It can run on Caddy's own certificates instead:

```sh
curl -fsSL https://serveros.com/panel.sh | sudo bash -s -- --local-certs
```

It needs no email. The panel still needs a name, and the script picks one of these:

- **An sslip.io name**, like `192-168-1-20.sslip.io`, made from the server's address on your network. That's what you get with no `--domain`, or with the address itself (`--domain=192.168.1.20`). [sslip.io](https://sslip.io) points the name at the address in it, with nothing to set up. Some routers turn down DNS answers with a home address in them (DNS rebinding protection): if the name doesn't resolve, allow `sslip.io` in the router's settings.
- **A name on your own DNS**, like `panel.home.arpa`, pointing at the server (in your router or Pi-hole, say). Give it with `--domain=panel.home.arpa`.

Workspaces open at a path on that name, like `https://192-168-1-20.sslip.io/acme`, so one name is all it needs.

Machines need daemon `v0.1.1-pre.43` or newer to connect to a panel like this. The connect command installs the latest, so that only matters for a machine set to stay on an older version.

Connect machines from Machines › Connect machine as usual. The command is longer: it downloads the panel's CA and stops unless it matches the SHA-256 in the command. From then on that CA is the only one trusted for your panel, by the install and by the daemon, which keeps it in `/etc/athelnos/panel-ca.crt`.

Keep the `caddy-data` volume. If it's reset, Caddy makes a new CA, and machines connected before stop getting daemon updates until you connect them again.

Browsers warn about the panel's certificate until you trust its CA. Download it from `https://192-168-1-20.sslip.io/panel-ca.crt` (Firefox offers to trust it straight away) and add it to your computer's trusted certificates.

The script adds this to `/opt/athelnos/.env`:

| Setting                                  | What it does                                     |
| ---------------------------------------- | ------------------------------------------------ |
| `CADDY_GLOBAL_OPTIONS=local_certs`       | Caddy makes the panel's certificates itself.     |
| `GATEWAY_PANEL_CA=/gateway/panel-ca.crt` | The gateway checks the panel against Caddy's CA. |
| `DAEMON_PANEL_CA=/gateway/panel-ca.crt`  | The install command pins that CA on machines.    |

### Getting the code again

The code is the same until you finish. To see it again:

```sh
athelnos-panel setup-code                   # Docker
sudo -u www-data php artisan install:code   # a plain server, in the panel's folder
```

The web container's log shows it too, each time it starts (`athelnos-panel logs web`). `--new` makes a new code, and anyone who had entered the old one has to enter the new one. Five wrong codes from one address and it waits ten minutes before trying again.

The code is kept in `storage/app/private/install`, as a hash to check against and a copy encrypted with `APP_KEY` so the commands above can show it. Whether the install is set up is kept in the database. Finishing deletes the code.

Installs set up before the web installer existed carry on as they are, and an install with accounts already counts as set up.

The panel is invite only once its first account exists: invite your team from Settings › Members, and they sign up with the email the invite went to. To let anyone who can open the panel make an account and their own workspace, as on serveros.com, set `ATHELNOS_SIGN_UPS=open` in `.env`.

## What runs

Everything is in `/opt/athelnos`: `compose.yaml` and `.env`. One image (`ghcr.io/serveroshq/panel`) runs every part of the panel, each in its own container:

| Container   | What it does                                                                    |
| ----------- | ------------------------------------------------------------------------------- |
| `web`       | The panel, and HTTPS for it (Caddy). Runs the database migrations as it starts. |
| `queue`     | Background work: jobs for your machines, emails, alerts.                        |
| `scheduler` | Monitors, backups, workflows, updates and the rest of what runs on a timer.     |
| `gateway`   | Where your machines' daemons connect (port 8443).                               |
| `db`        | PostgreSQL 16.                                                                  |
| `redis`     | Redis, for the cache and the queue.                                             |

The data is in Docker volumes: `athelnos_database` (PostgreSQL), `athelnos_storage` (uploads, and the key your machines' certificates are signed with), `athelnos_redis` and `athelnos_caddy-data` (the HTTPS certificates).

## Connecting machines

The panel and the daemon go together. Each server you manage runs `athelnosd`, the open source AthelnOS daemon ([serveroshq/daemon](https://github.com/serveroshq/daemon), AGPL-3.0), and your install runs the gateway those daemons connect to: the `gateway` container on port 8443, built from the same repository.

`compose.yaml` leaves `DAEMON_INSTALL_READY=false`, so a new install does not offer the install command until you opt in. Set `DAEMON_INSTALL_READY=true` in `/opt/athelnos/.env` with the release source you want, then run `cd /opt/athelnos && docker compose up -d`. The local release-candidate build below compiles the gateway from the exported daemon tree; it does not create a signed daemon release or a local registry.

To connect a server, open Machines › Connect machine and run the command it gives you on that server. The command downloads the daemon from releases.serveros.com, checks it against the release's checksum and AthelnOS's signature before installing it, and connects it to your panel at `panel.example.com:8443`. Each machine needs to reach that port, and your panel's domain on 443. Nothing has to be open on the machine itself: the daemon connects out.

The key the signature is checked with is `DAEMON_RELEASE_PUBKEY`, which the install script sets for you. If you build and publish your own daemon releases, set `DAEMON_RELEASES_URL` and `DAEMON_RELEASE_PUBKEY` to your own. Every hour your panel fetches the newest daemon releases (see [What your install sends](#what-your-install-sends)) so it can offer your machines updates. The [daemon's repository](https://github.com/serveroshq/daemon) has its source, how to build it and how it updates itself.

The panel signs each machine's certificate with its own key, made the first time it starts and kept in storage. **Keep backups of it**: without it, your machines can't reconnect, and have to be connected again.

## Email

Until you set up email, the panel only writes emails to its log (`athelnos-panel logs queue`), so invitations, alerts and password resets don't arrive. Your owner account doesn't need one to get in. The web installer can set it up, with a test email first. Later, add your SMTP server to `/opt/athelnos/.env`:

```sh
MAIL_MAILER=smtp
MAIL_HOST=smtp.example.com
MAIL_PORT=587
MAIL_USERNAME=you@example.com
MAIL_PASSWORD=secret
MAIL_FROM_ADDRESS=athelnos@example.com
MAIL_FROM_NAME=AthelnOS
```

Then apply it:

```sh
cd /opt/athelnos && docker compose up -d
```

Any other setting in `config/` that reads an environment variable can go in `.env` the same way.

## GitHub

Public repositories deploy without any setup. For private repositories, and to deploy when you push, your install needs a GitHub App of its own. The workspace owner sets it up once in **Settings › General › GitHub › Set up GitHub**, and every workspace on the install can use it:

1. Pick a name and whether the app belongs to your account or an organisation (the one that owns your repositories), then click **Create on GitHub**. GitHub opens with the permissions, webhook and return address filled in. Click **Create GitHub App** and you come back to the panel with the app saved.
2. Click **Connect GitHub**, install the app on your account or organisation and choose the repositories AthelnOS may read. GitHub then asks you to authorize AthelnOS, which confirms you manage that account.

If you'd rather make the app yourself, the same page has a step-by-step guide and a form for its App ID, Client ID, client secret, private key and webhook secret. The panel checks them with GitHub before it saves them, and keeps the secrets encrypted in its database.

The app needs Contents and Pull requests set to Read and write, Metadata read-only, Organization permissions → Members set to Read-only, the Push and Pull request events, `https://panel.example.com/github/setup` as its callback URL with **Request user authorization (OAuth) during installation** ticked, and `https://panel.example.com/api/github/webhook` as its webhook URL. GitHub has to reach that webhook URL for deploy on push.

To manage the app in `.env` instead, set `GITHUB_APP_ID`, `GITHUB_APP_SLUG`, `GITHUB_APP_CLIENT_ID`, `GITHUB_APP_CLIENT_SECRET`, `GITHUB_APP_PRIVATE_KEY` (the .pem file's contents, base64 encoded) and `GITHUB_APP_WEBHOOK_SECRET`. Those win over the one saved in Settings.

## What your install sends

Once a day, at a minute picked from its install id, your install sends serveros.com an anonymous ping, so we know how many installs there are and which versions they run. It's a small JSON POST to `https://serveros.com/api/installs/ping`, and this is all of it:

| Field             | What it is                                                                                                                                      |
| ----------------- | ----------------------------------------------------------------------------------------------------------------------------------------------- |
| `install_id`      | A random id (a UUID) made for your install the first time it starts, kept in its database. It isn't made from anything about you or the server. |
| `version`         | The panel's version, like `1.2.0`.                                                                                                              |
| `edition`         | `self-hosted`.                                                                                                                                  |
| `licensed`        | `true` if a workspace on the install has a good AthelnOS Business license, otherwise `false`.                                                   |
| `workspaces`      | How many workspaces there are.                                                                                                                  |
| `users`           | How many people have an account.                                                                                                                |
| `machines`        | How many machines are connected.                                                                                                                |
| `active_machines` | How many of them were seen in the last 7 days.                                                                                                  |

Nothing else: no names, emails, domains, hostnames, IP addresses or workspace names. serveros.com doesn't keep the address the ping comes from, or its headers. If it can't be sent, nothing happens: it gives up after a few seconds, writes a line to the log and tries again the next day.

To see exactly what your install would send, without sending it:

```sh
athelnos-panel artisan install:ping --show
```

`athelnos-panel artisan install:ping` sends it now.

**To turn it off**, add this to `/opt/athelnos/.env`, then `cd /opt/athelnos && docker compose up -d`:

```sh
ATHELNOS_TELEMETRY=false
```

On a plain server, add the same line to the panel's `.env` (and run `php artisan config:cache` again if you cache the config). With it off, nothing is sent, and `install:ping` won't send it either. If you activate a license key, serveros.com's license server still knows that key is in use, since activating and the daily license check-in go there too.

Three other requests aren't part of the ping, and `ATHELNOS_TELEMETRY=false` doesn't stop them, since updates depend on them. None sends anything about your install:

- Every hour the panel asks `https://api.github.com/repos/serveroshq/panel/releases/latest` for the newest AthelnOS release, so Settings › General can say when there's one to update to. `ATHELNOS_UPDATE_FEED_URL` points it somewhere else; set it empty to stop it.
- Every hour the panel connects to its own address over HTTPS to read when its certificate expires, for Settings › General. With fewer than 14 days left it adds a warning to Activity once a day. Behind a Cloudflare Tunnel it skips this, since Cloudflare serves the certificate.

- Every hour the panel asks `https://serveros.com/api/daemon/releases/latest` for the newest daemon release, so it can offer your machines updates. It's a plain GET with the channel and CPU type in the query. `DAEMON_RELEASE_FEED_URL` points it somewhere else; set it empty to stop it, and your machines won't be offered daemon updates.
- Your machines download the daemon from `https://releases.serveros.com` when they connect and when they update. `DAEMON_RELEASES_URL` changes where from.

## Upgrading

```sh
athelnos-panel upgrade
```

That backs up first, pulls the newest image, and restarts on it. The database migrations run as the panel starts. `athelnos-panel upgrade 1.2.0` moves to a version of your choosing (it's kept in `.env` as `ATHELNOS_IMAGE`, so a later `athelnos-panel upgrade` stays on it until you choose another).

You can also update from the panel. When a new release is out, Settings › General and the home page say so, with an Update button. The button shows for the install's first account, in the workspaces it owns; to let someone else update, run `athelnos-panel artisan admin:grant sam@example.com`. Once you click it, the server starts the update within a minute. It runs `athelnos-panel upgrade` for you, so it backs up first, and the panel is unavailable for a minute or two while it restarts. Once it's back, the workspace's machines are sent the newest daemon, unless their machine policy updates them by itself already.

The button needs the updater, which the install's cron runs every minute (`/etc/cron.d/athelnos-panel`, logging to `/var/log/athelnos-panel-update.log`). An install from before the updater gets it the night after its next `athelnos-panel upgrade`, or right away with:

```sh
athelnos-panel upgrade && athelnos-panel schedule
```

Running the install command again brings it up to date too, keeping your settings, but without the backup first.

What's new and what's fixed in each version is in the [release notes](https://github.com/serveroshq/panel/releases).

On a plain server, back up first (below), then in the panel's folder, the code as the user that owns it and `php artisan` as the web server's user:

```sh
git pull
composer install --no-dev --optimize-autoloader --no-scripts
sudo -u www-data rm -f bootstrap/cache/packages.php bootstrap/cache/services.php
sudo -u www-data php artisan package:discover
npm ci && npm run build
sudo -u www-data php artisan migrate --force
sudo -u www-data php artisan optimize:clear
sudo -u www-data php artisan queue:restart
```

## Every night

At 03:17 the install's cron (`/etc/cron.d/athelnos-panel`) runs `athelnos-panel nightly`, which logs to `/var/log/athelnos-panel-nightly.log`. The time can be changed in Settings › General (below). It does two things, each even if the other fails:

- **The gateway's certificate.** Your machines check the gateway against a certificate the panel makes for it, good for a year. Once it has less than 30 days left, a new one is made and the gateway restarts onto it, so machines reconnect within a few seconds. `athelnos-panel gateway-certificate` does just this; the web container also checks as it starts.
- **A backup** (below).

If you run the compose file without the install script, run `athelnos-panel nightly` (or `docker compose exec web athelnos-entrypoint gateway-certificate`, then `docker compose restart gateway` when it prints `issued`) once a day yourself.

## Backups

The install backs up every night at 03:17 into `/opt/athelnos/backups`, keeping the last 14. To change that, open Settings › General and find Backups: back up every day or once a week, at a time of your choice (in the server's time zone), keeping from 1 to 365. It shows for the install's first account and admins (`admin:grant`, above), in the workspaces they own. The updater writes the new time into the cron within a minute; on an install without the updater, it changes after the next backup, or right away with `athelnos-panel schedule`. A weekly backup checks the gateway's certificate weekly too, which is still well before it runs out.

When the panel can't be asked (it's stopped, say), the cron keeps the time it has and backups keep the number it was last given (`ATHELNOS_BACKUP_KEEP` in the cron file). A `athelnos-panel backup` by hand while the panel is stopped removes no old backups.

To make one now:

```sh
athelnos-panel backup
```

Each backup is a folder with three files:

- `database.dump`: the whole database (`pg_dump`, so it's safe while the panel runs).
- `storage.tar.gz`: uploads and the key your machines' certificates are signed with.
- `env`: your `.env`, with `APP_KEY`, which the database's secrets can't be read without.

Copy them somewhere off the server, like any backup. To put one back (it replaces what's there now):

```sh
athelnos-panel restore 20261109-031700
```

If you move to a new server, install there first with the same domain, copy the backup's `env` over `/opt/athelnos/.env`, run `docker compose up -d` in `/opt/athelnos`, then restore.

On a plain server, back up the same three things yourself: the database (`pg_dump` or `mysqldump`, or the SQLite file), the panel's `storage` folder, and its `.env`.

## Day to day

```sh
athelnos-panel status            # what's running
athelnos-panel logs web          # follow one container's logs
athelnos-panel artisan about     # an artisan command in the panel
athelnos-panel restart
```

## When something's wrong

- **The browser says the certificate is wrong, or the page won't load.** Check both DNS records point at the server, and that ports 80 and 443 are open: Let's Encrypt checks the name from the internet before it gives a certificate. `athelnos-panel logs web` says what it tried.
- **Machines won't connect.** Port 8443 must be open, and `athelnos-panel logs gateway` should show the gateway listening. The install command only works for 15 minutes: make a new one if it's older.
- **Emails don't arrive.** See [Email](#email); until it's set up, they're only in the log.
- **"no configuration file provided: not found" when starting AthelnOS.** If Docker was installed as a snap (`snap install docker`), snap confinement prevents Docker Compose from reading files in `/opt/athelnos`. Either uninstall the snap and install Docker from [Docker's repository](https://get.docker.com) (or `apt`), or install AthelnOS into a non-hidden directory under your home folder with `--dir=/home/username/athelnos`.

## Workspace addresses

Each workspace opens at a path on the panel's domain: `https://panel.example.com/acme`, `https://panel.example.com/acme/machines` and so on. Account pages (sign in, `/dashboard`, `/workspaces`, `/settings/profile`) are on the same domain, so workspace names can't be words the panel uses itself, like `login` or `settings`.

To open workspaces on another name, set `DASHBOARD_DOMAIN` in `.env`, like `DASHBOARD_DOMAIN=cloud.example.com`, point that name at the server too, and if it's under the panel's domain set `SESSION_DOMAIN=.example.com` so signing in carries over. AthelnOS on serveros.com uses `cloud.serveros.com`.

Installs from before this change opened each workspace on its own subdomain (`acme.panel.example.com`). Those addresses still work if you keep the `*.panel.example.com` DNS record: they redirect to the new address, keeping the path, and AI apps connected to `https://acme.panel.example.com/mcp` keep working there. New connections use `https://panel.example.com/acme/mcp`. Without the wildcard record, old links and old AI app connections stop working, so reconnect those apps from Settings › AI and MCP.

Before updating, run `php artisan workspaces:reserved-slugs` (in the image: `docker compose exec web php artisan workspaces:reserved-slugs`). It lists any workspace whose name is now a reserved word. Rename those in their settings first, or their dashboard can't open.

## Trying it on your own computer

For a look before you put it on a server, install it on your computer with `--local`. It runs on Linux, or on a Mac with Docker Desktop, needs no root, and lives in `~/athelnos`:

```sh
curl -fsSL https://serveros.com/panel.sh | bash -s -- --local
```

Then open https://athelnos.localhost in Chrome or Firefox (Safari doesn't open `.localhost` subdomains) and enter the setup code it shows. The certificate comes from Caddy on your computer, so the browser warns about it the first time; the script says how to trust it. Workspaces open at a path on it, like https://athelnos.localhost/acme. Ports 80 and 443 need to be free: stop any other web server on your computer while you try it.

A local panel is for trying AthelnOS: machines on the internet can't connect to it. Stop it with `cd ~/athelnos && docker compose down`, or remove it with `docker compose down -v` and `rm -rf ~/athelnos`.

## Building the community edition yourself

From a checkout of this repository, `docker/self-hosted/Dockerfile` builds the community edition: the open source panel, AGPL-3.0 only, with no paid code. The gateway is compiled from the daemon source you give it as the required named `daemon` build context, so export a clean tree first:

```sh
# Run from the fork's panel checkout, with ../daemon at the intended release.
daemon_tree="$(mktemp -d)"
git -C ../daemon archive --format=tar HEAD | tar -x -C "$daemon_tree"
docker buildx build \
  --build-context daemon="$daemon_tree" \
  --build-arg APP_URL=https://panel.example.com \
  --build-arg APP_DOMAIN=panel.example.com \
  --build-arg ATHELNOS_VERSION=dev \
  -f docker/self-hosted/Dockerfile \
  -t athelnos/panel:dev .
rm -rf "$daemon_tree"
```

`git archive` exports only committed files, so no `.git`, build output, working `.env` or untracked local notes go with it. Keep secrets out of that tree. The gateway stage reads only `Cargo.toml`, `Cargo.lock` and `crates/` from it. It does not clone the daemon repository and has no image fallback, so the build fails without `--build-context daemon=...`. This local recipe does not create or use a local signed daemon release, a release signature or a local registry.

`APP_URL` and `APP_DOMAIN` set the address compiled into the panel's generated route helpers. They default to the reserved, non-resolving `https://athelnos.invalid` and `athelnos.invalid`; pass the panel's public address for a release you will run on a real domain. `DAEMON_VERSION` (default `local`) is recorded in the image's gateway metadata; set it to the daemon version you exported.

Run it with `--image` and `--version` on the install script, or `ATHELNOS_IMAGE` in `.env`.

Older invocations that only passed the panel checkout, such as `docker build -f docker/self-hosted/Dockerfile -t athelnos/panel:dev .`, no longer work because the required `daemon` context is missing. Use `DAEMON_VERSION` for version metadata; the workflow's `DAEMON_REF` is a full Git commit pin, not a Docker build argument.

AthelnOS builds the same open-source image in `.github/workflows/self-hosted-image.yml`. Manual CI on `main` checks the pinned sibling without publishing; only an approved tag push can publish to the downstream private `ghcr.io/<owner>/athelnos-panel` package. Neither build adds the upstream commercial package. Never put checkout or registry credentials in either build context. Set `ATHELNOS_IMAGE` explicitly to avoid legacy defaults in the installer or Compose.

Every install is the self-hosted edition (`ATHELNOS_EDITION=self-hosted`) unless it says otherwise, and the image sets it too. That's what turns off what only makes sense on serveros.com (`App\Support\Edition`): the trial and the welcome flow's plan step, billing, and certificates for any subdomain (only the install's own names, and the old workspace subdomains that now redirect, get one). serveros.com sets `ATHELNOS_EDITION=cloud`. What each workspace may use is `App\Support\Entitlements` (`SelfHostedEntitlements`), with the limits in `config/athelnos.php` (`self_hosted`): machines and AI tool calls are unlimited, and the rest can be changed with the `ATHELNOS_SELF_HOSTED_*` settings.
