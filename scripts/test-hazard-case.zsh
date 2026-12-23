#!/bin/zsh

set -eu
cd "${0:A:h}/.."

test_case="${1:-}"
test_case="${test_case:u}"
test_case="${test_case/_/-}"
case "$test_case" in
    TC14-13)
        # The feature test simulates the failed write without a MySQL trigger.
        runner=feature
        filter='tc14_13_'
        ;;
    TC14-0[1-9]|TC14-1[0-5]|TC15-01|TC15-0[4-9]|TC15-1[0-7])
        runner=dusk
        filter="${test_case:l}"
        filter="${filter/-/_}_"
        ;;
    TC15-02)
        runner=dusk
        filter='saves_decision_and_shows_result_on_reload#0'
        ;;
    TC15-03)
        runner=dusk
        filter='saves_decision_and_shows_result_on_reload#1'
        ;;
    *)
        print -u2 'Gunakan zsh scripts/test-hazard-case.zsh <TC14-01…TC14-15 | TC15-01…TC15-17> [opsi PHPUnit].'
        exit 2
        ;;
esac
shift

if [[ "$runner" == dusk ]]; then
    pbi="${test_case[3,4]}"
    suite=(-c phpunit.dusk.xml --testsuite "PBI$pbi Browser")
else
    suite=(tests/Feature/Pbi14HazardStatusTest.php)
fi

export PAO_DISABLE=1
if (( $# == 1 )) && [[ "$1" == --list-tests ]]; then
    exec php vendor/bin/phpunit "${suite[@]}" --filter "$filter" "$@"
fi

container="${SAFETRACK_TEST_MYSQL_CONTAINER:-safetrack-st19-testdox}"
if ! mysql_binding="$(docker port "$container" 3306/tcp)" || [[ "$mysql_binding" != 127.0.0.1:<-> ]]; then
    print -u2 "Container MySQL uji $container perlu aktif dengan port MySQL terikat ke 127.0.0.1."
    exit 1
fi

export APP_ENV=testing DB_CONNECTION=mysql DB_HOST=127.0.0.1
export DB_PORT="${mysql_binding##*:}" DB_URL='' DB_SOCKET=''
if ! DB_USERNAME="$(docker exec "$container" printenv MYSQL_USER)" ||
   ! DB_PASSWORD="$(docker exec "$container" printenv MYSQL_PASSWORD)" ||
   [[ -z "$DB_USERNAME" || -z "$DB_PASSWORD" ]]; then
    print -u2 "MYSQL_USER dan MYSQL_PASSWORD perlu tersedia di container $container."
    exit 1
fi
export DB_USERNAME DB_PASSWORD QUEUE_CONNECTION=sync CACHE_STORE=array MAIL_MAILER=array

artifact_root="storage/app/dusk-artifacts/test-per-case/$test_case"
mkdir -p "$artifact_root"
artifact_dir="$(mktemp -d "$artifact_root/run.XXXXXX")"
arguments=("${suite[@]}" --filter "$filter" --testdox --log-junit "$artifact_dir/results.xml" "$@")
print "$test_case · $runner"
print "Hasil tersimpan di $artifact_dir"

if [[ "$runner" == feature ]]; then
    export DB_DATABASE=safetrack_test SESSION_DRIVER=array
    exec php vendor/bin/phpunit "${arguments[@]}"
fi

export DB_DATABASE=safetrack_dusk SESSION_DRIVER=database SESSION_COOKIE=safetrack_hazard_case
export DUSK_DRIVER_URL="${DUSK_DRIVER_URL:-http://127.0.0.1:19519}" DUSK_BROWSER=chrome
export DUSK_HEADLESS="${DUSK_HEADLESS:-false}" DUSK_ARTIFACTS="$artifact_dir"

if ! curl -fsS --max-time 3 -o /dev/null "$DUSK_DRIVER_URL/status"; then
    print -u2 "Jalankan ChromeDriver di $DUSK_DRIVER_URL atau isi DUSK_DRIVER_URL dengan alamat ChromeDriver yang aktif."
    exit 1
fi

port="${SAFETRACK_DUSK_PORT:-8034}"
export APP_URL="http://127.0.0.1:$port"
router="$PWD/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php"
(
    cd public
    PHP_CLI_SERVER_WORKERS=4 exec php -S "127.0.0.1:$port" "$router"
) > "$artifact_dir/laravel.log" 2>&1 &
server_pid=$!

cleanup_server() {
    pkill -TERM -P "$server_pid" 2>/dev/null || true
    kill "$server_pid" 2>/dev/null || true
    wait "$server_pid" 2>/dev/null || true
}
trap cleanup_server EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

for attempt in {1..30}; do
    if ! kill -0 "$server_pid" 2>/dev/null; then
        break
    fi
    if curl -fs --max-time 2 -o /dev/null "$APP_URL/login"; then
        php vendor/bin/phpunit "${arguments[@]}"
        exit $?
    fi
    sleep 0.2
done

print -u2 "Laravel uji gagal aktif di $APP_URL. Periksa $artifact_dir/laravel.log."
exit 1
