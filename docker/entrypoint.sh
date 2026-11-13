#!/bin/bash
# Запуск демонстрационной сборки: MariaDB, Stargazer, Ubilling, OpenPayz, кабинет жильца.
set -e

UB=/var/www/billing
SRC=/opt/osbb_billing
DB=stg
DB_USER=mylogin
DB_PASS=newpassword
# ключ удалённого API записан в тестовых данных (таблица ubstats)
API_KEY=UBf3e118beff43682267f28cdf76c5e9ff

log() { echo "[osbb-demo] $*"; }

set_ini() {
    # set_ini ФАЙЛ ИМЯ ЗНАЧЕНИЕ — заменяет строку настройки или дописывает её
    if grep -q "^$2[ ]*=" "$1"; then
        sed -i "s|^$2[ ]*=.*|$2=$3|" "$1"
    else
        echo "$2=$3" >> "$1"
    fi
}

# --- база данных ---
mkdir -p /run/mysqld && chown mysql:mysql /run/mysqld
chown -R mysql:mysql /var/lib/mysql
if [ ! -d /var/lib/mysql/mysql ]; then
    log "создаю служебные таблицы MariaDB"
    mariadb-install-db --user=mysql --datadir=/var/lib/mysql >/dev/null
fi
mysqld_safe --user=mysql >/var/log/mysqld_safe.log 2>&1 &
for i in $(seq 1 60); do
    mysqladmin ping >/dev/null 2>&1 && break
    sleep 1
done
mysqladmin ping >/dev/null 2>&1 || { log "MariaDB не запустилась"; cat /var/log/mysqld_safe.log; exit 1; }

if ! mysql -Nse "SHOW DATABASES LIKE '$DB'" | grep -q "$DB"; then
    log "загружаю тестовые данные"
    mysql -e "CREATE DATABASE \`$DB\` CHARACTER SET utf8 COLLATE utf8_general_ci"
    gunzip -c "$SRC/docker/demo.sql.gz" | mysql --default-character-set=utf8mb4 "$DB"
fi
mysql -e "CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS'; GRANT ALL PRIVILEGES ON \`$DB\`.* TO '$DB_USER'@'localhost'; FLUSH PRIVILEGES"

# --- модуль ОСББ и настройки ---
log "устанавливаю модуль ОСББ"
sh "$SRC/install/install.sh" "$UB" "$DB" "$UB/openpayz" >/dev/null
sh "$SRC/install/cabinet-osbb-mode.sh" "$UB/userstats" >/dev/null

set_ini "$UB/config/alter.ini" OPENPAYZ_SUPPORT 1
set_ini "$UB/config/alter.ini" UBCACHE_STORAGE files
set_ini "$UB/config/alter.ini" OSBB_SERVICE_ID 1
set_ini "$UB/config/alter.ini" OSBB_TARIFF OSBB
set_ini "$UB/config/alter.ini" OSBB_CABINET_URL '"http://localhost:8082/"'
set_ini "$UB/config/billing.ini" PING /usr/bin/ping
set_ini "$UB/userstats/config/userstats.ini" API_URL '"http://127.0.0.1:8080/"'
set_ini "$UB/userstats/config/userstats.ini" API_KEY "\"$API_KEY\""

PRIVAT_CFG="$UB/openpayz/frontend/osbbprivat/config.php"
if [ ! -f "$PRIVAT_CFG" ]; then
    cat > "$PRIVAT_CFG" <<'PHP'
<?php
// демонстрационные секреты: в рабочей установке замените своими
return array(
    'agents' => array(
        1 => array('secret' => 'demo-secret-osbb-0001', 'company_code' => ''),
        2 => array('secret' => 'demo-secret-osbb-0002', 'company_code' => ''),
    ),
    'allowed_ips' => array(),
    'service_code' => '1',
);
PHP
fi

# файлы тестовых документов ОСББ (записи о них есть в тестовых данных)
mkdir -p "$UB/content/documents/osbb"
cp -n "$SRC"/docker/demo-content/documents/osbb/* "$UB/content/documents/osbb/" 2>/dev/null || true

# администратор только с правом просмотра (ревизионная комиссия): revizor / revizor1
if [ ! -f "$UB/content/users/revizor" ]; then
    php -r '$d = unserialize(file_get_contents($argv[1] . "/admin")); $d["admin"] = "|OSBB|"; $d["username"] = "revizor"; $d["nickname"] = "Revizor"; $d["password"] = md5("revizor1"); file_put_contents($argv[1] . "/revizor", serialize($d));' "$UB/content/users"
fi

# --- Stargazer ---
rm -f /var/run/stargazer.pid
stargazer
sleep 2
pgrep -x stargazer >/dev/null || log "ВНИМАНИЕ: Stargazer не запустился, регистрация помещений и начисления работать не будут"

# --- веб ---
export PHP_CLI_SERVER_WORKERS=4
(cd "$UB" && exec php -S 0.0.0.0:8080 >/var/log/php-billing.log 2>&1) &
(cd "$UB/openpayz" && exec php -S 0.0.0.0:8081 >/var/log/php-openpayz.log 2>&1) &
(cd "$UB/userstats" && exec php -S 0.0.0.0:8082 >/var/log/php-cabinet.log 2>&1) &

# --- ежедневные задачи: начисление 1-го числа, рассылка квитанций и напоминаний ---
(
    last=""
    while true; do
        sleep 600
        today=$(date +%F)
        if [ "$(date +%H)" -ge 9 ] && [ "$last" != "$today" ]; then
            last="$today"
            curl -s -m 300 "http://127.0.0.1:8080/?module=remoteapi&key=$API_KEY&action=osbbcharge" >>/var/log/osbb-tasks.log 2>&1 || true
            curl -s -m 300 "http://127.0.0.1:8080/?module=remoteapi&key=$API_KEY&action=osbbnotify" >>/var/log/osbb-tasks.log 2>&1 || true
            echo " [$today]" >>/var/log/osbb-tasks.log
        fi
    done
) &

log "готово"
log "биллинг:        http://localhost:8080  (admin / demo; только просмотр: revizor / revizor1)"
log "кабинет жильца: http://localhost:8082"
log "OpenPayz:       http://localhost:8081"

stop() {
    log "останавливаю"
    pkill -x stargazer || true
    mysqladmin shutdown || true
    exit 0
}
trap stop TERM INT
while true; do
    sleep 5 &
    wait $!
    mysqladmin ping >/dev/null 2>&1 || { log "MariaDB остановилась"; exit 1; }
done
