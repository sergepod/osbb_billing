<?php

/**
 * Модуль «ОСББ»: банковские выписки и разнесение поступлений по лицевым счетам.
 *
 * Выписка загружается файлом XLS/XLSX из «Приват24 для бізнесу». У каждого ОСББ свой расчётный счёт,
 * поэтому выписка относится к одному ОСББ: оно определяется по IBAN или ЄДРПОУ из шапки файла.
 */
class OsbbBank extends OsbbCommunity {

    const TABLE_BANK_STATEMENTS = 'osbb_bank_statements';
    const TABLE_BANK_ROWS = 'osbb_bank_rows';
    const TABLE_BANK_PAYERS = 'osbb_bank_payers';

    /**
     * Право зачислять платежи по выписке
     */
    const RIGHT_BANK = 'OSBBBANK';

    /**
     * Метка в примечании платежа, зачисленного по выписке
     */
    const BANK_NOTE = 'OSBB BANK:';

    /**
     * Наибольший размер файла выписки, байт
     */
    const BANK_MAX_SIZE = 5242880;

    /**
     * На сколько дней может отличаться дата уже зачисленного платежа, чтобы считать его возможным повтором
     */
    const BANK_DUPLICATE_DAYS = 3;

    /**
     * Заголовки колонок выписки: поле => варианты названия в нижнем регистре
     *
     * @return array
     */
    protected static function bankColumns() {
        return (array(
            'doc_no' => array('№ документа', 'номер документа', '№ док.', 'документ'),
            'date' => array('дата операції', 'дата операции', 'дата', 'дата проведення', 'дата документа'),
            'time' => array('час операції', 'время операции', 'час'),
            'amount' => array('сума', 'сумма', 'сума кредит', 'кредит'),
            'currency' => array('валюта'),
            'purpose' => array('призначення платежу', 'назначение платежа', 'призначення'),
            'payer_code' => array('єдрпоу/рнокпп', 'єдрпоу', 'едрпоу', 'код контрагента', 'єдрпоу контрагента'),
            'payer_name' => array('назва контрагента', 'название контрагента', 'контрагент', 'кореспондент'),
            'payer_iban' => array('рахунок контрагента', 'счет контрагента', 'рахунок кореспондента'),
            'ref' => array('референс', 'референс операції', 'ref'),
        ));
    }

    /**
     * Убирает из IBAN пробелы и приводит к заглавным буквам
     *
     * @param string $raw
     *
     * @return string
     */
    protected static function normalizeIban($raw) {
        return (strtoupper(preg_replace('/\s+/', '', (string) $raw)));
    }

    /**
     * Приводит лицевой счёт к виду для сравнения: заглавные буквы, похожие кириллические буквы заменены
     * латинскими. Банк в назначении платежа заменяет «і» на латинскую «i», а плательщики набирают
     * буквы в любой раскладке, поэтому «34А001» кириллицей и латиницей считаются одним счётом.
     *
     * @param string $raw
     *
     * @return string
     */
    public static function accountKey($raw) {
        $key = mb_strtoupper(trim((string) $raw), 'UTF-8');
        return (strtr($key, array('А' => 'A', 'В' => 'B', 'Е' => 'E', 'І' => 'I', 'К' => 'K', 'М' => 'M', 'Н' => 'H', 'О' => 'O', 'Р' => 'P', 'С' => 'C', 'Т' => 'T', 'Х' => 'X', 'У' => 'Y')));
    }

    /**
     * Читает файл выписки
     *
     * @param string $path
     * @param string $originalName
     *
     * @return array array('error' => string, 'meta' => array(iban, edrpou, period), 'rows' => array)
     */
    public function parseBankFile($path, $originalName) {
        $result = array('error' => '', 'meta' => array('iban' => '', 'edrpou' => '', 'period' => ''), 'rows' => array());
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if ($ext != 'xls' and $ext != 'xlsx') {
            $result['error'] = __('Bank statement must be an XLS or XLSX file');
            return ($result);
        }
        $sheet = array();
        try {
            require_once('api/vendor/excel/excel_reader2.php');
            require_once('api/vendor/excel/SpreadsheetReader.php');
            $reader = new SpreadsheetReader($path, 'statement.' . $ext);
            foreach ($reader as $row) {
                $sheet[] = is_array($row) ? array_values($row) : array();
                if (sizeof($sheet) > 20000) {
                    break;
                }
            }
        } catch (Throwable $e) {
            $result['error'] = __('Cannot read bank statement file') . ': ' . $e->getMessage();
            return ($result);
        }
        // строка заголовков — первая, где есть и сумма, и назначение платежа
        $columns = self::bankColumns();
        $map = array();
        $headerIndex = -1;
        foreach ($sheet as $index => $row) {
            $found = array();
            foreach ($row as $col => $cell) {
                $title = mb_strtolower(trim((string) $cell), 'UTF-8');
                if ($title === '') {
                    continue;
                }
                foreach ($columns as $field => $names) {
                    if (!isset($found[$field]) and in_array($title, $names, true)) {
                        $found[$field] = $col;
                    }
                }
            }
            if (isset($found['amount']) and isset($found['purpose']) and isset($found['date'])) {
                $map = $found;
                $headerIndex = $index;
                break;
            }
            // шапка выписки: счёт, ЄДРПОУ клиента, период
            $line = implode(' ', array_map('strval', $row));
            if ($result['meta']['iban'] === '' and preg_match('/рахунок[^U]{0,20}(UA\d{27})/ui', $line, $m)) {
                $result['meta']['iban'] = $m[1];
            }
            if ($result['meta']['edrpou'] === '' and preg_match('/^\s*(?:Клієнт|Клиент)\b.*?(?:ЄДРПОУ|ЕДРПОУ|РНОКПП)\s*(\d{8,10})/ui', $line, $m)) {
                $result['meta']['edrpou'] = $m[1];
            }
            if ($result['meta']['period'] === '' and preg_match('/період\s*з\s*(\d{2}\.\d{2}\.\d{4})\s*по\s*(\d{2}\.\d{2}\.\d{4})/ui', $line, $m)) {
                $result['meta']['period'] = $m[1] . ' – ' . $m[2];
            }
            if ($index > 60) {
                break;
            }
        }
        if ($headerIndex < 0) {
            $result['error'] = __('Bank statement columns are not recognized: date, amount and payment purpose are required');
            return ($result);
        }
        $get = function ($row, $field) use ($map) {
            return ((isset($map[$field]) and isset($row[$map[$field]])) ? trim((string) $row[$map[$field]]) : '');
        };
        for ($i = $headerIndex + 1; $i < sizeof($sheet); $i++) {
            $row = $sheet[$i];
            $dateRaw = $get($row, 'date');
            $amountRaw = str_replace(array(' ', "\xC2\xA0", ','), array('', '', '.'), $get($row, 'amount'));
            if ($dateRaw === '' or $amountRaw === '' or ! is_numeric($amountRaw)) {
                continue;
            }
            if (preg_match('/^(\d{2})\.(\d{2})\.(\d{4})/', $dateRaw, $m)) {
                $date = $m[3] . '-' . $m[2] . '-' . $m[1];
            } elseif (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $dateRaw, $m)) {
                $date = $m[1] . '-' . $m[2] . '-' . $m[3];
            } else {
                continue;
            }
            if (!checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
                continue;
            }
            $time = preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $get($row, 'time'), $m) ? sprintf('%02d:%02d:%02d', $m[1], $m[2], isset($m[3]) ? $m[3] : 0) : '00:00:00';
            $currency = strtoupper($get($row, 'currency'));
            if ($currency !== '' and $currency != 'UAH' and $currency != '980') {
                continue;
            }
            $result['rows'][] = array(
                'doc_no' => mb_substr($get($row, 'doc_no'), 0, 40, 'UTF-8'),
                'ref' => mb_substr($get($row, 'ref'), 0, 60, 'UTF-8'),
                'op_date' => $date . ' ' . $time,
                'amount' => (int) round(((float) $amountRaw) * 100),
                'purpose' => mb_substr($get($row, 'purpose'), 0, 500, 'UTF-8'),
                'payer_name' => mb_substr($get($row, 'payer_name'), 0, 200, 'UTF-8'),
                'payer_code' => mb_substr(preg_replace('/\D/', '', $get($row, 'payer_code')), 0, 20, 'UTF-8'),
                'payer_iban' => mb_substr(self::normalizeIban($get($row, 'payer_iban')), 0, 40, 'UTF-8'),
            );
        }
        if (empty($result['rows'])) {
            $result['error'] = __('Bank statement has no operations');
        }
        return ($result);
    }

    /**
     * Находит ОСББ по счёту или ЄДРПОУ из шапки выписки
     *
     * @param array $meta
     *
     * @return int 0 — не найдено
     */
    protected function findAgentByBankMeta($meta) {
        $byCode = 0;
        foreach ($this->agents as $agentId => $agent) {
            if ($meta['iban'] !== '' and self::normalizeIban($agent['bankacc']) === self::normalizeIban($meta['iban'])) {
                return (intval($agentId));
            }
            if ($meta['edrpou'] !== '' and trim((string) $agent['edrpo']) === $meta['edrpou']) {
                $byCode = intval($agentId);
            }
        }
        return ($byCode);
    }

    /**
     * Помещения ОСББ с номером квартиры, категорией и ФИО — для сопоставления
     *
     * @param int $agentId
     *
     * @return array login => array(account, apt, catcode, parent_login, realname)
     */
    protected function getBankPremises($agentId) {
        $result = array();
        $rows = simple_queryall("SELECT `p`.`login`,`p`.`account`,`p`.`parent_login`,`c`.`code` AS `catcode`,`apt`.`apt`,`realname`.`realname` "
                . "FROM `" . self::TABLE_PREMISES . "` `p` LEFT JOIN `" . self::TABLE_CATEGORIES . "` `c` ON `c`.`id`=`p`.`category_id` "
                . "LEFT JOIN `address` ON `address`.`login`=`p`.`login` LEFT JOIN `apt` ON `address`.`aptid`=`apt`.`id` "
                . "LEFT JOIN `realname` ON `realname`.`login`=`p`.`login` WHERE `p`.`agentid`=" . $this->q(intval($agentId)));
        if (!empty($rows)) {
            foreach ($rows as $each) {
                $result[$each['login']] = $each;
            }
        }
        return ($result);
    }

    /**
     * Ключ плательщика для запоминания: код и счёт. Пусто для транзитных счетов банка,
     * через которые идут платежи многих людей.
     *
     * @param array $row
     *
     * @return string
     */
    protected static function payerKey($row) {
        if ($row['payer_iban'] === '' or $row['payer_code'] === '' or preg_match('/транз/ui', $row['payer_name'])) {
            return ('');
        }
        return (md5($row['payer_code'] . '|' . $row['payer_iban']));
    }

    /**
     * Подбирает помещение для строки выписки.
     *
     * account   — в назначении платежа указан лицевой счёт («о/р 000260»): зачисляется без проверки;
     * token     — в назначении есть слово, совпавшее с лицевым счётом;
     * apartment — найден номер квартиры («кв. 36»); для кладовок — кладовка этой квартиры;
     * payer     — этот плательщик раньше платил за это помещение.
     * Всё, кроме account, — предложение, которое подтверждает оператор.
     *
     * @param array $row
     * @param array $premises из getBankPremises()
     * @param array $index array('account' => array(СЧЁТ => login), 'apt' => array(номер => array(login)), 'payers' => array(key => login))
     *
     * @return array array('login' => string, 'matched' => string)
     */
    protected function matchBankRow($row, $premises, $index) {
        $purpose = $row['purpose'];
        // 1. явный лицевой счёт
        if (preg_match_all('/(?:о\s*[\/.]\s*р\.?|ос\.?\s*рах\.?|особов\w*\s+рахун\w*|л\s*\/\s*[ср]\.?)[\s:№#]*([\p{L}\p{N}]+)/ui', $purpose, $m)) {
            foreach ($m[1] as $candidate) {
                $candidate = self::accountKey($candidate);
                if (isset($index['account'][$candidate])) {
                    return (array('login' => $index['account'][$candidate], 'matched' => 'account'));
                }
            }
        }
        // 2. слово, совпавшее с лицевым счётом (только если такое одно)
        $hits = array();
        if (preg_match_all('/[\p{L}\p{N}]+/u', $purpose, $m)) {
            foreach ($m[0] as $token) {
                $token = self::accountKey($token);
                if (preg_match('/\d/', $token) and mb_strlen($token, 'UTF-8') >= $this->accountMinLength and isset($index['account'][$token])) {
                    $hits[$index['account'][$token]] = true;
                }
            }
        }
        if (sizeof($hits) == 1) {
            return (array('login' => key($hits), 'matched' => 'token'));
        }
        // 3. номер квартиры
        $isStorage = (bool) preg_match('/комор|кладов/ui', $purpose);
        if (preg_match_all('/(?:кв\.?|квартир\w*)\s*№?\s*(\d+(?:\s*-\s*[\p{L}\p{N}]+|[\p{L}])?)/ui', $purpose, $m)) {
            foreach ($m[1] as $aptRaw) {
                $apt = mb_strtoupper(preg_replace('/\s+/', '', $aptRaw), 'UTF-8');
                if (!isset($index['apt'][$apt])) {
                    continue;
                }
                $apartments = array();
                $storages = array();
                foreach ($index['apt'][$apt] as $login) {
                    if (strpos((string) $premises[$login]['catcode'], 'storage') === 0) {
                        $storages[] = $login;
                    } else {
                        $apartments[] = $login;
                    }
                }
                if ($isStorage) {
                    // кладовки, привязанные к этой квартире
                    foreach ($premises as $login => $each) {
                        if (strpos((string) $each['catcode'], 'storage') === 0 and in_array($each['parent_login'], $apartments, true)) {
                            $storages[] = $login;
                        }
                    }
                    $storages = array_values(array_unique($storages));
                    if (sizeof($storages) == 1) {
                        return (array('login' => $storages[0], 'matched' => 'apartment'));
                    }
                } elseif (sizeof($apartments) == 1) {
                    return (array('login' => $apartments[0], 'matched' => 'apartment'));
                }
            }
        }
        // 4. знакомый плательщик
        $payerKey = self::payerKey($row);
        if ($payerKey !== '' and ! empty($index['payers'][$payerKey]) and isset($premises[$index['payers'][$payerKey]])) {
            return (array('login' => $index['payers'][$payerKey], 'matched' => 'payer'));
        }
        return (array('login' => '', 'matched' => 'none'));
    }

    /**
     * Строит индексы для сопоставления
     *
     * @param int $agentId
     * @param array $premises
     *
     * @return array
     */
    protected function buildBankIndex($agentId, $premises) {
        $index = array('account' => array(), 'apt' => array(), 'payers' => array());
        foreach ($premises as $login => $each) {
            if (trim((string) $each['account']) !== '') {
                $key = self::accountKey($each['account']);
                // два счёта, различающиеся только раскладкой похожих букв, по выписке не различить
                $index['account'][$key] = isset($index['account'][$key]) ? '' : $login;
            }
            if (trim((string) $each['apt']) !== '') {
                $index['apt'][mb_strtoupper(preg_replace('/\s+/', '', $each['apt']), 'UTF-8')][] = $login;
            }
        }
        $index['account'] = array_filter($index['account'], 'strlen');
        $payers = simple_queryall("SELECT * FROM `" . self::TABLE_BANK_PAYERS . "` WHERE `agentid`=" . $this->q(intval($agentId)) . " AND `login`<>''");
        if (!empty($payers)) {
            foreach ($payers as $each) {
                $index['payers'][$each['payer_key']] = $each['login'];
            }
        }
        return ($index);
    }

    /**
     * Загружает выписку: определяет ОСББ, сохраняет новые операции и подбирает для них помещения
     *
     * @param int $selectedAgentId ОСББ, выбранное оператором; 0 — определить по файлу
     * @param array $file элемент $_FILES
     *
     * @return array array('error' => string, 'statement' => int, 'added' => int, 'known' => int)
     */
    public function uploadBankStatement($selectedAgentId, $file) {
        $result = array('error' => '', 'statement' => 0, 'added' => 0, 'known' => 0);
        if (empty($file) or ! isset($file['tmp_name']) or ! isset($file['error']) or $file['error'] != UPLOAD_ERR_OK or ! is_uploaded_file($file['tmp_name'])) {
            $result['error'] = __('File is not uploaded');
            return ($result);
        }
        if (filesize($file['tmp_name']) > self::BANK_MAX_SIZE) {
            $result['error'] = __('File size must not exceed') . ' ' . round(self::BANK_MAX_SIZE / 1048576) . ' MB';
            return ($result);
        }
        $parsed = $this->parseBankFile($file['tmp_name'], (string) $file['name']);
        if ($parsed['error'] !== '') {
            $result['error'] = $parsed['error'];
            return ($result);
        }
        $selectedAgentId = intval($selectedAgentId);
        $fileAgentId = $this->findAgentByBankMeta($parsed['meta']);
        if ($parsed['meta']['iban'] !== '' or $parsed['meta']['edrpou'] !== '') {
            if (empty($fileAgentId)) {
                $result['error'] = __('No OSBB has the bank account or EDRPOU from the statement') . ': ' . $parsed['meta']['iban'] . ' ' . $parsed['meta']['edrpou'];
                return ($result);
            }
            if (!empty($selectedAgentId) and $selectedAgentId != $fileAgentId) {
                $result['error'] = __('The statement belongs to another OSBB') . ': ' . $this->agents[$fileAgentId]['contrname'];
                return ($result);
            }
            $agentId = $fileAgentId;
        } else {
            $agentId = $selectedAgentId;
        }
        if (!isset($this->agents[$agentId])) {
            $result['error'] = __('The statement has no bank account in its header, select OSBB manually');
            return ($result);
        }
        $premises = $this->getBankPremises($agentId);
        $index = $this->buildBankIndex($agentId, $premises);
        nr_query("INSERT INTO `" . self::TABLE_BANK_STATEMENTS . "` (`agentid`,`filename`,`iban`,`period`,`uploaded_at`,`admin`) VALUES ("
                . $this->q($agentId) . "," . $this->q(self::cleanText(basename((string) $file['name']), 200)) . "," . $this->q(self::normalizeIban($parsed['meta']['iban'])) . ","
                . $this->q($parsed['meta']['period']) . "," . $this->q(curdatetime()) . "," . $this->q(whoami()) . ")");
        $statement = simple_query("SELECT MAX(`id`) AS `id` FROM `" . self::TABLE_BANK_STATEMENTS . "` WHERE `agentid`=" . $this->q($agentId));
        $statementId = intval($statement['id']);
        foreach ($parsed['rows'] as $row) {
            // операция узнаётся по референсу банка; без него — по документу, дате, сумме и назначению
            $rowKey = ($row['ref'] !== '') ? 'R' . md5($row['ref']) : 'H' . md5($row['doc_no'] . '|' . $row['op_date'] . '|' . $row['amount'] . '|' . $row['purpose']);
            $exists = simple_query("SELECT `id` FROM `" . self::TABLE_BANK_ROWS . "` WHERE `agentid`=" . $this->q($agentId) . " AND `rowkey`=" . $this->q($rowKey));
            if (!empty($exists)) {
                $result['known'] ++;
                continue;
            }
            // расходные операции не разносятся
            $match = ($row['amount'] > 0) ? $this->matchBankRow($row, $premises, $index) : array('login' => '', 'matched' => 'none');
            nr_query("INSERT INTO `" . self::TABLE_BANK_ROWS . "` (`statement_id`,`agentid`,`rowkey`,`doc_no`,`ref`,`op_date`,`amount`,`purpose`,`payer_name`,`payer_code`,`payer_iban`,`login`,`matched`,`status`) VALUES ("
                    . $this->q($statementId) . "," . $this->q($agentId) . "," . $this->q($rowKey) . "," . $this->q($row['doc_no']) . "," . $this->q($row['ref']) . ","
                    . $this->q($row['op_date']) . "," . $this->q(self::centsToStr($row['amount'])) . "," . $this->q($row['purpose']) . "," . $this->q($row['payer_name']) . ","
                    . $this->q($row['payer_code']) . "," . $this->q($row['payer_iban']) . "," . $this->q($match['login']) . "," . $this->q($match['matched']) . ","
                    . $this->q(($row['amount'] > 0) ? 'new' : 'skipped') . ")");
            $result['added'] ++;
        }
        if ($result['added'] == 0) {
            // ничего нового: пустую выписку не храним
            nr_query("DELETE FROM `" . self::TABLE_BANK_STATEMENTS . "` WHERE `id`=" . $this->q($statementId));
            $statementId = 0;
        }
        $result['statement'] = $statementId;
        $result['agentid'] = $agentId;
        log_register('OSBB BANK UPLOAD AGENT [' . $agentId . '] ADDED `' . $result['added'] . '` KNOWN `' . $result['known'] . '`');
        return ($result);
    }

    /**
     * Выписка по номеру
     *
     * @param int $statementId
     *
     * @return array
     */
    public function getBankStatement($statementId) {
        $row = simple_query("SELECT * FROM `" . self::TABLE_BANK_STATEMENTS . "` WHERE `id`=" . $this->q(intval($statementId)));
        return (empty($row) ? array() : $row);
    }

    /**
     * Операции выписки
     *
     * @param int $statementId
     *
     * @return array id => row
     */
    public function getBankRows($statementId) {
        $result = array();
        $rows = simple_queryall("SELECT * FROM `" . self::TABLE_BANK_ROWS . "` WHERE `statement_id`=" . $this->q(intval($statementId)) . " ORDER BY `op_date`, `id`");
        if (!empty($rows)) {
            foreach ($rows as $each) {
                $result[$each['id']] = $each;
            }
        }
        return ($result);
    }

    /**
     * Ищет операции выписки, которые, похоже, уже зачислены другим путём.
     *
     * Онлайн-оплата (OpenPayz, примечание «OP:…») зачисляется сразу, а деньги приходят на счёт ОСББ позже
     * и попадают в выписку. Такие операции распознаются двумя способами:
     * - поштучно: тот же лицевой счёт, та же сумма, онлайн-оплата за несколько дней до операции;
     * - одной суммой: операция без лицевого счёта равна сумме онлайн-оплат ОСББ за один день
     *   (банк перечисляет оплаты за день одним платежом по реестру).
     * Остальные совпадения по лицевому счёту, сумме и дате — возможный повтор, решает оператор.
     *
     * @param array $rows операции
     * @param int $agentId ОСББ
     * @param array $premises помещения ОСББ, ключ — логин
     *
     * @return array id операции => array('text' => описание, 'online' => bool)
     */
    protected function findBankDuplicates($rows, $agentId = 0, $premises = array()) {
        $result = array();
        $logins = array();
        $minTime = 0;
        foreach ($rows as $each) {
            if ($each['status'] != 'new') {
                continue;
            }
            if ($each['login'] !== '') {
                $logins[$each['login']] = $this->q($each['login']);
            }
            $opTime = strtotime($each['op_date']);
            if ($minTime == 0 or $opTime < $minTime) {
                $minTime = $opTime;
            }
        }
        if ($minTime == 0) {
            return ($result);
        }
        $used = array();

        // поштучно: сначала онлайн-оплаты, затем остальные платежи
        if (!empty($logins)) {
            $payments = simple_queryall("SELECT `id`,`login`,`date`,`summ`,`note` FROM `payments` WHERE `login` IN (" . implode(',', $logins) . ") AND `summ`>0 "
                    . "AND `date`>=" . $this->q(date('Y-m-d', $minTime - self::BANK_DUPLICATE_DAYS * 86400)) . " ORDER BY (`note` LIKE 'OP:%') DESC, `date`");
            if (!empty($payments)) {
                foreach ($rows as $rowId => $each) {
                    if ($each['status'] != 'new' or $each['login'] === '') {
                        continue;
                    }
                    $opTime = strtotime($each['op_date']);
                    foreach ($payments as $payment) {
                        if ($payment['login'] !== $each['login'] or isset($used[$payment['id']])) {
                            continue;
                        }
                        if (self::sqlCents($payment['summ']) != self::sqlCents($each['amount'])) {
                            continue;
                        }
                        $online = (strpos((string) $payment['note'], 'OP:') === 0);
                        $delta = strtotime($payment['date']) - $opTime;
                        // онлайн-оплата всегда раньше поступления денег; прочие — в обе стороны
                        $fits = $online ? ($delta <= 86400 and $delta >= -self::BANK_DUPLICATE_DAYS * 86400) : (abs($delta) <= self::BANK_DUPLICATE_DAYS * 86400);
                        if ($fits) {
                            $used[$payment['id']] = true;
                            $text = substr($payment['date'], 0, 16) . ' ' . $payment['summ'] . ($online ? ' (' . substr($payment['note'], 3) . ')' : '');
                            $result[$rowId] = array('text' => $text, 'online' => $online);
                            break;
                        }
                    }
                }
            }
        }

        // одной суммой: онлайн-оплаты помещений ОСББ по дням
        if (!empty($premises)) {
            $quoted = array();
            foreach ($premises as $login => $each) {
                $quoted[] = $this->q($login);
            }
            $daily = simple_queryall("SELECT DATE(`date`) AS `day`, COUNT(*) AS `cnt`, SUM(CAST(`summ` AS DECIMAL(12,2))) AS `total` FROM `payments` "
                    . "WHERE `login` IN (" . implode(',', $quoted) . ") AND `summ`>0 AND `note` LIKE 'OP:%' "
                    . "AND `date`>=" . $this->q(date('Y-m-d', $minTime - (self::BANK_DUPLICATE_DAYS + 4) * 86400)) . " GROUP BY DATE(`date`)");
            $days = array();
            if (!empty($daily)) {
                foreach ($daily as $each) {
                    $days[$each['day']] = $each;
                }
            }
            foreach ($rows as $rowId => $each) {
                if ($each['status'] != 'new' or isset($result[$rowId]) or $each['matched'] == 'account') {
                    continue;
                }
                $amount = self::sqlCents($each['amount']);
                $opTime = strtotime(substr($each['op_date'], 0, 10));
                // банк перечисляет оплаты за день в следующие рабочие дни
                for ($back = 0; $back <= self::BANK_DUPLICATE_DAYS + 4; $back++) {
                    $day = date('Y-m-d', $opTime - $back * 86400);
                    if (isset($days[$day]) and ! isset($used['day' . $day]) and self::sqlCents($days[$day]['total']) == $amount) {
                        $used['day' . $day] = true;
                        $result[$rowId] = array('text' => __('online payments for') . ' ' . date('d.m.Y', strtotime($day)) . ': ' . $days[$day]['cnt'] . ' ' . __('pcs.'), 'online' => true);
                        break;
                    }
                }
            }
        }
        return ($result);
    }

    /**
     * Проводит решения оператора по операциям выписки
     *
     * @param int $statementId
     * @param array $actions id операции => post|skip|keep
     * @param array $accounts id операции => лицевой счёт, введённый оператором
     * @param array $comments id операции => комментарий оператора к платежу
     *
     * @return array array('posted' => int, 'sum' => int, 'skipped' => int, 'errors' => array)
     */
    public function processBankRows($statementId, $actions, $accounts, $comments = array()) {
        $result = array('posted' => 0, 'sum' => 0, 'skipped' => 0, 'errors' => array());
        $statement = $this->getBankStatement($statementId);
        if (empty($statement)) {
            $result['errors'][] = __('Bank statement not found');
            return ($result);
        }
        $agentId = intval($statement['agentid']);
        $rows = $this->getBankRows($statementId);
        $premises = $this->getBankPremises($agentId);
        $index = $this->buildBankIndex($agentId, $premises);
        $cashType = (isset($this->altCfg['OSBB_BANK_CASHTYPE']) and intval($this->altCfg['OSBB_BANK_CASHTYPE']) > 0) ? intval($this->altCfg['OSBB_BANK_CASHTYPE']) : 1;
        foreach ($rows as $rowId => $row) {
            if ($row['status'] == 'posted') {
                // у зачисленной операции можно только исправить комментарий, пока не истёк срок
                if (isset($comments[$rowId])) {
                    $payment = simple_query("SELECT * FROM `payments` WHERE `login`=" . $this->q($row['login'])
                            . " AND `note` LIKE " . $this->q(self::BANK_NOTE . $rowId . ' %'));
                    if (!empty($payment)) {
                        $parts = self::splitPaymentNote($payment['note']);
                        if (trim((string) $comments[$rowId]) !== $parts['comment'] and $this->paymentNoteMinutesLeft($payment) > 0) {
                            $noteError = $this->updatePaymentNote($payment['id'], $comments[$rowId]);
                            if ($noteError !== '') {
                                $result['errors'][] = $noteError;
                            }
                        }
                    }
                }
                continue;
            }
            if (!isset($actions[$rowId]) and ! isset($accounts[$rowId])) {
                // операции нет в отправленной форме: её не трогаем
                continue;
            }
            $action = isset($actions[$rowId]) ? $actions[$rowId] : 'keep';
            $login = $row['login'];
            $matched = $row['matched'];
            // оператор указал или изменил лицевой счёт
            if (isset($accounts[$rowId])) {
                $typed = self::accountKey($accounts[$rowId]);
                $current = ($login !== '' and isset($premises[$login])) ? self::accountKey($premises[$login]['account']) : '';
                if ($typed !== $current) {
                    if ($typed === '') {
                        $login = '';
                        $matched = 'none';
                    } elseif (isset($index['account'][$typed])) {
                        $login = $index['account'][$typed];
                        $matched = 'manual';
                    } else {
                        $result['errors'][] = __('Account not found in this OSBB') . ': ' . $typed . ' (' . $row['doc_no'] . ')';
                        continue;
                    }
                    nr_query("UPDATE `" . self::TABLE_BANK_ROWS . "` SET `login`=" . $this->q($login) . ", `matched`=" . $this->q($matched) . " WHERE `id`=" . $this->q($rowId));
                }
            }
            if ($action == 'skip') {
                if ($row['status'] != 'skipped') {
                    nr_query("UPDATE `" . self::TABLE_BANK_ROWS . "` SET `status`='skipped', `admin`=" . $this->q(whoami()) . " WHERE `id`=" . $this->q($rowId));
                    $result['skipped'] ++;
                }
                continue;
            }
            if ($action == 'keep') {
                if ($row['status'] == 'skipped' and isset($actions[$rowId])) {
                    nr_query("UPDATE `" . self::TABLE_BANK_ROWS . "` SET `status`='new' WHERE `id`=" . $this->q($rowId));
                }
                continue;
            }
            if ($action != 'post') {
                continue;
            }
            $amountCents = self::sqlCents($row['amount']);
            if ($amountCents <= 0) {
                continue;
            }
            if ($login === '' or ! isset($premises[$login])) {
                $result['errors'][] = __('Account is not set for the operation') . ': ' . $row['doc_no'] . ' ' . self::centsToStr($amountCents);
                continue;
            }
            // сначала помечаем операцию проведённой: повторная отправка формы не зачислит платёж дважды
            nr_query("UPDATE `" . self::TABLE_BANK_ROWS . "` SET `status`='posted', `posted_at`=" . $this->q(curdatetime()) . ", `admin`=" . $this->q(whoami())
                    . " WHERE `id`=" . $this->q($rowId) . " AND `status`<>'posted'");
            $check = simple_query("SELECT `status`,`admin`,`posted_at` FROM `" . self::TABLE_BANK_ROWS . "` WHERE `id`=" . $this->q($rowId));
            // служебная часть примечания без пробелов внутри: по ней платёж находится и после правки комментария
            $notePrefix = self::BANK_NOTE . $rowId . ' ' . ((trim((string) $row['doc_no']) === '') ? '-' : preg_replace('/\s+/', '', (string) $row['doc_no']));
            $comment = isset($comments[$rowId]) ? mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $comments[$rowId])), 0, self::PAYMENT_COMMENT_MAX, 'UTF-8') : '';
            $note = trim($notePrefix . ' ' . $comment);
            $already = simple_query("SELECT `id` FROM `payments` WHERE `login`=" . $this->q($login) . " AND `note` LIKE " . $this->q(self::BANK_NOTE . $rowId . ' %'));
            if (empty($check) or $check['status'] != 'posted' or ! empty($already)) {
                continue;
            }
            zb_CashAdd($login, self::centsToStr($amountCents), 'add', $cashType, $note);
            // платёж датируется днём банковской операции, а не днём загрузки выписки
            nr_query("UPDATE `payments` SET `date`=" . $this->q($row['op_date']) . " WHERE `login`=" . $this->q($login) . " AND `note` LIKE " . $this->q(self::BANK_NOTE . $rowId . ' %'));
            $result['posted'] ++;
            $result['sum'] += $amountCents;
            // запоминаем плательщика, если помещение подобрано не по лицевому счёту
            $payerKey = self::payerKey($row);
            if ($payerKey !== '' and $matched != 'account') {
                $known = simple_query("SELECT `login` FROM `" . self::TABLE_BANK_PAYERS . "` WHERE `agentid`=" . $this->q($agentId) . " AND `payer_key`=" . $this->q($payerKey));
                if (empty($known)) {
                    nr_query("INSERT INTO `" . self::TABLE_BANK_PAYERS . "` (`agentid`,`payer_key`,`login`) VALUES (" . $this->q($agentId) . "," . $this->q($payerKey) . "," . $this->q($login) . ")");
                } elseif ($known['login'] !== $login) {
                    // один плательщик платит за разные помещения: подсказка по нему больше не даётся
                    nr_query("UPDATE `" . self::TABLE_BANK_PAYERS . "` SET `login`='' WHERE `agentid`=" . $this->q($agentId) . " AND `payer_key`=" . $this->q($payerKey));
                }
            }
        }
        log_register('OSBB BANK POST STATEMENT [' . intval($statementId) . '] POSTED `' . $result['posted'] . '` SUM `' . self::centsToStr($result['sum']) . '` SKIPPED `' . $result['skipped'] . '`');
        return ($result);
    }

    /**
     * Удаляет выписку, в которой нет зачисленных операций
     *
     * @param int $statementId
     *
     * @return string текст ошибки или пустая строка
     */
    public function deleteBankStatement($statementId) {
        $statementId = intval($statementId);
        $posted = simple_query("SELECT COUNT(*) AS `cnt` FROM `" . self::TABLE_BANK_ROWS . "` WHERE `statement_id`=" . $this->q($statementId) . " AND `status`='posted'");
        if (!empty($posted) and intval($posted['cnt']) > 0) {
            return (__('The statement has posted payments and cannot be deleted'));
        }
        nr_query("DELETE FROM `" . self::TABLE_BANK_ROWS . "` WHERE `statement_id`=" . $this->q($statementId));
        nr_query("DELETE FROM `" . self::TABLE_BANK_STATEMENTS . "` WHERE `id`=" . $this->q($statementId));
        log_register('OSBB BANK DELETE STATEMENT [' . $statementId . ']');
        return ('');
    }

    // ---------------------------------------------------------------
    // Экраны
    // ---------------------------------------------------------------

    /**
     * Кнопки разделов модуля, с банковскими выписками
     *
     * @return string
     */
    public function renderControls() {
        $result = parent::renderControls();
        $delimiter = wf_delimiter();
        if (substr($result, -strlen($delimiter)) == $delimiter) {
            $result = substr($result, 0, -strlen($delimiter));
        }
        $result .= wf_Link(self::URL_ME . '&action=bank', wf_img('skins/icon_dollar.gif') . ' ' . __('Bank statements'), false, 'ubButton');
        return ($result . $delimiter);
    }

    /**
     * Названия способов, которыми подобрано помещение
     *
     * @return array
     */
    protected function bankMatchNames() {
        return (array(
            'account' => __('by account number'),
            'token' => __('account number without a label, check'),
            'apartment' => __('by apartment number, check'),
            'payer' => __('this payer paid for the premise before, check'),
            'manual' => __('set manually'),
            'none' => __('not recognized'),
        ));
    }

    /**
     * Экран списка выписок с формой загрузки
     *
     * @param bool $canPost
     *
     * @return string
     */
    public function renderBankList($canPost) {
        $result = '';
        if ($canPost) {
            $agentParams = array(0 => __('Detect OSBB by bank account in the file'));
            foreach ($this->agents as $agentId => $agent) {
                $agentParams[$agentId] = $agent['contrname'];
            }
            $inputs = wf_HiddenInput('osbbbankupload', 'true');
            $inputs .= wf_Selector('agentid', $agentParams, __('OSBB'), 0, true);
            $inputs .= wf_tag('input', false, '', 'type="file" name="osbbbankfile" accept=".xls,.xlsx"') . wf_tag('br');
            $inputs .= wf_Submit(__('Upload'));
            $result .= wf_tag('h3') . __('Upload bank statement') . wf_tag('h3', true);
            $result .= wf_tag('form', false, 'glamour', 'action="' . self::URL_ME . '&action=bank" method="POST" enctype="multipart/form-data"') . $inputs . wf_tag('form', true) . wf_CleanDiv();
            $result .= wf_tag('p') . __('Statement of the OSBB current account from Privat24 for business, XLS or XLSX. Operations loaded earlier are not added twice') . wf_tag('p', true);
        }
        $statements = simple_queryall("SELECT `s`.*, COUNT(`r`.`id`) AS `total`, SUM(`r`.`status`='posted') AS `posted`, SUM(`r`.`status`='new') AS `fresh`, SUM(`r`.`status`='skipped') AS `skipped`, "
                . "SUM(IF(`r`.`status`='posted',`r`.`amount`,0)) AS `postedsum`, SUM(IF(`r`.`status`='new',`r`.`amount`,0)) AS `freshsum` "
                . "FROM `" . self::TABLE_BANK_STATEMENTS . "` `s` LEFT JOIN `" . self::TABLE_BANK_ROWS . "` `r` ON `r`.`statement_id`=`s`.`id` GROUP BY `s`.`id` ORDER BY `s`.`id` DESC LIMIT 200");
        if (empty($statements)) {
            return ($result . $this->messages->getStyledMessage(__('No bank statements yet'), 'info'));
        }
        $cells = wf_TableCell(__('Uploaded')) . wf_TableCell(__('OSBB')) . wf_TableCell(__('Statement period')) . wf_TableCell(__('Operations'))
                . wf_TableCell(__('Posted')) . wf_TableCell(__('Waiting')) . wf_TableCell(__('Skipped')) . wf_TableCell(__('Admin')) . wf_TableCell(__('Actions'));
        $rows = wf_TableRow($cells, 'row1');
        foreach ($statements as $each) {
            $agentName = isset($this->agents[$each['agentid']]) ? $this->agents[$each['agentid']]['contrname'] : $each['agentid'];
            $cells = wf_TableCell($this->h($each['uploaded_at'])) . wf_TableCell($this->h($agentName)) . wf_TableCell($this->h($each['period']));
            $cells .= wf_TableCell(intval($each['total']));
            $cells .= wf_TableCell(intval($each['posted']) . ' / ' . self::centsToStr(self::sqlCents($each['postedsum'])));
            $waiting = intval($each['fresh']) . ' / ' . self::centsToStr(self::sqlCents($each['freshsum']));
            $cells .= wf_TableCell((intval($each['fresh']) > 0) ? wf_tag('b') . $waiting . wf_tag('b', true) : $waiting);
            $cells .= wf_TableCell(intval($each['skipped'])) . wf_TableCell($this->h($each['admin']));
            $actions = wf_Link(self::URL_ME . '&action=bank&statement=' . $each['id'], web_edit_icon(__('Open')));
            if ($canPost and intval($each['posted']) == 0) {
                $actions .= ' ' . $this->deleteLink(self::URL_ME . '&action=bank&deletestatement=' . $each['id']);
            }
            $cells .= wf_TableCell($actions);
            $rows .= wf_TableRow($cells, 'row5');
        }
        return ($result . wf_TableBody($rows, '100%', '0', ''));
    }

    /**
     * Экран разбора выписки
     *
     * @param int $statementId
     * @param bool $canPost
     *
     * @return string
     */
    public function renderBankStatement($statementId, $canPost) {
        $statement = $this->getBankStatement($statementId);
        if (empty($statement)) {
            return ($this->messages->getStyledMessage(__('Bank statement not found'), 'error'));
        }
        $agentId = intval($statement['agentid']);
        $rows = $this->getBankRows($statementId);
        $premises = $this->getBankPremises($agentId);
        $allAddress = zb_AddressGetFulladdresslist();
        $duplicates = $this->findBankDuplicates($rows, $agentId, $premises);
        $matchNames = $this->bankMatchNames();
        $agentName = isset($this->agents[$agentId]) ? $this->agents[$agentId]['contrname'] : $agentId;

        $counts = array('posted' => 0, 'new' => 0, 'skipped' => 0);
        $sums = array('posted' => 0, 'new' => 0, 'skipped' => 0);
        $ready = 0;
        foreach ($rows as $each) {
            $counts[$each['status']] ++;
            $sums[$each['status']] += self::sqlCents($each['amount']);
            if ($each['status'] == 'new' and $each['matched'] == 'account' and ! isset($duplicates[$each['id']])) {
                $ready++;
            }
        }
        $result = wf_BackLink(self::URL_ME . '&action=bank') . wf_delimiter();
        $result .= wf_tag('h3') . $this->h($agentName) . ', ' . $this->h($statement['period']) . wf_tag('h3', true);
        $cells = wf_TableCell(__('Operations')) . wf_TableCell(__('Posted')) . wf_TableCell(__('Waiting')) . wf_TableCell(__('Recognized by account number')) . wf_TableCell(__('Skipped'));
        $summary = wf_TableRow($cells, 'row1');
        $cells = wf_TableCell(sizeof($rows)) . wf_TableCell($counts['posted'] . ' / ' . self::centsToStr($sums['posted']))
                . wf_TableCell($counts['new'] . ' / ' . self::centsToStr($sums['new'])) . wf_TableCell($ready) . wf_TableCell($counts['skipped'] . ' / ' . self::centsToStr($sums['skipped']));
        $summary .= wf_TableRow($cells, 'row3');
        $result .= wf_TableBody($summary, '100%', '0', '');

        $cells = wf_TableCell(__('Date')) . wf_TableCell(__('Sum')) . wf_TableCell(__('Payment purpose')) . wf_TableCell(__('Payer'))
                . wf_TableCell(__('Account')) . wf_TableCell(__('Premise')) . wf_TableCell(__('How recognized')) . wf_TableCell(__('Comment')) . wf_TableCell(__('Decision'));
        $table = wf_TableRow($cells, 'row1');
        $editable = 0;
        $actionNames = array('post' => __('Post payment'), 'keep' => __('Leave for later'), 'skip' => __('Skip, not a resident payment'));
        foreach ($rows as $rowId => $each) {
            $login = $each['login'];
            $known = ($login !== '' and isset($premises[$login]));
            $account = $known ? (string) $premises[$login]['account'] : '';
            $premiseLabel = $known ? $this->h(isset($allAddress[$login]) ? $allAddress[$login] : '') . wf_tag('br') . $this->h((string) $premises[$login]['realname']) : '';
            $how = $matchNames[$each['matched']];
            $rowClass = 'row3';
            $commentCell = '';
            if ($each['status'] == 'posted') {
                $payment = simple_query("SELECT * FROM `payments` WHERE `login`=" . $this->q($login) . " AND `note` LIKE " . $this->q(self::BANK_NOTE . $rowId . ' %'));
                if (!empty($payment)) {
                    $parts = self::splitPaymentNote($payment['note']);
                    $minutesLeft = $canPost ? $this->paymentNoteMinutesLeft($payment) : 0;
                    if ($minutesLeft > 0) {
                        $commentCell = wf_TextInput('comment[' . $rowId . ']', '', $parts['comment'], false, 24) . wf_tag('br')
                                . __('Comment can be edited for another') . ' ' . $minutesLeft . ' ' . __('min');
                        $editable++;
                    } else {
                        $commentCell = $this->h($parts['comment']);
                    }
                }
                $decision = __('Posted') . ' ' . $this->h(substr((string) $each['posted_at'], 0, 16)) . ', ' . $this->h($each['admin']);
                $accountCell = $known ? wf_Link(self::URL_ME . '&username=' . $login, $this->h($account)) : '';
            } elseif (!$canPost) {
                $decision = ($each['status'] == 'skipped') ? __('Skipped') : __('Waiting');
                $accountCell = $this->h($account);
            } else {
                $default = 'keep';
                if ($each['status'] == 'skipped') {
                    $default = 'skip';
                } elseif (isset($duplicates[$rowId]) and $duplicates[$rowId]['online']) {
                    // уже зачислено онлайн-оплатой: повторно не зачислять
                    $default = 'skip';
                } elseif ($each['matched'] == 'account' and ! isset($duplicates[$rowId])) {
                    $default = 'post';
                }
                $decision = wf_Selector('action[' . $rowId . ']', $actionNames, '', $default, false);
                $commentCell = wf_TextInput('comment[' . $rowId . ']', '', '', false, 24);
                $accountCell = wf_TextInput('account[' . $rowId . ']', '', $account, false, 10);
                if ($each['status'] == 'new' and $each['matched'] != 'account') {
                    $rowClass = 'row2';
                }
            }
            if (isset($duplicates[$rowId])) {
                $label = $duplicates[$rowId]['online'] ? __('Already posted as online payment') : __('Looks already posted');
                $how .= wf_tag('br') . wf_tag('b') . $label . ': ' . $this->h($duplicates[$rowId]['text']) . wf_tag('b', true);
                $rowClass = 'row2';
            }
            $cells = wf_TableCell($this->h(substr($each['op_date'], 0, 16))) . wf_TableCell(wf_tag('b') . self::centsToStr(self::sqlCents($each['amount'])) . wf_tag('b', true));
            $cells .= wf_TableCell($this->h($each['purpose'])) . wf_TableCell($this->h($each['payer_name']));
            $cells .= wf_TableCell($accountCell) . wf_TableCell($premiseLabel) . wf_TableCell($how) . wf_TableCell($commentCell) . wf_TableCell($decision);
            $table .= wf_TableRow($cells, $rowClass);
        }
        $table = wf_TableBody($table, '100%', '0', '');
        if ($canPost and ( $counts['new'] > 0 or $counts['skipped'] > 0 or $editable > 0)) {
            $inputs = wf_HiddenInput('osbbbankprocess', intval($statementId)) . $table . wf_tag('br') . wf_Submit(__('Apply decisions'));
            $result .= wf_Form(self::URL_ME . '&action=bank&statement=' . intval($statementId), 'POST', $inputs, '');
            $result .= wf_tag('p') . __('Payments recognized by account number are posted by default. For the rest, check or type the account number and choose to post. The payment gets the date of the bank operation') . ' ' . __('Money for online payments already posted by OpenPayz is skipped by default') . ' ' . __('A comment to the payment can be corrected within one hour after posting') . wf_tag('p', true);
        } else {
            $result .= $table;
        }
        return ($result);
    }
}
