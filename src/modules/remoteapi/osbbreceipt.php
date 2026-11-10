<?php

/*
 * Модуль «ОСББ»: квитанция в PDF для кабинета жильца.
 * /?module=remoteapi&key=[ubserial]&action=osbbreceipt&login=[login]&period=[YYYY-MM]
 * Кабинет сам проверяет, что жилец запрашивает квитанцию своего счёта.
 */
if (ubRouting::get('action') == 'osbbreceipt') {
    if ($ubillingConfig->getAlterParam('OSBB_ENABLED')) {
        $osbbReceiptLogin = ubRouting::get('login', 'login');
        $osbbReceiptPeriod = ubRouting::get('period');
        if (!empty($osbbReceiptLogin) and OsbbCharge::isPeriod($osbbReceiptPeriod)) {
            $osbbReceipt = new OsbbNotify();
            $osbbReceiptPdf = $osbbReceipt->buildReceiptPdf($osbbReceiptLogin, $osbbReceiptPeriod);
            if ($osbbReceiptPdf !== '') {
                header('Content-Type: application/pdf');
                die($osbbReceiptPdf);
            }
        }
        die('ERROR:OSBB_RECEIPT_NOT_AVAILABLE');
    } else {
        die('ERROR:OSBB_DISABLED');
    }
}
