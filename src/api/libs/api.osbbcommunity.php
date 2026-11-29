<?php

/**
 * Модуль «ОСББ»: сводка для правления и общение с жильцами —
 * объявления, заявки, документы, контакты, опросы, напоминания об оплате.
 */
class OsbbCommunity extends OsbbExport {

    const TABLE_COMM_SETTINGS = 'osbb_community_settings';
    const TABLE_ANNOUNCEMENTS = 'osbb_announcements';
    const TABLE_REQUESTS = 'osbb_requests';
    const TABLE_DOCUMENTS = 'osbb_documents';
    const TABLE_POLLS = 'osbb_polls';
    const TABLE_VOTES = 'osbb_poll_votes';
    const TABLE_VEHICLES = 'osbb_vehicles';
    const TABLE_CONTACTS = 'osbb_contacts';

    /**
     * Сколько автомобилей можно записать на одно помещение
     */
    const VEHICLES_PER_PREMISE = 5;

    /**
     * Право на объявления, заявки, документы, опросы и их настройки
     */
    const RIGHT_COMM = 'OSBBCOMM';

    /**
     * Каталог файлов документов ОСББ
     */
    const DOCS_PATH = 'content/documents/osbb/';

    /**
     * Наибольший размер документа, байт
     */
    const DOC_MAX_SIZE = 10485760;

    /**
     * Сколько месяцев показывает сводка
     */
    const DASHBOARD_MONTHS = 12;

    /**
     * Разрешённые расширения документов и их типы
     *
     * @return array
     */
    public static function docTypes() {
        return (array(
            'pdf' => 'application/pdf',
            'doc' => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xls' => 'application/vnd.ms-excel',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'txt' => 'text/plain',
        ));
    }

    /**
     * Приводит выбранное ОСББ к существующему
     *
     * @param int $agentId
     *
     * @return int
     */
    protected function pickAgent($agentId) {
        $agentId = intval($agentId);
        if (!isset($this->agents[$agentId])) {
            $agentIds = array_keys($this->agents);
            $agentId = (!empty($agentIds)) ? intval($agentIds[0]) : 0;
        }
        return ($agentId);
    }

    /**
     * Обрезает и чистит строку, пришедшую из формы
     *
     * @param mixed $raw
     * @param int $maxLen
     *
     * @return string
     */
    protected static function cleanText($raw, $maxLen) {
        $text = trim(str_replace("\r", '', (string) $raw));
        return (mb_substr($text, 0, $maxLen, 'UTF-8'));
    }

    // ---------------------------------------------------------------
    // Настройки
    // ---------------------------------------------------------------

    /**
     * Настройки общения с жильцами для ОСББ
     *
     * @param int $agentId
     *
     * @return array
     */
    public function getCommunitySettings($agentId) {
        $result = array('agentid' => intval($agentId), 'debtors_public' => 0, 'remind_enabled' => 0, 'remind_day' => 15, 'contacts' => '');
        $row = simple_query("SELECT * FROM `" . self::TABLE_COMM_SETTINGS . "` WHERE `agentid`=" . $this->q(intval($agentId)));
        if (!empty($row)) {
            foreach ($result as $key => $value) {
                if (isset($row[$key]) and ! is_null($row[$key])) {
                    $result[$key] = $row[$key];
                }
            }
        }
        return ($result);
    }

    /**
     * Сохраняет настройки общения с жильцами
     *
     * @param int $agentId
     * @param array $input
     *
     * @return string текст ошибки или пустая строка
     */
    public function saveCommunitySettings($agentId, $input) {
        $agentId = intval($agentId);
        if (!isset($this->agents[$agentId])) {
            return (__('OSBB is not selected'));
        }
        $day = isset($input['remind_day']) ? trim((string) $input['remind_day']) : '';
        if (!preg_match('/^\d{1,2}$/', $day) or (int) $day < 1 or (int) $day > 28) {
            return (__('Reminder day must be a number from 1 to 28'));
        }
        $public = (!empty($input['debtors_public'])) ? 1 : 0;
        $remind = (!empty($input['remind_enabled'])) ? 1 : 0;
        $contacts = self::cleanText(isset($input['contacts']) ? $input['contacts'] : '', 4000);
        nr_query("INSERT INTO `" . self::TABLE_COMM_SETTINGS . "` (`agentid`,`debtors_public`,`remind_enabled`,`remind_day`,`contacts`) VALUES ("
                . $this->q($agentId) . "," . $this->q($public) . "," . $this->q($remind) . "," . $this->q(intval($day)) . "," . $this->q($contacts) . ") "
                . "ON DUPLICATE KEY UPDATE `debtors_public`=VALUES(`debtors_public`), `remind_enabled`=VALUES(`remind_enabled`), "
                . "`remind_day`=VALUES(`remind_day`), `contacts`=VALUES(`contacts`)");
        log_register('OSBB COMMUNITY SETTINGS AGENT [' . $agentId . '] DEBTORS `' . $public . '` REMIND `' . $remind . '` DAY `' . intval($day) . '`');
        return ('');
    }

    // ---------------------------------------------------------------
    // Сводка для правления
    // ---------------------------------------------------------------

    /**
     * Данные сводки: помесячно начислено, оплачено, долг на конец месяца, собираемость нарастающим итогом
     *
     * @param int $agentId
     *
     * @return array array('months' => array(period => array(charged, paid, debtEnd, rate)), 'debt', 'overpay', 'debtors', 'premises')
     */
    public function buildDashboard($agentId) {
        $agentId = intval($agentId);
        $result = array('months' => array(), 'debt' => 0, 'overpay' => 0, 'debtors' => 0, 'premises' => 0);
        $premises = $this->getPremises($agentId);
        $result['premises'] = sizeof($premises);
        if (empty($premises)) {
            return ($result);
        }
        $allCash = $this->getAllCashCents();
        foreach ($premises as $login => $each) {
            $debt = isset($allCash[$login]) ? -$allCash[$login] : 0;
            if ($debt > 0) {
                $result['debt'] += $debt;
                $result['debtors'] ++;
            } else {
                $result['overpay'] += -$debt;
            }
        }
        // начисления по месяцам; начальные остатки считаются отдельно
        $charged = array();
        $opening = array();
        $rows = simple_queryall("SELECT `c`.`period`, `c`.`type`='opening' AS `isopening`, SUM(`c`.`amount`) AS `total` FROM `" . self::TABLE_CHARGES . "` `c` "
                . "INNER JOIN `" . self::TABLE_PREMISES . "` `p` ON `p`.`login`=`c`.`login` WHERE `p`.`agentid`=" . $this->q($agentId)
                . " GROUP BY `c`.`period`, `isopening`");
        if (!empty($rows)) {
            foreach ($rows as $each) {
                if ($each['isopening']) {
                    $opening[$each['period']] = self::sqlCents($each['total']);
                } else {
                    $charged[$each['period']] = self::sqlCents($each['total']);
                }
            }
        }
        $paid = array();
        $rows = simple_queryall("SELECT DATE_FORMAT(`y`.`date`,'%Y-%m') AS `period`, SUM(CAST(`y`.`summ` AS DECIMAL(12,2))) AS `total` FROM `payments` `y` "
                . "INNER JOIN `" . self::TABLE_PREMISES . "` `p` ON `p`.`login`=`y`.`login` WHERE `p`.`agentid`=" . $this->q($agentId)
                . " AND `y`.`note` NOT LIKE 'BALANCESET:%' AND `y`.`note` NOT LIKE 'MOCK:%' GROUP BY `period`");
        if (!empty($rows)) {
            foreach ($rows as $each) {
                $paid[$each['period']] = self::sqlCents($each['total']);
            }
        }
        $allPeriods = array_unique(array_merge(array_keys($charged), array_keys($opening), array_keys($paid)));
        if (empty($allPeriods)) {
            return ($result);
        }
        sort($allPeriods);
        // от первого месяца с данными до текущего, без пропусков
        $period = $allPeriods[0];
        $current = date('Y-m');
        $balance = 0;
        $cumCharged = 0;
        $cumPaid = 0;
        $all = array();
        $guard = 0;
        while ($period <= $current and $guard < 600) {
            $c = isset($charged[$period]) ? $charged[$period] : 0;
            $y = isset($paid[$period]) ? $paid[$period] : 0;
            $balance += $c + (isset($opening[$period]) ? $opening[$period] : 0) - $y;
            // собираемость считается нарастающим итогом: квартплата за месяц начисляется 1-го числа следующего
            // и оплачивается позже, поэтому сравнение оплат и начислений одного месяца ничего не показывает
            $cumCharged += $c + (isset($opening[$period]) ? $opening[$period] : 0);
            $cumPaid += $y;
            $all[$period] = array('charged' => $c, 'paid' => $y, 'debtEnd' => $balance, 'rate' => ($cumCharged > 0) ? round($cumPaid * 100 / $cumCharged, 1) : null);
            $period = substr(self::nextMonthStart($period), 0, 7);
            $guard++;
        }
        $result['months'] = array_slice($all, -self::DASHBOARD_MONTHS, null, true);
        return ($result);
    }

    /**
     * Столбчатая диаграмма «начислено / оплачено» по месяцам
     *
     * @param array $months
     *
     * @return string
     */
    protected function renderDashboardChart($months) {
        $max = 1;
        foreach ($months as $each) {
            $max = max($max, $each['charged'], $each['paid']);
        }
        $count = sizeof($months);
        $step = 64;
        $height = 180;
        $width = max(240, $count * $step + 20);
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $width . '" height="' . ($height + 44) . '" role="img" aria-label="' . $this->h(__('Charged and paid by month')) . '">';
        $svg .= '<line x1="10" y1="' . $height . '" x2="' . ($width - 10) . '" y2="' . $height . '" stroke="#999999" stroke-width="1"/>';
        $i = 0;
        foreach ($months as $period => $each) {
            $x = 14 + $i * $step;
            $hc = (int) round(($height - 20) * max(0, $each['charged']) / $max);
            $hp = (int) round(($height - 20) * max(0, $each['paid']) / $max);
            $svg .= '<rect x="' . $x . '" y="' . ($height - $hc) . '" width="22" height="' . $hc . '" fill="#7a8ea8"><title>' . $this->h(__('Charged') . ' ' . $period . ': ' . self::centsToStr($each['charged'])) . '</title></rect>';
            $svg .= '<rect x="' . ($x + 24) . '" y="' . ($height - $hp) . '" width="22" height="' . $hp . '" fill="#3f9b5f"><title>' . $this->h(__('Paid') . ' ' . $period . ': ' . self::centsToStr($each['paid'])) . '</title></rect>';
            $svg .= '<text x="' . ($x + 23) . '" y="' . ($height + 16) . '" font-size="11" text-anchor="middle" fill="#444444">' . substr($period, 5, 2) . '.' . substr($period, 2, 2) . '</text>';
            $i++;
        }
        $svg .= '<rect x="14" y="' . ($height + 28) . '" width="12" height="12" fill="#7a8ea8"/><text x="30" y="' . ($height + 38) . '" font-size="12" fill="#444444">' . $this->h(__('Charged')) . '</text>';
        $svg .= '<rect x="150" y="' . ($height + 28) . '" width="12" height="12" fill="#3f9b5f"/><text x="166" y="' . ($height + 38) . '" font-size="12" fill="#444444">' . $this->h(__('Paid')) . '</text>';
        $svg .= '</svg>';
        return (wf_tag('div', false, '', 'style="overflow-x:auto;"') . $svg . wf_tag('div', true));
    }

    /**
     * Экран сводки для правления
     *
     * @param int $agentId
     *
     * @return string
     */
    public function renderDashboard($agentId) {
        $agentId = $this->pickAgent($agentId);
        $result = $this->renderAgentPicker('dashboard', $agentId);
        if (empty($agentId)) {
            return ($result);
        }
        $data = $this->buildDashboard($agentId);
        $result .= wf_tag('h3') . $this->h($this->agents[$agentId]['contrname']) . ', ' . date('d.m.Y') . wf_tag('h3', true);
        $cells = wf_TableCell(__('Premises')) . wf_TableCell(__('Total debt')) . wf_TableCell(__('Premises with debt')) . wf_TableCell(__('Total overpayment'));
        $rows = wf_TableRow($cells, 'row1');
        $cells = wf_TableCell($data['premises']) . wf_TableCell(wf_tag('b') . self::centsToStr($data['debt']) . wf_tag('b', true))
                . wf_TableCell(wf_Link(self::URL_ME . '&action=reports&report=debtors&agentid=' . $agentId . '&months=0', $data['debtors']))
                . wf_TableCell(self::centsToStr($data['overpay']));
        $rows .= wf_TableRow($cells, 'row3');
        $result .= wf_TableBody($rows, '100%', '0', '');
        if (empty($data['months'])) {
            $result .= $this->messages->getStyledMessage(__('No charges or payments yet'), 'info');
            return ($result);
        }
        $result .= wf_tag('h3') . __('Charged and paid by month') . wf_tag('h3', true);
        $result .= $this->renderDashboardChart($data['months']);
        $cells = wf_TableCell(__('Month')) . wf_TableCell(__('Charged')) . wf_TableCell(__('Paid')) . wf_TableCell(__('Collection rate, cumulative') . ', %')
                . wf_TableCell(__('Debt at month end'));
        $rows = wf_TableRow($cells, 'row1');
        foreach (array_reverse($data['months'], true) as $period => $each) {
            $cells = wf_TableCell(wf_Link(self::URL_ME . '&action=reports&report=turnover&agentid=' . $agentId . '&period=' . $period, $period));
            $cells .= wf_TableCell(self::centsToStr($each['charged'])) . wf_TableCell(self::centsToStr($each['paid']));
            $cells .= wf_TableCell(is_null($each['rate']) ? '—' : number_format($each['rate'], 1, '.', ''));
            $cells .= wf_TableCell(self::centsToStr($each['debtEnd']));
            $rows .= wf_TableRow($cells, 'row5');
        }
        $result .= wf_TableBody($rows, '100%', '0', '');
        $result .= wf_tag('p') . __('Debt at month end is charges minus payments of all premises, overpayments reduce it') . wf_tag('p', true);
        return ($result);
    }

    // ---------------------------------------------------------------
    // Рассылка по почте и в Telegram
    // ---------------------------------------------------------------

    /**
     * Рассылает сообщение жильцам ОСББ по почте и в Telegram с учётом их согласия на каналы.
     *
     * @param int $agentId
     * @param array $messages login => array('subject' => string, 'text' => string, 'amount' => int)
     * @param string $kind вид записи в журнале: remind или announce
     * @param string $day дата ГГГГ-ММ-ДД: не отправлять повторно за этот день; пусто — без проверки
     *
     * @return array array('email' => int, 'telegram' => int, 'nochannel' => int, 'already' => int)
     */
    protected function broadcast($agentId, $messages, $kind, $day = '') {
        $result = array('email' => 0, 'telegram' => 0, 'nochannel' => 0, 'already' => 0);
        if (empty($messages)) {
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
        if ($botToken !== '') {
            $chatsRaw = simple_queryall("SELECT `login`,`chatid` FROM `ct_auth` WHERE `active`=1");
            if (!empty($chatsRaw)) {
                foreach ($chatsRaw as $each) {
                    $chats[$each['login']][$each['chatid']] = $each['chatid'];
                }
            }
        }
        $mailer = null;
        $telegram = null;
        foreach ($messages as $login => $message) {
            if (!isset($premises[$login])) {
                continue;
            }
            $premise = $premises[$login];
            $amount = isset($message['amount']) ? $message['amount'] : 0;
            $reached = false;
            $skipped = false;
            if (!empty($premise['notify_email']) and ! empty($allEmails[$login]) and filter_var($allEmails[$login], FILTER_VALIDATE_EMAIL)) {
                if ($day !== '' and $this->isDelivered($kind, $login, 'email', '', $day)) {
                    $skipped = true;
                } else {
                    if (is_null($mailer)) {
                        $mailer = new UbillingMail();
                    }
                    $ok = $mailer->sendEmail($allEmails[$login], $message['subject'], $message['text'], 'OSBB');
                    $this->logDelivery($kind, '', $login, $amount, 'email', $ok);
                    if ($ok) {
                        $result['email'] ++;
                        $reached = true;
                    }
                }
            }
            if (!empty($premise['notify_telegram']) and ! empty($chats[$login])) {
                if ($day !== '' and $this->isDelivered($kind, $login, 'telegram', '', $day)) {
                    $skipped = true;
                } else {
                    if (is_null($telegram)) {
                        $telegram = new UbillingTelegram();
                    }
                    $text = str_replace('"', "'", $message['subject'] . "\n" . $message['text']);
                    $ok = false;
                    foreach ($chats[$login] as $chatId) {
                        if ($telegram->sendMessage($chatId, $text, false, 'OSBB', $botToken)) {
                            $ok = true;
                        }
                    }
                    $this->logDelivery($kind, '', $login, $amount, 'telegram', $ok);
                    if ($ok) {
                        $result['telegram'] ++;
                        $reached = true;
                    }
                }
            }
            if ($skipped) {
                $result['already'] ++;
            } elseif (!$reached) {
                $result['nochannel'] ++;
            }
        }
        return ($result);
    }

    /**
     * Напоминания об оплате всем помещениям ОСББ с долгом. Одному счёту — не чаще раза в день.
     *
     * @param int $agentId
     *
     * @return array array('debtors', 'email', 'telegram', 'nochannel', 'already')
     */
    public function sendPayReminders($agentId) {
        $agentId = intval($agentId);
        $debtors = $this->getDebtors($agentId, 0, 0);
        $messages = array();
        $agentName = isset($this->agents[$agentId]) ? $this->agents[$agentId]['contrname'] : '';
        $cabinet = $this->getCabinetUrl();
        foreach ($debtors as $login => $each) {
            $account = self::accountLabel($each['premise']);
            $text = __('Debt') . ': ' . self::centsToStr($each['debt']) . ' ' . __('UAH') . "\n" . __('Account') . ': ' . $account . "\n"
                    . __('To pay in Privat24 enter account number') . ' ' . $account . '.';
            $payUrl = $this->getPrivatPayUrl($agentId, $account, $each['debt']);
            if ($payUrl !== '') {
                // кавычки в адресе кодируются: в Telegram и в почте ссылка должна остаться цельной
                $payUrl = str_replace(array('"', ' '), array('%22', '%20'), $payUrl);
                $text .= "\n" . __('Pay') . ': ' . $payUrl;
            }
            if ($cabinet !== '') {
                $text .= "\n" . __('Cabinet') . ': ' . $cabinet;
            }
            $messages[$login] = array('subject' => $agentName . ': ' . __('payment reminder'), 'text' => $text, 'amount' => $each['debt']);
        }
        $result = $this->broadcast($agentId, $messages, 'remind', date('Y-m-d'));
        $result['debtors'] = sizeof($debtors);
        log_register('OSBB PAY REMINDERS AGENT [' . $agentId . '] DEBTORS `' . $result['debtors'] . '` EMAIL `' . $result['email'] . '` TELEGRAM `' . $result['telegram'] . '`');
        return ($result);
    }

    /**
     * Ежедневная задача: к рассылке квитанций и SMS добавляет напоминания об оплате в заданный день месяца
     *
     * @return string
     */
    public function runScheduled() {
        $summary = parent::runScheduled();
        $lines = array();
        $day = (int) date('j');
        foreach ($this->agents as $agentId => $agent) {
            $settings = $this->getCommunitySettings($agentId);
            if ($settings['remind_enabled'] and intval($settings['remind_day']) == $day) {
                $sent = $this->sendPayReminders($agentId);
                $lines[] = '[' . $agentId . '] reminders email ' . $sent['email'] . ' telegram ' . $sent['telegram'] . ' already ' . $sent['already'];
            }
        }
        if (empty($lines)) {
            return ($summary);
        }
        return ((($summary == 'nothing to send') ? '' : $summary . '; ') . implode('; ', $lines));
    }

    // ---------------------------------------------------------------
    // Объявления
    // ---------------------------------------------------------------

    /**
     * Объявления ОСББ, новые первыми
     *
     * @param int $agentId
     *
     * @return array
     */
    public function getAnnouncements($agentId) {
        $result = simple_queryall("SELECT * FROM `" . self::TABLE_ANNOUNCEMENTS . "` WHERE `agentid`=" . $this->q(intval($agentId)) . " ORDER BY `id` DESC LIMIT 200");
        return (empty($result) ? array() : $result);
    }

    /**
     * Публикует объявление и, если задано, рассылает его жильцам
     *
     * @param int $agentId
     * @param string $title
     * @param string $body
     * @param bool $send
     *
     * @return array array('error' => string, 'sent' => array|null)
     */
    public function addAnnouncement($agentId, $title, $body, $send) {
        $result = array('error' => '', 'sent' => null);
        $agentId = intval($agentId);
        if (!isset($this->agents[$agentId])) {
            $result['error'] = __('OSBB is not selected');
            return ($result);
        }
        $title = self::cleanText($title, 200);
        $body = self::cleanText($body, 8000);
        if ($title === '' or $body === '') {
            $result['error'] = __('Title and text are required');
            return ($result);
        }
        nr_query("INSERT INTO `" . self::TABLE_ANNOUNCEMENTS . "` (`agentid`,`title`,`body`,`created_at`,`admin`) VALUES ("
                . $this->q($agentId) . "," . $this->q($title) . "," . $this->q($body) . "," . $this->q(curdatetime()) . "," . $this->q(whoami()) . ")");
        log_register('OSBB ANNOUNCEMENT ADD AGENT [' . $agentId . ']');
        if ($send) {
            $messages = array();
            $subject = $this->agents[$agentId]['contrname'] . ': ' . $title;
            foreach ($this->getPremises($agentId) as $login => $each) {
                $messages[$login] = array('subject' => $subject, 'text' => $body);
            }
            $result['sent'] = $this->broadcast($agentId, $messages, 'announce');
        }
        return ($result);
    }

    /**
     * Удаляет объявление
     *
     * @param int $id
     *
     * @return void
     */
    public function deleteAnnouncement($id) {
        nr_query("DELETE FROM `" . self::TABLE_ANNOUNCEMENTS . "` WHERE `id`=" . $this->q(intval($id)));
        log_register('OSBB ANNOUNCEMENT DELETE [' . intval($id) . ']');
    }

    // ---------------------------------------------------------------
    // Заявки жильцов
    // ---------------------------------------------------------------

    /**
     * Названия состояний заявки
     *
     * @return array
     */
    public function requestStatuses() {
        return (array('new' => __('New request'), 'work' => __('In progress'), 'done' => __('Done')));
    }

    /**
     * Заявки ОСББ, новые первыми
     *
     * @param int $agentId
     *
     * @return array
     */
    public function getRequests($agentId) {
        $result = simple_queryall("SELECT * FROM `" . self::TABLE_REQUESTS . "` WHERE `agentid`=" . $this->q(intval($agentId))
                . " ORDER BY FIELD(`status`,'new','work','done'), `id` DESC LIMIT 300");
        return (empty($result) ? array() : $result);
    }

    /**
     * Число заявок, ждущих ответа, по всем ОСББ
     *
     * @return int
     */
    public function countNewRequests() {
        $row = simple_query("SELECT COUNT(*) AS `cnt` FROM `" . self::TABLE_REQUESTS . "` WHERE `status`='new'");
        return (empty($row) ? 0 : intval($row['cnt']));
    }

    /**
     * Меняет состояние заявки и ответ правления
     *
     * @param int $id
     * @param string $status
     * @param string $reply
     *
     * @return string текст ошибки или пустая строка
     */
    public function updateRequest($id, $status, $reply) {
        $statuses = $this->requestStatuses();
        if (!isset($statuses[$status])) {
            return (__('Unknown request status'));
        }
        $row = simple_query("SELECT `id` FROM `" . self::TABLE_REQUESTS . "` WHERE `id`=" . $this->q(intval($id)));
        if (empty($row)) {
            return (__('Request not found'));
        }
        nr_query("UPDATE `" . self::TABLE_REQUESTS . "` SET `status`=" . $this->q($status) . ", `reply`=" . $this->q(self::cleanText($reply, 4000))
                . ", `updated_at`=" . $this->q(curdatetime()) . ", `admin`=" . $this->q(whoami()) . " WHERE `id`=" . $this->q(intval($id)));
        log_register('OSBB REQUEST UPDATE [' . intval($id) . '] STATUS `' . $status . '`');
        return ('');
    }

    // ---------------------------------------------------------------
    // Документы
    // ---------------------------------------------------------------

    /**
     * Документы ОСББ, новые первыми
     *
     * @param int $agentId
     *
     * @return array
     */
    public function getDocuments($agentId) {
        $result = simple_queryall("SELECT * FROM `" . self::TABLE_DOCUMENTS . "` WHERE `agentid`=" . $this->q(intval($agentId)) . " ORDER BY `id` DESC");
        return (empty($result) ? array() : $result);
    }

    /**
     * Сохраняет загруженный документ
     *
     * @param int $agentId
     * @param string $title
     * @param array $file элемент $_FILES
     *
     * @return string текст ошибки или пустая строка
     */
    public function addDocument($agentId, $title, $file) {
        $agentId = intval($agentId);
        if (!isset($this->agents[$agentId])) {
            return (__('OSBB is not selected'));
        }
        if (empty($file) or ! isset($file['tmp_name']) or ! isset($file['error']) or $file['error'] != UPLOAD_ERR_OK or ! is_uploaded_file($file['tmp_name'])) {
            return (__('File is not uploaded'));
        }
        $size = filesize($file['tmp_name']);
        if ($size <= 0 or $size > self::DOC_MAX_SIZE) {
            return (__('File size must not exceed') . ' ' . round(self::DOC_MAX_SIZE / 1048576) . ' MB');
        }
        $origName = self::cleanText(basename((string) $file['name']), 200);
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        $types = self::docTypes();
        if (!isset($types[$ext])) {
            return (__('Allowed file types') . ': ' . implode(', ', array_keys($types)));
        }
        $title = self::cleanText($title, 200);
        if ($title === '') {
            $title = $origName;
        }
        if (!is_dir(self::DOCS_PATH) and ! @mkdir(self::DOCS_PATH, 0777, true)) {
            return (__('Cannot create directory') . ' ' . self::DOCS_PATH);
        }
        // на диске файл хранится под случайным именем без расширения: по прямой ссылке его не открыть и не выполнить
        $fileName = zb_rand_string(32);
        if (!move_uploaded_file($file['tmp_name'], self::DOCS_PATH . $fileName)) {
            return (__('Cannot save file to') . ' ' . self::DOCS_PATH);
        }
        nr_query("INSERT INTO `" . self::TABLE_DOCUMENTS . "` (`agentid`,`title`,`filename`,`origname`,`size`,`created_at`,`admin`) VALUES ("
                . $this->q($agentId) . "," . $this->q($title) . "," . $this->q($fileName) . "," . $this->q($origName) . "," . $this->q($size) . ","
                . $this->q(curdatetime()) . "," . $this->q(whoami()) . ")");
        log_register('OSBB DOCUMENT ADD AGENT [' . $agentId . '] SIZE `' . $size . '`');
        return ('');
    }

    /**
     * Возвращает документ с содержимым файла
     *
     * @param int $id
     *
     * @return array пустой массив, если документа или файла нет
     */
    public function getDocumentFile($id) {
        $row = simple_query("SELECT * FROM `" . self::TABLE_DOCUMENTS . "` WHERE `id`=" . $this->q(intval($id)));
        if (empty($row) or ! preg_match('/^[A-Za-z0-9]{8,100}$/', $row['filename']) or ! is_file(self::DOCS_PATH . $row['filename'])) {
            return (array());
        }
        $ext = strtolower(pathinfo($row['origname'], PATHINFO_EXTENSION));
        $types = self::docTypes();
        $row['mime'] = isset($types[$ext]) ? $types[$ext] : 'application/octet-stream';
        $row['content'] = file_get_contents(self::DOCS_PATH . $row['filename']);
        return ($row);
    }

    /**
     * Отдаёт документ на скачивание и завершает работу
     *
     * @param int $id
     *
     * @return string текст ошибки, если документа нет
     */
    public function sendDocument($id) {
        $doc = $this->getDocumentFile($id);
        if (empty($doc)) {
            return (__('Document not found'));
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: ' . $doc['mime']);
        header('Content-Disposition: attachment; filename="document_' . intval($doc['id']) . '.' . strtolower(pathinfo($doc['origname'], PATHINFO_EXTENSION)) . '"');
        header('Content-Length: ' . strlen($doc['content']));
        die($doc['content']);
    }

    /**
     * Удаляет документ вместе с файлом
     *
     * @param int $id
     *
     * @return void
     */
    public function deleteDocument($id) {
        $row = simple_query("SELECT * FROM `" . self::TABLE_DOCUMENTS . "` WHERE `id`=" . $this->q(intval($id)));
        if (!empty($row)) {
            if (preg_match('/^[A-Za-z0-9]{8,100}$/', $row['filename']) and is_file(self::DOCS_PATH . $row['filename'])) {
                @unlink(self::DOCS_PATH . $row['filename']);
            }
            nr_query("DELETE FROM `" . self::TABLE_DOCUMENTS . "` WHERE `id`=" . $this->q(intval($id)));
            log_register('OSBB DOCUMENT DELETE [' . intval($id) . ']');
        }
    }

    // ---------------------------------------------------------------
    // Опросы
    // ---------------------------------------------------------------

    /**
     * Опросы ОСББ, новые первыми
     *
     * @param int $agentId
     *
     * @return array
     */
    public function getPolls($agentId) {
        $result = simple_queryall("SELECT * FROM `" . self::TABLE_POLLS . "` WHERE `agentid`=" . $this->q(intval($agentId)) . " ORDER BY `id` DESC LIMIT 100");
        return (empty($result) ? array() : $result);
    }

    /**
     * Создаёт опрос
     *
     * @param int $agentId
     * @param string $title
     * @param string $body
     * @param string $optionsRaw варианты ответа, по одному в строке
     *
     * @return string текст ошибки или пустая строка
     */
    public function addPoll($agentId, $title, $body, $optionsRaw) {
        $agentId = intval($agentId);
        if (!isset($this->agents[$agentId])) {
            return (__('OSBB is not selected'));
        }
        $title = self::cleanText($title, 200);
        if ($title === '') {
            return (__('Poll question is required'));
        }
        $options = array();
        foreach (explode("\n", str_replace("\r", '', (string) $optionsRaw)) as $line) {
            $line = self::cleanText($line, 200);
            if ($line !== '') {
                $options[] = $line;
            }
        }
        if (sizeof($options) < 2 or sizeof($options) > 10) {
            return (__('Poll must have from 2 to 10 answer options, one per line'));
        }
        nr_query("INSERT INTO `" . self::TABLE_POLLS . "` (`agentid`,`title`,`body`,`options`,`status`,`created_at`,`admin`) VALUES ("
                . $this->q($agentId) . "," . $this->q($title) . "," . $this->q(self::cleanText($body, 4000)) . "," . $this->q(implode("\n", $options)) . ",'open',"
                . $this->q(curdatetime()) . "," . $this->q(whoami()) . ")");
        log_register('OSBB POLL ADD AGENT [' . $agentId . ']');
        return ('');
    }

    /**
     * Закрывает опрос: голосовать больше нельзя, итоги остаются
     *
     * @param int $id
     *
     * @return void
     */
    public function closePoll($id) {
        nr_query("UPDATE `" . self::TABLE_POLLS . "` SET `status`='closed', `closed_at`=" . $this->q(curdatetime()) . " WHERE `id`=" . $this->q(intval($id)) . " AND `status`='open'");
        log_register('OSBB POLL CLOSE [' . intval($id) . ']');
    }

    /**
     * Удаляет опрос вместе с голосами
     *
     * @param int $id
     *
     * @return void
     */
    public function deletePoll($id) {
        nr_query("DELETE FROM `" . self::TABLE_VOTES . "` WHERE `poll_id`=" . $this->q(intval($id)));
        nr_query("DELETE FROM `" . self::TABLE_POLLS . "` WHERE `id`=" . $this->q(intval($id)));
        log_register('OSBB POLL DELETE [' . intval($id) . ']');
    }

    /**
     * Итоги опроса: по каждому варианту число голосов и площадь проголосовавших помещений
     *
     * @param array $poll строка опроса
     *
     * @return array array('options' => array(idx => array(text, votes, area)), 'votes' => int, 'area' => float)
     */
    public function getPollResults($poll) {
        $result = array('options' => array(), 'votes' => 0, 'area' => 0.0);
        foreach (explode("\n", $poll['options']) as $idx => $text) {
            $result['options'][$idx] = array('text' => $text, 'votes' => 0, 'area' => 0.0);
        }
        $rows = simple_queryall("SELECT `v`.`option_idx`, COUNT(*) AS `votes`, SUM(`p`.`area`) AS `area` FROM `" . self::TABLE_VOTES . "` `v` "
                . "INNER JOIN `" . self::TABLE_PREMISES . "` `p` ON `p`.`login`=`v`.`login` WHERE `v`.`poll_id`=" . $this->q(intval($poll['id'])) . " GROUP BY `v`.`option_idx`");
        if (!empty($rows)) {
            foreach ($rows as $each) {
                $idx = intval($each['option_idx']);
                if (isset($result['options'][$idx])) {
                    $result['options'][$idx]['votes'] = intval($each['votes']);
                    $result['options'][$idx]['area'] = (float) $each['area'];
                    $result['votes'] += intval($each['votes']);
                    $result['area'] += (float) $each['area'];
                }
            }
        }
        return ($result);
    }

    // ---------------------------------------------------------------
    // Экраны
    // ---------------------------------------------------------------

    /**
     * Кнопки разделов модуля, со сводкой и общением с жильцами
     *
     * @return string
     */
    public function renderControls() {
        $result = parent::renderControls();
        $delimiter = wf_delimiter();
        if (substr($result, -strlen($delimiter)) == $delimiter) {
            $result = substr($result, 0, -strlen($delimiter));
        }
        $result .= wf_Link(self::URL_ME . '&action=dashboard', wf_img('skins/icon_stats.gif') . ' ' . __('OSBB dashboard'), false, 'ubButton');
        $newRequests = $this->countNewRequests();
        $result .= wf_Link(self::URL_ME . '&action=community', wf_img('skins/icon_mail.gif') . ' ' . __('Residents'), false, 'ubButton');
        // обращения жильцов — отдельной кнопкой; число новых выделено
        $requestsLabel = __('Residents requests') . (($newRequests > 0) ? ' ' . wf_tag('b') . '(' . $newRequests . ' ' . __('new') . ')' . wf_tag('b', true) : '');
        $result .= wf_Link(self::URL_ME . '&action=community&tab=requests', wf_img('skins/icon_mail.gif') . ' ' . $requestsLabel, false, 'ubButton');
        return ($result . $delimiter);
    }

    /**
     * Вкладки раздела общения с жильцами
     *
     * @return array
     */
    public function communityTabs() {
        return (array(
            'announcements' => __('Announcements'),
            'requests' => __('Requests'),
            'polls' => __('Polls'),
            'documents' => __('Documents'),
            'vehicles' => __('Vehicles'),
            'contacts' => __('Contacts directory'),
            'settings' => __('Residents settings'),
        ));
    }

    /**
     * Экран общения с жильцами
     *
     * @param int $agentId
     * @param string $tab
     * @param bool $canManage есть ли право изменять
     *
     * @return string
     */
    public function renderCommunity($agentId, $tab, $canManage) {
        $agentId = $this->pickAgent($agentId);
        $tabs = $this->communityTabs();
        if (!isset($tabs[$tab])) {
            $tab = 'announcements';
        }
        $result = $this->renderAgentPicker('community', $agentId, wf_HiddenInput('tab', $tab));
        if (empty($agentId)) {
            return ($result);
        }
        $base = self::URL_ME . '&action=community&agentid=' . $agentId;
        foreach ($tabs as $tabId => $tabName) {
            $result .= ($tabId == $tab) ? wf_tag('b') . $tabName . wf_tag('b', true) . ' ' : wf_Link($base . '&tab=' . $tabId, $tabName) . ' ';
        }
        $result .= wf_delimiter();
        $base .= '&tab=' . $tab;
        if ($tab == 'requests') {
            $result .= $this->renderRequestsTab($agentId, $base, $canManage);
        } elseif ($tab == 'polls') {
            $result .= $this->renderPollsTab($agentId, $base, $canManage);
        } elseif ($tab == 'documents') {
            $result .= $this->renderDocumentsTab($agentId, $base, $canManage);
        } elseif ($tab == 'contacts') {
            $result .= $this->renderContactsTab($agentId, $base, $canManage);
        } elseif ($tab == 'vehicles') {
            $result .= $this->renderVehiclesTab($agentId, $base, $canManage);
        } elseif ($tab == 'settings') {
            $result .= $this->renderSettingsTab($agentId, $base, $canManage);
        } else {
            $result .= $this->renderAnnouncementsTab($agentId, $base, $canManage);
        }
        return ($result);
    }

    /**
     * Ссылка на удаление с подтверждением
     */
    protected function deleteLink($url) {
        return (wf_JSAlert($url, web_delete_icon(), __('Removing this may lead to irreparable results')));
    }

    protected function renderAnnouncementsTab($agentId, $base, $canManage) {
        $result = '';
        if ($canManage) {
            $inputs = wf_HiddenInput('osbbaddannouncement', 'true');
            $inputs .= wf_TextInput('title', __('Title'), '', true, 60);
            $inputs .= wf_TextArea('body', '', '', true, '70x6');
            $inputs .= wf_CheckInput('send', __('Send to residents by email and Telegram'), true, false);
            $inputs .= wf_Submit(__('Publish'));
            $result .= wf_tag('h3') . __('New announcement') . wf_tag('h3', true) . wf_Form($base, 'POST', $inputs, 'glamour') . wf_CleanDiv();
        }
        $all = $this->getAnnouncements($agentId);
        if (empty($all)) {
            return ($result . $this->messages->getStyledMessage(__('No announcements yet'), 'info'));
        }
        $cells = wf_TableCell(__('Date')) . wf_TableCell(__('Title')) . wf_TableCell(__('Text')) . wf_TableCell(__('Admin'));
        if ($canManage) {
            $cells .= wf_TableCell(__('Actions'));
        }
        $rows = wf_TableRow($cells, 'row1');
        foreach ($all as $each) {
            $cells = wf_TableCell($this->h($each['created_at'])) . wf_TableCell($this->h($each['title'])) . wf_TableCell(nl2br($this->h($each['body'])))
                    . wf_TableCell($this->h($each['admin']));
            if ($canManage) {
                $cells .= wf_TableCell($this->deleteLink($base . '&deleteannouncement=' . $each['id']));
            }
            $rows .= wf_TableRow($cells, 'row5');
        }
        return ($result . wf_TableBody($rows, '100%', '0', ''));
    }

    protected function renderRequestsTab($agentId, $base, $canManage) {
        $all = $this->getRequests($agentId);
        if (empty($all)) {
            return ($this->messages->getStyledMessage(__('No requests yet'), 'info'));
        }
        $statuses = $this->requestStatuses();
        $premises = $this->getPremises($agentId);
        $allAddress = zb_AddressGetFulladdresslist();
        $cells = wf_TableCell(__('Date')) . wf_TableCell(__('Account')) . wf_TableCell(__('Address')) . wf_TableCell(__('Requests'))
                . wf_TableCell(__('Status')) . wf_TableCell(__('Reply'));
        $rows = wf_TableRow($cells, 'row1');
        foreach ($all as $each) {
            $account = isset($premises[$each['login']]) ? self::accountLabel($premises[$each['login']]) : $each['login'];
            $cells = wf_TableCell($this->h($each['created_at']));
            $cells .= wf_TableCell(wf_Link(self::URL_ME . '&username=' . $each['login'], $this->h($account)));
            $cells .= wf_TableCell($this->h(isset($allAddress[$each['login']]) ? $allAddress[$each['login']] : ''));
            $cells .= wf_TableCell(nl2br($this->h($each['body'])));
            if ($canManage) {
                $inputs = wf_HiddenInput('osbbupdaterequest', $each['id']);
                $inputs .= wf_Selector('status', $statuses, '', $each['status'], true);
                $inputs .= wf_TextArea('reply', '', (string) $each['reply'], true, '40x3');
                $inputs .= wf_Submit(__('Save'));
                $cells .= wf_TableCell(($each['status'] == 'new') ? wf_tag('b') . $statuses[$each['status']] . wf_tag('b', true) : $statuses[$each['status']]);
                $cells .= wf_TableCell(wf_Form($base, 'POST', $inputs, ''));
            } else {
                $cells .= wf_TableCell($statuses[$each['status']]) . wf_TableCell(nl2br($this->h((string) $each['reply'])));
            }
            $rows .= wf_TableRow($cells, 'row5');
        }
        return (wf_TableBody($rows, '100%', '0', ''));
    }

    protected function renderPollsTab($agentId, $base, $canManage) {
        $result = '';
        if ($canManage) {
            $inputs = wf_HiddenInput('osbbaddpoll', 'true');
            $inputs .= wf_TextInput('title', __('Poll question'), '', true, 60);
            $inputs .= wf_TextArea('body', __('Explanation, optional'), '', true, '70x3');
            $inputs .= wf_TextArea('options', __('Answer options, one per line'), '', true, '70x5');
            $inputs .= wf_Submit(__('Start poll'));
            $result .= wf_tag('h3') . __('New poll') . wf_tag('h3', true) . wf_Form($base, 'POST', $inputs, 'glamour') . wf_CleanDiv();
        }
        $all = $this->getPolls($agentId);
        if (empty($all)) {
            return ($result . $this->messages->getStyledMessage(__('No polls yet'), 'info'));
        }
        $totalArea = 0.0;
        $premises = $this->getPremises($agentId);
        foreach ($premises as $each) {
            $totalArea += (float) $each['area'];
        }
        foreach ($all as $poll) {
            $data = $this->getPollResults($poll);
            $state = ($poll['status'] == 'open') ? __('Poll is open') : __('Poll is closed') . ' ' . $this->h($poll['closed_at']);
            $result .= wf_tag('h3') . $this->h($poll['title']) . wf_tag('h3', true);
            if (trim((string) $poll['body']) !== '') {
                $result .= wf_tag('p') . nl2br($this->h($poll['body'])) . wf_tag('p', true);
            }
            $result .= $this->h($poll['created_at']) . ', ' . $state . '. ' . __('Voted premises') . ': ' . $data['votes'] . ' ' . __('of') . ' ' . sizeof($premises)
                    . ', ' . __('by area') . ': ' . number_format($data['area'], 2, '.', '') . ' ' . __('of') . ' ' . number_format($totalArea, 2, '.', '') . ' ' . __('sq. m') . ' ';
            if ($canManage) {
                if ($poll['status'] == 'open') {
                    $result .= wf_Link($base . '&closepoll=' . $poll['id'], __('Close poll'), false, 'ubButton') . ' ';
                }
                $result .= $this->deleteLink($base . '&deletepoll=' . $poll['id']);
            }
            $cells = wf_TableCell(__('Answer')) . wf_TableCell(__('Votes')) . wf_TableCell('% ' . __('of votes')) . wf_TableCell(__('Area') . ', ' . __('sq. m'))
                    . wf_TableCell('% ' . __('of voted area'));
            $rows = wf_TableRow($cells, 'row1');
            foreach ($data['options'] as $option) {
                $cells = wf_TableCell($this->h($option['text'])) . wf_TableCell($option['votes']);
                $cells .= wf_TableCell(($data['votes'] > 0) ? number_format($option['votes'] * 100 / $data['votes'], 1, '.', '') : '—');
                $cells .= wf_TableCell(number_format($option['area'], 2, '.', ''));
                $cells .= wf_TableCell(($data['area'] > 0) ? number_format($option['area'] * 100 / $data['area'], 1, '.', '') : '—');
                $rows .= wf_TableRow($cells, 'row5');
            }
            $result .= wf_TableBody($rows, '100%', '0', '');
        }
        $result .= wf_tag('p') . __('Polls collect opinions and are not decisions of the general meeting') . wf_tag('p', true);
        return ($result);
    }

    protected function renderDocumentsTab($agentId, $base, $canManage) {
        $result = '';
        if ($canManage) {
            $inputs = wf_HiddenInput('osbbadddocument', 'true');
            $inputs .= wf_TextInput('title', __('Document title'), '', true, 60);
            $inputs .= wf_tag('input', false, '', 'type="file" name="osbbdocfile"') . wf_tag('br');
            $inputs .= wf_Submit(__('Upload'));
            $result .= wf_tag('h3') . __('New document') . wf_tag('h3', true);
            $result .= wf_tag('form', false, 'glamour', 'action="' . $base . '" method="POST" enctype="multipart/form-data"') . $inputs . wf_tag('form', true) . wf_CleanDiv();
            $result .= wf_tag('p') . __('Allowed file types') . ': ' . implode(', ', array_keys(self::docTypes())) . '. '
                    . __('File size must not exceed') . ' ' . round(self::DOC_MAX_SIZE / 1048576) . ' MB' . wf_tag('p', true);
        }
        $all = $this->getDocuments($agentId);
        if (empty($all)) {
            return ($result . $this->messages->getStyledMessage(__('No documents yet'), 'info'));
        }
        $cells = wf_TableCell(__('Date')) . wf_TableCell(__('Document title')) . wf_TableCell(__('File')) . wf_TableCell(__('Size') . ', KB') . wf_TableCell(__('Admin'));
        if ($canManage) {
            $cells .= wf_TableCell(__('Actions'));
        }
        $rows = wf_TableRow($cells, 'row1');
        foreach ($all as $each) {
            $cells = wf_TableCell($this->h($each['created_at'])) . wf_TableCell(wf_Link($base . '&getdocument=' . $each['id'], $this->h($each['title'])))
                    . wf_TableCell($this->h($each['origname'])) . wf_TableCell(ceil($each['size'] / 1024)) . wf_TableCell($this->h($each['admin']));
            if ($canManage) {
                $cells .= wf_TableCell($this->deleteLink($base . '&deletedocument=' . $each['id']));
            }
            $rows .= wf_TableRow($cells, 'row5');
        }
        return ($result . wf_TableBody($rows, '100%', '0', ''));
    }

    // ---------------------------------------------------------------
    // Автомобили жильцов
    // ---------------------------------------------------------------

    /**
     * Приводит номер автомобиля к виду для поиска: заглавные буквы, без пробелов и дефисов,
     * похожие кириллические буквы заменены латинскими (АВЕІКМНОРСТХУ).
     *
     * @param string $raw
     *
     * @return string
     */
    public static function normalizePlate($raw) {
        $plate = mb_strtoupper(trim((string) $raw), 'UTF-8');
        $plate = strtr($plate, array('А' => 'A', 'В' => 'B', 'Е' => 'E', 'І' => 'I', 'К' => 'K', 'М' => 'M', 'Н' => 'H', 'О' => 'O', 'Р' => 'P', 'С' => 'C', 'Т' => 'T', 'Х' => 'X', 'У' => 'Y'));
        $plate = preg_replace('/[^\p{L}\p{N}]/u', '', $plate);
        return (mb_substr($plate, 0, 20, 'UTF-8'));
    }

    /**
     * Проверяет и чистит телефон для связи с владельцем автомобиля
     *
     * @param string $raw
     *
     * @return string|false пустая строка — телефон не задан; false — телефон записан неверно
     */
    public static function cleanVehiclePhone($raw) {
        $phone = trim((string) $raw);
        if ($phone === '') {
            return ('');
        }
        if (!preg_match('/^\+?[0-9 ()\-]{7,20}$/', $phone) or strlen(preg_replace('/\D/', '', $phone)) < 7) {
            return (false);
        }
        return ($phone);
    }

    /**
     * Автомобили помещений ОСББ; с непустой строкой поиска — только подходящие по номеру или марке
     *
     * @param int $agentId
     * @param string $search
     *
     * @return array
     */
    public function getVehicles($agentId, $search = '') {
        $where = "`p`.`agentid`=" . $this->q(intval($agentId));
        $search = self::cleanText($search, 60);
        if ($search !== '') {
            $norm = self::normalizePlate($search);
            $like = "`v`.`make` LIKE " . $this->q('%' . addcslashes($search, '%_\\') . '%');
            if ($norm !== '') {
                $like .= " OR `v`.`plate_norm` LIKE " . $this->q('%' . $norm . '%');
            }
            $where .= " AND (" . $like . ")";
        }
        $result = simple_queryall("SELECT `v`.* FROM `" . self::TABLE_VEHICLES . "` `v` INNER JOIN `" . self::TABLE_PREMISES . "` `p` ON `p`.`login`=`v`.`login` "
                . "WHERE " . $where . " ORDER BY `v`.`plate_norm` LIMIT 1000");
        return (empty($result) ? array() : $result);
    }

    /**
     * Записывает автомобиль на помещение
     *
     * @param string $login
     * @param string $make марка и модель
     * @param string $plate номер
     * @param string $phone телефон, который увидят соседи в поиске; пусто — не показывать
     *
     * @return string текст ошибки или пустая строка
     */
    public function addVehicle($login, $make, $plate, $phone = '') {
        $premise = $this->getPremise($login);
        if (empty($premise)) {
            return (__('Premise not found'));
        }
        $make = self::cleanText($make, 60);
        $plate = self::cleanText($plate, 20);
        $norm = self::normalizePlate($plate);
        if (mb_strlen($norm, 'UTF-8') < 3) {
            return (__('Vehicle plate must have at least 3 letters or digits'));
        }
        $phone = self::cleanVehiclePhone($phone);
        if ($phone === false) {
            return (__('Vehicle contact phone may contain digits, spaces, brackets, hyphens and a leading plus, at least 7 digits'));
        }
        $count = simple_query("SELECT COUNT(*) AS `cnt` FROM `" . self::TABLE_VEHICLES . "` WHERE `login`=" . $this->q($login));
        if (!empty($count) and intval($count['cnt']) >= self::VEHICLES_PER_PREMISE) {
            return (__('Too many vehicles for one premise, maximum') . ' ' . self::VEHICLES_PER_PREMISE);
        }
        $exists = simple_query("SELECT `id` FROM `" . self::TABLE_VEHICLES . "` WHERE `login`=" . $this->q($login) . " AND `plate_norm`=" . $this->q($norm));
        if (!empty($exists)) {
            return (__('This vehicle is already recorded for the premise'));
        }
        nr_query("INSERT INTO `" . self::TABLE_VEHICLES . "` (`login`,`make`,`plate`,`plate_norm`,`phone`,`created_at`) VALUES ("
                . $this->q($login) . "," . $this->q($make) . "," . $this->q(mb_strtoupper($plate, 'UTF-8')) . "," . $this->q($norm) . "," . $this->q($phone) . ","
                . $this->q(curdatetime()) . ")");
        log_register('OSBB VEHICLE ADD (' . $login . ')');
        return ('');
    }

    /**
     * Удаляет автомобиль
     *
     * @param int $id
     *
     * @return void
     */
    public function deleteVehicle($id) {
        nr_query("DELETE FROM `" . self::TABLE_VEHICLES . "` WHERE `id`=" . $this->q(intval($id)));
        log_register('OSBB VEHICLE DELETE [' . intval($id) . ']');
    }

    // ---------------------------------------------------------------
    // Справочник нужных контактов
    // ---------------------------------------------------------------

    /**
     * Контакты справочника ОСББ по порядку: раздел, порядок, название
     *
     * @param int $agentId
     *
     * @return array
     */
    public function getContacts($agentId) {
        $result = simple_queryall("SELECT * FROM `" . self::TABLE_CONTACTS . "` WHERE `agentid`=" . $this->q(intval($agentId))
                . " ORDER BY `sort`, `category`, `name`, `id`");
        return (empty($result) ? array() : $result);
    }

    /**
     * Добавляет контакт в справочник или изменяет существующий
     *
     * @param int $agentId
     * @param int $id 0 — новый контакт
     * @param array $input category, name, phone, note, sort
     *
     * @return string текст ошибки или пустая строка
     */
    public function saveContact($agentId, $id, $input) {
        $agentId = intval($agentId);
        $id = intval($id);
        if (!isset($this->agents[$agentId])) {
            return (__('OSBB is not selected'));
        }
        $name = self::cleanText(isset($input['name']) ? $input['name'] : '', 150);
        $phone = self::cleanText(isset($input['phone']) ? $input['phone'] : '', 100);
        if ($name === '') {
            return (__('Contact name is required'));
        }
        if ($phone !== '' and ! preg_match('/^[0-9+() ,;\-]+$/', $phone)) {
            return (__('Contact phone may contain digits, spaces, brackets, hyphens and plus; several numbers are separated by commas'));
        }
        $sort = isset($input['sort']) ? trim((string) $input['sort']) : '';
        $sort = preg_match('/^\d{1,4}$/', $sort) ? intval($sort) : 100;
        $set = "`category`=" . $this->q(self::cleanText(isset($input['category']) ? $input['category'] : '', 80)) . ", `name`=" . $this->q($name)
                . ", `phone`=" . $this->q($phone) . ", `note`=" . $this->q(self::cleanText(isset($input['note']) ? $input['note'] : '', 250)) . ", `sort`=" . $this->q($sort);
        if ($id > 0) {
            $row = simple_query("SELECT `id` FROM `" . self::TABLE_CONTACTS . "` WHERE `id`=" . $this->q($id) . " AND `agentid`=" . $this->q($agentId));
            if (empty($row)) {
                return (__('Contact not found'));
            }
            nr_query("UPDATE `" . self::TABLE_CONTACTS . "` SET " . $set . " WHERE `id`=" . $this->q($id));
            log_register('OSBB CONTACT CHANGE [' . $id . ']');
        } else {
            nr_query("INSERT INTO `" . self::TABLE_CONTACTS . "` SET `agentid`=" . $this->q($agentId) . ", " . $set);
            log_register('OSBB CONTACT ADD AGENT [' . $agentId . ']');
        }
        return ('');
    }

    /**
     * Удаляет контакт из справочника
     *
     * @param int $id
     *
     * @return void
     */
    public function deleteContact($id) {
        nr_query("DELETE FROM `" . self::TABLE_CONTACTS . "` WHERE `id`=" . $this->q(intval($id)));
        log_register('OSBB CONTACT DELETE [' . intval($id) . ']');
    }

    protected function renderContactsTab($agentId, $base, $canManage) {
        $result = '';
        if ($canManage) {
            $inputs = wf_HiddenInput('osbbsavecontact', '0');
            $inputs .= wf_TextInput('category', __('Contact section, for example: Emergency services'), '', true, 40);
            $inputs .= wf_TextInput('name', __('Contact name'), '', true, 40);
            $inputs .= wf_TextInput('phone', __('Phone, several numbers separated by commas'), '', true, 40);
            $inputs .= wf_TextInput('note', __('Contact note: working hours, address'), '', true, 60);
            $inputs .= wf_TextInput('sort', __('Order in the list, smaller is higher'), '100', true, 4);
            $inputs .= wf_Submit(__('Save'));
            $result .= wf_tag('h3') . __('New contact') . wf_tag('h3', true) . wf_Form($base, 'POST', $inputs, 'glamour') . wf_CleanDiv();
        }
        $all = $this->getContacts($agentId);
        if (empty($all)) {
            return ($result . $this->messages->getStyledMessage(__('No contacts yet'), 'info'));
        }
        $cells = wf_TableCell(__('Contact section')) . wf_TableCell(__('Contact name')) . wf_TableCell(__('Phone')) . wf_TableCell(__('Contact note')) . wf_TableCell(__('Order'));
        if ($canManage) {
            $cells .= wf_TableCell(__('Actions'));
        }
        $rows = wf_TableRow($cells, 'row1');
        foreach ($all as $each) {
            if ($canManage) {
                // строка — форма: поля привязаны к ней атрибутом form
                $formId = 'osbbcontact' . intval($each['id']);
                $field = function ($name, $value, $size) use ($formId) {
                    return (wf_tag('input', false, '', 'type="text" name="' . $name . '" value="' . htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8') . '" size="' . $size . '" form="' . $formId . '"'));
                };
                $cells = wf_TableCell($field('category', $each['category'], 22)) . wf_TableCell($field('name', $each['name'], 28)) . wf_TableCell($field('phone', $each['phone'], 22))
                        . wf_TableCell($field('note', $each['note'], 30)) . wf_TableCell($field('sort', $each['sort'], 3));
                $form = wf_tag('form', false, '', 'id="' . $formId . '" action="' . $base . '" method="POST" style="display:inline;"')
                        . wf_HiddenInput('osbbsavecontact', $each['id']) . wf_Submit(__('Save')) . wf_tag('form', true);
                $cells .= wf_TableCell($form . ' ' . $this->deleteLink($base . '&deletecontact=' . $each['id']));
            } else {
                $cells = wf_TableCell($this->h($each['category'])) . wf_TableCell($this->h($each['name'])) . wf_TableCell($this->h($each['phone']))
                        . wf_TableCell($this->h($each['note'])) . wf_TableCell(intval($each['sort']));
            }
            $rows .= wf_TableRow($cells, 'row5');
        }
        $result .= wf_TableBody($rows, '100%', '0', '');
        $result .= wf_tag('p') . __('Residents see the directory in the cabinet, grouped by section; phones are shown as call links') . wf_tag('p', true);
        return ($result);
    }

    protected function renderVehiclesTab($agentId, $base, $canManage) {
        $search = self::cleanText(ubRouting::checkPost('vehiclesearch') ? ubRouting::post('vehiclesearch') : '', 60);
        $inputs = wf_TextInput('vehiclesearch', __('Vehicle plate or make'), $search, false, 25);
        $inputs .= wf_Submit(__('Search'));
        $result = wf_Form($base, 'POST', $inputs, 'glamour') . wf_CleanDiv();
        $premises = $this->getPremises($agentId);
        if ($canManage) {
            $inputs = wf_HiddenInput('osbbaddvehicle', 'true');
            $inputs .= wf_TextInput('account', __('Account'), '', true, 14);
            $inputs .= wf_TextInput('make', __('Vehicle make and model'), '', true, 30);
            $inputs .= wf_TextInput('plate', __('Vehicle plate'), '', true, 14);
            $inputs .= wf_TextInput('phone', __('Phone shown to neighbours, only with owner consent'), '', true, 16);
            $inputs .= wf_Submit(__('Save'));
            $result .= wf_tag('h3') . __('New vehicle') . wf_tag('h3', true) . wf_Form($base, 'POST', $inputs, 'glamour') . wf_CleanDiv();
        }
        $all = $this->getVehicles($agentId, $search);
        if (empty($all)) {
            return ($result . $this->messages->getStyledMessage(($search !== '') ? __('Nothing found') : __('No vehicles yet'), 'info'));
        }
        $allAddress = zb_AddressGetFulladdresslist();
        $allNames = zb_UserGetAllRealnames();
        $allPhones = zb_UserGetAllPhoneData();
        $cells = wf_TableCell(__('Vehicle plate')) . wf_TableCell(__('Vehicle make and model')) . wf_TableCell(__('Account')) . wf_TableCell(__('Address'))
                . wf_TableCell(__('Real Name')) . wf_TableCell(__('Mobile')) . wf_TableCell(__('Phone shown to neighbours'));
        if ($canManage) {
            $cells .= wf_TableCell(__('Actions'));
        }
        $rows = wf_TableRow($cells, 'row1');
        foreach ($all as $each) {
            $login = $each['login'];
            $account = isset($premises[$login]) ? self::accountLabel($premises[$login]) : $login;
            $cells = wf_TableCell(wf_tag('b') . $this->h($each['plate']) . wf_tag('b', true)) . wf_TableCell($this->h($each['make']));
            $cells .= wf_TableCell(wf_Link(self::URL_ME . '&username=' . $login, $this->h($account)));
            $cells .= wf_TableCell($this->h(isset($allAddress[$login]) ? $allAddress[$login] : ''));
            $cells .= wf_TableCell($this->h(isset($allNames[$login]) ? $allNames[$login] : ''));
            $cells .= wf_TableCell($this->h(isset($allPhones[$login]['mobile']) ? $allPhones[$login]['mobile'] : ''));
            $cells .= wf_TableCell(($each['phone'] !== '') ? $this->h($each['phone']) : '—');
            if ($canManage) {
                $cells .= wf_TableCell($this->deleteLink($base . '&deletevehicle=' . $each['id']));
            }
            $rows .= wf_TableRow($cells, 'row5');
        }
        $result .= wf_TableBody($rows, '100%', '0', 'sortable');
        $result .= wf_tag('p') . __('Residents add their vehicles in the cabinet and can find a neighbour premise by plate or make. The phone is shown to neighbours only if the owner allowed it') . wf_tag('p', true);
        return ($result);
    }

    protected function renderSettingsTab($agentId, $base, $canManage) {
        $settings = $this->getCommunitySettings($agentId);
        $notify = $this->getAgentSettings($agentId);
        $result = '';
        if ($canManage) {
            $inputs = wf_HiddenInput('osbbsavecommunity', 'true');
            $inputs .= wf_CheckInput('debtors_public', __('Show debtors list in residents cabinet (premise number and debt, without names)'), true, !empty($settings['debtors_public']));
            $inputs .= wf_CheckInput('remind_enabled', __('Send payment reminders by email and Telegram to all premises with debt'), true, !empty($settings['remind_enabled']));
            $inputs .= wf_TextInput('remind_day', __('Day of month for reminders, 1-28'), $settings['remind_day'], true, 3);
            $inputs .= wf_TextArea('contacts', __('Contacts shown in residents cabinet'), $settings['contacts'], true, '70x8');
            $inputs .= wf_Submit(__('Save'));
            $result .= wf_Form($base, 'POST', $inputs, 'glamour') . wf_CleanDiv();
            $result .= wf_Link($base . '&sendreminders=true', wf_img('skins/icon_mail.gif') . ' ' . __('Send payment reminders now'), false, 'ubButton') . wf_delimiter();
        } else {
            $yes = __('Yes');
            $no = __('No');
            $rows = wf_TableRow(wf_TableCell(__('Show debtors list in residents cabinet (premise number and debt, without names)'), '60%', 'row1') . wf_TableCell(!empty($settings['debtors_public']) ? $yes : $no), 'row3');
            $rows .= wf_TableRow(wf_TableCell(__('Send payment reminders by email and Telegram to all premises with debt'), '', 'row1') . wf_TableCell(!empty($settings['remind_enabled']) ? $yes . ', ' . intval($settings['remind_day']) : $no), 'row3');
            $rows .= wf_TableRow(wf_TableCell(__('Contacts shown in residents cabinet'), '', 'row1') . wf_TableCell(nl2br($this->h($settings['contacts']))), 'row3');
            $result .= wf_TableBody($rows, '100%', '0', '');
        }
        $result .= wf_tag('p') . __('Debtors list in cabinet uses the debt threshold from notifications settings, months') . ': ' . intval($notify['debt_months']) . wf_tag('p', true);
        return ($result);
    }
}
