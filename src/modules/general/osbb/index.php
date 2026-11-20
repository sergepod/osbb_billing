<?php

if (cfr('OSBB')) {
    if ($ubillingConfig->getAlterParam('OSBB_ENABLED')) {
        $osbb = new OsbbBas();
        $canEdit = cfr('OSBBEDIT');
        $action = ubRouting::get('action');
        $login = ubRouting::get('username', 'login');

        if (!empty($login)) {
            // карточка помещения
            $formValues = array();
            $errors = array();

            if ($canEdit and ubRouting::checkPost('osbbsave')) {
                $formValues = array(
                    'account' => ubRouting::post('account'),
                    'agentid' => ubRouting::post('agentid'),
                    'category_id' => ubRouting::post('category_id'),
                    'area' => ubRouting::post('area'),
                    'fixed_fee' => ubRouting::post('fixed_fee'),
                    'floor' => ubRouting::post('floor'),
                    'date_from' => ubRouting::post('date_from'),
                    'date_to' => ubRouting::post('date_to'),
                    'parent_login' => ubRouting::post('parent_login'),
                    'sms_off' => ubRouting::post('sms_off'),
                    'note' => ubRouting::post('note'),
                );
                $errors = $osbb->savePremise($login, $formValues);
                if (empty($errors)) {
                    ubRouting::nav($osbb::URL_ME . '&username=' . $login);
                }
            }

            if ($canEdit and ubRouting::checkPost('osbbaddowner')) {
                $ownerError = $osbb->addOwner($login, ubRouting::post('ownername'), ubRouting::post('ownershare'), ubRouting::post('ownerphone'));
                if (empty($ownerError)) {
                    ubRouting::nav($osbb::URL_ME . '&username=' . $login);
                } else {
                    $errors[] = $ownerError;
                }
            }

            if ((cfr('OSBBBANK') or cfr('OSBBEDIT')) and ubRouting::checkPost('osbbpaymentnote')) {
                $noteError = $osbb->updatePaymentNote(ubRouting::post('osbbpaymentnote', 'int'), ubRouting::post('comment'), $login);
                if (empty($noteError) and ubRouting::checkPost('summ')) {
                    $noteError = $osbb->updatePaymentSum(ubRouting::post('osbbpaymentnote', 'int'), ubRouting::post('summ'), $login);
                }
                if (empty($noteError)) {
                    ubRouting::nav($osbb::URL_ME . '&username=' . $login);
                } else {
                    $errors[] = $noteError;
                }
            }

            if (cfr('OSBBCHARGE') and ubRouting::checkPost('osbbmanual')) {
                $manualError = $osbb->addManualCharge($login, ubRouting::post('type'), ubRouting::post('period'), ubRouting::post('amount'), ubRouting::post('note'));
                if (empty($manualError)) {
                    ubRouting::nav($osbb::URL_ME . '&username=' . $login);
                } else {
                    $errors[] = $manualError;
                }
            }

            if (ubRouting::checkGet('receipt')) {
                // квитанция в PDF: при успехе работа завершается внутри метода
                $errors[] = $osbb->sendReceiptPdf($login, ubRouting::get('receipt'));
            }

            if ($canEdit and ubRouting::checkGet('deleteowner')) {
                $osbb->deleteOwner($login, ubRouting::get('deleteowner', 'int'));
                ubRouting::nav($osbb::URL_ME . '&username=' . $login);
            }

            show_window('', $osbb->renderControls());
            if (!empty($errors)) {
                show_window(__('Error'), $osbb->renderErrors($errors));
            }
            show_window(__('OSBB premise') . ': ' . htmlspecialchars($login, ENT_QUOTES, 'UTF-8'), $osbb->renderPremiseCard($login, $formValues));
            $ledger = $osbb->renderLedger($login);
            if (!empty($ledger)) {
                show_window(__('Charges and payments'), $osbb->renderReceiptLinks($login) . $ledger);
            }
        } elseif ($action == 'register') {
            // регистрация нового помещения
            if ($canEdit) {
                $formValues = array();
                $errors = array();
                if (ubRouting::checkPost('osbbregister')) {
                    $fields = array('account', 'agentid', 'buildid', 'entrance', 'floor', 'apt', 'category_id', 'area', 'fixed_fee', 'realname',
                        'mobile', 'email', 'date_from', 'date_to', 'parent_login', 'sms_off', 'note');
                    foreach ($fields as $eachField) {
                        $formValues[$eachField] = ubRouting::post($eachField);
                    }
                    $registration = $osbb->registerPremise($formValues);
                    if (empty($registration['errors'])) {
                        ubRouting::nav($osbb::URL_ME . '&username=' . $registration['login']);
                    } else {
                        $errors = $registration['errors'];
                    }
                }
                show_window('', $osbb->renderControls());
                if (!empty($errors)) {
                    show_window(__('Error'), $osbb->renderErrors($errors));
                }
                show_window(__('Register premise'), $osbb->renderRegisterForm($formValues));
            } else {
                show_error(__('Access denied'));
            }
        } elseif ($action == 'categories') {
            // категории помещений
            if ($canEdit) {
                $errors = array();
                if (ubRouting::checkPost('osbbnewcategory')) {
                    $categoryError = $osbb->createCategory(ubRouting::post('code'), ubRouting::post('name'), ubRouting::post('service_name'));
                    if (empty($categoryError)) {
                        ubRouting::nav($osbb::URL_ME . '&action=categories');
                    } else {
                        $errors[] = $categoryError;
                    }
                }
                if (ubRouting::checkPost('osbbeditcategory')) {
                    $categoryError = $osbb->updateCategory(ubRouting::post('osbbeditcategory', 'int'), ubRouting::post('name'), ubRouting::post('service_name'), ubRouting::post('active'));
                    if (empty($categoryError)) {
                        ubRouting::nav($osbb::URL_ME . '&action=categories');
                    } else {
                        $errors[] = $categoryError;
                    }
                }
                show_window('', $osbb->renderControls());
                if (!empty($errors)) {
                    show_window(__('Error'), $osbb->renderErrors($errors));
                }
                show_window(__('Premise categories'), $osbb->renderCategories());
            } else {
                show_error(__('Access denied'));
            }
        } elseif ($action == 'dashboard') {
            // сводка для правления
            show_window('', $osbb->renderControls());
            show_window(__('OSBB dashboard'), $osbb->renderDashboard(ubRouting::get('agentid', 'int')));
        } elseif ($action == 'community') {
            // объявления, заявки, опросы, документы, настройки общения с жильцами
            $agentId = ubRouting::get('agentid', 'int');
            $tab = ubRouting::get('tab');
            $tab = (is_string($tab) and preg_match('/^[a-z]{1,20}$/', $tab)) ? $tab : 'announcements';
            $canManage = cfr($osbb::RIGHT_COMM);
            $errors = array();
            $notices = array();
            $communityUrl = $osbb::URL_ME . '&action=community&agentid=' . $agentId . '&tab=' . $tab;
            if (ubRouting::checkGet('getdocument')) {
                // при успехе работа завершается внутри метода
                $errors[] = $osbb->sendDocument(ubRouting::get('getdocument', 'int'));
            }
            if ($canManage) {
                $done = false;
                $actionError = '';
                if (ubRouting::checkPost('osbbaddannouncement')) {
                    $announceResult = $osbb->addAnnouncement($agentId, ubRouting::post('title'), ubRouting::post('body'), ubRouting::checkPost('send'));
                    $actionError = $announceResult['error'];
                    if (empty($actionError) and is_array($announceResult['sent'])) {
                        $notices[] = __('Announcement sent') . ': email ' . $announceResult['sent']['email'] . ', Telegram ' . $announceResult['sent']['telegram']
                                . ', ' . __('premises without email and Telegram') . ': ' . $announceResult['sent']['nochannel'];
                    } else {
                        $done = empty($actionError);
                    }
                } elseif (ubRouting::checkGet('deleteannouncement')) {
                    $osbb->deleteAnnouncement(ubRouting::get('deleteannouncement', 'int'));
                    $done = true;
                } elseif (ubRouting::checkPost('osbbupdaterequest')) {
                    $actionError = $osbb->updateRequest(ubRouting::post('osbbupdaterequest', 'int'), ubRouting::post('status'), ubRouting::post('reply'));
                    $done = empty($actionError);
                } elseif (ubRouting::checkPost('osbbaddpoll')) {
                    $actionError = $osbb->addPoll($agentId, ubRouting::post('title'), ubRouting::post('body'), ubRouting::post('options'));
                    $done = empty($actionError);
                } elseif (ubRouting::checkGet('closepoll')) {
                    $osbb->closePoll(ubRouting::get('closepoll', 'int'));
                    $done = true;
                } elseif (ubRouting::checkGet('deletepoll')) {
                    $osbb->deletePoll(ubRouting::get('deletepoll', 'int'));
                    $done = true;
                } elseif (ubRouting::checkPost('osbbadddocument')) {
                    $actionError = $osbb->addDocument($agentId, ubRouting::post('title'), isset($_FILES['osbbdocfile']) ? $_FILES['osbbdocfile'] : array());
                    $done = empty($actionError);
                } elseif (ubRouting::checkGet('deletedocument')) {
                    $osbb->deleteDocument(ubRouting::get('deletedocument', 'int'));
                    $done = true;
                } elseif (ubRouting::checkPost('osbbaddvehicle')) {
                    $vehicleLogin = '';
                    $vehicleAccount = mb_strtoupper(trim((string) ubRouting::post('account')), 'UTF-8');
                    foreach ($osbb->getPremises($agentId) as $eachLogin => $eachPremise) {
                        if ($vehicleAccount !== '' and mb_strtoupper((string) $eachPremise['account'], 'UTF-8') === $vehicleAccount) {
                            $vehicleLogin = $eachLogin;
                        }
                    }
                    $actionError = empty($vehicleLogin) ? __('Premise not found') : $osbb->addVehicle($vehicleLogin, ubRouting::post('make'), ubRouting::post('plate'), ubRouting::post('phone'));
                    $done = empty($actionError);
                } elseif (ubRouting::checkGet('deletevehicle')) {
                    $osbb->deleteVehicle(ubRouting::get('deletevehicle', 'int'));
                    $done = true;
                } elseif (ubRouting::checkPost('osbbsavecontact', false)) {
                    $actionError = $osbb->saveContact($agentId, ubRouting::post('osbbsavecontact', 'int'), array(
                        'category' => ubRouting::post('category'),
                        'name' => ubRouting::post('name'),
                        'phone' => ubRouting::post('phone'),
                        'note' => ubRouting::post('note'),
                        'sort' => ubRouting::post('sort'),
                    ));
                    $done = empty($actionError);
                } elseif (ubRouting::checkGet('deletecontact')) {
                    $osbb->deleteContact(ubRouting::get('deletecontact', 'int'));
                    $done = true;
                } elseif (ubRouting::checkPost('osbbsavecommunity')) {
                    $actionError = $osbb->saveCommunitySettings($agentId, array(
                        'debtors_public' => ubRouting::post('debtors_public'),
                        'remind_enabled' => ubRouting::post('remind_enabled'),
                        'remind_day' => ubRouting::post('remind_day'),
                        'contacts' => ubRouting::post('contacts'),
                    ));
                    $done = empty($actionError);
                } elseif (ubRouting::checkGet('sendreminders')) {
                    $remindResult = $osbb->sendPayReminders($agentId);
                    $notices[] = __('Payment reminders queued') . ': email ' . $remindResult['email'] . ', Telegram ' . $remindResult['telegram']
                            . ', ' . __('premises with debt') . ': ' . $remindResult['debtors'] . ', ' . __('already sent today') . ': ' . $remindResult['already']
                            . ', ' . __('premises without email and Telegram') . ': ' . $remindResult['nochannel'];
                }
                if ($done) {
                    ubRouting::nav($communityUrl);
                }
                if (!empty($actionError)) {
                    $errors[] = $actionError;
                }
            }
            show_window('', $osbb->renderControls());
            if (!empty($errors)) {
                show_window(__('Error'), $osbb->renderErrors($errors));
            }
            if (!empty($notices)) {
                $noticeHelper = new UbillingMessageHelper();
                $noticeBody = '';
                foreach ($notices as $eachNotice) {
                    $noticeBody .= $noticeHelper->getStyledMessage(htmlspecialchars($eachNotice, ENT_QUOTES, 'UTF-8'), 'success');
                }
                show_window('', $noticeBody);
            }
            show_window(__('Residents'), $osbb->renderCommunity($agentId, $tab, $canManage));
        } elseif ($action == 'bas') {
            // выгрузка для бухгалтерии в BAS Бухгалтерія
            $agentId = ubRouting::get('agentid', 'int');
            $period = (string) ubRouting::get('period');
            $errors = array();
            $download = (string) ubRouting::get('download');
            if ($download !== '') {
                // при успехе работа завершается внутри метода
                $errors[] = $osbb->sendBas($download, $agentId, $period);
            }
            show_window('', $osbb->renderControls());
            if (!empty($errors)) {
                show_window(__('Error'), $osbb->renderErrors($errors));
            }
            show_window(__('Export to BAS'), $osbb->renderBasScreen($agentId, $period));
        } elseif ($action == 'dah') {
            // обмен реестром помещений с сервисом «Дах»
            $agentId = ubRouting::get('agentid', 'int');
            $canImport = cfr('OSBBIMPORT');
            $errors = array();
            $dahBody = '';
            if (ubRouting::get('download') == 'xlsx') {
                // при успехе работа завершается внутри метода
                $errors[] = $osbb->sendDahFile($agentId);
            }
            if ($canImport and ubRouting::checkPost('osbbdahupload')) {
                if (isset($_FILES['osbbdahfile']) and is_uploaded_file($_FILES['osbbdahfile']['tmp_name'])) {
                    $dahFile = $osbb->readFile($_FILES['osbbdahfile']['tmp_name'], $_FILES['osbbdahfile']['name']);
                    if (!empty($dahFile['error'])) {
                        $errors[] = $dahFile['error'];
                    } else {
                        $dahRows = $osbb->convertDahRows($dahFile['rows'], ubRouting::post('street'), ubRouting::post('build'));
                        if (!empty($dahRows['error'])) {
                            $errors[] = $dahRows['error'];
                        } else {
                            $dahPlan = $osbb->analyze(ubRouting::post('agentid', 'int'), ubRouting::post('cityid', 'int'), ubRouting::post('date_from'), true, $dahRows['rows']);
                            if (!empty($dahPlan['error'])) {
                                $errors[] = $dahPlan['error'];
                            } else {
                                $dahToken = ($dahPlan['countNew'] > 0) ? $osbb->savePlan($dahPlan) : '';
                                $dahBody = $osbb->renderPlan($dahPlan, $dahToken);
                            }
                        }
                    }
                } else {
                    $errors[] = __('File is empty or was not uploaded');
                }
            }
            show_window('', $osbb->renderControls());
            if (!empty($errors)) {
                show_window(__('Error'), $osbb->renderErrors($errors));
            }
            if ($dahBody !== '') {
                show_window(__('Import from Dah'), $dahBody);
            } else {
                show_window(__('Dah exchange'), $osbb->renderDahScreen($agentId, $canImport));
            }
        } elseif ($action == 'bank') {
            // банковские выписки и разнесение платежей
            $canPost = cfr($osbb::RIGHT_BANK);
            $statementId = ubRouting::get('statement', 'int');
            $errors = array();
            $notices = array();
            if ($canPost) {
                if (ubRouting::checkPost('osbbbankupload')) {
                    $uploadResult = $osbb->uploadBankStatement(ubRouting::post('agentid', 'int'), isset($_FILES['osbbbankfile']) ? $_FILES['osbbbankfile'] : array());
                    if (!empty($uploadResult['error'])) {
                        $errors[] = $uploadResult['error'];
                    } elseif (!empty($uploadResult['statement'])) {
                        ubRouting::nav($osbb::URL_ME . '&action=bank&statement=' . $uploadResult['statement']);
                    } else {
                        $notices[] = __('All operations of this statement were loaded earlier') . ': ' . $uploadResult['known'];
                    }
                } elseif (ubRouting::checkPost('osbbbankprocess')) {
                    $bankActions = (isset($_POST['action']) and is_array($_POST['action'])) ? $_POST['action'] : array();
                    $bankAccounts = (isset($_POST['account']) and is_array($_POST['account'])) ? $_POST['account'] : array();
                    $bankComments = (isset($_POST['comment']) and is_array($_POST['comment'])) ? $_POST['comment'] : array();
                    $processResult = $osbb->processBankRows(ubRouting::post('osbbbankprocess', 'int'), $bankActions, $bankAccounts, $bankComments);
                    $errors = array_merge($errors, $processResult['errors']);
                    $notices[] = __('Payments posted') . ': ' . $processResult['posted'] . ', ' . __('Sum') . ' ' . $osbb::centsToStr($processResult['sum'])
                            . '; ' . __('skipped') . ': ' . $processResult['skipped'];
                } elseif (ubRouting::checkGet('deletestatement')) {
                    $deleteError = $osbb->deleteBankStatement(ubRouting::get('deletestatement', 'int'));
                    if (empty($deleteError)) {
                        ubRouting::nav($osbb::URL_ME . '&action=bank');
                    }
                    $errors[] = $deleteError;
                }
            }
            show_window('', $osbb->renderControls());
            if (!empty($errors)) {
                show_window(__('Error'), $osbb->renderErrors($errors));
            }
            if (!empty($notices)) {
                $noticeHelper = new UbillingMessageHelper();
                $noticeBody = '';
                foreach ($notices as $eachNotice) {
                    $noticeBody .= $noticeHelper->getStyledMessage(htmlspecialchars($eachNotice, ENT_QUOTES, 'UTF-8'), 'success');
                }
                show_window('', $noticeBody);
            }
            if (!empty($statementId)) {
                show_window(__('Bank statement'), $osbb->renderBankStatement($statementId, $canPost));
            } else {
                show_window(__('Bank statements'), $osbb->renderBankList($canPost));
            }
        } elseif ($action == 'privatfile') {
            // файл задолженности для ПриватБанка
            $agentId = ubRouting::get('agentid', 'int');
            $errors = array();
            if (ubRouting::get('download') == 'xls') {
                // при успехе работа завершается внутри метода
                $errors[] = $osbb->sendPrivatDebtFile($agentId);
            }
            show_window('', $osbb->renderControls());
            if (!empty($errors)) {
                show_window(__('Error'), $osbb->renderErrors($errors));
            }
            show_window(__('Debt file for PrivatBank'), $osbb->renderPrivatDebtScreen($agentId));
        } elseif ($action == 'import') {
            // импорт помещений и начальных остатков
            if (cfr('OSBBIMPORT')) {
                $errors = array();
                $importBody = '';
                if (ubRouting::get('template') == 'csv') {
                    $osbb->sendTemplate();
                }
                if (ubRouting::checkPost('osbbimportconfirm')) {
                    $importPlan = $osbb->takePlan(ubRouting::post('osbbimportconfirm'));
                    if (empty($importPlan)) {
                        $errors[] = __('Checked file not found or expired, upload the file again');
                    } else {
                        $importBody = $osbb->renderOutcome($osbb->execute($importPlan));
                    }
                } elseif (ubRouting::checkPost('osbbimportupload')) {
                    if (isset($_FILES['osbbimportfile']) and is_uploaded_file($_FILES['osbbimportfile']['tmp_name'])) {
                        $importFile = $osbb->readFile($_FILES['osbbimportfile']['tmp_name'], $_FILES['osbbimportfile']['name']);
                        if (!empty($importFile['error'])) {
                            $errors[] = $importFile['error'];
                        } else {
                            $importPlan = $osbb->analyze(ubRouting::post('agentid', 'int'), ubRouting::post('cityid', 'int'), ubRouting::post('date_from'),
                                    (bool) ubRouting::post('createaddress'), $importFile['rows']);
                            if (!empty($importPlan['error'])) {
                                $errors[] = $importPlan['error'];
                            } else {
                                $importToken = ($importPlan['countNew'] > 0) ? $osbb->savePlan($importPlan) : '';
                                $importBody = $osbb->renderPlan($importPlan, $importToken);
                            }
                        }
                    } else {
                        $errors[] = __('File is empty or was not uploaded');
                    }
                }
                show_window('', $osbb->renderControls());
                if (!empty($errors)) {
                    show_window(__('Error'), $osbb->renderErrors($errors));
                }
                if ($importBody !== '') {
                    show_window(__('Import result'), $importBody);
                }
                show_window(__('OSBB import'), $osbb->renderImportForm());
            } else {
                show_error(__('Access denied'));
            }
        } elseif ($action == 'notify') {
            // оповещения
            $agentId = ubRouting::get('agentid', 'int');
            $errors = array();
            $notices = array();
            $notifyUrl = $osbb::URL_ME . '&action=notify&agentid=' . $agentId;
            if ($canEdit and ubRouting::checkPost('osbbnotifysave')) {
                $settingsError = $osbb->saveAgentSettings($agentId, array(
                    'debt_months' => ubRouting::post('debt_months'),
                    'sms_enabled' => ubRouting::post('sms_enabled'),
                    'sms_days' => ubRouting::post('sms_days'),
                    'sms_template' => ubRouting::post('sms_template'),
                    'email_enabled' => ubRouting::post('email_enabled'),
                    'telegram_enabled' => ubRouting::post('telegram_enabled'),
                    'privat_token' => ubRouting::post('privat_token'),
                ));
                if (empty($settingsError)) {
                    ubRouting::nav($notifyUrl);
                } else {
                    $errors[] = $settingsError;
                }
            }
            if (cfr('OSBBCHARGE') and ubRouting::checkGet('senddebtsms')) {
                $smsResult = $osbb->sendDebtSms($agentId, true);
                $notices[] = __('Debt SMS queued') . ': ' . $smsResult['sent'] . ', ' . __('debtors') . ': ' . $smsResult['debtors']
                        . ', ' . __('already sent today') . ': ' . $smsResult['already'] . ', ' . __('opted out') . ': ' . $smsResult['optout'];
                if (!empty($smsResult['nophone'])) {
                    $notices[] = __('Debtors without mobile number') . ': ' . implode(', ', $smsResult['nophone']);
                }
            }
            if (cfr('OSBBCHARGE') and ubRouting::checkGet('sendreceipts')) {
                $receiptsResult = $osbb->sendReceipts($agentId, ubRouting::get('sendreceipts'));
                if (!empty($receiptsResult['error'])) {
                    $errors[] = $receiptsResult['error'];
                } else {
                    $notices[] = __('Receipts queued') . ': email ' . $receiptsResult['email'] . ', Telegram ' . $receiptsResult['telegram'];
                }
            }
            show_window('', $osbb->renderControls());
            if (!empty($errors)) {
                show_window(__('Error'), $osbb->renderErrors($errors));
            }
            if (!empty($notices)) {
                $noticeHelper = new UbillingMessageHelper();
                $noticeBody = '';
                foreach ($notices as $eachNotice) {
                    $noticeBody .= $noticeHelper->getStyledMessage(htmlspecialchars($eachNotice, ENT_QUOTES, 'UTF-8'), 'success');
                }
                show_window('', $noticeBody);
            }
            show_window(__('OSBB notifications'), $osbb->renderNotify($agentId));
        } elseif ($action == 'reports') {
            // отчёты
            $reportBody = $osbb->renderReports(ubRouting::get('report'), ubRouting::get('agentid', 'int'), ubRouting::get('period'),
                    ubRouting::get('months'), ubRouting::get('minsum'), (ubRouting::get('export') == 'csv'));
            show_window('', $osbb->renderControls());
            show_window(__('OSBB reports'), $reportBody);
        } elseif ($action == 'paylog') {
            // журнал запросов банка
            show_window('', $osbb->renderControls());
            show_window(__('Bank requests log'), $osbb->renderPayLog());
        } elseif ($action == 'rates') {
            // тарифы
            $agentId = ubRouting::get('agentid', 'int');
            $errors = array();
            if (cfr('OSBBRATES')) {
                if (ubRouting::checkPost('osbbaddrate')) {
                    $rateError = $osbb->addRate($agentId, ubRouting::post('category_id', 'int'), ubRouting::post('scope'), ubRouting::post('rate'), ubRouting::post('month'));
                    if (empty($rateError)) {
                        ubRouting::nav($osbb::URL_ME . '&action=rates&agentid=' . $agentId);
                    } else {
                        $errors[] = $rateError;
                    }
                }
                if (ubRouting::checkGet('deleterate')) {
                    $rateError = $osbb->deleteRate(ubRouting::get('deleterate', 'int'));
                    if (empty($rateError)) {
                        ubRouting::nav($osbb::URL_ME . '&action=rates&agentid=' . $agentId);
                    } else {
                        $errors[] = $rateError;
                    }
                }
            }
            show_window('', $osbb->renderControls());
            if (!empty($errors)) {
                show_window(__('Error'), $osbb->renderErrors($errors));
            }
            show_window(__('OSBB rates'), $osbb->renderRates($agentId));
        } elseif ($action == 'charge') {
            // начисление и периоды
            $agentId = ubRouting::get('agentid', 'int');
            $period = ubRouting::get('period');
            $errors = array();
            $chargeUrl = $osbb::URL_ME . '&action=charge&agentid=' . $agentId . '&period=' . $period;
            if (cfr('OSBBCHARGE') and $osbb::isPeriod($period)) {
                if (ubRouting::checkPost('osbbcharge')) {
                    $chargeResult = $osbb->chargePeriod($agentId, $period);
                    if (empty($chargeResult['error'])) {
                        ubRouting::nav($chargeUrl);
                    } else {
                        $errors[] = $chargeResult['error'];
                    }
                }
                if (ubRouting::checkGet('cancelperiod')) {
                    $cancelError = $osbb->cancelPeriod($agentId, $period);
                    if (empty($cancelError)) {
                        ubRouting::nav($chargeUrl);
                    } else {
                        $errors[] = $cancelError;
                    }
                }
                if (ubRouting::checkGet('closeperiod')) {
                    $closeError = $osbb->closePeriod($agentId, $period);
                    if (empty($closeError)) {
                        ubRouting::nav($chargeUrl);
                    } else {
                        $errors[] = $closeError;
                    }
                }
            }
            show_window('', $osbb->renderControls());
            if (!empty($errors)) {
                show_window(__('Error'), $osbb->renderErrors($errors));
            }
            show_window(__('Monthly charge'), $osbb->renderChargeScreen($agentId, $period));
        } else {
            // список помещений
            show_window('', $osbb->renderControls());
            $setupProblems = $osbb->checkSetup();
            if (!empty($setupProblems)) {
                show_window(__('Module setup'), $osbb->renderErrors($setupProblems));
            }
            show_window(__('OSBB premises'), $osbb->renderPremisesList(ubRouting::get('agentid', 'int'), ubRouting::get('categoryid', 'int')));
        }
    } else {
        show_error(__('This module is disabled'));
    }
} else {
    show_error(__('Access denied'));
}
