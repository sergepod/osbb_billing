<?php

/**
 * Модуль «ОСББ»: импорт помещений и начальных остатков из файла Excel (.xlsx) или CSV.
 *
 * Импорт идёт в два шага: сначала файл проверяется и показывается, что будет
 * создано, что пропущено и какие строки содержат ошибки; помещения создаются
 * только после подтверждения. Помещение, которое уже есть в доме под тем же
 * номером, пропускается, поэтому повторная загрузка файла не создаёт дублей.
 */
class OsbbImport extends OsbbNotify {

    const RIGHT_IMPORT = 'OSBBIMPORT';

    /**
     * Наибольший размер файла и число строк
     */
    const MAX_FILE_SIZE = 5242880;
    const MAX_ROWS = 5000;

    /**
     * Префикс файлов с проверенным планом импорта во временном каталоге
     */
    const PLAN_PREFIX = 'osbb_import_';

    /**
     * Сколько часов хранится неподтверждённый план импорта
     */
    const PLAN_TTL_HOURS = 6;

    // ---------------------------------------------------------------
    // Колонки файла
    // ---------------------------------------------------------------

    /**
     * Колонки файла: поле => допустимые заголовки (в нижнем регистре)
     *
     * @return array
     */
    protected function columnAliases() {
        return (array(
            'account' => array('особовий рахунок', 'лицевой счет', 'рахунок', 'счет', 'о/р', 'л/с', 'account', 'ls'),
            'city' => array('місто', 'город', 'населений пункт', 'населенный пункт', 'city'),
            'street' => array('вулиця', 'улица', 'street'),
            'build' => array('будинок', 'дом', 'номер будинку', 'номер дома', 'build', 'building'),
            'entrance' => array("під'їзд", 'підїзд', 'подъезд', 'entrance'),
            'floor' => array('поверх', 'этаж', 'floor'),
            'apt' => array('номер приміщення', 'номер помещения', 'приміщення', 'помещение', 'квартира', 'номер', 'кв', 'apt'),
            'category' => array('категорія', 'категория', 'тип', 'category'),
            'area' => array('площа', 'площадь', 'area'),
            'realname' => array('піб', 'фио', 'власник', 'собственник', 'платник', 'плательщик', 'name'),
            'mobile' => array('телефон', 'мобільний', 'мобильный', 'mobile', 'phone'),
            'email' => array('email', 'e-mail', 'пошта', 'почта', 'електронна пошта', 'электронная почта'),
            'debt' => array('борг', 'долг', 'початковий борг', 'начальный долг', 'заборгованість', 'задолженность', 'debt'),
            'parent' => array('рахунок квартири', 'счет квартиры', 'parent'),
            'note' => array('примітка', 'примечание', 'note'),
        ));
    }

    /**
     * Заголовки шаблона файла: поле => заголовок
     *
     * @return array
     */
    protected function templateHeaders() {
        return (array(
            'account' => 'Особовий рахунок',
            'street' => 'Вулиця',
            'build' => 'Будинок',
            'entrance' => "Під'їзд",
            'floor' => 'Поверх',
            'apt' => 'Номер приміщення',
            'category' => 'Категорія',
            'area' => 'Площа',
            'realname' => 'ПІБ',
            'mobile' => 'Телефон',
            'email' => 'Email',
            'debt' => 'Борг',
            'parent' => 'Рахунок квартири',
            'note' => 'Примітка',
        ));
    }

    /**
     * Обязательные колонки
     *
     * @return array
     */
    protected function requiredColumns() {
        return (array('street', 'build', 'apt', 'category', 'area'));
    }

    /**
     * Приводит текст к виду для сравнения: нижний регистр, одинарные пробелы, единые апострофы
     *
     * @param string $text
     *
     * @return string
     */
    protected static function norm($text) {
        $text = str_replace(array('ё', 'Ё', '’', 'ʼ', '`', "\xC2\xA0"), array('е', 'Е', "'", "'", "'", ' '), (string) $text);
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        return (mb_strtolower($text, 'UTF-8'));
    }

    /**
     * Приводит заголовок колонки к виду для сравнения: без единиц измерения и пояснений в скобках
     *
     * @param string $header
     *
     * @return string
     */
    protected static function normHeader($header) {
        $header = self::norm($header);
        $header = preg_replace('/[,(].*$/u', '', $header);
        return (trim($header, " \t.:№"));
    }

    /**
     * Сопоставляет заголовки файла полям
     *
     * @param array $headerRow
     *
     * @return array array('map' => поле => номер колонки, 'missing' => array, 'unknown' => array)
     */
    protected function mapHeader($headerRow) {
        $aliases = $this->columnAliases();
        $map = array();
        $unknown = array();
        foreach ($headerRow as $index => $title) {
            $normalized = self::normHeader($title);
            if ($normalized === '') {
                continue;
            }
            $found = false;
            foreach ($aliases as $field => $names) {
                if (in_array($normalized, $names, true)) {
                    if (!isset($map[$field])) {
                        $map[$field] = $index;
                    }
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $unknown[] = trim((string) $title);
            }
        }
        $missing = array();
        $headers = $this->templateHeaders();
        foreach ($this->requiredColumns() as $field) {
            if (!isset($map[$field])) {
                $missing[] = $headers[$field];
            }
        }
        return (array('map' => $map, 'missing' => $missing, 'unknown' => $unknown));
    }

    // ---------------------------------------------------------------
    // Чтение файла
    // ---------------------------------------------------------------

    /**
     * Читает CSV: кодировка UTF-8 или Windows-1251, разделитель «;», «,» или табуляция
     *
     * @param string $path
     *
     * @return array строки файла
     */
    protected function readCsv($path) {
        $content = file_get_contents($path);
        if (substr($content, 0, 3) === "\xEF\xBB\xBF") {
            $content = substr($content, 3);
        }
        if (!mb_check_encoding($content, 'UTF-8')) {
            $content = iconv('CP1251', 'UTF-8//IGNORE', $content);
        }
        $firstLine = strtok($content, "\r\n");
        $delimiter = ';';
        $best = -1;
        foreach (array(';', ',', "\t") as $candidate) {
            $count = substr_count((string) $firstLine, $candidate);
            if ($count > $best) {
                $best = $count;
                $delimiter = $candidate;
            }
        }
        $rows = array();
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $content);
        rewind($stream);
        while (($row = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($stream);
        return ($rows);
    }

    /**
     * Читает первый лист файла .xlsx
     *
     * @param string $path
     *
     * @return array|false строки файла; false, если файл прочитать не удалось
     */
    protected function readXlsx($path) {
        if (!class_exists('ZipArchive')) {
            return (false);
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            return (false);
        }
        // общие строки
        $shared = array();
        $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
        if ($sharedXml !== false) {
            $xml = @simplexml_load_string($sharedXml);
            if ($xml !== false) {
                foreach ($xml->si as $item) {
                    if (isset($item->t)) {
                        $shared[] = (string) $item->t;
                    } else {
                        $text = '';
                        foreach ($item->r as $run) {
                            $text .= (string) $run->t;
                        }
                        $shared[] = $text;
                    }
                }
            }
        }
        // первый лист
        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        if ($sheetXml === false) {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (preg_match('#^xl/worksheets/[^/]+\.xml$#', $name)) {
                    $sheetXml = $zip->getFromIndex($i);
                    break;
                }
            }
        }
        $zip->close();
        if ($sheetXml === false) {
            return (false);
        }
        $xml = @simplexml_load_string($sheetXml);
        if ($xml === false or ! isset($xml->sheetData)) {
            return (false);
        }
        $rows = array();
        foreach ($xml->sheetData->row as $row) {
            $cells = array();
            $position = 0;
            foreach ($row->c as $cell) {
                $ref = (string) $cell['r'];
                if (preg_match('/^([A-Z]+)\d+$/', $ref, $m)) {
                    $position = 0;
                    $letters = $m[1];
                    for ($i = 0; $i < strlen($letters); $i++) {
                        $position = $position * 26 + (ord($letters[$i]) - 64);
                    }
                    $position--;
                }
                $type = (string) $cell['t'];
                if ($type == 's') {
                    $value = isset($shared[(int) $cell->v]) ? $shared[(int) $cell->v] : '';
                } elseif ($type == 'inlineStr') {
                    $value = '';
                    if (isset($cell->is->t)) {
                        $value = (string) $cell->is->t;
                    } elseif (isset($cell->is)) {
                        foreach ($cell->is->r as $run) {
                            $value .= (string) $run->t;
                        }
                    }
                } else {
                    $value = (string) $cell->v;
                    // числа Excel хранит с погрешностью: 54.3 может прийти как 54.299999999999997
                    if ($type != 'str' and is_numeric($value) and strpos($value, '.') !== false) {
                        $value = rtrim(rtrim(number_format((float) $value, 6, '.', ''), '0'), '.');
                    }
                }
                $cells[$position] = $value;
                $position++;
            }
            if (!empty($cells)) {
                $filled = array();
                $last = max(array_keys($cells));
                for ($i = 0; $i <= $last; $i++) {
                    $filled[$i] = isset($cells[$i]) ? $cells[$i] : '';
                }
                $rows[] = $filled;
            } else {
                $rows[] = array();
            }
        }
        return ($rows);
    }

    /**
     * Читает загруженный файл
     *
     * @param string $path
     * @param string $originalName
     *
     * @return array array('rows' => array, 'error' => string)
     */
    public function readFile($path, $originalName) {
        $extension = strtolower(pathinfo((string) $originalName, PATHINFO_EXTENSION));
        if (!is_file($path) or filesize($path) == 0) {
            return (array('rows' => array(), 'error' => __('File is empty or was not uploaded')));
        }
        if (filesize($path) > self::MAX_FILE_SIZE) {
            return (array('rows' => array(), 'error' => __('File is too large, maximum is 5 MB')));
        }
        if ($extension == 'xlsx') {
            $rows = $this->readXlsx($path);
            if ($rows === false) {
                return (array('rows' => array(), 'error' => __('Cannot read this Excel file, save it as .xlsx or CSV')));
            }
        } elseif ($extension == 'csv' or $extension == 'txt') {
            $rows = $this->readCsv($path);
        } else {
            return (array('rows' => array(), 'error' => __('Only .xlsx and .csv files are supported')));
        }
        if (sizeof($rows) < 2) {
            return (array('rows' => array(), 'error' => __('File must contain a header row and at least one data row')));
        }
        if (sizeof($rows) - 1 > self::MAX_ROWS) {
            return (array('rows' => array(), 'error' => __('Too many rows in file, maximum is') . ' ' . self::MAX_ROWS));
        }
        return (array('rows' => $rows, 'error' => ''));
    }

    // ---------------------------------------------------------------
    // Проверка файла
    // ---------------------------------------------------------------

    /**
     * Приводит телефон из файла к виду +380XXXXXXXXX
     *
     * @param string $raw
     *
     * @return string пустая строка, если номер не распознан
     */
    protected static function importMobile($raw) {
        $digits = preg_replace('/[^0-9]/', '', (string) $raw);
        if (strlen($digits) == 9) {
            // Excel отбросил ведущий ноль
            return ('+380' . $digits);
        }
        return (self::normalizeMobile($raw));
    }

    /**
     * Проверяет строки файла и готовит план импорта
     *
     * @param int $agentId
     * @param int $defaultCityId город для файла без колонки «Місто»
     * @param string $dateFrom с какой даты начислять
     * @param bool $createAddress создавать недостающие улицы и дома
     * @param array $rows строки файла, первая — заголовки
     *
     * @return array план: error, items, newStreets, newBuilds, unknownColumns, счётчики
     */
    public function analyze($agentId, $defaultCityId, $dateFrom, $createAddress, $rows) {
        $plan = array(
            'error' => '',
            'agentid' => intval($agentId),
            'date_from' => trim((string) $dateFrom),
            'admin' => whoami(),
            'created_at' => time(),
            'items' => array(),
            'newStreets' => array(),
            'newBuilds' => array(),
            'unknownColumns' => array(),
            'countNew' => 0,
            'countExists' => 0,
            'countErrors' => 0,
            'debtCents' => 0,
        );
        if (!isset($this->agents[$plan['agentid']])) {
            $plan['error'] = __('OSBB is not selected');
            return ($plan);
        }
        if (!self::isDate($plan['date_from'])) {
            $plan['error'] = __('Start date must be in YYYY-MM-DD format');
            return ($plan);
        }
        $setup = $this->checkSetup();
        if (!empty($setup)) {
            $plan['error'] = implode(' ', $setup);
            return ($plan);
        }
        $header = $this->mapHeader($rows[0]);
        if (!empty($header['missing'])) {
            $plan['error'] = __('Required columns are missing in file') . ': ' . implode(', ', $header['missing']);
            return ($plan);
        }
        $plan['unknownColumns'] = $header['unknown'];
        $map = $header['map'];

        // справочники адресов
        $cities = array();
        $citiesRaw = simple_queryall("SELECT `id`,`cityname` FROM `city`");
        if (!empty($citiesRaw)) {
            foreach ($citiesRaw as $each) {
                $cities[self::norm($each['cityname'])] = $each['id'];
            }
        }
        $defaultCityId = intval($defaultCityId);
        if (!isset($map['city']) and ! in_array($defaultCityId, $cities)) {
            $plan['error'] = __('City is not selected');
            return ($plan);
        }
        $streets = array();
        $streetsRaw = simple_queryall("SELECT `id`,`cityid`,`streetname` FROM `street`");
        if (!empty($streetsRaw)) {
            foreach ($streetsRaw as $each) {
                $streets[$each['cityid']][self::norm($each['streetname'])] = $each['id'];
            }
        }
        $builds = array();
        $buildsRaw = simple_queryall("SELECT `id`,`streetid`,`buildnum` FROM `build`");
        if (!empty($buildsRaw)) {
            foreach ($buildsRaw as $each) {
                $builds[$each['streetid']][self::norm($each['buildnum'])] = $each['id'];
            }
        }
        $apts = array();
        $aptsRaw = simple_queryall("SELECT `apt`.`buildid`,`apt`.`apt` FROM `apt` INNER JOIN `address` ON `address`.`aptid`=`apt`.`id`");
        if (!empty($aptsRaw)) {
            foreach ($aptsRaw as $each) {
                $apts[$each['buildid']][self::norm($each['apt'])] = true;
            }
        }
        $categories = array();
        foreach ($this->categories as $id => $each) {
            if ($each['active']) {
                $categories[self::norm($each['name'])] = $id;
                $categories[self::norm($each['code'])] = $id;
            }
        }
        $existingAccounts = array();
        $accountsRaw = simple_queryall("SELECT `account`,`parent_login` FROM `" . self::TABLE_PREMISES . "` WHERE `agentid`=" . $this->q($plan['agentid']) . " AND `account` IS NOT NULL");
        if (!empty($accountsRaw)) {
            foreach ($accountsRaw as $each) {
                $existingAccounts[mb_strtoupper($each['account'], 'UTF-8')] = empty($each['parent_login']);
            }
        }

        $cell = function ($row, $field) use ($map) {
            return ((isset($map[$field]) and isset($row[$map[$field]])) ? trim(preg_replace('/\s+/u', ' ', (string) $row[$map[$field]])) : '');
        };
        $seenAccounts = array();
        $seenPremises = array();

        for ($index = 1; $index < sizeof($rows); $index++) {
            $row = $rows[$index];
            $nonEmpty = false;
            foreach ($row as $value) {
                if (trim((string) $value) !== '') {
                    $nonEmpty = true;
                    break;
                }
            }
            if (!$nonEmpty) {
                continue;
            }
            $errors = array();
            $item = array(
                'row' => $index + 1,
                'status' => 'new',
                'errors' => array(),
                'account' => $cell($row, 'account'),
                'cityid' => $defaultCityId,
                'street' => $cell($row, 'street'),
                'streetid' => 0,
                'build' => $cell($row, 'build'),
                'buildid' => 0,
                'entrance' => $cell($row, 'entrance'),
                'floor' => $cell($row, 'floor'),
                'apt' => $cell($row, 'apt'),
                'category' => $cell($row, 'category'),
                'category_id' => 0,
                'area' => $cell($row, 'area'),
                'realname' => $cell($row, 'realname'),
                'mobile' => $cell($row, 'mobile'),
                'email' => $cell($row, 'email'),
                'debt' => $cell($row, 'debt'),
                'debtCents' => 0,
                'parent' => $cell($row, 'parent'),
                'note' => $cell($row, 'note'),
            );

            // адрес
            if (isset($map['city'])) {
                $cityName = self::norm($cell($row, 'city'));
                if ($cityName === '' and in_array($defaultCityId, $cities)) {
                    $item['cityid'] = $defaultCityId;
                } elseif (isset($cities[$cityName])) {
                    $item['cityid'] = intval($cities[$cityName]);
                } else {
                    $errors[] = __('City not found') . ': ' . $cell($row, 'city');
                }
            }
            if ($item['street'] === '') {
                $errors[] = __('Street is required');
            }
            if ($item['build'] === '') {
                $errors[] = __('Building number is required');
            }
            if ($item['apt'] === '') {
                $errors[] = __('Premise number is required');
            } elseif (mb_strlen($item['apt'], 'UTF-8') > self::APT_MAX_LEN) {
                $errors[] = __('Premise number is too long, maximum is') . ' ' . self::APT_MAX_LEN;
            }
            $streetKey = self::norm($item['street']);
            $buildKey = self::norm($item['build']);
            if ($item['street'] !== '' and $item['build'] !== '' and empty($errors)) {
                if (isset($streets[$item['cityid']][$streetKey])) {
                    $item['streetid'] = intval($streets[$item['cityid']][$streetKey]);
                    if (isset($builds[$item['streetid']][$buildKey])) {
                        $item['buildid'] = intval($builds[$item['streetid']][$buildKey]);
                    }
                }
                if (empty($item['streetid'])) {
                    if ($createAddress) {
                        $plan['newStreets'][$item['cityid'] . '|' . $streetKey] = array('cityid' => $item['cityid'], 'name' => $item['street']);
                    } else {
                        $errors[] = __('Street not found') . ': ' . $item['street'];
                    }
                }
                if (empty($item['buildid']) and ( !empty($item['streetid']) or $createAddress)) {
                    if ($createAddress) {
                        $plan['newBuilds'][$item['cityid'] . '|' . $streetKey . '|' . $buildKey] = array('cityid' => $item['cityid'], 'street' => $item['street'], 'num' => $item['build']);
                    } else {
                        $errors[] = __('Building not found') . ': ' . $item['street'] . ' ' . $item['build'];
                    }
                }
                // уже есть в базе — пропускается
                if (!empty($item['buildid']) and isset($apts[$item['buildid']][self::norm($item['apt'])])) {
                    $item['status'] = 'exists';
                }
                $premiseKey = $item['cityid'] . '|' . $streetKey . '|' . $buildKey . '|' . self::norm($item['apt']);
                if (isset($seenPremises[$premiseKey])) {
                    $errors[] = __('Same premise is repeated in file, first row') . ' ' . $seenPremises[$premiseKey];
                } else {
                    $seenPremises[$premiseKey] = $item['row'];
                }
            }

            if ($item['status'] == 'exists' and empty($errors)) {
                $plan['countExists'] ++;
                $plan['items'][] = $item;
                continue;
            }

            // категория
            $categoryKey = self::norm($item['category']);
            if (isset($categories[$categoryKey])) {
                $item['category_id'] = intval($categories[$categoryKey]);
            } else {
                $errors[] = __('Category not found') . ': ' . $item['category'];
            }

            // номер лицевого счёта: Excel мог отбросить ведущие нули
            if ($item['account'] !== '' and preg_match('/^\d+$/', $item['account']) and strlen($item['account']) < $this->accountMinLength) {
                $item['account'] = str_pad($item['account'], $this->accountMinLength, '0', STR_PAD_LEFT);
            }
            if ($item['account'] !== '') {
                $accountKey = mb_strtoupper($item['account'], 'UTF-8');
                if (isset($seenAccounts[$accountKey])) {
                    $errors[] = __('Same account number is repeated in file, first row') . ' ' . $seenAccounts[$accountKey];
                } else {
                    $seenAccounts[$accountKey] = $item['row'];
                }
            }

            // телефон и долг
            if ($item['mobile'] !== '') {
                $mobile = self::importMobile($item['mobile']);
                if ($mobile === '') {
                    $errors[] = __('Mobile number is not recognized') . ': ' . $item['mobile'];
                } else {
                    $item['mobile'] = $mobile;
                }
            }
            if ($item['debt'] !== '') {
                $cents = self::parseMoneyCents($item['debt']);
                if ($cents === false) {
                    $errors[] = __('Debt must be a number, negative means overpayment') . ': ' . $item['debt'];
                } else {
                    $item['debtCents'] = $cents;
                }
            }
            if ($item['email'] !== '' and ! filter_var($item['email'], FILTER_VALIDATE_EMAIL)) {
                $errors[] = __('Wrong email format') . ': ' . $item['email'];
            }

            // площадь, этаж, номер счёта, даты — общими правилами помещения
            if (!empty($item['category_id'])) {
                $checked = $this->validatePremiseData(array(
                    'account' => ($item['account'] === '') ? 'auto' : $item['account'],
                    'agentid' => $plan['agentid'],
                    'category_id' => $item['category_id'],
                    'area' => $item['area'],
                    'floor' => $item['floor'],
                    'date_from' => $plan['date_from'],
                ));
                foreach ($checked['errors'] as $eachError) {
                    if ($item['account'] === '' and strpos($eachError, __('Account number must contain only letters and digits, allowed length')) === 0) {
                        continue; // пустой номер будет выдан автоматически при создании
                    }
                    $errors[] = $eachError;
                }
            }

            if (!empty($errors)) {
                $item['status'] = 'error';
                $item['errors'] = $errors;
                $plan['countErrors'] ++;
            } else {
                $plan['countNew'] ++;
                $plan['debtCents'] += $item['debtCents'];
            }
            $plan['items'][] = $item;
        }

        // связанные квартиры для кладовок: счёт должен быть в базе или в этом файле
        $fileAccounts = array();
        foreach ($plan['items'] as $item) {
            if ($item['status'] == 'new' and $item['account'] !== '' and $item['parent'] === '') {
                $fileAccounts[mb_strtoupper($item['account'], 'UTF-8')] = true;
            }
        }
        foreach ($plan['items'] as $key => $item) {
            if ($item['status'] != 'new' or $item['parent'] === '') {
                continue;
            }
            $parent = $item['parent'];
            if (preg_match('/^\d+$/', $parent) and strlen($parent) < $this->accountMinLength) {
                $parent = str_pad($parent, $this->accountMinLength, '0', STR_PAD_LEFT);
            }
            $plan['items'][$key]['parent'] = $parent;
            $parentKey = mb_strtoupper($parent, 'UTF-8');
            $known = (isset($fileAccounts[$parentKey]) or ( isset($existingAccounts[$parentKey]) and $existingAccounts[$parentKey]));
            if (!$known or $parentKey === mb_strtoupper($item['account'], 'UTF-8')) {
                $plan['items'][$key]['status'] = 'error';
                $plan['items'][$key]['errors'] = array(__('Linked apartment account not found') . ': ' . $item['parent']);
                $plan['countErrors'] ++;
                $plan['countNew'] --;
                $plan['debtCents'] -= $item['debtCents'];
            }
        }
        if ($plan['countNew'] == 0) {
            $plan['newStreets'] = array();
            $plan['newBuilds'] = array();
        }
        return ($plan);
    }

    // ---------------------------------------------------------------
    // Хранение проверенного плана между шагами
    // ---------------------------------------------------------------

    /**
     * Путь к файлу плана по его коду
     *
     * @param string $token
     *
     * @return string пустая строка для неверного кода
     */
    protected function planPath($token) {
        if (!preg_match('/^[a-f0-9]{32}$/', (string) $token)) {
            return ('');
        }
        return (rtrim(sys_get_temp_dir(), '/') . '/' . self::PLAN_PREFIX . $token . '.json');
    }

    /**
     * Сохраняет план и возвращает его код
     *
     * @param array $plan
     *
     * @return string
     */
    public function savePlan($plan) {
        // уборка старых неподтверждённых планов
        foreach (glob(rtrim(sys_get_temp_dir(), '/') . '/' . self::PLAN_PREFIX . '*.json') as $old) {
            if (filemtime($old) < time() - self::PLAN_TTL_HOURS * 3600) {
                @unlink($old);
            }
        }
        $token = bin2hex(random_bytes(16));
        $path = $this->planPath($token);
        file_put_contents($path, json_encode($plan));
        @chmod($path, 0600);
        return ($token);
    }

    /**
     * Забирает сохранённый план: файл удаляется, поэтому план нельзя выполнить дважды
     *
     * @param string $token
     *
     * @return array пустой массив, если плана нет или он создан другим администратором
     */
    public function takePlan($token) {
        $path = $this->planPath($token);
        if ($path === '' or ! is_file($path)) {
            return (array());
        }
        $plan = json_decode(file_get_contents($path), true);
        @unlink($path);
        if (!is_array($plan) or ! isset($plan['admin']) or $plan['admin'] !== whoami()) {
            return (array());
        }
        return ($plan);
    }

    // ---------------------------------------------------------------
    // Выполнение
    // ---------------------------------------------------------------

    /**
     * Создаёт помещения по проверенному плану
     *
     * @param array $plan
     *
     * @return array array('created' => int, 'debtCents' => int, 'failed' => array(строка => ошибки), 'streets' => int, 'builds' => int)
     */
    public function execute($plan) {
        @set_time_limit(0);
        ignore_user_abort(true);
        $result = array('created' => 0, 'debtCents' => 0, 'failed' => array(), 'streets' => 0, 'builds' => 0);
        $agentId = intval($plan['agentid']);
        $period = substr($plan['date_from'], 0, 7);
        $admin = whoami();

        // недостающие улицы и дома
        foreach ($plan['newStreets'] as $each) {
            $exists = simple_query("SELECT `id` FROM `street` WHERE `cityid`=" . $this->q(intval($each['cityid'])) . " AND LOWER(`streetname`)=LOWER(" . $this->q($each['name']) . ")");
            if (empty($exists)) {
                zb_AddressCreateStreet($each['cityid'], $each['name'], '');
                $result['streets'] ++;
            }
        }
        $streetIds = array();
        $streetsRaw = simple_queryall("SELECT `id`,`cityid`,`streetname` FROM `street`");
        if (!empty($streetsRaw)) {
            foreach ($streetsRaw as $each) {
                $streetIds[$each['cityid'] . '|' . self::norm($each['streetname'])] = $each['id'];
            }
        }
        foreach ($plan['newBuilds'] as $each) {
            $streetKey = $each['cityid'] . '|' . self::norm($each['street']);
            if (!isset($streetIds[$streetKey])) {
                continue;
            }
            $exists = simple_query("SELECT `id` FROM `build` WHERE `streetid`=" . $this->q($streetIds[$streetKey]) . " AND LOWER(`buildnum`)=LOWER(" . $this->q($each['num']) . ")");
            if (empty($exists)) {
                zb_AddressCreateBuild($streetIds[$streetKey], $each['num']);
                $result['builds'] ++;
            }
        }
        $buildIds = array();
        $buildsRaw = simple_queryall("SELECT `id`,`streetid`,`buildnum` FROM `build`");
        if (!empty($buildsRaw)) {
            foreach ($buildsRaw as $each) {
                $buildIds[$each['streetid'] . '|' . self::norm($each['buildnum'])] = $each['id'];
            }
        }

        // сначала помещения без связи, затем кладовки со связью
        $ordered = array();
        foreach ($plan['items'] as $item) {
            if ($item['status'] == 'new' and $item['parent'] === '') {
                $ordered[] = $item;
            }
        }
        foreach ($plan['items'] as $item) {
            if ($item['status'] == 'new' and $item['parent'] !== '') {
                $ordered[] = $item;
            }
        }

        foreach ($ordered as $item) {
            $streetKey = $item['cityid'] . '|' . self::norm($item['street']);
            $buildId = 0;
            if (isset($streetIds[$streetKey]) and isset($buildIds[$streetIds[$streetKey] . '|' . self::norm($item['build'])])) {
                $buildId = $buildIds[$streetIds[$streetKey] . '|' . self::norm($item['build'])];
            }
            $parentLogin = '';
            if ($item['parent'] !== '') {
                $parentRow = simple_query("SELECT `login` FROM `" . self::TABLE_PREMISES . "` WHERE `agentid`=" . $this->q($agentId) . " AND `account`=" . $this->q($item['parent']));
                if (empty($parentRow)) {
                    $result['failed'][$item['row']] = array(__('Linked apartment account not found') . ': ' . $item['parent']);
                    continue;
                }
                $parentLogin = $parentRow['login'];
            }
            $registration = $this->registerPremise(array(
                'account' => $item['account'],
                'agentid' => $agentId,
                'buildid' => $buildId,
                'entrance' => $item['entrance'],
                'floor' => $item['floor'],
                'apt' => $item['apt'],
                'category_id' => $item['category_id'],
                'area' => $item['area'],
                'realname' => $item['realname'],
                'mobile' => $item['mobile'],
                'email' => $item['email'],
                'date_from' => $plan['date_from'],
                'date_to' => '',
                'parent_login' => $parentLogin,
                'note' => $item['note'],
            ));
            if (!empty($registration['errors'])) {
                $result['failed'][$item['row']] = $registration['errors'];
                continue;
            }
            $result['created'] ++;
            if ($item['debtCents'] != 0) {
                nr_query("INSERT INTO `" . self::TABLE_CHARGES . "` (`period`,`agentid`,`login`,`type`,`base`,`rate`,`amount`,`note`,`created`,`admin`,`regular_key`,`applied`,`cancelled`) VALUES ("
                        . $this->q($period) . "," . $this->q($agentId) . "," . $this->q($registration['login']) . ",'opening',0,0,"
                        . $this->q(self::centsToStr($item['debtCents'])) . "," . $this->q(__('Import')) . "," . $this->q(curdatetime()) . "," . $this->q($admin) . ",NULL,0,0)");
                $result['debtCents'] += $item['debtCents'];
            }
        }
        $this->applyPending();
        log_register('OSBB IMPORT AGENT [' . $agentId . '] CREATED `' . $result['created'] . '` FAILED `' . sizeof($result['failed']) . '` DEBT `' . self::centsToStr($result['debtCents']) . '`');
        return ($result);
    }

    // ---------------------------------------------------------------
    // Шаблон файла
    // ---------------------------------------------------------------

    /**
     * Отдаёт шаблон файла импорта в CSV и завершает работу
     *
     * @return void
     */
    public function sendTemplate() {
        $names = array();
        foreach ($this->categories as $each) {
            if ($each['active']) {
                $names[$each['code']] = $each['name'];
            }
        }
        $apt = isset($names['apt']) ? $names['apt'] : reset($names);
        $commercial = isset($names['commercial']) ? $names['commercial'] : $apt;
        $storage = isset($names['storage']) ? $names['storage'] : $apt;
        $rows = array(
            array_values($this->templateHeaders()),
            array('000101', 'Садова', '12', '1', '3', '17', $apt, '54,3', 'Шевченко Олена Іванівна', '0501112233', 'olena@example.com', '461,55', '', ''),
            array('000102', 'Садова', '12', '', '0', 'Н1', $commercial, '80', 'ТОВ Ромашка', '', '', '0', '', ''),
            array('000103', 'Садова', '12', '', '', 'К12', $storage, '4', 'Шевченко Олена Іванівна', '', '', '-50', '000101', ''),
        );
        $lines = array();
        foreach ($rows as $row) {
            $cells = array();
            foreach ($row as $value) {
                $cells[] = '"' . str_replace('"', '""', (string) $value) . '"';
            }
            $lines[] = implode(';', $cells);
        }
        $content = "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="osbb_import_template.csv"');
        header('Content-Length: ' . strlen($content));
        die($content);
    }

    // ---------------------------------------------------------------
    // Экраны
    // ---------------------------------------------------------------

    /**
     * Кнопки разделов модуля, с разделом импорта
     *
     * @return string
     */
    public function renderControls() {
        $result = parent::renderControls();
        if (cfr(self::RIGHT_IMPORT)) {
            $delimiter = wf_delimiter();
            if (substr($result, -strlen($delimiter)) == $delimiter) {
                $result = substr($result, 0, -strlen($delimiter));
            }
            $result .= wf_Link(self::URL_ME . '&action=import', wf_img('skins/icon_download.png') . ' ' . __('OSBB import'), false, 'ubButton');
            $result .= $delimiter;
        }
        return ($result);
    }

    /**
     * Форма загрузки файла
     *
     * @return string
     */
    public function renderImportForm() {
        $problems = $this->checkSetup();
        if (!empty($problems)) {
            return ($this->renderErrors($problems));
        }
        $cities = array();
        $citiesRaw = simple_queryall("SELECT `id`,`cityname` FROM `city` ORDER BY `cityname`");
        if (!empty($citiesRaw)) {
            foreach ($citiesRaw as $each) {
                $cities[$each['id']] = $each['cityname'];
            }
        }
        if (empty($cities)) {
            return ($this->messages->getStyledMessage(__('No cities found, create a city first'), 'warning'));
        }
        $categoryNames = array();
        foreach ($this->categories as $each) {
            if ($each['active']) {
                $categoryNames[] = $each['name'];
            }
        }
        $result = $this->messages->getStyledMessage(__('File columns') . ': ' . $this->h(implode(', ', $this->templateHeaders())) . '. '
                . __('Required columns') . ': ' . $this->h('Вулиця, Будинок, Номер приміщення, Категорія, Площа') . '.', 'info');
        $result .= $this->messages->getStyledMessage(__('Category values') . ': ' . $this->h(implode(', ', $categoryNames)) . '. '
                . __('Debt is positive, overpayment is negative. Empty account number is assigned automatically.'), 'info');
        $result .= wf_Link(self::URL_ME . '&action=import&template=csv', wf_img('skins/excel.gif') . ' ' . __('Download file template'), false, 'ubButton') . wf_delimiter();

        $inputs = wf_HiddenInput('osbbimportupload', 'true');
        $inputs .= wf_Selector('agentid', $this->agentsSelector(), __('OSBB'), '', true);
        $inputs .= wf_Selector('cityid', $cities, __('City') . ' (' . __('if file has no city column') . ')', '', true);
        $inputs .= wf_TextInput('date_from', __('Charge from date') . ' (' . __('YYYY-MM-DD') . ')', date('Y-m-01'), true, 10);
        $inputs .= wf_CheckInput('createaddress', __('Create missing streets and buildings'), true, true);
        $inputs .= wf_tag('input', false, '', 'type="file" name="osbbimportfile" accept=".xlsx,.csv"') . wf_tag('br') . wf_tag('br');
        $inputs .= wf_Submit(__('Check file'));
        $result .= wf_Form(self::URL_ME . '&action=import', 'POST', $inputs, 'glamour', '', '', '', 'enctype="multipart/form-data"');
        $result .= wf_CleanDiv();
        return ($result);
    }

    /**
     * Результат проверки файла с кнопкой подтверждения
     *
     * @param array $plan
     * @param string $token код сохранённого плана; пустой, если импортировать нечего
     *
     * @return string
     */
    public function renderPlan($plan, $token) {
        $result = '';
        $agentName = isset($this->agents[$plan['agentid']]) ? $this->agents[$plan['agentid']]['contrname'] : '';
        $result .= wf_tag('h3') . $this->h($agentName) . ', ' . __('Charge from date') . ' ' . $this->h($plan['date_from']) . wf_tag('h3', true);
        $result .= $this->messages->getStyledMessage(__('New premises') . ': ' . $plan['countNew'] . ', ' . __('opening debt total') . ': ' . self::centsToStr($plan['debtCents']), 'success');
        if ($plan['countExists'] > 0) {
            $result .= $this->messages->getStyledMessage(__('Already exist and will be skipped') . ': ' . $plan['countExists'], 'info');
        }
        if ($plan['countErrors'] > 0) {
            $result .= $this->messages->getStyledMessage(__('Rows with errors, will not be imported') . ': ' . $plan['countErrors'], 'error');
        }
        if (!empty($plan['unknownColumns'])) {
            $result .= $this->messages->getStyledMessage(__('Unknown columns are ignored') . ': ' . $this->h(implode(', ', $plan['unknownColumns'])), 'warning');
        }
        if (!empty($plan['newStreets'])) {
            $names = array();
            foreach ($plan['newStreets'] as $each) {
                $names[] = $each['name'];
            }
            $result .= $this->messages->getStyledMessage(__('Streets to be created') . ': ' . $this->h(implode(', ', $names)), 'warning');
        }
        if (!empty($plan['newBuilds'])) {
            $names = array();
            foreach ($plan['newBuilds'] as $each) {
                $names[] = $each['street'] . ' ' . $each['num'];
            }
            $result .= $this->messages->getStyledMessage(__('Buildings to be created') . ': ' . $this->h(implode(', ', $names)), 'warning');
        }

        if ($plan['countNew'] > 0 and $token !== '') {
            $inputs = wf_HiddenInput('osbbimportconfirm', $token) . wf_Submit(__('Import new premises') . ': ' . $plan['countNew']);
            $result .= wf_Form(self::URL_ME . '&action=import', 'POST', $inputs, 'glamour') . wf_CleanDiv();
        }

        // строки с ошибками
        if ($plan['countErrors'] > 0) {
            $result .= wf_tag('h3') . __('Rows with errors') . wf_tag('h3', true);
            $cells = wf_TableCell(__('Row')) . wf_TableCell(__('Address')) . wf_TableCell(__('Error'));
            $rows = wf_TableRow($cells, 'row1');
            foreach ($plan['items'] as $item) {
                if ($item['status'] != 'error') {
                    continue;
                }
                $cells = wf_TableCell($item['row']) . wf_TableCell($this->h($item['street'] . ' ' . $item['build'] . '/' . $item['apt']))
                        . wf_TableCell($this->h(implode('; ', $item['errors'])));
                $rows .= wf_TableRow($cells, 'row3');
            }
            $result .= wf_TableBody($rows, '100%', '0', '');
        }

        // новые помещения
        if ($plan['countNew'] > 0) {
            $result .= wf_tag('h3') . __('New premises') . wf_tag('h3', true);
            $cells = wf_TableCell(__('Row')) . wf_TableCell(__('Account')) . wf_TableCell(__('Address')) . wf_TableCell(__('Floor')) . wf_TableCell(__('Category'))
                    . wf_TableCell(__('Area') . ', ' . __('sq.m')) . wf_TableCell(__('Real Name')) . wf_TableCell(__('Mobile')) . wf_TableCell(__('Debt'))
                    . wf_TableCell(__('Linked apartment account'));
            $rows = wf_TableRow($cells, 'row1');
            foreach ($plan['items'] as $item) {
                if ($item['status'] != 'new') {
                    continue;
                }
                $categoryName = isset($this->categories[$item['category_id']]) ? $this->categories[$item['category_id']]['name'] : '';
                $cells = wf_TableCell($item['row']) . wf_TableCell($this->h(($item['account'] === '') ? __('auto') : $item['account']))
                        . wf_TableCell($this->h($item['street'] . ' ' . $item['build'] . '/' . $item['apt'])) . wf_TableCell($this->h($item['floor']))
                        . wf_TableCell($this->h($categoryName)) . wf_TableCell($this->h($item['area'])) . wf_TableCell($this->h($item['realname']))
                        . wf_TableCell($this->h($item['mobile'])) . wf_TableCell(self::centsToStr($item['debtCents'])) . wf_TableCell($this->h($item['parent']));
                $rows .= wf_TableRow($cells, 'row5');
            }
            $result .= wf_TableBody($rows, '100%', '0', 'sortable');
        }
        return ($result);
    }

    /**
     * Итог выполненного импорта
     *
     * @param array $outcome
     *
     * @return string
     */
    public function renderOutcome($outcome) {
        $result = $this->messages->getStyledMessage(__('Premises created') . ': ' . $outcome['created'] . ', ' . __('opening debt total') . ': ' . self::centsToStr($outcome['debtCents']), 'success');
        if ($outcome['streets'] > 0 or $outcome['builds'] > 0) {
            $result .= $this->messages->getStyledMessage(__('Streets created') . ': ' . $outcome['streets'] . ', ' . __('buildings created') . ': ' . $outcome['builds'], 'info');
        }
        if (!empty($outcome['failed'])) {
            $cells = wf_TableCell(__('Row')) . wf_TableCell(__('Error'));
            $rows = wf_TableRow($cells, 'row1');
            foreach ($outcome['failed'] as $rowNumber => $errors) {
                $rows .= wf_TableRow(wf_TableCell($rowNumber) . wf_TableCell($this->h(implode('; ', $errors))), 'row3');
            }
            $result .= $this->messages->getStyledMessage(__('Rows that were not imported') . ': ' . sizeof($outcome['failed']), 'error');
            $result .= wf_TableBody($rows, '100%', '0', '');
        }
        return ($result);
    }
}
