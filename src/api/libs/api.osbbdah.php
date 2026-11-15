<?php

/**
 * Модуль «ОСББ»: обмен реестром помещений с сервисом «Дах» (dah-online.com).
 *
 * «Дах» принимает дом по шаблону technical-information.xlsx: лист «1», в ячейке A1 — название,
 * адрес и реквизиты, в строке 4 — заголовки, с строки 5 — помещения:
 * ПІБ Власника, Телефон, Тип приміщення, № приміщення, Тип корпусу, Номер корпусу, Поверх, Площа.
 * Модуль выгружает реестр ОСББ в этот вид и загружает файл такого вида в свой реестр.
 * Справа от колонок шаблона модуль добавляет две свои: лицевой счёт и долг.
 */
class OsbbDah extends OsbbBank {

    /**
     * Строка заголовков и первая строка данных в шаблоне «Даха» (нумерация с 1)
     */
    const DAH_HEADER_ROW = 4;

    /**
     * Типы помещений шаблона «Даха» => код категории модуля
     *
     * @return array
     */
    protected static function dahTypes() {
        return (array(
            'квартира' => 'apt',
            'нежитлове приміщення' => 'commercial',
            'комора' => 'storage',
            'паркомісце' => 'parking',
            'гараж' => 'parking',
        ));
    }

    /**
     * Код категории модуля => тип помещения шаблона «Даха»
     *
     * @return array
     */
    protected static function dahTypeByCode() {
        return (array(
            'apt' => 'Квартира',
            'commercial' => 'Нежитлове приміщення',
            'storage' => 'Комора',
            'storage_tech' => 'Комора',
            'parking' => 'Паркомісце',
        ));
    }

    // ---------------------------------------------------------------
    // Выгрузка в «Дах»
    // ---------------------------------------------------------------

    /**
     * Строки реестра ОСББ в виде шаблона «Даха»
     *
     * @param int $agentId
     *
     * @return array array('rows' => array, 'skipped' => array(описание), 'title' => string)
     */
    public function buildDahRows($agentId) {
        $agentId = intval($agentId);
        $result = array('rows' => array(), 'skipped' => array(), 'title' => '');
        if (!isset($this->agents[$agentId])) {
            return ($result);
        }
        $agent = $this->agents[$agentId];
        $parts = array($agent['contrname']);
        if (trim((string) $agent['juraddr']) !== '') {
            $parts[] = trim($agent['juraddr']);
        }
        if (trim((string) $agent['edrpo']) !== '') {
            $parts[] = 'ЄДРПОУ ' . trim($agent['edrpo']);
        }
        if (trim((string) $agent['bankacc']) !== '') {
            $parts[] = 'р/р ' . trim($agent['bankacc']) . ((trim((string) $agent['bankname']) !== '') ? ' в ' . trim($agent['bankname']) : '');
        }
        $result['title'] = implode(', ', $parts);

        $premises = simple_queryall("SELECT `p`.`login`,`p`.`account`,`p`.`area`,`p`.`floor`,`p`.`date_to`,`c`.`code` AS `catcode`,`c`.`name` AS `catname`,"
                . "`apt`.`apt`,`apt`.`entrance`,`build`.`buildnum`,`realname`.`realname`,`u`.`Cash` "
                . "FROM `" . self::TABLE_PREMISES . "` `p` INNER JOIN `users` `u` ON `u`.`login`=`p`.`login` "
                . "LEFT JOIN `" . self::TABLE_CATEGORIES . "` `c` ON `c`.`id`=`p`.`category_id` "
                . "LEFT JOIN `address` ON `address`.`login`=`p`.`login` LEFT JOIN `apt` ON `address`.`aptid`=`apt`.`id` "
                . "LEFT JOIN `build` ON `apt`.`buildid`=`build`.`id` LEFT JOIN `realname` ON `realname`.`login`=`p`.`login` "
                . "WHERE `p`.`agentid`=" . $this->q($agentId) . " ORDER BY `build`.`buildnum`, CAST(`apt`.`apt` AS UNSIGNED), `apt`.`apt`");
        if (empty($premises)) {
            return ($result);
        }
        $mobiles = array();
        $phonesRaw = simple_queryall("SELECT `login`,`mobile` FROM `phones` WHERE `mobile`<>''");
        if (!empty($phonesRaw)) {
            foreach ($phonesRaw as $each) {
                $mobiles[$each['login']] = $each['mobile'];
            }
        }
        $builds = array();
        foreach ($premises as $each) {
            $builds[(string) $each['buildnum']] = true;
        }
        $manyBuilds = (sizeof($builds) > 1);
        $types = self::dahTypeByCode();
        $today = date('Y-m-d');
        foreach ($premises as $each) {
            $label = trim($each['buildnum'] . '/' . $each['apt'], '/') . ' (' . $each['account'] . ')';
            if (!empty($each['date_to']) and $each['date_to'] < $today) {
                $result['skipped'][] = $label . ': ' . __('premise is out of service');
                continue;
            }
            if (!isset($types[$each['catcode']])) {
                // договоры с фиксированной суммой и свои категории помещениями «Даха» не являются
                $result['skipped'][] = $label . ': ' . __('category has no match in the Dah template') . ' — ' . $each['catname'];
                continue;
            }
            // если домов несколько, в «корпус» идёт номер дома; иначе — подъезд, когда он указан
            if ($manyBuilds or trim((string) $each['entrance']) === '') {
                $blockType = 'Корпус';
                $blockNumber = (string) $each['buildnum'];
            } else {
                $blockType = "Під'їзд";
                $blockNumber = trim((string) $each['entrance']);
            }
            $result['rows'][] = array(
                'realname' => trim((string) $each['realname']),
                'mobile' => isset($mobiles[$each['login']]) ? $mobiles[$each['login']] : '',
                'type' => $types[$each['catcode']],
                'apt' => (string) $each['apt'],
                'blocktype' => $blockType,
                'blocknumber' => $blockNumber,
                'floor' => intval($each['floor']),
                'area' => (float) $each['area'],
                'account' => (string) $each['account'],
                'debt' => -self::sqlCents($each['Cash']) / 100,
            );
        }
        return ($result);
    }

    /**
     * Ячейка листа XLSX
     *
     * @param string $ref адрес, например B5
     * @param mixed $value
     * @param int $style номер стиля из styles.xml
     * @param bool $numeric
     *
     * @return string
     */
    protected static function xlsxCell($ref, $value, $style = 0, $numeric = false) {
        if ($numeric) {
            return ('<c r="' . $ref . '" s="' . $style . '"><v>' . $value . '</v></c>');
        }
        if ((string) $value === '') {
            return ('<c r="' . $ref . '" s="' . $style . '"/>');
        }
        return ('<c r="' . $ref . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">' . htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</t></is></c>');
    }

    /**
     * Собирает файл XLSX в виде шаблона «Даха»
     *
     * @param array $data результат buildDahRows()
     *
     * @return string|false содержимое файла; false, если в PHP нет расширения zip
     */
    public function buildDahXlsx($data) {
        if (!class_exists('ZipArchive')) {
            return (false);
        }
        // стили: 0 обычный, 1 жирный, 2 жирный на сером, 3 жирный на жёлтом, 4 текст, 5 число с двумя знаками
        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                . '<numFmts count="1"><numFmt numFmtId="164" formatCode="0.00"/></numFmts>'
                . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
                . '<fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
                . '<fill><patternFill patternType="solid"><fgColor rgb="FFCCCCCC"/><bgColor indexed="64"/></patternFill></fill>'
                . '<fill><patternFill patternType="solid"><fgColor rgb="FFFFFF00"/><bgColor indexed="64"/></patternFill></fill></fills>'
                . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
                . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                . '<cellXfs count="6">'
                . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
                . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
                . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
                . '<xf numFmtId="0" fontId="1" fillId="3" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
                . '<xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
                . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
                . '</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
        $rowsXml = '<row r="1">' . self::xlsxCell('A1', $data['title'], 1) . '</row>';
        $rowsXml .= '<row r="2">' . self::xlsxCell('B2', 'Жовтим виділена мінімально-необхідна інформація для реєстрації. Стовпці I та J — додаткові: особовий рахунок і борг (переплата з мінусом) на ' . date('d.m.Y') . '.') . '</row>';
        $headers = array('A' => array('ПІБ Власника', 2), 'B' => array('Телефон', 2), 'C' => array('Тип приміщення', 3), 'D' => array('№ приміщення', 3),
            'E' => array('Тип корпусу', 2), 'F' => array('Номер корпусу', 2), 'G' => array('Поверх', 2), 'H' => array('Площа', 3),
            'I' => array('Особовий рахунок', 2), 'J' => array('Борг, грн', 2));
        $rowsXml .= '<row r="' . self::DAH_HEADER_ROW . '">';
        foreach ($headers as $col => $header) {
            $rowsXml .= self::xlsxCell($col . self::DAH_HEADER_ROW, $header[0], $header[1]);
        }
        $rowsXml .= '</row>';
        $line = self::DAH_HEADER_ROW;
        foreach ($data['rows'] as $each) {
            $line++;
            $rowsXml .= '<row r="' . $line . '">'
                    . self::xlsxCell('A' . $line, $each['realname'])
                    . self::xlsxCell('B' . $line, $each['mobile'], 4)
                    . self::xlsxCell('C' . $line, $each['type'])
                    . self::xlsxCell('D' . $line, $each['apt'], 4)
                    . self::xlsxCell('E' . $line, $each['blocktype'])
                    . (preg_match('/^\d+$/', $each['blocknumber']) ? self::xlsxCell('F' . $line, $each['blocknumber'], 0, true) : self::xlsxCell('F' . $line, $each['blocknumber'], 4))
                    . self::xlsxCell('G' . $line, $each['floor'], 0, true)
                    . self::xlsxCell('H' . $line, rtrim(rtrim(number_format($each['area'], 2, '.', ''), '0'), '.'), 0, true)
                    . self::xlsxCell('I' . $line, $each['account'], 4)
                    . self::xlsxCell('J' . $line, number_format($each['debt'], 2, '.', ''), 5, true)
                    . '</row>';
        }
        $widths = array(34, 18, 22, 14, 14, 15, 9, 10, 18, 12);
        $cols = '<cols>';
        foreach ($widths as $index => $width) {
            $cols .= '<col min="' . ($index + 1) . '" max="' . ($index + 1) . '" width="' . $width . '" customWidth="1"/>';
        }
        $cols .= '</cols>';
        $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="' . self::DAH_HEADER_ROW . '" topLeftCell="A' . (self::DAH_HEADER_ROW + 1) . '" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
                . $cols . '<sheetData>' . $rowsXml . '</sheetData></worksheet>';
        $files = array(
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="1" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
            'xl/styles.xml' => $styles,
            'xl/worksheets/sheet1.xml' => $sheet,
        );
        $path = tempnam(sys_get_temp_dir(), 'osbbdah');
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            return (false);
        }
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $content = file_get_contents($path);
        @unlink($path);
        return ($content);
    }

    /**
     * Отдаёт файл для «Даха» на скачивание и завершает работу
     *
     * @param int $agentId
     *
     * @return string текст ошибки, если файл собрать не удалось
     */
    public function sendDahFile($agentId) {
        $data = $this->buildDahRows($agentId);
        if (empty($data['rows'])) {
            return (__('Nothing to export'));
        }
        $content = $this->buildDahXlsx($data);
        if ($content === false) {
            return (__('PHP zip extension is required to create XLSX files'));
        }
        log_register('OSBB DAH EXPORT AGENT [' . intval($agentId) . '] ROWS `' . sizeof($data['rows']) . '`');
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="dah_technical-information_' . intval($agentId) . '_' . date('Y-m-d') . '.xlsx"');
        header('Content-Length: ' . strlen($content));
        die($content);
    }

    // ---------------------------------------------------------------
    // Загрузка из «Даха»
    // ---------------------------------------------------------------

    /**
     * Ищет в строках файла заголовки шаблона «Даха»
     *
     * @param array $rows строки файла
     *
     * @return array array('index' => int, 'map' => array(поле => номер колонки)); index −1, если это не шаблон «Даха»
     */
    public function findDahHeader($rows) {
        $names = array(
            'realname' => array('піб власника', 'піб'),
            'mobile' => array('телефон'),
            'type' => array('тип приміщення'),
            'apt' => array('№ приміщення', 'номер приміщення'),
            'blocktype' => array('тип корпусу'),
            'blocknumber' => array('номер корпусу'),
            'floor' => array('поверх'),
            'area' => array('площа'),
            'account' => array('особовий рахунок'),
            'debt' => array('борг, грн', 'борг'),
        );
        foreach ($rows as $index => $row) {
            if ($index > 30) {
                break;
            }
            $map = array();
            foreach ((array) $row as $col => $cell) {
                $title = mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $cell)), 'UTF-8');
                foreach ($names as $field => $variants) {
                    if (!isset($map[$field]) and in_array($title, $variants, true)) {
                        $map[$field] = $col;
                    }
                }
            }
            if (isset($map['type']) and isset($map['apt']) and isset($map['blocktype']) and isset($map['area'])) {
                return (array('index' => $index, 'map' => $map));
            }
        }
        return (array('index' => -1, 'map' => array()));
    }

    /**
     * Переводит строки шаблона «Даха» в строки шаблона импорта модуля.
     * В шаблоне «Даха» нет адреса дома, поэтому улица и номер дома задаются отдельно.
     *
     * @param array $rows строки файла
     * @param string $street
     * @param string $build номер дома; может быть пустым, если в файле указан «Корпус» с номером
     *
     * @return array array('rows' => array, 'error' => string)
     */
    public function convertDahRows($rows, $street, $build) {
        $result = array('rows' => array(), 'error' => '');
        $header = $this->findDahHeader($rows);
        if ($header['index'] < 0) {
            $result['error'] = __('This is not a Dah template: columns «Тип приміщення», «№ приміщення», «Тип корпусу», «Площа» are required');
            return ($result);
        }
        $street = trim((string) $street);
        $build = trim((string) $build);
        if ($street === '') {
            $result['error'] = __('Street is required: the Dah template has no address');
            return ($result);
        }
        $map = $header['map'];
        $types = self::dahTypes();
        $categoryNames = array();
        foreach ($this->categories as $each) {
            $categoryNames[$each['code']] = $each['name'];
        }
        $get = function ($row, $field) use ($map) {
            return ((isset($map[$field]) and isset($row[$map[$field]])) ? trim((string) $row[$map[$field]]) : '');
        };
        $out = array(array('Вулиця', 'Будинок', "Під'їзд", 'Поверх', 'Номер приміщення', 'Категорія', 'Площа', 'ПІБ', 'Телефон', 'Особовий рахунок', 'Борг'));
        $problems = array();
        $codes = array();
        for ($i = $header['index'] + 1; $i < sizeof($rows); $i++) {
            $row = (array) $rows[$i];
            $apt = $get($row, 'apt');
            $type = $get($row, 'type');
            $area = $get($row, 'area');
            if ($apt === '' and $area === '') {
                continue;
            }
            $line = $i + 1;
            $typeKey = mb_strtolower($type, 'UTF-8');
            if (!isset($types[$typeKey]) or ! isset($categoryNames[$types[$typeKey]])) {
                $problems[] = __('Row') . ' ' . $line . ': ' . __('premise type is not supported') . ' — ' . $type;
                continue;
            }
            $blockType = mb_strtolower($get($row, 'blocktype'), 'UTF-8');
            $blockNumber = $get($row, 'blocknumber');
            $rowBuild = $build;
            $entrance = '';
            if (strpos($blockType, 'під') === 0) {
                $entrance = $blockNumber;
            } elseif (($blockType == 'корпус' or $blockType == 'секція') and $blockNumber !== '') {
                // корпус или секция — отдельный дом: «12/2», а если номер дома не задан — сам номер корпуса
                $rowBuild = ($build === '') ? $blockNumber : $build . '/' . $blockNumber;
            }
            if ($rowBuild === '') {
                $problems[] = __('Row') . ' ' . $line . ': ' . __('building number is not set');
                continue;
            }
            // в незаполненном шаблоне в этих колонках стоят слова «ПІБ» и «Телефон»
            $realname = $get($row, 'realname');
            $realname = (mb_strtolower($realname, 'UTF-8') == 'піб') ? '' : $realname;
            $mobile = $get($row, 'mobile');
            $mobile = (mb_strtolower($mobile, 'UTF-8') == 'телефон') ? '' : $mobile;
            $out[] = array($street, $rowBuild, $entrance, $get($row, 'floor'), $apt, $categoryNames[$types[$typeKey]], str_replace(',', '.', $area),
                $realname, $mobile, $get($row, 'account'), $get($row, 'debt'));
            $codes[] = $types[$typeKey];
        }
        // в «Дахе» номера помещений разных типов могут совпадать («Квартира 1» и «Нежитлове приміщення 1»),
        // а в модуле номер в пределах дома один. При совпадении нежилые помещения получают букву перед номером.
        $usedBy = array();
        foreach ($codes as $n => $code) {
            $key = mb_strtoupper($out[$n + 1][1] . '|' . $out[$n + 1][4], 'UTF-8');
            $usedBy[$key][$code] = true;
        }
        $prefixes = array('commercial' => 'Н', 'storage' => 'К', 'parking' => 'П');
        foreach ($codes as $n => $code) {
            $key = mb_strtoupper($out[$n + 1][1] . '|' . $out[$n + 1][4], 'UTF-8');
            if (sizeof($usedBy[$key]) > 1 and isset($prefixes[$code])) {
                $out[$n + 1][4] = $prefixes[$code] . $out[$n + 1][4];
            }
        }
        if (!empty($problems)) {
            $result['error'] = implode('; ', array_slice($problems, 0, 10)) . ((sizeof($problems) > 10) ? '; … ' . __('and more') . ': ' . (sizeof($problems) - 10) : '');
            return ($result);
        }
        if (sizeof($out) < 2) {
            $result['error'] = __('The file has no premises');
            return ($result);
        }
        $result['rows'] = $out;
        return ($result);
    }

    // ---------------------------------------------------------------
    // Экран
    // ---------------------------------------------------------------

    /**
     * Кнопки разделов модуля, с обменом с «Дахом»
     *
     * @return string
     */
    public function renderControls() {
        $result = parent::renderControls();
        $delimiter = wf_delimiter();
        if (substr($result, -strlen($delimiter)) == $delimiter) {
            $result = substr($result, 0, -strlen($delimiter));
        }
        $result .= wf_Link(self::URL_ME . '&action=dah', wf_img('skins/excel.gif') . ' ' . __('Dah exchange'), false, 'ubButton');
        return ($result . $delimiter);
    }

    /**
     * Экран обмена с «Дахом»
     *
     * @param int $agentId
     * @param bool $canImport
     *
     * @return string
     */
    public function renderDahScreen($agentId, $canImport) {
        $agentId = $this->pickAgent($agentId);
        $result = wf_tag('h3') . __('Export to Dah') . wf_tag('h3', true);
        $result .= $this->renderAgentPicker('dah', $agentId);
        if (!empty($agentId)) {
            $data = $this->buildDahRows($agentId);
            if (empty($data['rows'])) {
                $result .= $this->messages->getStyledMessage(__('Nothing to export'), 'info');
            } else {
                $byType = array();
                $debt = 0;
                foreach ($data['rows'] as $each) {
                    $byType[$each['type']] = (isset($byType[$each['type']]) ? $byType[$each['type']] : 0) + 1;
                    $debt += $each['debt'];
                }
                $parts = array();
                foreach ($byType as $type => $count) {
                    $parts[] = $type . ' — ' . $count;
                }
                $result .= $this->messages->getStyledMessage(__('Premises in file') . ': ' . sizeof($data['rows']) . ' (' . $this->h(implode(', ', $parts)) . '); '
                        . __('Total debt') . ': ' . number_format($debt, 2, '.', ''), 'info');
                $result .= wf_Link(self::URL_ME . '&action=dah&agentid=' . $agentId . '&download=xlsx', wf_img('skins/excel.gif') . ' ' . __('Download file for Dah'), false, 'ubButton') . wf_delimiter();
            }
            if (!empty($data['skipped'])) {
                $result .= $this->messages->getStyledMessage(__('Not included in the file') . ': ' . $this->h(implode('; ', $data['skipped'])), 'warning');
            }
            $result .= wf_tag('p') . __('The file follows the Dah template technical-information.xlsx. Columns I and J are extra: account number and debt. Send the file to new@dah-online.com') . wf_tag('p', true);
        }
        if ($canImport) {
            $result .= wf_tag('h3') . __('Import from Dah') . wf_tag('h3', true);
            $cities = array();
            $citiesRaw = simple_queryall("SELECT `id`,`cityname` FROM `city` ORDER BY `cityname`");
            if (!empty($citiesRaw)) {
                foreach ($citiesRaw as $each) {
                    $cities[$each['id']] = $each['cityname'];
                }
            }
            if (empty($cities)) {
                $result .= $this->messages->getStyledMessage(__('No cities found, create a city first'), 'warning');
            } else {
                $inputs = wf_HiddenInput('osbbdahupload', 'true');
                $inputs .= wf_Selector('agentid', $this->agentsSelector(), __('OSBB'), $agentId, true);
                $inputs .= wf_Selector('cityid', $cities, __('City'), '', true);
                $inputs .= wf_TextInput('street', __('Street'), '', true, 30);
                $inputs .= wf_TextInput('build', __('Building number, may be empty if the file has «Корпус» numbers'), '', true, 8);
                $inputs .= wf_TextInput('date_from', __('Charge from date') . ' (' . __('YYYY-MM-DD') . ')', date('Y-m-01'), true, 10);
                $inputs .= wf_tag('input', false, '', 'type="file" name="osbbdahfile" accept=".xlsx"') . wf_tag('br') . wf_tag('br');
                $inputs .= wf_Submit(__('Check file'));
                $result .= wf_Form(self::URL_ME . '&action=dah', 'POST', $inputs, 'glamour', '', '', '', 'enctype="multipart/form-data"');
                $result .= wf_CleanDiv();
                $result .= wf_tag('p') . __('A file in the Dah template format. If it has columns «Особовий рахунок» and «Борг», account numbers and opening debts are loaded too. Nothing is saved until you confirm the check result') . wf_tag('p', true);
            }
        }
        return ($result);
    }
}
