<?php

/**
 * Модуль «ОСББ»: оповещения.
 *
 *  - SMS должникам о балансе (через штатную очередь SMS Ubilling, провайдер TurboSMS);
 *  - квитанции по электронной почте и в Telegram после начисления.
 *
 * Сообщения ставятся в штатные очереди Ubilling; отправляет их SendDog.
 * В журнале osbb_delivery статус «sent» означает «поставлено в очередь».
 */
class OsbbNotify extends OsbbReports {

    const TABLE_SETTINGS = 'osbb_agent_settings';
    const TABLE_DELIVERY = 'osbb_delivery';

    /**
     * Адрес формы быстрой оплаты Приват24 (как в штатном кабинете Ubilling)
     */
    const PRIVAT_PAY_URL = 'https://next.privat24.ua/payments/form/';

    /**
     * Часы, в которые по расписанию отправляются SMS, по умолчанию
     */
    const SMS_HOUR_FROM = 9;
    const SMS_HOUR_TO = 20;

    /**
     * Настройки ОСББ, загружаются при первом обращении
     *
     * @var array
     */
    protected $agentSettings = array();

    // ---------------------------------------------------------------
    // Настройки ОСББ
    // ---------------------------------------------------------------

    /**
     * Шаблон SMS по умолчанию
     *
     * @return string
     */
    public static function defaultSmsTemplate() {
        return ('ОСББ: борг {DEBT} грн, особовий рахунок {ACCOUNT}. Сплатіть, будь ласка, у Приват24.');
    }

    /**
     * Возвращает настройки оповещений ОСББ
     *
     * @param int $agentId
     *
     * @return array
     */
    public function getAgentSettings($agentId) {
        $agentId = intval($agentId);
        if (!isset($this->agentSettings[$agentId])) {
            $defaults = array(
                'agentid' => $agentId,
                'debt_months' => self::DEBT_MONTHS_DEFAULT,
                'sms_enabled' => 0,
                'sms_days' => '10',
                'sms_template' => self::defaultSmsTemplate(),
                'email_enabled' => 0,
                'telegram_enabled' => 0,
                'privat_token' => '',
            );
            $row = simple_query("SELECT * FROM `" . self::TABLE_SETTINGS . "` WHERE `agentid`=" . $this->q($agentId));
            if (!empty($row)) {
                foreach ($defaults as $key => $value) {
                    if (isset($row[$key]) and ! is_null($row[$key])) {
                        $defaults[$key] = $row[$key];
                    }
                }
                if (trim($defaults['sms_template']) === '') {
                    $defaults['sms_template'] = self::defaultSmsTemplate();
                }
            }
            $this->agentSettings[$agentId] = $defaults;
        }
        return ($this->agentSettings[$agentId]);
    }

    /**
     * Разбирает строку дней месяца «10,20» в список чисел 1..28
     *
     * @param string $raw
     *
     * @return array|false false, если строка неверна
     */
    public static function parseDays($raw) {
        $result = array();
        $raw = trim((string) $raw);
        if ($raw === '') {
            return ($result);
        }
        foreach (explode(',', $raw) as $each) {
            $each = trim($each);
            if (!preg_match('/^\d{1,2}$/', $each) or (int) $each < 1 or (int) $each > 28) {
                return (false);
            }
            $result[(int) $each] = (int) $each;
        }
        ksort($result);
        return (array_values($result));
    }

    /**
     * Сохраняет настройки оповещений ОСББ
     *
     * @param int $agentId
     * @param array $input
     *
     * @return string текст ошибки или пустая строка
     */
    public function saveAgentSettings($agentId, $input) {
        $agentId = intval($agentId);
        if (!isset($this->agents[$agentId])) {
            return (__('OSBB is not selected'));
        }
        $months = isset($input['debt_months']) ? trim((string) $input['debt_months']) : '';
        if (!preg_match('/^\d{1,2}$/', $months)) {
            return (__('Number of months must be an integer from 0 to 99'));
        }
        $days = self::parseDays(isset($input['sms_days']) ? $input['sms_days'] : '');
        if ($days === false) {
            return (__('Days of month must be numbers from 1 to 28 separated by commas'));
        }
        $template = isset($input['sms_template']) ? trim((string) $input['sms_template']) : '';
        if ($template === '') {
            $template = self::defaultSmsTemplate();
        }
        $template = mb_substr($template, 0, 500, 'UTF-8');
        $token = isset($input['privat_token']) ? trim((string) $input['privat_token']) : '';
        if ($token !== '' and ! preg_match('/^[A-Za-z0-9_\-]{4,128}$/', $token)) {
            return (__('Privat24 token may contain only latin letters, digits, dash and underscore'));
        }
        $smsEnabled = (!empty($input['sms_enabled'])) ? 1 : 0;
        $emailEnabled = (!empty($input['email_enabled'])) ? 1 : 0;
        $telegramEnabled = (!empty($input['telegram_enabled'])) ? 1 : 0;
        nr_query("INSERT INTO `" . self::TABLE_SETTINGS . "` (`agentid`,`debt_months`,`sms_enabled`,`sms_days`,`sms_template`,`email_enabled`,`telegram_enabled`,`privat_token`) VALUES ("
                . $this->q($agentId) . "," . $this->q(intval($months)) . "," . $this->q($smsEnabled) . "," . $this->q(implode(',', $days)) . "," . $this->q($template) . ","
                . $this->q($emailEnabled) . "," . $this->q($telegramEnabled) . "," . $this->q($token) . ") "
                . "ON DUPLICATE KEY UPDATE `debt_months`=VALUES(`debt_months`), `sms_enabled`=VALUES(`sms_enabled`), `sms_days`=VALUES(`sms_days`), "
                . "`sms_template`=VALUES(`sms_template`), `email_enabled`=VALUES(`email_enabled`), `telegram_enabled`=VALUES(`telegram_enabled`), `privat_token`=VALUES(`privat_token`)");
        unset($this->agentSettings[$agentId]);
        log_register('OSBB NOTIFY SETTINGS AGENT [' . $agentId . '] MONTHS `' . intval($months) . '` SMS `' . $smsEnabled . '` DAYS `' . implode(',', $days) . '`');
        return ('');
    }

    // ---------------------------------------------------------------
    // Вспомогательное
    // ---------------------------------------------------------------

    /**
     * Приводит мобильный номер к виду +380XXXXXXXXX. Пустая строка, если номер не распознан.
     *
     * @param string $raw
     *
     * @return string
     */
    public static function normalizeMobile($raw) {
        $digits = preg_replace('/[^0-9]/', '', (string) $raw);
        if (strlen($digits) == 10 and $digits[0] == '0') {
            return ('+38' . $digits);
        }
        if (strlen($digits) == 12 and substr($digits, 0, 3) == '380') {
            return ('+' . $digits);
        }
        if (strlen($digits) == 11 and substr($digits, 0, 2) == '80') {
            return ('+3' . $digits);
        }
        if (strlen($digits) >= 11 and strlen($digits) <= 15 and strpos((string) $raw, '+') !== false) {
            return ('+' . $digits);
        }
        return ('');
    }

    /**
     * Считает, из скольких частей будет состоять SMS
     *
     * @param string $text
     *
     * @return int
     */
    public static function smsParts($text) {
        $length = mb_strlen($text, 'UTF-8');
        if ($length == 0) {
            return (0);
        }
        $latinOnly = (bool) preg_match('/^[\x20-\x7E\r\n]*$/', $text);
        $single = $latinOnly ? 160 : 70;
        $multi = $latinOnly ? 153 : 67;
        return (($length <= $single) ? 1 : (int) ceil($length / $multi));
    }

    /**
     * Адрес кабинета жильца из опции OSBB_CABINET_URL
     *
     * @return string
     */
    protected function getCabinetUrl() {
        return ((isset($this->altCfg['OSBB_CABINET_URL'])) ? trim($this->altCfg['OSBB_CABINET_URL']) : '');
    }

    /**
     * Адрес быстрой оплаты Приват24 для счёта, если у ОСББ задан токен
     *
     * @param int $agentId
     * @param string $account
     * @param int $sumCents
     *
     * @return string
     */
    public function getPrivatPayUrl($agentId, $account, $sumCents = 0) {
        $settings = $this->getAgentSettings($agentId);
        if (empty($settings['privat_token'])) {
            return ('');
        }
        $params = array('token' => $settings['privat_token'], 'personalAccount' => (string) $account);
        if ($sumCents > 0) {
            $params['sum'] = self::centsToStr($sumCents);
        }
        $params['outSource'] = 'QR-mob';
        return (self::PRIVAT_PAY_URL . json_encode($params));
    }

    /**
     * Адрес оплаты для квитанции: быстрая оплата Приват24, иначе адрес из OSBB_PAY_URL
     *
     * @param array $data данные квитанции
     *
     * @return string
     */
    protected function getPayUrl($data) {
        $privat = $this->getPrivatPayUrl($data['premise']['agentid'], $data['account'], max(0, $data['currentDebt']));
        if ($privat !== '') {
            return ($privat);
        }
        return (parent::getPayUrl($data));
    }

    /**
     * Проверяет, отправлялось ли уже такое сообщение
     *
     * @param string $kind receipt|debt
     * @param string $login
     * @param string $channel
     * @param string $period для квитанций — месяц, для долгов — пусто
     * @param string $day для долгов — дата ГГГГ-ММ-ДД
     *
     * @return bool
     */
    protected function isDelivered($kind, $login, $channel, $period = '', $day = '') {
        $query = "SELECT `id` FROM `" . self::TABLE_DELIVERY . "` WHERE `kind`=" . $this->q($kind) . " AND `login`=" . $this->q($login)
                . " AND `channel`=" . $this->q($channel) . " AND `status`='sent'";
        if ($period !== '') {
            $query .= " AND `period`=" . $this->q($period);
        }
        if ($day !== '') {
            $query .= " AND `sent_at`>=" . $this->q($day . ' 00:00:00') . " AND `sent_at`<=" . $this->q($day . ' 23:59:59');
        }
        $row = simple_query($query . " LIMIT 1");
        return (!empty($row));
    }

    /**
     * Записывает отправку в журнал
     */
    protected function logDelivery($kind, $period, $login, $amountCents, $channel, $ok) {
        nr_query("INSERT INTO `" . self::TABLE_DELIVERY . "` (`kind`,`period`,`login`,`amount`,`channel`,`status`,`sent_at`) VALUES ("
                . $this->q($kind) . "," . $this->q($period) . "," . $this->q($login) . "," . $this->q(self::centsToStr($amountCents)) . ","
                . $this->q($channel) . "," . $this->q($ok ? 'sent' : 'failed') . "," . $this->q(curdatetime()) . ")");
    }

    // ---------------------------------------------------------------
    // SMS должникам
    // ---------------------------------------------------------------

    /**
     * Подставляет значения в шаблон SMS
     *
     * @param string $template
     * @param string $login
     * @param int $debtCents
     * @param array $premise
     * @param array $allAddress
     *
     * @return string
     */
    public function renderSmsText($template, $login, $debtCents, $premise, $allAddress) {
        $agentName = isset($this->agents[$premise['agentid']]) ? $this->agents[$premise['agentid']]['contrname'] : '';
        $text = str_replace(
                array('{DEBT}', '{ACCOUNT}', '{ADDRESS}', '{OSBB}', '{URL}'),
                array(self::centsToStr($debtCents), self::accountLabel($premise), isset($allAddress[$login]) ? $allAddress[$login] : '', $agentName, $this->getCabinetUrl()),
                $template);
        return (trim(preg_replace('/\s+/u', ' ', $text)));
    }

    /**
     * Отправляет SMS должникам ОСББ. Одному счёту — не больше одного SMS в день.
     *
     * @param int $agentId
     * @param bool $force отправлять, даже если SMS для ОСББ выключены (ручной запуск)
     *
     * @return array array('sent' => int, 'nophone' => array, 'optout' => int, 'already' => int, 'debtors' => int)
     */
    public function sendDebtSms($agentId, $force = false) {
        $result = array('sent' => 0, 'nophone' => array(), 'optout' => 0, 'already' => 0, 'debtors' => 0);
        $settings = $this->getAgentSettings($agentId);
        if (!$settings['sms_enabled'] and ! $force) {
            return ($result);
        }
        $debtors = $this->getDebtors($agentId, intval($settings['debt_months']), 0);
        $result['debtors'] = sizeof($debtors);
        if (empty($debtors)) {
            return ($result);
        }
        $allAddress = zb_AddressGetFulladdresslist();
        $allMobiles = $this->getAllMobiles();
        $sms = new UbillingSMS();
        $today = date('Y-m-d');
        foreach ($debtors as $login => $each) {
            if (!empty($each['premise']['sms_off'])) {
                $result['optout'] ++;
                continue;
            }
            $number = self::normalizeMobile(isset($allMobiles[$login]) ? $allMobiles[$login] : '');
            if ($number === '') {
                $result['nophone'][] = self::accountLabel($each['premise']);
                continue;
            }
            if ($this->isDelivered('debt', $login, 'sms', '', $today)) {
                $result['already'] ++;
                continue;
            }
            $text = $this->renderSmsText($settings['sms_template'], $login, $each['debt'], $each['premise'], $allAddress);
            $queued = $sms->sendSMS($number, $text, false, 'OSBB');
            $this->logDelivery('debt', '', $login, $each['debt'], 'sms', !empty($queued));
            if (!empty($queued)) {
                $result['sent'] ++;
            }
        }
        log_register('OSBB DEBT SMS AGENT [' . intval($agentId) . '] SENT `' . $result['sent'] . '` NOPHONE `' . sizeof($result['nophone']) . '`');
        return ($result);
    }

    // ---------------------------------------------------------------
    // Квитанции по почте и в Telegram
    // ---------------------------------------------------------------

    /**
     * Текст сообщения о квитанции
     *
     * @param array $data данные квитанции
     *
     * @return string
     */
    protected function receiptMessage($data) {
        $agentName = isset($data['agent']['contrname']) ? $data['agent']['contrname'] : '';
        $period = substr($data['period'], 5, 2) . '.' . substr($data['period'], 0, 4);
        $lines = array();
        $lines[] = $agentName . '. ' . __('Receipt for') . ' ' . $period . '.';
        $lines[] = __('Account') . ': ' . $data['account'] . ', ' . $data['address'] . '.';
        $lines[] = __('Charged') . ': ' . self::centsToStr($data['charged']) . '. ' . __('Paid in this month') . ': ' . self::centsToStr($data['paid']) . '.';
        if ($data['currentDebt'] > 0) {
            $lines[] = __('Debt as of') . ' ' . date('d.m.Y') . ': ' . self::centsToStr($data['currentDebt']) . '.';
        } else {
            $lines[] = __('No debt as of') . ' ' . date('d.m.Y') . '.';
        }
        $cabinet = $this->getCabinetUrl();
        if ($cabinet !== '') {
            $lines[] = __('Receipt and payment') . ': ' . $cabinet;
        }
        return (implode("\n", $lines));
    }

    /**
     * Отправляет квитанции за начисленный месяц по включённым каналам тем, кому ещё не отправляли
     *
     * @param int $agentId
     * @param string $period
     *
     * @return array array('error' => string, 'email' => int, 'telegram' => int)
     */
    public function sendReceipts($agentId, $period) {
        $result = array('error' => '', 'email' => 0, 'telegram' => 0);
        $agentId = intval($agentId);
        $settings = $this->getAgentSettings($agentId);
        $periodRow = $this->getPeriod($agentId, $period);
        if (empty($periodRow) or $periodRow['status'] == 'open') {
            $result['error'] = __('Receipts can be sent only for charged month');
            return ($result);
        }
        if (!$settings['email_enabled'] and ! $settings['telegram_enabled']) {
            $result['error'] = __('Email and Telegram delivery are disabled for this OSBB');
            return ($result);
        }
        $logins = simple_queryall("SELECT DISTINCT `c`.`login` FROM `" . self::TABLE_CHARGES . "` `c` INNER JOIN `" . self::TABLE_PREMISES . "` `p` ON `p`.`login`=`c`.`login` "
                . "WHERE `p`.`agentid`=" . $this->q($agentId) . " AND `c`.`period`=" . $this->q($period) . " AND `c`.`type`<>'opening' AND `c`.`cancelled`=0");
        if (empty($logins)) {
            return ($result);
        }
        $premises = $this->getPremises($agentId);
        $allEmails = array();
        $emailsRaw = simple_queryall("SELECT `login`,`email` FROM `emails`");
        if (!empty($emailsRaw)) {
            foreach ($emailsRaw as $each) {
                $allEmails[$each['login']] = trim($each['email']);
            }
        }
        $chats = array();
        $botToken = (isset($this->altCfg['CLAPTRAPBOT_TOKEN'])) ? trim($this->altCfg['CLAPTRAPBOT_TOKEN']) : '';
        if ($settings['telegram_enabled'] and $botToken !== '') {
            $chatsRaw = simple_queryall("SELECT `login`,`chatid` FROM `ct_auth` WHERE `active`=1");
            if (!empty($chatsRaw)) {
                foreach ($chatsRaw as $each) {
                    $chats[$each['login']][$each['chatid']] = $each['chatid'];
                }
            }
        }
        $attachPdf = (!empty($this->altCfg['OSBB_EMAIL_PDF']));
        $mailer = null;
        $telegram = null;

        foreach ($logins as $row) {
            $login = $row['login'];
            if (!isset($premises[$login])) {
                continue;
            }
            $premise = $premises[$login];
            $data = null;
            // почта
            if ($settings['email_enabled'] and ! empty($premise['notify_email']) and ! empty($allEmails[$login])
                    and filter_var($allEmails[$login], FILTER_VALIDATE_EMAIL) and ! $this->isDelivered('receipt', $login, 'email', $period)) {
                $data = $this->getReceiptData($login, $period);
                $subject = __('Receipt for') . ' ' . substr($period, 5, 2) . '.' . substr($period, 0, 4) . ', ' . __('Account') . ' ' . $data['account'];
                $ok = false;
                if ($attachPdf) {
                    if (is_null($mailer)) {
                        $mailer = new UbillingPHPMail();
                    }
                    $pdf = $this->buildReceiptPdf($login, $period);
                    $attachPath = 'exports/osbb_receipt_' . preg_replace('/[^0-9]/', '', $data['account']) . '_' . $period . '_' . zb_rand_string(6) . '.pdf';
                    if ($pdf !== '' and file_put_contents($attachPath, $pdf) !== false) {
                        $ok = $mailer->sendEmail($allEmails[$login], $subject, $this->receiptMessage($data), $attachPath, false, '', array(), 'OSBB');
                    }
                } else {
                    if (is_null($mailer)) {
                        $mailer = new UbillingMail();
                    }
                    $ok = $mailer->sendEmail($allEmails[$login], $subject, $this->receiptMessage($data), 'OSBB');
                }
                $this->logDelivery('receipt', $period, $login, max(0, $data['currentDebt']), 'email', $ok);
                if ($ok) {
                    $result['email'] ++;
                }
            }
            // Telegram
            if ($settings['telegram_enabled'] and ! empty($premise['notify_telegram']) and ! empty($chats[$login])
                    and ! $this->isDelivered('receipt', $login, 'telegram', $period)) {
                if (is_null($data)) {
                    $data = $this->getReceiptData($login, $period);
                }
                if (is_null($telegram)) {
                    $telegram = new UbillingTelegram();
                }
                $message = str_replace('"', "'", $this->receiptMessage($data));
                $ok = false;
                foreach ($chats[$login] as $chatId) {
                    if ($telegram->sendMessage($chatId, $message, false, 'OSBB', $botToken)) {
                        $ok = true;
                    }
                }
                $this->logDelivery('receipt', $period, $login, max(0, $data['currentDebt']), 'telegram', $ok);
                if ($ok) {
                    $result['telegram'] ++;
                }
            }
        }
        log_register('OSBB RECEIPTS AGENT [' . $agentId . '] PERIOD `' . $period . '` EMAIL `' . $result['email'] . '` TELEGRAM `' . $result['telegram'] . '`');
        return ($result);
    }

    // ---------------------------------------------------------------
    // По расписанию
    // ---------------------------------------------------------------

    /**
     * Ежедневная задача: рассылает квитанции за последний начисленный месяц
     * и, в заданные дни и часы, SMS должникам.
     *
     * @return string краткий итог
     */
    public function runScheduled() {
        $summary = array();
        $period = self::lastChargeablePeriod();
        $day = (int) date('j');
        $hour = (int) date('G');
        $hourFrom = (isset($this->altCfg['OSBB_SMS_HOUR_FROM']) and $this->altCfg['OSBB_SMS_HOUR_FROM'] !== '') ? intval($this->altCfg['OSBB_SMS_HOUR_FROM']) : self::SMS_HOUR_FROM;
        $hourTo = (isset($this->altCfg['OSBB_SMS_HOUR_TO']) and $this->altCfg['OSBB_SMS_HOUR_TO'] !== '') ? intval($this->altCfg['OSBB_SMS_HOUR_TO']) : self::SMS_HOUR_TO;
        foreach ($this->agents as $agentId => $agent) {
            $settings = $this->getAgentSettings($agentId);
            $line = array();
            if ($settings['email_enabled'] or $settings['telegram_enabled']) {
                $periodRow = $this->getPeriod($agentId, $period);
                if (!empty($periodRow) and $periodRow['status'] != 'open') {
                    $sent = $this->sendReceipts($agentId, $period);
                    $line[] = 'receipts email ' . $sent['email'] . ' telegram ' . $sent['telegram'];
                }
            }
            if ($settings['sms_enabled']) {
                $days = self::parseDays($settings['sms_days']);
                if (is_array($days) and in_array($day, $days)) {
                    if ($hour >= $hourFrom and $hour < $hourTo) {
                        $sent = $this->sendDebtSms($agentId);
                        $line[] = 'sms ' . $sent['sent'] . ' nophone ' . sizeof($sent['nophone']) . ' already ' . $sent['already'];
                    } else {
                        $line[] = 'sms skipped: out of hours';
                    }
                }
            }
            if (!empty($line)) {
                $summary[] = '[' . $agentId . '] ' . implode(', ', $line);
            }
        }
        return (empty($summary) ? 'nothing to send' : implode('; ', $summary));
    }

    // ---------------------------------------------------------------
    // Экран оповещений
    // ---------------------------------------------------------------

    /**
     * Кнопки разделов модуля, с разделом оповещений
     *
     * @return string
     */
    public function renderControls() {
        $result = parent::renderControls();
        $delimiter = wf_delimiter();
        if (substr($result, -strlen($delimiter)) == $delimiter) {
            $result = substr($result, 0, -strlen($delimiter));
        }
        $result .= wf_Link(self::URL_ME . '&action=notify', wf_img('skins/icon_sms_micro.gif') . ' ' . __('OSBB notifications'), false, 'ubButton');
        return ($result . $delimiter);
    }

    /**
     * Экран оповещений: настройки ОСББ, ручной запуск, журнал отправки
     *
     * @param int $agentId
     *
     * @return string
     */
    public function renderNotify($agentId) {
        $agentId = intval($agentId);
        if (!isset($this->agents[$agentId])) {
            $agentIds = array_keys($this->agents);
            $agentId = (!empty($agentIds)) ? $agentIds[0] : 0;
        }
        $result = $this->renderAgentPicker('notify', $agentId);
        if (empty($agentId)) {
            return ($result);
        }
        $settings = $this->getAgentSettings($agentId);
        $baseUrl = self::URL_ME . '&action=notify&agentid=' . $agentId;

        if (cfr(self::RIGHT_EDIT)) {
            $inputs = wf_HiddenInput('osbbnotifysave', 'true');
            $inputs .= wf_tag('b') . __('Debt SMS') . wf_tag('b', true) . wf_tag('br');
            $inputs .= wf_CheckInput('sms_enabled', __('Send debt SMS by schedule'), true, (bool) $settings['sms_enabled']);
            $inputs .= wf_TextInput('debt_months', __('Debt is more than charges for months'), $settings['debt_months'], true, 3);
            $inputs .= wf_TextInput('sms_days', __('Days of month to send, comma separated'), $settings['sms_days'], true, 12);
            $inputs .= wf_TextInput('sms_template', __('SMS text'), $settings['sms_template'], true, 90);
            $inputs .= __('Macros') . ': {DEBT} {ACCOUNT} {ADDRESS} {OSBB} {URL}' . wf_tag('br') . wf_tag('br');
            $inputs .= wf_tag('b') . __('Receipts') . wf_tag('b', true) . wf_tag('br');
            $inputs .= wf_CheckInput('email_enabled', __('Send receipts by email'), true, (bool) $settings['email_enabled']);
            $inputs .= wf_CheckInput('telegram_enabled', __('Send receipts to Telegram'), true, (bool) $settings['telegram_enabled']);
            $inputs .= wf_TextInput('privat_token', __('Privat24 fast payment token'), $settings['privat_token'], true, 40);
            $inputs .= wf_Submit(__('Save'));
            $result .= wf_Form($baseUrl, 'POST', $inputs, 'glamour') . wf_CleanDiv();
        }

        // пример SMS
        $sample = $this->renderSmsText($settings['sms_template'], '', 123456, array('agentid' => $agentId, 'account' => '000123', 'login' => ''), array('' => __('Address')));
        $result .= $this->messages->getStyledMessage(__('SMS example') . ': ' . $this->h($sample) . ' — ' . __('characters') . ': ' . mb_strlen($sample, 'UTF-8')
                . ', ' . __('SMS parts') . ': ' . self::smsParts($sample), 'info');

        $debtors = $this->getDebtors($agentId, intval($settings['debt_months']), 0);
        $result .= $this->messages->getStyledMessage(__('Debtors by current settings') . ': ' . sizeof($debtors), 'info');

        if (cfr(self::RIGHT_CHARGE)) {
            $period = self::lastChargeablePeriod();
            $result .= wf_JSAlert($baseUrl . '&senddebtsms=true', wf_img('skins/icon_sms_micro.gif') . ' ' . __('Send debt SMS now'), __('SMS will be sent to all debtors of this OSBB. Continue?'), '', 'ubButton') . ' ';
            $result .= wf_JSAlert($baseUrl . '&sendreceipts=' . $period, wf_img('skins/icon_mail.gif') . ' ' . __('Send receipts for') . ' ' . $period, __('Receipts will be sent to everyone who has not received them yet. Continue?'), '', 'ubButton');
            $result .= wf_delimiter(0);
        }

        // журнал
        $result .= wf_tag('h3') . __('Delivery log') . wf_tag('h3', true);
        $rows = simple_queryall("SELECT `d`.* FROM `" . self::TABLE_DELIVERY . "` `d` INNER JOIN `" . self::TABLE_PREMISES . "` `p` ON `p`.`login`=`d`.`login` "
                . "WHERE `p`.`agentid`=" . $this->q($agentId) . " ORDER BY `d`.`id` DESC LIMIT 300");
        if (empty($rows)) {
            $result .= $this->messages->getStyledMessage(__('Nothing has been sent yet'), 'info');
        } else {
            $kinds = array('receipt' => __('Receipt'), 'debt' => __('Debt SMS'), 'remind' => __('Payment reminder'), 'announce' => __('Announcement'));
            $cells = wf_TableCell(__('Date')) . wf_TableCell(__('Type')) . wf_TableCell(__('Month')) . wf_TableCell(__('Account'))
                    . wf_TableCell(__('Amount')) . wf_TableCell(__('Channel')) . wf_TableCell(__('Result'));
            $tableRows = wf_TableRow($cells, 'row1');
            foreach ($rows as $each) {
                $cells = wf_TableCell($this->h($each['sent_at'])) . wf_TableCell(isset($kinds[$each['kind']]) ? $kinds[$each['kind']] : $this->h($each['kind'])) . wf_TableCell($this->h($each['period']))
                        . wf_TableCell(wf_Link(self::URL_ME . '&username=' . $each['login'], $this->h($this->accountOf($each['login']))))
                        . wf_TableCell($this->h($each['amount'])) . wf_TableCell($this->h($each['channel']))
                        . wf_TableCell(($each['status'] == 'sent') ? __('Queued') : __('Failed'));
                $tableRows .= wf_TableRow($cells, 'row5');
            }
            $result .= wf_TableBody($tableRows, '100%', '0', 'sortable');
        }
        return ($result);
    }
}
