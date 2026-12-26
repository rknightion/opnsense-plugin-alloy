<?php

// SPDX-License-Identifier: BSD-2-Clause

namespace OPNsense\Alloy\Api;

use DomainException;
use OPNsense\Alloy\Runtime;
use OPNsense\Base\ApiControllerBase;
use Throwable;

class ServiceController extends ApiControllerBase
{
    public function statusAction(): array
    {
        if (!$this->request->isGet()) {
            $this->response->setStatusCode(405);
            return ['error' => 'method'];
        }
        try {
            return Runtime::status($this->request->getQuery('request_id'));
        } catch (DomainException) {
            $this->response->setStatusCode(422);
            return ['error' => 'invalid_request'];
        } catch (Throwable) {
            $this->response->setStatusCode(503);
            return ['error' => 'backend_unavailable'];
        }
    }

    private function submit(string $action): array
    {
        $this->throwReadOnly();
        $this->throwNotFullAdmin();
        if (!$this->request->isPost()) {
            $this->response->setStatusCode(405);
            return ['error' => 'method'];
        }
        try {
            $response = Runtime::enqueue($action, $this->request->getPost());
            $this->response->setStatusCode(202);
            return $response;
        } catch (DomainException $error) {
            $this->response->setStatusCode($error->getMessage() === 'invalid_request' ? 422 : 409);
            return ['error' => $error->getMessage()];
        } catch (Throwable) {
            $this->response->setStatusCode(503);
            return ['error' => 'backend_unavailable'];
        }
    }

    public function applyAction(): array
    {
        return $this->submit('apply');
    }

    public function startAction(): array
    {
        return $this->submit('start');
    }

    public function restartAction(): array
    {
        return $this->submit('restart');
    }

    public function stopAction(): array
    {
        return $this->submit('stop');
    }

    public function recoverAction(): array
    {
        return $this->submit('recover');
    }

    public function moveStorageAction(): array
    {
        return $this->submit('moveStorage');
    }
}
