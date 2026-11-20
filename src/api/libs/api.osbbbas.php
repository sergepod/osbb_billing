<?php

/**
 * Модуль «ОСББ»: выгрузка данных для бухгалтерии в BAS Бухгалтерія.
 *
 * Четыре файла XLSX по одному ОСББ за месяц:
 *   - підсумки місяця: по видам услуг и итог — для одной бухгалтерской операции в месяц;
 *   - оборотна відомість по особових рахунках;
 *   - реєстр оплат — каждый платёж с источником (банковская выписка, онлайн, вручную);
 *   - довідник контрагентів — лицевые счета с ФИО и адресом.
 * Заголовки — в первой строке, без шапки и итоговых строк (кроме підсумків), чтобы файлы загружались
 * штатной обработкой BAS «Завантаження даних з табличного документа».
 * Суммы — числа с двумя знаками; сальдо: долг со знаком «+», переплата со знаком «−».
 */
class OsbbBas extends OsbbDah {

    /**
     * Виды выгрузки: код => название файла и заголовок
     *
     * @return array
     */
    public function basExports() {
        return (array(
            'summary' => array('file' => 'pidsumky', 'title' => __('Month totals')),
            'turnover' => array('file' => 'oborotna', 'title' => __('Turnover by accounts')),
            'payments' => array('file' => 'oplaty', 'title' => __('Payments register')),
            'contractors' => array('file' => 'kontragenty', 'title' => __('Contractors directory')),
        ));
    }

    /**
     * Наименование контрагента для BAS: «<лицевой счёт> <ФИО>», без ФИО — «<лицевой счёт> <адрес>»
     *
     * @param string $account
     * @param string $realname
     * @param string $address
     *
     * @return string
     */
    protected static function basContractorName($account, $realname, $address) {
        $name = trim((string) $realname);
        if ($name === '') {
            $name = trim((string) $address);
        }
        return (mb_substr(trim($account . ' ' . $name), 0, 100, 'UTF-8'));
    }

    /**
     * Сведения о помещениях ОСББ для выгрузки
     *
     * @param int $agentId
     *
     * @return array login => array(account, address, realname, contractor, category, service, catcode, area, mobile, email)
     */
    protected function basPremises($agentId) {
        $result = array();
        $premises = $this->getPremises($agentId);
        if (empty($premises)) {
            return ($result);
        }
        $allAddress = zb_AddressGetFulladdresslist();
        $allNames = zb_UserGetAllRealnames();
        $mobiles = $this->getAllMobiles();
        $emails = array();
        $emailsRaw = simple_queryall("SELECT `login`,`email` FROM `emails` WHERE `email`<>''");
        if (!empty($emailsRaw)) {
            foreach ($emailsRaw as $each) {
                $emails[$each['login']] = $each['email'];
            }
        }
        foreach ($premises as $login => $each) {
            $category = isset($this->categories[$each['category_id']]) ? $this->categories[$each['category_id']] : array('name' => '', 'service_name' => '', 'code' => '');
            $account = self::accountLabel($each);
            $address = isset($allAddress[$login]) ? $allAddress[$login] : '';
            $realname = isset($allNames[$login]) ? trim($allNames[$login]) : '';
            $result[$login] = array(
                'account' => $account,
                'address' => $address,
                'realname' => $realname,
                'contractor' => self::basContractorName($account, $realname, $address),
                'category' => $category['name'],
                'service' => ($category['service_name'] !== '') ? $category['service_name'] : $category['name'],
                'catcode' => $category['code'],
                'area' => (float) $each['area'],
                'fixed' => isset($each['fixed_fee']) ? (float) $each['fixed_fee'] : 0,
                'mobile' => isset($mobiles[$login]) ? $mobiles[$login] : '',
                'email' => isset($emails[$login]) ? $emails[$login] : '',
                'date_to' => $each['date_to'],
            );
        }
        return ($result);
    }

    /**
     * Строки выгрузки
     *
     * @param string $kind summary, turnover, payments, contractors
     * @param int $agentId
     * @param string $period ГГГГ-ММ
     *
     * @return array array('header' => array, 'types' => array(t|n|m), 'rows' => array, 'widths' => array)
     */
    public function buildBas($kind, $agentId, $period) {
        $agentId = intval($agentId);
        $agent = $this->agents[$agentId];
        $premises = $this->basPremises($agentId);
        if ($kind == 'summary') {
            $sums = $this->getLedgerSums($agentId, $period);
            $groups = array();
            $total = array('count' => 0, 'open' => 0, 'charged' => 0, 'paid' => 0, 'close' => 0);
            foreach ($sums as $login => $each) {
                $service = isset($premises[$login]) ? $premises[$login]['service'] : '';
                if (!isset($groups[$service])) {
                    $groups[$service] = array('count' => 0, 'open' => 0, 'charged' => 0, 'paid' => 0, 'close' => 0);
                }
                $open = $each['chargedBefore'] - $each['paidBefore'];
                $close = $open + $each['chargedIn'] - $each['paidIn'];
                foreach (array('open' => $open, 'charged' => $each['chargedIn'], 'paid' => $each['paidIn'], 'close' => $close) as $key => $value) {
                    $groups[$service][$key] += $value;
                    $total[$key] += $value;
                }
                $groups[$service]['count'] ++;
                $total['count'] ++;
            }
            ksort($groups);
            $rows = array();
            $line = function ($service, $data) use ($agent, $period) {
                return (array($agent['contrname'], trim((string) $agent['edrpo']), $period, $service, $data['count'],
                    $data['open'] / 100, $data['charged'] / 100, $data['paid'] / 100, $data['close'] / 100));
            };
            foreach ($groups as $service => $data) {
                $rows[] = $line($service, $data);
            }
            $rows[] = $line(__('Total'), $total);
            return (array(
                'header' => array('Організація', 'Код за ЄДРПОУ', 'Період', 'Послуга', 'Кількість рахунків', 'Сальдо на початок (борг +, переплата −)',
                    'Нараховано', 'Оплачено', 'Сальдо на кінець (борг +, переплата −)'),
                'types' => array('t', 't', 't', 't', 'n', 'm', 'm', 'm', 'm'),
                'rows' => $rows,
                'widths' => array(28, 14, 10, 30, 12, 20, 14, 14, 20),
            ));
        }
        if ($kind == 'turnover') {
            $sums = $this->getLedgerSums($agentId, $period);
            $rows = array();
            foreach ($sums as $login => $each) {
                $p = isset($premises[$login]) ? $premises[$login] : array('account' => $login, 'contractor' => $login, 'address' => '', 'realname' => '', 'category' => '');
                $open = $each['chargedBefore'] - $each['paidBefore'];
                $close = $open + $each['chargedIn'] - $each['paidIn'];
                $rows[] = array($p['account'], $p['contractor'], $p['address'], $p['realname'], $p['category'],
                    $open / 100, $each['chargedIn'] / 100, $each['paidIn'] / 100, $close / 100);
            }
            usort($rows, function ($a, $b) {
                return (strnatcmp($a[0], $b[0]));
            });
            return (array(
                'header' => array('Особовий рахунок', 'Контрагент', 'Адреса', 'ПІБ', 'Категорія', 'Сальдо на початок', 'Нараховано', 'Оплачено', 'Сальдо на кінець'),
                'types' => array('t', 't', 't', 't', 't', 'm', 'm', 'm', 'm'),
                'rows' => $rows,
                'widths' => array(16, 34, 30, 30, 22, 16, 14, 14, 16),
            ));
        }
        if ($kind == 'payments') {
            $start = $period . '-01';
            $next = self::nextMonthStart($period);
            $cashTypes = array();
            $ct = simple_queryall("SELECT `id`,`cashtype` FROM `cashtype`");
            if (!empty($ct)) {
                foreach ($ct as $each) {
                    $cashTypes[$each['id']] = __($each['cashtype']);
                }
            }
            $bankRows = array();
            $bankRaw = simple_queryall("SELECT `id`,`doc_no`,`payer_name`,`payer_code` FROM `" . self::TABLE_BANK_ROWS . "` WHERE `agentid`=" . $this->q($agentId) . " AND `status`='posted'");
            if (!empty($bankRaw)) {
                foreach ($bankRaw as $each) {
                    $bankRows[$each['id']] = $each;
                }
            }
            $data = simple_queryall("SELECT `y`.`id`,`y`.`login`,`y`.`date`,`y`.`summ`,`y`.`cashtypeid`,`y`.`note` FROM `payments` `y` "
                    . "INNER JOIN `" . self::TABLE_PREMISES . "` `p` ON `p`.`login`=`y`.`login` "
                    . "WHERE `p`.`agentid`=" . $this->q($agentId) . " AND `y`.`date`>=" . $this->q($start) . " AND `y`.`date`<" . $this->q($next)
                    . " AND `y`.`note` NOT LIKE 'BALANCESET:%' AND `y`.`note` NOT LIKE 'MOCK:%' ORDER BY `y`.`date`, `y`.`id`");
            $rows = array();
            if (!empty($data)) {
                foreach ($data as $each) {
                    $note = (string) $each['note'];
                    $docNo = '';
                    $payer = '';
                    $payerCode = '';
                    $comment = $note;
                    if (preg_match('/^OSBB BANK:(\d+) \S*(?: (.*))?$/su', $note, $m)) {
                        $source = 'Банківська виписка';
                        $comment = isset($m[2]) ? $m[2] : '';
                        if (isset($bankRows[$m[1]])) {
                            $docNo = $bankRows[$m[1]]['doc_no'];
                            $payer = $bankRows[$m[1]]['payer_name'];
                            $payerCode = $bankRows[$m[1]]['payer_code'];
                        }
                    } elseif (strpos($note, 'OP:') === 0) {
                        $source = 'Онлайн: ' . substr($note, 3);
                        $comment = '';
                    } else {
                        $source = 'Вручну';
                    }
                    $p = isset($premises[$each['login']]) ? $premises[$each['login']] : array('account' => $each['login'], 'contractor' => $each['login']);
                    $method = isset($cashTypes[$each['cashtypeid']]) ? $cashTypes[$each['cashtypeid']] : $each['cashtypeid'];
                    $rows[] = array(date('d.m.Y', strtotime($each['date'])), substr($each['date'], 11, 8), self::sqlCents($each['summ']) / 100,
                        $p['account'], $p['contractor'], $source, $method, $docNo, $payer, $payerCode, $comment, intval($each['id']));
                }
            }
            return (array(
                'header' => array('Дата', 'Час', 'Сума', 'Особовий рахунок', 'Контрагент', 'Джерело', 'Вид оплати', '№ банківського документа',
                    'Платник за випискою', 'Код платника', 'Коментар', 'ID платежу в білінгу'),
                'types' => array('t', 't', 'm', 't', 't', 't', 't', 't', 't', 't', 't', 'n'),
                'rows' => $rows,
                'widths' => array(11, 9, 12, 16, 34, 22, 16, 18, 30, 13, 30, 12),
            ));
        }
        // справочник контрагентов: действующие помещения
        $rows = array();
        $today = date('Y-m-d');
        foreach ($premises as $login => $p) {
            if (!empty($p['date_to']) and $p['date_to'] < $today) {
                continue;
            }
            $isCompany = ($p['catcode'] == self::CODE_CONTRACT);
            $rows[] = array($p['contractor'], ($p['realname'] !== '') ? $p['realname'] : $p['contractor'], $isCompany ? 'Юридична особа' : 'Фізична особа',
                $p['account'], $p['address'], $p['mobile'], $p['email'], $agent['contrname'], $p['category'],
                ($p['area'] > 0) ? $p['area'] : '', ($p['fixed'] > 0) ? $p['fixed'] : '');
        }
        usort($rows, function ($a, $b) {
            return (strnatcmp($a[3], $b[3]));
        });
        return (array(
            'header' => array('Найменування', 'Повне найменування', 'Юр/фіз особа', 'Особовий рахунок', 'Адреса', 'Телефон', 'Email', 'Група', 'Категорія',
                'Площа, м²', 'Сума за договором'),
            'types' => array('t', 't', 't', 't', 't', 't', 't', 't', 't', 'n', 'm'),
            'rows' => $rows,
            'widths' => array(34, 30, 15, 16, 30, 16, 24, 26, 22, 10, 14),
        ));
    }

    /**
     * Собирает XLSX с одним листом: заголовки в первой строке, данные со второй
     *
     * @param string $sheetName
     * @param array $table результат buildBas()
     *
     * @return string|false
     */
    public function buildTableXlsx($sheetName, $table) {
        if (!class_exists('ZipArchive')) {
            return (false);
        }
        // стили: 0 обычный, 1 жирный на сером, 2 текст, 3 число с двумя знаками
        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                . '<numFmts count="1"><numFmt numFmtId="164" formatCode="0.00"/></numFmts>'
                . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
                . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
                . '<fill><patternFill patternType="solid"><fgColor rgb="FFDDDDDD"/><bgColor indexed="64"/></patternFill></fill></fills>'
                . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
                . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                . '<cellXfs count="4">'
                . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
                . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
                . '<xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
                . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
                . '</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
        $colName = function ($index) {
            $name = '';
            $index++;
            while ($index > 0) {
                $mod = ($index - 1) % 26;
                $name = chr(65 + $mod) . $name;
                $index = (int) (($index - $mod) / 26);
            }
            return ($name);
        };
        $rowsXml = '<row r="1">';
        foreach ($table['header'] as $col => $title) {
            $rowsXml .= self::xlsxCell($colName($col) . '1', $title, 1);
        }
        $rowsXml .= '</row>';
        $line = 1;
        foreach ($table['rows'] as $row) {
            $line++;
            $rowsXml .= '<row r="' . $line . '">';
            foreach (array_values($row) as $col => $value) {
                $ref = $colName($col) . $line;
                $type = isset($table['types'][$col]) ? $table['types'][$col] : 't';
                if ($type == 'm' and $value !== '') {
                    $rowsXml .= self::xlsxCell($ref, number_format((float) $value, 2, '.', ''), 3, true);
                } elseif ($type == 'n' and $value !== '') {
                    $rowsXml .= self::xlsxCell($ref, rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.'), 0, true);
                } else {
                    // номера счетов и документов — текстом, чтобы не потерялись ведущие нули
                    $rowsXml .= self::xlsxCell($ref, $value, 2);
                }
            }
            $rowsXml .= '</row>';
        }
        $cols = '<cols>';
        foreach ($table['widths'] as $index => $width) {
            $cols .= '<col min="' . ($index + 1) . '" max="' . ($index + 1) . '" width="' . $width . '" customWidth="1"/>';
        }
        $cols .= '</cols>';
        $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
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
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="' . htmlspecialchars(mb_substr($sheetName, 0, 31, 'UTF-8'), ENT_XML1 | ENT_QUOTES, 'UTF-8')
            . '" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
            'xl/styles.xml' => $styles,
            'xl/worksheets/sheet1.xml' => $sheet,
        );
        $path = tempnam(sys_get_temp_dir(), 'osbbbas');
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
     * Имя файла выгрузки
     */
    protected function basFileName($kind, $agentId, $period) {
        $exports = $this->basExports();
        return ('bas_' . $exports[$kind]['file'] . '_' . intval($agentId) . (($kind == 'contractors') ? '' : '_' . $period) . '.xlsx');
    }

    /**
     * Отдаёт файл выгрузки (или архив со всеми четырьмя) и завершает работу
     *
     * @param string $kind вид выгрузки или all
     * @param int $agentId
     * @param string $period
     *
     * @return string текст ошибки
     */
    public function sendBas($kind, $agentId, $period) {
        $agentId = intval($agentId);
        $exports = $this->basExports();
        if (!isset($this->agents[$agentId])) {
            return (__('OSBB is not selected'));
        }
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $period)) {
            return (__('Period must be in YYYY-MM format'));
        }
        if ($kind != 'all' and ! isset($exports[$kind])) {
            return (__('Unknown export'));
        }
        $kinds = ($kind == 'all') ? array_keys($exports) : array($kind);
        $files = array();
        foreach ($kinds as $each) {
            $content = $this->buildTableXlsx($exports[$each]['title'], $this->buildBas($each, $agentId, $period));
            if ($content === false) {
                return (__('PHP zip extension is required to create XLSX files'));
            }
            $files[$this->basFileName($each, $agentId, $period)] = $content;
        }
        if ($kind == 'all') {
            $path = tempnam(sys_get_temp_dir(), 'osbbbas');
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                return (__('PHP zip extension is required to create XLSX files'));
            }
            foreach ($files as $name => $content) {
                $zip->addFromString($name, $content);
            }
            $zip->close();
            $body = file_get_contents($path);
            @unlink($path);
            $fileName = 'bas_' . intval($agentId) . '_' . $period . '.zip';
            $mime = 'application/zip';
        } else {
            $fileName = key($files);
            $body = current($files);
            $mime = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        }
        log_register('OSBB BAS EXPORT `' . $kind . '` AGENT [' . $agentId . '] PERIOD `' . $period . '`');
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: ' . $mime);
        header('Content-Disposition: attachment; filename="' . $fileName . '"');
        header('Content-Length: ' . strlen($body));
        die($body);
    }

    /**
     * Кнопки разделов модуля, с выгрузкой для BAS
     *
     * @return string
     */
    public function renderControls() {
        $result = parent::renderControls();
        $delimiter = wf_delimiter();
        if (substr($result, -strlen($delimiter)) == $delimiter) {
            $result = substr($result, 0, -strlen($delimiter));
        }
        $result .= wf_Link(self::URL_ME . '&action=bas', wf_img('skins/excel.gif') . ' ' . __('Export to BAS'), false, 'ubButton');
        return ($result . $delimiter);
    }

    /**
     * Экран выгрузки для BAS
     *
     * @param int $agentId
     * @param string $period
     *
     * @return string
     */
    public function renderBasScreen($agentId, $period) {
        $agentId = $this->pickAgent($agentId);
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $period)) {
            $period = date('Y-m', strtotime('first day of last month'));
        }
        $result = $this->renderAgentPicker('bas', $agentId, wf_TextInput('period', __('Month') . ' (' . __('YYYY-MM') . ')', $period, false, 8) . ' ');
        if (empty($agentId)) {
            return ($result);
        }
        $summary = $this->buildBas('summary', $agentId, $period);
        $cells = '';
        foreach ($summary['header'] as $title) {
            $cells .= wf_TableCell($this->h($title));
        }
        $rows = wf_TableRow($cells, 'row1');
        foreach ($summary['rows'] as $row) {
            $cells = '';
            foreach ($row as $col => $value) {
                $cells .= wf_TableCell(($summary['types'][$col] == 'm') ? number_format($value, 2, '.', '') : $this->h($value));
            }
            $rows .= wf_TableRow($cells, 'row5');
        }
        $result .= wf_tag('h3') . __('Month totals') . ' ' . $this->h($period) . wf_tag('h3', true) . wf_TableBody($rows, '100%', '0', '');
        $base = self::URL_ME . '&action=bas&agentid=' . $agentId . '&period=' . $period . '&download=';
        $result .= wf_tag('br');
        foreach ($this->basExports() as $kind => $info) {
            $result .= wf_Link($base . $kind, wf_img('skins/excel.gif') . ' ' . $info['title'], false, 'ubButton') . ' ';
        }
        $result .= wf_Link($base . 'all', wf_img('skins/icon_download.png') . ' ' . __('All four files in a ZIP archive'), false, 'ubButton');
        $result .= wf_delimiter();
        $result .= wf_tag('p') . __('Files are XLSX with headers in the first row. They load into BAS Accounting with the standard processing «Завантаження даних з табличного документа». Balance: debt is positive, overpayment is negative. Payments in the register are also present in the bank statement loaded into BAS: use the register to see who paid, not to post payments a second time') . wf_tag('p', true);
        return ($result);
    }
}
