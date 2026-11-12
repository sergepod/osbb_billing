<?php

/**
 * Запись простой таблицы в файл Excel 97-2003 (.xls, BIFF8 в контейнере OLE2).
 *
 * Библиотека PHPExcel из поставки Ubilling не работает на PHP 8, поэтому файл
 * собирается здесь напрямую. Поддерживаются один лист, текстовые и числовые
 * ячейки, ширина колонок и числовой формат «0.00».
 */
class OsbbXlsWriter {

    /**
     * Индексы форматов ячеек (XF) в файле
     */
    const XF_GENERAL = 15;
    const XF_MONEY = 16;

    /**
     * Наибольший размер данных одной записи BIFF
     */
    const RECORD_LIMIT = 8224;

    /**
     * Имя листа
     *
     * @var string
     */
    protected $sheetName = 'Лист1';

    /**
     * Ячейки: array(row, col, type, value), type: s — текст, n — число, m — сумма
     *
     * @var array
     */
    protected $cells = array();

    /**
     * Ширина колонок в единицах Excel (1/256 символа): номер колонки => ширина
     *
     * @var array
     */
    protected $widths = array();

    /**
     * Таблица общих строк: текст => номер
     *
     * @var array
     */
    protected $strings = array();
    protected $stringsTotal = 0;
    protected $maxRow = 0;
    protected $maxCol = 0;

    public function __construct($sheetName = 'Лист1') {
        $this->sheetName = mb_substr((string) $sheetName, 0, 31, 'UTF-8');
    }

    /**
     * Задаёт ширину колонки
     *
     * @param int $col номер колонки с нуля
     * @param int $width ширина в 1/256 символа
     *
     * @return void
     */
    public function setWidth($col, $width) {
        $this->widths[(int) $col] = (int) $width;
    }

    /**
     * Записывает текстовую ячейку
     */
    public function text($row, $col, $value) {
        $value = (string) $value;
        if (!isset($this->strings[$value])) {
            $this->strings[$value] = sizeof($this->strings);
        }
        $this->stringsTotal++;
        $this->addCell($row, $col, 's', $this->strings[$value]);
    }

    /**
     * Записывает числовую ячейку общего формата
     */
    public function number($row, $col, $value) {
        $this->addCell($row, $col, 'n', (float) $value);
    }

    /**
     * Записывает сумму с двумя знаками после запятой
     */
    public function money($row, $col, $value) {
        $this->addCell($row, $col, 'm', (float) $value);
    }

    protected function addCell($row, $col, $type, $value) {
        $this->cells[] = array((int) $row, (int) $col, $type, $value);
        $this->maxRow = max($this->maxRow, (int) $row);
        $this->maxCol = max($this->maxCol, (int) $col);
    }

    /**
     * Одна запись BIFF: код, длина, данные
     */
    protected static function record($id, $data) {
        return (pack('vv', $id, strlen($data)) . $data);
    }

    /**
     * Строка UTF-16LE
     */
    protected static function utf16($text) {
        return (mb_convert_encoding($text, 'UTF-16LE', 'UTF-8'));
    }

    protected function bof($type) {
        return (self::record(0x0809, pack('vvvvVV', 0x0600, $type, 0x0DBB, 0x07CC, 0x000100D1, 0x00000406)));
    }

    protected function font() {
        $name = 'Arial';
        $data = pack('vvvvvCCCC', 200, 0, 0x7FFF, 400, 0, 0, 0, 0xCC, 0) . pack('CC', strlen($name), 0) . $name;
        return (self::record(0x0031, $data));
    }

    protected function xf($formatIndex, $isStyle) {
        $style = $isStyle ? 0xFFF5 : 0x0001;
        $usedAttributes = ($formatIndex != 0) ? 0x04 : 0x00;
        $data = pack('vvvC', 0, $formatIndex, $style, 0x20) . pack('CCC', 0, 0, $usedAttributes) . pack('VVv', 0, 0, 0x20C0);
        return (self::record(0x00E0, $data));
    }

    /**
     * Таблица общих строк (SST) с продолжениями: запись режется только на границе строк
     */
    protected function sst() {
        $result = '';
        $chunk = pack('VV', $this->stringsTotal, sizeof($this->strings));
        $recordId = 0x00FC;
        foreach ($this->strings as $text => $index) {
            $text = (string) $text;
            $length = mb_strlen($text, 'UTF-8');
            if ($length > 4000) {
                $text = mb_substr($text, 0, 4000, 'UTF-8');
                $length = 4000;
            }
            $entry = pack('vC', $length, 0x01) . self::utf16($text);
            if (strlen($chunk) + strlen($entry) > self::RECORD_LIMIT) {
                $result .= self::record($recordId, $chunk);
                $recordId = 0x003C; // CONTINUE
                $chunk = '';
            }
            $chunk .= $entry;
        }
        $result .= self::record($recordId, $chunk);
        return ($result);
    }

    /**
     * Поток листа
     */
    protected function sheetStream() {
        $stream = $this->bof(0x0010);
        foreach ($this->widths as $col => $width) {
            $stream .= self::record(0x007D, pack('vvvvvv', $col, $col, $width, self::XF_GENERAL, 0, 0));
        }
        $stream .= self::record(0x0200, pack('VVvvv', 0, $this->maxRow + 1, 0, $this->maxCol + 1, 0));
        usort($this->cells, function ($a, $b) {
            return (($a[0] == $b[0]) ? ($a[1] - $b[1]) : ($a[0] - $b[0]));
        });
        foreach ($this->cells as $cell) {
            if ($cell[2] == 's') {
                $stream .= self::record(0x00FD, pack('vvvV', $cell[0], $cell[1], self::XF_GENERAL, $cell[3]));
            } else {
                $xf = ($cell[2] == 'm') ? self::XF_MONEY : self::XF_GENERAL;
                $stream .= self::record(0x0203, pack('vvv', $cell[0], $cell[1], $xf) . pack('e', $cell[3]));
            }
        }
        $stream .= self::record(0x023E, pack('vvvvvvvV', 0x06B6, 0, 0, 0x0040, 0, 0, 0, 0));
        $stream .= self::record(0x000A, '');
        return ($stream);
    }

    /**
     * Поток книги: общие записи и лист
     */
    protected function workbookStream() {
        $globalsHead = $this->bof(0x0005);
        $globalsHead .= self::record(0x0042, pack('v', 0x04B0)); // кодовая страница UTF-16
        $globalsHead .= self::record(0x003D, pack('vvvvvvvvv', 0, 0, 0x25BC, 0x1572, 0x0038, 0, 0, 1, 0x0258));
        $globalsHead .= self::record(0x0022, pack('v', 0));
        for ($i = 0; $i < 5; $i++) {
            $globalsHead .= $this->font();
        }
        for ($i = 0; $i < 15; $i++) {
            $globalsHead .= $this->xf(0, true);
        }
        $globalsHead .= $this->xf(0, false); // 15: общий
        $globalsHead .= $this->xf(2, false); // 16: 0.00
        $globalsHead .= self::record(0x0293, pack('vCC', 0x8000, 0, 0xFF));

        $sheetName = self::utf16($this->sheetName);
        $boundSheetTail = pack('CC', mb_strlen($this->sheetName, 'UTF-8'), 0x01) . $sheetName;
        $globalsTail = $this->sst() . self::record(0x000A, '');
        $boundSheetLength = 4 + 4 + 2 + strlen($boundSheetTail);
        $sheetOffset = strlen($globalsHead) + $boundSheetLength + strlen($globalsTail);
        $boundSheet = self::record(0x0085, pack('VCC', $sheetOffset, 0, 0) . $boundSheetTail);
        return ($globalsHead . $boundSheet . $globalsTail . $this->sheetStream());
    }

    /**
     * Возвращает содержимое файла .xls
     *
     * @return string
     */
    public function build() {
        $stream = $this->workbookStream();
        // поток меньше 4096 байт пришлось бы класть в мини-поток; дополняем нулями
        $streamSize = max(4096, strlen($stream));
        if ($streamSize % 512 != 0) {
            $streamSize += 512 - ($streamSize % 512);
        }
        $stream = str_pad($stream, $streamSize, "\0");
        $dataSectors = $streamSize / 512;
        $directorySector = $dataSectors;
        $fatSectors = 1;
        while ($fatSectors * 128 < $dataSectors + 1 + $fatSectors) {
            $fatSectors++;
        }
        if ($fatSectors > 109) {
            return ('');
        }

        // заголовок
        $header = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 16);
        $header .= pack('vvvvv', 0x003E, 0x0003, 0xFFFE, 9, 6) . str_repeat("\0", 6);
        $header .= pack('VVVVVVVVV', 0, $fatSectors, $directorySector, 0, 0x1000, 0xFFFFFFFE, 0, 0xFFFFFFFE, 0);
        for ($i = 0; $i < 109; $i++) {
            $header .= pack('V', ($i < $fatSectors) ? $directorySector + 1 + $i : 0xFFFFFFFF);
        }

        // каталог
        $entry = function ($name, $type, $child, $start, $size) {
            $nameUtf16 = ($name === '') ? '' : mb_convert_encoding($name, 'UTF-16LE', 'UTF-8') . "\0\0";
            $data = str_pad($nameUtf16, 64, "\0") . pack('v', strlen($nameUtf16)) . pack('CC', $type, 1);
            $data .= pack('VVV', 0xFFFFFFFF, 0xFFFFFFFF, $child) . str_repeat("\0", 16) . pack('V', 0) . str_repeat("\0", 16);
            $data .= pack('VVV', $start, $size, 0);
            return ($data);
        };
        $directory = $entry('Root Entry', 5, 1, 0xFFFFFFFE, 0);
        $directory .= $entry('Workbook', 2, 0xFFFFFFFF, 0, $streamSize);
        $directory .= $entry('', 0, 0xFFFFFFFF, 0, 0);
        $directory .= $entry('', 0, 0xFFFFFFFF, 0, 0);

        // таблица размещения
        $fat = '';
        for ($i = 0; $i < $dataSectors; $i++) {
            $fat .= pack('V', ($i == $dataSectors - 1) ? 0xFFFFFFFE : $i + 1);
        }
        $fat .= pack('V', 0xFFFFFFFE); // каталог
        for ($i = 0; $i < $fatSectors; $i++) {
            $fat .= pack('V', 0xFFFFFFFD);
        }
        $fat = str_pad($fat, $fatSectors * 512, "\xFF");

        return ($header . $stream . $directory . $fat);
    }
}

/**
 * Модуль «ОСББ»: выгрузка файла задолженности для ПриватБанка.
 *
 * Формат повторяет образец банка: файл .xls, лист «Лист1», колонки
 * LS, FIO, Kod street, STREET, HOUSE, KV, SUMM. Долг — положительное число,
 * переплата — отрицательное.
 */
class OsbbExport extends OsbbImport {

    /**
     * Строки файла задолженности ОСББ
     *
     * @param int $agentId
     *
     * @return array array('rows' => array, 'noAccount' => array, 'totalDebt' => int, 'totalOverpay' => int)
     */
    public function buildPrivatDebtRows($agentId) {
        $result = array('rows' => array(), 'noAccount' => array(), 'totalDebt' => 0, 'totalOverpay' => 0);
        $today = date('Y-m-d');
        $data = simple_queryall("SELECT `p`.`login`,`p`.`account`,`p`.`date_to`,`u`.`Cash`,`r`.`realname`,"
                . "`street`.`id` AS `streetid`,`street`.`streetname`,`street`.`streetalias`,`build`.`buildnum`,`apt`.`apt` "
                . "FROM `" . self::TABLE_PREMISES . "` `p` "
                . "INNER JOIN `users` `u` ON `u`.`login`=`p`.`login` "
                . "LEFT JOIN `realname` `r` ON `r`.`login`=`p`.`login` "
                . "LEFT JOIN `address` ON `address`.`login`=`p`.`login` "
                . "LEFT JOIN `apt` ON `apt`.`id`=`address`.`aptid` "
                . "LEFT JOIN `build` ON `build`.`id`=`apt`.`buildid` "
                . "LEFT JOIN `street` ON `street`.`id`=`build`.`streetid` "
                . "WHERE `p`.`agentid`=" . $this->q(intval($agentId)) . " ORDER BY `p`.`account`,`p`.`id`");
        if (empty($data)) {
            return ($result);
        }
        foreach ($data as $each) {
            if (!empty($each['date_to']) and $each['date_to'] < $today) {
                continue; // помещение выведено из начислений
            }
            if (is_null($each['account']) or $each['account'] === '') {
                $result['noAccount'][] = $each['login'];
                continue;
            }
            $debtCents = -((int) round(((float) $each['Cash']) * 100));
            if ($debtCents > 0) {
                $result['totalDebt'] += $debtCents;
            } else {
                $result['totalOverpay'] += -$debtCents;
            }
            // код улицы: числовой псевдоним улицы из Ubilling, иначе её номер в справочнике
            $streetCode = (preg_match('/^\d+$/', (string) $each['streetalias'])) ? (int) $each['streetalias'] : (int) $each['streetid'];
            $result['rows'][] = array(
                'ls' => $each['account'],
                'fio' => trim((string) $each['realname']),
                'streetCode' => $streetCode,
                'street' => (string) $each['streetname'],
                'house' => (string) $each['buildnum'],
                'kv' => (string) $each['apt'],
                'debtCents' => $debtCents,
                'login' => $each['login'],
            );
        }
        return ($result);
    }

    /**
     * Формирует файл .xls задолженности для ПриватБанка
     *
     * @param array $rows строки из buildPrivatDebtRows
     *
     * @return string содержимое файла
     */
    public function buildPrivatDebtXls($rows) {
        $xls = new OsbbXlsWriter('Лист1');
        $widths = array(2389, 10126, 3555, 6030, 1649, 1649, 2730);
        foreach ($widths as $col => $width) {
            $xls->setWidth($col, $width);
        }
        $headers = array('LS', 'FIO', 'Kod street', 'STREET', 'HOUSE', 'KV', 'SUMM');
        foreach ($headers as $col => $title) {
            $xls->text(0, $col, $title);
        }
        $line = 1;
        foreach ($rows as $each) {
            $xls->text($line, 0, $each['ls']);
            $xls->text($line, 1, $each['fio']);
            $xls->number($line, 2, $each['streetCode']);
            $xls->text($line, 3, $each['street']);
            $xls->text($line, 4, $each['house']);
            if (preg_match('/^\d{1,9}$/', $each['kv'])) {
                $xls->number($line, 5, (int) $each['kv']);
            } else {
                $xls->text($line, 5, $each['kv']);
            }
            $xls->money($line, 6, $each['debtCents'] / 100);
            $line++;
        }
        return ($xls->build());
    }

    /**
     * Отдаёт файл задолженности в браузер и завершает работу
     *
     * @param int $agentId
     *
     * @return string текст ошибки, если файл сформировать не удалось
     */
    public function sendPrivatDebtFile($agentId) {
        $agentId = intval($agentId);
        if (!isset($this->agents[$agentId])) {
            return (__('OSBB is not selected'));
        }
        $data = $this->buildPrivatDebtRows($agentId);
        if (empty($data['rows'])) {
            return (__('No premises with account numbers to export'));
        }
        $content = $this->buildPrivatDebtXls($data['rows']);
        if ($content === '') {
            return (__('File is too large to export'));
        }
        log_register('OSBB PRIVAT DEBT FILE AGENT [' . $agentId . '] ROWS `' . sizeof($data['rows']) . '` DEBT `' . self::centsToStr($data['totalDebt']) . '`');
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/vnd.ms-excel');
        header('Content-Disposition: attachment; filename="pb_borg_' . $agentId . '_' . date('Y-m-d') . '.xls"');
        header('Content-Length: ' . strlen($content));
        die($content);
    }

    /**
     * Кнопки разделов модуля, с выгрузкой для ПриватБанка
     *
     * @return string
     */
    public function renderControls() {
        $result = parent::renderControls();
        $delimiter = wf_delimiter();
        if (substr($result, -strlen($delimiter)) == $delimiter) {
            $result = substr($result, 0, -strlen($delimiter));
        }
        $result .= wf_Link(self::URL_ME . '&action=privatfile', wf_img('skins/excel.gif') . ' ' . __('Debt file for PrivatBank'), false, 'ubButton');
        return ($result . $delimiter);
    }

    /**
     * Экран выгрузки файла задолженности: выбор ОСББ, итоги, просмотр строк, кнопка скачивания
     *
     * @param int $agentId
     *
     * @return string
     */
    public function renderPrivatDebtScreen($agentId) {
        $agentId = intval($agentId);
        if (!isset($this->agents[$agentId])) {
            $agentIds = array_keys($this->agents);
            $agentId = (!empty($agentIds)) ? $agentIds[0] : 0;
        }
        $result = $this->renderAgentPicker('privatfile', $agentId);
        if (empty($agentId)) {
            return ($result);
        }
        $data = $this->buildPrivatDebtRows($agentId);
        $result .= wf_tag('h3') . $this->h($this->agents[$agentId]['contrname']) . ', ' . date('d.m.Y') . wf_tag('h3', true);
        if (empty($data['rows'])) {
            $result .= $this->messages->getStyledMessage(__('No premises with account numbers to export'), 'warning');
        } else {
            $result .= $this->messages->getStyledMessage(__('Rows in file') . ': ' . sizeof($data['rows']) . ', ' . __('Total debt') . ': ' . self::centsToStr($data['totalDebt'])
                    . ', ' . __('total overpayment') . ': ' . self::centsToStr($data['totalOverpay']), 'success');
            $result .= wf_Link(self::URL_ME . '&action=privatfile&agentid=' . $agentId . '&download=xls', wf_img('skins/excel.gif') . ' ' . __('Download file for PrivatBank'), false, 'ubButton');
            $result .= wf_delimiter();
        }
        if (!empty($data['noAccount'])) {
            $result .= $this->messages->getStyledMessage(__('Premises without account number are not exported') . ': ' . $this->h(implode(', ', $data['noAccount'])), 'warning');
        }
        if (!empty($data['rows'])) {
            $cells = wf_TableCell('LS') . wf_TableCell('FIO') . wf_TableCell('Kod street') . wf_TableCell('STREET') . wf_TableCell('HOUSE') . wf_TableCell('KV') . wf_TableCell('SUMM');
            $rows = wf_TableRow($cells, 'row1');
            foreach ($data['rows'] as $each) {
                $cells = wf_TableCell(wf_Link(self::URL_ME . '&username=' . $each['login'], $this->h($each['ls'])));
                $cells .= wf_TableCell($this->h($each['fio'])) . wf_TableCell($each['streetCode']) . wf_TableCell($this->h($each['street']))
                        . wf_TableCell($this->h($each['house'])) . wf_TableCell($this->h($each['kv'])) . wf_TableCell(self::centsToStr($each['debtCents']));
                $rows .= wf_TableRow($cells, 'row5');
            }
            $result .= wf_TableBody($rows, '100%', '0', 'sortable');
        }
        return ($result);
    }
}
