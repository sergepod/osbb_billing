#!/bin/sh
# Установка модуля «ОСББ» в существующий Ubilling.
#
# Использование:
#   install/install.sh /путь/к/ubilling [имя_базы] [/путь/к/openpayz]
#
# Каталог OpenPayz по умолчанию ищется внутри каталога Ubilling.
#
# Скрипт копирует файлы модуля, создаёт таблицы и добавляет настройки.
# Файлы ядра Ubilling не изменяются, кроме дописывания строк в
# config/alter.ini и config/plugins.ini. Повторный запуск безопасен.

set -e

UB_DIR="$1"
DB_NAME="${2:-stg}"
OP_DIR="${3:-$UB_DIR/openpayz}"
SELF_DIR="$(cd "$(dirname "$0")" && pwd)"
SRC_DIR="$SELF_DIR/../src"

if [ -z "$UB_DIR" ] || [ ! -f "$UB_DIR/config/alter.ini" ]; then
    echo "Укажите каталог Ubilling: install/install.sh /var/www/billing [имя_базы]" >&2
    exit 1
fi

echo "Копирую файлы модуля в $UB_DIR"
cp -R "$SRC_DIR/." "$UB_DIR/"
# пункт меню «ОСББ» кабинета прежних версий: кабинет теперь разбит на отдельные страницы
rm -f "$UB_DIR/userstats/config/modules.d/osbb"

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
if ! grep -q "^OSBB_ACCOUNT_MIN_LENGTH" "$ALTER"; then
    cat >> "$ALTER" <<'EOF'
;Длина номера лицевого счёта ОСББ в символах (буквы и цифры): наименьшая и наибольшая (не больше 20).
;Одинаковые значения задают строго фиксированную длину.
OSBB_ACCOUNT_MIN_LENGTH=4
OSBB_ACCOUNT_MAX_LENGTH=12
EOF
fi
if ! grep -q "^OSBB_PAY_URL" "$ALTER"; then
    cat >> "$ALTER" <<'EOF'
;Адрес страницы оплаты для QR-кода в квитанции ОСББ. Пусто — QR-код не печатается.
;Подставляются {ACCOUNT} — номер лицевого счёта, {AGENT} — ID ОСББ, {SUM} — сумма долга.
OSBB_PAY_URL=""
;Дополнительная строка внизу квитанции ОСББ
OSBB_RECEIPT_NOTE=""
EOF
fi
if ! grep -q "^OSBB_CABINET_URL" "$ALTER"; then
    cat >> "$ALTER" <<'EOF'
;Адрес кабинета жильца ОСББ: подставляется в SMS ({URL}) и в сообщения о квитанциях
OSBB_CABINET_URL=""
;Прикладывать квитанцию в PDF к письму. Требует настроенной отправки почты через PHPMailer в SendDog.
OSBB_EMAIL_PDF=0
;Часы, в которые по расписанию отправляются SMS должникам ОСББ
OSBB_SMS_HOUR_FROM=9
OSBB_SMS_HOUR_TO=20
EOF
fi
if ! grep -q "^OSBB_BANK_CASHTYPE" "$ALTER"; then
    cat >> "$ALTER" <<'EOF'
;ID типа платежа (справочник «Типы платежей»), которым зачисляются платежи по банковской выписке ОСББ
OSBB_BANK_CASHTYPE=1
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

if [ -d "$OP_DIR/frontend" ] && [ -d "$OP_DIR/libs" ]; then
    echo "Копирую платёжный модуль ПриватБанка в $OP_DIR/frontend/osbbprivat"
    mkdir -p "$OP_DIR/frontend/osbbprivat"
    cp "$SELF_DIR/../openpayz/frontend/osbbprivat/index.php" "$OP_DIR/frontend/osbbprivat/index.php"
    cp "$SELF_DIR/../openpayz/frontend/osbbprivat/config.sample.php" "$OP_DIR/frontend/osbbprivat/config.sample.php"
    if [ ! -f "$OP_DIR/frontend/osbbprivat/config.php" ]; then
        echo "  Создайте $OP_DIR/frontend/osbbprivat/config.php по образцу config.sample.php"
    fi
else
    echo "Каталог OpenPayz не найден ($OP_DIR): платёжный модуль ПриватБанка не установлен."
    echo "  Укажите его третьим параметром: install/install.sh $UB_DIR $DB_NAME /путь/к/openpayz"
fi

echo "Готово. Заполните OSBB_SERVICE_ID и OSBB_TARIFF в config/alter.ini"
echo "и выдайте администраторам права OSBB и OSBBEDIT."
echo "Право OSBBCOMM — объявления, обращения, опросы и документы; только OSBB — просмотр без изменений."
echo "Право OSBBBANK — загрузка банковских выписок и зачисление платежей."
