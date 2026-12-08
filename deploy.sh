#!/usr/bin/env bash
# Installs Wais Ticket with Docker, or updates it. Run it from the project folder on the server:
#
#   ./deploy.sh
#
# The first time, it asks for your domain name and email address. See README.md.
set -euo pipefail

say() { printf '\n== %s\n' "$1"; }
fail() { printf '\n%s\n' "$1" >&2; exit 1; }
setting() { sed -n "s/^$1=//p" .env | tail -1; }

set_env() {
    sed -i -E "/^#? ?$1=/d" .env.new
    printf '%s=%s\n' "$1" "$2" >> .env.new
}

# Makes the settings file, with passwords of its own.
first_time() {
    local domain=${DOMAIN:-} email=${ACME_EMAIL:-}
    [[ -n $domain ]] || read -rp 'Domain name, such as tickets.example.com: ' domain
    [[ -n $email ]] || read -rp 'Your email, for warnings about the HTTPS certificate: ' email
    [[ $domain =~ ^[a-z0-9.-]+\.[a-z]{2,}$ ]] || fail "\"$domain\" is not a domain name."
    [[ $email == *@*.* ]] || fail "\"$email\" is not an email address."

    (umask 077 && cp .env.example .env.new && chmod 600 .env.new)
    set_env DOMAIN "$domain"
    set_env ACME_EMAIL "$email"
    set_env APP_ENV production
    set_env APP_DEBUG false
    set_env APP_URL "https://$domain"
    set_env APP_KEY "base64:$(openssl rand -base64 32)"
    set_env SESSION_SECURE_COOKIE true
    set_env LOG_CHANNEL stderr
    set_env LOG_LEVEL warning
    set_env DB_CONNECTION mysql
    set_env DB_HOST db
    set_env DB_PORT 3306
    set_env DB_DATABASE wais_ticket
    set_env DB_USERNAME wais
    set_env DB_PASSWORD "$(openssl rand -hex 24)"
    set_env BROADCAST_CONNECTION reverb
    set_env REVERB_APP_ID wais-ticket
    set_env REVERB_APP_KEY "$(openssl rand -hex 12)"
    set_env REVERB_APP_SECRET "$(openssl rand -hex 24)"
    set_env REVERB_SERVER_HOST 0.0.0.0
    set_env REVERB_INTERNAL_HOST live
    set_env BACKUP_PATH /backups
    set_env BACKUP_PASSWORD "$(openssl rand -hex 24)"
    mv .env.new .env
}

main() {
    cd "$(dirname "${BASH_SOURCE[0]}")"
    command -v openssl > /dev/null || fail 'Install openssl first.'
    docker compose version > /dev/null 2>&1 || fail 'Install Docker first: https://docs.docker.com/engine/install/'
    docker info > /dev/null 2>&1 || fail 'Docker is not running, or you need to use sudo: sudo ./deploy.sh'

    if [[ -f .env && -z $(setting DOMAIN) ]]; then
        fail 'The .env file here is from running the app without Docker. Move it somewhere else, then run this again.'
    fi

    if [[ ! -f .env ]]; then
        say 'First-time setup'
        first_time
    elif [[ -d .git ]] && git rev-parse --abbrev-ref '@{upstream}' > /dev/null 2>&1; then
        say 'Getting the newest version'
        # With sudo, this still uses the GitHub sign-in of whoever ran it.
        if [[ $EUID -eq 0 && -n ${SUDO_USER:-} && $SUDO_USER != root ]]; then
            sudo -H -u "$SUDO_USER" git pull --ff-only
        else
            git pull --ff-only
        fi
    fi

    say 'Building'
    docker compose build --pull

    # The last point to turn back to if the new version goes wrong.
    if [[ -n $(docker compose ps --status running -q scheduler) ]]; then
        say 'Backing up'
        docker compose exec -T -u www-data scheduler php artisan backup:run
    fi

    say 'Updating the database'
    docker compose up -d --wait db
    docker compose run --rm -T app php artisan migrate --force
    docker compose run --rm -T app sh -c '[ -f storage/app/.seeded ] || { php artisan db:seed --class=BaseSeeder --force && touch storage/app/.seeded; }'

    say 'Starting'
    docker compose up -d --remove-orphans db
    # Started fresh every time, so changes to .env take effect too.
    docker compose up -d --force-recreate --no-deps app queue alerts scheduler live web

    say 'Checking'
    local domain
    domain=$(setting DOMAIN)

    for _ in {1..30}; do
        if curl -fsS -o /dev/null --max-time 5 --resolve "$domain:443:127.0.0.1" "https://$domain/up" 2> /dev/null; then
            printf '\nWais Ticket is running at https://%s/admin\n' "$domain"
            printf '\nNo account yet? Create the first admin:\n  docker compose exec -u www-data app php artisan people:create-admin\n'
            return
        fi
        sleep 4
    done

    fail "It started, but https://$domain does not answer yet.
Check that the domain points to this server and that ports 80 and 443 are open, then see what is wrong with:
  docker compose logs --tail 50 web app"
}

main "$@"
exit
