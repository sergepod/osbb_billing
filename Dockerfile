# Демонстрационная сборка: Ubilling + Stargazer + MariaDB + модуль «ОСББ» с тестовыми данными.
# Только для знакомства и проверки. Для рабочей установки см. docs/INSTALL.md.
FROM ubuntu:24.04

ENV DEBIAN_FRONTEND=noninteractive \
    TZ=Europe/Kyiv

RUN apt-get update \
 && apt-get install -y --no-install-recommends \
      ca-certificates curl git tzdata iputils-ping \
      build-essential libexpat1-dev libmariadb-dev libmariadb-dev-compat \
      mariadb-server mariadb-client \
      php-cli php-mysql php-xml php-mbstring php-curl php-gd php-zip \
 && ln -snf /usr/share/zoneinfo/$TZ /etc/localtime && echo $TZ > /etc/timezone \
 && rm -rf /var/lib/apt/lists/*

# Stargazer 2.409: сервер и утилиты настройки, которыми пользуется Ubilling
ARG STG_TAG=2.409
RUN git clone --depth 1 --branch ${STG_TAG} https://github.com/madf/stg.git /usr/src/stg \
 && cd /usr/src/stg/projects/stargazer && ./build && make install \
 && cd /usr/src/stg/projects/sgconf && ./build && make install \
 && cd /usr/src/stg/projects/sgconf_xml && ./build && make install \
 && rm -rf /usr/src/stg

# Ubilling: версия, на которой модуль проверялся
ARG UBILLING_COMMIT=5f695c6db46d2af50c95d5f53b6fa0263f77e89e
RUN mkdir -p /var/www/billing && cd /var/www/billing \
 && git init -q && git remote add origin https://github.com/nightflyza/Ubilling.git \
 && git fetch -q --depth 1 origin ${UBILLING_COMMIT} && git checkout -q FETCH_HEAD \
 && rm -rf .git \
 && cp -R docs/openpayz /var/www/billing/openpayz

COPY docker/php.ini /etc/php/8.3/cli/conf.d/99-ubilling.ini
COPY docker/stargazer/ /etc/stargazer/conf-enabled.d/
COPY . /opt/osbb_billing
# после клонирования в Windows у скриптов могут оказаться переводы строк CRLF
RUN find /opt/osbb_billing/docker /opt/osbb_billing/install -type f \( -name '*.sh' -o -name '*.sql' -o -name '*.ini' \) -exec sed -i 's/\r$//' {} + \
 && sed -i 's/\r$//' /etc/stargazer/conf-enabled.d/*.conf /etc/php/8.3/cli/conf.d/99-ubilling.ini
RUN rm -f /etc/stargazer/conf-enabled.d/mod_cap_ether.conf /etc/stargazer/conf-enabled.d/mod_ia.conf \
          /etc/stargazer/conf-enabled.d/mod_ping.conf /etc/stargazer/conf-enabled.d/store_files.conf \
 && chmod +x /opt/osbb_billing/docker/entrypoint.sh /opt/osbb_billing/install/*.sh

VOLUME /var/lib/mysql
EXPOSE 8080 8081 8082
ENTRYPOINT ["/opt/osbb_billing/docker/entrypoint.sh"]
