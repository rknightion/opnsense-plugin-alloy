<?php

// SPDX-License-Identifier: BSD-2-Clause

namespace OPNsense\Alloy\Api;

use DomainException;
use InvalidArgumentException;
use JsonException;
use OPNsense\Alloy\Config;
use OPNsense\Alloy\Renderer;
use OPNsense\Alloy\ValidationError;
use OPNsense\Base\ApiControllerBase;
use Throwable;
use TypeError;

class SettingsController extends ApiControllerBase
{
    private function failure(int $status, string $message): array
    {
        $this->response->setStatusCode($status);
        return ['result' => 'failed', 'message' => $message];
    }

    private function dispatch(string $action): array
    {
        try {
            $this->throwNotFullAdmin();
            $this->throwReadOnly();
        } catch (\OPNsense\Base\UserException $error) {
            return $this->failure(403, 'denied');
        }
        try {
            if ($action === 'get') {
                return $this->request->isGet() ? Config::read() : $this->failure(405, 'method');
            }
            if (!$this->request->isPost()) {
                return $this->failure(405, 'method');
            }
            $body = $this->request->getRawBody();
            if (strlen($body) > 2097152) {
                return $this->failure(422, 'request.size');
            }
            $request = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
            return is_array($request) ? Config::submit($action, $request) : $this->failure(422, 'request');
        } catch (DomainException $error) {
            return $this->failure(409, $error->getMessage());
        } catch (InvalidArgumentException $error) {
            $code = $error->getMessage();
            $failure = $this->failure(422, $code);
            if ($error instanceof ValidationError) {
                return $failure + $error->location;
            }
            if (
                preg_match('/^(general|fleet|metrics|logs)\.([a-z_]+)$/D', $code, $field)
                && isset(Renderer::defaults()[$field[1]][$field[2]])
            ) {
                $failure['field'] = $code;
            }
            return $failure;
        } catch (JsonException | TypeError) {
            return $this->failure(422, 'request');
        } catch (Throwable) {
            return $this->failure(503, 'backend_unavailable');
        }
    }

    public function getAction(): array
    {
        return $this->dispatch('get');
    }

    public function setAction(): array
    {
        return $this->dispatch('set');
    }

    public function validateAction(): array
    {
        return $this->dispatch('validate');
    }

    public function previewAction(): array
    {
        return $this->dispatch('preview');
    }

    public function blocksAction(): array
    {
        return $this->dispatch('blocks');
    }
}
