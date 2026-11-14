<?php

// Штатная библиотека FPDF 1.81 вызывает функцию, удалённую в PHP 8.
if (!function_exists('get_magic_quotes_runtime')) {

    function get_magic_quotes_runtime() {
        return (false);
    }

}

/**
 * Модуль «ОСББ»: отчёты и квитанция.
 *
 * Отчёты считаются по ведомости начислений модуля и журналу платежей Ubilling.
 * Начисление относится к месяцу, за который оно сделано, платёж — к месяцу,
 * в котором он поступил.
 */
class OsbbReports extends OsbbCharge {

    /**
     * Виды отчётов
     */
    const REPORT_TURNOVER = 'turnover';
    const REPORT_DEBTORS = 'debtors';
    const REPORT_CHARGES = 'charges';
    const REPORT_PAYMENTS = 'payments';
    const REPORT_SUMMARY = 'summary';

    /**
     * Число месяцев долга по умолчанию для отчёта «Должники»
     */
    const DEBT_MONTHS_DEFAULT = 2;

    /**
     * Каталог шрифтов для PDF относительно корня Ubilling
     */
    const FONTS_PATH = 'api/vendor/osbb_fonts/';
    const FPDF_PATH = 'api/vendor/fpdf/fpdf.php';

    /**
     * Условный месяц далеко в будущем: суммы «до него» — это суммы за всё время
     */
    const PERIOD_ALL_TIME = '2999-12';

    // ---------------------------------------------------------------
    // Данные
    // ---------------------------------------------------------------

    /**
     * Названия отчётов
     *
     * @return array
     */
    public function reportNames() {
        return (array(
            self::REPORT_TURNOVER => __('Turnover sheet'),
            self::REPORT_DEBTORS => __('Debtors'),
            self::REPORT_CHARGES => __('Charges by category'),
            self::REPORT_PAYMENTS => __('Incoming payments'),
            self::REPORT_SUMMARY => __('OSBB summary'),
        ));
    }

    /**
     * Возвращает первый день месяца, следующего за периодом
     *
     * @param string $period ГГГГ-ММ
     *
     * @return string ГГГГ-ММ-ДД
     */
    protected static function nextMonthStart($period) {
        return (date('Y-m-01', strtotime($period . '-01 +1 month')));
    }

    /**
     * Переводит результат SQL-суммы в копейки
     *
     * @param mixed $value
     *
     * @return int
     */
    protected static function sqlCents($value) {
        if (is_null($value) or $value === '') {
            return (0);
        }
        return ((int) round(((float) $value) * 100));
    }

    /**
     * Считает по каждому лицевому счёту ОСББ начисления и оплаты до периода и за период.
     * Начальный остаток (тип opening) всегда относится к сумме «до периода».
     *
     * @param int $agentId
     * @param string $period ГГГГ-ММ
     *
     * @return array login => array(chargedBefore, chargedIn, paidBefore, paidIn) в копейках
     */
    public function getLedgerSums($agentId, $period) {
        $agentId = intval($agentId);
        $start = $period . '-01';
        $next = self::nextMonthStart($period);
        $result = array();
        $premises = $this->getPremises($agentId);
        foreach ($premises as $login => $each) {
            $result[$login] = array('chargedBefore' => 0, 'chargedIn' => 0, 'paidBefore' => 0, 'paidIn' => 0);
        }
        if (empty($result)) {
            return ($result);
        }
        $charges = simple_queryall("SELECT `c`.`login`, "
                . "SUM(CASE WHEN (`c`.`type`='opening' AND `c`.`period`<=" . $this->q($period) . ") OR (`c`.`type`<>'opening' AND `c`.`period`<" . $this->q($period) . ") THEN `c`.`amount` ELSE 0 END) AS `before`, "
                . "SUM(CASE WHEN `c`.`type`<>'opening' AND `c`.`period`=" . $this->q($period) . " THEN `c`.`amount` ELSE 0 END) AS `inperiod` "
                . "FROM `" . self::TABLE_CHARGES . "` `c` INNER JOIN `" . self::TABLE_PREMISES . "` `p` ON `p`.`login`=`c`.`login` "
                . "WHERE `p`.`agentid`=" . $this->q($agentId) . " GROUP BY `c`.`login`");
        if (!empty($charges)) {
            foreach ($charges as $each) {
                $result[$each['login']]['chargedBefore'] = self::sqlCents($each['before']);
                $result[$each['login']]['chargedIn'] = self::sqlCents($each['inperiod']);
            }
        }
        $payments = simple_queryall("SELECT `y`.`login`, "
                . "SUM(CASE WHEN `y`.`date`<" . $this->q($start) . " THEN CAST(`y`.`summ` AS DECIMAL(12,2)) ELSE 0 END) AS `before`, "
                . "SUM(CASE WHEN `y`.`date`>=" . $this->q($start) . " AND `y`.`date`<" . $this->q($next) . " THEN CAST(`y`.`summ` AS DECIMAL(12,2)) ELSE 0 END) AS `inperiod` "
                . "FROM `payments` `y` INNER JOIN `" . self::TABLE_PREMISES . "` `p` ON `p`.`login`=`y`.`login` "
                . "WHERE `p`.`agentid`=" . $this->q($agentId) . " AND `y`.`note` NOT LIKE 'BALANCESET:%' AND `y`.`note` NOT LIKE 'MOCK:%' GROUP BY `y`.`login`");
        if (!empty($payments)) {
            foreach ($payments as $each) {
                $result[$each['login']]['paidBefore'] = self::sqlCents($each['before']);
                $result[$each['login']]['paidIn'] = self::sqlCents($each['inperiod']);
            }
        }
        return ($result);
    }

    /**
     * Возвращает балансы лицевых счетов в копейках
     *
     * @return array login => копейки
     */
    protected function getAllCashCents() {
        $result = array();
        $all = simple_queryall("SELECT `login`,`Cash` FROM `users`");
        if (!empty($all)) {
            foreach ($all as $each) {
                $result[$each['login']] = (int) round(((float) $each['Cash']) * 100);
            }
        }
        return ($result);
    }

    /**
     * Возвращает мобильные номера абонентов
     *
     * @return array login => номер
     */
    protected function getAllMobiles() {
        $result = array();
        $all = simple_queryall("SELECT `login`,`mobile` FROM `phones`");
        if (!empty($all)) {
            foreach ($all as $each) {
                $result[$each['login']] = $each['mobile'];
            }
        }
        return ($result);
    }

    /**
     * Строки оборотной ведомости
     *
     * @param int $agentId
     * @param string $period
     *
     * @return array array('header' => array, 'rows' => array, 'totals' => array)
     */
    public function buildTurnover($agentId, $period) {
        $sums = $this->getLedgerSums($agentId, $period);
        $allAddress = zb_AddressGetFulladdresslist();
        $allNames = zb_UserGetAllRealnames();
        $rows = array();
        $tot = array(0, 0, 0, 0);
        foreach ($sums as $login => $each) {
            $opening = $each['chargedBefore'] - $each['paidBefore'];
            $closing = $opening + $each['chargedIn'] - $each['paidIn'];
            $tot[0] += $opening;
            $tot[1] += $each['chargedIn'];
            $tot[2] += $each['paidIn'];
            $tot[3] += $closing;
            $rows[] = array(
                $this->accountOf($login),
                isset($allAddress[$login]) ? $allAddress[$login] : '',
                isset($allNames[$login]) ? $allNames[$login] : '',
                self::centsToStr($opening),
                self::centsToStr($each['chargedIn']),
                self::centsToStr($each['paidIn']),
                self::centsToStr($closing),
                '_login' => $login,
            );
        }
        return (array(
            'header' => array(__('Account'), __('Address'), __('Real Name'), __('Debt at month start'), __('Charged'), __('Paid'), __('Debt at month end')),
            'rows' => $rows,
            'totals' => array(__('Total'), '', '', self::centsToStr($tot[0]), self::centsToStr($tot[1]), self::centsToStr($tot[2]), self::centsToStr($tot[3])),
        ));
    }

    /**
     * Возвращает должников ОСББ: счета, у которых долг больше суммы обычных
     * начислений за последние N месяцев и не меньше заданной суммы.
     *
     * @param int $agentId
     * @param int $months 0 — любой долг
     * @param int $minCents наименьший долг в копейках
     *
     * @return array login => array(debt, lastCharge, monthsSum, premise)
     */
    public function getDebtors($agentId, $months = self::DEBT_MONTHS_DEFAULT, $minCents = 0) {
        $months = max(0, intval($months));
        $result = array();
        $premises = $this->getPremises($agentId);
        if (empty($premises)) {
            return ($result);
        }
        $allCash = $this->getAllCashCents();
        // обычные начисления по счетам, новые первыми
        $regular = array();
        $rows = simple_queryall("SELECT `c`.`login`,`c`.`period`,`c`.`amount` FROM `" . self::TABLE_CHARGES . "` `c` "
                . "INNER JOIN `" . self::TABLE_PREMISES . "` `p` ON `p`.`login`=`c`.`login` "
                . "WHERE `p`.`agentid`=" . $this->q(intval($agentId)) . " AND `c`.`type`='regular' AND `c`.`regular_key` IS NOT NULL "
                . "ORDER BY `c`.`period` DESC");
        if (!empty($rows)) {
            foreach ($rows as $each) {
                $regular[$each['login']][] = self::parseMoneyCents($each['amount']);
            }
        }
        foreach ($premises as $login => $premise) {
            $debt = isset($allCash[$login]) ? -$allCash[$login] : 0;
            if ($debt <= 0 or $debt < $minCents) {
                continue;
            }
            $charges = isset($regular[$login]) ? $regular[$login] : array();
            $lastCharge = (!empty($charges)) ? $charges[0] : 0;
            $monthsSum = array_sum(array_slice($charges, 0, $months));
            if ($months > 0 and $debt <= $monthsSum) {
                continue;
            }
            $result[$login] = array('debt' => $debt, 'lastCharge' => $lastCharge, 'monthsSum' => $monthsSum, 'premise' => $premise);
        }
        return ($result);
    }

    /**
     * Строки отчёта «Должники»
     *
     * @param int $agentId
     * @param int $months
     * @param int $minCents
     *
     * @return array
     */
    public function buildDebtors($agentId, $months, $minCents) {
        $debtors = $this->getDebtors($agentId, $months, $minCents);
        $allAddress = zb_AddressGetFulladdresslist();
        $allNames = zb_UserGetAllRealnames();
        $allMobiles = $this->getAllMobiles();
        $rows = array();
        $total = 0;
        foreach ($debtors as $login => $each) {
            $total += $each['debt'];
            $inMonths = ($each['lastCharge'] > 0) ? number_format($each['debt'] / $each['lastCharge'], 1, '.', '') : '';
            $rows[] = array(
                $this->accountOf($login),
                isset($allAddress[$login]) ? $allAddress[$login] : '',
                isset($allNames[$login]) ? $allNames[$login] : '',
                isset($allMobiles[$login]) ? $allMobiles[$login] : '',
                self::centsToStr($each['debt']),
                self::centsToStr($each['lastCharge']),
                $inMonths,
                '_login' => $login,
            );
        }
        return (array(
            'header' => array(__('Account'), __('Address'), __('Real Name'), __('Mobile'), __('Debt'), __('Last monthly charge'), __('Debt in months')),
            'rows' => $rows,
            'totals' => array(__('Total'), sizeof($rows), '', '', self::centsToStr($total), '', ''),
        ));
    }

    /**
     * Строки отчёта «Начисления по категориям»
     *
     * @param int $agentId
     * @param string $period
     *
     * @return array
     */
    public function buildChargesReport($agentId, $period) {
        $types = $this->typeNames();
        $data = simple_queryall("SELECT `p`.`category_id`,`c`.`type`,COUNT(DISTINCT `c`.`login`) AS `cnt`,SUM(`c`.`base`) AS `area`,SUM(`c`.`amount`) AS `amount` "
                . "FROM `" . self::TABLE_CHARGES . "` `c` INNER JOIN `" . self::TABLE_PREMISES . "` `p` ON `p`.`login`=`c`.`login` "
                . "WHERE `p`.`agentid`=" . $this->q(intval($agentId)) . " AND `c`.`period`=" . $this->q($period) . " AND `c`.`type`<>'opening' AND `c`.`cancelled`=0 "
                . "GROUP BY `p`.`category_id`,`c`.`type` ORDER BY `p`.`category_id`,`c`.`type`");
        $rows = array();
        $total = 0;
        if (!empty($data)) {
            foreach ($data as $each) {
                $cents = self::sqlCents($each['amount']);
                $total += $cents;
                $rows[] = array(
                    isset($this->categories[$each['category_id']]) ? $this->categories[$each['category_id']]['name'] : $each['category_id'],
                    $types[$each['type']],
                    $each['cnt'],
                    ($each['type'] == 'regular') ? number_format((float) $each['area'], 2, '.', '') : '',
                    self::centsToStr($cents),
                );
            }
        }
        return (array(
            'header' => array(__('Category'), __('Type'), __('Premises'), __('Area') . ', ' . __('sq.m'), __('Amount')),
            'rows' => $rows,
            'totals' => array(__('Total'), '', '', '', self::centsToStr($total)),
        ));
    }

    /**
     * Строки отчёта «Поступления»: по дням и способам оплаты
     *
     * @param int $agentId
     * @param string $period
     *
     * @return array
     */
    public function buildPaymentsReport($agentId, $period) {
        $start = $period . '-01';
        $next = self::nextMonthStart($period);
        $cashTypes = array();
        $ct = simple_queryall("SELECT `id`,`cashtype` FROM `cashtype`");
        if (!empty($ct)) {
            foreach ($ct as $each) {
                $cashTypes[$each['id']] = __($each['cashtype']);
            }
        }
        $data = simple_queryall("SELECT `y`.`date`,`y`.`summ`,`y`.`cashtypeid`,`y`.`note` FROM `payments` `y` "
                . "INNER JOIN `" . self::TABLE_PREMISES . "` `p` ON `p`.`login`=`y`.`login` "
                . "WHERE `p`.`agentid`=" . $this->q(intval($agentId)) . " AND `y`.`date`>=" . $this->q($start) . " AND `y`.`date`<" . $this->q($next)
                . " AND `y`.`note` NOT LIKE 'BALANCESET:%' AND `y`.`note` NOT LIKE 'MOCK:%' ORDER BY `y`.`date`");
        $grouped = array();
        $total = 0;
        $count = 0;
        if (!empty($data)) {
            foreach ($data as $each) {
                $day = substr($each['date'], 0, 10);
                if (strpos((string) $each['note'], 'OP:') === 0) {
                    $method = __('Online') . ' ' . substr($each['note'], 3);
                } else {
                    $method = isset($cashTypes[$each['cashtypeid']]) ? $cashTypes[$each['cashtypeid']] : $each['cashtypeid'];
                }
                $cents = self::sqlCents($each['summ']);
                $key = $day . '|' . $method;
                if (!isset($grouped[$key])) {
                    $grouped[$key] = array($day, $method, 0, 0);
                }
                $grouped[$key][2] ++;
                $grouped[$key][3] += $cents;
                $total += $cents;
                $count++;
            }
        }
        $rows = array();
        foreach ($grouped as $each) {
            $rows[] = array($each[0], $each[1], $each[2], self::centsToStr($each[3]));
        }
        return (array(
            'header' => array(__('Date'), __('Payment method'), __('Payments count'), __('Amount')),
            'rows' => $rows,
            'totals' => array(__('Total'), '', $count, self::centsToStr($total)),
        ));
    }

    /**
     * Строки отчёта «Сводка по ОСББ» по всем ОСББ за период
     *
     * @param string $period
     *
     * @return array
     */
    public function buildSummary($period) {
        $allCash = $this->getAllCashCents();
        $rows = array();
        $tot = array(0, 0, 0, 0, 0, 0);
        foreach ($this->agents as $agentId => $agent) {
            $premises = $this->getPremises($agentId);
            if (empty($premises)) {
                continue;
            }
            $sums = $this->getLedgerSums($agentId, $period);
            $charged = 0;
            $paid = 0;
            $debt = 0;
            $debtors = 0;
            $mismatch = 0;
            $area = 0;
            // все начисления и оплаты за всё время: для сверки с балансом
            $allTime = $this->getLedgerSums($agentId, self::PERIOD_ALL_TIME);
            foreach ($premises as $login => $premise) {
                $area += (float) $premise['area'];
                $charged += $sums[$login]['chargedIn'];
                $paid += $sums[$login]['paidIn'];
                $cash = isset($allCash[$login]) ? $allCash[$login] : 0;
                if ($cash < 0) {
                    $debt += -$cash;
                    $debtors++;
                }
                $ledgerDebt = $allTime[$login]['chargedBefore'] - $allTime[$login]['paidBefore'];
                if ($ledgerDebt != -$cash) {
                    $mismatch++;
                }
            }
            $percent = ($charged > 0) ? number_format($paid * 100 / $charged, 1, '.', '') : '';
            $rows[] = array($agent['contrname'], sizeof($premises), number_format($area, 2, '.', ''), self::centsToStr($charged), self::centsToStr($paid),
                $percent, self::centsToStr($debt), $debtors, $mismatch, '_agentid' => $agentId);
            $tot[0] += sizeof($premises);
            $tot[1] += $charged;
            $tot[2] += $paid;
            $tot[3] += $debt;
            $tot[4] += $debtors;
            $tot[5] += $mismatch;
        }
        $percentTotal = ($tot[1] > 0) ? number_format($tot[2] * 100 / $tot[1], 1, '.', '') : '';
        return (array(
            'header' => array(__('OSBB'), __('Premises'), __('Area') . ', ' . __('sq.m'), __('Charged'), __('Paid'), __('Collection') . ', %',
                __('Total debt today'), __('Debtors'), __('Balance differs from ledger')),
            'rows' => $rows,
            'totals' => array(__('Total'), $tot[0], '', self::centsToStr($tot[1]), self::centsToStr($tot[2]), $percentTotal, self::centsToStr($tot[3]), $tot[4], $tot[5]),
        ));
    }

    // ---------------------------------------------------------------
    // Вывод отчётов
    // ---------------------------------------------------------------

    /**
     * Отдаёт отчёт файлом CSV для Excel и завершает работу
     *
     * @param array $report
     * @param string $fileName
     *
     * @return void
     */
    public function exportCsv($report, $fileName) {
        $lines = array();
        $all = array_merge(array($report['header']), $report['rows'], array($report['totals']));
        foreach ($all as $row) {
            $cells = array();
            foreach ($row as $key => $value) {
                if (is_string($key)) {
                    continue; // служебные поля
                }
                $value = (string) $value;
                // защита от формул при открытии в Excel
                if ($value !== '' and strpos('=+@', $value[0]) !== false) {
                    $value = "'" . $value;
                }
                $cells[] = '"' . str_replace('"', '""', $value) . '"';
            }
            $lines[] = implode(';', $cells);
        }
        $content = "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_.\-]/', '_', $fileName) . '"');
        header('Content-Length: ' . strlen($content));
        die($content);
    }

    /**
     * Таблица отчёта для экрана
     *
     * @param array $report
     *
     * @return string
     */
    protected function renderReportTable($report) {
        if (empty($report['rows'])) {
            return ($this->messages->getStyledMessage(__('Nothing to show'), 'info'));
        }
        $cells = '';
        foreach ($report['header'] as $each) {
            $cells .= wf_TableCell($this->h($each));
        }
        $rows = wf_TableRow($cells, 'row1');
        foreach ($report['rows'] as $row) {
            $cells = '';
            $first = true;
            foreach ($row as $key => $value) {
                if (is_string($key)) {
                    continue;
                }
                $text = $this->h($value);
                if ($first and isset($row['_login'])) {
                    $text = wf_Link(self::URL_ME . '&username=' . $row['_login'], $text);
                }
                $first = false;
                $cells .= wf_TableCell($text);
            }
            $rows .= wf_TableRow($cells, 'row5');
        }
        $cells = '';
        foreach ($report['totals'] as $each) {
            $cells .= wf_TableCell(wf_tag('b') . $this->h($each) . wf_tag('b', true));
        }
        $rows .= wf_TableRow($cells, 'row2');
        return (wf_TableBody($rows, '100%', '0', ''));
    }

    /**
     * Экран отчётов: выбор отчёта, фильтры, таблица, ссылка на выгрузку
     *
     * @param string $reportId
     * @param int $agentId
     * @param string $period
     * @param int $months
     * @param string $minSum
     * @param bool $export отдать CSV вместо экрана
     *
     * @return string
     */
    public function renderReports($reportId, $agentId, $period, $months, $minSum, $export = false) {
        $names = $this->reportNames();
        if (!isset($names[$reportId])) {
            $reportId = self::REPORT_TURNOVER;
        }
        $agentId = intval($agentId);
        if (!isset($this->agents[$agentId])) {
            $agentIds = array_keys($this->agents);
            $agentId = (!empty($agentIds)) ? $agentIds[0] : 0;
        }
        if (!self::isPeriod($period)) {
            $period = self::lastChargeablePeriod();
        }
        $months = ($months === '' or is_null($months)) ? self::DEBT_MONTHS_DEFAULT : max(0, intval($months));
        $minCents = self::parseMoneyCents($minSum);
        $minCents = ($minCents === false or $minCents < 0) ? 0 : $minCents;

        $report = array();
        if (!empty($agentId)) {
            switch ($reportId) {
                case self::REPORT_TURNOVER:
                    $report = $this->buildTurnover($agentId, $period);
                    break;
                case self::REPORT_DEBTORS:
                    $report = $this->buildDebtors($agentId, $months, $minCents);
                    break;
                case self::REPORT_CHARGES:
                    $report = $this->buildChargesReport($agentId, $period);
                    break;
                case self::REPORT_PAYMENTS:
                    $report = $this->buildPaymentsReport($agentId, $period);
                    break;
                case self::REPORT_SUMMARY:
                    $report = $this->buildSummary($period);
                    break;
            }
        }
        if ($export and ! empty($report)) {
            $this->exportCsv($report, 'osbb_' . $reportId . '_' . $agentId . '_' . $period . '.csv');
        }

        $result = '';
        foreach ($names as $id => $name) {
            $result .= wf_Link(self::URL_ME . '&action=reports&report=' . $id . '&agentid=' . $agentId . '&period=' . $period, $name, false, ($id == $reportId) ? 'ubButton' : '') . ' ';
        }
        $result .= wf_delimiter();

        $inputs = wf_HiddenInput('module', 'osbb') . wf_HiddenInput('action', 'reports') . wf_HiddenInput('report', $reportId);
        if ($reportId != self::REPORT_SUMMARY) {
            $inputs .= wf_Selector('agentid', $this->agentsSelector(), __('OSBB'), $agentId, false) . ' ';
        }
        if ($reportId == self::REPORT_DEBTORS) {
            $inputs .= wf_TextInput('months', __('Debt is more than charges for months'), $months, false, 3) . ' ';
            $inputs .= wf_TextInput('minsum', __('and not less than sum'), ($minCents > 0) ? self::centsToStr($minCents) : '', false, 8) . ' ';
        } else {
            $inputs .= wf_TextInput('period', __('Month') . ' (' . __('YYYY-MM') . ')', $period, false, 8) . ' ';
        }
        $inputs .= wf_Submit(__('Show'));
        $result .= wf_Form('', 'GET', $inputs, 'glamour') . wf_CleanDiv();

        if (empty($report)) {
            return ($result);
        }
        $title = $names[$reportId];
        if ($reportId != self::REPORT_SUMMARY) {
            $title .= ': ' . $this->h($this->agents[$agentId]['contrname']);
        }
        if ($reportId != self::REPORT_DEBTORS) {
            $title .= ', ' . $period;
        }
        $result .= wf_tag('h3') . $title . wf_tag('h3', true);
        $result .= $this->renderReportTable($report);
        if (!empty($report['rows'])) {
            $exportUrl = self::URL_ME . '&action=reports&report=' . $reportId . '&agentid=' . $agentId . '&period=' . $period
                    . '&months=' . $months . '&minsum=' . self::centsToStr($minCents) . '&export=csv';
            $result .= wf_delimiter(0) . wf_Link($exportUrl, wf_img('skins/excel.gif') . ' ' . __('Download for Excel'), false, 'ubButton');
        }
        if ($reportId == self::REPORT_SUMMARY) {
            $result .= wf_delimiter(0) . $this->messages->getStyledMessage(__('Balance differs from ledger: accounts whose balance was changed outside of OSBB charges and payments'), 'info');
        }
        return ($result);
    }

    /**
     * Кнопки разделов модуля, с разделом отчётов
     *
     * @return string
     */
    public function renderControls() {
        $result = parent::renderControls();
        $delimiter = wf_delimiter();
        if (substr($result, -strlen($delimiter)) == $delimiter) {
            $result = substr($result, 0, -strlen($delimiter));
        }
        $result .= wf_Link(self::URL_ME . '&action=reports', wf_img('skins/icon_stats.gif') . ' ' . __('OSBB reports'), false, 'ubButton');
        return ($result . $delimiter);
    }

    // ---------------------------------------------------------------
    // Квитанция
    // ---------------------------------------------------------------

    /**
     * Собирает данные квитанции по лицевому счёту за период
     *
     * @param string $login
     * @param string $period ГГГГ-ММ
     *
     * @return array пустой массив, если помещение не найдено
     */
    public function getReceiptData($login, $period) {
        $premise = $this->getPremise($login);
        if (empty($premise) or ! self::isPeriod($period)) {
            return (array());
        }
        $start = $period . '-01';
        $next = self::nextMonthStart($period);
        $agent = isset($this->agents[$premise['agentid']]) ? $this->agents[$premise['agentid']] : array();
        $category = isset($this->categories[$premise['category_id']]) ? $this->categories[$premise['category_id']] : array();
        $allAddress = zb_AddressGetFulladdresslist();
        $realName = simple_query("SELECT `realname` FROM `realname` WHERE `login`=" . $this->q($login));
        $user = simple_query("SELECT `Cash` FROM `users` WHERE `login`=" . $this->q($login));

        $before = simple_query("SELECT SUM(`amount`) AS `s` FROM `" . self::TABLE_CHARGES . "` WHERE `login`=" . $this->q($login)
                . " AND ((`type`='opening' AND `period`<=" . $this->q($period) . ") OR (`type`<>'opening' AND `period`<" . $this->q($period) . "))");
        $paidBefore = simple_query("SELECT SUM(CAST(`summ` AS DECIMAL(12,2))) AS `s` FROM `payments` WHERE `login`=" . $this->q($login) . " AND `date`<" . $this->q($start)
                . " AND `note` NOT LIKE 'BALANCESET:%' AND `note` NOT LIKE 'MOCK:%'");
        $paidIn = simple_query("SELECT SUM(CAST(`summ` AS DECIMAL(12,2))) AS `s` FROM `payments` WHERE `login`=" . $this->q($login)
                . " AND `date`>=" . $this->q($start) . " AND `date`<" . $this->q($next) . " AND `note` NOT LIKE 'BALANCESET:%' AND `note` NOT LIKE 'MOCK:%'");
        $lines = simple_queryall("SELECT * FROM `" . self::TABLE_CHARGES . "` WHERE `login`=" . $this->q($login) . " AND `period`=" . $this->q($period)
                . " AND `type`<>'opening' AND `cancelled`=0 ORDER BY `id`");
        if (empty($lines)) {
            // квитанция выдаётся только за месяц, в котором есть начисления
            return (array());
        }

        $opening = self::sqlCents(empty($before) ? 0 : $before['s']) - self::sqlCents(empty($paidBefore) ? 0 : $paidBefore['s']);
        $charged = 0;
        foreach ($lines as $each) {
            $charged += self::parseMoneyCents($each['amount']);
        }
        $paid = self::sqlCents(empty($paidIn) ? 0 : $paidIn['s']);
        $closing = $opening + $charged - $paid;
        $currentDebt = empty($user) ? 0 : -((int) round(((float) $user['Cash']) * 100));

        return (array(
            'login' => $login,
            'period' => $period,
            'premise' => $premise,
            'account' => self::accountLabel($premise),
            'agent' => $agent,
            'serviceName' => empty($category) ? '' : $category['service_name'],
            'categoryName' => empty($category) ? '' : $category['name'],
            'address' => isset($allAddress[$login]) ? $allAddress[$login] : '',
            'realName' => empty($realName) ? '' : $realName['realname'],
            'lines' => $lines,
            'opening' => $opening,
            'charged' => $charged,
            'paid' => $paid,
            'closing' => $closing,
            'currentDebt' => $currentDebt,
        ));
    }

    /**
     * Адрес для оплаты из опции OSBB_PAY_URL с подставленными значениями.
     * Макросы: {ACCOUNT}, {AGENT}, {SUM}.
     *
     * @param array $data данные квитанции
     *
     * @return string пустая строка, если опция не задана
     */
    protected function getPayUrl($data) {
        $template = (isset($this->altCfg['OSBB_PAY_URL'])) ? trim($this->altCfg['OSBB_PAY_URL']) : '';
        if ($template === '') {
            return ('');
        }
        $toPay = max(0, $data['currentDebt']);
        return (str_replace(array('{ACCOUNT}', '{AGENT}', '{SUM}'), array(rawurlencode($data['account']), intval($data['premise']['agentid']), self::centsToStr($toPay)), $template));
    }

    /**
     * Переводит текст в кодировку шрифта PDF
     *
     * @param string $text
     *
     * @return string
     */
    protected static function pdfText($text) {
        $text = str_replace(array('²', '№', '–', '—', '«', '»', '’', 'ʼ'), array('2', 'N', '-', '-', '"', '"', "'", "'"), (string) $text);
        $converted = @iconv('UTF-8', 'CP1251//TRANSLIT//IGNORE', $text);
        return (($converted === false) ? '' : $converted);
    }

    /**
     * Формирует квитанцию в PDF
     *
     * @param string $login
     * @param string $period ГГГГ-ММ
     *
     * @return string содержимое PDF; пустая строка, если данных нет
     */
    public function buildReceiptPdf($login, $period) {
        $data = $this->getReceiptData($login, $period);
        if (empty($data)) {
            return ('');
        }
        if (!defined('FPDF_FONTPATH')) {
            define('FPDF_FONTPATH', self::FONTS_PATH);
        }
        require_once(self::FPDF_PATH);
        $t = function ($text) {
            return (self::pdfText($text));
        };
        $money = function ($cents) {
            return (self::centsToStr($cents));
        };
        $agent = $data['agent'];
        $pdf = new FPDF('P', 'mm', 'A4');
        $pdf->SetMargins(15, 15, 15);
        $pdf->SetAutoPageBreak(true, 15);
        $pdf->AddFont('DejaVuSans', '', 'DejaVuSans.php');
        $pdf->AddFont('DejaVuSans', 'B', 'DejaVuSans-Bold.php');
        $pdf->AddPage();
        $pdf->SetTitle('Receipt ' . $data['account'] . ' ' . $period);

        // получатель
        $pdf->SetFont('DejaVuSans', 'B', 13);
        $pdf->Cell(0, 7, $t(__('Receipt for') . ' ' . substr($period, 5, 2) . '.' . substr($period, 0, 4)), 0, 1, 'C');
        $pdf->Ln(2);
        $pdf->SetFont('DejaVuSans', 'B', 10);
        $pdf->MultiCell(0, 5, $t(__('Recipient') . ': ' . (isset($agent['contrname']) ? $agent['contrname'] : '')));
        $pdf->SetFont('DejaVuSans', '', 9);
        if (!empty($agent)) {
            $pdf->MultiCell(0, 4.5, $t(__('EDRPOU') . ': ' . $agent['edrpo'] . '    ' . __('Bank account') . ': ' . $agent['bankacc']));
            if (!empty($agent['bankname'])) {
                $pdf->MultiCell(0, 4.5, $t(__('Bank') . ': ' . $agent['bankname']));
            }
        }
        $pdf->Ln(3);

        // плательщик
        $pdf->SetFont('DejaVuSans', 'B', 10);
        $pdf->Cell(0, 5, $t(__('Account') . ': ' . $data['account']), 0, 1);
        $pdf->SetFont('DejaVuSans', '', 9);
        $pdf->MultiCell(0, 4.5, $t(__('Payer') . ': ' . $data['realName']));
        $pdf->MultiCell(0, 4.5, $t(__('Address') . ': ' . $data['address']));
        $pdf->MultiCell(0, 4.5, $t($data['categoryName'] . ', ' . __('Area') . ' ' . $data['premise']['area'] . ' ' . __('sq.m')));
        $pdf->Ln(3);

        // таблица расчёта
        $w1 = 135;
        $w2 = 45;
        $row = function ($label, $value, $bold = false) use ($pdf, $t, $w1, $w2) {
            $pdf->SetFont('DejaVuSans', $bold ? 'B' : '', 9);
            $pdf->Cell($w1, 7, $t($label), 1, 0, 'L');
            $pdf->Cell($w2, 7, $t($value), 1, 1, 'R');
        };
        $types = $this->typeNames();
        $row(__('Debt at month start'), $money($data['opening']));
        if (empty($data['lines'])) {
            $row(__('Charged'), $money(0));
        }
        foreach ($data['lines'] as $each) {
            if ($each['type'] == 'regular') {
                if ((float) $each['base'] > 0) {
                    $label = $data['serviceName'] . ': ' . $each['base'] . ' ' . __('sq.m') . ' x ' . self::rateStr($each['rate']);
                } else {
                    // договор с фиксированной суммой
                    $label = $data['serviceName'];
                }
            } else {
                $label = $types[$each['type']] . (($each['note'] !== '') ? ': ' . $each['note'] : '');
            }
            if (mb_strlen($label, 'UTF-8') > 78) {
                $label = mb_substr($label, 0, 75, 'UTF-8') . '...';
            }
            $row($label, $each['amount']);
        }
        $row(__('Paid in this month'), $money($data['paid']));
        if ($data['closing'] >= 0) {
            $row(__('To pay at month end'), $money($data['closing']), true);
        } else {
            $row(__('Overpayment at month end'), $money(-$data['closing']), true);
        }
        $pdf->Ln(2);
        $pdf->SetFont('DejaVuSans', '', 9);
        if ($data['currentDebt'] > 0) {
            $pdf->Cell(0, 5, $t(__('Debt as of') . ' ' . date('d.m.Y') . ': ' . $money($data['currentDebt'])), 0, 1);
        } else {
            $pdf->Cell(0, 5, $t(__('No debt as of') . ' ' . date('d.m.Y') . (($data['currentDebt'] < 0) ? ', ' . __('overpayment') . ' ' . $money(-$data['currentDebt']) : '')), 0, 1);
        }
        $pdf->Ln(2);

        // оплата
        $pdf->SetFont('DejaVuSans', '', 9);
        $pdf->MultiCell(0, 4.5, $t(__('To pay in Privat24 enter account number') . ': ' . $data['account']));
        $payUrl = $this->getPayUrl($data);
        if ($payUrl !== '' and class_exists('QRCode') and function_exists('imagepng')) {
            $qr = new QRCode($payUrl, array('w' => 240, 'h' => 240));
            $tmpFile = tempnam(sys_get_temp_dir(), 'osbbqr') . '.png';
            imagepng($qr->render_image(), $tmpFile);
            $y = $pdf->GetY() + 2;
            $pdf->Image($tmpFile, 15, $y, 32, 32, 'PNG');
            @unlink($tmpFile);
            @unlink(substr($tmpFile, 0, -4));
            $pdf->SetXY(50, $y + 10);
            $pdf->MultiCell(0, 4.5, $t(__('Scan to pay online') . ":\n" . $payUrl));
            $pdf->SetY($y + 34);
        }

        // контакты ОСББ
        $contacts = array();
        if (!empty($agent['phone'])) {
            $contacts[] = __('Phone') . ': ' . $agent['phone'];
        }
        if (!empty($agent['agmail'])) {
            $contacts[] = __('Email') . ': ' . $agent['agmail'];
        }
        $note = (isset($this->altCfg['OSBB_RECEIPT_NOTE'])) ? trim($this->altCfg['OSBB_RECEIPT_NOTE']) : '';
        if ($note !== '') {
            $contacts[] = $note;
        }
        if (!empty($contacts)) {
            $pdf->Ln(2);
            $pdf->SetFont('DejaVuSans', '', 8);
            $pdf->MultiCell(0, 4, $t(implode("\n", $contacts)));
        }
        return ($pdf->Output('S'));
    }

    /**
     * Отдаёт квитанцию в браузер и завершает работу
     *
     * @param string $login
     * @param string $period
     *
     * @return string текст ошибки, если квитанцию сформировать не удалось
     */
    public function sendReceiptPdf($login, $period) {
        $content = $this->buildReceiptPdf($login, $period);
        if ($content === '') {
            return (__('Receipt cannot be created for this account and month'));
        }
        $data = $this->getPremise($login);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="receipt_' . preg_replace('/[^0-9]/', '', self::accountLabel($data)) . '_' . $period . '.pdf"');
        header('Content-Length: ' . strlen($content));
        die($content);
    }

    /**
     * Ссылки на квитанции по месяцам для карточки помещения
     *
     * @param string $login
     *
     * @return string
     */
    public function renderReceiptLinks($login) {
        $premise = $this->getPremise($login);
        if (empty($premise)) {
            return ('');
        }
        $periods = simple_queryall("SELECT DISTINCT `period` FROM `" . self::TABLE_CHARGES . "` WHERE `login`=" . $this->q($login)
                . " AND `type`<>'opening' ORDER BY `period` DESC LIMIT 24");
        if (empty($periods)) {
            return ('');
        }
        $result = wf_tag('h3') . __('Receipts') . wf_tag('h3', true);
        foreach ($periods as $each) {
            $result .= wf_Link(self::URL_ME . '&username=' . $login . '&receipt=' . $each['period'], wf_img('skins/icon_print.png') . ' ' . $each['period'], false, 'ubButton', 'target="_blank"') . ' ';
        }
        return ($result . wf_delimiter(0));
    }
}
