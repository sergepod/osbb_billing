#!/bin/sh
# Переводит кабинет жильца Ubilling в режим ОСББ: вход по логину или номеру
# лицевого счёта, скрытые логин и пароль, отключённые провайдерские разделы,
# меню из страниц ОСББ (каждую можно скрыть опцией OSBB_MENU_* = 0).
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

set_default() {
    # set_default ИМЯ ЗНАЧЕНИЕ — дописывает опцию, только если её ещё нет
    if ! grep -q "^$1[ ]*=" "$INI"; then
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
# разделы кабинета, которые заменяют страницы ОСББ или не нужны ОСББ
for opt in AN_ENABLED POLLS_ENABLED TICKETING_ENABLED OPENPAYZ_ENABLED UKV_ENABLED ADSERVICE_ENABLED MG_ENABLED \
    OLLTV_ENABLED OM_ENABLED PROSTOTV_ENABLED SWEETTV_ENABLED YOUTV_ENABLED TRINITYTV_ENABLED VISOR_ENABLED \
    INSURANCE_ENABLED DOCX_SUPPORT; do
    if grep -q "^$opt[ ]*=" "$INI"; then
        set_option $opt 0
    fi
done

# страницы ОСББ в меню: 1 — показывать, 0 — скрыть. Уже заданные значения не меняются.
if ! grep -q "^OSBB_MENU_NEWS[ ]*=" "$INI"; then
    printf '\n; Кабинет ОСББ: пункты меню (1 — показывать, 0 — скрыть)\n' >> "$INI"
fi
for opt in OSBB_MENU_NEWS OSBB_MENU_POLLS OSBB_MENU_PAY OSBB_MENU_PAYMENTS OSBB_MENU_LEDGER OSBB_MENU_HELP \
    OSBB_MENU_CONTACTS OSBB_MENU_AUTO; do
    set_default $opt 1
done
# в «Допомозі»: 1 — можно выбрать «правлению» или «в техподдержку», 0 — только правлению
set_default OSBB_HELP_SUPPORT 1

# пункт «ОСББ» прежних версий
rm -f "$US_DIR/config/modules.d/osbb"

# иконки страниц ОСББ — из штатных иконок каждой темы
for skin in "$US_DIR"/skins/*/; do
    dir="${skin}iconz"
    [ -d "$dir" ] || continue
    for pair in announcements:osbb1news polls:osbb2polls opayz:osbb3pay payments:osbb4payments traffic:osbb5ledger \
        ticketing:osbb6help reminder:osbb7contacts key:osbb8auto; do
        from=${pair%%:*}
        to=${pair##*:}
        for ext in gif png; do
            if [ -f "$dir/$from.$ext" ] && [ ! -f "$dir/$to.gif" ] && [ ! -f "$dir/$to.png" ]; then
                cp "$dir/$from.$ext" "$dir/$to.$ext"
            fi
        done
    done
done

# русские названия пунктов меню
LANG_RU="$US_DIR/languages/russian/addons.php"
if [ -d "$US_DIR/languages/russian" ] && ! grep -q "OSBB_MENU" "$LANG_RU" 2>/dev/null; then
    [ -f "$LANG_RU" ] || echo '<?php' > "$LANG_RU"
    cat >> "$LANG_RU" <<'PHPEOF'

// OSBB_MENU: пункты меню кабинета ОСББ
$lang['def']['Оголошення'] = 'Объявления';
$lang['def']['Опитування'] = 'Опросы';
$lang['def']['Онлайн платежі'] = 'Онлайн платежи';
$lang['def']['Оплати'] = 'Оплаты';
$lang['def']['Рух коштів'] = 'Движение средств';
$lang['def']['Допомога'] = 'Помощь';
$lang['def']['Мої контакти'] = 'Мои контакты';
$lang['def']['Авто'] = 'Авто';
PHPEOF
fi

echo "Кабинет переведён в режим ОСББ. Исходные настройки: $INI.before-osbb"
