#!/bin/sh
# Установка модуля «ОСББ» в существующий Ubilling.
#
# Использование:
#   install/install.sh /путь/к/ubilling [имя_базы]
#
# Скрипт копирует файлы модуля, создаёт таблицы и добавляет настройки.
# Файлы ядра Ubilling не изменяются, кроме дописывания строк в
# config/alter.ini и config/plugins.ini. Повторный запуск безопасен.

set -e

UB_DIR="$1"
DB_NAME="${2:-stg}"
SELF_DIR="$(cd "$(dirname "$0")" && pwd)"
SRC_DIR="$SELF_DIR/../src"

if [ -z "$UB_DIR" ] || [ ! -f "$UB_DIR/config/alter.ini" ]; then
    echo "Укажите каталог Ubilling: install/install.sh /var/www/billing [имя_базы]" >&2
    exit 1
fi

echo "Копирую файлы модуля в $UB_DIR"
cp -R "$SRC_DIR/." "$UB_DIR/"

echo "Создаю таблицы в базе $DB_NAME"
mysql "$DB_NAME" < "$SELF_DIR/osbb.sql"

ALTER="$UB_DIR/config/alter.ini"
if ! grep -q "^OSBB_ENABLED" "$ALTER"; then
    echo "Добавляю настройки в config/alter.ini"
    cat >> "$ALTER" <<'EOF'

;Модуль ОСББ
OSBB_ENABLED=1
;ID услуги (раздел «Сети и услуги»), из сети которой помещениям выдаются служебные IP
OSBB_SERVICE_ID=
;Имя тарифа Stargazer с нулевой абонплатой, который назначается помещениям
OSBB_TARIFF=
EOF
fi

PLUGINS="$UB_DIR/config/plugins.ini"
if ! grep -q "^\[osbb\]" "$PLUGINS"; then
    echo "Добавляю вкладку в профиль абонента (config/plugins.ini)"
    cat >> "$PLUGINS" <<'EOF'

[osbb]
name = "OSBB"
icon = taskbar/home.jpg
need_right=OSBB
EOF
fi

echo "Готово. Заполните OSBB_SERVICE_ID и OSBB_TARIFF в config/alter.ini"
echo "и выдайте администраторам права OSBB и OSBBEDIT."
