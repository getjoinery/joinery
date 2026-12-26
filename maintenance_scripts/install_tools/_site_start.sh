#!/bin/bash
#
# _site_start.sh - a site container's start command (specs/site_container_engine.md D6).
#
# Version: 1.8 - before a line of the code volumes is read, the image's copy of the converger is asked whether root
#                may run them (--check-tree). Where it may not, the start is this image's alone: no script of the
#                site runs as root and nothing of its code is handed to root, and the site still serves.
#                Root's command, run every minute, becomes the image's copy where an older release left its own;
#                the logrotate file gets the site's name too, without which the converger's own log was never
#                rotated in a container
# Version: 1.7 - a step's own failure is a warning and never swallows an earlier one (each '|| true' had
#                ended the && chain's failure too); a failed first setup marks config/site_init_failed and
#                every later start refuses, before PostgreSQL is started, instead of starting with the site
#                half set up
# Version: 1.6 - a site whose first boot could not set the admin password (config/admin_password_not_set) tries
#                again at each start until it has one (_site_init.sh --admin-password-only)
# Version: 1.5 - once the site has its config, the first boot's inputs file (/etc/joinery/first_boot_inputs,
#               put in by install.sh) is removed: a container made for a site that already existed
#               never runs _site_init.sh, which is what reads and deletes it.
# Version: 1.4 - update_database runs as www-data, never as root: it loads every active plugin's code.
#               The cache directory is made the web user's before it instead of after. The run gets a
#               clean environment (root's carries the database superuser's password on some containers),
#               and a run that does not finish says so in the container's log.
# Version: 1.3 - root signs in to PostgreSQL by peer (specs/postgres_superuser_peer_auth.md): no
#               POSTGRES_PASSWORD is needed, and the first-boot trust dance that gave the role one is gone.
#               Right after PostgreSQL starts, _pg_admin.sh (scripts volume) puts the peer line in place,
#               which a base image built before it lacks, and signs root in: by peer, or with the env
#               file's password on a container whose site still signs in as postgres; such a site is given its
#               own role there (site_db_role.sh). A scripts volume older than the helper is started as before.
# Version: 1.2 - PostgreSQL is started by pg_ctl -w as postgres, with pg_ctlcluster's options and the
#               cluster's environment file, and the fixed three-second sleep after it goes (specs/
#               multi_tenant_host_hardening.md D9): pg_ctlcluster probes readiness with psql, which a
#               password-only cluster refuses, and gives up only after ten refusals half a second apart,
#               so a cluster ready in 0.3 s took 6.3 s to start. pg_ctl -w waits for the server's own
#               ready mark. The cluster's postgresql.conf names its data directory, hba, ident and pid
#               files, which pg_ctlcluster adds only when it does not. When pg_ctl stops waiting while
#               PostgreSQL is still recovering, the start waits on with no limit, and fails only once
#               PostgreSQL has stopped: a start that gave up would end the container mid-recovery, and
#               the next start would begin the recovery again (reviewer2 H5).
# Version: 1.1 - a quiet site (its state file, _site_state.sh) starts quiet: before cron and Apache
#                start, the quiet measures are asserted, which holds the scheduled-task cron file
#                just written and puts the web drop-in in place; a cron file still there stops the
#                start (specs/site_container_engine.md D9).
# Version: 1.0 - the start command Dockerfile.template carried inline as a shell-form CMD,
#                moved here unchanged so the image runs it in exec form: Podman's builder
#                stores a shell-form CMD for /bin/sh whatever SHELL says, and this command
#                is bash. Copied into the image at build (/usr/local/sbin/joinery-site-start),
#                so it is the image's, as the inline command was, not the scripts volume's.
#
# On first run _site_init.sh creates the database and configures the site. Every
# variable is quoted, so a password with special characters survives; set +H
# keeps a ! in one from being taken for history.

set +H && \
    echo "Container starting: SITENAME=${SITENAME}, DOMAIN=${DOMAIN_NAME}" && \
    if [ -z "${SITENAME}" ]; then echo "FATAL: SITENAME is empty"; exit 1; fi && \
    if [ ! -f "/var/www/html/${SITENAME}/public_html/VERSION" ]; then \
        echo "FATAL: no site code at /var/www/html/${SITENAME}/public_html"; \
        echo "       The code volume is mounted but empty. Seed it from a release"; \
        echo "       archive, or reinstall this site with install.sh."; \
        exit 1; \
    fi && \
    if [ -f "/var/www/html/${SITENAME}/config/site_init_failed" ]; then \
        echo "FATAL: ${SITENAME}'s first setup failed (config/site_init_failed); it does not start half set up. Run the install again with -y --wipe-data: nothing of this site is worth keeping."; exit 1; \
    fi && \
    if CODE_SAYS="$(bash /usr/local/lib/joinery/_plugin_installers_start.sh --check-tree "${SITENAME}" "/var/www/html/${SITENAME}" 2>&1)"; then CODE_OK=yes; else CODE_OK=""; \
        grep -qs -e "--check-tree)" /usr/local/sbin/joinery-host-converger || install -m 755 /usr/local/lib/joinery/_plugin_installers_start.sh /usr/local/sbin/joinery-host-converger; \
        echo "WARNING: ${CODE_SAYS}"; \
        echo "         ${SITENAME} starts with this image's own scripts; nothing of its code runs as root until a person has settled it (docs/deploy_and_upgrade.md, 'A site whose code the web server could write')"; \
    fi && \
    PG_IMAGE_MAJOR="$(ls -1 /usr/lib/postgresql 2>/dev/null | sort -n | tail -1)" && \
    PG_DATA_MAJORS="$(for v in /var/lib/postgresql/*/main/PG_VERSION; do [ -f "$v" ] && tr -cd '0-9' < "$v" && echo; done | sort -n | tr '\n' ' ')" && \
    if [ -n "${PG_DATA_MAJORS// /}" ] && [[ " ${PG_DATA_MAJORS}" != *" ${PG_IMAGE_MAJOR} "* ]]; then \
        echo "FATAL: the database on this volume is PostgreSQL ${PG_DATA_MAJORS% } and this image carries ${PG_IMAGE_MAJOR}."; \
        echo "       PostgreSQL was not started and the data is untouched. Move it with"; \
        echo "       maintenance_scripts/sysadmin_tools/rebase_site_container.sh on the host."; \
        exit 1; \
    fi && \
    PG_OWNER="$(id -u postgres):$(id -g postgres)" && \
    if [ "$(stat -c %u:%g /var/lib/postgresql)" != "${PG_OWNER}" ]; then \
        echo "The database volume belongs to another image's postgres user; handing it to this image's (${PG_OWNER})"; \
        chown -R postgres:postgres /var/lib/postgresql; \
    fi && \
    if [ "$(stat -c %g /var/log/postgresql)" != "$(id -g postgres)" ]; then \
        chown root:postgres /var/log/postgresql && chmod 1775 /var/log/postgresql && \
        find /var/log/postgresql -maxdepth 1 -type f -name '*.log' -exec chown postgres:adm {} +; \
    fi && \
    ([ -n "${CODE_OK}" ] && bash "/var/www/html/${SITENAME}/maintenance_scripts/sysadmin_tools/tune_postgres_memory.sh" --no-restart --container || true) && \
    install -d -o postgres -g postgres -m 2775 /var/run/postgresql && \
    PG_BIN="/usr/lib/postgresql/${PG_IMAGE_MAJOR}/bin" && PG_DATA="/var/lib/postgresql/${PG_IMAGE_MAJOR}/main" && \
    PG_ENV_FILE="/etc/postgresql/${PG_IMAGE_MAJOR}/main/environment" && \
    { ( set -a; [ ! -f "${PG_ENV_FILE}" ] || . "${PG_ENV_FILE}"; set +a; \
        exec runuser -u postgres -- setsid --wait "${PG_BIN}/pg_ctl" start -w -t 60 -s \
            -D "${PG_DATA}" -l "/var/log/postgresql/postgresql-${PG_IMAGE_MAJOR}-main.log" \
            -o "-c config_file=/etc/postgresql/${PG_IMAGE_MAJOR}/main/postgresql.conf" ) || \
      { PG_WAITED=0; \
        until pg_isready -q; do \
            if ! runuser -u postgres -- "${PG_BIN}/pg_ctl" status -D "${PG_DATA}" > /dev/null 2>&1; then \
                echo "FATAL: PostgreSQL stopped while starting; see /var/log/postgresql"; exit 1; \
            fi; \
            [ $((PG_WAITED % 30)) -ne 0 ] || echo "PostgreSQL is still recovering (${PG_WAITED} s past pg_ctl's wait); waiting"; \
            sleep 5; PG_WAITED=$((PG_WAITED + 5)); \
        done; }; } && \
    PG_ADMIN_HELPER="/var/www/html/${SITENAME}/maintenance_scripts/install_tools/_pg_admin.sh" && \
    if [ -z "${CODE_OK}" ]; then :; \
    elif [ -f "${PG_ADMIN_HELPER}" ]; then \
        . "${PG_ADMIN_HELPER}" && \
        { pg_peer_converge "" 1 || true; } && \
        if ! pg_admin_auth; then echo "FATAL: root cannot sign in to PostgreSQL as postgres"; exit 1; fi && \
        { pg_peer_gate_holds "" > /dev/null || pg_roles_for_held_sites "" || true; }; \
    else \
        echo "The scripts volume predates _pg_admin.sh; root signs in through this image's own peer line"; \
        export PGPASSWORD="${POSTGRES_PASSWORD:-}"; \
    fi && \
    if [ -z "${CODE_OK}" ]; then \
        if [ ! -f "/var/www/html/${SITENAME}/config/Globalvars_site.php" ]; then \
            echo "FATAL: ${SITENAME} is not set up yet, and what would set it up is code root may not run (above)"; exit 1; \
        fi; \
    elif [ ! -f "/var/www/html/${SITENAME}/config/Globalvars_site.php" ]; then \
        (cd "/var/www/html/${SITENAME}/maintenance_scripts/install_tools" && \
        ./_site_init.sh "${SITENAME}" "" "${DOMAIN_NAME}" --docker-mode) || \
        { mkdir -p "/var/www/html/${SITENAME}/config" && : > "/var/www/html/${SITENAME}/config/site_init_failed"; \
          echo "FATAL: ${SITENAME}'s first setup (_site_init.sh) failed; marked config/site_init_failed. Run the install again with -y --wipe-data: nothing of this site is worth keeping."; exit 1; }; \
    elif [ -f "/var/www/html/${SITENAME}/config/admin_password_not_set" ]; then \
        (cd "/var/www/html/${SITENAME}/maintenance_scripts/install_tools" && \
        ./_site_init.sh "${SITENAME}" "" "${DOMAIN_NAME}" --docker-mode --admin-password-only) || \
            echo "WARNING: the admin password could not be tried again; ${SITENAME}'s admin account is still locked"; \
    fi && \
    { rm -f /etc/joinery/first_boot_inputs 2>/dev/null || : > /etc/joinery/first_boot_inputs || \
        echo "WARNING: /etc/joinery/first_boot_inputs could not be removed or emptied"; } && \
    if [ -n "${CODE_OK}" ]; then \
    chown -R root:root "/var/www/html/${SITENAME}/public_html" "/var/www/html/${SITENAME}/maintenance_scripts" && \
    ([ -d "/var/www/html/${SITENAME}/vendor" ] && chown -R root:root "/var/www/html/${SITENAME}/vendor" || true) && \
    chown root:root "/var/www/html/${SITENAME}" && chmod 755 "/var/www/html/${SITENAME}" && \
    ([ -f "/var/www/html/${SITENAME}/config/Globalvars_site.php" ] && \
        chown root:www-data "/var/www/html/${SITENAME}/config/Globalvars_site.php" && \
        chmod 640 "/var/www/html/${SITENAME}/config/Globalvars_site.php" || true) && \
    find "/var/www/html/${SITENAME}/public_html" "/var/www/html/${SITENAME}/maintenance_scripts" -type d -exec chmod 755 {} + && \
    find "/var/www/html/${SITENAME}/public_html" "/var/www/html/${SITENAME}/maintenance_scripts" -type f -name '*.sh' -exec chmod 755 {} + && \
    find "/var/www/html/${SITENAME}/public_html" "/var/www/html/${SITENAME}/maintenance_scripts" -type f -not -name '*.sh' -exec chmod 644 {} +; fi && \
    { [ -z "${CODE_OK}" ] || bash "/var/www/html/${SITENAME}/maintenance_scripts/install_tools/_install_declared_dependencies.sh" "/var/www/html/${SITENAME}/public_html" || \
        echo "WARNING: ${SITENAME}'s declared dependencies were not all installed"; } && \
    { mkdir -p "/var/www/html/${SITENAME}/cache/static_pages" && \
        chown -R www-data:www-data "/var/www/html/${SITENAME}/cache" || \
        echo "WARNING: ${SITENAME}'s cache directory could not be made the web user's"; } && \
    { (cd "/var/www/html/${SITENAME}/public_html" && \
        runuser -u www-data -- env -i PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin HOME=/var/www LANG=C.UTF-8 php "/var/www/html/${SITENAME}/public_html/utils/update_database.php" 2>/dev/null) || \
        echo "WARNING: update_database did not finish as www-data (exit $?); ${SITENAME} starts on its database as it is"; } && \
    { [ -z "${CODE_OK}" ] || bash "/var/www/html/${SITENAME}/maintenance_scripts/install_tools/_reconcile_upgradable_assets.sh" || \
        echo "WARNING: ${SITENAME}'s upgradable assets were not reconciled"; } && \
    echo "* * * * * www-data php /var/www/html/${SITENAME}/public_html/utils/process_scheduled_tasks.php >> /var/www/html/${SITENAME}/logs/cron_scheduled_tasks.log 2>&1" > "/etc/cron.d/joinery-${SITENAME}" && \
    chmod 644 "/etc/cron.d/joinery-${SITENAME}" && \
    echo "" >> "/etc/cron.d/joinery-${SITENAME}" && \
    echo "0 2 * * * root /usr/sbin/logrotate /etc/logrotate.d/joinery-${SITENAME} > /dev/null 2>&1" > /etc/cron.d/logrotate-joinery && \
    chmod 644 /etc/cron.d/logrotate-joinery && \
    echo "" >> /etc/cron.d/logrotate-joinery && \
    if [ -n "${CODE_OK}" ]; then sed -e "s|{{SITE_ROOT}}|/var/www/html/${SITENAME}|g" -e "s|{{SITENAME}}|${SITENAME}|g" "/var/www/html/${SITENAME}/maintenance_scripts/install_tools/logrotate_joinery.conf" > "/etc/logrotate.d/joinery-${SITENAME}" && \
    chmod 644 "/etc/logrotate.d/joinery-${SITENAME}"; fi && \
    if [ -e "/etc/joinery/sites/${SITENAME}/state" ]; then \
        if [ -z "${CODE_OK}" ]; then echo "FATAL: ${SITENAME} is quiet, and what holds it quiet is code root may not run (above)"; exit 1; fi; \
        bash -c '. "$1" && site_state_init "$2" && site_state_assert "$(site_state_read)"' _ \
            "/var/www/html/${SITENAME}/maintenance_scripts/install_tools/_site_state.sh" "${SITENAME}" \
            || echo "${SITENAME} is quiet and a quiet measure did not hold; the converger asserts them again"; \
        if [ -e "/etc/cron.d/joinery-${SITENAME}" ]; then \
            echo "FATAL: ${SITENAME} is quiet and its scheduled-task cron file could not be held"; exit 1; \
        fi; \
    fi && \
    service cron start && \
    FPM_SERVICE="$(basename "$(ls -1 /etc/init.d/php*-fpm 2>/dev/null | sort -V | tail -1)")" && \
    if [ -z "${FPM_SERVICE}" ] || [ "${FPM_SERVICE}" = "." ]; then echo "FATAL: no php-fpm init script under /etc/init.d"; exit 1; fi && \
    ([ -n "${CODE_OK}" ] && bash "/var/www/html/${SITENAME}/maintenance_scripts/sysadmin_tools/tune_php_fpm.sh" --no-restart --container || true) && \
    service "${FPM_SERVICE}" start && \
    RUNNER="/var/www/html/${SITENAME}/maintenance_scripts/install_tools/_plugin_installers_start.sh" && \
    SUPERVISOR="/var/www/html/${SITENAME}/maintenance_scripts/install_tools/_site_supervisor.sh" && \
    if [ -z "${CODE_OK}" ]; then RUNNER=/usr/local/lib/joinery/_plugin_installers_start.sh; SUPERVISOR=/usr/local/lib/joinery/_site_supervisor.sh; fi && \
    { bash "${RUNNER}" "${SITENAME}" || \
        echo "WARNING: a plugin installer did not finish in ${SITENAME}; the next start runs it again"; } && \
    if [ -f "${SUPERVISOR}" ]; then exec bash "${SUPERVISOR}" "${SITENAME}"; else exec apache2ctl -D FOREGROUND; fi
# Reached only when a step of the chain above failed: a start that succeeds
# replaces this shell (exec) and never gets here.
echo "FATAL: ${SITENAME}'s start stopped: a step above failed; see the lines before this one"
exit 1
