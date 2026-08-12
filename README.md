# ISPConfig Cloudflare Tunnel

[![Donate](https://www.paypalobjects.com/webstatic/en_US/i/btn/btn_donateCC_LG.gif)](https://www.paypal.me/pipounix)

Expose your ISPConfig-hosted websites to the internet through [Cloudflare Tunnel](https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/) — **no open ports, no static IP, no public IPv4 required** — managed directly from the ISPConfig control panel.

This module adds a new **Cloudflare Tunnel** tab to the ISPConfig panel where you can:

- paste your Cloudflare API token and the cloudflared installation token (`eyJ...`),
- let the panel run the `cloudflared` daemon as a systemd service,
- add domains (zones) and subdomains, and
- automatically create the DNS records and tunnel routes for every hostname.

A server-side plugin keeps everything in sync with ISPConfig: when a website is created, updated or removed, the matching tunnel routes and DNS records are added or removed automatically.

## Features

- **Native ISPConfig module** — new "Cloudflare Tunnel" menu with a dashboard, domain list and per-domain route management (English and Spanish).
- **One-token setup** — paste the cloudflared tunnel token (`eyJ...`); the account ID and tunnel ID are decoded automatically.
- **cloudflared as a service** — writes/updates the `cloudflared.service` systemd unit and manages `daemon-reload` / `enable` / `restart`.
- **DNS automation** — creates proxied CNAME records pointing to `<tunnel-id>.cfargotunnel.com` for the main domain, subdomains and wildcard (`*.domain`) hostnames.
- **Ingress automation** — keeps the Cloudflare Tunnel ingress rules in sync with the managed hostnames (with a fallback `http_status:404` rule).
- **ISPConfig event integration** — the server plugin reacts to `web_domain_insert` / `web_domain_update` / `web_domain_delete` so routes follow your websites automatically.
- **Zone management** — find an existing Cloudflare zone or create it straight from the panel; shows zone status and nameservers.
- **Per-client access** — admins see everything; resellers/clients only see their own domains.
- **Idempotent installer** — safe to re-run (e.g. after an ISPConfig update).

![ISPConfig Cloudflare Tunnel panel](panel.jpeg)

## How it works

1. The **admin** opens *Cloudflare Tunnel → Tunnel Settings*, pastes the Cloudflare API token and the `cloudflared` installation token and saves.
2. The module decodes the tunnel token (a JWT) to extract the **Account Tag** and **Tunnel ID**, validates the API token against the Cloudflare API and stores the configuration in the database.
3. `cloudflared` runs as a systemd service (`/etc/systemd/system/cloudflared.service`) using `tunnel run --token`.
4. When a **domain (zone)** is added, the module looks it up in your Cloudflare account (or creates it) and stores its nameservers.
5. When a **hostname** (main domain or subdomain) is added, the module:
   - creates the DNS record `CNAME <hostname> → <tunnel-id>.cfargotunnel.com` (proxied), and
   - adds the matching ingress rule to the tunnel configuration via the Cloudflare API.
6. The **server plugin** hooks into ISPConfig events, so creating/removing a website in ISPConfig automatically provisions/removes the matching tunnel route (when the hostname is managed by the module).

## Requirements

- ISPConfig 3.x on Linux (Debian/Ubuntu), running the ISPConfig server + interface.
- A Cloudflare account with **Zero Trust** enabled and a tunnel.
- A Cloudflare **API token** with permissions for `Account > Cloudflare Tunnel > Edit` and `Zone > DNS > Edit`.
- The `cloudflared` binary (the installer can install it for you).
- Root access (`sudo`) to run the installer.

## Installation

Clone the repository on your ISPConfig server and run the installer as root:

```bash
git clone https://github.com/<your-user>/ispconfig-cloudflare-tunnel.git
cd ispconfig-cloudflare-tunnel
sudo bash install.sh
```

The installer is **idempotent** and will:

1. copy the panel module into `$ISPC/interface/web/cloudflare`,
2. install the API client class (`interface/lib/classes` and `server/lib/classes`),
3. install and enable the server plugin (`server/plugins-available`),
4. install the bootstrap script for `cloudflared`,
5. create the required database tables (`cloudflare_tunnel_config`, `cloudflare_domain`, `cloudflare_domain_hostname`),
6. optionally download and install the `cloudflared` binary.

### Installer options

| Option | Description |
| --- | --- |
| `--ispconfig <path>` | ISPConfig root (default: `/usr/local/ispconfig`). |
| `--with-cloudflared` | Install the `cloudflared` binary without asking. |
| `--no-cloudflared` | Skip the `cloudflared` binary. |
| `-h`, `--help` | Show usage. |

The installer reads the database credentials from `$ISPC/interface/lib/config.inc.php` and tries, in order: MySQL root via `/root/.my.cnf`, socket auth (`mysql -uroot`), and the ISPConfig DB user. If none works it prints the SQL file path so you can apply it manually with an admin MySQL user:

```bash
mysql -u root -p $DB_NAME < cloudflare_tunnel_tables.sql
```

### Manual cloudflared install

If you skipped it during installation:

```bash
sudo bash /usr/local/ispconfig/server/scripts/cloudflare_tunnel_bootstrap.sh
```

## First steps in the panel

1. Log out and back in to ISPConfig so the new module appears.
2. Open **Cloudflare Tunnel → Tunnel Settings**.
3. Paste your **API token** and the **tunnel token** (`eyJ...`, from *Cloudflare → Zero Trust → Networks → Tunnels → your tunnel → Configure*), then **Save**. The systemd service is installed and started automatically.
4. Open **Cloudflare Tunnel → Add Cloudflare Domain**, enter your domain and save.
5. On the domain page, **activate the main hostname** and add the subdomains you want. DNS records and tunnel routes are created instantly.
6. Create the matching website in ISPConfig — the plugin keeps the route in sync automatically.

## Project structure

```
ispconfig-cloudflare-tunnel/
├── install.sh                        # Idempotent installer
├── panel.jpeg                        # Panel screenshot
└── ispconfig/
    ├── interface/
    │   ├── lib/classes/cloudflare_tunnel_api.inc.php
    │   └── web/cloudflare/           # Panel module
    │       ├── cloudflare_config.php             # Admin: tunnel settings
    │       ├── cloudflare_domain_list.php        # Dashboard
    │       ├── cloudflare_domain_edit.php        # Add domain/zone
    │       ├── cloudflare_domain_routes.php      # Hostname routes
    │       ├── cloudflare_domain_action.php      # Actions (verify/activate/...)
    │       ├── lib/ (cloudflare.lib.php, module.conf.php, lang EN/ES)
    │       ├── list/cloudflare_domain.list.php
    │       └── templates/*.htm
    └── server/
        ├── plugins-available/cloudflare_tunnel_plugin.inc.php
        ├── lib/classes/cloudflare_tunnel_api.inc.php
        └── scripts/cloudflare_tunnel_bootstrap.sh
```

## Security notes

- The API token and tunnel token are stored in the ISPConfig database. Restrict access to the panel accordingly and use a **token scoped to the minimum permissions** needed.
- The tunnel token ends up in the `cloudflared.service` systemd unit file (readable by root), which is how `cloudflared tunnel run --token` authenticates.
- The panel enforces the standard ISPConfig permission model (admins / resellers / clients) and CSRF protection on all actions.

## Limitations / Disclaimer

- The `service_target` is hard-coded to `http://localhost:80`. For other backends (HTTPS, unix socket, other ports) adjust `ispconfig/interface/web/cloudflare/cloudflare_config.php` and the API class before installing.
- Tested against the Cloudflare v4 API; Cloudflare may change API endpoints or fields.
- This is a community module and is **not affiliated with or endorsed by ISPConfig or Cloudflare**.

## Support

If this module saves you time or makes your life easier, a small donation is always appreciated:

[![Donate with PayPal](https://www.paypalobjects.com/webstatic/en_US/i/btn/btn_donateCC_LG.gif)](https://www.paypal.me/pipounix)

## License

[MIT](LICENSE)
