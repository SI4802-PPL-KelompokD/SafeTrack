#!/bin/zsh
set -euo pipefail
cd "${0:A:h}/.."

suite="$1"
shift
case "$suite" in
    st3) feature=ShiftManagementTest; browser=ShiftKerjaTest ;;
    st7) feature=AuthTest; browser=LoginLogoutTest ;;
    st27) feature=Pbi23SapCalculationTest; browser=Pbi23SapCalculationBrowserTest ;;
    st28) feature=Pbi24KonversiPoinSapTest; browser=Pbi24KonversiPoinSapBrowserTest ;;
    *) exit 2 ;;
esac

web_pid=''
function cleanup_xampp() {
    if [[ -n "$web_pid" ]]; then
        kill "$web_pid" 2>/dev/null || true
        wait "$web_pid" 2>/dev/null || true
    fi
}
trap cleanup_xampp EXIT
trap 'exit 130' INT TERM

export XAMPP_TEST_TABLE_PREFIX="${suite}_$(openssl rand -hex 6)_"
export APP_ENV=testing APP_DEBUG=false
export APP_KEY="base64:$(openssl rand -base64 32)"
export DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 DB_URL='' DB_SOCKET=''
export DB_DATABASE=safetrack_dusk DB_USERNAME=root DB_PASSWORD=''
export QUEUE_CONNECTION=sync MAIL_MAILER=array BCRYPT_ROUNDS=4
export SESSION_DRIVER=database SESSION_COOKIE="${suite}_$$"
export DUSK_ARTIFACTS="storage/app/dusk-artifacts/$suite/$(date +%Y%m%d-%H%M%S)"
mkdir -p "$DUSK_ARTIFACTS"
export APP_CONFIG_CACHE="$PWD/$DUSK_ARTIFACTS/config.php"
print "MySQL XAMPP $DB_HOST:$DB_PORT/$DB_DATABASE ($XAMPP_TEST_TABLE_PREFIX)"
vendor/bin/phpunit -c phpunit.dusk.xml "tests/Feature/$feature.php" "$@" 2>&1 | tee "$DUSK_ARTIFACTS/phpunit.log"

export CACHE_STORE=file CACHE_PREFIX="$SESSION_COOKIE"
export DUSK_BROWSER=chrome DUSK_HEADLESS="${DUSK_HEADLESS:-false}"
export DUSK_DRIVER_URL="${DUSK_DRIVER_URL:-http://127.0.0.1:9515}"
export DUSK_CASE_SECONDS="${DUSK_CASE_SECONDS:-30}"
case "$DUSK_CASE_SECONDS" in
    0|20|30) ;;
    *) print -u2 'DUSK_CASE_SECONDS harus 20, 30 atau 0 untuk mode cepat.'; exit 2 ;;
esac
port=$(php -r '$s = stream_socket_server("tcp://127.0.0.1:0"); echo explode(":", stream_socket_get_name($s, false))[1];')
export APP_URL="http://127.0.0.1:$port"
(
    cd public
    if [[ "$suite" == st28 ]]; then
        export LOG_CHANNEL=stderr LOG_STDERR_FORMATTER='Monolog\Formatter\JsonFormatter'
    fi
    if [[ "$suite" == st27 || "$suite" == st28 ]]; then
        export SESSION_EXPIRE_ON_CLOSE=true
        exec php -S "127.0.0.1:$port" ../scripts/pbi23-dusk-server.php
    fi
    exec php -S "127.0.0.1:$port" ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
) >"$DUSK_ARTIFACTS/http.log" 2>&1 &
web_pid=$!
for attempt in {1..50}; do
    kill -0 "$web_pid"
    if curl -fs -o /dev/null "$APP_URL/icons/safetrack-192.svg"; then
        break
    fi
    sleep 0.1
done
kill -0 "$web_pid"
print "Bukti Dusk di $DUSK_ARTIFACTS/screenshots"
vendor/bin/phpunit -c phpunit.dusk.xml "tests/Browser/$browser.php" "$@" 2>&1 | tee "$DUSK_ARTIFACTS/dusk.log"
