#!/bin/sh
# Переводит кабинет жильца Ubilling в режим ОСББ: вход по логину или номеру
# лицевого счёта, скрытые логин и пароль, отключённые провайдерские разделы.
#
# Использование:
#   install/cabinet-osbb-mode.sh /путь/к/userstats
#
# Изменяет значения в config/userstats.ini; исходный файл сохраняется рядом
# с расширением .before-osbb. Повторный запуск безопасен.

set -e

US_DIR="$1"
INI="$US_DIR/config/userstats.ini"

if [ -z "$US_DIR" ] || [ ! -f "$INI" ]; then
    echo "Укажите каталог кабинета: install/cabinet-osbb-mode.sh /var/www/billing/userstats" >&2
    exit 1
fi

if [ ! -f "$INI.before-osbb" ]; then
    cp "$INI" "$INI.before-osbb"
fi

set_option() {
    # set_option ИМЯ ЗНАЧЕНИЕ — заменяет существующую строку или дописывает новую
    if grep -q "^$1[ ]*=" "$INI"; then
        sed -i.tmp "s|^$1[ ]*=.*|$1=$2|" "$INI" && rm -f "$INI.tmp"
    else
        echo "$1=$2" >> "$INI"
    fi
}

set_option OSBB_CABINET 1
set_option auth login
set_option LOGINHIDE 1
set_option PASSWORDSHIDE 1
set_option TC_ENABLED 0
set_option SC_ENABLED 0
set_option SP_ENABLED 0
set_option AF_ENABLED 0
set_option TRAFFIC_ENABLED 0
set_option PC_ENABLED 0
set_option ZL_ENABLED 0
set_option REMINDER_ENABLED 0
set_option PAYMENTS_ENABLED 0
set_option UBA_ENABLED 0

echo "Кабинет переведён в режим ОСББ. Исходные настройки: $INI.before-osbb"
