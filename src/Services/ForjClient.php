<?php

declare(strict_types=1);

namespace Wicket\Forj\Services;

/**
 * Thin wrapper over the Forj (Mobilize) API.
 *
 * Every call returns ['code' => int, 'body' => array]. Code 0 means the request
 * never got an HTTP answer (transport error or missing credentials). A null
 * return means this minute's request budget is spent; Forj allows 100 requests
 * per minute per IP, so the client stops at RATE_LIMIT to leave headroom.
 */
final class ForjClient
{
    public const RATE_LIMIT = 80;

    private const RATE_KEY = 'wicket_forj_rate_';

    public function __construct(
        private readonly Settings $settings,
    ) {}

    /**
     * @param array<string, mixed> $payload
     * @return array{code: int, body: array<mixed>}|null
     */
    public function createPurchase(array $payload): ?array
    {
        return $this->request('POST', 'commerce/purchases', $payload);
    }

    /**
     * @return array{code: int, body: array<mixed>}|null
     */
    public function getPurchase(int $itemId): ?array
    {
        return $this->request('GET', 'commerce/purchases/' . $this->purchaseRef($itemId));
    }

    /**
     * @return array{code: int, body: array<mixed>}|null
     */
    public function cancelPurchase(int $itemId): ?array
    {
        return $this->request('POST', 'commerce/purchases/' . $this->purchaseRef($itemId) . '/cancel');
    }

    /**
     * Cheapest authenticated call; backs the connected flag on the settings page.
     */
    public function ping(): bool
    {
        if ($this->settings->credentials() === null) {
            return false;
        }

        return ($this->request('GET', 'membership_tiers')['code'] ?? 0) === 200;
    }

    /**
     * @param array<string, mixed>|null $payload
     * @return array{code: int, body: array<mixed>}|null
     */
    private function request(string $method, string $path, ?array $payload = null): ?array
    {
        $credentials = $this->settings->credentials();

        if ($credentials === null) {
            return ['code' => 0, 'body' => ['error_message' => 'Forj credentials for the active environment are missing.']];
        }

        if (!$this->takeToken()) {
            return null;
        }

        $args = [
            'method' => $method,
            'timeout' => 15,
            'headers' => [
                'Authorization' => 'Basic ' . base64_encode($credentials['api_key'] . ':' . $credentials['api_secret']),
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
        ];

        if ($payload !== null) {
            $args['body'] = wp_json_encode($payload);
        }

        $response = wp_remote_request($credentials['base_url'] . '/' . $path, $args);

        if (is_wp_error($response)) {
            return ['code' => 0, 'body' => ['error_message' => $response->get_error_message()]];
        }

        $body = json_decode((string) wp_remote_retrieve_body($response), true);

        return [
            'code' => (int) wp_remote_retrieve_response_code($response),
            'body' => is_array($body) ? $body : [],
        ];
    }

    private function purchaseRef(int $itemId): string
    {
        return $this->settings->namespaces()['order_item'] . ':' . $itemId;
    }

    /**
     * Fixed one-minute window shared by every request on the site.
     */
    private function takeToken(): bool
    {
        $key = self::RATE_KEY . intdiv(time(), 60);
        $used = (int) get_transient($key);

        if ($used >= self::RATE_LIMIT) {
            return false;
        }

        set_transient($key, $used + 1, 120);

        return true;
    }
}
