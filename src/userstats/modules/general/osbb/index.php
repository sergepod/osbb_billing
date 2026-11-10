<?php

/*
 * Модуль «ОСББ»: раздел кабинета жильца.
 * Функции раздела находятся в modules/engine/api.osbbcabinet.php.
 */
$user_ip = zbs_UserDetectIp('debug');
$user_login = zbs_UserGetLoginByIp($user_ip);
$us_config = zbs_LoadConfig();

if (!empty($us_config['OSBB_CABINET'])) {
    if (!empty($user_login)) {
        osbbc_render($user_login);
    }
} else {
    show_window(__('Sorry'), __('This module is disabled'));
}
