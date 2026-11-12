<?php

/*
 * Платёжный модуль ПриватБанка для ОСББ (приём платежей по лицевому счёту).
 * Сделан на основе штатного модуля OpenPayz privatmulti.
 *
 * Отличия от штатного модуля:
 *  - отдельный адрес и секрет для каждого ОСББ: ?agent=ID&key=СЕКРЕТ;
 *  - необязательный список разрешённых адресов отправителя;
 *  - плательщик ищется по номеру лицевого счёта внутри своего ОСББ;
 *  - банку передаётся долг со знаком «плюс», переплата — со знаком «минус»;
 *  - название услуги берётся из категории помещения;
 *  - сумма и номер платежа проверяются, все значения в ответе экранируются;
 *  - каждый запрос записывается в журнал osbb_paylog.
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');

header('Last-Modified: ' . gmdate('r'));
header('Content-Type: text/xml; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

define('OSBBP_PAYSYS', 'PBANKX');
define('OSBBP_HASH_PREFIX', 'PBX_');
define('OSBBP_EX_NOT_FOUND', 'Абонента не знайдено');
define('OSBBP_EX_DUPLICATE', 'Дублювання платежу');
define('OSBBP_EX_BAD_SUM', 'Невірна сума платежу');

$osbbpConfigFile = dirname(__FILE__) . '/config.php';
if (!file_exists($osbbpConfigFile)) {
    http_response_code(503);
    die('ERROR:NOT_CONFIGURED');
}
$osbbpConfig = include($osbbpConfigFile);

include(dirname(__FILE__) . '/../../libs/api.openpayz.php');

/**
 * Экранирует значение для XML
 */
function osbbp_x($value) {
    return (htmlspecialchars((string) $value, ENT_QUOTES | ENT_XML1, 'UTF-8'));
}

/**
 * Возвращает значение из разобранного XML строкой; пустой элемент приходит массивом
 */
function osbbp_str($value) {
    return (is_scalar($value) ? trim((string) $value) : '');
}

/**
 * Экранирует значение для SQL
 */
function osbbp_q($value) {
    return ("'" . mysql_real_escape_string((string) $value) . "'");
}

/**
 * Записывает запрос в журнал
 */
function osbbp_log($ip, $agentId, $action, $account, $amount, $result) {
    $query = "INSERT INTO `osbb_paylog` (`date`,`ip`,`agentid`,`action`,`account`,`amount`,`result`) VALUES ("
            . osbbp_q(date('Y-m-d H:i:s')) . "," . osbbp_q(substr($ip, 0, 45)) . "," . osbbp_q(intval($agentId)) . ","
            . osbbp_q(substr($action, 0, 20)) . "," . osbbp_q(mb_substr($account, 0, 20, 'UTF-8')) . "," . osbbp_q(substr($amount, 0, 20)) . ","
            . osbbp_q(substr($result, 0, 50)) . ")";
    nr_query($query);
}

/**
 * Проверяет, входит ли адрес в список разрешённых (отдельные IP и сети IPv4 вида a.b.c.d/n)
 */
function osbbp_ipAllowed($ip, $allowed) {
    if (empty($allowed)) {
        return (true);
    }
    foreach ($allowed as $each) {
        $each = trim((string) $each);
        if ($each === '') {
            continue;
        }
        if (strpos($each, '/') === false) {
            if ($each === $ip) {
                return (true);
            }
            continue;
        }
        list($net, $bits) = explode('/', $each, 2);
        $ipLong = ip2long($ip);
        $netLong = ip2long($net);
        $bits = (int) $bits;
        if ($ipLong === false or $netLong === false or $bits < 0 or $bits > 32) {
            continue;
        }
        $mask = ($bits == 0) ? 0 : (~((1 << (32 - $bits)) - 1)) & 0xFFFFFFFF;
        if (($ipLong & $mask) == ($netLong & $mask)) {
            return (true);
        }
    }
    return (false);
}

/**
 * Ответ с ошибкой
 */
function osbbp_replyError($action, $code, $message) {
    return ('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Transfer xmlns="http://debt.privatbank.ua/Transfer" interface="Debt" action="' . osbbp_x($action) . '">
<Data xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:type="ErrorInfo" code="' . osbbp_x($code) . '">
<Message>' . osbbp_x($message) . '</Message>
</Data>
</Transfer>');
}

/**
 * Ищет помещение по номеру лицевого счёта внутри ОСББ
 */
function osbbp_findPremise($agentId, $account) {
    if (!preg_match('/^[\p{L}\p{N}]{1,20}$/u', $account)) {
        return (array());
    }
    $query = "SELECT `osbb_premises`.*, `users`.`Cash` FROM `osbb_premises` "
            . "INNER JOIN `users` ON `users`.`login`=`osbb_premises`.`login` "
            . "LEFT JOIN `op_denied` ON `op_denied`.`login`=`osbb_premises`.`login` "
            . "WHERE `osbb_premises`.`agentid`=" . osbbp_q(intval($agentId)) . " AND `osbb_premises`.`account`=" . osbbp_q($account)
            . " AND `op_denied`.`login` IS NULL";
    $result = simple_query($query);
    return (empty($result) ? array() : $result);
}

/**
 * Долг со знаком «плюс», переплата со знаком «минус», два знака после точки
 */
function osbbp_debt($cash) {
    $cents = (int) round(((float) $cash) * 100);
    $debtCents = -$cents;
    $sign = ($debtCents < 0) ? '-' : '';
    $debtCents = abs($debtCents);
    return ($sign . intdiv($debtCents, 100) . '.' . str_pad((string) ($debtCents % 100), 2, '0', STR_PAD_LEFT));
}

/**
 * Ответ на поиск плательщика
 */
function osbbp_replySearch($agentId, $account, $premise, $companyCode, $serviceCode) {
    $login = $premise['login'];
    $agent = simple_query("SELECT * FROM `contrahens` WHERE `id`=" . osbbp_q(intval($agentId)));
    $category = simple_query("SELECT `service_name` FROM `osbb_categories` WHERE `id`=" . osbbp_q($premise['category_id']));
    $realName = simple_query("SELECT `realname` FROM `realname` WHERE `login`=" . osbbp_q($login));
    $phone = simple_query("SELECT `mobile` FROM `phones` WHERE `login`=" . osbbp_q($login));
    $address = simple_query("SELECT `street`.`streetname`,`build`.`buildnum`,`apt`.`apt` FROM `address` "
            . "INNER JOIN `apt` ON `address`.`aptid`=`apt`.`id` INNER JOIN `build` ON `apt`.`buildid`=`build`.`id` "
            . "INNER JOIN `street` ON `build`.`streetid`=`street`.`id` WHERE `address`.`login`=" . osbbp_q($login));
    $fio = empty($realName) ? '' : $realName['realname'];
    $mobile = empty($phone) ? '' : $phone['mobile'];
    $addressText = empty($address) ? '' : $address['streetname'] . ' ' . $address['buildnum'] . '/' . $address['apt'];
    $serviceName = empty($category) ? '' : $category['service_name'];
    $payer = '<Fio>' . osbbp_x($fio) . '</Fio>
<Phone>' . osbbp_x($mobile) . '</Phone>
<Address>' . osbbp_x($addressText) . '</Address>';
    $company = '';
    if (!empty($agent)) {
        $company = '<CompanyInfo mfo="' . osbbp_x($agent['bankcode']) . '" okpo="' . osbbp_x($agent['edrpo']) . '" account="' . osbbp_x($agent['bankacc']) . '">
<CompanyCode>' . osbbp_x($companyCode) . '</CompanyCode>
<CompanyName>' . osbbp_x($agent['contrname']) . '</CompanyName>
</CompanyInfo>';
    }
    return ('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Transfer xmlns="http://debt.privatbank.ua/Transfer" interface="Debt" action="Search">
<Data xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:type="DebtPack" billPeriod="' . date('Ym') . '">
<PayerInfo billIdentifier="' . osbbp_x($account) . '">
' . $payer . '
</PayerInfo>
<ServiceGroup>
<DebtService serviceCode="' . osbbp_x($serviceCode) . '">
' . $company . '
<DebtInfo>
<Balance>' . osbbp_debt($premise['Cash']) . '</Balance>
</DebtInfo>
<ServiceName>' . osbbp_x($serviceName) . '</ServiceName>
<PayerInfo billIdentifier="' . osbbp_x($account) . '" ls="' . osbbp_x($account) . '">
' . $payer . '
</PayerInfo>
</DebtService>
</ServiceGroup>
</Data>
</Transfer>');
}

/**
 * Ответ «платёж принят/возможен»
 */
function osbbp_replyGateway($action, $reference) {
    return ('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Transfer xmlns="http://debt.privatbank.ua/Transfer" interface="Debt" action="' . osbbp_x($action) . '">
<Data xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:type="Gateway" reference="' . osbbp_x($reference) . '" />
</Transfer>');
}

/*
 * Обработка запроса
 */
$osbbpIp = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
$osbbpAgentId = isset($_GET['agent']) ? intval($_GET['agent']) : 0;
$osbbpKey = isset($_GET['key']) ? (string) $_GET['key'] : '';
$osbbpAgents = (isset($osbbpConfig['agents']) and is_array($osbbpConfig['agents'])) ? $osbbpConfig['agents'] : array();
$osbbpAllowedIps = (isset($osbbpConfig['allowed_ips']) and is_array($osbbpConfig['allowed_ips'])) ? $osbbpConfig['allowed_ips'] : array();
$osbbpServiceCode = isset($osbbpConfig['service_code']) ? $osbbpConfig['service_code'] : '1';

// секрет: без настроенного непустого секрета ОСББ запросы не принимаются
$osbbpSecret = (isset($osbbpAgents[$osbbpAgentId]['secret'])) ? (string) $osbbpAgents[$osbbpAgentId]['secret'] : '';
if ($osbbpSecret === '' or strlen($osbbpSecret) < 16 or ! hash_equals($osbbpSecret, $osbbpKey)) {
    osbbp_log($osbbpIp, $osbbpAgentId, '', '', '', 'denied: key');
    http_response_code(403);
    die('DENIED');
}
if (!osbbp_ipAllowed($osbbpIp, $osbbpAllowedIps)) {
    osbbp_log($osbbpIp, $osbbpAgentId, '', '', '', 'denied: ip');
    http_response_code(403);
    die('DENIED');
}
$osbbpCompanyCode = (!empty($osbbpAgents[$osbbpAgentId]['company_code'])) ? $osbbpAgents[$osbbpAgentId]['company_code'] : $osbbpAgentId;

$osbbpRequest = file_get_contents('php://input');
if (empty($osbbpRequest)) {
    osbbp_log($osbbpIp, $osbbpAgentId, '', '', '', 'empty request');
    die('EMPTY_REQUEST');
}
$osbbpXml = xml2array($osbbpRequest);
if (empty($osbbpXml) or ! isset($osbbpXml['Transfer_attr']['action'])) {
    osbbp_log($osbbpIp, $osbbpAgentId, '', '', '', 'bad xml');
    die('XML_PARSER_FAIL');
}
$osbbpAction = osbbp_str($osbbpXml['Transfer_attr']['action']);

if ($osbbpAction == 'Search') {
    $account = '';
    if (isset($osbbpXml['Transfer']['Data']['Unit_attr']['name']) and $osbbpXml['Transfer']['Data']['Unit_attr']['name'] == 'bill_identifier'
            and isset($osbbpXml['Transfer']['Data']['Unit_attr']['value'])) {
        $account = osbbp_str($osbbpXml['Transfer']['Data']['Unit_attr']['value']);
    }
    $premise = osbbp_findPremise($osbbpAgentId, $account);
    if (empty($premise)) {
        osbbp_log($osbbpIp, $osbbpAgentId, 'Search', $account, '', 'not found');
        die(osbbp_replyError('Search', '2', OSBBP_EX_NOT_FOUND));
    }
    osbbp_log($osbbpIp, $osbbpAgentId, 'Search', $account, osbbp_debt($premise['Cash']), 'ok');
    // в ответе — номер в том виде, как он записан в базе (плательщик мог набрать буквы в другом регистре)
    die(osbbp_replySearch($osbbpAgentId, $premise['account'], $premise, $osbbpCompanyCode, $osbbpServiceCode));
}

if ($osbbpAction == 'Check' or $osbbpAction == 'Pay') {
    $account = '';
    if (isset($osbbpXml['Transfer']['Data']['PayerInfo_attr']['billIdentifier'])) {
        $account = osbbp_str($osbbpXml['Transfer']['Data']['PayerInfo_attr']['billIdentifier']);
    }
    $premise = osbbp_findPremise($osbbpAgentId, $account);
    if (empty($premise)) {
        osbbp_log($osbbpIp, $osbbpAgentId, $osbbpAction, $account, '', 'not found');
        die(osbbp_replyError($osbbpAction, '2', OSBBP_EX_NOT_FOUND));
    }

    if ($osbbpAction == 'Check') {
        $reference = '';
        for ($i = 0; $i < 12; $i++) {
            $reference .= (string) mt_rand(0, 9);
        }
        osbbp_log($osbbpIp, $osbbpAgentId, 'Check', $account, '', 'ok');
        die(osbbp_replyGateway('Check', $reference));
    }

    // Pay
    $sumRaw = isset($osbbpXml['Transfer']['Data']['TotalSum']) ? osbbp_str($osbbpXml['Transfer']['Data']['TotalSum']) : '';
    $sum = str_replace(',', '.', $sumRaw);
    $reference = isset($osbbpXml['Transfer']['Data']['CompanyInfo']['CheckReference']) ? osbbp_str($osbbpXml['Transfer']['Data']['CompanyInfo']['CheckReference']) : '';
    if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/', $sum) or (float) $sum <= 0) {
        osbbp_log($osbbpIp, $osbbpAgentId, 'Pay', $account, $sumRaw, 'bad sum');
        die(osbbp_replyError('Pay', '2', OSBBP_EX_BAD_SUM));
    }
    if (!preg_match('/^[A-Za-z0-9_.\-]{1,64}$/', $reference)) {
        osbbp_log($osbbpIp, $osbbpAgentId, 'Pay', $account, $sum, 'bad reference');
        die(osbbp_replyError('Pay', '2', OSBBP_EX_BAD_SUM));
    }
    $hash = OSBBP_HASH_PREFIX . $reference;
    $existing = simple_query("SELECT `id` FROM `op_transactions` WHERE `hash`=" . osbbp_q($hash));
    if (!empty($existing)) {
        osbbp_log($osbbpIp, $osbbpAgentId, 'Pay', $account, $sum, 'duplicate');
        die(osbbp_replyError('Pay', '7', OSBBP_EX_DUPLICATE));
    }
    // идентификатор плательщика в OpenPayz: «ID ОСББ-номер счёта» (см. представление op_customers)
    // номер берётся из базы: плательщик мог набрать буквы в другом регистре
    $customerId = $osbbpAgentId . '-' . $premise['account'];
    op_TransactionAdd($hash, $sum, $customerId, OSBBP_PAYSYS, 'inputreference: ' . $reference);
    op_ProcessHandlers();
    osbbp_log($osbbpIp, $osbbpAgentId, 'Pay', $account, $sum, 'ok');
    die(osbbp_replyGateway('Pay', $reference));
}

osbbp_log($osbbpIp, $osbbpAgentId, substr($osbbpAction, 0, 20), '', '', 'unknown action');
die('UNKNOWN_ACTION');
