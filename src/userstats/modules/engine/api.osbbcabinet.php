<?php

/*
 * Модуль «ОСББ»: кабинет жильца.
 *
 * Файл подключается кабинетом Ubilling автоматически вместе с остальными
 * библиотеками из modules/engine. Работает только при OSBB_CABINET=1
 * в config/userstats.ini.
 *
 * Что делает:
 *  - позволяет входить по номеру лицевого счёта вместо логина;
 *  - открывает жильцу раздел «ОСББ» вместо провайдерского профиля;
 *  - содержит функции раздела «ОСББ» (modules/general/osbb).
 */

/**
 * Проверяет, включён ли кабинет ОСББ
 *
 * @return bool
 */
function osbbc_enabled() {
    static $enabled = null;
    if (is_null($enabled)) {
        $config = @parse_ini_file('config/userstats.ini');
        $enabled = (!empty($config['OSBB_CABINET']));
    }
    return ($enabled);
}

/**
 * Экранирует значение для SQL и берёт в кавычки
 */
function osbbc_q($value) {
    return ("'" . mysql_real_escape_string((string) $value) . "'");
}

/**
 * Экранирует значение для HTML
 */
function osbbc_h($value) {
    return (htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'));
}

/**
 * Переводит копейки в строку с двумя знаками
 */
function osbbc_money($cents) {
    $sign = ($cents < 0) ? '-' : '';
    $cents = abs((int) $cents);
    return ($sign . intdiv($cents, 100) . '.' . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT));
}

/**
 * Переводит число из базы в копейки
 */
function osbbc_cents($value) {
    return ((int) round(((float) $value) * 100));
}

/**
 * Возвращает строку интерфейса на языке кабинета
 */
/**
 * Названия пунктов меню кабинета ОСББ на языке, выбранном жильцом.
 * В config/modules.d/osbb* в NAME записан ключ (OSBB_MENU_NEWS …), меню переводит его через __().
 * Переведено на все языки кабинета; язык, добавленный позже, получит английские названия.
 */
function osbbc_menuTranslate() {
    global $langglobal, $lang;
    $names = array(
        'ukrainian' => array('Оголошення', 'Опитування', 'Онлайн платежі', 'Оплати', 'Рух коштів', 'Допомога', 'Мої контакти', 'Авто'),
        'russian' => array('Объявления', 'Опросы', 'Онлайн платежи', 'Оплаты', 'Движение средств', 'Помощь', 'Мои контакты', 'Авто'),
        'english' => array('Announcements', 'Polls', 'Online payments', 'Payments', 'Account statement', 'Help', 'My contacts', 'Vehicles'),
        'spanish' => array('Anuncios', 'Encuestas', 'Pagos en línea', 'Pagos', 'Movimientos de cuenta', 'Ayuda', 'Mis contactos', 'Vehículos'),
        'belarusian' => array('Абвесткі', 'Апытанні', 'Анлайн-плацяжы', 'Аплаты', 'Рух сродкаў', 'Дапамога', 'Мае кантакты', 'Аўто'),
        'bulgarian' => array('Обяви', 'Анкети', 'Онлайн плащания', 'Плащания', 'Движение на средствата', 'Помощ', 'Моите контакти', 'Автомобили'),
        'georgian' => array('განცხადებები', 'გამოკითხვები', 'ონლაინ გადახდები', 'გადახდები', 'თანხების მოძრაობა', 'დახმარება', 'ჩემი კონტაქტები', 'ავტომობილები'),
        'hungarian' => array('Hirdetmények', 'Szavazások', 'Online fizetés', 'Befizetések', 'Pénzmozgás', 'Súgó', 'Elérhetőségeim', 'Járművek'),
        'romanian' => array('Anunțuri', 'Sondaje', 'Plăți online', 'Plăți', 'Mișcarea fondurilor', 'Ajutor', 'Contactele mele', 'Vehicule'),
    );
    $keys = array('OSBB_MENU_NEWS', 'OSBB_MENU_POLLS', 'OSBB_MENU_PAY', 'OSBB_MENU_PAYMENTS', 'OSBB_MENU_LEDGER', 'OSBB_MENU_HELP', 'OSBB_MENU_CONTACTS', 'OSBB_MENU_AUTO');
    $current = (isset($lang) and isset($names[$lang])) ? $names[$lang] : $names['english'];
    if (!is_array($langglobal)) {
        $langglobal = array();
    }
    foreach ($keys as $i => $key) {
        $langglobal['def'][$key] = $current[$i];
    }
}

osbbc_menuTranslate();

function osbbc_t($key) {
    global $lang;
    static $dict = array(
        'uk' => array(
            'title' => 'Мій рахунок ОСББ',
            'not_premise' => 'Цей обліковий запис не є приміщенням ОСББ.',
            'osbb' => 'ОСББ',
            'account' => 'Особовий рахунок',
            'address' => 'Адреса',
            'name' => 'ПІБ',
            'category' => 'Категорія',
            'area' => 'Площа, м²',
            'debt' => 'Борг',
            'overpayment' => 'Переплата',
            'no_debt' => 'Боргу немає',
            'pay' => 'Оплата',
            'pay_hint' => 'У Приват24 оберіть оплату комунальних послуг і вкажіть номер особового рахунку',
            'pay_button' => 'Сплатити через Приват24',
            'charges' => 'Нарахування',
            'month' => 'Місяць',
            'description' => 'Опис',
            'amount' => 'Сума',
            'receipt' => 'Квитанція',
            'download' => 'Завантажити PDF',
            'no_charges' => 'Нарахувань ще немає',
            'payments' => 'Оплати',
            'date' => 'Дата',
            'no_payments' => 'Оплат ще немає',
            'linked' => 'Мої приміщення',
            'total_debt' => 'Загальний борг за всіма приміщеннями',
            'delivery' => 'Мої контакти та квитанції',
            'pay_now' => 'Сплатити',
            'fixed_fee' => 'Щомісячна сума за договором',
            'requisites' => 'Реквізити для оплати з будь-якого банку',
            'req_receiver' => 'Отримувач',
            'req_edrpou' => 'Код ЄДРПОУ',
            'req_bank' => 'Банк',
            'req_purpose' => 'Призначення платежу',
            'req_hint' => 'Обов’язково вкажіть особовий рахунок у призначенні платежу — так оплату зарахують автоматично.',
            'purpose_text' => 'Внесок на утримання будинку',
            'purpose_account' => 'о/р',
            'pay_source' => 'Спосіб',
            'src_bank' => 'Банківський переказ',
            'src_online' => 'Онлайн',
            'src_cash' => 'Каса',
            'ledger' => 'Рух коштів',
            'debt_start' => 'Борг на початок',
            'charged' => 'Нараховано',
            'paid' => 'Сплачено',
            'debt_end' => 'Борг на кінець',
            'ledger_note' => 'Борг зі знаком «−» — переплата. Квартплата за місяць нараховується 1-го числа наступного місяця.',
            'my_contacts' => 'Мої контакти',
            'receipts_delivery' => 'Отримання квитанцій',
            'contacts_mobile' => 'Мобільний телефон',
            'contacts_mobile_hint' => 'наприклад 0671234567',
            'contacts_messengers' => 'Цей номер є в месенджерах:',
            'contacts_email' => 'Електронна пошта',
            'contacts_bad_mobile' => 'Номер телефону не розпізнано. Вкажіть його у вигляді 0671234567 або +380671234567',
            'contacts_bad_email' => 'Адресу електронної пошти не розпізнано',
            'contacts_note' => 'Контакти бачить правління ОСББ. Сусідам вони не показуються. На цей номер надходять SMS від ОСББ.',
            'contacts_email_needed' => 'Щоб отримувати квитанції поштою, вкажіть електронну пошту',
            'by_email' => 'Надсилати квитанції на електронну пошту',
            'by_telegram' => 'Надсилати квитанції в Telegram',
            'save' => 'Зберегти',
            'saved' => 'Збережено',
            'receipt_error' => 'Не вдалося отримати квитанцію. Спробуйте пізніше.',
            'regular' => 'Щомісячне нарахування',
            'recalc' => 'Перерахунок',
            'manual' => 'Нарахування',
            'sqm' => 'м²',
        ),
        'ru' => array(
            'title' => 'Мой счёт ОСББ',
            'not_premise' => 'Эта учётная запись не является помещением ОСББ.',
            'osbb' => 'ОСББ',
            'account' => 'Лицевой счёт',
            'address' => 'Адрес',
            'name' => 'ФИО',
            'category' => 'Категория',
            'area' => 'Площадь, м²',
            'debt' => 'Долг',
            'overpayment' => 'Переплата',
            'no_debt' => 'Долга нет',
            'pay' => 'Оплата',
            'pay_hint' => 'В Приват24 выберите оплату коммунальных услуг и укажите номер лицевого счёта',
            'pay_button' => 'Оплатить через Приват24',
            'charges' => 'Начисления',
            'month' => 'Месяц',
            'description' => 'Описание',
            'amount' => 'Сумма',
            'receipt' => 'Квитанция',
            'download' => 'Скачать PDF',
            'no_charges' => 'Начислений пока нет',
            'payments' => 'Оплаты',
            'date' => 'Дата',
            'no_payments' => 'Оплат пока нет',
            'linked' => 'Мои помещения',
            'total_debt' => 'Общий долг по всем помещениям',
            'delivery' => 'Мои контакты и квитанции',
            'pay_now' => 'Оплатить',
            'fixed_fee' => 'Ежемесячная сумма по договору',
            'requisites' => 'Реквизиты для оплаты из любого банка',
            'req_receiver' => 'Получатель',
            'req_edrpou' => 'Код ЕДРПОУ',
            'req_bank' => 'Банк',
            'req_purpose' => 'Назначение платежа',
            'req_hint' => 'Обязательно укажите лицевой счёт в назначении платежа — так оплату зачислят автоматически.',
            'purpose_text' => 'Внесок на утримання будинку',
            'purpose_account' => 'о/р',
            'pay_source' => 'Способ',
            'src_bank' => 'Банковский перевод',
            'src_online' => 'Онлайн',
            'src_cash' => 'Касса',
            'ledger' => 'Движение средств',
            'debt_start' => 'Долг на начало',
            'charged' => 'Начислено',
            'paid' => 'Оплачено',
            'debt_end' => 'Долг на конец',
            'ledger_note' => 'Долг со знаком «−» — переплата. Квартплата за месяц начисляется 1-го числа следующего месяца.',
            'my_contacts' => 'Мои контакты',
            'receipts_delivery' => 'Получение квитанций',
            'contacts_mobile' => 'Мобильный телефон',
            'contacts_mobile_hint' => 'например 0671234567',
            'contacts_messengers' => 'Этот номер есть в мессенджерах:',
            'contacts_email' => 'Электронная почта',
            'contacts_bad_mobile' => 'Номер телефона не распознан. Укажите его в виде 0671234567 или +380671234567',
            'contacts_bad_email' => 'Адрес электронной почты не распознан',
            'contacts_note' => 'Контакты видит правление ОСББ. Соседям они не показываются. На этот номер приходят SMS от ОСББ.',
            'contacts_email_needed' => 'Чтобы получать квитанции по почте, укажите электронную почту',
            'by_email' => 'Присылать квитанции на электронную почту',
            'by_telegram' => 'Присылать квитанции в Telegram',
            'save' => 'Сохранить',
            'saved' => 'Сохранено',
            'receipt_error' => 'Не удалось получить квитанцию. Попробуйте позже.',
            'regular' => 'Ежемесячное начисление',
            'recalc' => 'Перерасчёт',
            'manual' => 'Начисление',
            'sqm' => 'м²',
        ),
    );
    $code = (isset($lang) and $lang == 'russian') ? 'ru' : 'uk';
    return (isset($dict[$code][$key]) ? $dict[$code][$key] : $key);
}

/**
 * Возвращает помещение ОСББ по логину или пустой массив
 */
function osbbc_getPremise($login) {
    $result = simple_query("SELECT * FROM `osbb_premises` WHERE `login`=" . osbbc_q($login));
    return (empty($result) ? array() : $result);
}

/**
 * Ищет логин по номеру лицевого счёта и хешу пароля.
 * Номер уникален в пределах ОСББ, поэтому совпадение уточняется паролем.
 *
 * @param string $account только цифры
 * @param string $passwordHash md5 пароля
 *
 * @return string логин или пустая строка
 */
function osbbc_findLoginByAccount($account, $passwordHash) {
    if (!preg_match('/^[\p{L}\p{N}]{1,20}$/u', $account) or ! preg_match('/^[a-f0-9]{32}$/', $passwordHash)) {
        return ('');
    }
    $row = simple_query("SELECT `osbb_premises`.`login` FROM `osbb_premises` INNER JOIN `users` ON `users`.`login`=`osbb_premises`.`login` "
            . "WHERE `osbb_premises`.`account`=" . osbbc_q($account) . " AND MD5(`users`.`Password`)=" . osbbc_q($passwordHash) . " LIMIT 1");
    return (empty($row) ? '' : $row['login']);
}

/**
 * Проверяет пару «логин + хеш пароля»
 */
function osbbc_checkAuth($login, $passwordHash) {
    if (!preg_match('/^[a-f0-9]{32}$/', $passwordHash)) {
        return (false);
    }
    $row = simple_query("SELECT `login` FROM `users` WHERE `login`=" . osbbc_q($login) . " AND MD5(`Password`)=" . osbbc_q($passwordHash));
    return (!empty($row));
}

/**
 * Адрес помещения одной строкой
 */
function osbbc_address($login) {
    $row = simple_query("SELECT `city`.`cityname`,`street`.`streetname`,`build`.`buildnum`,`apt`.`apt` FROM `address` "
            . "INNER JOIN `apt` ON `address`.`aptid`=`apt`.`id` INNER JOIN `build` ON `apt`.`buildid`=`build`.`id` "
            . "INNER JOIN `street` ON `build`.`streetid`=`street`.`id` INNER JOIN `city` ON `street`.`cityid`=`city`.`id` "
            . "WHERE `address`.`login`=" . osbbc_q($login));
    if (empty($row)) {
        return ('');
    }
    return ($row['cityname'] . ', ' . $row['streetname'] . ' ' . $row['buildnum'] . '/' . $row['apt']);
}

/**
 * Адрес быстрой оплаты Приват24, если у ОСББ задан токен
 */
function osbbc_privatUrl($agentId, $account, $debtCents) {
    $settings = simple_query("SELECT `privat_token` FROM `osbb_agent_settings` WHERE `agentid`=" . osbbc_q(intval($agentId)));
    if (empty($settings) or empty($settings['privat_token'])) {
        return ('');
    }
    $params = array('token' => $settings['privat_token'], 'personalAccount' => (string) $account);
    if ($debtCents > 0) {
        $params['sum'] = osbbc_money($debtCents);
    }
    $params['outSource'] = 'QR-mob';
    return ('https://next.privat24.ua/payments/form/' . json_encode($params));
}

/**
 * Отдаёт квитанцию в PDF, полученную от ядра Ubilling, и завершает работу.
 * Возвращает false, если квитанцию получить не удалось.
 */
function osbbc_sendReceipt($login, $period) {
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $period)) {
        return (false);
    }
    $pdf = zbs_remoteApiRequest('&action=osbbreceipt&login=' . rawurlencode($login) . '&period=' . $period);
    if (!is_string($pdf) or substr($pdf, 0, 4) != '%PDF') {
        return (false);
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="receipt_' . $period . '.pdf"');
    header('Content-Length: ' . strlen($pdf));
    die($pdf);
}

/**
 * Страницы кабинета ОСББ: код страницы => модуль кабинета и опция видимости в config/userstats.ini.
 * Модули названы с цифрой, чтобы меню кабинета (оно сортирует модули по имени) шло в нужном порядке.
 * Главная — штатный пункт «Головна» кабинета, её скрыть нельзя.
 */
function osbbc_pages() {
    return (array(
        'home' => array('module' => 'osbb', 'option' => ''),
        'news' => array('module' => 'osbb1news', 'option' => 'OSBB_MENU_NEWS'),
        'polls' => array('module' => 'osbb2polls', 'option' => 'OSBB_MENU_POLLS'),
        'pay' => array('module' => 'osbb3pay', 'option' => 'OSBB_MENU_PAY'),
        'payments' => array('module' => 'osbb4payments', 'option' => 'OSBB_MENU_PAYMENTS'),
        'ledger' => array('module' => 'osbb5ledger', 'option' => 'OSBB_MENU_LEDGER'),
        'help' => array('module' => 'osbb6help', 'option' => 'OSBB_MENU_HELP'),
        'contacts' => array('module' => 'osbb7contacts', 'option' => 'OSBB_MENU_CONTACTS'),
        'auto' => array('module' => 'osbb8auto', 'option' => 'OSBB_MENU_AUTO'),
    ));
}

/**
 * Адрес страницы кабинета ОСББ
 */
function osbbc_url($page) {
    $pages = osbbc_pages();
    return ('?module=' . (isset($pages[$page]) ? $pages[$page]['module'] : 'osbb'));
}

/**
 * Включена ли страница кабинета в config/userstats.ini
 */
function osbbc_pageEnabled($page) {
    $pages = osbbc_pages();
    if (!isset($pages[$page])) {
        return (false);
    }
    if ($pages[$page]['option'] === '') {
        return (true);
    }
    $config = @parse_ini_file('config/userstats.ini');
    return (!empty($config[$pages[$page]['option']]));
}

/**
 * Точка входа модулей кабинета ОСББ: определяет жильца и показывает страницу
 *
 * @param string $page код страницы из osbbc_pages()
 *
 * @return void
 */
function osbbc_run($page) {
    if (!osbbc_enabled()) {
        show_window(__('Sorry'), __('This module is disabled'));
        return;
    }
    $userIp = zbs_UserDetectIp('debug');
    $userLogin = zbs_UserGetLoginByIp($userIp);
    if (empty($userLogin)) {
        return;
    }
    if (!osbbc_pageEnabled($page)) {
        show_window(__('Sorry'), __('This module is disabled'));
        return;
    }
    osbbc_render($userLogin, $page);
}

/**
 * Способ оплаты по примечанию платежа
 */
function osbbc_paymentSource($note) {
    $note = (string) $note;
    if (strpos($note, 'OSBB BANK:') === 0) {
        return (osbbc_t('src_bank'));
    }
    if (strpos($note, 'OP:') === 0) {
        return (osbbc_t('src_online'));
    }
    return (osbbc_t('src_cash'));
}

/**
 * Страница кабинета ОСББ
 *
 * @param string $login
 * @param string $page код страницы из osbbc_pages()
 *
 * @return void
 */
function osbbc_render($login, $page = 'home') {
    $premise = osbbc_getPremise($login);
    if (empty($premise)) {
        show_window(osbbc_t('title'), osbbc_t('not_premise'));
        return;
    }
    $notice = '';

    // квитанция
    if (isset($_GET['receipt']) and is_string($_GET['receipt'])) {
        if (!osbbc_sendReceipt($login, $_GET['receipt'])) {
            $notice = osbbc_t('receipt_error');
        }
    }

    // контакты и способы получения квитанций
    if (isset($_POST['osbbprefs'])) {
        $notice = osbbc_saveContacts($login, $_POST);
        $premise = osbbc_getPremise($login);
    }

    // действия разделов общения: голос, обращение, автомобиль, документ
    if (function_exists('osbbcm_handle')) {
        $communityNotice = osbbcm_handle($login, $premise);
        if ($communityNotice !== '') {
            $notice = $communityNotice;
        }
    }
    if ($notice !== '') {
        show_window('', wf_tag('b') . osbbc_h($notice) . wf_tag('b', true));
    }

    $agent = simple_query("SELECT * FROM `contrahens` WHERE `id`=" . osbbc_q($premise['agentid']));
    $category = simple_query("SELECT * FROM `osbb_categories` WHERE `id`=" . osbbc_q($premise['category_id']));
    $user = simple_query("SELECT `Cash` FROM `users` WHERE `login`=" . osbbc_q($login));
    $account = (!empty($premise['account'])) ? $premise['account'] : $login;
    $debt = empty($user) ? 0 : -osbbc_cents($user['Cash']);
    $info = function ($label, $value) {
        return (wf_TableRow(wf_TableCell($label, '35%', 'row1') . wf_TableCell($value), 'row3'));
    };
    $debtRow = function () use ($debt, $info) {
        if ($debt > 0) {
            return ($info(osbbc_t('debt'), wf_tag('b') . wf_tag('span', false, '', 'style="color:#b00000;"') . osbbc_money($debt) . wf_tag('span', true) . wf_tag('b', true)));
        }
        if ($debt < 0) {
            return ($info(osbbc_t('overpayment'), osbbc_money(-$debt)));
        }
        return ($info(osbbc_t('debt'), osbbc_t('no_debt')));
    };

    if ($page == 'home') {
        $realName = simple_query("SELECT `realname` FROM `realname` WHERE `login`=" . osbbc_q($login));
        $rows = $info(osbbc_t('osbb'), osbbc_h(empty($agent) ? '' : $agent['contrname']));
        $rows .= $info(osbbc_t('account'), wf_tag('b') . osbbc_h($account) . wf_tag('b', true));
        $rows .= $info(osbbc_t('address'), osbbc_h(osbbc_address($login)));
        $rows .= $info(osbbc_t('name'), osbbc_h(empty($realName) ? '' : $realName['realname']));
        $rows .= $info(osbbc_t('category'), osbbc_h(empty($category) ? '' : $category['name']));
        if (isset($premise['fixed_fee']) and (float) $premise['fixed_fee'] > 0) {
            $rows .= $info(osbbc_t('fixed_fee'), osbbc_h($premise['fixed_fee']));
        } else {
            $rows .= $info(osbbc_t('area'), osbbc_h($premise['area']));
        }
        $rows .= $debtRow();
        $body = wf_TableBody($rows, '100%', 0, 'mobile-table');
        if ($debt > 0 and osbbc_pageEnabled('pay')) {
            $body .= wf_tag('br') . wf_Link(osbbc_url('pay'), osbbc_t('pay_now'), false, 'ubButton');
        }
        show_window(osbbc_t('title'), $body);

        // связанные помещения: квартира и её кладовки
        $rootLogin = (!empty($premise['parent_login'])) ? $premise['parent_login'] : $login;
        $related = simple_queryall("SELECT `osbb_premises`.*, `users`.`Cash` FROM `osbb_premises` INNER JOIN `users` ON `users`.`login`=`osbb_premises`.`login` "
                . "WHERE `osbb_premises`.`login`=" . osbbc_q($rootLogin) . " OR `osbb_premises`.`parent_login`=" . osbbc_q($rootLogin) . " ORDER BY `osbb_premises`.`id`");
        if (!empty($related) and sizeof($related) > 1) {
            $cells = wf_TableCell(osbbc_t('account')) . wf_TableCell(osbbc_t('address')) . wf_TableCell(osbbc_t('debt'));
            $rows = wf_TableRow($cells, 'row1');
            $total = 0;
            foreach ($related as $each) {
                $eachDebt = -osbbc_cents($each['Cash']);
                $total += $eachDebt;
                $rows .= wf_TableRow(wf_TableCell(osbbc_h(!empty($each['account']) ? $each['account'] : $each['login']))
                        . wf_TableCell(osbbc_h(osbbc_address($each['login']))) . wf_TableCell(osbbc_money($eachDebt)), 'row3');
            }
            $linked = wf_TableBody($rows, '100%', 0, 'mobile-table');
            $linked .= wf_tag('b') . osbbc_t('total_debt') . ': ' . osbbc_money($total) . wf_tag('b', true);
            show_window(osbbc_t('linked'), $linked);
        }
        // документы и справочник контактов
        if (function_exists('osbbcm_render')) {
            osbbcm_render($login, $premise, 'home');
        }
        return;
    }

    if ($page == 'pay') {
        $rows = $info(osbbc_t('account'), wf_tag('b') . osbbc_h($account) . wf_tag('b', true));
        $rows .= $info(osbbc_t('address'), osbbc_h(osbbc_address($login)));
        $rows .= $debtRow();
        $body = wf_TableBody($rows, '100%', 0, 'mobile-table');
        $privatUrl = osbbc_privatUrl($premise['agentid'], $account, $debt);
        if ($privatUrl !== '') {
            $body .= wf_tag('br') . wf_Link($privatUrl, osbbc_t('pay_button'), false, 'ubButton', 'target="_blank" rel="noopener"') . wf_tag('br');
        }
        $body .= wf_tag('p') . osbbc_h(osbbc_t('pay_hint')) . ': ' . wf_tag('b') . osbbc_h($account) . wf_tag('b', true) . wf_tag('p', true);
        show_window(osbbc_t('pay'), $body);
        // реквизиты для перевода из любого банка
        if (!empty($agent) and trim((string) $agent['bankacc']) !== '') {
            $purpose = osbbc_t('purpose_text') . ', ' . osbbc_t('purpose_account') . ' ' . $account . ', ' . osbbc_address($login);
            $rows = $info(osbbc_t('req_receiver'), osbbc_h($agent['contrname']));
            $rows .= $info(osbbc_t('req_edrpou'), osbbc_h($agent['edrpo']));
            $rows .= $info('IBAN', wf_tag('b') . osbbc_h($agent['bankacc']) . wf_tag('b', true));
            if (trim((string) $agent['bankname']) !== '') {
                $rows .= $info(osbbc_t('req_bank'), osbbc_h($agent['bankname']));
            }
            $rows .= $info(osbbc_t('req_purpose'), osbbc_h($purpose));
            $body = wf_TableBody($rows, '100%', 0, 'mobile-table') . wf_tag('p') . osbbc_t('req_hint') . wf_tag('p', true);
            show_window(osbbc_t('requisites'), $body);
        }
        return;
    }

    if ($page == 'payments') {
        $payments = simple_queryall("SELECT `date`,`summ`,`note` FROM `payments` WHERE `login`=" . osbbc_q($login)
                . " AND `note` NOT LIKE 'BALANCESET:%' AND `note` NOT LIKE 'MOCK:%' ORDER BY `date` DESC, `id` DESC LIMIT 120");
        if (empty($payments)) {
            show_window(osbbc_t('payments'), osbbc_t('no_payments'));
        } else {
            $cells = wf_TableCell(osbbc_t('date')) . wf_TableCell(osbbc_t('amount')) . wf_TableCell(osbbc_t('pay_source'));
            $rows = wf_TableRow($cells, 'row1');
            foreach ($payments as $each) {
                $rows .= wf_TableRow(wf_TableCell(osbbc_h(date('d.m.Y', strtotime($each['date'])))) . wf_TableCell(osbbc_money(osbbc_cents($each['summ'])))
                        . wf_TableCell(osbbc_h(osbbc_paymentSource($each['note']))), 'row3');
            }
            show_window(osbbc_t('payments'), wf_TableBody($rows, '100%', 0, 'mobile-table'));
        }
        return;
    }

    if ($page == 'ledger') {
        // движение по месяцам: долг на начало, начислено, оплачено, долг на конец
        $charged = array();
        $opening = array();
        $chargesRaw = simple_queryall("SELECT `period`,`type`,SUM(`amount`) AS `total` FROM `osbb_charges` WHERE `login`=" . osbbc_q($login)
                . " AND `cancelled`=0 GROUP BY `period`, `type`='opening'");
        if (!empty($chargesRaw)) {
            foreach ($chargesRaw as $each) {
                if ($each['type'] == 'opening') {
                    $opening[$each['period']] = (isset($opening[$each['period']]) ? $opening[$each['period']] : 0) + osbbc_cents($each['total']);
                } else {
                    $charged[$each['period']] = (isset($charged[$each['period']]) ? $charged[$each['period']] : 0) + osbbc_cents($each['total']);
                }
            }
        }
        $paid = array();
        $paidRaw = simple_queryall("SELECT DATE_FORMAT(`date`,'%Y-%m') AS `period`, SUM(CAST(`summ` AS DECIMAL(12,2))) AS `total` FROM `payments` WHERE `login`=" . osbbc_q($login)
                . " AND `note` NOT LIKE 'BALANCESET:%' AND `note` NOT LIKE 'MOCK:%' GROUP BY `period`");
        if (!empty($paidRaw)) {
            foreach ($paidRaw as $each) {
                $paid[$each['period']] = osbbc_cents($each['total']);
            }
        }
        $periods = array_unique(array_merge(array_keys($charged), array_keys($opening), array_keys($paid)));
        if (empty($periods)) {
            show_window(osbbc_t('ledger'), osbbc_t('no_charges'));
            return;
        }
        sort($periods);
        $months = array();
        $balance = 0;
        $period = $periods[0];
        $guard = 0;
        while ($period <= date('Y-m') and $guard < 600) {
            $open = $balance + (isset($opening[$period]) ? $opening[$period] : 0);
            $in = isset($charged[$period]) ? $charged[$period] : 0;
            $out = isset($paid[$period]) ? $paid[$period] : 0;
            $balance = $open + $in - $out;
            $months[$period] = array($open, $in, $out, $balance, isset($charged[$period]));
            $period = date('Y-m', strtotime($period . '-01 +1 month'));
            $guard++;
        }
        $cells = wf_TableCell(osbbc_t('month')) . wf_TableCell(osbbc_t('debt_start')) . wf_TableCell(osbbc_t('charged'))
                . wf_TableCell(osbbc_t('paid')) . wf_TableCell(osbbc_t('debt_end')) . wf_TableCell(osbbc_t('receipt'));
        $rows = wf_TableRow($cells, 'row1');
        foreach (array_slice(array_reverse($months, true), 0, 36, true) as $month => $each) {
            $receiptLink = $each[4] ? wf_Link(osbbc_url('ledger') . '&receipt=' . $month, osbbc_t('download'), false, '', 'target="_blank"') : '';
            $rows .= wf_TableRow(wf_TableCell($month) . wf_TableCell(osbbc_money($each[0])) . wf_TableCell(osbbc_money($each[1]))
                    . wf_TableCell(osbbc_money($each[2])) . wf_TableCell(wf_tag('b') . osbbc_money($each[3]) . wf_tag('b', true)) . wf_TableCell($receiptLink), 'row3');
        }
        $body = wf_TableBody($rows, '100%', 0, 'mobile-table') . wf_tag('p') . osbbc_t('ledger_note') . wf_tag('p', true);
        show_window(osbbc_t('ledger'), $body);

        // начисления подробно
        $charges = simple_queryall("SELECT * FROM `osbb_charges` WHERE `login`=" . osbbc_q($login) . " AND `type`<>'opening' AND `cancelled`=0 "
                . "ORDER BY `period` DESC, `id` LIMIT 120");
        if (!empty($charges)) {
            $serviceName = empty($category) ? '' : $category['service_name'];
            $cells = wf_TableCell(osbbc_t('month')) . wf_TableCell(osbbc_t('description')) . wf_TableCell(osbbc_t('amount'));
            $rows = wf_TableRow($cells, 'row1');
            foreach ($charges as $each) {
                if ($each['type'] == 'regular') {
                    $description = ((float) $each['base'] > 0)
                            ? $serviceName . ': ' . $each['base'] . ' ' . osbbc_t('sqm') . ' × ' . number_format((float) $each['rate'], 2, '.', '')
                            : $serviceName;
                } else {
                    $description = osbbc_t($each['type']) . (($each['note'] !== '') ? ': ' . $each['note'] : '');
                }
                $rows .= wf_TableRow(wf_TableCell($each['period']) . wf_TableCell(osbbc_h($description)) . wf_TableCell(osbbc_h($each['amount'])), 'row3');
            }
            show_window(osbbc_t('charges'), wf_TableBody($rows, '100%', 0, 'mobile-table'));
        }
        return;
    }

    if ($page == 'contacts') {
        $contacts = osbbc_getContacts($login);
        $inputs = wf_HiddenInput('osbbprefs', 'true');
        $inputs .= wf_TextInput('mobile', osbbc_t('contacts_mobile') . ' (' . osbbc_t('contacts_mobile_hint') . ')', $contacts['mobile'], true, 18);
        $inputs .= osbbc_t('contacts_messengers') . wf_tag('br');
        $inputs .= wf_CheckInput('msg_viber', 'Viber', false, !empty($premise['msg_viber'])) . ' ';
        $inputs .= wf_CheckInput('msg_telegram', 'Telegram', false, !empty($premise['msg_telegram'])) . ' ';
        $inputs .= wf_CheckInput('msg_whatsapp', 'WhatsApp', true, !empty($premise['msg_whatsapp']));
        $inputs .= wf_tag('br') . wf_TextInput('email', osbbc_t('contacts_email'), $contacts['email'], true, 30);
        $inputs .= wf_tag('br') . wf_tag('b') . osbbc_t('receipts_delivery') . wf_tag('b', true) . wf_tag('br');
        $inputs .= wf_CheckInput('notify_email', osbbc_t('by_email'), true, !empty($premise['notify_email']));
        $inputs .= wf_CheckInput('notify_telegram', osbbc_t('by_telegram'), true, !empty($premise['notify_telegram']));
        $inputs .= wf_Submit(osbbc_t('save'));
        $body = wf_Form(osbbc_url('contacts'), 'POST', $inputs, '') . wf_tag('p') . osbbc_t('contacts_note') . wf_tag('p', true);
        show_window(osbbc_t('my_contacts'), $body);
        return;
    }

    // объявления, опросы, обращения, автомобили
    if (function_exists('osbbcm_render')) {
        osbbcm_render($login, $premise, $page);
    }
}

/**
 * Мобильный телефон и электронная почта жильца
 */
function osbbc_getContacts($login) {
    $phone = simple_query("SELECT `mobile` FROM `phones` WHERE `login`=" . osbbc_q($login) . " LIMIT 1");
    $email = simple_query("SELECT `email` FROM `emails` WHERE `login`=" . osbbc_q($login) . " LIMIT 1");
    return (array('mobile' => empty($phone) ? '' : (string) $phone['mobile'], 'email' => empty($email) ? '' : (string) $email['email']));
}

/**
 * Приводит мобильный номер к виду +380XXXXXXXXX (иностранный — к +цифрам).
 * Пустая строка — номер не указан; false — номер не распознан.
 */
function osbbc_normalizeMobile($raw) {
    $raw = trim((string) $raw);
    if ($raw === '') {
        return ('');
    }
    if (!preg_match('/^\+?[0-9 ()\-]{9,22}$/', $raw)) {
        return (false);
    }
    $digits = preg_replace('/\D/', '', $raw);
    if (strlen($digits) == 10 and $digits[0] == '0') {
        return ('+38' . $digits);
    }
    if (strlen($digits) == 12 and substr($digits, 0, 3) == '380') {
        return ('+' . $digits);
    }
    if (strlen($digits) >= 10 and strlen($digits) <= 15 and $raw[0] == '+' and substr($digits, 0, 3) != '380') {
        return ('+' . $digits);
    }
    return (false);
}

/**
 * Запись в журнал Ubilling от имени жильца
 */
function osbbc_log($login, $event) {
    $ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
    nr_query("INSERT INTO `weblogs` (`date`,`admin`,`ip`,`event`) VALUES (" . osbbc_q(date('Y-m-d H:i:s')) . ",'guest'," . osbbc_q($ip) . ","
            . osbbc_q(mb_substr($event, 0, 255, 'UTF-8')) . ")");
}

/**
 * Сохраняет контакты жильца и способы получения квитанций. Возвращает сообщение для показа.
 */
function osbbc_saveContacts($login, $post) {
    $mobile = osbbc_normalizeMobile(isset($post['mobile']) ? $post['mobile'] : '');
    if ($mobile === false) {
        return (osbbc_t('contacts_bad_mobile'));
    }
    $email = trim(isset($post['email']) && is_string($post['email']) ? $post['email'] : '');
    if ($email !== '' and ( strlen($email) > 100 or ! filter_var($email, FILTER_VALIDATE_EMAIL))) {
        return (osbbc_t('contacts_bad_email'));
    }
    $old = osbbc_getContacts($login);
    if ($mobile !== $old['mobile']) {
        $exists = simple_query("SELECT `id` FROM `phones` WHERE `login`=" . osbbc_q($login) . " LIMIT 1");
        if (empty($exists)) {
            nr_query("INSERT INTO `phones` (`login`,`phone`,`mobile`) VALUES (" . osbbc_q($login) . ",''," . osbbc_q($mobile) . ")");
        } else {
            nr_query("UPDATE `phones` SET `mobile`=" . osbbc_q($mobile) . " WHERE `login`=" . osbbc_q($login));
        }
        osbbc_log($login, 'OSBB CABINET (' . $login . ') MOBILE `' . $old['mobile'] . '` TO `' . $mobile . '`');
    }
    if ($email !== $old['email']) {
        $exists = simple_query("SELECT `id` FROM `emails` WHERE `login`=" . osbbc_q($login) . " LIMIT 1");
        if (empty($exists)) {
            nr_query("INSERT INTO `emails` (`login`,`email`) VALUES (" . osbbc_q($login) . "," . osbbc_q($email) . ")");
        } else {
            nr_query("UPDATE `emails` SET `email`=" . osbbc_q($email) . " WHERE `login`=" . osbbc_q($login));
        }
        osbbc_log($login, 'OSBB CABINET (' . $login . ') EMAIL `' . $old['email'] . '` TO `' . $email . '`');
    }
    $flags = array();
    foreach (array('notify_email', 'notify_telegram', 'msg_viber', 'msg_telegram', 'msg_whatsapp') as $field) {
        $flags[] = '`' . $field . '`=' . osbbc_q(empty($post[$field]) ? 0 : 1);
    }
    nr_query("UPDATE `osbb_premises` SET " . implode(', ', $flags) . " WHERE `login`=" . osbbc_q($login));
    if (!empty($post['notify_email']) and $email === '') {
        return (osbbc_t('contacts_email_needed'));
    }
    return (osbbc_t('saved'));
}

/*
 * Вход по номеру лицевого счёта и раздел «ОСББ» как главная страница.
 * Выполняется при подключении файла, до определения пользователя ядром кабинета.
 */
if (osbbc_enabled() and isset($_POST['ulogin']) and isset($_POST['upassword'])
        and is_string($_POST['ulogin']) and is_string($_POST['upassword'])) {
    // Номер лицевого счёта с буквами (например, 34Г001) штатная форма входа не принимает:
    // такой вход обрабатывается здесь. Номер из одних цифр штатная форма уже приняла.
    $osbbcAccount = trim($_POST['ulogin']);
    if (preg_match('/[^a-zA-Z0-9_.]/', $osbbcAccount)) {
        $osbbcHash = md5($_POST['upassword']);
        $osbbcReal = osbbc_findLoginByAccount($osbbcAccount, $osbbcHash);
        if ($osbbcReal !== '') {
            setcookie('ulogin', $osbbcReal, time() + 2592000);
            setcookie('upassword', $osbbcHash, time() + 2592000);
            header('Location: index.php');
            die();
        }
    }
}

if (osbbc_enabled() and isset($_COOKIE['ulogin']) and isset($_COOKIE['upassword'])
        and is_string($_COOKIE['ulogin']) and is_string($_COOKIE['upassword'])) {
    $osbbcLogin = $_COOKIE['ulogin'];
    $osbbcHash = $_COOKIE['upassword'];

    // в форму входа ввели номер лицевого счёта: подставляем настоящий логин
    if (preg_match('/^[\p{L}\p{N}]{1,20}$/u', $osbbcLogin) and ! osbbc_checkAuth($osbbcLogin, $osbbcHash)) {
        $osbbcReal = osbbc_findLoginByAccount($osbbcLogin, $osbbcHash);
        if ($osbbcReal !== '') {
            setcookie('ulogin', $osbbcReal, time() + 2592000);
            $_COOKIE['ulogin'] = $osbbcReal;
            $osbbcLogin = $osbbcReal;
        }
    }

    // жильцу ОСББ вместо провайдерского профиля открывается раздел «ОСББ»
    $osbbcIsHome = (empty($_GET['module']) and empty($_POST) and ! isset($_GET['xmlagent']) and ! isset($_GET['ubagent'])
            and ! isset($_GET['changelang']) and ! isset($_GET['manifest']));
    if ($osbbcIsHome and osbbc_checkAuth($osbbcLogin, $osbbcHash)) {
        $osbbcPremise = osbbc_getPremise($osbbcLogin);
        if (!empty($osbbcPremise)) {
            // главная страница кабинета показывает раздел ОСББ; модуль osbb возвращает пустой module,
            // чтобы в меню был выделен пункт «Головна»
            $_GET['module'] = 'osbb';
        }
    }
}
