#!/bin/zsh

set -eu
cd "${0:A:h}/.."

selection="${1:-}"
runner="${2:---dusk}"
groups=()
case "$selection" in
    TC06-0[1-9]|TC06-1[0-9]|TC06-2[01]|TS06-0[1-9]|TS06-1[0-3])
        groups=(--group "$selection")
        ;;
    all)
        ;;
    *)
        print -u2 'Gunakan zsh scripts/test-pbi6-case.zsh <TC06-01…TC06-21 | TS06-01…TS06-13 | all> [--dusk|--phpunit].'
        exit 2
        ;;
esac

if (( $# > 2 )) || [[ "$runner" != --dusk && "$runner" != --phpunit ]]; then
    print -u2 'Pilih satu ID dan mode --dusk atau --phpunit.'
    exit 2
fi

unset DB_HOST DB_PORT DB_SOCKET DB_USERNAME DB_PASSWORD DB_URL
export APP_ENV=testing DB_CONNECTION=mysql DB_URL=''

local_config=storage/app/st-8-dusk.local.zsh
if [[ -f "$local_config" ]]; then
    source "$local_config"
fi

if [[ "$runner" == --phpunit ]]; then
    export DB_DATABASE=safetrack_test
    exec php vendor/bin/phpunit \
        tests/Feature/RoleBasedAccessTest.php \
        tests/Feature/AccountSessionTerminationTest.php \
        tests/Feature/UserRoleManagementTest.php \
        "${groups[@]}"
fi

export APP_URL=http://127.0.0.1:8019
export DUSK_DRIVER_URL=http://127.0.0.1:9515
export DUSK_BROWSER=chrome
export DUSK_HEADLESS="${DUSK_HEADLESS:-false}"
export DB_DATABASE=safetrack_dusk SESSION_DRIVER=database

if ! curl -fsS --max-time 5 -o /dev/null "$APP_URL/login" ||
   ! curl -fsS --max-time 5 -o /dev/null "$DUSK_DRIVER_URL/status"; then
    print -u2 'Periksa server Laravel Dusk di port 8019, database safetrack_dusk, dan ChromeDriver di port 9515.'
    exit 1
fi

artifact_root="storage/app/dusk-artifacts/st-8-per-case/$selection"
mkdir -p "$artifact_root"
DUSK_ARTIFACTS="$(mktemp -d "$artifact_root/run.XXXXXX")"
export DUSK_ARTIFACTS

print "$selection · Laravel Dusk"
print "Screenshot tersimpan di $DUSK_ARTIFACTS/screenshots"
exec php vendor/bin/phpunit -c phpunit.dusk.xml \
    --testsuite 'PBI6 Browser' "${groups[@]}" \
    --log-junit "$DUSK_ARTIFACTS/results.xml"
