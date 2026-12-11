#!/usr/bin/env bash
# Installs Wais Ticket and Docker, or updates it. Run it from the project folder on the server:
#
#   sudo ./deploy.sh
#
# The first time, it asks for your domain name. See README.md.
#
#   sudo ./deploy.sh auto-update
#
# Makes every push to GitHub update the server by itself.
#
#   sudo ./deploy.sh restore wais-2026-12-11-020000.zip
#
# Puts everything back as it was in that backup. Without a file name, it lists them.
set -euo pipefail

say() { printf '\n== %s\n' "$1"; }
fail() { printf '\n%s\n' "$1" >&2; exit 1; }
setting() { sed -n "s/^$1=//p" .env | tail -1; }

set_env() {
    sed -i -E "/^#? ?$1=/d" .env.new
    printf '%s=%s\n' "$1" "$2" >> .env.new
}

# Waits for a new server that is still installing its own updates.
install() {
    command -v apt-get > /dev/null || fail "Install these first, then run this again: $*"
    export DEBIAN_FRONTEND=noninteractive
    apt-get -o DPkg::Lock::Timeout=300 update -q
    apt-get -o DPkg::Lock::Timeout=300 install -yq "$@"
}

has_docker() { docker compose version > /dev/null 2>&1 && docker buildx version > /dev/null 2>&1; }

# Installs and starts Docker, and whatever else this needs. Changes nothing once it is all there.
prepare() {
    command -v curl > /dev/null && command -v openssl > /dev/null && has_docker && docker info > /dev/null 2>&1 && return
    [[ $EUID -eq 0 ]] || fail 'Use sudo: sudo ./deploy.sh'

    local tool
    for tool in curl openssl; do
        command -v "$tool" > /dev/null || install "$tool" ca-certificates
    done

    if ! command -v docker > /dev/null; then
        say 'Installing Docker'
        local script
        script=$(mktemp)
        # Docker's own installer, for Ubuntu, Debian, Fedora, CentOS and RHEL.
        if ! { curl -fsSL https://get.docker.com -o "$script" && sh "$script"; }; then
            fail 'Docker could not be installed. Follow https://docs.docker.com/engine/install/ and run this again.'
        fi
        rm -f "$script"
    elif ! has_docker; then
        say 'Installing the rest of Docker'
        if dpkg -s docker-ce > /dev/null 2>&1; then
            install docker-compose-plugin docker-buildx-plugin
        else
            install docker-compose-v2 docker-buildx
        fi
    fi

    if ! docker info > /dev/null 2>&1; then
        say 'Starting Docker'
        systemctl enable --now docker || true
    fi

    if ! has_docker || ! docker info > /dev/null 2>&1; then
        fail 'Docker is installed but not working. See why with: sudo journalctl -u docker -n 50'
    fi
}

# Makes the settings file, with passwords of its own.
first_time() {
    local domain=${DOMAIN:-}
    [[ -n $domain ]] || read -rp 'Domain name, such as tickets.example.com: ' domain
    [[ $domain =~ ^[a-z0-9.-]+\.[a-z]{2,}$ ]] || fail "\"$domain\" is not a domain name."

    (umask 077 && cp .env.example .env.new && chmod 600 .env.new)
    set_env DOMAIN "$domain"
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

# Git, as whoever owns this folder, because the sign-in to GitHub is theirs.
repo() {
    local owner
    owner=$(stat -c %U .)

    if [[ $EUID -eq 0 && $owner != root ]]; then
        sudo -H -u "$owner" git "$@"
    else
        git "$@"
    fi
}

# No, after going back to an older version on purpose.
follows_github() { [[ -d .git ]] && repo rev-parse --abbrev-ref '@{upstream}' > /dev/null 2>&1; }

report() { docker compose exec -T -u www-data app php artisan updates:report "$@" > /dev/null; }

# One line per version: commit, date and title. The app reads them in the same format.
VERSION_FORMAT='%H%x09%cI%x09%s'

# Lists the versions on GitHub that are newer than this one, for the app to show.
list_newer() {
    repo log --format="$VERSION_FORMAT" 'HEAD..@{upstream}' > updates/available.new
    mv updates/available.new updates/available
}

# Looks on GitHub for newer versions without installing them.
check() {
    follows_github || return 0
    repo fetch --quiet
    list_newer
}

# Makes every push to GitHub update the server.
auto_update() {
    [[ $EUID -eq 0 ]] || fail 'Use sudo: sudo ./deploy.sh auto-update'
    [[ -f .env ]] || fail 'Install it first: sudo ./deploy.sh'
    command -v systemctl > /dev/null || fail 'This needs a Linux server with systemd, such as Ubuntu.'
    follows_github || fail 'This folder is not following GitHub. Try: git checkout main'
    [[ $PWD =~ ^[A-Za-z0-9/._-]+$ ]] || fail 'Move this to a folder without spaces or symbols in its name.'

    if [[ -z $(setting GITHUB_WEBHOOK_SECRET) ]]; then
        cp -p .env .env.new
        set_env GITHUB_WEBHOOK_SECRET "$(openssl rand -hex 32)"
        mv .env.new .env
    fi

    deploy

    cat > /etc/systemd/system/wais-ticket-update.service <<UNIT
[Unit]
Description=Update Wais Ticket
After=docker.service network-online.target

[Service]
Type=oneshot
WorkingDirectory=$PWD
ExecStart=/usr/bin/env bash $PWD/deploy.sh from-github
TimeoutStartSec=1h
UNIT
    cat > /etc/systemd/system/wais-ticket-update.path <<UNIT
[Unit]
Description=Wait for GitHub to have a new version of Wais Ticket

[Path]
PathExists=$PWD/updates/update-requested
PathExists=$PWD/updates/check-requested

[Install]
WantedBy=multi-user.target
UNIT
    cat > /etc/systemd/system/wais-ticket-update.timer <<UNIT
[Unit]
Description=Look for a new version of Wais Ticket every hour

[Timer]
OnCalendar=hourly
RandomizedDelaySec=5min
Unit=wais-ticket-update.service

[Install]
WantedBy=timers.target
UNIT
    systemctl daemon-reload
    systemctl enable --now wais-ticket-update.path wais-ticket-update.timer
    check

    local page
    page=$(repo remote get-url origin | sed -E 's#^(git@|ssh://git@|https://([^@/]*@)?)github\.com[:/]#https://github.com/#; s#(\.git)?/?$#/settings/hooks/new#')
    cat <<DONE

The server is ready. Now tell GitHub:

1. Open $page
2. Payload URL:   https://$(setting DOMAIN)/github/webhook
3. Content type:  application/json
4. Secret:        $(setting GITHUB_WEBHOOK_SECRET)
5. Leave the rest and press Add webhook.
DONE
}

# Runs when an update ends, however it ends.
# shellcheck disable=SC2317
finish_update() {
    local result=$?
    rm -f updates/updating
    [[ $result -eq 0 ]] || report failed
}

# The server runs this every hour, and when GitHub or the app asks for an update.
from_github() {
    mkdir -p updates

    if [[ ! -e updates/update-requested ]]; then
        rm -rf updates/check-requested
        check
        return
    fi

    rm -rf updates/update-requested updates/check-requested
    follows_github || { say 'Staying on the version chosen here'; return; }
    touch updates/updating
    trap finish_update EXIT
    repo pull --ff-only

    if [[ -f .deployed && $(< .deployed) == "$(repo rev-parse HEAD)" ]]; then
        say 'Nothing new'
        list_newer
    else
        ./deploy.sh
    fi
}

deploy() {
    # One at a time.
    exec 9< .
    flock -n 9 || { say 'Waiting for another update to finish'; flock 9; }

    if [[ -f .env && -z $(setting DOMAIN) ]]; then
        fail 'The .env file here is from running the app without Docker. Move it somewhere else, then run this again.'
    fi

    # Without the lock, which Docker would keep for as long as it runs.
    prepare 9<&-

    if [[ ! -f .env ]]; then
        say 'First-time setup'
        first_time
    elif follows_github; then
        say 'Getting the newest version'
        local before
        before=$(repo rev-parse HEAD)
        repo pull --ff-only

        # This script may have just changed too, so start it again.
        if [[ $(repo rev-parse HEAD) != "$before" ]]; then
            exec "$BASH" deploy.sh "${ARGUMENTS[@]}"
        fi
    fi

    mkdir -p updates

    if (( $(awk '/^(MemTotal|SwapTotal)/ { n += $2 } END { print int(n / 1024) }' /proc/meminfo) < 1800 )); then
        say 'This server has less than 2 GB of memory, so it may fail or be slow'
    fi

    say 'Building'
    docker compose build --pull

    # The last point to turn back to if the new version goes wrong.
    if [[ -n $(docker compose ps --status running -q scheduler) ]]; then
        say 'Backing up'
        # The running copy is still the old version, which may not know --label yet.
        if docker compose exec -T -u www-data scheduler php artisan backup:run --help 2> /dev/null | grep -qE '^[[:space:]]+--label(\[|[ =])'; then
            docker compose exec -T -u www-data scheduler php artisan backup:run --label='before update'
        else
            docker compose exec -T -u www-data scheduler php artisan backup:run
        fi
    fi

    say 'Updating the database'
    docker compose up -d --wait db
    docker compose run --rm -T app php artisan migrate --force
    docker compose run --rm -T app sh -c '[ -f storage/app/.seeded ] || { php artisan db:seed --class=BaseSeeder --force && touch storage/app/.seeded; }'

    say 'Starting'
    docker compose up -d --remove-orphans db
    replace_app
    # Only restarted when its own settings change. The site's files reach it through the app.
    docker compose up -d --no-deps web
    # Started fresh every time, so changes to .env take effect too. Their work waits in the queue meanwhile.
    docker compose up -d --force-recreate --no-deps queue alerts scheduler live

    say 'Checking'
    local address
    address=$(setting HTTP_LISTEN)
    address=${address:-8000}
    address=127.0.0.1:${address##*:}

    for _ in {1..30}; do
        if curl -fsS -o /dev/null --max-time 5 "http://$address/up" 2> /dev/null; then
            installed
            printf '\nWais Ticket is running at http://%s\n' "$address"
            printf 'Point cloudflared there, then open https://%s/admin\n' "$(setting DOMAIN)"
            printf '\nNo account yet? Create the first admin:\n  sudo docker compose exec -u www-data app php artisan people:create-admin\n'
            return
        fi
        sleep 4
    done

    fail "It started, but http://$address does not answer. See what is wrong with:
  sudo docker compose logs --tail 50 web app"
}

# Starts the new version beside the running one, so the site never stops answering. The old one
# stops only once the new one is ready, after finishing the pages it is serving.
replace_app() {
    local old new status
    old=$(docker compose ps -aq app)

    if [[ -z $old ]]; then
        docker compose up -d --no-deps --wait app
        return
    fi

    docker compose up -d --no-deps --no-recreate --scale app="$(( $(wc -l <<< "$old") + 1 ))" app
    new=$(docker compose ps -aq app | grep -vxF "$old" || true)
    [[ -n $new ]] || fail 'The new version did not start. The old one is still running.'

    for _ in {1..75}; do
        status=$(docker inspect -f '{{.State.Health.Status}}' "$new" 2> /dev/null || echo gone)

        case $status in
            healthy)
                # Lets the web server start using it before the old one goes.
                sleep 3
                # PHP-FPM's graceful stop, sent directly so containers from before this script get it too.
                # shellcheck disable=SC2086 # One container ID per word.
                docker kill -s QUIT $old > /dev/null 2>&1 || true
                # shellcheck disable=SC2086
                timeout 130 docker wait $old > /dev/null 2>&1 || true
                # shellcheck disable=SC2086
                docker rm -f $old > /dev/null
                return
                ;;
            unhealthy|gone) break ;;
        esac

        sleep 2
    done

    docker compose logs --tail 30 app >&2 || true
    docker rm -f "$new" > /dev/null || true
    fail 'The new version did not start, so the old one is still running. Its log is above.'
}

# Remembers which version this is, and removes the one it replaced.
installed() {
    local version=
    rm -f .deployed

    if [[ -d .git ]]; then
        repo rev-parse HEAD > .deployed
        version=$(repo rev-parse --short HEAD)
        repo log -1 --format="$VERSION_FORMAT" > updates/version

        # What it just installed is no longer new.
        if [[ -f updates/available ]] && follows_github; then
            list_newer
        fi
    fi

    report "done" "$version" || true
    docker image prune -f --filter label=wais-ticket > /dev/null || true
}

restore() {
    [[ $EUID -eq 0 ]] || fail 'Use sudo: sudo ./deploy.sh restore <file>'
    [[ -f .env ]] || fail 'Install it first with sudo ./deploy.sh, then restore.'
    docker compose up -d --wait db scheduler > /dev/null

    if [[ -z ${1:-} ]]; then
        docker compose exec -T -u www-data scheduler php artisan backup:list
        fail 'Run it again with the file to restore: sudo ./deploy.sh restore <file>'
    fi

    local name
    name=$(basename "$1")

    # A file from somewhere else goes into the backup folder first.
    if [[ ! -f backups/$name ]]; then
        [[ -f $1 ]] || fail "There is no $1, and no $name in the backups folder."
        cp "$1" "backups/$name"
        docker compose exec -T scheduler chown www-data:www-data "/backups/$name"
    fi

    docker compose exec -u www-data scheduler php artisan backup:restore "$name"
    # Workers start fresh, with nothing from before the restore in memory.
    docker compose up -d --force-recreate --no-deps queue alerts scheduler live
}

ARGUMENTS=("$@")

main() {
    cd "$(dirname "${BASH_SOURCE[0]}")"

    case ${1:-} in
        '') deploy ;;
        auto-update) auto_update ;;
        from-github) from_github ;;
        restore) restore "${2:-}" ;;
        *) fail 'Use ./deploy.sh, sudo ./deploy.sh auto-update, or sudo ./deploy.sh restore <file>' ;;
    esac
}

main "$@"
exit
