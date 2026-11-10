<?php

/*
 * Модуль «ОСББ»: начисление за прошедший месяц всем ОСББ.
 * Вызывается по расписанию 1-го числа:
 * /?module=remoteapi&key=[ubserial]&action=osbbcharge
 * Повторный вызов в том же месяце ничего не начисляет.
 */
if (ubRouting::get('action') == 'osbbcharge') {
    if ($ubillingConfig->getAlterParam('OSBB_ENABLED')) {
        $osbbChargeProcess = new StarDust('OSBBCHARGE');
        if ($osbbChargeProcess->notRunning()) {
            $osbbChargeProcess->start();
            $osbbCharge = new OsbbCharge();
            $osbbChargeSummary = $osbbCharge->chargeAllAgents();
            $osbbChargeProcess->stop();
            die('OK: OSBB CHARGE ' . $osbbChargeSummary);
        } else {
            die('WARNING:OSBB_CHARGE_ALREADY_RUNNING');
        }
    } else {
        die('ERROR:OSBB_DISABLED');
    }
}
