#!/bin/bash

# A separate package identity is the principal safety barrier. Check before
# operating on any app data, credentials, webserver or scheduler.
lab_guard() {
    [[ "${app:-}" == "easyappointments-lab" ]] || {
        echo "Refusing to operate on an instance other than easyappointments-lab." >&2
        exit 1
    }
    [[ "${install_dir:-}" == "/var/www/easyappointments-lab" ]] || {
        echo "Unexpected application directory; refusing operation." >&2
        exit 1
    }
    [[ "${domain:-}" != "rdv.owavi.com" ]] || {
        echo "The production domain rdv.owavi.com is reserved." >&2
        exit 1
    }
}

lab_database_guard() {
    # YunoHost normalizes dashes to underscores for MariaDB identifiers.
    [[ "${db_name:-}" == "easyappointments_lab" || "${db_name:-}" == "easyappointments-lab" ]] &&
    [[ "${db_user:-}" == "easyappointments_lab" || "${db_user:-}" == "easyappointments-lab" ]] || {
        echo "Unexpected database identity; refusing operation." >&2
        exit 1
    }
}

lab_stop_workers() {
    # Stop timers before services to prevent a trigger while updating.
    local worker
    for worker in sync notifications; do
        systemctl disable --now "$app-$worker.timer" 2>/dev/null || true
        systemctl stop "$app-$worker.service" 2>/dev/null || true
    done
    rm -f "/etc/yunohost/apps/$app/workers-approved"
}

lab_install_workers() {
    local worker suffix
    for worker in sync notifications; do
        for suffix in service timer; do
            ynh_config_add --template="$worker.$suffix" --destination="/etc/systemd/system/$app-$worker.$suffix"
        done
    done
    systemctl daemon-reload
}

lab_remove_workers() {
    lab_stop_workers
    local worker
    for worker in sync notifications; do
        rm -f "/etc/systemd/system/$app-$worker.service" "/etc/systemd/system/$app-$worker.timer"
    done
    systemctl daemon-reload
}
