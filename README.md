<div align="center">

<img src=".github/assets/banner.svg" alt="Wais Ticket: self-hosted IT helpdesk" width="100%">

<br>

**One place for every company's IT problems.**<br>
Companies report them in a portal; your team handles them in an admin panel.

<br>

[![Laravel 13](https://img.shields.io/badge/Laravel-13-FF2D20?style=flat-square&logo=laravel&logoColor=white)](https://laravel.com)
[![Filament 5](https://img.shields.io/badge/Filament-5-FDAE4B?style=flat-square&logoColor=white)](https://filamentphp.com)
[![PHP 8.3](https://img.shields.io/badge/PHP-8.3-777BB4?style=flat-square&logo=php&logoColor=white)](https://www.php.net)
[![MySQL](https://img.shields.io/badge/MySQL-8-4479A1?style=flat-square&logo=mysql&logoColor=white)](https://www.mysql.com)
[![Docker](https://img.shields.io/badge/Docker-ready-2496ED?style=flat-square&logo=docker&logoColor=white)](docker-compose.yml)
[![Tested with Pest](https://img.shields.io/badge/tested%20with-Pest-F472B6?style=flat-square)](https://pestphp.com)

[Features](#features) ·
[Install](#put-it-on-a-server) ·
[Update](#update-it) ·
[Backups](#backups) ·
[Troubleshooting](#if-something-goes-wrong) ·
[Develop](#run-it-on-your-own-computer)

</div>

---

## Features

| | |
|---|---|
| 🎫 **Tickets** | Companies open tickets in their own portal or by email. Your team triages, assigns and replies from one inbox, with canned replies, mentions and SLA targets. |
| 📟 **On-call and paging** | On-call shifts, phone paging, Telegram and push alerts, plus a shift handover and a morning briefing. |
| 📡 **Monitoring** | LibreNMS alerts and Cloudflare tunnel checks open tickets for you, and a tunnel's ticket resolves itself when it comes back up. Outages are tracked too. |
| 🏢 **Client portal** | Each company sees its own tickets, people, contacts, reports, shared notes and billing. |
| 📊 **Reports** | Monthly reports per company, exported to PDF. |
| 🤖 **Optional AI** | Help writing replies, a look over tickets and devices, and daily briefings through OpenRouter or Google. Off until you turn it on. |
| 🔒 **Security and audit** | Every change is logged. Secrets and API keys are encrypted at rest. |
| 💾 **Backups and updates** | Nightly encrypted backups, one-command deploys and automatic updates from GitHub. |

| Who | Where |
|---|---|
| Your team | `/admin` |
| Companies | `/portal` |

### Built with

[Laravel 13](https://laravel.com) · [Filament 5](https://filamentphp.com) · [Laravel Reverb](https://reverb.laravel.com) · [Tailwind CSS 4](https://tailwindcss.com) · [Pest](https://pestphp.com) · [Docker](https://www.docker.com)

It needs PHP 8.3, and MySQL when running for real.

## Put it on a server

You need:

- A Linux server with at least 2 GB of memory. Ubuntu 24.04 works well.
- A domain name on Cloudflare, such as `tickets.example.com`. No ports need to be open.

**1. Download Wais Ticket**

The repository is private, so sign in to GitHub first:

```bash
sudo apt update && sudo apt install -y git gh
```

```bash
gh auth login
```

```bash
gh repo clone Kintoyyy/wais-ticket && cd wais-ticket
```

**2. Deploy it**

```bash
sudo ./deploy.sh
```

It installs Docker if needed, asks for your domain name, then builds and starts everything at `http://127.0.0.1:8000`. The first time takes a few minutes.

**3. Connect Cloudflare**

Install [cloudflared](https://developers.cloudflare.com/cloudflare-one/networks/connectors/cloudflare-tunnel/) on the same server, and point your domain to `http://127.0.0.1:8000`. Cloudflare provides the HTTPS.

If cloudflared runs on another machine or in its own container, add `HTTP_LISTEN=0.0.0.0:8000` to `.env` and run `sudo ./deploy.sh` again. Anyone on the same network can then reach that port, so block it in your firewall.

**4. Create your admin account**

```bash
sudo docker compose exec -u www-data app php artisan people:create-admin
```

Then sign in at `https://your-domain/admin`.

**5. Keep two secrets somewhere safe**

Copy `APP_KEY` and `BACKUP_PASSWORD` from the `.env` file into your password vault. Without them, backups can't be opened and saved passwords, API keys and LibreNMS tokens can't be read. If you change the backup password in **Settings**, copy the new one too.

## After installing

Sign in as an admin and open **Settings** to set up email, Telegram, the pager, AI, ticket rules, security and backups. Changes apply straight away.

The `.env` file holds only what the server itself needs, such as the domain and database. After changing it, run `sudo ./deploy.sh` again. Anything saved in **Settings** is used instead of the same value in `.env`.

AI is off unless you turn it on. It sends ticket and device details to OpenRouter or Google, which may charge for each use.

**Settings → System check** shows what still needs setting up.

**LibreNMS over a VPN:** connect the VPN on the server itself. Wais Ticket uses the server's connection.

## Update it

```bash
sudo ./deploy.sh
```

This downloads the newest version, makes a backup, updates the database and restarts. If the backup or database update fails, the old version keeps running.

To go back to an older version, find it with `git log --oneline`, then:

```bash
git checkout <version> && sudo ./deploy.sh
```

Run `git checkout main` to return to the newest. Going back doesn't undo database changes, so restore the backup as well if the older version shows errors.

## Update it automatically

Every push to GitHub can update the server by itself. Turn it on once:

```bash
sudo ./deploy.sh auto-update
```

It prints an address and a secret. Add them on GitHub, under the repository's **Settings → Webhooks → Add webhook**, with the content type `application/json`.

The server also looks on GitHub every hour. **Settings → Version and updates** shows which version is running and what is newer, with an **Update now** button. That button works without the webhook too.

From then on, **anyone who can push to `main` can change the live server**, so be careful who you add to the repository.

**Settings → System check** shows the last update. Admins and supervisors are told if one fails. To see why:

```bash
sudo journalctl -u wais-ticket-update -n 50
```

After going back to an older version, updates wait until you run `git checkout main`. To turn them off:

```bash
sudo systemctl disable --now wais-ticket-update.path wais-ticket-update.timer
```

## Backups

Every night at 2 AM, the database and uploaded files are saved to the `backups` folder. They are kept for 14 days. **Copy them to another machine too.**

To make one now:

```bash
sudo docker compose exec -u www-data scheduler php artisan backup:run
```

### Restore one

This replaces everything that is there now. If the server is new, install Wais Ticket first, put the old `APP_KEY` in `.env` and run `sudo ./deploy.sh` again.

Open the backup with 7-Zip (`sudo apt install 7zip`). It asks for your `BACKUP_PASSWORD`.

```bash
sudo 7z x backups/wais-<date>.zip -orestore
```

```bash
sudo docker compose stop web queue alerts scheduler
```

```bash
sudo sh -c "docker compose exec -T db sh -c 'MYSQL_PWD=\$MYSQL_PASSWORD mysql -u\$MYSQL_USER \$MYSQL_DATABASE' < restore/database.sql"
```

```bash
sudo docker compose cp restore/files/. app:/app/storage/app/
```

```bash
sudo docker compose exec app chown -R www-data:www-data storage/app
```

```bash
sudo ./deploy.sh
```

Then delete the `restore` folder, because it isn't locked with a password.

## If something goes wrong

See what is running:

```bash
sudo docker compose ps
```

See recent errors:

```bash
sudo docker compose logs --tail 100
```

| Problem | Try |
|---|---|
| The site doesn't open | Run `curl -I http://127.0.0.1:8000/up` on the server. If that answers, check cloudflared. If not, look at `sudo docker compose logs web app` |
| Emails aren't sent | Open **Settings → Email** and press **Save and send me a test** |
| No alerts on an iPhone | Add Wais Ticket to the Home Screen, open it from there, then choose **Alerts on this device** in your menu |
| Someone is locked out | Open **People** in the admin panel and reset their password |

## Run it on your own computer

You need PHP 8.3 and Composer.

```bash
composer install
```

```bash
cp .env.example .env && php artisan key:generate
```

```bash
touch database/database.sqlite && php artisan migrate --seed
```

```bash
bin/dev
```

Open <http://localhost:8000/admin> and sign in as `admin@wais.test` with the password `password`. The demo companies and people are made up.

Run the tests:

```bash
php artisan test
```

To change the file viewer in `resources/js`, run `npm install && npm run build:viewer` afterwards.
