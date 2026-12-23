<?php

defined('_PS_VERSION_') or exit;

function upgrade_module_1_0_2($module)
{
    return $module->installHistory();
}
