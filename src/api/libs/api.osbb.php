<?php

/**
 * Модуль «ОСББ»: учёт помещений (квартиры, коммерческие помещения, кладовки),
 * их категорий и собственников поверх абонентов Ubilling.
 *
 * Одно помещение — один абонент Ubilling (один лицевой счёт с одним балансом).
 * ОСББ — контрагент из штатного справочника контрагентов.
 */
class Osbb {

    /**
     * Адрес модуля
     */
    const URL_ME = '?module=osbb';
    const URL_PROFILE = '?module=userprofile&username=';

    /**
     * Таблицы модуля
     */
    const TABLE_CATEGORIES = 'osbb_categories';
    const TABLE_PREMISES = 'osbb_premises';
    const TABLE_OWNERS = 'osbb_owners';

    /**
     * Права доступа
     */
    const RIGHT_VIEW = 'OSBB';
    const RIGHT_EDIT = 'OSBBEDIT';

    /**
     * Префикс логинов лицевых счетов: ls000001, ls000002, ...
     */
    const LOGIN_PREFIX = 'ls';
    const LOGIN_DIGITS = 6;

    /**
     * Предельная длина номера лицевого счёта, которую вмещает таблица
     */
    const ACCOUNT_HARD_MAX = 20;

    /**
     * Наибольшая длина номера помещения в адресе Ubilling
     */
    const APT_MAX_LEN = 5;

    /**
     * Начало кода категорий-кладовок: для них этаж можно не указывать
     */
    const CODE_STORAGE = 'storage';

    /**
     * Код категории «договор с фиксированной ежемесячной суммой»: площадь не нужна, сумма задаётся у самого счёта
     */
    const CODE_CONTRACT = 'contract';

    /**
     * Настройки из alter.ini
     *
     * @var array
     */
    protected $altCfg = array();

    /**
     * ID услуги (сети) Ubilling, из которой помещениям выдаются служебные IP
     *
     * @var int
     */
    protected $serviceId = 0;

    /**
     * Имя тарифа Stargazer с нулевой абонплатой, назначаемого помещениям
     *
     * @var string
     */
    protected $tariffName = '';

    /**
     * Наименьшая и наибольшая длина номера лицевого счёта, цифр.
     * Задаются опциями OSBB_ACCOUNT_MIN_LENGTH и OSBB_ACCOUNT_MAX_LENGTH.
     *
     * @var int
     */
    protected $accountMinLength = 4;
    protected $accountMaxLength = 12;

    /**
     * Категории помещений: id => строка таблицы
     *
     * @var array
     */
    protected $categories = array();

    /**
     * ОСББ (контрагенты): id => строка таблицы
     *
     * @var array
     */
    protected $agents = array();

    /**
     * Помощник оформления сообщений
     *
     * @var object
     */
    protected $messages = '';

    public function __construct() {
        global $ubillingConfig;
        $this->altCfg = $ubillingConfig->getAlter();
        $this->serviceId = (isset($this->altCfg['OSBB_SERVICE_ID'])) ? intval($this->altCfg['OSBB_SERVICE_ID']) : 0;
        $this->tariffName = (isset($this->altCfg['OSBB_TARIFF'])) ? trim($this->altCfg['OSBB_TARIFF']) : '';
        if (isset($this->altCfg['OSBB_ACCOUNT_MIN_LENGTH']) and intval($this->altCfg['OSBB_ACCOUNT_MIN_LENGTH']) > 0) {
            $this->accountMinLength = min(self::ACCOUNT_HARD_MAX, intval($this->altCfg['OSBB_ACCOUNT_MIN_LENGTH']));
        }
        if (isset($this->altCfg['OSBB_ACCOUNT_MAX_LENGTH']) and intval($this->altCfg['OSBB_ACCOUNT_MAX_LENGTH']) > 0) {
            $this->accountMaxLength = min(self::ACCOUNT_HARD_MAX, intval($this->altCfg['OSBB_ACCOUNT_MAX_LENGTH']));
        }
        if ($this->accountMaxLength < $this->accountMinLength) {
            $this->accountMaxLength = $this->accountMinLength;
        }
        $this->messages = new UbillingMessageHelper();
        $this->loadCategories();
        $this->loadAgents();
    }

    // ---------------------------------------------------------------
    // Вспомогательные методы
    // ---------------------------------------------------------------

    /**
     * Экранирует значение для SQL и берёт его в кавычки. NULL остаётся NULL.
     *
     * @param mixed $value
     *
     * @return string
     */
    protected function q($value) {
        if (is_null($value)) {
            return ('NULL');
        }
        return ("'" . mysql_real_escape_string($value) . "'");
    }

    /**
     * Экранирует строку для вывода в HTML
     *
     * @param string $value
     *
     * @return string
     */
    protected function h($value) {
        return (htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'));
    }

    /**
     * Приводит площадь к числу с двумя знаками. Принимает и запятую, и точку.
     *
     * @param string $raw
     *
     * @return float|false
     */
    public static function parseArea($raw) {
        $raw = str_replace(array(' ', ','), array('', '.'), trim((string) $raw));
        if ($raw === '' or ! preg_match('/^\d{1,6}(\.\d{1,2})?$/', $raw)) {
            return (false);
        }
        return (round((float) $raw, 2));
    }

    /**
     * Приводит этаж к целому числу. Подвал — 0.
     *
     * @param string $raw
     *
     * @return int|null|false null для пустого значения, false для неверного
     */
    public static function parseFloor($raw) {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return (null);
        }
        if (!preg_match('/^-?\d{1,3}$/', $raw)) {
            return (false);
        }
        return ((int) $raw);
    }

    /**
     * Проверяет дату в формате ГГГГ-ММ-ДД
     *
     * @param string $date
     *
     * @return bool
     */
    public static function isDate($date) {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', (string) $date, $m)) {
            return (false);
        }
        return (checkdate((int) $m[2], (int) $m[3], (int) $m[1]));
    }

    protected function loadCategories() {
        $this->categories = array();
        $all = simple_queryall("SELECT * FROM `" . self::TABLE_CATEGORIES . "` ORDER BY `id`");
        if (!empty($all)) {
            foreach ($all as $each) {
                $this->categories[$each['id']] = $each;
            }
        }
    }

    protected function loadAgents() {
        $this->agents = array();
        $all = simple_queryall("SELECT * FROM `contrahens` ORDER BY `id`");
        if (!empty($all)) {
            foreach ($all as $each) {
                $this->agents[$each['id']] = $each;
            }
        }
    }

    /**
     * Номер лицевого счёта помещения для показа; если номер не задан — логин
     *
     * @param array $premise
     *
     * @return string
     */
    public static function accountLabel($premise) {
        return ((isset($premise['account']) and $premise['account'] !== '' and ! is_null($premise['account'])) ? $premise['account'] : $premise['login']);
    }

    /**
     * Номера лицевых счетов по логинам, загружаются при первом обращении
     *
     * @var array|null
     */
    protected $accountsByLogin = null;

    /**
     * Возвращает номер лицевого счёта по логину; если номер не задан — логин
     *
     * @param string $login
     *
     * @return string
     */
    public function accountOf($login) {
        if (is_null($this->accountsByLogin)) {
            $this->accountsByLogin = array();
            $all = simple_queryall("SELECT `login`,`account` FROM `" . self::TABLE_PREMISES . "`");
            if (!empty($all)) {
                foreach ($all as $each) {
                    $this->accountsByLogin[$each['login']] = $each['account'];
                }
            }
        }
        return ((isset($this->accountsByLogin[$login]) and $this->accountsByLogin[$login] !== '' and ! is_null($this->accountsByLogin[$login])) ? $this->accountsByLogin[$login] : $login);
    }

    /**
     * Журнал запросов платёжного модуля банка, новые первыми
     *
     * @param int $limit
     *
     * @return string
     */
    public function renderPayLog($limit = 300) {
        $rows = simple_queryall("SELECT * FROM `osbb_paylog` ORDER BY `id` DESC LIMIT " . intval($limit));
        if (empty($rows)) {
            return ($this->messages->getStyledMessage(__('No bank requests yet'), 'info'));
        }
        $cells = wf_TableCell(__('Date')) . wf_TableCell(__('IP')) . wf_TableCell(__('OSBB')) . wf_TableCell(__('Request'))
                . wf_TableCell(__('Account')) . wf_TableCell(__('Amount')) . wf_TableCell(__('Result'));
        $tableRows = wf_TableRow($cells, 'row1');
        foreach ($rows as $each) {
            $agentName = isset($this->agents[$each['agentid']]) ? $this->agents[$each['agentid']]['contrname'] : $each['agentid'];
            $cells = wf_TableCell($this->h($each['date'])) . wf_TableCell($this->h($each['ip'])) . wf_TableCell($this->h($agentName))
                    . wf_TableCell($this->h($each['action'])) . wf_TableCell($this->h($each['account'])) . wf_TableCell($this->h($each['amount']))
                    . wf_TableCell($this->h($each['result']));
            $tableRows .= wf_TableRow($cells, (strpos($each['result'], 'denied') === 0) ? 'row3' : 'row5');
        }
        return (wf_TableBody($tableRows, '100%', '0', 'sortable'));
    }

    /**
     * Возвращает все категории
     *
     * @return array
     */
    public function getCategories() {
        return ($this->categories);
    }

    /**
     * Возвращает все ОСББ
     *
     * @return array
     */
    public function getAgents() {
        return ($this->agents);
    }

    /**
     * Проверяет настройки модуля. Возвращает список проблем, пустой если всё в порядке.
     *
     * @return array
     */
    public function checkSetup() {
        $problems = array();
        if (empty($this->serviceId)) {
            $problems[] = __('Option OSBB_SERVICE_ID is not set in alter.ini');
        } else {
            $service = simple_query("SELECT `id` FROM `services` WHERE `id`=" . $this->q($this->serviceId));
            if (empty($service)) {
                $problems[] = __('Service from OSBB_SERVICE_ID does not exist');
            }
        }
        if (empty($this->tariffName)) {
            $problems[] = __('Option OSBB_TARIFF is not set in alter.ini');
        } else {
            $tariff = simple_query("SELECT `name` FROM `tariffs` WHERE `name`=" . $this->q($this->tariffName));
            if (empty($tariff)) {
                $problems[] = __('Tariff from OSBB_TARIFF does not exist');
            }
        }
        if (empty($this->agents)) {
            $problems[] = __('No contragents found, create at least one OSBB as contragent');
        }
        if (empty($this->categories)) {
            $problems[] = __('No premise categories found');
        }
        return ($problems);
    }

    // ---------------------------------------------------------------
    // Категории
    // ---------------------------------------------------------------

    /**
     * Создаёт категорию. Возвращает текст ошибки или пустую строку.
     *
     * @param string $code
     * @param string $name
     * @param string $serviceName
     *
     * @return string
     */
    public function createCategory($code, $name, $serviceName) {
        $code = strtolower(trim((string) $code));
        $name = trim((string) $name);
        $serviceName = trim((string) $serviceName);
        if (!preg_match('/^[a-z][a-z0-9_]{1,19}$/', $code)) {
            return (__('Category code must be 2-20 latin letters, digits or underscores'));
        }
        if ($name === '' or $serviceName === '') {
            return (__('Category name and service name are required'));
        }
        foreach ($this->categories as $each) {
            if ($each['code'] == $code) {
                return (__('Category with this code already exists'));
            }
        }
        nr_query("INSERT INTO `" . self::TABLE_CATEGORIES . "` (`code`,`name`,`service_name`,`active`) VALUES ("
                . $this->q($code) . "," . $this->q($name) . "," . $this->q($serviceName) . ",1)");
        log_register('OSBB CATEGORY CREATE `' . $code . '`');
        $this->loadCategories();
        return ('');
    }

    /**
     * Изменяет категорию. Код категории не меняется.
     *
     * @param int $id
     * @param string $name
     * @param string $serviceName
     * @param int $active
     *
     * @return string
     */
    public function updateCategory($id, $name, $serviceName, $active) {
        $id = intval($id);
        $name = trim((string) $name);
        $serviceName = trim((string) $serviceName);
        if (!isset($this->categories[$id])) {
            return (__('Category not found'));
        }
        if ($name === '' or $serviceName === '') {
            return (__('Category name and service name are required'));
        }
        $active = ($active) ? 1 : 0;
        nr_query("UPDATE `" . self::TABLE_CATEGORIES . "` SET `name`=" . $this->q($name) . ", `service_name`=" . $this->q($serviceName)
                . ", `active`=" . $this->q($active) . " WHERE `id`=" . $this->q($id));
        log_register('OSBB CATEGORY CHANGE [' . $id . ']');
        $this->loadCategories();
        return ('');
    }

    // ---------------------------------------------------------------
    // Помещения: чтение
    // ---------------------------------------------------------------

    /**
     * Возвращает помещение по логину или пустой массив
     *
     * @param string $login
     *
     * @return array
     */
    public function getPremise($login) {
        $result = simple_query("SELECT * FROM `" . self::TABLE_PREMISES . "` WHERE `login`=" . $this->q($login));
        return (empty($result) ? array() : $result);
    }

    /**
     * Возвращает помещения, при необходимости только одного ОСББ и/или категории
     *
     * @param int $agentId
     * @param int $categoryId
     *
     * @return array login => строка
     */
    public function getPremises($agentId = 0, $categoryId = 0) {
        $where = array();
        if (!empty($agentId)) {
            $where[] = "`agentid`=" . $this->q(intval($agentId));
        }
        if (!empty($categoryId)) {
            $where[] = "`category_id`=" . $this->q(intval($categoryId));
        }
        $query = "SELECT * FROM `" . self::TABLE_PREMISES . "`";
        if (!empty($where)) {
            $query .= " WHERE " . implode(' AND ', $where);
        }
        $query .= " ORDER BY `id`";
        $result = array();
        $all = simple_queryall($query);
        if (!empty($all)) {
            foreach ($all as $each) {
                $result[$each['login']] = $each;
            }
        }
        return ($result);
    }

    /**
     * Возвращает помещения, связанные с данным: родительское и дочерние (кладовки)
     *
     * @param array $premise
     *
     * @return array login => строка
     */
    public function getRelatedPremises($premise) {
        $result = array();
        if (empty($premise)) {
            return ($result);
        }
        $rootLogin = (!empty($premise['parent_login'])) ? $premise['parent_login'] : $premise['login'];
        $all = simple_queryall("SELECT * FROM `" . self::TABLE_PREMISES . "` WHERE `login`=" . $this->q($rootLogin)
                . " OR `parent_login`=" . $this->q($rootLogin) . " ORDER BY `id`");
        if (!empty($all)) {
            foreach ($all as $each) {
                if ($each['login'] != $premise['login']) {
                    $result[$each['login']] = $each;
                }
            }
        }
        return ($result);
    }

    /**
     * Список домов для выбора: id => «Город, улица, дом»
     *
     * @return array
     */
    public function getBuildsList() {
        $result = array();
        $query = "SELECT `build`.`id`,`build`.`buildnum`,`street`.`streetname`,`city`.`cityname` FROM `build` "
                . "INNER JOIN `street` ON `build`.`streetid`=`street`.`id` "
                . "INNER JOIN `city` ON `street`.`cityid`=`city`.`id` "
                . "ORDER BY `city`.`cityname`,`street`.`streetname`,`build`.`buildnum`";
        $all = simple_queryall($query);
        if (!empty($all)) {
            foreach ($all as $each) {
                $result[$each['id']] = $each['cityname'] . ', ' . $each['streetname'] . ', ' . $each['buildnum'];
            }
        }
        return ($result);
    }

    /**
     * Возвращает город, улицу и дом по ID дома
     *
     * @param int $buildId
     *
     * @return array
     */
    protected function getBuildData($buildId) {
        $query = "SELECT `build`.`id` AS `buildid`,`street`.`id` AS `streetid`,`city`.`id` AS `cityid` FROM `build` "
                . "INNER JOIN `street` ON `build`.`streetid`=`street`.`id` "
                . "INNER JOIN `city` ON `street`.`cityid`=`city`.`id` "
                . "WHERE `build`.`id`=" . $this->q(intval($buildId));
        $result = simple_query($query);
        return (empty($result) ? array() : $result);
    }

    // ---------------------------------------------------------------
    // Помещения: регистрация
    // ---------------------------------------------------------------

    /**
     * Возвращает следующий свободный логин лицевого счёта
     *
     * @return string
     */
    protected function getNextLogin() {
        $busy = zb_AllBusyLogins();
        $max = 0;
        $pattern = '/^' . preg_quote(self::LOGIN_PREFIX, '/') . '(\d+)$/';
        foreach ($busy as $login => $whatever) {
            if (preg_match($pattern, $login, $m)) {
                $max = max($max, (int) $m[1]);
            }
        }
        do {
            $max++;
            $candidate = self::LOGIN_PREFIX . str_pad((string) $max, self::LOGIN_DIGITS, '0', STR_PAD_LEFT);
        } while (isset($busy[$candidate]));
        return ($candidate);
    }

    /**
     * Предлагает следующий свободный номер лицевого счёта для ОСББ:
     * наибольший существующий номер плюс один, той же длины.
     *
     * @param int $agentId
     *
     * @return string
     */
    public function proposeAccount($agentId) {
        $max = '0';
        $length = $this->accountMinLength;
        $all = simple_queryall("SELECT `account` FROM `" . self::TABLE_PREMISES . "` WHERE `agentid`=" . $this->q(intval($agentId)) . " AND `account` IS NOT NULL");
        $busy = array();
        if (!empty($all)) {
            foreach ($all as $each) {
                $busy[$each['account']] = true;
                if (!preg_match('/^\d+$/', $each['account'])) {
                    continue; // номера с буквами в автоматической нумерации не участвуют
                }
                $digits = ltrim($each['account'], '0');
                $digits = ($digits === '') ? '0' : $digits;
                if (strlen($digits) > strlen($max) or ( strlen($digits) == strlen($max) and strcmp($digits, $max) > 0)) {
                    $max = $digits;
                    $length = max($this->accountMinLength, strlen($each['account']));
                }
            }
        }
        // прибавление единицы к числу, записанному строкой: номер может быть длиннее целого числа PHP
        $next = $max;
        do {
            $i = strlen($next) - 1;
            while ($i >= 0 and $next[$i] == '9') {
                $next[$i] = '0';
                $i--;
            }
            if ($i >= 0) {
                $next[$i] = (string) (((int) $next[$i]) + 1);
            } else {
                $next = '1' . $next;
            }
            $candidate = str_pad($next, $length, '0', STR_PAD_LEFT);
        } while (isset($busy[$candidate]));
        return ($candidate);
    }

    /**
     * Подпись поля номера лицевого счёта с допустимой длиной
     *
     * @return string
     */
    protected function accountHint() {
        return (__('Account') . ' (' . __('letters and digits') . ': ' . $this->accountRange() . ')');
    }

    /**
     * Допустимая длина номера лицевого счёта текстом: «6» или «4–12»
     *
     * @return string
     */
    protected function accountRange() {
        return (($this->accountMinLength == $this->accountMaxLength) ? (string) $this->accountMinLength : $this->accountMinLength . '–' . $this->accountMaxLength);
    }

    /**
     * Проверяет данные помещения, общие для регистрации и редактирования.
     * Возвращает нормализованные данные и список ошибок.
     *
     * @param array $input
     *
     * @return array array('data' => array, 'errors' => array)
     */
    protected function validatePremiseData($input) {
        $errors = array();
        $data = array();

        $data['agentid'] = isset($input['agentid']) ? intval($input['agentid']) : 0;
        if (!isset($this->agents[$data['agentid']])) {
            $errors[] = __('OSBB is not selected');
        }

        $account = isset($input['account']) ? trim((string) $input['account']) : '';
        if ($account === '' and isset($this->agents[$data['agentid']])) {
            // пустое поле — номер выдаётся автоматически
            $account = $this->proposeAccount($data['agentid']);
        }
        if (!preg_match('/^[\p{L}\p{N}]{' . $this->accountMinLength . ',' . $this->accountMaxLength . '}$/u', $account)) {
            $errors[] = __('Account number must contain only letters and digits, allowed length') . ': ' . $this->accountRange();
        } elseif (isset($this->agents[$data['agentid']])) {
            $sameAccount = simple_query("SELECT `login` FROM `" . self::TABLE_PREMISES . "` WHERE `agentid`=" . $this->q($data['agentid'])
                    . " AND `account`=" . $this->q($account));
            if (!empty($sameAccount) and ( !isset($input['login']) or $sameAccount['login'] != $input['login'])) {
                $errors[] = __('This account number is already used in this OSBB, next free number is') . ' ' . $this->proposeAccount($data['agentid']);
            }
        }
        $data['account'] = $account;

        $data['category_id'] = isset($input['category_id']) ? intval($input['category_id']) : 0;
        $categoryCode = '';
        if (!isset($this->categories[$data['category_id']])) {
            $errors[] = __('Category is not selected');
        } else {
            $categoryCode = $this->categories[$data['category_id']]['code'];
        }

        $data['fixed_fee'] = 0;
        if ($categoryCode == self::CODE_CONTRACT) {
            // договор: площади нет, начисляется фиксированная сумма
            $area = 0;
            $fixedRaw = str_replace(array(' ', ','), array('', '.'), isset($input['fixed_fee']) ? trim((string) $input['fixed_fee']) : '');
            if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/', $fixedRaw) or (float) $fixedRaw <= 0) {
                $errors[] = __('Monthly sum of the contract must be a positive number, for example 500.00');
            } else {
                $data['fixed_fee'] = (float) $fixedRaw;
            }
        } else {
            $area = self::parseArea(isset($input['area']) ? $input['area'] : '');
            if ($area === false or $area <= 0) {
                $errors[] = __('Area must be a positive number, for example 54.3');
            }
        }
        $data['area'] = $area;

        $floor = self::parseFloor(isset($input['floor']) ? $input['floor'] : '');
        if ($floor === false) {
            $errors[] = __('Floor must be an integer, basement is 0');
        } elseif (is_null($floor)) {
            if (strpos($categoryCode, self::CODE_STORAGE) === 0 or $categoryCode == self::CODE_CONTRACT) {
                $floor = 0;
            } else {
                $errors[] = __('Floor is required, basement is 0');
            }
        }
        $data['floor'] = $floor;

        $data['date_from'] = isset($input['date_from']) ? trim((string) $input['date_from']) : '';
        if (!self::isDate($data['date_from'])) {
            $errors[] = __('Start date must be in YYYY-MM-DD format');
        }

        $dateTo = isset($input['date_to']) ? trim((string) $input['date_to']) : '';
        if ($dateTo === '') {
            $data['date_to'] = null;
        } elseif (!self::isDate($dateTo)) {
            $errors[] = __('End date must be in YYYY-MM-DD format');
            $data['date_to'] = null;
        } else {
            $data['date_to'] = $dateTo;
            if (self::isDate($data['date_from']) and $dateTo < $data['date_from']) {
                $errors[] = __('End date is earlier than start date');
            }
        }

        $parent = isset($input['parent_login']) ? trim((string) $input['parent_login']) : '';
        if ($parent === '') {
            $data['parent_login'] = null;
        } else {
            $parentPremise = $this->getPremise($parent);
            if (empty($parentPremise)) {
                $errors[] = __('Linked account not found among OSBB premises');
            } elseif (!empty($parentPremise['parent_login'])) {
                $errors[] = __('Linked account is itself linked to another premise');
            } elseif (isset($input['login']) and $input['login'] == $parent) {
                $errors[] = __('Premise cannot be linked to itself');
            }
            $data['parent_login'] = $parent;
        }

        $note = isset($input['note']) ? trim((string) $input['note']) : '';
        $data['note'] = mb_substr($note, 0, 255, 'UTF-8');
        $data['sms_off'] = (!empty($input['sms_off'])) ? 1 : 0;

        return (array('data' => $data, 'errors' => $errors));
    }

    /**
     * Записывает фиксированную ежемесячную сумму договора
     *
     * @param string $login
     * @param array $data проверенные данные помещения
     *
     * @return void
     */
    protected function saveFixedFee($login, $data) {
        $fixed = isset($data['fixed_fee']) ? (float) $data['fixed_fee'] : 0;
        $old = simple_query("SELECT `fixed_fee` FROM `" . self::TABLE_PREMISES . "` WHERE `login`=" . $this->q($login));
        nr_query("UPDATE `" . self::TABLE_PREMISES . "` SET `fixed_fee`=" . $this->q(number_format($fixed, 2, '.', '')) . " WHERE `login`=" . $this->q($login));
        if (!empty($old) and abs((float) $old['fixed_fee'] - $fixed) > 0.001) {
            log_register('OSBB PREMISE FIXED FEE (' . $login . ') FROM `' . $old['fixed_fee'] . '` TO `' . number_format($fixed, 2, '.', '') . '`');
        }
    }

    /**
     * Регистрирует новое помещение: создаёт абонента Ubilling со служебным IP,
     * назначает тариф, привязывает к ОСББ и сохраняет данные помещения.
     *
     * @param array $input agentid, buildid, entrance, floor, apt, category_id, area,
     *                     realname, mobile, email, date_from, date_to, parent_login, note
     *
     * @return array array('login' => string, 'errors' => array)
     */
    public function registerPremise($input) {
        global $billing;
        $checked = $this->validatePremiseData($input);
        $data = $checked['data'];
        $errors = $checked['errors'];
        $setupProblems = $this->checkSetup();
        if (!empty($setupProblems)) {
            return (array('login' => '', 'errors' => $setupProblems));
        }

        $buildId = isset($input['buildid']) ? intval($input['buildid']) : 0;
        $buildData = $this->getBuildData($buildId);
        if (empty($buildData)) {
            $errors[] = __('Building is not selected');
        }

        $apt = isset($input['apt']) ? trim((string) $input['apt']) : '';
        if ($apt === '') {
            $errors[] = __('Premise number is required');
        } elseif (mb_strlen($apt, 'UTF-8') > self::APT_MAX_LEN) {
            $errors[] = __('Premise number is too long, maximum is') . ' ' . self::APT_MAX_LEN;
        } elseif (!empty($buildData)) {
            $existing = simple_query("SELECT `id` FROM `apt` WHERE `buildid`=" . $this->q($buildId) . " AND `apt`=" . $this->q($apt));
            if (!empty($existing)) {
                $errors[] = __('Premise with this number already exists in this building');
            }
        }

        $entrance = isset($input['entrance']) ? mb_substr(trim((string) $input['entrance']), 0, 15, 'UTF-8') : '';
        $realName = isset($input['realname']) ? trim((string) $input['realname']) : '';
        // Ubilling заменяет прямые кавычки в ФИО обратными апострофами; ставим «ёлочки»
        $realName = preg_replace('/"([^"]*)"/u', '«$1»', $realName);
        $realName = str_replace('"', '', $realName);
        $mobile = isset($input['mobile']) ? trim((string) $input['mobile']) : '';
        $email = isset($input['email']) ? trim((string) $input['email']) : '';
        if ($mobile !== '' and ! preg_match('/^\+?[0-9]{9,15}$/', $mobile)) {
            $errors[] = __('Mobile must contain 9-15 digits');
        }
        if ($email !== '' and ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = __('Wrong email format');
        }

        if (!empty($errors)) {
            return (array('login' => '', 'errors' => $errors));
        }

        $netId = multinet_get_service_networkid($this->serviceId);
        $ip = multinet_get_next_freeip('nethosts', 'ip', $netId);
        if (empty($ip) or ! zb_ip_unique($ip)) {
            return (array('login' => '', 'errors' => array(__('No free service IP addresses left in OSBB network'))));
        }

        $login = $this->getNextLogin();
        $userData = array(
            'login' => $login,
            'password' => zb_RegPasswordProposal(),
            'IP' => $ip,
            'city' => $buildData['cityid'],
            'street' => $buildData['streetid'],
            'build' => $buildData['buildid'],
            'entrance' => $entrance,
            'floor' => (string) $data['floor'],
            'apt' => $apt,
            'service' => $this->serviceId,
        );
        zb_UserRegister($userData, false);

        $created = simple_query("SELECT `login` FROM `users` WHERE `login`=" . $this->q($login));
        if (empty($created)) {
            return (array('login' => '', 'errors' => array(__('Stargazer did not create the user, check that it is running'))));
        }

        $billing->settariff($login, $this->tariffName);
        log_register('CHANGE Tariff (' . $login . ') ON `' . $this->tariffName . '`');
        if ($realName !== '') {
            zb_UserChangeRealName($login, $realName);
        }
        if ($mobile !== '') {
            zb_UserChangeMobile($login, $mobile);
        }
        if ($email !== '') {
            zb_UserChangeEmail($login, $email);
        }
        zb_AgentAssignStrictCreate($login, $data['agentid']);

        nr_query("INSERT INTO `" . self::TABLE_PREMISES . "` "
                . "(`login`,`account`,`agentid`,`category_id`,`area`,`floor`,`parent_login`,`date_from`,`date_to`,`sms_off`,`note`) VALUES ("
                . $this->q($login) . "," . $this->q($data['account']) . "," . $this->q($data['agentid']) . "," . $this->q($data['category_id']) . ","
                . $this->q(number_format($data['area'], 2, '.', '')) . "," . $this->q($data['floor']) . "," . $this->q($data['parent_login']) . ","
                . $this->q($data['date_from']) . "," . $this->q($data['date_to']) . "," . $this->q($data['sms_off']) . "," . $this->q($data['note']) . ")");
        $this->saveFixedFee($login, $data);
        log_register('OSBB PREMISE REGISTER (' . $login . ') ACCOUNT `' . $data['account'] . '` AGENT [' . $data['agentid'] . '] CATEGORY [' . $data['category_id'] . ']');
        if (function_exists('zb_UserGetAllDataCacheClean')) {
            zb_UserGetAllDataCacheClean();
        }
        return (array('login' => $login, 'errors' => array()));
    }

    /**
     * Сохраняет данные существующего помещения. Если записи помещения ещё нет
     * (абонент заведён штатным мастером), создаёт её.
     *
     * @param string $login
     * @param array $input
     *
     * @return array список ошибок
     */
    public function savePremise($login, $input) {
        $userExists = simple_query("SELECT `login` FROM `users` WHERE `login`=" . $this->q($login));
        if (empty($userExists)) {
            return (array(__('User not found')));
        }
        $input['login'] = $login;
        $checked = $this->validatePremiseData($input);
        $data = $checked['data'];
        if (!empty($checked['errors'])) {
            return ($checked['errors']);
        }
        $existing = $this->getPremise($login);
        $area = number_format($data['area'], 2, '.', '');
        if (empty($existing)) {
            nr_query("INSERT INTO `" . self::TABLE_PREMISES . "` "
                    . "(`login`,`account`,`agentid`,`category_id`,`area`,`floor`,`parent_login`,`date_from`,`date_to`,`sms_off`,`note`) VALUES ("
                    . $this->q($login) . "," . $this->q($data['account']) . "," . $this->q($data['agentid']) . "," . $this->q($data['category_id']) . ","
                    . $this->q($area) . "," . $this->q($data['floor']) . "," . $this->q($data['parent_login']) . ","
                    . $this->q($data['date_from']) . "," . $this->q($data['date_to']) . "," . $this->q($data['sms_off']) . "," . $this->q($data['note']) . ")");
            log_register('OSBB PREMISE ATTACH (' . $login . ') AGENT [' . $data['agentid'] . ']');
        } else {
            nr_query("UPDATE `" . self::TABLE_PREMISES . "` SET "
                    . "`account`=" . $this->q($data['account']) . ", `agentid`=" . $this->q($data['agentid']) . ", `category_id`=" . $this->q($data['category_id']) . ", "
                    . "`area`=" . $this->q($area) . ", `floor`=" . $this->q($data['floor']) . ", `parent_login`=" . $this->q($data['parent_login']) . ", "
                    . "`date_from`=" . $this->q($data['date_from']) . ", `date_to`=" . $this->q($data['date_to']) . ", "
                    . "`sms_off`=" . $this->q($data['sms_off']) . ", `note`=" . $this->q($data['note'])
                    . " WHERE `login`=" . $this->q($login));
            log_register('OSBB PREMISE CHANGE (' . $login . ') ACCOUNT `' . $data['account'] . '` AREA `' . $area . '` FLOOR `' . $data['floor'] . '` CATEGORY [' . $data['category_id'] . ']');
        }
        $this->saveFixedFee($login, $data);
        zb_AgentAssignStrictCreate($login, $data['agentid']);
        // этаж дублируется в штатный адрес Ubilling
        $aptData = zb_AddressGetAptData($login);
        if (!empty($aptData) and isset($aptData['aptid'])) {
            nr_query("UPDATE `apt` SET `floor`=" . $this->q((string) $data['floor']) . " WHERE `id`=" . $this->q($aptData['aptid']));
        }
        return (array());
    }

    // ---------------------------------------------------------------
    // Собственники
    // ---------------------------------------------------------------

    /**
     * Возвращает собственников помещения
     *
     * @param int $premiseId
     *
     * @return array
     */
    public function getOwners($premiseId) {
        $all = simple_queryall("SELECT * FROM `" . self::TABLE_OWNERS . "` WHERE `premise_id`=" . $this->q(intval($premiseId)) . " ORDER BY `id`");
        return (empty($all) ? array() : $all);
    }

    /**
     * Добавляет собственника. Возвращает текст ошибки или пустую строку.
     *
     * @param string $login
     * @param string $name
     * @param string $share
     * @param string $phone
     *
     * @return string
     */
    public function addOwner($login, $name, $share, $phone) {
        $premise = $this->getPremise($login);
        if (empty($premise)) {
            return (__('Premise not found'));
        }
        $name = trim((string) $name);
        if ($name === '') {
            return (__('Owner name is required'));
        }
        $share = mb_substr(trim((string) $share), 0, 20, 'UTF-8');
        $phone = mb_substr(trim((string) $phone), 0, 50, 'UTF-8');
        nr_query("INSERT INTO `" . self::TABLE_OWNERS . "` (`premise_id`,`name`,`share`,`phone`) VALUES ("
                . $this->q($premise['id']) . "," . $this->q(mb_substr($name, 0, 255, 'UTF-8')) . "," . $this->q($share) . "," . $this->q($phone) . ")");
        log_register('OSBB OWNER ADD (' . $login . ')');
        return ('');
    }

    /**
     * Удаляет собственника помещения
     *
     * @param string $login
     * @param int $ownerId
     *
     * @return void
     */
    public function deleteOwner($login, $ownerId) {
        $premise = $this->getPremise($login);
        if (!empty($premise)) {
            nr_query("DELETE FROM `" . self::TABLE_OWNERS . "` WHERE `id`=" . $this->q(intval($ownerId)) . " AND `premise_id`=" . $this->q($premise['id']));
            log_register('OSBB OWNER DELETE (' . $login . ') [' . intval($ownerId) . ']');
        }
    }

    // ---------------------------------------------------------------
    // Отображение
    // ---------------------------------------------------------------

    /**
     * Показывает список сообщений об ошибках
     *
     * @param array $errors
     *
     * @return string
     */
    public function renderErrors($errors) {
        $result = '';
        if (!empty($errors)) {
            foreach ($errors as $each) {
                $result .= $this->messages->getStyledMessage($this->h($each), 'error');
            }
        }
        return ($result);
    }

    /**
     * Кнопки разделов модуля
     *
     * @return string
     */
    public function renderControls() {
        $result = wf_Link(self::URL_ME, wf_img('skins/icon_search_small.gif') . ' ' . __('Premises'), false, 'ubButton');
        if (cfr(self::RIGHT_EDIT)) {
            $result .= wf_Link(self::URL_ME . '&action=register', wf_img('skins/add_icon.png') . ' ' . __('Register premise'), false, 'ubButton');
            $result .= wf_Link(self::URL_ME . '&action=categories', wf_img('skins/icon_edit.gif') . ' ' . __('Premise categories'), false, 'ubButton');
        }
        return ($result . wf_delimiter());
    }

    /**
     * Список для выбора ОСББ: id => название
     *
     * @param bool $withAll добавить пункт «Все»
     *
     * @return array
     */
    protected function agentsSelector($withAll = false) {
        $result = array();
        if ($withAll) {
            $result[0] = __('All');
        }
        foreach ($this->agents as $id => $each) {
            $result[$id] = $each['contrname'];
        }
        return ($result);
    }

    /**
     * Список для выбора категории: id => название
     *
     * @param bool $withAll добавить пункт «Все»
     * @param int $keepId оставить в списке и неактивную категорию с этим ID
     *
     * @return array
     */
    protected function categoriesSelector($withAll = false, $keepId = 0) {
        $result = array();
        if ($withAll) {
            $result[0] = __('All');
        }
        foreach ($this->categories as $id => $each) {
            if ($each['active'] or $withAll or $id == $keepId) {
                $result[$id] = $each['name'];
            }
        }
        return ($result);
    }

    /**
     * Форма фильтра и таблица помещений
     *
     * @param int $agentId
     * @param int $categoryId
     *
     * @return string
     */
    public function renderPremisesList($agentId = 0, $categoryId = 0) {
        $result = '';
        $inputs = wf_HiddenInput('module', 'osbb');
        $inputs .= wf_Selector('agentid', $this->agentsSelector(true), __('OSBB'), $agentId, false) . ' ';
        $inputs .= wf_Selector('categoryid', $this->categoriesSelector(true), __('Category'), $categoryId, false) . ' ';
        $inputs .= wf_Submit(__('Show'));
        $result .= wf_Form('', 'GET', $inputs, 'glamour');
        $result .= wf_CleanDiv();

        $premises = $this->getPremises($agentId, $categoryId);
        if (empty($premises)) {
            $result .= $this->messages->getStyledMessage(__('No premises found'), 'info');
            return ($result);
        }

        $allAddress = zb_AddressGetFulladdresslist();
        $allNames = zb_UserGetAllRealnames();
        $allCash = array();
        $cashRaw = simple_queryall("SELECT `login`,`Cash` FROM `users`");
        if (!empty($cashRaw)) {
            foreach ($cashRaw as $each) {
                $allCash[$each['login']] = $each['Cash'];
            }
        }

        $cells = wf_TableCell(__('Account'));
        $cells .= wf_TableCell(__('Address'));
        $cells .= wf_TableCell(__('OSBB'));
        $cells .= wf_TableCell(__('Category'));
        $cells .= wf_TableCell(__('Floor'));
        $cells .= wf_TableCell(__('Area') . ', ' . __('sq.m'));
        $cells .= wf_TableCell(__('Real Name'));
        $cells .= wf_TableCell(__('Balance'));
        $cells .= wf_TableCell(__('Actions'));
        $rows = wf_TableRow($cells, 'row1');

        $totalArea = 0;
        $totalDebt = 0;
        foreach ($premises as $login => $each) {
            $cash = isset($allCash[$login]) ? round((float) $allCash[$login], 2) : 0;
            $totalArea += (float) $each['area'];
            if ($cash < 0) {
                $totalDebt += -$cash;
            }
            $cashLabel = number_format($cash, 2, '.', ' ');
            if ($cash < 0) {
                $cashLabel = wf_tag('span', false, '', 'style="color:#b00000;font-weight:bold;"') . $cashLabel . wf_tag('span', true);
            }
            $cells = wf_TableCell(wf_Link(self::URL_ME . '&username=' . $login, $this->h(self::accountLabel($each))));
            $cells .= wf_TableCell($this->h(isset($allAddress[$login]) ? $allAddress[$login] : ''));
            $cells .= wf_TableCell($this->h(isset($this->agents[$each['agentid']]) ? $this->agents[$each['agentid']]['contrname'] : $each['agentid']));
            $cells .= wf_TableCell($this->h(isset($this->categories[$each['category_id']]) ? $this->categories[$each['category_id']]['name'] : $each['category_id']));
            $cells .= wf_TableCell($this->h($each['floor']));
            $cells .= wf_TableCell($this->h($each['area']));
            $cells .= wf_TableCell($this->h(isset($allNames[$login]) ? $allNames[$login] : ''));
            $cells .= wf_TableCell($cashLabel);
            $cells .= wf_TableCell(wf_Link(self::URL_PROFILE . $login, web_profile_icon()));
            $rows .= wf_TableRow($cells, 'row5');
        }
        $result .= wf_TableBody($rows, '100%', '0', 'sortable');
        $result .= wf_tag('b') . __('Total') . ': ' . sizeof($premises) . ', ' . __('Area') . ' ' . number_format($totalArea, 2, '.', ' ') . ' ' . __('sq.m')
                . ', ' . __('Total debt') . ' ' . number_format($totalDebt, 2, '.', ' ') . wf_tag('b', true);
        return ($result);
    }

    /**
     * Общие поля формы помещения
     *
     * @param array $values текущие значения
     *
     * @return string
     */
    protected function renderPremiseFields($values) {
        $v = function ($key, $default = '') use ($values) {
            return (isset($values[$key]) and ! is_null($values[$key])) ? $values[$key] : $default;
        };
        $inputs = wf_Selector('agentid', $this->agentsSelector(), __('OSBB'), $v('agentid'), true);
        $agentIds = array_keys($this->agents);
        $accountAgent = (isset($this->agents[$v('agentid', 0)])) ? $v('agentid') : ((!empty($agentIds)) ? $agentIds[0] : 0);
        $accountDefault = (!empty($accountAgent)) ? $this->proposeAccount($accountAgent) : '';
        $inputs .= wf_TextInput('account', $this->accountHint(), $v('account', $accountDefault), true, 14);
        $inputs .= wf_Selector('category_id', $this->categoriesSelector(false, $v('category_id', 0)), __('Category'), $v('category_id'), true);
        $inputs .= wf_TextInput('area', __('Area') . ', ' . __('sq.m'), $v('area'), true, 8);
        $fixedDefault = ((float) $v('fixed_fee', 0) > 0) ? $v('fixed_fee') : '';
        $inputs .= wf_TextInput('fixed_fee', __('Monthly sum, only for the fixed sum contract category'), $fixedDefault, true, 10);
        $inputs .= wf_TextInput('floor', __('Floor') . ' (' . __('basement is 0') . ')', $v('floor'), true, 4);
        $inputs .= wf_TextInput('date_from', __('Charge from date') . ' (' . __('YYYY-MM-DD') . ')', $v('date_from', date('Y-m-01')), true, 10);
        $inputs .= wf_TextInput('date_to', __('Charge until date') . ' (' . __('empty means no end date') . ')', $v('date_to'), true, 10);
        $inputs .= wf_TextInput('parent_login', __('Linked apartment account') . ' (' . __('for storage rooms') . ')', $v('parent_login'), true, 12);
        $inputs .= wf_CheckInput('sms_off', __('Do not send debt SMS'), true, (bool) $v('sms_off', 0));
        $inputs .= wf_TextInput('note', __('Notes'), $v('note'), true, 40);
        return ($inputs);
    }

    /**
     * Форма регистрации нового помещения
     *
     * @param array $values значения для повторного показа после ошибки
     *
     * @return string
     */
    public function renderRegisterForm($values = array()) {
        $problems = $this->checkSetup();
        if (!empty($problems)) {
            return ($this->renderErrors($problems));
        }
        $builds = $this->getBuildsList();
        if (empty($builds)) {
            return ($this->messages->getStyledMessage(__('No buildings found, create city, street and building first'), 'warning'));
        }
        $v = function ($key, $default = '') use ($values) {
            return isset($values[$key]) ? $values[$key] : $default;
        };
        $inputs = wf_HiddenInput('osbbregister', 'true');
        $inputs .= wf_Selector('buildid', $builds, __('Building'), $v('buildid'), true);
        $inputs .= wf_TextInput('entrance', __('Entrance'), $v('entrance'), true, 4);
        $inputs .= wf_TextInput('apt', __('Premise number') . ' (' . __('up to 5 characters') . ')', $v('apt'), true, 6);
        $inputs .= $this->renderPremiseFields($values);
        $inputs .= wf_TextInput('realname', __('Real Name'), $v('realname'), true, 40);
        $inputs .= wf_TextInput('mobile', __('Mobile'), $v('mobile'), true, 16);
        $inputs .= wf_TextInput('email', __('Email'), $v('email'), true, 30);
        $inputs .= wf_delimiter(0) . wf_Submit(__('Register premise'));
        return (wf_Form(self::URL_ME . '&action=register', 'POST', $inputs, 'glamour'));
    }

    /**
     * Карточка помещения: данные, форма редактирования, собственники, связанные помещения
     *
     * @param string $login
     * @param array $formValues значения формы после ошибки
     *
     * @return string
     */
    public function renderPremiseCard($login, $formValues = array()) {
        $result = '';
        $userData = simple_query("SELECT `login`,`Cash` FROM `users` WHERE `login`=" . $this->q($login));
        if (empty($userData)) {
            return ($this->messages->getStyledMessage(__('User not found'), 'error'));
        }
        $premise = $this->getPremise($login);
        $allAddress = zb_AddressGetFulladdresslist();
        $allNames = zb_UserGetAllRealnames();
        $cash = round((float) $userData['Cash'], 2);

        $rows = '';
        $infoRow = function ($label, $value) {
            return wf_TableRow(wf_TableCell($label, '30%', 'row2') . wf_TableCell($value), 'row3');
        };
        $rows .= $infoRow(__('Account'), $this->h(empty($premise) ? '' : self::accountLabel($premise)));
        $rows .= $infoRow(__('Login'), wf_Link(self::URL_PROFILE . $login, $this->h($login)));
        $rows .= $infoRow(__('Address'), $this->h(isset($allAddress[$login]) ? $allAddress[$login] : ''));
        $rows .= $infoRow(__('Real Name'), $this->h(isset($allNames[$login]) ? $allNames[$login] : ''));
        $rows .= $infoRow(__('Balance'), number_format($cash, 2, '.', ' ') . (($cash < 0) ? ' (' . __('debt') . ')' : ''));
        if (!empty($premise)) {
            $rows .= $infoRow(__('OSBB'), $this->h(isset($this->agents[$premise['agentid']]) ? $this->agents[$premise['agentid']]['contrname'] : ''));
            $rows .= $infoRow(__('Category'), $this->h(isset($this->categories[$premise['category_id']]) ? $this->categories[$premise['category_id']]['name'] : ''));
            if (isset($premise['fixed_fee']) and (float) $premise['fixed_fee'] > 0) {
                $rows .= $infoRow(__('Monthly sum of the contract'), $this->h($premise['fixed_fee']));
            } else {
                $rows .= $infoRow(__('Area') . ', ' . __('sq.m'), $this->h($premise['area']));
            }
            $rows .= $infoRow(__('Floor'), $this->h($premise['floor']));
        }
        $phoneRow = simple_query("SELECT `mobile` FROM `phones` WHERE `login`=" . $this->q($login) . " LIMIT 1");
        $emailRow = simple_query("SELECT `email` FROM `emails` WHERE `login`=" . $this->q($login) . " LIMIT 1");
        $messengers = array();
        if (!empty($premise)) {
            foreach (array('msg_viber' => 'Viber', 'msg_telegram' => 'Telegram', 'msg_whatsapp' => 'WhatsApp') as $field => $name) {
                if (!empty($premise[$field])) {
                    $messengers[] = $name;
                }
            }
        }
        $mobile = empty($phoneRow) ? '' : (string) $phoneRow['mobile'];
        $rows .= $infoRow(__('Mobile'), $this->h($mobile) . ((!empty($messengers) and $mobile !== '') ? ' (' . implode(', ', $messengers) . ')' : ''));
        $rows .= $infoRow(__('Email'), $this->h(empty($emailRow) ? '' : $emailRow['email']));
        $result .= wf_TableBody($rows, '100%', '0', '');

        if (empty($premise)) {
            $result .= $this->messages->getStyledMessage(__('This user is not registered as OSBB premise yet. Fill the form to attach it.'), 'warning');
        }

        if (cfr(self::RIGHT_EDIT)) {
            $values = (!empty($formValues)) ? $formValues : $premise;
            $inputs = wf_HiddenInput('osbbsave', 'true');
            $inputs .= $this->renderPremiseFields($values);
            $inputs .= wf_delimiter(0) . wf_Submit(__('Save'));
            $result .= wf_tag('h3') . __('Premise data') . wf_tag('h3', true);
            $result .= wf_Form(self::URL_ME . '&username=' . $login, 'POST', $inputs, 'glamour');
            $result .= wf_CleanDiv();
        }

        if (!empty($premise)) {
            // собственники
            $result .= wf_tag('h3') . __('Owners') . wf_tag('h3', true);
            $owners = $this->getOwners($premise['id']);
            if (!empty($owners)) {
                $cells = wf_TableCell(__('Name')) . wf_TableCell(__('Share')) . wf_TableCell(__('Phone')) . wf_TableCell(__('Actions'));
                $ownerRows = wf_TableRow($cells, 'row1');
                foreach ($owners as $each) {
                    $cells = wf_TableCell($this->h($each['name'])) . wf_TableCell($this->h($each['share'])) . wf_TableCell($this->h($each['phone']));
                    $actions = '';
                    if (cfr(self::RIGHT_EDIT)) {
                        $actions = wf_JSAlert(self::URL_ME . '&username=' . $login . '&deleteowner=' . $each['id'], web_delete_icon(), $this->messages->getDeleteAlert());
                    }
                    $cells .= wf_TableCell($actions);
                    $ownerRows .= wf_TableRow($cells, 'row5');
                }
                $result .= wf_TableBody($ownerRows, '100%', '0', '');
            } else {
                $result .= $this->messages->getStyledMessage(__('No owners recorded'), 'info');
            }
            if (cfr(self::RIGHT_EDIT)) {
                $inputs = wf_HiddenInput('osbbaddowner', 'true');
                $inputs .= wf_TextInput('ownername', __('Name'), '', false, 30) . ' ';
                $inputs .= wf_TextInput('ownershare', __('Share'), '', false, 6) . ' ';
                $inputs .= wf_TextInput('ownerphone', __('Phone'), '', false, 14) . ' ';
                $inputs .= wf_Submit(__('Add owner'));
                $result .= wf_Form(self::URL_ME . '&username=' . $login, 'POST', $inputs, 'glamour');
                $result .= wf_CleanDiv();
            }

            // связанные помещения
            $related = $this->getRelatedPremises($premise);
            if (!empty($related)) {
                $result .= wf_tag('h3') . __('Linked premises') . wf_tag('h3', true);
                $cells = wf_TableCell(__('Account')) . wf_TableCell(__('Address')) . wf_TableCell(__('Category')) . wf_TableCell(__('Balance'));
                $relRows = wf_TableRow($cells, 'row1');
                $totalCash = $cash;
                foreach ($related as $relLogin => $each) {
                    $relUser = simple_query("SELECT `Cash` FROM `users` WHERE `login`=" . $this->q($relLogin));
                    $relCash = (!empty($relUser)) ? round((float) $relUser['Cash'], 2) : 0;
                    $totalCash += $relCash;
                    $cells = wf_TableCell(wf_Link(self::URL_ME . '&username=' . $relLogin, $this->h(self::accountLabel($each))));
                    $cells .= wf_TableCell($this->h(isset($allAddress[$relLogin]) ? $allAddress[$relLogin] : ''));
                    $cells .= wf_TableCell($this->h(isset($this->categories[$each['category_id']]) ? $this->categories[$each['category_id']]['name'] : ''));
                    $cells .= wf_TableCell(number_format($relCash, 2, '.', ' '));
                    $relRows .= wf_TableRow($cells, 'row5');
                }
                $result .= wf_TableBody($relRows, '100%', '0', '');
                $result .= wf_tag('b') . __('Total balance of all linked premises') . ': ' . number_format($totalCash, 2, '.', ' ') . wf_tag('b', true);
            }
        }
        return ($result);
    }

    /**
     * Список категорий с формами редактирования и добавления
     *
     * @return string
     */
    public function renderCategories() {
        $result = '';
        $cells = wf_TableCell(__('ID')) . wf_TableCell(__('Code')) . wf_TableCell(__('Name')) . wf_TableCell(__('Service name')) . wf_TableCell(__('Active')) . wf_TableCell(__('Actions'));
        $rows = wf_TableRow($cells, 'row1');
        foreach ($this->categories as $id => $each) {
            $inputs = wf_HiddenInput('osbbeditcategory', $id);
            $inputs .= wf_TextInput('name', __('Name'), $each['name'], true, 30);
            $inputs .= wf_TextInput('service_name', __('Service name'), $each['service_name'], true, 30);
            $inputs .= wf_CheckInput('active', __('Active'), true, (bool) $each['active']);
            $inputs .= wf_Submit(__('Save'));
            $editForm = wf_Form(self::URL_ME . '&action=categories', 'POST', $inputs, 'glamour');
            $cells = wf_TableCell($id) . wf_TableCell($this->h($each['code'])) . wf_TableCell($this->h($each['name']))
                    . wf_TableCell($this->h($each['service_name'])) . wf_TableCell(web_bool_led($each['active']))
                    . wf_TableCell(wf_modalAuto(web_edit_icon(), __('Edit') . ': ' . $this->h($each['name']), $editForm));
            $rows .= wf_TableRow($cells, 'row5');
        }
        $result .= wf_TableBody($rows, '100%', '0', '');

        $inputs = wf_HiddenInput('osbbnewcategory', 'true');
        $inputs .= wf_TextInput('code', __('Code') . ' (' . __('latin letters') . ')', '', true, 12);
        $inputs .= wf_TextInput('name', __('Name'), '', true, 30);
        $inputs .= wf_TextInput('service_name', __('Service name'), '', true, 30);
        $inputs .= wf_Submit(__('Create'));
        $result .= wf_tag('h3') . __('New category') . wf_tag('h3', true);
        $result .= wf_Form(self::URL_ME . '&action=categories', 'POST', $inputs, 'glamour');
        return ($result);
    }
}
