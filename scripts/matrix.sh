#!/usr/bin/env bash
#
# Run the test suite against every supported Laravel and PHP pairing in Docker,
# the same matrix as .github/workflows/tests.yml.
#
#   scripts/matrix.sh                 every cell
#   scripts/matrix.sh 10              only the Laravel 10 cells
#   scripts/matrix.sh 13 mysql        only cells whose label contains both words
#
# Each cell gets a throwaway copy of the tracked files, so the working tree and
# its vendor folder are never touched. MySQL, MariaDB and PostgreSQL containers
# are started only when a selected cell needs them, and removed on exit.
#
# Environment:
#   MATRIX_TMP     where the throwaway copies and logs go (default: a new temp dir)
#   MATRIX_KEEP=1  keep the copies after the run (logs are always kept)
#   PHP_NEWEST     newest PHP image to test Laravel 13 on (default: 8.6)
#   DB_WAIT        seconds to wait for a database container to start (default: 600)

set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_NEWEST="${PHP_NEWEST:-8.6}"
TMP="${MATRIX_TMP:-$(mktemp -d "${TMPDIR:-/tmp}/r3-site-health-matrix.XXXXXX")}"
RUN_ID="r3sh-matrix-$$"
NETWORK="$RUN_ID"
DB_PASSWORD="matrix"
DB_NAME="r3_health"

# laravel  php  database  dependencies
CELLS="
10 8.1 sqlite highest
10 8.3 sqlite highest
10 8.1 sqlite lowest
11 8.2 sqlite highest
11 8.4 sqlite highest
11 8.2 sqlite lowest
12 8.2 sqlite highest
12 8.4 sqlite highest
12 8.2 sqlite lowest
13 8.3 sqlite highest
13 $PHP_NEWEST sqlite highest
13 8.3 sqlite lowest
10 8.1 mysql highest
10 8.1 mariadb highest
13 $PHP_NEWEST mysql highest
13 $PHP_NEWEST mariadb highest
13 $PHP_NEWEST pgsql highest
"

mkdir -p "$TMP/logs" "$TMP/composer-cache"
STARTED=""

cleanup() {
    for name in $STARTED; do
        docker rm -f -v "$name" >/dev/null 2>&1
    done
    docker network rm "$NETWORK" >/dev/null 2>&1
    if [ "${MATRIX_KEEP:-0}" != "1" ]; then
        rm -rf "$TMP"/cell-*
    fi
}
trap cleanup EXIT
trap 'exit 130' INT TERM

selected() {
    local label="$1" word
    shift
    for word in "$@"; do
        case " $label " in
            *" $word "*) ;;
            *) return 1 ;;
        esac
    done
    return 0
}

image_for() {
    local php="$1" tag="r3-site-health-matrix:php$1"
    if ! docker image inspect "$tag" >/dev/null 2>&1; then
        echo "Building $tag" >&2
        docker build -q -t "$tag" - >/dev/null <<EOF || return 1
FROM php:$php-cli
RUN apt-get update -qq \\
    && apt-get install -y -qq --no-install-recommends unzip git libpq-dev >/dev/null \\
    && rm -rf /var/lib/apt/lists/* \\
    && docker-php-ext-install pdo_mysql pdo_pgsql >/dev/null
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1 COMPOSER_HOME=/composer
EOF
    fi
    echo "$tag"
}

start_database() {
    local kind="$1" name="$RUN_ID-$1" image
    case " $STARTED " in *" $name "*) return 0 ;; esac

    docker network inspect "$NETWORK" >/dev/null 2>&1 || docker network create "$NETWORK" >/dev/null

    local ready
    case "$kind" in
        mysql)
            image="mysql:8"
            docker run -d --name "$name" --network "$NETWORK" --network-alias "$kind" \
                -e MYSQL_ROOT_PASSWORD="$DB_PASSWORD" -e MYSQL_DATABASE="$DB_NAME" "$image" >/dev/null || return 1
            # Query over TCP: the socket answers during initialisation, before the real server is up.
            ready="mysql -h127.0.0.1 -uroot -p$DB_PASSWORD -e 'select 1' $DB_NAME"
            ;;
        mariadb)
            image="mariadb:11"
            docker run -d --name "$name" --network "$NETWORK" --network-alias "$kind" \
                -e MARIADB_ROOT_PASSWORD="$DB_PASSWORD" -e MARIADB_DATABASE="$DB_NAME" "$image" >/dev/null || return 1
            ready="mariadb -h127.0.0.1 -uroot -p$DB_PASSWORD -e 'select 1' $DB_NAME"
            ;;
        pgsql)
            image="postgres:17"
            docker run -d --name "$name" --network "$NETWORK" --network-alias "$kind" \
                -e POSTGRES_PASSWORD="$DB_PASSWORD" -e POSTGRES_DB="$DB_NAME" "$image" >/dev/null || return 1
            ready="psql -h127.0.0.1 -Upostgres -c 'select 1' $DB_NAME"
            ;;
    esac
    STARTED="$STARTED $name"

    echo "Waiting for $image" >&2
    local waited=0
    until docker exec -e PGPASSWORD="$DB_PASSWORD" "$name" sh -c "$ready" >/dev/null 2>&1; do
        waited=$((waited + 3))
        if [ "$waited" -gt "${DB_WAIT:-600}" ]; then
            echo "$image did not become ready" >&2
            return 1
        fi
        sleep 3
    done
}

run_cell() {
    local laravel="$1" php="$2" db="$3" deps="$4"
    local slug="laravel$laravel-php$php-$db-$deps"
    local dir="$TMP/cell-$slug" log="$TMP/logs/$slug.log"
    local image update phpunit network_args="" env_args=""

    image="$(image_for "$php")" || return 1

    rm -rf "$dir" && mkdir -p "$dir"
    (cd "$ROOT" && git ls-files -z --cached --others --exclude-standard | while IFS= read -r -d '' f; do
        [ -e "$f" ] || continue
        mkdir -p "$dir/$(dirname "$f")"
        cp "$f" "$dir/$f"
    done)

    update="composer update --with illuminate/support:^$laravel --prefer-dist --no-progress"
    [ "$deps" = "lowest" ] && update="$update --prefer-lowest --prefer-stable"

    # Composer 2.9 and newer refuses to install releases with known security
    # advisories. Laravel 10 and 11 no longer get security fixes, so every
    # release of them (and of Carbon 2, which Laravel 10 needs) is refused, and
    # the lowest-dependency cells install old releases on purpose. Those cells
    # switch the block off for their throwaway install; the others keep it on.
    if [ "$laravel" -le 11 ] || [ "$deps" = "lowest" ]; then
        env_args="-e COMPOSER_NO_SECURITY_BLOCKING=1"
    fi

    phpunit="vendor/bin/phpunit"
    if [ "$db" != "sqlite" ]; then
        start_database "$db" || return 1
        # Laravel 10 has no mariadb driver: it talks to MariaDB through the mysql one.
        local connection="$db"
        [ "$laravel" = "10" ] && connection="mysql"
        network_args="--network $NETWORK"
        local port="3306" user="root"
        if [ "$db" = "pgsql" ]; then
            port="5432"
            user="postgres"
        else
            # The MySQL and MariaDB tests must run here, not be skipped.
            phpunit="$phpunit --fail-on-skipped"
        fi
        env_args="$env_args -e DB_CONNECTION=$connection -e DB_HOST=$db -e DB_PORT=$port -e DB_DATABASE=$DB_NAME -e DB_USERNAME=$user -e DB_PASSWORD=$DB_PASSWORD"
    fi

    # shellcheck disable=SC2086
    docker run --rm $network_args $env_args \
        -v "$dir:/app" -v "$TMP/composer-cache:/composer/cache" -w /app "$image" \
        sh -c "php -v | head -n 1 && $update && composer show | grep -E '^(laravel/framework|orchestra/testbench|phpunit/phpunit|nesbot/carbon) ' && $phpunit" \
        >"$log" 2>&1
}

pass=0
fail=0
summary=""

while read -r laravel php db deps; do
    [ -z "${laravel:-}" ] && continue
    label="$laravel $php $db $deps"
    selected "$label" "$@" || continue

    printf 'Laravel %-3s PHP %-4s %-8s %-8s ' "$laravel" "$php" "$db" "$deps"
    if run_cell "$laravel" "$php" "$db" "$deps" </dev/null; then
        echo "pass"
        pass=$((pass + 1))
        summary="$summary| $laravel | $php | $db | $deps | pass |\n"
    else
        echo "FAIL  (see $TMP/logs/laravel$laravel-php$php-$db-$deps.log)"
        fail=$((fail + 1))
        summary="$summary| $laravel | $php | $db | $deps | FAIL |\n"
    fi
done <<EOF
$CELLS
EOF

echo
echo "| Laravel | PHP | Database | Dependencies | Result |"
echo "|---|---|---|---|---|"
printf '%b' "$summary"
echo
echo "$pass passed, $fail failed. Logs: $TMP/logs"

[ "$fail" -eq 0 ] && [ "$pass" -gt 0 ]
