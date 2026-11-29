# Установка модуля «ОСББ» поверх Ubilling на Debian 13

Пошаговая инструкция для сервера Debian 13 (trixie) с уже установленным Ubilling 1.6.6 и Stargazer. Справочник опций и подробности — в [INSTALL.md](INSTALL.md), чек-лист запуска — в [GO-LIVE.md](GO-LIVE.md).

Debian 13 поставляется с PHP 8.4 и MariaDB 11.8. Модуль проверялся на PHP 8.3 и MariaDB 10.11; на Debian 13 не проверялся. После установки выполните проверку из шага 12.

Все команды — от root.

## 1. Резервная копия

```sh
mkdir -p /root/backup
mysqldump --single-transaction --routines stg | gzip > /root/backup/stg-$(date +%F).sql.gz
tar czf /root/backup/billing-files-$(date +%F).tgz /var/www/html/billing
```

Имя базы и каталог замените своими (см. шаг 2).

## 2. Пути и серийный номер

```sh
# каталог Ubilling: тот, где лежит config/alter.ini
find /var/www -maxdepth 4 -path '*config/alter.ini'
# каталог OpenPayz
find /var/www -maxdepth 4 -type d -name openpayz
# имя базы
grep -E '^\s*db\s*=' /var/www/html/billing/config/mysql.ini
```

Запишите в переменные — дальше команды используют их:

```sh
UB=/var/www/html/billing          # каталог Ubilling
OP=/var/www/html/openpayz         # каталог OpenPayz
DB=stg                            # имя базы
URL=http://127.0.0.1/billing      # адрес Ubilling с самого сервера
```

Серийный номер Ubilling (он же ключ удалённого API) — в веб-интерфейсе «Про систему» или командой (копируйте её целиком, ничего не подставляя):

```sh
mysql -Nse "SELECT value FROM ubstats WHERE \`key\`='ubid'" $DB
```

Ключ даёт доступ к удалённому API Ubilling: не публикуйте его.

### Если OpenPayz найден только в `docs/openpayz`

Значит, OpenPayz ещё не развёрнут: в `docs/openpayz` лежит его дистрибутив из поставки Ubilling. Разверните его рядом с Ubilling и укажите те же доступы к базе и Stargazer, что у Ubilling:

```sh
cp -R $UB/docs/openpayz /var/www/html/openpayz
OP=/var/www/html/openpayz
# доступ к базе — из config/mysql.ini Ubilling (префикс op_ в OpenPayz не меняется)
for k in server port username password db; do
    line=$(grep -E "^$k\s*=" $UB/config/mysql.ini)
    sed -i "s|^$k\s*=.*|$line|" $OP/config/mysql.ini
done
# пароль администратора Stargazer — из config/billing.ini Ubilling
line=$(grep '^STG_PASSWD=' $UB/config/billing.ini)
sed -i "s|^STG_PASSWD=.*|$line|" $OP/config/openpayz.ini
chown -R www-data:www-data $OP
grep -E '^(username|db)' $OP/config/mysql.ini; grep -c '^STG_PASSWD=' $OP/config/openpayz.ini
```

Если в пароле есть символы `|` или `&`, команды `sed` его исказят — тогда впишите значения вручную в `$OP/config/mysql.ini` (`username`, `password`, `db`) и `$OP/config/openpayz.ini` (`STG_PASSWD`).

OpenPayz будет доступен по адресу `https://ваш-сервер/openpayz/`. Платежи проводятся сразу при поступлении (`OP_HIGHLOAD_ENABLE=0`), отдельной задачи в расписании не нужно.

## 3. PHP

```sh
apt update
apt install -y php8.4-mysql php8.4-mbstring php8.4-gd php8.4-zip php8.4-curl php8.4-xml curl cron unzip
```

В `/etc/php/8.4/apache2/php.ini` (и в `/etc/php/8.4/cli/php.ini`):

```ini
date.timezone = Europe/Kyiv
short_open_tag = On
upload_max_filesize = 12M
post_max_size = 16M
```

```sh
systemctl restart apache2
php -m | grep -E 'mysqli|mbstring|gd|zip|iconv|zlib'
```

Должны быть все шесть.

## 4. Код модуля на сервере

Репозиторий закрытый, поэтому один из двух способов.

**Архивом.** На своём компьютере: https://github.com/sergepod/osbb_billing → «Code» → «Download ZIP». Скопируйте на сервер (WinSCP или `scp osbb_billing-main.zip root@сервер:/root/`), затем:

```sh
cd /root && unzip -o osbb_billing-main.zip && mv osbb_billing-main osbb_billing
```

**Через git с токеном.** На GitHub: Settings → Developer settings → Fine-grained tokens → доступ только к `osbb_billing`, право Contents: Read-only.

```sh
cd /root && git clone https://github.com/sergepod/osbb_billing.git
# логин — имя на GitHub, пароль — токен
```

## 5. Подготовка в Ubilling

В веб-интерфейсе:

1. «Мережі та сервіси»: служебная сеть, например `10.99.0.0/16`, и услуга на ней. Запомните ID услуги.
2. «Тарифи»: тариф с нулевой абонплатой, например `OSBB`.
3. «Контрагенти»: каждое ОСББ — с названием, адресом, IBAN и ЄДРПОУ. По IBAN и ЄДРПОУ модуль узнаёт ОСББ в банковской выписке.
4. Город, улицы, дома.

Если переносите действующий дом со старого Ubilling (квартплата абонплатой Stargazer, тарифы `Pl_<площадь>_<ставка>UAH_m2`), шаги 5.2 и 9 выполняются иначе — по [MIGRATION.md](MIGRATION.md).

## 6. Установка

```sh
cd /root/osbb_billing
sh install/install.sh $UB $DB $OP
sh install/cabinet-osbb-mode.sh $UB/userstats
chown -R www-data:www-data $UB/content $UB/exports
```

Первый скрипт копирует файлы модуля, создаёт таблицы `osbb_*`, дописывает опции в `config/alter.ini`, вкладку в `config/plugins.ini` и копирует платёжный модуль ПриватБанка в OpenPayz. Второй переводит кабинет жильца в режим ОСББ: меню слева со страницами ОСББ. Пункты меню скрываются опциями `OSBB_MENU_*` в `$UB/userstats/config/userstats.ini` (список — в [INSTALL.md](INSTALL.md), раздел 7). Оба можно запускать повторно — при обновлении так и делается.

## 7. Настройки

В `$UB/config/alter.ini`:

```ini
OSBB_SERVICE_ID=1          ; ID услуги из шага 5.1
OSBB_TARIFF=OSBB           ; тариф из шага 5.2
OSBB_ACCOUNT_MIN_LENGTH=4  ; длина номера лицевого счёта
OSBB_ACCOUNT_MAX_LENGTH=12
OSBB_CABINET_URL="https://ваш-сервер/billing/userstats/"
OSBB_BANK_CASHTYPE=1       ; тип платежа для зачислений по выписке
REMOTEAPI_ENABLED=1
OPENPAYZ_SUPPORT=1
SENDDOG_ENABLED=1          ; если нужны SMS, почта, Telegram
```

В `$UB/userstats/config/userstats.ini` — адрес Ubilling и серийный номер (через них кабинет получает квитанции и документы):

```ini
API_URL="http://127.0.0.1/billing/"
API_KEY="серийный номер из шага 2"
```

## 8. Права и тарифы

В «Адміністратори» выдайте права:

| Право | Что разрешает |
|---|---|
| `OSBB` | просмотр всего; только это право — ревизионная комиссия |
| `OSBBEDIT` | помещения, собственники, категории |
| `OSBBRATES` | тарифы |
| `OSBBCHARGE` | начисление, закрытие месяца, перерасчёты |
| `OSBBIMPORT` | импорт помещений и обмен с «Дахом» |
| `OSBBCOMM` | объявления, обращения, опросы, документы, контакты |
| `OSBBBANK` | банковские выписки, зачисление платежей |

Раздел «ОСББ» → «Тарифи ОСББ»: ставки за м² для каждого ОСББ — квартиры (первый этаж и остальные), коммерческие, кладовки на этаже и на техэтаже.

## 9. Данные

Раздел «ОСББ» → «Імпорт ОСББ»: по одному файлу на ОСББ по шаблону `docs/templates/import-template.xlsx`, с действующими номерами счетов и остатками на дату запуска. Модуль сначала показывает результат проверки, сохраняет только после подтверждения.

## 10. ПриватБанк

```sh
cd $OP/frontend/osbbprivat
cp config.sample.php config.php
openssl rand -hex 24   # секрет — по одному на каждое ОСББ
```

В `config.php` для каждого ОСББ — его ID контрагента и секрет. Банку передаётся адрес:

```
https://ваш-сервер/openpayz/frontend/osbbprivat/?agent=ID_ОСББ&key=СЕКРЕТ
```

Только HTTPS. Сертификат: `apt install certbot python3-certbot-apache && certbot --apache`.

## 11. Расписание

`crontab -e`, подставив свой адрес и серийный номер:

```
# начисление: 1-го числа за прошедший месяц (ежедневный запуск безопасен — месяц начисляется один раз)
30 0 * * *   curl -s "http://127.0.0.1/billing/?module=remoteapi&key=СЕРИЙНЫЙ&action=osbbcharge" >/dev/null
# квитанции, SMS должникам, напоминания
0 11 * * *   curl -s "http://127.0.0.1/billing/?module=remoteapi&key=СЕРИЙНЫЙ&action=osbbnotify" >/dev/null
# отправка очередей SMS, почты, Telegram
*/5 * * * *  curl -s "http://127.0.0.1/billing/?module=remoteapi&key=СЕРИЙНЫЙ&action=senddog" >/dev/null
```

## 12. Проверка

```sh
# нет ошибок PHP в файлах модуля
for f in $UB/api/libs/api.osbb*.php $UB/modules/general/osbb/*.php; do php -l "$f" | grep -v 'No syntax'; done
# удалённый API отвечает
curl -s "$URL/?module=remoteapi&key=СЕРИЙНЫЙ&action=osbbnotify"; echo
```

В веб-интерфейсе:

1. Откройте «ОСББ» на панели задач. Если не хватает услуги, тарифа или контрагентов, модуль напишет, что именно.
2. Откройте сводку, тарифы, «Щомісячне нарахування» (только просмотр расчёта), отчёт «Оборотна відомість», кабинет жильца под одним из счетов.
3. Посмотрите журнал ошибок: `tail -50 /var/log/apache2/error.log`. Сообщения `Deprecated` от PHP 8.4 не мешают работе; `Fatal error` — пришлите текст.

## Обновление модуля

Новую версию — в `/root/osbb_billing` (архивом или `git pull`), затем:

```sh
cd /root/osbb_billing
sh install/install.sh $UB $DB $OP
sh install/cabinet-osbb-mode.sh $UB/userstats
```

Таблицы и данные сохраняются, новые таблицы и колонки добавляются. Перед обновлением — резервная копия (шаг 1).
