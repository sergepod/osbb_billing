<?php

if (cfr('OSBB')) {
    if ($ubillingConfig->getAlterParam('OSBB_ENABLED')) {
        $osbb = new Osbb();
        $canEdit = cfr('OSBBEDIT');
        $action = ubRouting::get('action');
        $login = ubRouting::get('username', 'login');

        if (!empty($login)) {
            // карточка помещения
            $formValues = array();
            $errors = array();

            if ($canEdit and ubRouting::checkPost('osbbsave')) {
                $formValues = array(
                    'agentid' => ubRouting::post('agentid'),
                    'category_id' => ubRouting::post('category_id'),
                    'area' => ubRouting::post('area'),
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

            if ($canEdit and ubRouting::checkGet('deleteowner')) {
                $osbb->deleteOwner($login, ubRouting::get('deleteowner', 'int'));
                ubRouting::nav($osbb::URL_ME . '&username=' . $login);
            }

            show_window('', $osbb->renderControls());
            if (!empty($errors)) {
                show_window(__('Error'), $osbb->renderErrors($errors));
            }
            show_window(__('OSBB premise') . ': ' . htmlspecialchars($login, ENT_QUOTES, 'UTF-8'), $osbb->renderPremiseCard($login, $formValues));
        } elseif ($action == 'register') {
            // регистрация нового помещения
            if ($canEdit) {
                $formValues = array();
                $errors = array();
                if (ubRouting::checkPost('osbbregister')) {
                    $fields = array('agentid', 'buildid', 'entrance', 'floor', 'apt', 'category_id', 'area', 'realname',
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
