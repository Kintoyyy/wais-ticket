# Wais Ticket

One place for every company's IT problems. Companies report them in a portal; our team handles them in an admin panel.

| Who | Where |
|---|---|
| Our team | `/admin` |
| Companies | `/portal` |

Built with Laravel 13 and Filament 5. It needs PHP 8.3, and MySQL when running for real.

- [Put it on a server](#put-it-on-a-server)
- [After installing](#after-installing)
- [Update it](#update-it)
- [Backups](#backups)
- [If something goes wrong](#if-something-goes-wrong)
- [Run it on your own computer](#run-it-on-your-own-computer)

## Put it on a server

You need:

- A Linux server with at least 2 GB of memory. Ubuntu 24.04 works well.
- A domain name, such as `tickets.example.com`, pointing to the server's public IP address.
- Ports 80 and 443 open, and not used by another web server.

**1. Install Docker**

Follow [Docker's guide for your system](https://docs.docker.com/engine/install/). On Ubuntu and Debian, Docker's own script also works:

```bash
curl -fsSL https://get.docker.com | sudo sh
```

**2. Download Wais Ticket**

The repository is private, so sign in first. The easiest way is the [GitHub CLI](https://cli.github.com):

```bash
gh auth login
```

```bash
gh repo clone Kintoyyy/wais-ticket && cd wais-ticket
```

**3. Deploy it**

```bash
sudo ./deploy.sh
```

It asks for your domain name and email address, then builds and starts everything. The first time takes a few minutes. The HTTPS certificate is free and renews by itself.

**4. Create your admin account**

```bash
sudo docker compose exec -u www-data app php artisan people:create-admin
```

Then sign in at `https://your-domain/admin`.

**5. Keep two secrets somewhere safe**

Copy `APP_KEY` and `BACKUP_PASSWORD` from the `.env` file into your password vault. Without them, backups can't be opened and saved LibreNMS tokens can't be read.

## After installing

Settings are in the `.env` file. After changing it, run `sudo ./deploy.sh` again.

| To get | Fill in |
|---|---|
| Emails to people | `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` |
| Emails that become tickets | `SUPPORT_EMAIL`, `IMAP_HOST`, `IMAP_USERNAME`, `IMAP_PASSWORD` |
| Telegram alerts | `TELEGRAM_BOT_TOKEN` |
| AI summaries and device checks | `AI_ENABLED=true`, `ANTHROPIC_API_KEY` |

Put a value in single quotes if it has spaces or any of `#`, `$`, `"`.

AI is off unless you turn it on. It sends ticket and device details to Anthropic, which charges for each use.

**System Check** in the admin panel shows what still needs setting up.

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
| The site doesn't open | Check that the domain points to the server and ports 80 and 443 are open, then look at `sudo docker compose logs web` |
| Emails aren't sent | Check the `MAIL_` settings, then use the test button in System Check |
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
