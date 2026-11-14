<?php

/**
 * Модуль «ОСББ»: ставки, ежемесячное начисление, периоды и перерасчёты.
 *
 * Начисление делается один раз в месяц, 1-го числа, за прошедший месяц.
 * Сумма начисления: площадь помещения × ставка за м² его категории и этажа.
 * Баланс меняется штатной «корректировкой» Ubilling, поэтому начисления
 * не попадают в отчёты о поступлениях.
 */
class OsbbCharge extends Osbb {

    const TABLE_RATES = 'osbb_rates';
    const TABLE_PERIODS = 'osbb_periods';
    const TABLE_CHARGES = 'osbb_charges';

    const RIGHT_RATES = 'OSBBRATES';
    const RIGHT_CHARGE = 'OSBBCHARGE';

    /**
     * Охват ставки по этажам
     */
    const SCOPE_ALL = 'all';
    const SCOPE_FIRST = 'first';
    const SCOPE_UPPER = 'upper';

    /**
     * Тип оплаты Ubilling, которым помечаются корректировки баланса
     */
    const CASHTYPE_ID = 1;

    /**
     * Метка в примечании корректировки, по которой находится начисление
     */
    const NOTE_MARK = 'OSBB#';

    /**
     * Имя, которым подписываются начисления, сделанные по расписанию
     */
    const ADMIN_SCHEDULE = 'schedule';

    // ---------------------------------------------------------------
    // Периоды и даты
    // ---------------------------------------------------------------

    /**
     * Возвращает последний месяц, за который можно начислять: предыдущий календарный
     *
     * @return string ГГГГ-ММ
     */
    public static function lastChargeablePeriod() {
        return (date('Y-m', strtotime(date('Y-m-01') . ' -1 month')));
    }

    /**
     * Проверяет формат периода ГГГГ-ММ
     *
     * @param string $period
     *
     * @return bool
     */
    public static function isPeriod($period) {
        return ((bool) preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $period));
    }

    /**
     * Проверяет, что период корректен и уже закончился
     *
     * @param string $period
     *
     * @return bool
     */
    public static function isChargeablePeriod($period) {
        return (self::isPeriod($period) and $period <= self::lastChargeablePeriod());
    }

    /**
     * Считает сумму начисления в копейках без ошибок округления дробных чисел
     *
     * @param string $area площадь, до 2 знаков
     * @param string $rate ставка, до 4 знаков
     *
     * @return int сумма в копейках, округление до ближайшей копейки
     */
    public static function calcAmountCents($area, $rate) {
        $areaHundredths = (int) round(((float) $area) * 100);
        $rateTenThousandths = (int) round(((float) $rate) * 10000);
        $product = $areaHundredths * $rateTenThousandths;
        return (intdiv($product + 5000, 10000));
    }

    /**
     * Показывает ставку: два знака после точки, больше — только если они значащие
     *
     * @param string $rate
     *
     * @return string
     */
    public static function rateStr($rate) {
        $text = rtrim(rtrim(number_format((float) $rate, 4, '.', ''), '0'), '.');
        $dot = strpos($text, '.');
        $decimals = ($dot === false) ? 0 : strlen($text) - $dot - 1;
        return (($decimals < 2) ? number_format((float) $rate, 2, '.', '') : $text);
    }

    /**
     * Переводит копейки в строку с двумя знаками
     *
     * @param int $cents
     *
     * @return string
     */
    public static function centsToStr($cents) {
        $sign = ($cents < 0) ? '-' : '';
        $cents = abs((int) $cents);
        return ($sign . intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT));
    }

    /**
     * Переводит сумму-строку в копейки. Возвращает false для неверного значения.
     *
     * @param string $raw
     *
     * @return int|false
     */
    public static function parseMoneyCents($raw) {
        $raw = str_replace(array(' ', ','), array('', '.'), trim((string) $raw));
        if (!preg_match('/^(-?)(\d{1,9})(\.(\d{1,2}))?$/', $raw, $m)) {
            return (false);
        }
        $fraction = isset($m[4]) ? str_pad($m[4], 2, '0') : '00';
        $cents = ((int) $m[2]) * 100 + (int) $fraction;
        return (($m[1] == '-') ? -$cents : $cents);
    }

    // ---------------------------------------------------------------
    // Ставки
    // ---------------------------------------------------------------

    /**
     * Возвращает ставки ОСББ, новые первыми
     *
     * @param int $agentId
     *
     * @return array
     */
    public function getRates($agentId) {
        $all = simple_queryall("SELECT * FROM `" . self::TABLE_RATES . "` WHERE `agentid`=" . $this->q(intval($agentId))
                . " ORDER BY `date_from` DESC, `category_id`, `id` DESC");
        return (empty($all) ? array() : $all);
    }

    /**
     * Определяет охват ставки по её границам этажей
     *
     * @param array $rate
     *
     * @return string
     */
    protected function rateScope($rate) {
        if (is_null($rate['floor_from']) and is_null($rate['floor_to'])) {
            return (self::SCOPE_ALL);
        }
        if (is_null($rate['floor_from'])) {
            return (self::SCOPE_FIRST);
        }
        return (self::SCOPE_UPPER);
    }

    /**
     * Названия охватов по этажам
     *
     * @return array
     */
    protected function scopeNames() {
        return (array(
            self::SCOPE_ALL => __('All floors'),
            self::SCOPE_FIRST => __('First floor and below'),
            self::SCOPE_UPPER => __('Second floor and above'),
        ));
    }

    /**
     * Проверяет, подходит ли ставка помещению по этажу
     *
     * @param array $rate
     * @param int|null $floor
     *
     * @return bool
     */
    protected function rateMatchesFloor($rate, $floor) {
        $noFrom = is_null($rate['floor_from']);
        $noTo = is_null($rate['floor_to']);
        if ($noFrom and $noTo) {
            return (true);
        }
        if (is_null($floor)) {
            return (false);
        }
        if (!$noFrom and $floor < (int) $rate['floor_from']) {
            return (false);
        }
        if (!$noTo and $floor > (int) $rate['floor_to']) {
            return (false);
        }
        return (true);
    }

    /**
     * Подбирает ставку для помещения на дату. Берётся подходящая по категории
     * и этажу ставка с самой поздней датой начала не позже указанной даты;
     * при равных датах ставка для конкретных этажей важнее общей.
     *
     * @param array $rates ставки одного ОСББ
     * @param int $categoryId
     * @param int|null $floor
     * @param string $date ГГГГ-ММ-ДД
     *
     * @return array пустой массив, если ставки нет
     */
    public function findRate($rates, $categoryId, $floor, $date) {
        $best = array();
        foreach ($rates as $each) {
            if ($each['category_id'] != $categoryId or $each['date_from'] > $date) {
                continue;
            }
            if (!$this->rateMatchesFloor($each, $floor)) {
                continue;
            }
            if (empty($best)) {
                $best = $each;
                continue;
            }
            $newer = ($each['date_from'] > $best['date_from']);
            $sameDate = ($each['date_from'] == $best['date_from']);
            $narrower = ($this->rateScope($each) != self::SCOPE_ALL and $this->rateScope($best) == self::SCOPE_ALL);
            if ($newer or ( $sameDate and $narrower)) {
                $best = $each;
            }
        }
        return ($best);
    }

    /**
     * Добавляет ставку. Если на ту же дату для той же категории и тех же этажей
     * ставка уже есть и ещё не использована, она заменяется.
     *
     * @param int $agentId
     * @param int $categoryId
     * @param string $scope all|first|upper
     * @param string $rateRaw ставка за м²
     * @param string $monthRaw месяц начала действия ГГГГ-ММ
     *
     * @return string текст ошибки или пустая строка
     */
    public function addRate($agentId, $categoryId, $scope, $rateRaw, $monthRaw) {
        $agentId = intval($agentId);
        $categoryId = intval($categoryId);
        if (!isset($this->agents[$agentId])) {
            return (__('OSBB is not selected'));
        }
        if (!isset($this->categories[$categoryId])) {
            return (__('Category is not selected'));
        }
        $scopes = $this->scopeNames();
        if (!isset($scopes[$scope])) {
            return (__('Floors are not selected'));
        }
        $rateRaw = str_replace(array(' ', ','), array('', '.'), trim((string) $rateRaw));
        if (!preg_match('/^\d{1,6}(\.\d{1,4})?$/', $rateRaw) or (float) $rateRaw <= 0) {
            return (__('Rate must be a positive number, for example 8.50'));
        }
        $month = trim((string) $monthRaw);
        if (!self::isPeriod($month)) {
            return (__('Month must be in YYYY-MM format'));
        }
        if ($this->isPeriodLocked($agentId, $month)) {
            return (__('This month is already closed, rate can only start from a later month'));
        }
        $floorFrom = null;
        $floorTo = null;
        if ($scope == self::SCOPE_FIRST) {
            $floorTo = 1;
        }
        if ($scope == self::SCOPE_UPPER) {
            $floorFrom = 2;
        }
        $dateFrom = $month . '-01';
        $rate = number_format((float) $rateRaw, 4, '.', '');

        $same = "`agentid`=" . $this->q($agentId) . " AND `category_id`=" . $this->q($categoryId) . " AND `date_from`=" . $this->q($dateFrom)
                . " AND `floor_from`" . (is_null($floorFrom) ? " IS NULL" : "=" . $this->q($floorFrom))
                . " AND `floor_to`" . (is_null($floorTo) ? " IS NULL" : "=" . $this->q($floorTo));
        $existing = simple_query("SELECT `id` FROM `" . self::TABLE_RATES . "` WHERE " . $same);
        if (!empty($existing)) {
            nr_query("UPDATE `" . self::TABLE_RATES . "` SET `rate`=" . $this->q($rate) . " WHERE `id`=" . $this->q($existing['id']));
        } else {
            nr_query("INSERT INTO `" . self::TABLE_RATES . "` (`agentid`,`category_id`,`floor_from`,`floor_to`,`unit`,`rate`,`date_from`) VALUES ("
                    . $this->q($agentId) . "," . $this->q($categoryId) . "," . $this->q($floorFrom) . "," . $this->q($floorTo) . ",'m2',"
                    . $this->q($rate) . "," . $this->q($dateFrom) . ")");
        }
        log_register('OSBB RATE SET AGENT [' . $agentId . '] CATEGORY [' . $categoryId . '] SCOPE `' . $scope . '` RATE `' . $rate . '` FROM `' . $dateFrom . '`');
        return ('');
    }

    /**
     * Удаляет ставку, если она ещё не участвовала в начислениях
     *
     * @param int $rateId
     *
     * @return string текст ошибки или пустая строка
     */
    public function deleteRate($rateId) {
        $rate = simple_query("SELECT * FROM `" . self::TABLE_RATES . "` WHERE `id`=" . $this->q(intval($rateId)));
        if (empty($rate)) {
            return (__('Rate not found'));
        }
        $used = simple_query("SELECT `id` FROM `" . self::TABLE_PERIODS . "` WHERE `agentid`=" . $this->q($rate['agentid'])
                . " AND `status`<>'open' AND `period`>=" . $this->q(substr($rate['date_from'], 0, 7)) . " LIMIT 1");
        if (!empty($used)) {
            return (__('Rate was already used in charges and cannot be deleted'));
        }
        nr_query("DELETE FROM `" . self::TABLE_RATES . "` WHERE `id`=" . $this->q($rate['id']));
        log_register('OSBB RATE DELETE [' . $rate['id'] . '] AGENT [' . $rate['agentid'] . ']');
        return ('');
    }

    /**
     * Проверяет, закрыт ли уже указанный или более поздний месяц
     *
     * @param int $agentId
     * @param string $period
     *
     * @return bool
     */
    protected function isPeriodLocked($agentId, $period) {
        $locked = simple_query("SELECT `id` FROM `" . self::TABLE_PERIODS . "` WHERE `agentid`=" . $this->q(intval($agentId))
                . " AND `status`='closed' AND `period`>=" . $this->q($period) . " LIMIT 1");
        return (!empty($locked));
    }

    // ---------------------------------------------------------------
    // Начисление
    // ---------------------------------------------------------------

    /**
     * Возвращает запись периода или пустой массив
     *
     * @param int $agentId
     * @param string $period
     *
     * @return array
     */
    public function getPeriod($agentId, $period) {
        $result = simple_query("SELECT * FROM `" . self::TABLE_PERIODS . "` WHERE `agentid`=" . $this->q(intval($agentId)) . " AND `period`=" . $this->q($period));
        return (empty($result) ? array() : $result);
    }

    /**
     * Возвращает периоды ОСББ, новые первыми
     *
     * @param int $agentId
     *
     * @return array
     */
    public function getPeriods($agentId) {
        $all = simple_queryall("SELECT * FROM `" . self::TABLE_PERIODS . "` WHERE `agentid`=" . $this->q(intval($agentId)) . " ORDER BY `period` DESC");
        return (empty($all) ? array() : $all);
    }

    /**
     * Готовит расчёт за период без записи в базу
     *
     * @param int $agentId
     * @param string $period ГГГГ-ММ
     *
     * @return array array('lines' => array, 'totalCents' => int, 'errors' => int)
     */
    public function buildPreview($agentId, $period) {
        $firstDay = $period . '-01';
        $lastDay = date('Y-m-t', strtotime($firstDay));
        $rates = $this->getRates($agentId);
        $premises = $this->getPremises($agentId);
        $lines = array();
        $totalCents = 0;
        $errorsCount = 0;
        foreach ($premises as $login => $each) {
            if ($each['date_from'] > $lastDay) {
                continue;
            }
            if (!empty($each['date_to']) and $each['date_to'] < $firstDay) {
                continue;
            }
            $floor = is_null($each['floor']) ? null : (int) $each['floor'];
            $line = array(
                'login' => $login,
                'category_id' => $each['category_id'],
                'floor' => $each['floor'],
                'area' => $each['area'],
                'rate' => '',
                'cents' => 0,
                'error' => '',
            );
            $isContract = (isset($this->categories[$each['category_id']]) and $this->categories[$each['category_id']]['code'] == self::CODE_CONTRACT);
            if ($isContract) {
                // договор: фиксированная сумма в месяц, без площади и тарифа
                $fixedCents = (int) round(((float) (isset($each['fixed_fee']) ? $each['fixed_fee'] : 0)) * 100);
                if ($fixedCents <= 0) {
                    $line['error'] = __('Monthly sum of the contract is not set');
                } else {
                    $line['area'] = '0.00';
                    $line['rate'] = self::centsToStr($fixedCents);
                    $line['cents'] = $fixedCents;
                    $totalCents += $fixedCents;
                }
            } elseif ((float) $each['area'] <= 0) {
                $line['error'] = __('Area is not set');
            } else {
                $rate = $this->findRate($rates, $each['category_id'], $floor, $firstDay);
                if (empty($rate)) {
                    $line['error'] = __('No rate for this category and floor');
                } else {
                    $line['rate'] = $rate['rate'];
                    $line['cents'] = self::calcAmountCents($each['area'], $rate['rate']);
                    $totalCents += $line['cents'];
                }
            }
            if ($line['error'] !== '') {
                $errorsCount++;
            }
            $lines[] = $line;
        }
        return (array('lines' => $lines, 'totalCents' => $totalCents, 'errors' => $errorsCount));
    }

    /**
     * Начисляет период. Помещение, которому этот месяц уже начислен, пропускается,
     * поэтому повторный вызов не создаёт дублей, а доначисляет только те помещения,
     * которые раньше были пропущены из-за ошибок в данных. Закрытый месяц не меняется.
     *
     * @param int $agentId
     * @param string $period ГГГГ-ММ
     * @param string $adminName кем начислено; по умолчанию текущий администратор
     *
     * @return array array('error' => string, 'charged' => int, 'totalCents' => int, 'skipped' => int)
     */
    public function chargePeriod($agentId, $period, $adminName = '') {
        $agentId = intval($agentId);
        $result = array('error' => '', 'charged' => 0, 'totalCents' => 0, 'skipped' => 0);
        if (!isset($this->agents[$agentId])) {
            $result['error'] = __('OSBB is not selected');
            return ($result);
        }
        if (!self::isChargeablePeriod($period)) {
            $result['error'] = __('Only finished months can be charged');
            return ($result);
        }
        $preview = $this->buildPreview($agentId, $period);
        $admin = ($adminName !== '') ? $adminName : whoami();
        $now = curdatetime();

        nr_query("START TRANSACTION");
        nr_query("INSERT INTO `" . self::TABLE_PERIODS . "` (`agentid`,`period`,`status`) VALUES (" . $this->q($agentId) . "," . $this->q($period) . ",'open') "
                . "ON DUPLICATE KEY UPDATE `id`=`id`");
        $periodRow = simple_query("SELECT * FROM `" . self::TABLE_PERIODS . "` WHERE `agentid`=" . $this->q($agentId) . " AND `period`=" . $this->q($period) . " FOR UPDATE");
        if (empty($periodRow) or $periodRow['status'] == 'closed') {
            nr_query("ROLLBACK");
            $result['error'] = __('This month is closed');
            return ($result);
        }
        $done = $this->getChargedLogins($agentId, $period);
        foreach ($preview['lines'] as $line) {
            if (isset($done[$line['login']])) {
                continue;
            }
            if ($line['error'] !== '') {
                $result['skipped'] ++;
                continue;
            }
            nr_query("INSERT INTO `" . self::TABLE_CHARGES . "` (`period`,`agentid`,`login`,`type`,`base`,`rate`,`amount`,`note`,`created`,`admin`,`regular_key`,`applied`) VALUES ("
                    . $this->q($period) . "," . $this->q($agentId) . "," . $this->q($line['login']) . ",'regular'," . $this->q($line['area']) . ","
                    . $this->q($line['rate']) . "," . $this->q(self::centsToStr($line['cents'])) . ",''," . $this->q($now) . "," . $this->q($admin) . ","
                    . $this->q($period . '|' . $line['login']) . ",0)");
            $result['charged'] ++;
            $result['totalCents'] += $line['cents'];
        }
        if ($periodRow['status'] == 'charged' and $result['charged'] == 0) {
            nr_query("ROLLBACK");
            $result['error'] = __('This month is already charged');
            return ($result);
        }
        nr_query("UPDATE `" . self::TABLE_PERIODS . "` SET `status`='charged', `charged_at`=" . $this->q($now) . ", `admin`=" . $this->q($admin)
                . " WHERE `id`=" . $this->q($periodRow['id']));
        nr_query("COMMIT");
        log_register('OSBB CHARGE AGENT [' . $agentId . '] PERIOD `' . $period . '` COUNT `' . $result['charged'] . '` TOTAL `' . self::centsToStr($result['totalCents']) . '`');
        $this->applyPending();
        return ($result);
    }

    /**
     * Возвращает лицевые счета, которым месяц уже начислен
     *
     * @param int $agentId
     * @param string $period
     *
     * @return array login => true
     */
    protected function getChargedLogins($agentId, $period) {
        $result = array();
        $rows = simple_queryall("SELECT `login` FROM `" . self::TABLE_CHARGES . "` WHERE `agentid`=" . $this->q(intval($agentId))
                . " AND `period`=" . $this->q($period) . " AND `type`='regular' AND `regular_key` IS NOT NULL");
        if (!empty($rows)) {
            foreach ($rows as $each) {
                $result[$each['login']] = true;
            }
        }
        return ($result);
    }

    /**
     * Возвращает строки расчёта для помещений, которым начисленный месяц ещё не начислен
     *
     * @param int $agentId
     * @param string $period
     *
     * @return array
     */
    public function getMissingLines($agentId, $period) {
        $done = $this->getChargedLogins($agentId, $period);
        $preview = $this->buildPreview($agentId, $period);
        $result = array();
        foreach ($preview['lines'] as $line) {
            if (!isset($done[$line['login']])) {
                $result[] = $line;
            }
        }
        return ($result);
    }

    /**
     * Проводит по балансам все ещё не проведённые начисления. Безопасно вызывать повторно:
     * проведённое начисление находится по метке в журнале корректировок.
     *
     * @return int количество проведённых начислений
     */
    public function applyPending() {
        $count = 0;
        $pending = simple_queryall("SELECT * FROM `" . self::TABLE_CHARGES . "` WHERE `applied`=0 ORDER BY `id`");
        if (empty($pending)) {
            return ($count);
        }
        foreach ($pending as $each) {
            $mark = self::NOTE_MARK . $each['id'] . ' ';
            $already = simple_query("SELECT `id` FROM `paymentscorr` WHERE `login`=" . $this->q($each['login'])
                    . " AND `note` LIKE " . $this->q($mark . '%') . " LIMIT 1");
            if (empty($already)) {
                $cents = self::parseMoneyCents($each['amount']);
                $note = $mark . $each['period'] . ' ' . $each['type'];
                zb_CashAdd($each['login'], self::centsToStr(-$cents), 'correct', self::CASHTYPE_ID, $note, $each['admin']);
                $count++;
            }
            nr_query("UPDATE `" . self::TABLE_CHARGES . "` SET `applied`=1 WHERE `id`=" . $this->q($each['id']));
        }
        return ($count);
    }

    /**
     * Отменяет начисление периода сторнирующими строками. Доступно, пока период не закрыт.
     *
     * @param int $agentId
     * @param string $period
     *
     * @return string текст ошибки или пустая строка
     */
    public function cancelPeriod($agentId, $period) {
        $agentId = intval($agentId);
        $admin = whoami();
        $now = curdatetime();
        nr_query("START TRANSACTION");
        $periodRow = simple_query("SELECT * FROM `" . self::TABLE_PERIODS . "` WHERE `agentid`=" . $this->q($agentId) . " AND `period`=" . $this->q($period) . " FOR UPDATE");
        if (empty($periodRow) or $periodRow['status'] != 'charged') {
            nr_query("ROLLBACK");
            return (__('Only charged and not closed month can be cancelled'));
        }
        $rows = simple_queryall("SELECT * FROM `" . self::TABLE_CHARGES . "` WHERE `agentid`=" . $this->q($agentId) . " AND `period`=" . $this->q($period)
                . " AND `type`='regular' AND `regular_key` IS NOT NULL");
        if (!empty($rows)) {
            foreach ($rows as $each) {
                $cents = self::parseMoneyCents($each['amount']);
                nr_query("INSERT INTO `" . self::TABLE_CHARGES . "` (`period`,`agentid`,`login`,`type`,`base`,`rate`,`amount`,`note`,`created`,`admin`,`regular_key`,`applied`,`cancelled`) VALUES ("
                        . $this->q($period) . "," . $this->q($agentId) . "," . $this->q($each['login']) . ",'recalc'," . $this->q($each['base']) . ","
                        . $this->q($each['rate']) . "," . $this->q(self::centsToStr(-$cents)) . "," . $this->q(__('Charge cancelled') . ' #' . $each['id']) . ","
                        . $this->q($now) . "," . $this->q($admin) . ",NULL,0,1)");
                nr_query("UPDATE `" . self::TABLE_CHARGES . "` SET `regular_key`=NULL, `cancelled`=1 WHERE `id`=" . $this->q($each['id']));
            }
        }
        nr_query("UPDATE `" . self::TABLE_PERIODS . "` SET `status`='open', `charged_at`=NULL, `admin`=" . $this->q($admin) . " WHERE `id`=" . $this->q($periodRow['id']));
        nr_query("COMMIT");
        log_register('OSBB CHARGE CANCEL AGENT [' . $agentId . '] PERIOD `' . $period . '`');
        $this->applyPending();
        return ('');
    }

    /**
     * Закрывает начисленный период. Закрытый период нельзя отменить.
     *
     * @param int $agentId
     * @param string $period
     *
     * @return string текст ошибки или пустая строка
     */
    public function closePeriod($agentId, $period) {
        $periodRow = $this->getPeriod($agentId, $period);
        if (empty($periodRow) or $periodRow['status'] != 'charged') {
            return (__('Only charged month can be closed'));
        }
        nr_query("UPDATE `" . self::TABLE_PERIODS . "` SET `status`='closed' WHERE `id`=" . $this->q($periodRow['id']));
        log_register('OSBB PERIOD CLOSE AGENT [' . intval($agentId) . '] PERIOD `' . $period . '`');
        return ('');
    }

    /**
     * Добавляет перерасчёт или ручное начисление по лицевому счёту.
     * Положительная сумма увеличивает долг, отрицательная уменьшает.
     *
     * @param string $login
     * @param string $type recalc|manual
     * @param string $period ГГГГ-ММ
     * @param string $amountRaw
     * @param string $note
     *
     * @return string текст ошибки или пустая строка
     */
    public function addManualCharge($login, $type, $period, $amountRaw, $note) {
        $premise = $this->getPremise($login);
        if (empty($premise)) {
            return (__('Premise not found'));
        }
        if ($type != 'recalc' and $type != 'manual') {
            return (__('Wrong operation type'));
        }
        if (!self::isChargeablePeriod($period)) {
            return (__('Month must be finished and in YYYY-MM format'));
        }
        $cents = self::parseMoneyCents($amountRaw);
        if ($cents === false or $cents == 0) {
            return (__('Amount must be a non-zero number, negative reduces the debt'));
        }
        $note = mb_substr(trim((string) $note), 0, 255, 'UTF-8');
        if ($note === '') {
            return (__('Note is required'));
        }
        nr_query("INSERT INTO `" . self::TABLE_CHARGES . "` (`period`,`agentid`,`login`,`type`,`base`,`rate`,`amount`,`note`,`created`,`admin`,`regular_key`,`applied`) VALUES ("
                . $this->q($period) . "," . $this->q($premise['agentid']) . "," . $this->q($login) . "," . $this->q($type) . ",0,0,"
                . $this->q(self::centsToStr($cents)) . "," . $this->q($note) . "," . $this->q(curdatetime()) . "," . $this->q(whoami()) . ",NULL,0)");
        log_register('OSBB CHARGE ' . strtoupper($type) . ' (' . $login . ') PERIOD `' . $period . '` AMOUNT `' . self::centsToStr($cents) . '`');
        $this->applyPending();
        return ('');
    }

    /**
     * Начисляет прошедший месяц всем ОСББ, у которых он ещё не начислен.
     * Вызывается по расписанию 1-го числа.
     *
     * @return string краткий итог
     */
    public function chargeAllAgents() {
        $period = self::lastChargeablePeriod();
        $summary = array();
        $this->applyPending();
        foreach ($this->agents as $agentId => $each) {
            $premises = $this->getPremises($agentId);
            if (empty($premises)) {
                continue;
            }
            $existing = $this->getPeriod($agentId, $period);
            if (!empty($existing) and $existing['status'] == 'closed') {
                $summary[] = '[' . $agentId . '] closed';
                continue;
            }
            $res = $this->chargePeriod($agentId, $period, self::ADMIN_SCHEDULE);
            if ($res['error'] !== '') {
                $summary[] = '[' . $agentId . '] already charged' . (($res['skipped'] > 0) ? ', skipped ' . $res['skipped'] : '');
            } else {
                $summary[] = '[' . $agentId . '] charged ' . $res['charged'] . ' total ' . self::centsToStr($res['totalCents']) . ' skipped ' . $res['skipped'];
            }
        }
        return ($period . ': ' . (empty($summary) ? 'nothing to charge' : implode('; ', $summary)));
    }

    /**
     * Возвращает начисления по лицевому счёту, новые первыми
     *
     * @param string $login
     *
     * @return array
     */
    public function getCharges($login) {
        $all = simple_queryall("SELECT * FROM `" . self::TABLE_CHARGES . "` WHERE `login`=" . $this->q($login) . " ORDER BY `period` DESC, `id` DESC");
        return (empty($all) ? array() : $all);
    }

    // ---------------------------------------------------------------
    // Отображение
    // ---------------------------------------------------------------

    /**
     * Кнопки разделов модуля, с разделами тарифов и начисления
     *
     * @return string
     */
    public function renderControls() {
        $result = wf_Link(self::URL_ME, wf_img('skins/icon_search_small.gif') . ' ' . __('Premises'), false, 'ubButton');
        if (cfr(self::RIGHT_EDIT)) {
            $result .= wf_Link(self::URL_ME . '&action=register', wf_img('skins/add_icon.png') . ' ' . __('Register premise'), false, 'ubButton');
            $result .= wf_Link(self::URL_ME . '&action=categories', wf_img('skins/icon_edit.gif') . ' ' . __('Premise categories'), false, 'ubButton');
        }
        $result .= wf_Link(self::URL_ME . '&action=rates', wf_img('skins/icon_dollar.gif') . ' ' . __('OSBB rates'), false, 'ubButton');
        $result .= wf_Link(self::URL_ME . '&action=charge', wf_img('skins/icon_calendar.gif') . ' ' . __('Monthly charge'), false, 'ubButton');
        $result .= wf_Link(self::URL_ME . '&action=paylog', wf_img('skins/icon_table.png') . ' ' . __('Bank requests log'), false, 'ubButton');
        return ($result . wf_delimiter());
    }

    /**
     * Форма выбора ОСББ для экранов тарифов и начисления
     *
     * @param string $action
     * @param int $agentId
     * @param string $extraInputs
     *
     * @return string
     */
    protected function renderAgentPicker($action, $agentId, $extraInputs = '') {
        $inputs = wf_HiddenInput('module', 'osbb') . wf_HiddenInput('action', $action);
        $inputs .= wf_Selector('agentid', $this->agentsSelector(), __('OSBB'), $agentId, false) . ' ';
        $inputs .= $extraInputs;
        $inputs .= wf_Submit(__('Show'));
        return (wf_Form('', 'GET', $inputs, 'glamour') . wf_CleanDiv());
    }

    /**
     * Экран тарифов ОСББ: действующие ставки, история, форма добавления
     *
     * @param int $agentId
     *
     * @return string
     */
    public function renderRates($agentId) {
        $agentId = intval($agentId);
        if (!isset($this->agents[$agentId])) {
            $agentIds = array_keys($this->agents);
            $agentId = (!empty($agentIds)) ? $agentIds[0] : 0;
        }
        $result = $this->renderAgentPicker('rates', $agentId);
        if (empty($agentId)) {
            return ($result);
        }
        $scopes = $this->scopeNames();
        $rates = $this->getRates($agentId);
        $today = date('Y-m-d');
        $canEdit = cfr(self::RIGHT_RATES);

        // действующие сегодня ставки: для каждой категории — для первого этажа и для остальных
        $result .= wf_tag('h3') . __('Rates in effect today') . wf_tag('h3', true);
        $cells = wf_TableCell(__('Category')) . wf_TableCell(__('First floor and below') . ', ' . __('per sq.m'))
                . wf_TableCell(__('Second floor and above') . ', ' . __('per sq.m'));
        $rows = wf_TableRow($cells, 'row1');
        foreach ($this->categories as $categoryId => $category) {
            if (!$category['active']) {
                continue;
            }
            $first = $this->findRate($rates, $categoryId, 1, $today);
            $upper = $this->findRate($rates, $categoryId, 2, $today);
            $cells = wf_TableCell($this->h($category['name']));
            $cells .= wf_TableCell(empty($first) ? '—' : $this->h(self::rateStr($first['rate'])) . ' (' . __('from') . ' ' . substr($first['date_from'], 0, 7) . ')');
            $cells .= wf_TableCell(empty($upper) ? '—' : $this->h(self::rateStr($upper['rate'])) . ' (' . __('from') . ' ' . substr($upper['date_from'], 0, 7) . ')');
            $rows .= wf_TableRow($cells, 'row5');
        }
        $result .= wf_TableBody($rows, '100%', '0', '');

        if ($canEdit) {
            $result .= wf_tag('h3') . __('Set rate') . wf_tag('h3', true);
            $inputs = wf_HiddenInput('osbbaddrate', 'true');
            $inputs .= wf_Selector('category_id', $this->categoriesSelector(), __('Category'), '', true);
            $inputs .= wf_Selector('scope', $scopes, __('Floors'), self::SCOPE_ALL, true);
            $inputs .= wf_TextInput('rate', __('Rate') . ', ' . __('per sq.m'), '', true, 8);
            $inputs .= wf_TextInput('month', __('In effect from month') . ' (' . __('YYYY-MM') . ')', date('Y-m'), true, 8);
            $inputs .= wf_Submit(__('Save'));
            $result .= wf_Form(self::URL_ME . '&action=rates&agentid=' . $agentId, 'POST', $inputs, 'glamour');
            $result .= wf_CleanDiv();
        }

        $result .= wf_tag('h3') . __('Rates history') . wf_tag('h3', true);
        if (empty($rates)) {
            $result .= $this->messages->getStyledMessage(__('No rates set yet'), 'warning');
        } else {
            $cells = wf_TableCell(__('In effect from month')) . wf_TableCell(__('Category')) . wf_TableCell(__('Floors'))
                    . wf_TableCell(__('Rate') . ', ' . __('per sq.m')) . wf_TableCell(__('Actions'));
            $rows = wf_TableRow($cells, 'row1');
            foreach ($rates as $each) {
                $cells = wf_TableCell(substr($each['date_from'], 0, 7));
                $cells .= wf_TableCell($this->h(isset($this->categories[$each['category_id']]) ? $this->categories[$each['category_id']]['name'] : $each['category_id']));
                $cells .= wf_TableCell($scopes[$this->rateScope($each)]);
                $cells .= wf_TableCell($this->h(self::rateStr($each['rate'])));
                $actions = '';
                if ($canEdit) {
                    $actions = wf_JSAlert(self::URL_ME . '&action=rates&agentid=' . $agentId . '&deleterate=' . $each['id'], web_delete_icon(), $this->messages->getDeleteAlert());
                }
                $cells .= wf_TableCell($actions);
                $rows .= wf_TableRow($cells, 'row5');
            }
            $result .= wf_TableBody($rows, '100%', '0', '');
        }
        return ($result);
    }

    /**
     * Названия статусов периода
     *
     * @return array
     */
    protected function statusNames() {
        return (array('open' => __('Not charged'), 'charged' => __('Charged'), 'closed' => __('Closed')));
    }

    /**
     * Экран начисления: расчёт за выбранный месяц, запуск, список периодов
     *
     * @param int $agentId
     * @param string $period
     *
     * @return string
     */
    public function renderChargeScreen($agentId, $period) {
        $agentId = intval($agentId);
        if (!isset($this->agents[$agentId])) {
            $agentIds = array_keys($this->agents);
            $agentId = (!empty($agentIds)) ? $agentIds[0] : 0;
        }
        if (!self::isPeriod($period)) {
            $period = self::lastChargeablePeriod();
        }
        $picker = wf_TextInput('period', __('Month') . ' (' . __('YYYY-MM') . ')', $period, false, 8) . ' ';
        $result = $this->renderAgentPicker('charge', $agentId, $picker);
        if (empty($agentId)) {
            return ($result);
        }
        $canCharge = cfr(self::RIGHT_CHARGE);
        $statuses = $this->statusNames();
        $periodRow = $this->getPeriod($agentId, $period);
        $status = empty($periodRow) ? 'open' : $periodRow['status'];
        $baseUrl = self::URL_ME . '&action=charge&agentid=' . $agentId . '&period=' . $period;
        $allAddress = zb_AddressGetFulladdresslist();

        $result .= wf_tag('h3') . $this->h($this->agents[$agentId]['contrname']) . ', ' . $period . ': ' . $statuses[$status] . wf_tag('h3', true);

        if ($status == 'open') {
            if (!self::isChargeablePeriod($period)) {
                $result .= $this->messages->getStyledMessage(__('Only finished months can be charged'), 'warning');
            }
            $preview = $this->buildPreview($agentId, $period);
            if (empty($preview['lines'])) {
                $result .= $this->messages->getStyledMessage(__('No premises to charge in this month'), 'info');
            } else {
                $cells = wf_TableCell(__('Account')) . wf_TableCell(__('Address')) . wf_TableCell(__('Category')) . wf_TableCell(__('Floor'))
                        . wf_TableCell(__('Area') . ', ' . __('sq.m')) . wf_TableCell(__('Rate')) . wf_TableCell(__('Amount'));
                $rows = wf_TableRow($cells, 'row1');
                foreach ($preview['lines'] as $line) {
                    $cells = wf_TableCell(wf_Link(self::URL_ME . '&username=' . $line['login'], $this->h($this->accountOf($line['login']))));
                    $cells .= wf_TableCell($this->h(isset($allAddress[$line['login']]) ? $allAddress[$line['login']] : ''));
                    $cells .= wf_TableCell($this->h(isset($this->categories[$line['category_id']]) ? $this->categories[$line['category_id']]['name'] : ''));
                    $cells .= wf_TableCell($this->h($line['floor']));
                    $cells .= wf_TableCell($this->h($line['area']));
                    if ($line['error'] !== '') {
                        $cells .= wf_TableCell(wf_tag('span', false, '', 'style="color:#b00000;"') . $this->h($line['error']) . wf_tag('span', true), '', '', '', 2);
                    } else {
                        $cells .= wf_TableCell($this->h(self::rateStr($line['rate'])));
                        $cells .= wf_TableCell(self::centsToStr($line['cents']));
                    }
                    $rows .= wf_TableRow($cells, 'row5');
                }
                $result .= wf_TableBody($rows, '100%', '0', 'sortable');
                $result .= wf_tag('b') . __('Total to charge') . ': ' . self::centsToStr($preview['totalCents']) . ', ' . __('Premises') . ': '
                        . (sizeof($preview['lines']) - $preview['errors']) . wf_tag('b', true) . wf_delimiter(0);
                if ($preview['errors'] > 0) {
                    $result .= $this->messages->getStyledMessage(__('Premises with errors will not be charged') . ': ' . $preview['errors'], 'warning');
                }
                if ($canCharge and self::isChargeablePeriod($period)) {
                    $inputs = wf_HiddenInput('osbbcharge', 'true') . wf_Submit(__('Charge this month'));
                    $result .= wf_Form($baseUrl, 'POST', $inputs, 'glamour') . wf_CleanDiv();
                }
            }
        } else {
            $rows = simple_queryall("SELECT * FROM `" . self::TABLE_CHARGES . "` WHERE `agentid`=" . $this->q($agentId) . " AND `period`=" . $this->q($period) . " ORDER BY `id`");
            $totalCents = 0;
            $cells = wf_TableCell(__('Account')) . wf_TableCell(__('Address')) . wf_TableCell(__('Type')) . wf_TableCell(__('Area') . ', ' . __('sq.m'))
                    . wf_TableCell(__('Rate')) . wf_TableCell(__('Amount')) . wf_TableCell(__('Notes'));
            $tableRows = wf_TableRow($cells, 'row1');
            $types = $this->typeNames();
            if (!empty($rows)) {
                foreach ($rows as $each) {
                    $totalCents += self::parseMoneyCents($each['amount']);
                    $cells = wf_TableCell(wf_Link(self::URL_ME . '&username=' . $each['login'], $this->h($this->accountOf($each['login']))));
                    $cells .= wf_TableCell($this->h(isset($allAddress[$each['login']]) ? $allAddress[$each['login']] : ''));
                    $cells .= wf_TableCell($types[$each['type']]);
                    $cells .= wf_TableCell($this->h($each['base']));
                    $cells .= wf_TableCell($this->h(self::rateStr($each['rate'])));
                    $cells .= wf_TableCell($this->h($each['amount']));
                    $cells .= wf_TableCell($this->h($each['note']));
                    $tableRows .= wf_TableRow($cells, 'row5');
                }
            }
            $result .= wf_TableBody($tableRows, '100%', '0', 'sortable');
            $result .= wf_tag('b') . __('Total charged') . ': ' . self::centsToStr($totalCents) . wf_tag('b', true) . wf_delimiter(0);
            if ($status == 'charged') {
                $missing = $this->getMissingLines($agentId, $period);
                if (!empty($missing)) {
                    $missingList = '';
                    $chargeable = 0;
                    foreach ($missing as $line) {
                        $missingList .= wf_Link(self::URL_ME . '&username=' . $line['login'], $this->h($this->accountOf($line['login']))) . ' — '
                                . (($line['error'] !== '') ? $this->h($line['error']) : self::centsToStr($line['cents'])) . wf_tag('br');
                        if ($line['error'] === '') {
                            $chargeable++;
                        }
                    }
                    $result .= $this->messages->getStyledMessage(__('Premises not charged in this month') . ': ' . sizeof($missing), 'warning');
                    $result .= $missingList;
                    if ($canCharge and $chargeable > 0) {
                        $inputs = wf_HiddenInput('osbbcharge', 'true') . wf_Submit(__('Charge the rest') . ': ' . $chargeable);
                        $result .= wf_Form($baseUrl, 'POST', $inputs, 'glamour') . wf_CleanDiv();
                    }
                }
            }
            if ($canCharge and $status == 'charged') {
                $result .= wf_JSAlert($baseUrl . '&closeperiod=true', wf_img('skins/icon_lock.png') . ' ' . __('Close month'), __('Closed month cannot be cancelled. Continue?'), '', 'ubButton') . ' ';
                $result .= wf_JSAlert($baseUrl . '&cancelperiod=true', wf_img('skins/icon_del.gif') . ' ' . __('Cancel charge'), __('All charges of this month will be reversed. Continue?'), '', 'ubButton');
                $result .= wf_delimiter(0);
            }
        }

        // список периодов
        $periods = $this->getPeriods($agentId);
        if (!empty($periods)) {
            $result .= wf_tag('h3') . __('Months') . wf_tag('h3', true);
            $cells = wf_TableCell(__('Month')) . wf_TableCell(__('Status')) . wf_TableCell(__('Date')) . wf_TableCell(__('Admin'));
            $rows = wf_TableRow($cells, 'row1');
            foreach ($periods as $each) {
                $cells = wf_TableCell(wf_Link(self::URL_ME . '&action=charge&agentid=' . $agentId . '&period=' . $each['period'], $each['period']));
                $cells .= wf_TableCell($statuses[$each['status']]);
                $cells .= wf_TableCell($this->h($each['charged_at']));
                $cells .= wf_TableCell($this->h($each['admin']));
                $rows .= wf_TableRow($cells, 'row5');
            }
            $result .= wf_TableBody($rows, '100%', '0', '');
        }
        return ($result);
    }

    /**
     * Названия типов начислений
     *
     * @return array
     */
    protected function typeNames() {
        return (array(
            'regular' => __('Monthly charge'),
            'recalc' => __('Recalculation'),
            'manual' => __('Manual charge'),
            'opening' => __('Opening balance'),
        ));
    }

    /**
     * История начислений и платежей лицевого счёта с формой ручной операции
     *
     * @param string $login
     *
     * @return string
     */
    public function renderLedger($login) {
        $premise = $this->getPremise($login);
        if (empty($premise)) {
            return ('');
        }
        $result = '';
        $types = $this->typeNames();

        $result .= wf_tag('h3') . __('Charges') . wf_tag('h3', true);
        $charges = $this->getCharges($login);
        if (empty($charges)) {
            $result .= $this->messages->getStyledMessage(__('No charges yet'), 'info');
        } else {
            $totalCents = 0;
            $cells = wf_TableCell(__('Month')) . wf_TableCell(__('Type')) . wf_TableCell(__('Area') . ', ' . __('sq.m')) . wf_TableCell(__('Rate'))
                    . wf_TableCell(__('Amount')) . wf_TableCell(__('Notes')) . wf_TableCell(__('Date')) . wf_TableCell(__('Admin'));
            $rows = wf_TableRow($cells, 'row1');
            foreach ($charges as $each) {
                $totalCents += self::parseMoneyCents($each['amount']);
                $cells = wf_TableCell($each['period']);
                $cells .= wf_TableCell($types[$each['type']]);
                $cells .= wf_TableCell($this->h($each['base']));
                $cells .= wf_TableCell($this->h(self::rateStr($each['rate'])));
                $cells .= wf_TableCell($this->h($each['amount']));
                $cells .= wf_TableCell($this->h($each['note']));
                $cells .= wf_TableCell($this->h($each['created']));
                $cells .= wf_TableCell($this->h($each['admin']));
                $rows .= wf_TableRow($cells, 'row5');
            }
            $result .= wf_TableBody($rows, '100%', '0', '');
            $result .= wf_tag('b') . __('Total charged') . ': ' . self::centsToStr($totalCents) . wf_tag('b', true);
        }

        if (cfr(self::RIGHT_CHARGE)) {
            $result .= wf_tag('h3') . __('Recalculation or manual charge') . wf_tag('h3', true);
            $inputs = wf_HiddenInput('osbbmanual', 'true');
            $inputs .= wf_Selector('type', array('recalc' => $types['recalc'], 'manual' => $types['manual']), __('Type'), 'recalc', true);
            $inputs .= wf_TextInput('period', __('Month') . ' (' . __('YYYY-MM') . ')', self::lastChargeablePeriod(), true, 8);
            $inputs .= wf_TextInput('amount', __('Amount') . ' (' . __('negative reduces the debt') . ')', '', true, 10);
            $inputs .= wf_TextInput('note', __('Notes'), '', true, 40);
            $inputs .= wf_Submit(__('Save'));
            $result .= wf_Form(self::URL_ME . '&username=' . $login, 'POST', $inputs, 'glamour');
            $result .= wf_CleanDiv();
        }

        $result .= wf_tag('h3') . __('Payments') . wf_tag('h3', true);
        $payments = simple_queryall("SELECT * FROM `payments` WHERE `login`=" . $this->q($login) . " ORDER BY `id` DESC");
        if (empty($payments)) {
            $result .= $this->messages->getStyledMessage(__('No payments yet'), 'info');
        } else {
            $paidCents = 0;
            $cells = wf_TableCell(__('Date')) . wf_TableCell(__('Amount')) . wf_TableCell(__('Notes')) . wf_TableCell(__('Admin'));
            $rows = wf_TableRow($cells, 'row1');
            foreach ($payments as $each) {
                $cents = self::parseMoneyCents($each['summ']);
                $paidCents += ($cents === false) ? 0 : $cents;
                $cells = wf_TableCell($this->h($each['date']));
                $cells .= wf_TableCell($this->h($each['summ']));
                $minutesLeft = $this->paymentNoteMinutesLeft($each);
                if ($minutesLeft > 0) {
                    // комментарий можно исправить в течение часа после зачисления
                    $parts = self::splitPaymentNote($each['note']);
                    $inputs = wf_HiddenInput('osbbpaymentnote', $each['id']);
                    if ($parts['bankrow'] == 0) {
                        // сумму можно исправить только у платежа, внесённого вручную: у платежа по выписке она взята из банка
                        $inputs .= wf_TextInput('summ', __('Amount'), $each['summ'], false, 8) . ' ';
                    }
                    $inputs .= wf_TextInput('comment', '', $parts['comment'], false, 40);
                    $inputs .= wf_Submit(__('Save'));
                    $noteCell = (($parts['prefix'] !== '') ? $this->h($parts['prefix']) . wf_tag('br') : '')
                            . wf_Form(self::URL_ME . '&username=' . $login, 'POST', $inputs, '')
                            . (($parts['bankrow'] == 0) ? __('Amount and comment can be edited for another') : __('Comment can be edited for another'))
                            . ' ' . $minutesLeft . ' ' . __('min');
                    $cells .= wf_TableCell($noteCell);
                } else {
                    $cells .= wf_TableCell($this->h($each['note']));
                }
                $cells .= wf_TableCell($this->h($each['admin']));
                $rows .= wf_TableRow($cells, 'row5');
            }
            $result .= wf_TableBody($rows, '100%', '0', '');
            $result .= wf_tag('b') . __('Total paid') . ': ' . self::centsToStr($paidCents) . wf_tag('b', true);
        }
        return ($result);
    }

    /**
     * Сколько секунд после зачисления платежа можно исправлять его комментарий
     */
    const PAYMENT_NOTE_EDIT_SECONDS = 3600;

    /**
     * Наибольшая длина комментария платежа
     */
    const PAYMENT_COMMENT_MAX = 120;

    /**
     * Делит примечание платежа на служебную часть и комментарий оператора.
     * Служебная часть есть у платежей, зачисленных по банковской выписке: «OSBB BANK:<операция> <№ документа>».
     * Примечания платёжных систем и самого Ubilling («OP:…», «BALANCESET:…», «MOCK:…») не редактируются.
     *
     * @param string $note
     *
     * @return array array('prefix' => string, 'comment' => string, 'editable' => bool, 'bankrow' => int)
     */
    public static function splitPaymentNote($note) {
        $note = (string) $note;
        if (preg_match('/^(OSBB BANK:(\d+) \S*)(?: (.*))?$/su', $note, $m)) {
            return (array('prefix' => $m[1], 'comment' => isset($m[3]) ? $m[3] : '', 'editable' => true, 'bankrow' => intval($m[2])));
        }
        if (preg_match('/^[A-Z][A-Z0-9_ ]{1,20}[:#]/', $note)) {
            return (array('prefix' => $note, 'comment' => '', 'editable' => false, 'bankrow' => 0));
        }
        return (array('prefix' => '', 'comment' => $note, 'editable' => true, 'bankrow' => 0));
    }

    /**
     * Сколько минут ещё можно исправлять комментарий платежа. 0 — нельзя.
     * Срок считается от момента зачисления: у платежей по выписке дата платежа — это дата банковской
     * операции, поэтому для них берётся время зачисления операции.
     *
     * @param array $payment строка таблицы payments
     *
     * @return int
     */
    public function paymentNoteMinutesLeft($payment) {
        if (!cfr('OSBBBANK') and ! cfr('OSBBEDIT')) {
            return (0);
        }
        $parts = self::splitPaymentNote($payment['note']);
        if (!$parts['editable']) {
            return (0);
        }
        $created = $payment['date'];
        if ($parts['bankrow'] > 0) {
            $row = simple_query("SELECT `posted_at` FROM `osbb_bank_rows` WHERE `id`=" . $this->q($parts['bankrow']));
            if (empty($row) or empty($row['posted_at'])) {
                return (0);
            }
            $created = $row['posted_at'];
        }
        $left = self::PAYMENT_NOTE_EDIT_SECONDS - (time() - strtotime($created));
        if ($left <= 0 or $left > self::PAYMENT_NOTE_EDIT_SECONDS) {
            return (0);
        }
        return ((int) ceil($left / 60));
    }

    /**
     * Исправляет комментарий платежа, пока не истёк срок
     *
     * @param int $paymentId
     * @param string $comment
     * @param string $login если задан, платёж должен принадлежать этому счёту
     *
     * @return string текст ошибки или пустая строка
     */
    public function updatePaymentNote($paymentId, $comment, $login = '') {
        $payment = simple_query("SELECT * FROM `payments` WHERE `id`=" . $this->q(intval($paymentId)));
        if (empty($payment) or ( $login !== '' and $payment['login'] !== $login)) {
            return (__('Payment not found'));
        }
        if ($this->paymentNoteMinutesLeft($payment) <= 0) {
            return (__('The comment can be edited only within one hour after posting the payment'));
        }
        $parts = self::splitPaymentNote($payment['note']);
        $comment = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $comment)), 0, self::PAYMENT_COMMENT_MAX, 'UTF-8');
        $newNote = trim($parts['prefix'] . ' ' . $comment);
        if ($newNote === (string) $payment['note']) {
            return ('');
        }
        nr_query("UPDATE `payments` SET `note`=" . $this->q($newNote) . " WHERE `id`=" . $this->q(intval($paymentId)));
        log_register('OSBB PAYMENT NOTE CHANGE (' . $payment['login'] . ') PAYMENT [' . intval($paymentId) . '] FROM `' . $parts['comment'] . '` TO `' . $comment . '`');
        return ('');
    }

    /**
     * Исправляет сумму платежа, внесённого вручную, пока не истёк срок.
     * Баланс счёта меняется на разницу между новой и прежней суммой; новая запись о платеже не создаётся.
     * Сумму платежа по банковской выписке изменить нельзя: она взята из выписки.
     *
     * @param int $paymentId
     * @param string $sumRaw
     * @param string $login платёж должен принадлежать этому счёту
     *
     * @return string текст ошибки или пустая строка
     */
    public function updatePaymentSum($paymentId, $sumRaw, $login) {
        global $billing;
        $payment = simple_query("SELECT * FROM `payments` WHERE `id`=" . $this->q(intval($paymentId)));
        if (empty($payment) or $payment['login'] !== $login) {
            return (__('Payment not found'));
        }
        $parts = self::splitPaymentNote($payment['note']);
        if ($parts['bankrow'] > 0) {
            return (__('The amount of a bank statement payment cannot be changed'));
        }
        if ($this->paymentNoteMinutesLeft($payment) <= 0) {
            return (__('The payment can be edited only within one hour after posting'));
        }
        $newCents = self::parseMoneyCents($sumRaw);
        if ($newCents === false or $newCents <= 0) {
            return (__('Payment amount must be a positive number, for example 350.50'));
        }
        $oldCents = self::parseMoneyCents($payment['summ']);
        if ($oldCents === false or $oldCents <= 0) {
            return (__('The amount of this payment cannot be changed'));
        }
        if ($newCents == $oldCents) {
            return ('');
        }
        // сначала отмечаем новую сумму в записи платежа: повторная отправка формы не изменит баланс дважды
        nr_query("UPDATE `payments` SET `summ`=" . $this->q(self::centsToStr($newCents)) . " WHERE `id`=" . $this->q(intval($paymentId))
                . " AND `summ`=" . $this->q($payment['summ']));
        $check = simple_query("SELECT `summ` FROM `payments` WHERE `id`=" . $this->q(intval($paymentId)));
        if (empty($check) or self::parseMoneyCents($check['summ']) !== $newCents) {
            return (__('The amount of this payment cannot be changed'));
        }
        $billing->addcash($login, self::centsToStr($newCents - $oldCents));
        log_register('OSBB PAYMENT SUM CHANGE (' . $login . ') PAYMENT [' . intval($paymentId) . '] FROM `' . self::centsToStr($oldCents) . '` TO `' . self::centsToStr($newCents) . '`');
        return ('');
    }
}
