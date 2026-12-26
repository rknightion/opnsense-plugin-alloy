<?php

// SPDX-License-Identifier: BSD-2-Clause

namespace OPNsense\Alloy;

class StatusController extends \OPNsense\Base\IndexController
{
    public function indexAction()
    {
        $this->view->pick('OPNsense/Alloy/status');
    }
}
