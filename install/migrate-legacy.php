<?php

/*
 * Перенос действующего дома из «старой» схемы в модуль «ОСББ».
 *
 * Старая схема: квартплата начислялась абонплатой Stargazer, у каждого помещения свой тариф
 * с названием вида Pl_<площадь>_<ставка>UAH_m2, а у организаций (провайдеры и т. п.) — тариф
 * с фиксированной абонплатой. Логин абонента служил лицевым счётом.
 *
 * Скрипт:
 *   - создаёт помещения модуля: лицевой счёт = логин, площадь и ставка — из названия тарифа,
 *     этаж — из адреса; организации становятся договорами с фиксированной суммой;
 *   - создаёт тарифы ОСББ по найденным ставкам;
 *   - переводит историю абонплаты (таблица fees) в начисления модуля, корректировки — в ручные начисления;
 *   - добавляет начальный остаток так, чтобы долг по начислениям и оплатам совпал с балансом абонента;
 *   - закрывает перенесённые месяцы, привязывает абонентов к ОСББ;
 *   - переключает абонентов на тариф Stargazer с нулевой абонплатой, чтобы квартплата не начислялась дважды;
 *   - по желанию выдаёт новые пароли тем, у кого пароль совпадает с логином.
 *
 * Запуск (сначала без --apply — только отчёт):
 *   php install/migrate-legacy.php /путь/к/ubilling --agent=ID [--tech-floor=16] [--tariff=OSBB]
 *       [--passwords=/путь/новые-пароли.csv] [--apply] [--force]
 *
 * Перед запуском с --apply: сделайте резервную копию базы, установите модуль (install/install.sh),
 * заведите ОСББ в справочнике контрагентов и ОСТАНОВИТЕ Stargazer — он держит балансы и тарифы в памяти.
 */

if (php_sapi_name() != 'cli') {
    die('CLI only');
}

function out($text = '') {
    echo $text . "\n";
}

function fail($text) {
    fwrite(STDERR, 'ОШИБКА: ' . $text . "\n");
    exit(1);
}

function cents($value) {
    return ((int) round(((float) $value) * 100));
}

function money($cents) {
    return (number_format($cents / 100, 2, '.', ''));
}

// --- параметры ---
$ubDir = '';
$opts = array('agent' => 0, 'tech-floor' => null, 'tariff' => 'OSBB', 'passwords' => '', 'apply' => false, 'force' => false);
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $arg, $m)) {
        if (!array_key_exists($m[1], $opts)) {
            fail('неизвестный параметр --' . $m[1]);
        }
        $opts[$m[1]] = isset($m[2]) ? $m[2] : true;
    } else {
        $ubDir = rtrim($arg, '/');
    }
}
$agentId = intval($opts['agent']);
$techFloor = is_null($opts['tech-floor']) ? null : intval($opts['tech-floor']);
$newTariff = (string) $opts['tariff'];
$apply = (bool) $opts['apply'];
if ($ubDir === '' or ! is_file($ubDir . '/config/mysql.ini')) {
    fail('укажите каталог Ubilling: php install/migrate-legacy.php /var/www/billing --agent=ID');
}
if ($agentId <= 0) {
    fail('укажите ОСББ: --agent=ID (ID из справочника контрагентов)');
}
if (!preg_match('/^[A-Za-z0-9_]{1,40}$/', $newTariff)) {
    fail('название тарифа может содержать только латинские буквы, цифры и подчёркивание');
}

// --- база ---
$ini = parse_ini_file($ubDir . '/config/mysql.ini');
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli($ini['server'], $ini['username'], $ini['password'], $ini['db'], intval($ini['port']));
$db->set_charset('utf8mb4');

function q($sql) {
    global $db;
    return ($db->query($sql));
}

function all($sql) {
    $res = q($sql);
    $rows = array();
    while ($row = $res->fetch_assoc()) {
        $rows[] = $row;
    }
    return ($rows);
}

function one($sql) {
    $rows = all($sql);
    return (empty($rows) ? array() : $rows[0]);
}

function esc($value) {
    global $db;
    return (is_null($value) ? 'NULL' : "'" . $db->real_escape_string((string) $value) . "'");
}

// --- проверки ---
$agent = one("SELECT * FROM `contrahens` WHERE `id`=" . $agentId);
if (empty($agent)) {
    fail('ОСББ с ID ' . $agentId . ' нет в справочнике контрагентов');
}
$needTables = array('osbb_premises', 'osbb_rates', 'osbb_charges', 'osbb_periods', 'osbb_categories');
foreach ($needTables as $table) {
    if (empty(one("SHOW TABLES LIKE '" . $table . "'"))) {
        fail('модуль ОСББ не установлен: нет таблицы ' . $table . '. Сначала выполните install/install.sh');
    }
}
if (empty(one("SHOW COLUMNS FROM `osbb_premises` LIKE 'fixed_fee'"))) {
    fail('установлена старая версия модуля: обновите её (install/install.sh)');
}
$categories = array();
foreach (all("SELECT * FROM `osbb_categories`") as $each) {
    $categories[$each['code']] = intval($each['id']);
}
foreach (array('apt', 'commercial', 'storage', 'storage_tech', 'contract') as $code) {
    if (!isset($categories[$code])) {
        fail('нет категории помещений с кодом ' . $code);
    }
}
$already = one("SELECT COUNT(*) AS `cnt` FROM `osbb_premises`");
if (intval($already['cnt']) > 0 and ! $opts['force']) {
    fail('в модуле уже есть помещения (' . $already['cnt'] . '). Перенос рассчитан на пустой модуль; --force — на свой риск');
}
$stargazerRuns = trim((string) @shell_exec('pgrep -x stargazer 2>/dev/null'));
if ($apply and $stargazerRuns !== '' and ! $opts['force']) {
    fail('Stargazer запущен. Остановите его: он держит балансы и тарифы в памяти и перезапишет изменения');
}

// --- разбор абонентов ---
$users = all("SELECT `u`.`login`,`u`.`Tariff`,`u`.`Cash`,`u`.`Password`,`t`.`Fee`,`apt`.`apt`,`apt`.`floor`,`apt`.`entrance`,`build`.`buildnum`,`street`.`streetname` "
        . "FROM `users` `u` LEFT JOIN `tariffs` `t` ON `t`.`name`=`u`.`Tariff` "
        . "LEFT JOIN `address` ON `address`.`login`=`u`.`login` LEFT JOIN `apt` ON `apt`.`id`=`address`.`aptid` "
        . "LEFT JOIN `build` ON `build`.`id`=`apt`.`buildid` LEFT JOIN `street` ON `street`.`id`=`build`.`streetid` ORDER BY `u`.`login`");
$premises = array();
$skipped = array();
$usedAccounts = array();
foreach ($users as $user) {
    $login = $user['login'];
    $label = trim((string) $user['apt']);
    $floor = (preg_match('/^-?\d+$/', trim((string) $user['floor']))) ? intval($user['floor']) : null;
    $item = array('login' => $login, 'apt' => $label, 'floor' => $floor, 'area' => 0, 'rate' => 0, 'fixed' => 0, 'cash' => cents($user['Cash']),
        'address' => trim($user['streetname'] . ' ' . $user['buildnum'] . '/' . $label), 'password' => $user['Password']);
    if (preg_match('/^P[lI]_([0-9]+(?:\.[0-9]+)?)_([0-9]+(?:\.[0-9]+)?)UAH_m2$/i', (string) $user['Tariff'], $m)) {
        $item['area'] = (float) $m[1];
        $item['rate'] = (float) $m[2];
        if ($item['area'] <= 0 or $item['rate'] <= 0) {
            $skipped[$login] = 'нулевая площадь или ставка в тарифе ' . $user['Tariff'];
            continue;
        }
        if (preg_match('/[\p{L}\p{N}]\s*-\s*[KК]$/iu', $label) or preg_match('/\d[KК]$/iu', $label)) {
            $item['category'] = (!is_null($techFloor) and $floor === $techFloor) ? 'storage_tech' : 'storage';
        } elseif (preg_match('/^\d+$/', $label) or preg_match('/^\d+\s*-\s*\p{L}$/u', $label)) {
            $item['category'] = 'apt';
        } else {
            $item['category'] = 'commercial';
        }
        if (abs(cents($user['Fee']) - cents($item['area'] * $item['rate'])) > 1) {
            $skipped[$login] = 'абонплата тарифа ' . $user['Tariff'] . ' не равна площади, умноженной на ставку';
            continue;
        }
    } elseif ((float) $user['Fee'] > 0) {
        $item['category'] = 'contract';
        $item['fixed'] = (float) $user['Fee'];
        $item['rate'] = (float) $user['Fee'];
    } else {
        $skipped[$login] = 'тариф ' . $user['Tariff'] . ' без абонплаты и без площади';
        continue;
    }
    // лицевой счёт = логин; в счёте допустимы только буквы и цифры
    $account = preg_replace('/[^\p{L}\p{N}]/u', '', $login);
    $account = mb_substr($account, 0, 20, 'UTF-8');
    if ($account === '' or isset($usedAccounts[mb_strtoupper($account, 'UTF-8')])) {
        $skipped[$login] = 'из логина не получается уникальный лицевой счёт';
        continue;
    }
    $usedAccounts[mb_strtoupper($account, 'UTF-8')] = true;
    $item['account'] = $account;
    $premises[$login] = $item;
}
if (empty($premises)) {
    fail('не найдено ни одного абонента с тарифом вида Pl_<площадь>_<ставка>UAH_m2 или с фиксированной абонплатой');
}

// --- ставки по категориям ---
$rateGroups = array();
foreach ($premises as $item) {
    if ($item['category'] == 'contract') {
        continue;
    }
    $scope = (!is_null($item['floor']) and $item['floor'] <= 1) ? 'first' : 'upper';
    $rateGroups[$item['category']][$scope][(string) $item['rate']][] = $item['login'];
}
$rates = array();
$conflicts = array();
foreach ($rateGroups as $category => $scopes) {
    foreach ($scopes as $scope => $byRate) {
        if (sizeof($byRate) > 1) {
            $parts = array();
            foreach ($byRate as $rate => $logins) {
                $parts[] = $rate . ' грн — ' . sizeof($logins) . ' (' . implode(', ', array_slice($logins, 0, 5)) . ((sizeof($logins) > 5) ? '…' : '') . ')';
            }
            $conflicts[] = $category . ', ' . (($scope == 'first') ? '1-й этаж и ниже' : '2-й этаж и выше') . ': ' . implode('; ', $parts);
        }
    }
    $first = isset($scopes['first']) ? key($scopes['first']) : null;
    $upper = isset($scopes['upper']) ? key($scopes['upper']) : null;
    if (!is_null($first) and ! is_null($upper) and $first !== $upper) {
        $rates[] = array('category' => $category, 'from' => null, 'to' => 1, 'rate' => $first);
        $rates[] = array('category' => $category, 'from' => 2, 'to' => null, 'rate' => $upper);
    } else {
        $rates[] = array('category' => $category, 'from' => null, 'to' => null, 'rate' => is_null($first) ? $upper : $first);
    }
}

// --- история ---
$loginList = implode(',', array_map('esc', array_keys($premises)));
$fees = all("SELECT `login`,`date`,`summ`, DATE_FORMAT(DATE_SUB(`date`, INTERVAL 1 MONTH),'%Y-%m') AS `period` FROM `fees` WHERE `login` IN (" . $loginList . ") ORDER BY `date`,`id`");
$corrections = all("SELECT `login`,`date`,`summ`,`note`,`admin`, DATE_FORMAT(`date`,'%Y-%m') AS `period` FROM `paymentscorr` WHERE `login` IN (" . $loginList . ") AND CAST(`summ` AS DECIMAL(12,2))<>0 ORDER BY `date`,`id`");
$paid = array();
foreach (all("SELECT `login`, SUM(CAST(`summ` AS DECIMAL(12,2))) AS `s` FROM `payments` WHERE `login` IN (" . $loginList . ") "
        . "AND `note` NOT LIKE 'BALANCESET:%' AND `note` NOT LIKE 'MOCK:%' GROUP BY `login`") as $each) {
    $paid[$each['login']] = cents($each['s']);
}
$charged = array();
$firstPeriod = array();
$periods = array();
$usedKeys = array();
$chargeRows = array();
foreach ($fees as $fee) {
    $login = $fee['login'];
    $amount = -cents($fee['summ']);
    $key = $fee['period'] . '|' . $login;
    $type = isset($usedKeys[$key]) ? 'recalc' : 'regular';
    $usedKeys[$key] = true;
    $chargeRows[] = array($fee['period'], $login, $type, $premises[$login]['area'], $premises[$login]['rate'], $amount, '', $fee['date'], ($type == 'regular') ? $key : null);
    $charged[$login] = (isset($charged[$login]) ? $charged[$login] : 0) + $amount;
    $periods[$fee['period']] = true;
    if (!isset($firstPeriod[$login]) or $fee['period'] < $firstPeriod[$login]) {
        $firstPeriod[$login] = $fee['period'];
    }
}
foreach ($corrections as $corr) {
    $login = $corr['login'];
    $amount = -cents($corr['summ']);
    $note = mb_substr(trim((string) $corr['note']) === '' ? 'Коригування балансу' : trim((string) $corr['note']), 0, 255, 'UTF-8');
    $chargeRows[] = array($corr['period'], $login, 'manual', 0, 0, $amount, $note, $corr['date'], null);
    $charged[$login] = (isset($charged[$login]) ? $charged[$login] : 0) + $amount;
}
ksort($periods);
$allPeriods = array_keys($periods);
$startPeriod = empty($allPeriods) ? date('Y-m', strtotime('first day of last month')) : $allPeriods[0];

// начальный остаток: долг по балансу минус (начислено − оплачено)
$openings = array();
$openingTotal = 0;
foreach ($premises as $login => $item) {
    $ledger = (isset($charged[$login]) ? $charged[$login] : 0) - (isset($paid[$login]) ? $paid[$login] : 0);
    $residual = -$item['cash'] - $ledger;
    if ($residual != 0) {
        $openings[$login] = $residual;
        $openingTotal += $residual;
    }
}

// --- пароли ---
$weak = array();
foreach ($premises as $login => $item) {
    if ($item['password'] === $login or strlen((string) $item['password']) < 6) {
        $weak[$login] = true;
    }
}

// --- отчёт ---
out('ОСББ: [' . $agentId . '] ' . $agent['contrname']);
out('Абонентов в базе: ' . sizeof($users) . ', переносится: ' . sizeof($premises) . ', пропускается: ' . sizeof($skipped));
$byCategory = array();
foreach ($premises as $item) {
    $byCategory[$item['category']] = (isset($byCategory[$item['category']]) ? $byCategory[$item['category']] : 0) + 1;
}
foreach ($byCategory as $category => $count) {
    out('  ' . str_pad($category, 14) . $count);
}
out('Тарифы:');
foreach ($rates as $rate) {
    $scope = is_null($rate['from']) ? (is_null($rate['to']) ? 'все этажи' : '1-й этаж и ниже') : '2-й этаж и выше';
    out('  ' . str_pad($rate['category'], 14) . $scope . ': ' . $rate['rate'] . ' грн/м²');
}
$fixedTotal = 0;
foreach ($premises as $item) {
    $fixedTotal += cents($item['fixed']);
}
out('Договоры с фиксированной суммой: ' . (isset($byCategory['contract']) ? $byCategory['contract'] : 0) . ', в месяц ' . money($fixedTotal));
$monthly = 0;
foreach ($premises as $item) {
    $monthly += ($item['category'] == 'contract') ? cents($item['fixed']) : cents($item['area'] * $item['rate']);
}
out('Начисление за месяц после переноса: ' . money($monthly));
out('История: начислений ' . sizeof($fees) . ', корректировок ' . sizeof($corrections) . ', месяцев ' . sizeof($allPeriods)
        . (empty($allPeriods) ? '' : ' (' . $allPeriods[0] . ' … ' . end($allPeriods) . ')'));
$debtTotal = 0;
foreach ($premises as $item) {
    $debtTotal += -$item['cash'];
}
out('Долг по балансам (минус — переплата): ' . money($debtTotal));
out('Начальных остатков: ' . sizeof($openings) . ' на сумму ' . money($openingTotal));
out('Паролей, совпадающих с логином или короче 6 знаков: ' . sizeof($weak)
        . (($opts['passwords'] !== '') ? ' — будут заменены, список: ' . $opts['passwords'] : ' — не меняются (нет --passwords=файл)'));
if (!empty($skipped)) {
    out('Пропущены (остаются обычными абонентами, как есть):');
    foreach ($skipped as $login => $reason) {
        out('  ' . $login . ': ' . $reason);
    }
}
if (!empty($conflicts)) {
    out('В одной категории и группе этажей найдены разные ставки — модуль так считать не умеет:');
    foreach ($conflicts as $line) {
        out('  ' . $line);
    }
    fail('исправьте тарифы этих помещений или категории и запустите снова');
}
if (!$apply) {
    out();
    out('Это пробный прогон, в базе ничего не изменено. Для переноса добавьте --apply.');
    exit(0);
}

// --- перенос ---
out();
out('Переношу…');
$now = date('Y-m-d H:i:s');

// тариф Stargazer с нулевой абонплатой
if (empty(one("SELECT `name` FROM `tariffs` WHERE `name`=" . esc($newTariff)))) {
    $sample = one("SELECT * FROM `tariffs` LIMIT 1");
    $sample['name'] = $newTariff;
    foreach (array('Fee', 'Free', 'PassiveCost') as $field) {
        if (array_key_exists($field, $sample)) {
            $sample[$field] = 0;
        }
    }
    q("INSERT INTO `tariffs` (`" . implode('`,`', array_keys($sample)) . "`) VALUES (" . implode(',', array_map('esc', $sample)) . ")");
    out('  создан тариф Stargazer ' . $newTariff . ' с нулевой абонплатой');
}

$db->begin_transaction();
foreach ($premises as $login => $item) {
    $dateFrom = (isset($firstPeriod[$login]) ? $firstPeriod[$login] : $startPeriod) . '-01';
    q("INSERT INTO `osbb_premises` (`login`,`account`,`agentid`,`category_id`,`area`,`fixed_fee`,`floor`,`date_from`,`note`) VALUES ("
            . esc($login) . "," . esc($item['account']) . "," . $agentId . "," . $categories[$item['category']] . "," . esc(number_format($item['area'], 2, '.', '')) . ","
            . esc(number_format($item['fixed'], 2, '.', '')) . "," . esc(is_null($item['floor']) ? 0 : $item['floor']) . "," . esc($dateFrom) . ",'')");
}
foreach ($rates as $rate) {
    q("INSERT INTO `osbb_rates` (`agentid`,`category_id`,`floor_from`,`floor_to`,`unit`,`rate`,`date_from`) VALUES ("
            . $agentId . "," . $categories[$rate['category']] . "," . esc($rate['from']) . "," . esc($rate['to']) . ",'m2'," . esc($rate['rate']) . "," . esc($startPeriod . '-01') . ")");
}
foreach ($chargeRows as $row) {
    q("INSERT INTO `osbb_charges` (`period`,`agentid`,`login`,`type`,`base`,`rate`,`amount`,`note`,`created`,`admin`,`regular_key`,`applied`) VALUES ("
            . esc($row[0]) . "," . $agentId . "," . esc($row[1]) . "," . esc($row[2]) . "," . esc(number_format($row[3], 2, '.', '')) . "," . esc($row[4]) . ","
            . esc(money($row[5])) . "," . esc($row[6]) . "," . esc($row[7]) . ",'migration'," . esc($row[8]) . ",1)");
}
foreach ($openings as $login => $residual) {
    $period = isset($firstPeriod[$login]) ? $firstPeriod[$login] : $startPeriod;
    q("INSERT INTO `osbb_charges` (`period`,`agentid`,`login`,`type`,`base`,`rate`,`amount`,`note`,`created`,`admin`,`regular_key`,`applied`) VALUES ("
            . esc($period) . "," . $agentId . "," . esc($login) . ",'opening',0,0," . esc(money($residual)) . ",'Початковий залишок (перенесення)'," . esc($now) . ",'migration',NULL,1)");
}
foreach ($allPeriods as $period) {
    q("INSERT INTO `osbb_periods` (`agentid`,`period`,`status`,`charged_at`,`admin`) VALUES (" . $agentId . "," . esc($period) . ",'closed'," . esc($now) . ",'migration')");
}
$db->commit();
out('  помещений: ' . sizeof($premises) . ', тарифов: ' . sizeof($rates) . ', начислений: ' . sizeof($chargeRows) . ', начальных остатков: ' . sizeof($openings)
        . ', закрытых месяцев: ' . sizeof($allPeriods));

// привязка к ОСББ и нулевой тариф
q("DELETE FROM `ahenassignstrict` WHERE `login` IN (" . $loginList . ")");
foreach (array_keys($premises) as $login) {
    q("INSERT INTO `ahenassignstrict` (`agentid`,`login`) VALUES (" . $agentId . "," . esc($login) . ")");
}
q("UPDATE `users` SET `Tariff`=" . esc($newTariff) . ", `TariffChange`='' WHERE `login` IN (" . $loginList . ")");
out('  абоненты привязаны к ОСББ и переведены на тариф ' . $newTariff);

// пароли
if ($opts['passwords'] !== '' and ! empty($weak)) {
    $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
    $csv = fopen($opts['passwords'], 'w');
    if ($csv === false) {
        fail('не удалось создать файл ' . $opts['passwords'] . '; пароли не менялись');
    }
    fwrite($csv, "\xEF\xBB\xBF" . "Особовий рахунок;Адреса;Новий пароль\n");
    foreach (array_keys($weak) as $login) {
        $password = '';
        for ($i = 0; $i < 8; $i++) {
            $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        q("UPDATE `users` SET `Password`=" . esc($password) . " WHERE `login`=" . esc($login));
        fwrite($csv, $premises[$login]['account'] . ';' . str_replace(';', ',', $premises[$login]['address']) . ';' . $password . "\n");
    }
    fclose($csv);
    @chmod($opts['passwords'], 0600);
    out('  заменено паролей: ' . sizeof($weak) . ', список: ' . $opts['passwords'] . ' (раздайте жильцам и удалите файл)');
}

// сверка: долг по начислениям и оплатам должен совпасть с балансом
$check = one("SELECT COUNT(*) AS `bad` FROM (SELECT `p`.`login`, "
        . "ROUND(-`u`.`Cash`,2) AS `debt`, "
        . "ROUND(IFNULL((SELECT SUM(`amount`) FROM `osbb_charges` `c` WHERE `c`.`login`=`p`.`login`),0) "
        . "- IFNULL((SELECT SUM(CAST(`summ` AS DECIMAL(12,2))) FROM `payments` `y` WHERE `y`.`login`=`p`.`login` AND `y`.`note` NOT LIKE 'BALANCESET:%' AND `y`.`note` NOT LIKE 'MOCK:%'),0),2) AS `ledger` "
        . "FROM `osbb_premises` `p` INNER JOIN `users` `u` ON `u`.`login`=`p`.`login` WHERE `p`.`agentid`=" . $agentId . ") `x` WHERE ABS(`debt`-`ledger`)>0.005");
out('  сверка долга с балансом: расхождений ' . $check['bad']);
out();
out('Готово. Дальше:');
out('  1. В config/alter.ini укажите OSBB_TARIFF=' . $newTariff . ' и проверьте OSBB_SERVICE_ID.');
out('  2. Запустите Stargazer.');
out('  3. Проверьте в разделе «ОСББ» список помещений, тарифы и отчёт «Оборотна відомість».');
