<?php

declare(strict_types=1);

/** ClientFence Custom product adapter for an AiPBX SIP extension. */
final class AiPbxSip
{
    private string $baseUrl;
    private string $token;

    public function __construct(array $config = [])
    {
        // Product and order fields can be exposed to the customer. Load the
        // credential from a server-side file outside the document root.
        $file = getenv('CLIENTFENCE_AIPBX_CONFIG') ?: '/etc/clientfence/aipbx-sip.php';
        $settings = is_readable($file) ? require $file : [];
        $url = rtrim((string) ($settings['url'] ?? ''), '/');
        $parts = parse_url($url);
        $token = (string) ($settings['token'] ?? '');
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || array_intersect_key($parts, array_flip(['user', 'pass', 'path', 'query', 'fragment']))
            || !preg_match('/^apbx_[A-Za-z0-9_-]{20,80}$/D', $token)) {
            throw new RuntimeException('AiPBX provisioning credentials are not configured.');
        }
        $this->baseUrl = $url;
        $this->token = $token;
    }

    public function activate(array $service, array $order): array
    {
        return $this->_request('PUT', $order);
    }

    public function status(array $service, array $order): array
    {
        return $this->_request('GET', $order);
    }

    public function pairing(array $service, array $order): array
    {
        return $this->_request('POST', $order, '/pairing');
    }

    public function suspend(array $service, array $order): array
    {
        return $this->_request('POST', $order, '/suspend');
    }

    public function unsuspend(array $service, array $order): array
    {
        return $this->_request('POST', $order, '/resume');
    }

    public function cancel(array $service, array $order): array
    {
        return $this->_request('POST', $order, '/cancel');
    }

    public function uncancel(array $service, array $order): array
    {
        return $this->unsuspend($service, $order);
    }

    public function renew(array $service, array $order): array
    {
        return $this->status($service, $order);
    }

    public function delete(array $service, array $order): array
    {
        return $this->cancel($service, $order);
    }

    private function _request(string $method, array $order, string $action = ''): array
    {
        $orderId = filter_var($order['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($orderId === false) {
            throw new RuntimeException('ClientFence did not provide a valid order ID.');
        }

        $http = curl_init($this->baseUrl . '/api/v1/clientfence/' . $orderId . $action);
        curl_setopt_array($http, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $this->token],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS_STR => 'https',
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 12,
        ]);
        $body = curl_exec($http);
        $code = (int) curl_getinfo($http, CURLINFO_RESPONSE_CODE);
        if (!is_string($body)) {
            throw new RuntimeException('Could not reach AiPBX. Retry this operation.');
        }
        $result = json_decode($body, true);
        if ($code < 200 || $code >= 300 || empty($result['success']) || !is_array($result['data'] ?? null)) {
            $message = match ($code) {
                401, 403 => 'AiPBX rejected the provisioning credential.',
                404 => 'AiPBX could not find this service.',
                409 => 'AiPBX refused the order change. Ask the PBX administrator to review this service.',
                default => 'AiPBX could not complete this order change. Retry or ask the PBX administrator.',
            };
            throw new RuntimeException($message);
        }
        return $result['data'];
    }
}
