<?php

$this->registerModule($module, 'main', __('OSBB'), 'osbb_billing', array(
    'OSBB' => __('right to view OSBB premises and reports'),
    'OSBBEDIT' => __('right to edit OSBB premises and owners'),
    'OSBBRATES' => __('right to change OSBB rates'),
    'OSBBCHARGE' => __('right to run OSBB charges and close periods'),
    'OSBBIMPORT' => __('right to import OSBB premises'),
    'OSBBCOMM' => __('right to manage OSBB announcements, requests, polls and documents'),
    'OSBBBANK' => __('right to load OSBB bank statements and post payments'),
));
