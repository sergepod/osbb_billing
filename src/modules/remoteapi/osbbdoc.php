<?php

/*
 * Модуль «ОСББ»: документ ОСББ для кабинета жильца.
 * /?module=remoteapi&key=[ubserial]&action=osbbdoc&id=[ID документа]&login=[login]
 * Документ отдаётся, только если помещение с этим логином относится к ОСББ документа.
 */
if (ubRouting::get('action') == 'osbbdoc') {
    if ($ubillingConfig->getAlterParam('OSBB_ENABLED')) {
        $osbbDocLogin = ubRouting::get('login', 'login');
        $osbbDocId = ubRouting::get('id', 'int');
        if (!empty($osbbDocLogin) and ! empty($osbbDocId)) {
            $osbbDoc = new OsbbCommunity();
            $osbbDocPremise = $osbbDoc->getPremise($osbbDocLogin);
            $osbbDocFile = $osbbDoc->getDocumentFile($osbbDocId);
            if (!empty($osbbDocPremise) and ! empty($osbbDocFile) and $osbbDocFile['agentid'] == $osbbDocPremise['agentid']) {
                header('Content-Type: application/octet-stream');
                die($osbbDocFile['content']);
            }
        }
        die('ERROR:OSBB_DOCUMENT_NOT_AVAILABLE');
    } else {
        die('ERROR:OSBB_DISABLED');
    }
}
