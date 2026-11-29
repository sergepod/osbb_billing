<?php

/*
 * Модуль «ОСББ»: общение с правлением в кабинете жильца —
 * объявления, опросы, заявки, список должников, документы, контакты.
 * Подключается кабинетом автоматически; вызывается из osbbc_render().
 */

/**
 * Возвращает строку интерфейса раздела общения на языке кабинета
 */
function osbbcm_t($key) {
    global $lang;
    static $dict = array(
        'uk' => array(
            'announcements' => 'Оголошення',
            'polls' => 'Опитування',
            'vote' => 'Проголосувати',
            'voted' => 'Ваш голос враховано',
            'vote_error' => 'Не вдалося врахувати голос',
            'your_vote' => 'Ваша відповідь',
            'votes' => 'Голосів',
            'area' => 'Площа, м²',
            'answer' => 'Відповідь',
            'poll_closed' => 'Опитування завершено',
            'poll_open' => 'Опитування триває',
            'poll_note' => 'Один особовий рахунок — один голос. Опитування не є рішенням загальних зборів.',
            'requests' => 'Звернення до правління',
            'request_text' => 'Опишіть питання або проблему',
            'request_send' => 'Надіслати звернення',
            'request_sent' => 'Звернення надіслано',
            'request_empty' => 'Напишіть текст звернення',
            'request_limit' => 'У вас уже є п’ять звернень без відповіді. Дочекайтеся відповіді правління.',
            'my_requests' => 'Мої звернення',
            'date' => 'Дата',
            'request' => 'Звернення',
            'status' => 'Стан',
            'reply' => 'Відповідь правління',
            'st_new' => 'Нове',
            'st_work' => 'В роботі',
            'st_done' => 'Виконано',
            'st_answered' => 'Є відповідь',
            'reply_support' => 'Відповідь підтримки',
            'st_closed' => 'Закрито',
            'help' => 'Допомога',
            'to_board' => 'Правлінню ОСББ',
            'to_support' => 'У технічну підтримку',
            'ticket_sent' => 'Звернення до технічної підтримки надіслано',
            'my_requests_board' => 'Мої звернення до правління',
            'my_tickets' => 'Мої звернення до технічної підтримки',
            'no_announcements' => 'Оголошень поки немає',
            'no_polls' => 'Опитувань поки немає',
            'debtors' => 'Боржники будинку',
            'debtors_note' => 'Приміщення, борг яких перевищує нарахування за кількість місяців',
            'premise' => 'Приміщення',
            'debt' => 'Борг',
            'total' => 'Разом',
            'no_debtors' => 'Боржників немає',
            'documents' => 'Документи ОСББ',
            'document' => 'Документ',
            'download' => 'Завантажити',
            'doc_error' => 'Не вдалося отримати документ. Спробуйте пізніше.',
            'contacts' => 'Довідник потрібних контактів',
            'ct_name' => 'Назва',
            'ct_phone' => 'Телефон',
            'ct_note' => 'Примітка',
            'vehicles' => 'Автомобілі',
            'my_vehicles' => 'Мої автомобілі',
            'veh_make' => 'Марка і модель',
            'veh_plate' => 'Номер',
            'veh_add' => 'Додати автомобіль',
            'veh_added' => 'Автомобіль додано',
            'veh_deleted' => 'Автомобіль видалено',
            'veh_bad_plate' => 'У номері має бути щонайменше 3 літери або цифри',
            'veh_limit' => 'На одне приміщення можна записати не більше п’яти автомобілів',
            'veh_exists' => 'Цей автомобіль уже записано',
            'veh_delete' => 'Видалити',
            'veh_note' => 'Сусіди зможуть знайти ваше приміщення за номером або маркою автомобіля. Ім’я їм не показується, телефон — лише якщо ви це дозволили.',
            'veh_phone' => 'Телефон водія',
            'veh_phone_show' => 'Показувати цей телефон сусідам у пошуку, щоб вам могли подзвонити, якщо автомобіль заважає',
            'veh_phone_col' => 'Телефон для сусідів',
            'veh_phone_hidden' => 'не показується',
            'veh_phone_bad' => 'Телефон може містити цифри, пробіли, дужки, дефіси і плюс на початку, щонайменше 7 цифр',
            'veh_phone_saved' => 'Телефон для сусідів збережено',
            'veh_phone_save' => 'Зберегти',
            'veh_phone_hint' => 'Щоб сховати телефон, очистіть поле і збережіть.',
            'veh_call' => 'Телефон',
            'veh_search' => 'Пошук сусіда за автомобілем',
            'veh_search_hint' => 'Номер або марка, щонайменше 3 символи',
            'veh_find' => 'Знайти',
            'veh_none' => 'Нічого не знайдено',
            'veh_short' => 'Введіть щонайменше 3 символи',
        ),
        'ru' => array(
            'announcements' => 'Объявления',
            'polls' => 'Опросы',
            'vote' => 'Проголосовать',
            'voted' => 'Ваш голос учтён',
            'vote_error' => 'Не удалось учесть голос',
            'your_vote' => 'Ваш ответ',
            'votes' => 'Голосов',
            'area' => 'Площадь, м²',
            'answer' => 'Ответ',
            'poll_closed' => 'Опрос завершён',
            'poll_open' => 'Опрос идёт',
            'poll_note' => 'Один лицевой счёт — один голос. Опрос не является решением общего собрания.',
            'requests' => 'Обращения в правление',
            'request_text' => 'Опишите вопрос или проблему',
            'request_send' => 'Отправить обращение',
            'request_sent' => 'Обращение отправлено',
            'request_empty' => 'Напишите текст обращения',
            'request_limit' => 'У вас уже есть пять обращений без ответа. Дождитесь ответа правления.',
            'my_requests' => 'Мои обращения',
            'date' => 'Дата',
            'request' => 'Обращение',
            'status' => 'Состояние',
            'reply' => 'Ответ правления',
            'st_new' => 'Новое',
            'st_work' => 'В работе',
            'st_done' => 'Выполнено',
            'st_answered' => 'Есть ответ',
            'reply_support' => 'Ответ поддержки',
            'st_closed' => 'Закрыто',
            'help' => 'Помощь',
            'to_board' => 'Правлению ОСББ',
            'to_support' => 'В техническую поддержку',
            'ticket_sent' => 'Обращение в техническую поддержку отправлено',
            'my_requests_board' => 'Мои обращения в правление',
            'my_tickets' => 'Мои обращения в техническую поддержку',
            'no_announcements' => 'Объявлений пока нет',
            'no_polls' => 'Опросов пока нет',
            'debtors' => 'Должники дома',
            'debtors_note' => 'Помещения, долг которых превышает начисления за число месяцев',
            'premise' => 'Помещение',
            'debt' => 'Долг',
            'total' => 'Итого',
            'no_debtors' => 'Должников нет',
            'documents' => 'Документы ОСББ',
            'document' => 'Документ',
            'download' => 'Скачать',
            'doc_error' => 'Не удалось получить документ. Попробуйте позже.',
            'contacts' => 'Справочник нужных контактов',
            'ct_name' => 'Название',
            'ct_phone' => 'Телефон',
            'ct_note' => 'Примечание',
            'vehicles' => 'Автомобили',
            'my_vehicles' => 'Мои автомобили',
            'veh_make' => 'Марка и модель',
            'veh_plate' => 'Номер',
            'veh_add' => 'Добавить автомобиль',
            'veh_added' => 'Автомобиль добавлен',
            'veh_deleted' => 'Автомобиль удалён',
            'veh_bad_plate' => 'В номере должно быть не меньше 3 букв или цифр',
            'veh_limit' => 'На одно помещение можно записать не больше пяти автомобилей',
            'veh_exists' => 'Этот автомобиль уже записан',
            'veh_delete' => 'Удалить',
            'veh_note' => 'Соседи смогут найти ваше помещение по номеру или марке автомобиля. Имя им не показывается, телефон — только если вы это разрешили.',
            'veh_phone' => 'Телефон водителя',
            'veh_phone_show' => 'Показывать этот телефон соседям в поиске, чтобы вам могли позвонить, если автомобиль мешает',
            'veh_phone_col' => 'Телефон для соседей',
            'veh_phone_hidden' => 'не показывается',
            'veh_phone_bad' => 'Телефон может содержать цифры, пробелы, скобки, дефисы и плюс в начале, не меньше 7 цифр',
            'veh_phone_saved' => 'Телефон для соседей сохранён',
            'veh_phone_save' => 'Сохранить',
            'veh_phone_hint' => 'Чтобы скрыть телефон, очистите поле и сохраните.',
            'veh_call' => 'Телефон',
            'veh_search' => 'Поиск соседа по автомобилю',
            'veh_search_hint' => 'Номер или марка, не меньше 3 символов',
            'veh_find' => 'Найти',
            'veh_none' => 'Ничего не найдено',
            'veh_short' => 'Введите не меньше 3 символов',
        ),
    );
    $code = (isset($lang) and $lang == 'russian') ? 'ru' : 'uk';
    return (isset($dict[$code][$key]) ? $dict[$code][$key] : $key);
}

/**
 * Обрезает и чистит строку из формы
 */
function osbbcm_clean($raw, $maxLen) {
    $text = trim(str_replace("\r", '', is_string($raw) ? $raw : ''));
    return (mb_substr($text, 0, $maxLen, 'UTF-8'));
}

/**
 * Приводит номер автомобиля к виду для поиска: заглавные буквы, без пробелов и дефисов,
 * похожие кириллические буквы заменены латинскими. Совпадает с OsbbCommunity::normalizePlate().
 */
function osbbcm_plateNorm($raw) {
    $plate = mb_strtoupper(trim(is_string($raw) ? $raw : ''), 'UTF-8');
    $plate = strtr($plate, array('А' => 'A', 'В' => 'B', 'Е' => 'E', 'І' => 'I', 'К' => 'K', 'М' => 'M', 'Н' => 'H', 'О' => 'O', 'Р' => 'P', 'С' => 'C', 'Т' => 'T', 'Х' => 'X', 'У' => 'Y'));
    $plate = preg_replace('/[^\p{L}\p{N}]/u', '', $plate);
    return (mb_substr($plate, 0, 20, 'UTF-8'));
}

/**
 * Проверяет телефон для связи с владельцем автомобиля.
 * Возвращает пустую строку, если телефон не задан, и false, если он записан неверно.
 */
function osbbcm_phone($raw) {
    $phone = trim(is_string($raw) ? $raw : '');
    if ($phone === '') {
        return ('');
    }
    if (!preg_match('/^\+?[0-9 ()\-]{7,20}$/', $phone) or strlen(preg_replace('/\D/', '', $phone)) < 7) {
        return (false);
    }
    return ($phone);
}

/**
 * Показывает автомобили помещения и поиск соседа по автомобилю.
 * В результатах поиска — дом и номер помещения, без имён; телефон — только если владелец разрешил.
 */
function osbbcm_renderVehicles($login, $agentId) {
    $body = '';
    $mine = simple_queryall("SELECT * FROM `osbb_vehicles` WHERE `login`=" . osbbc_q($login) . " ORDER BY `id`");
    if (!empty($mine)) {
        $rows = wf_TableRow(wf_TableCell(osbbcm_t('veh_plate')) . wf_TableCell(osbbcm_t('veh_make')) . wf_TableCell(osbbcm_t('veh_phone_col')) . wf_TableCell(''), 'row1');
        foreach ($mine as $each) {
            $delete = wf_Form(osbbc_url('auto'), 'POST', wf_HiddenInput('osbbdeletevehicle', $each['id']) . wf_Submit(osbbcm_t('veh_delete')), '');
            $phoneForm = wf_Form(osbbc_url('auto'), 'POST', wf_HiddenInput('osbbvehiclephone', $each['id'])
                    . wf_TextInput('phone', '', $each['phone'], false, 14) . wf_Submit(osbbcm_t('veh_phone_save')), '');
            if ($each['phone'] === '') {
                $phoneForm = osbbcm_t('veh_phone_hidden') . wf_tag('br') . $phoneForm;
            }
            $rows .= wf_TableRow(wf_TableCell(wf_tag('b') . osbbc_h($each['plate']) . wf_tag('b', true)) . wf_TableCell(osbbc_h($each['make']))
                    . wf_TableCell($phoneForm) . wf_TableCell($delete), 'row3');
        }
        $body .= wf_tag('p') . wf_tag('b') . osbbcm_t('my_vehicles') . wf_tag('b', true) . wf_tag('p', true) . wf_TableBody($rows, '100%', 0, 'mobile-table')
                . wf_tag('p') . osbbcm_t('veh_phone_hint') . wf_tag('p', true);
    }
    $inputs = wf_HiddenInput('osbbaddvehicle', 'true');
    $inputs .= wf_TextInput('make', osbbcm_t('veh_make'), '', true, 25);
    $inputs .= wf_TextInput('plate', osbbcm_t('veh_plate'), '', true, 12);
    $ownPhone = simple_query("SELECT `mobile` FROM `phones` WHERE `login`=" . osbbc_q($login) . " AND `mobile`<>'' LIMIT 1");
    $inputs .= wf_TextInput('phone', osbbcm_t('veh_phone'), (!empty($ownPhone) and osbbcm_phone($ownPhone['mobile'])) ? $ownPhone['mobile'] : '', true, 16);
    $inputs .= wf_CheckInput('showphone', osbbcm_t('veh_phone_show'), true, false);
    $inputs .= wf_Submit(osbbcm_t('veh_add'));
    $body .= wf_Form(osbbc_url('auto'), 'POST', $inputs, '') . wf_tag('p') . osbbcm_t('veh_note') . wf_tag('p', true);

    $search = osbbcm_clean(isset($_POST['osbbvehiclesearch']) ? $_POST['osbbvehiclesearch'] : '', 60);
    $inputs = wf_TextInput('osbbvehiclesearch', osbbcm_t('veh_search_hint'), $search, true, 20);
    $inputs .= wf_Submit(osbbcm_t('veh_find'));
    $body .= wf_tag('p') . wf_tag('b') . osbbcm_t('veh_search') . wf_tag('b', true) . wf_tag('p', true) . wf_Form(osbbc_url('auto'), 'POST', $inputs, '');
    if (isset($_POST['osbbvehiclesearch'])) {
        $norm = osbbcm_plateNorm($search);
        if (mb_strlen($search, 'UTF-8') < 3) {
            $body .= wf_tag('p') . osbbcm_t('veh_short') . wf_tag('p', true);
        } else {
            $like = "`v`.`make` LIKE " . osbbc_q('%' . addcslashes($search, '%_\\') . '%');
            if (mb_strlen($norm, 'UTF-8') >= 3) {
                $like .= " OR `v`.`plate_norm` LIKE " . osbbc_q('%' . $norm . '%');
            }
            $found = simple_queryall("SELECT `v`.`plate`,`v`.`make`,`v`.`phone`,`apt`.`apt`,`build`.`buildnum` FROM `osbb_vehicles` `v` "
                    . "INNER JOIN `osbb_premises` `p` ON `p`.`login`=`v`.`login` "
                    . "LEFT JOIN `address` ON `address`.`login`=`p`.`login` LEFT JOIN `apt` ON `address`.`aptid`=`apt`.`id` LEFT JOIN `build` ON `apt`.`buildid`=`build`.`id` "
                    . "WHERE `p`.`agentid`=" . osbbc_q($agentId) . " AND (" . $like . ") ORDER BY `v`.`plate_norm` LIMIT 20");
            if (empty($found)) {
                $body .= wf_tag('p') . osbbcm_t('veh_none') . wf_tag('p', true);
            } else {
                $rows = wf_TableRow(wf_TableCell(osbbcm_t('veh_plate')) . wf_TableCell(osbbcm_t('veh_make')) . wf_TableCell(osbbcm_t('premise'))
                        . wf_TableCell(osbbcm_t('veh_call')), 'row1');
                foreach ($found as $each) {
                    // телефон есть в записи, только если владелец разрешил показывать его соседям
                    $call = '—';
                    if ($each['phone'] !== '') {
                        $call = wf_Link('tel:' . preg_replace('/[^0-9+]/', '', $each['phone']), osbbc_h($each['phone']));
                    }
                    $rows .= wf_TableRow(wf_TableCell(wf_tag('b') . osbbc_h($each['plate']) . wf_tag('b', true)) . wf_TableCell(osbbc_h($each['make']))
                            . wf_TableCell(osbbc_h(trim($each['buildnum'] . '/' . $each['apt'], '/'))) . wf_TableCell($call), 'row3');
                }
                $body .= wf_TableBody($rows, '100%', 0, 'mobile-table');
            }
        }
    }
    show_window(osbbcm_t('vehicles'), $body);
}

/**
 * Отдаёт документ ОСББ, полученный от ядра Ubilling, и завершает работу.
 * Возвращает false, если документ получить не удалось.
 */
function osbbcm_sendDocument($login, $premise, $docId) {
    $doc = simple_query("SELECT * FROM `osbb_documents` WHERE `id`=" . osbbc_q(intval($docId)) . " AND `agentid`=" . osbbc_q($premise['agentid']));
    if (empty($doc)) {
        return (false);
    }
    $content = zbs_remoteApiRequest('&action=osbbdoc&id=' . intval($docId) . '&login=' . rawurlencode($login));
    if (!is_string($content) or $content === '' or substr($content, 0, 6) == 'ERROR:') {
        return (false);
    }
    $types = array('pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'txt' => 'text/plain');
    $ext = strtolower(pathinfo($doc['origname'], PATHINFO_EXTENSION));
    $ext = preg_match('/^[a-z0-9]{1,5}$/', $ext) ? $ext : 'bin';
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: ' . (isset($types[$ext]) ? $types[$ext] : 'application/octet-stream'));
    header('Content-Disposition: attachment; filename="document_' . intval($doc['id']) . '.' . $ext . '"');
    header('Content-Length: ' . strlen($content));
    die($content);
}

/**
 * Обрабатывает действия жильца: голос в опросе, новое обращение, скачивание документа.
 * Возвращает сообщение для показа или пустую строку.
 */
function osbbcm_handle($login, $premise) {
    if (isset($_GET['doc'])) {
        if (!osbbcm_sendDocument($login, $premise, $_GET['doc'])) {
            return (osbbcm_t('doc_error'));
        }
    }
    if (isset($_POST['osbbvote']) and isset($_POST['option'])) {
        $pollId = intval($_POST['osbbvote']);
        $option = intval($_POST['option']);
        $poll = simple_query("SELECT * FROM `osbb_polls` WHERE `id`=" . osbbc_q($pollId) . " AND `agentid`=" . osbbc_q($premise['agentid']) . " AND `status`='open'");
        if (empty($poll) or $option < 0 or $option >= sizeof(explode("\n", $poll['options']))) {
            return (osbbcm_t('vote_error'));
        }
        // повторный голос того же счёта отклоняет уникальный ключ
        nr_query("INSERT IGNORE INTO `osbb_poll_votes` (`poll_id`,`login`,`option_idx`,`voted_at`) VALUES ("
                . osbbc_q($pollId) . "," . osbbc_q($login) . "," . osbbc_q($option) . "," . osbbc_q(date('Y-m-d H:i:s')) . ")");
        return (osbbcm_t('voted'));
    }
    if (isset($_POST['osbbaddvehicle'])) {
        $make = osbbcm_clean(isset($_POST['make']) ? $_POST['make'] : '', 60);
        $plate = osbbcm_clean(isset($_POST['plate']) ? $_POST['plate'] : '', 20);
        $norm = osbbcm_plateNorm($plate);
        if (mb_strlen($norm, 'UTF-8') < 3) {
            return (osbbcm_t('veh_bad_plate'));
        }
        // телефон записывается, только если жилец отметил согласие показывать его соседям
        $phone = '';
        if (!empty($_POST['showphone'])) {
            $phone = osbbcm_phone(isset($_POST['phone']) ? $_POST['phone'] : '');
            if ($phone === false) {
                return (osbbcm_t('veh_phone_bad'));
            }
        }
        $count = simple_query("SELECT COUNT(*) AS `cnt` FROM `osbb_vehicles` WHERE `login`=" . osbbc_q($login));
        if (!empty($count) and intval($count['cnt']) >= 5) {
            return (osbbcm_t('veh_limit'));
        }
        $exists = simple_query("SELECT `id` FROM `osbb_vehicles` WHERE `login`=" . osbbc_q($login) . " AND `plate_norm`=" . osbbc_q($norm));
        if (!empty($exists)) {
            return (osbbcm_t('veh_exists'));
        }
        nr_query("INSERT INTO `osbb_vehicles` (`login`,`make`,`plate`,`plate_norm`,`phone`,`created_at`) VALUES ("
                . osbbc_q($login) . "," . osbbc_q($make) . "," . osbbc_q(mb_strtoupper($plate, 'UTF-8')) . "," . osbbc_q($norm) . "," . osbbc_q($phone) . ","
                . osbbc_q(date('Y-m-d H:i:s')) . ")");
        return (osbbcm_t('veh_added'));
    }
    if (isset($_POST['osbbvehiclephone'])) {
        // изменить можно только телефон автомобиля своего помещения; пустое поле скрывает телефон
        $phone = osbbcm_phone(isset($_POST['phone']) ? $_POST['phone'] : '');
        if ($phone === false) {
            return (osbbcm_t('veh_phone_bad'));
        }
        nr_query("UPDATE `osbb_vehicles` SET `phone`=" . osbbc_q($phone) . " WHERE `id`=" . osbbc_q(intval($_POST['osbbvehiclephone'])) . " AND `login`=" . osbbc_q($login));
        return (osbbcm_t('veh_phone_saved'));
    }
    if (isset($_POST['osbbdeletevehicle'])) {
        // удалить можно только автомобиль своего помещения
        nr_query("DELETE FROM `osbb_vehicles` WHERE `id`=" . osbbc_q(intval($_POST['osbbdeletevehicle'])) . " AND `login`=" . osbbc_q($login));
        return (osbbcm_t('veh_deleted'));
    }
    if (isset($_POST['osbbrequest'])) {
        $body = osbbcm_clean(isset($_POST['body']) ? $_POST['body'] : '', 2000);
        if ($body === '') {
            return (osbbcm_t('request_empty'));
        }
        if (isset($_POST['target']) and $_POST['target'] == 'support' and osbbcm_supportEnabled()) {
            $open = simple_query("SELECT COUNT(*) AS `cnt` FROM `ticketing` WHERE `from`=" . osbbc_q($login) . " AND `replyid` IS NULL AND `status`='0'");
            if (!empty($open) and intval($open['cnt']) >= 5) {
                return (osbbcm_t('request_limit'));
            }
            if (function_exists('zbs_TicketCreate')) {
                zbs_TicketCreate($login, 'NULL', $body);
            } else {
                nr_query("INSERT INTO `ticketing` (`date`,`replyid`,`status`,`from`,`to`,`text`) VALUES ("
                        . osbbc_q(date('Y-m-d H:i:s')) . ",NULL,'0'," . osbbc_q($login) . ",NULL," . osbbc_q($body) . ")");
            }
            return (osbbcm_t('ticket_sent'));
        }
        $open = simple_query("SELECT COUNT(*) AS `cnt` FROM `osbb_requests` WHERE `login`=" . osbbc_q($login) . " AND `status`='new'");
        if (!empty($open) and intval($open['cnt']) >= 5) {
            return (osbbcm_t('request_limit'));
        }
        nr_query("INSERT INTO `osbb_requests` (`agentid`,`login`,`body`,`status`,`created_at`) VALUES ("
                . osbbc_q($premise['agentid']) . "," . osbbc_q($login) . "," . osbbc_q($body) . ",'new'," . osbbc_q(date('Y-m-d H:i:s')) . ")");
        return (osbbcm_t('request_sent'));
    }
    return ('');
}

/**
 * Должники ОСББ для показа жильцам: номер помещения и долг, без имён.
 * Порог — долг больше начислений за заданное число месяцев (как для SMS).
 */
function osbbcm_debtors($agentId) {
    $settings = simple_query("SELECT `debt_months` FROM `osbb_agent_settings` WHERE `agentid`=" . osbbc_q($agentId));
    $months = empty($settings) ? 2 : max(0, intval($settings['debt_months']));
    $result = array('months' => $months, 'rows' => array(), 'total' => 0);
    $premises = simple_queryall("SELECT `p`.`login`,`u`.`Cash`,`apt`.`apt`,`build`.`buildnum` FROM `osbb_premises` `p` "
            . "INNER JOIN `users` `u` ON `u`.`login`=`p`.`login` "
            . "LEFT JOIN `address` ON `address`.`login`=`p`.`login` LEFT JOIN `apt` ON `address`.`aptid`=`apt`.`id` LEFT JOIN `build` ON `apt`.`buildid`=`build`.`id` "
            . "WHERE `p`.`agentid`=" . osbbc_q($agentId) . " AND `u`.`Cash`<0 AND (`p`.`date_to` IS NULL OR `p`.`date_to`>=CURDATE())");
    if (empty($premises)) {
        return ($result);
    }
    $regular = array();
    if ($months > 0) {
        $charges = simple_queryall("SELECT `c`.`login`,`c`.`amount` FROM `osbb_charges` `c` INNER JOIN `osbb_premises` `p` ON `p`.`login`=`c`.`login` "
                . "WHERE `p`.`agentid`=" . osbbc_q($agentId) . " AND `c`.`type`='regular' AND `c`.`regular_key` IS NOT NULL ORDER BY `c`.`period` DESC");
        if (!empty($charges)) {
            foreach ($charges as $each) {
                if (!isset($regular[$each['login']]) or sizeof($regular[$each['login']]) < $months) {
                    $regular[$each['login']][] = osbbc_cents($each['amount']);
                }
            }
        }
    }
    foreach ($premises as $each) {
        $debt = -osbbc_cents($each['Cash']);
        $threshold = isset($regular[$each['login']]) ? array_sum($regular[$each['login']]) : 0;
        if ($debt <= 0 or ( $months > 0 and $debt <= $threshold)) {
            continue;
        }
        $result['rows'][] = array('premise' => trim($each['buildnum'] . '/' . $each['apt'], '/'), 'debt' => $debt);
        $result['total'] += $debt;
    }
    usort($result['rows'], function ($a, $b) {
        return ($b['debt'] - $a['debt']);
    });
    return ($result);
}

/**
 * Можно ли писать в техподдержку (OSBB_HELP_SUPPORT в config/userstats.ini, по умолчанию — да)
 */
function osbbcm_supportEnabled() {
    $config = @parse_ini_file('config/userstats.ini');
    return (!isset($config['OSBB_HELP_SUPPORT']) or ! empty($config['OSBB_HELP_SUPPORT']));
}

/**
 * Показывает разделы общения с правлением на странице кабинета
 *
 * @param string $login
 * @param array $premise
 * @param string $page home|news|polls|help|auto
 */
function osbbcm_render($login, $premise, $page = 'home') {
    $agentId = intval($premise['agentid']);
    $settings = simple_query("SELECT * FROM `osbb_community_settings` WHERE `agentid`=" . osbbc_q($agentId));

    if ($page == 'news') {
        $announcements = simple_queryall("SELECT * FROM `osbb_announcements` WHERE `agentid`=" . osbbc_q($agentId) . " ORDER BY `id` DESC LIMIT 30");
        $body = '';
        if (!empty($announcements)) {
            foreach ($announcements as $each) {
                $body .= wf_tag('p') . wf_tag('b') . osbbc_h($each['title']) . wf_tag('b', true) . ' — ' . osbbc_h(substr($each['created_at'], 0, 10))
                        . wf_tag('br') . nl2br(osbbc_h($each['body'])) . wf_tag('p', true);
            }
        }
        show_window(osbbcm_t('announcements'), ($body !== '') ? $body : osbbcm_t('no_announcements'));
        // должники
        if (!empty($settings) and ! empty($settings['debtors_public'])) {
            $debtors = osbbcm_debtors($agentId);
            if (empty($debtors['rows'])) {
                show_window(osbbcm_t('debtors'), osbbcm_t('no_debtors'));
            } else {
                $rows = wf_TableRow(wf_TableCell(osbbcm_t('premise')) . wf_TableCell(osbbcm_t('debt')), 'row1');
                foreach ($debtors['rows'] as $each) {
                    $rows .= wf_TableRow(wf_TableCell(osbbc_h($each['premise'])) . wf_TableCell(osbbc_money($each['debt'])), 'row3');
                }
                $rows .= wf_TableRow(wf_TableCell(wf_tag('b') . osbbcm_t('total') . wf_tag('b', true)) . wf_TableCell(wf_tag('b') . osbbc_money($debtors['total']) . wf_tag('b', true)), 'row3');
                $body = wf_TableBody($rows, '100%', 0, 'mobile-table');
                if ($debtors['months'] > 0) {
                    $body .= wf_tag('p') . osbbcm_t('debtors_note') . ': ' . $debtors['months'] . wf_tag('p', true);
                }
                show_window(osbbcm_t('debtors'), $body);
            }
        }

        return;
    }

    if ($page == 'polls') {
        // опросы: открытые и пять последних завершённых
        $polls = simple_queryall("(SELECT * FROM `osbb_polls` WHERE `agentid`=" . osbbc_q($agentId) . " AND `status`='open') UNION ALL "
                . "(SELECT * FROM `osbb_polls` WHERE `agentid`=" . osbbc_q($agentId) . " AND `status`='closed' ORDER BY `id` DESC LIMIT 5) ORDER BY `id` DESC");
        if (empty($polls)) {
            show_window(osbbcm_t('polls'), osbbcm_t('no_polls'));
        } else {
            $body = '';
            foreach ($polls as $poll) {
                $options = explode("\n", $poll['options']);
                $mine = simple_query("SELECT `option_idx` FROM `osbb_poll_votes` WHERE `poll_id`=" . osbbc_q($poll['id']) . " AND `login`=" . osbbc_q($login));
                $body .= wf_tag('p') . wf_tag('b') . osbbc_h($poll['title']) . wf_tag('b', true) . ' — '
                        . (($poll['status'] == 'open') ? osbbcm_t('poll_open') : osbbcm_t('poll_closed'));
                if (trim((string) $poll['body']) !== '') {
                    $body .= wf_tag('br') . nl2br(osbbc_h($poll['body']));
                }
                $body .= wf_tag('p', true);
                if ($poll['status'] == 'open' and empty($mine)) {
                    $inputs = wf_HiddenInput('osbbvote', $poll['id']);
                    foreach ($options as $idx => $text) {
                        $inputs .= wf_RadioInput('option', osbbc_h($text), $idx, true, false);
                    }
                    $inputs .= wf_Submit(osbbcm_t('vote'));
                    $body .= wf_Form(osbbc_url('polls'), 'POST', $inputs, '');
                } else {
                    $votes = array();
                    $rowsRaw = simple_queryall("SELECT `v`.`option_idx`, COUNT(*) AS `votes`, SUM(`p`.`area`) AS `area` FROM `osbb_poll_votes` `v` "
                            . "INNER JOIN `osbb_premises` `p` ON `p`.`login`=`v`.`login` WHERE `v`.`poll_id`=" . osbbc_q($poll['id']) . " GROUP BY `v`.`option_idx`");
                    if (!empty($rowsRaw)) {
                        foreach ($rowsRaw as $each) {
                            $votes[intval($each['option_idx'])] = $each;
                        }
                    }
                    $rows = wf_TableRow(wf_TableCell(osbbcm_t('answer')) . wf_TableCell(osbbcm_t('votes')) . wf_TableCell(osbbcm_t('area')), 'row1');
                    foreach ($options as $idx => $text) {
                        $label = osbbc_h($text);
                        if (!empty($mine) and intval($mine['option_idx']) == $idx) {
                            $label = wf_tag('b') . $label . wf_tag('b', true) . ' (' . osbbcm_t('your_vote') . ')';
                        }
                        $rows .= wf_TableRow(wf_TableCell($label) . wf_TableCell(isset($votes[$idx]) ? intval($votes[$idx]['votes']) : 0)
                                . wf_TableCell(isset($votes[$idx]) ? number_format((float) $votes[$idx]['area'], 2, '.', '') : '0.00'), 'row3');
                    }
                    $body .= wf_TableBody($rows, '100%', 0, 'mobile-table');
                }
            }
            $body .= wf_tag('p') . osbbcm_t('poll_note') . wf_tag('p', true);
            show_window(osbbcm_t('polls'), $body);
        }

        return;
    }

    if ($page == 'help') {
        // обращения
        $inputs = wf_HiddenInput('osbbrequest', 'true');
        if (osbbcm_supportEnabled()) {
            $inputs .= wf_RadioInput('target', osbbcm_t('to_board'), 'board', false, true) . ' ';
            $inputs .= wf_RadioInput('target', osbbcm_t('to_support'), 'support', true, false);
        }
        $inputs .= wf_TextArea('body', osbbcm_t('request_text'), '', true, '40x4');
        $inputs .= wf_Submit(osbbcm_t('request_send'));
        $body = wf_Form(osbbc_url('help'), 'POST', $inputs, '');
        $requests = simple_queryall("SELECT * FROM `osbb_requests` WHERE `login`=" . osbbc_q($login) . " ORDER BY `id` DESC LIMIT 20");
        if (!empty($requests)) {
            $rows = wf_TableRow(wf_TableCell(osbbcm_t('date')) . wf_TableCell(osbbcm_t('request')) . wf_TableCell(osbbcm_t('status')) . wf_TableCell(osbbcm_t('reply')), 'row1');
            foreach ($requests as $each) {
                $rows .= wf_TableRow(wf_TableCell(osbbc_h(substr($each['created_at'], 0, 10))) . wf_TableCell(nl2br(osbbc_h($each['body'])))
                        . wf_TableCell(osbbcm_t('st_' . $each['status'])) . wf_TableCell(nl2br(osbbc_h((string) $each['reply']))), 'row3');
            }
            $body .= wf_tag('p') . wf_tag('b') . osbbcm_t('my_requests_board') . wf_tag('b', true) . wf_tag('p', true) . wf_TableBody($rows, '100%', 0, 'mobile-table');
        }
        show_window(osbbcm_t('help'), $body);


        // мои обращения в техподдержку с ответами
        if (osbbcm_supportEnabled()) {
            $tickets = simple_queryall("SELECT * FROM `ticketing` WHERE `from`=" . osbbc_q($login) . " AND `replyid` IS NULL ORDER BY `id` DESC LIMIT 20");
            if (!empty($tickets)) {
                $rows = wf_TableRow(wf_TableCell(osbbcm_t('date')) . wf_TableCell(osbbcm_t('request')) . wf_TableCell(osbbcm_t('status')) . wf_TableCell(osbbcm_t('reply_support')), 'row1');
                foreach ($tickets as $each) {
                    $replies = simple_queryall("SELECT `text` FROM `ticketing` WHERE `replyid`=" . osbbc_q($each['id']) . " AND `from`='NULL' ORDER BY `id`");
                    $replyText = array();
                    if (!empty($replies)) {
                        foreach ($replies as $reply) {
                            $replyText[] = nl2br(osbbc_h($reply['text']));
                        }
                    }
                    $rows .= wf_TableRow(wf_TableCell(osbbc_h(substr($each['date'], 0, 10))) . wf_TableCell(nl2br(osbbc_h($each['text'])))
                            . wf_TableCell(osbbcm_t($each['status'] ? 'st_closed' : (empty($replyText) ? 'st_new' : 'st_answered')))
                            . wf_TableCell(implode(wf_tag('hr'), $replyText)), 'row3');
                }
                show_window(osbbcm_t('my_tickets'), wf_TableBody($rows, '100%', 0, 'mobile-table'));
            }
        }
        return;
    }

    if ($page == 'auto') {
        osbbcm_renderVehicles($login, $agentId);
        return;
    }

    // главная: документы и справочник контактов
    // документы
    $documents = simple_queryall("SELECT * FROM `osbb_documents` WHERE `agentid`=" . osbbc_q($agentId) . " ORDER BY `id` DESC LIMIT 100");
    if (!empty($documents)) {
        $rows = wf_TableRow(wf_TableCell(osbbcm_t('date')) . wf_TableCell(osbbcm_t('document')) . wf_TableCell(''), 'row1');
        foreach ($documents as $each) {
            $rows .= wf_TableRow(wf_TableCell(osbbc_h(substr($each['created_at'], 0, 10))) . wf_TableCell(osbbc_h($each['title']))
                    . wf_TableCell(wf_Link('?module=osbb&doc=' . intval($each['id']), osbbcm_t('download'), false, '', 'target="_blank"')), 'row3');
        }
        show_window(osbbcm_t('documents'), wf_TableBody($rows, '100%', 0, 'mobile-table'));
    }

    // справочник нужных контактов: записи по разделам, затем свободный текст из настроек
    $body = '';
    $contacts = simple_queryall("SELECT * FROM `osbb_contacts` WHERE `agentid`=" . osbbc_q($agentId) . " ORDER BY `sort`, `category`, `name`, `id`");
    if (!empty($contacts)) {
        $groups = array();
        foreach ($contacts as $each) {
            $groups[$each['category']][] = $each;
        }
        foreach ($groups as $category => $items) {
            if ($category !== '') {
                $body .= wf_tag('p') . wf_tag('b') . osbbc_h($category) . wf_tag('b', true) . wf_tag('p', true);
            }
            $rows = wf_TableRow(wf_TableCell(osbbcm_t('ct_name'), '40%') . wf_TableCell(osbbcm_t('ct_phone'), '25%') . wf_TableCell(osbbcm_t('ct_note')), 'row1');
            foreach ($items as $each) {
                // каждый номер — отдельная ссылка для звонка
                $phones = array();
                foreach (preg_split('/[,;]/', $each['phone']) as $number) {
                    $number = trim($number);
                    if ($number !== '') {
                        $phones[] = wf_Link('tel:' . preg_replace('/[^0-9+]/', '', $number), osbbc_h($number));
                    }
                }
                $rows .= wf_TableRow(wf_TableCell(osbbc_h($each['name'])) . wf_TableCell(implode(wf_tag('br'), $phones)) . wf_TableCell(osbbc_h($each['note'])), 'row3');
            }
            $body .= wf_TableBody($rows, '100%', 0, 'mobile-table');
        }
    }
    if (!empty($settings) and trim((string) $settings['contacts']) !== '') {
        $body .= wf_tag('p') . nl2br(osbbc_h($settings['contacts'])) . wf_tag('p', true);
    }
    if ($body !== '') {
        show_window(osbbcm_t('contacts'), $body);
    }
}
