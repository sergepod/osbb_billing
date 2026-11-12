<?php

/*
 * Модуль «ОСББ»: ежедневные оповещения.
 * Рассылает квитанции за последний начисленный месяц и, в заданные дни, SMS должникам.
 * Вызывается по расписанию раз в день в рабочее время:
 * /?module=remoteapi&key=[ubserial]&action=osbbnotify
 * Повторный вызов в тот же день не отправляет сообщения второй раз.
 */
if (ubRouting::get('action') == 'osbbnotify') {
    if ($ubillingConfig->getAlterParam('OSBB_ENABLED')) {
        $osbbNotifyProcess = new StarDust('OSBBNOTIFY');
        if ($osbbNotifyProcess->notRunning()) {
            $osbbNotifyProcess->start();
            $osbbNotify = new OsbbCommunity();
            $osbbNotifySummary = $osbbNotify->runScheduled();
            $osbbNotifyProcess->stop();
            die('OK: OSBB NOTIFY ' . $osbbNotifySummary);
        } else {
            die('WARNING:OSBB_NOTIFY_ALREADY_RUNNING');
        }
    } else {
        die('ERROR:OSBB_DISABLED');
    }
}
