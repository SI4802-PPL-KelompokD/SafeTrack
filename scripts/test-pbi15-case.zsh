#!/bin/zsh

set -eu
cd "${0:A:h}/.."

test_case="${1:-}"
case "$test_case" in
    TC15-01|TC15-04|TC15-05|TC15-16)
        runner=dusk
        filter="tc15_${test_case#TC15-}"
        ;;
    TC15-02)
        runner=dusk
        filter='saves_decision_and_shows_result_on_reload#0'
        ;;
    TC15-03)
        runner=dusk
        filter='saves_decision_and_shows_result_on_reload#1'
        ;;
    TC15-06)
        runner=feature
        filter='invalid_input_keeps_submission_pending#2'
        ;;
    TC15-07|TC15-08|TC15-09|TC15-10|TC15-11|TC15-12|TC15-13|TC15-14|TC15-15)
        runner=feature
        filter="tc15_${test_case#TC15-}"
        ;;
    *)
        print -u2 'Gunakan zsh scripts/test-pbi15-case.zsh TC15-01 sampai TC15-16.'
        exit 2
        ;;
esac
shift

container=safetrack-st19-terminal
if ! mysql_binding="$(docker port "$container" 3306/tcp)" || [[ "$mysql_binding" != 127.0.0.1:<-> ]]; then
    print -u2 'MySQL uji safetrack-st19-terminal belum aktif di Docker Desktop.'
    exit 1
fi
export APP_ENV=testing DB_CONNECTION=mysql DB_HOST=127.0.0.1
export DB_PORT="${mysql_binding##*:}" DB_USERNAME=safetrack_qa DB_URL='' DB_SOCKET=''
if ! DB_PASSWORD="$(docker exec "$container" printenv MYSQL_PASSWORD)" || [[ -z "$DB_PASSWORD" ]]; then
    print -u2 'Kredensial MySQL uji tidak tersedia dari container.'
    exit 1
fi
export DB_PASSWORD
export QUEUE_CONNECTION=sync CACHE_STORE=array MAIL_MAILER=array

if [[ "$runner" == feature ]]; then
    export DB_DATABASE=safetrack_test SESSION_DRIVER=array
    exec vendor/bin/phpunit --filter "$filter" \
        tests/Feature/Pbi15HazardResolutionVerificationTest.php \
        tests/Feature/Pbi15HazardResolutionConcurrencyTest.php "$@"
fi

export DB_DATABASE=safetrack_dusk SESSION_DRIVER=database SESSION_COOKIE=safetrack_st19_terminal
export APP_URL=http://127.0.0.1:8025 DUSK_DRIVER_URL=http://127.0.0.1:9515
export DUSK_BROWSER=chrome DUSK_HEADLESS="${DUSK_HEADLESS:-false}"
export DUSK_PBI15_STEP_MS="${DUSK_PBI15_STEP_MS:-3000}"
export DUSK_ARTIFACTS="storage/app/dusk-artifacts/pbi15-terminal/mandiri/$test_case/$(date +%Y%m%d-%H%M%S)"

if ! curl -fsS -o /dev/null "$APP_URL/login" || ! curl -fsS -o /dev/null "$DUSK_DRIVER_URL/status"; then
    print -u2 'Pastikan Laravel pengujian di port 8025 dan ChromeDriver di port 9515 aktif.'
    exit 1
fi

mkdir -p "$DUSK_ARTIFACTS"
print "Screenshot: $DUSK_ARTIFACTS/screenshots"
exec vendor/bin/phpunit -c phpunit.dusk.xml --testsuite 'PBI15 Browser' --filter "$filter" "$@"
