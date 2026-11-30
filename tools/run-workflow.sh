#!/bin/bash
# Canonical source for /var/www/html/livehelperchat/cronjobs/workflow.sh.
# www-data cron starts this wrapper once a minute.
workflow_runner=$(/usr/bin/readlink -f "${BASH_SOURCE[0]}")
cd /var/www/html/livehelperchat/lhc_web || exit 1

if [[ "${1:-}" == "--locked-tick" ]]; then
    # The parent holds lhc-workflow.lock for both native commands. Keep the
    # webhook timestamp inside this lock so overlapping minute wrappers agree.
    webhook_now=$(/usr/bin/date +%s)
    webhook_last=0
    if [[ -r var/lhc-webhook-last-run ]]; then
        read -r webhook_last < var/lhc-webhook-last-run
    fi
    [[ "$webhook_last" =~ ^[0-9]+$ ]] || webhook_last=0
    if (( webhook_now - webhook_last >= 20 || webhook_now < webhook_last )); then
        printf '%s\n' "$webhook_now" > var/lhc-webhook-last-run
        /usr/bin/php cron.php -s site_admin -c cron/webhook
    fi
    /usr/bin/php cron.php -s site_admin -c cron/workflow
    exit $?
fi

# Hold the existing lock for the full PHP runs, preserving the five-second
# workflow pause and the existing one-minute wrapper lifetime.
while (( SECONDS < 60 )); do
    /usr/bin/flock --nonblock --no-fork var/lhc-workflow.lock \
        /bin/bash "$workflow_runner" --locked-tick \
        >/dev/null 2>>workflow_errors.log
    sleep 5
done
