<?php

// SPDX-License-Identifier: BSD-2-Clause

namespace OPNsense\Alloy;

use OPNsense\Core\ACL;

class IndexController extends \OPNsense\Base\IndexController
{
    public function indexAction()
    {
        $this->view->pick('OPNsense/Alloy/index');
        $acl = new ACL();
        $this->view->allowed = $acl->hasPrivilege($this->getUserName(), 'page-all')
            && !$acl->hasPrivilege($this->getUserName(), 'user-config-readonly');
        if (!$this->view->allowed) {
            $this->response->setStatusCode(403);
            return;
        }
        $this->view->generalForm = $this->getForm('general');
        $this->view->fleetForm = $this->getForm('fleet');
        $this->view->metricsForm = $this->getForm('metrics');
        $this->view->logsForm = $this->getForm('logs');
        $this->view->advancedForm = $this->getForm('advanced');
    }
}
