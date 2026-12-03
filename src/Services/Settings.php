<?php

declare(strict_types=1);

namespace Wicket\Forj\Services;

/**
 * Connection settings: one option holding the environment switch, the
 * enable flag, and a Production and a Staging credential set.
 *
 * API keys and secrets are encrypted at rest and never sent back to the browser.
 */
final class Settings
{
    public const OPTION = 'wicket_forj_settings';

    public const ENVIRONMENTS = ['prod', 'stage'];

    public const SECRET_FIELDS = ['api_key', 'api_secret'];

    public const DEFAULT_BASE_URL = 'https://api.mobilize.io/v1.1';

    public const DEFAULT_NAMESPACES = [
        'person' => 'wicket-person-uuid',
        'product' => 'woocommerce-product-id',
        'order_item' => 'woocommerce-order-item',
    ];

    public function environment(): string
    {
        return $this->all()['environment'] === 'prod' ? 'prod' : 'stage';
    }

    public function isEnabled(): bool
    {
        return $this->all()['enabled'] === true;
    }

    public function baseUrl(string $environment): string
    {
        $url = $this->all()[$environment]['base_url'] ?? '';

        return is_string($url) && $url !== '' ? $url : self::DEFAULT_BASE_URL;
    }

    public function hasSecret(string $environment, string $field): bool
    {
        $stored = $this->all()[$environment][$field] ?? '';

        return is_string($stored) && $stored !== '';
    }

    /**
     * Decrypted credentials for the active environment, or null when the set
     * is incomplete or can't be decrypted (for example after the salts change).
     *
     * @return array{base_url: string, api_key: string, api_secret: string}|null
     */
    public function credentials(): ?array
    {
        $environment = $this->environment();
        $set = $this->all()[$environment];

        $key = $this->decrypt((string) ($set['api_key'] ?? ''));
        $secret = $this->decrypt((string) ($set['api_secret'] ?? ''));

        if ($key === null || $secret === null || $key === '' || $secret === '') {
            return null;
        }

        return [
            'base_url' => $this->baseUrl($environment),
            'api_key' => $key,
            'api_secret' => $secret,
        ];
    }

    /**
     * Saves the submitted form. A blank key or secret keeps the stored value.
     *
     * @param array<mixed> $input Unslashed `wicket_forj` form values.
     */
    public function save(array $input): void
    {
        $current = $this->all();

        $data = [
            'environment' => ($input['environment'] ?? '') === 'prod' ? 'prod' : 'stage',
            'enabled' => !empty($input['enabled']),
        ];

        foreach (self::ENVIRONMENTS as $environment) {
            $submitted = is_array($input[$environment] ?? null) ? $input[$environment] : [];

            $data[$environment] = [
                'base_url' => $this->sanitizeBaseUrl($submitted['base_url'] ?? ''),
            ];

            foreach (self::SECRET_FIELDS as $field) {
                $value = is_string($submitted[$field] ?? null) ? trim($submitted[$field]) : '';

                $data[$environment][$field] = $value === ''
                    ? (string) ($current[$environment][$field] ?? '')
                    : $this->encrypt($value);
            }
        }

        update_option(self::OPTION, $data, false);
    }

    /**
     * Forj external-ID namespaces. The person namespace must match Forj's SSO
     * mapping and the MDP setting, so it can be overridden per site.
     *
     * @return array{person: string, product: string, order_item: string}
     */
    public function namespaces(): array
    {
        $namespaces = self::DEFAULT_NAMESPACES;
        $filtered = apply_filters('wicket_forj_namespaces', $namespaces);

        if (!is_array($filtered)) {
            return $namespaces;
        }

        foreach ($namespaces as $entity => $default) {
            $value = $filtered[$entity] ?? null;
            // Forj rejects namespaces containing ':' or '/'.
            $namespaces[$entity] = is_string($value) && preg_match('#^[^:/]+$#', $value) ? $value : $default;
        }

        return $namespaces;
    }

    public function encrypt(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $this->key()));
    }

    public function decrypt(string $stored): ?string
    {
        $raw = base64_decode($stored, true);

        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }

        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key(),
        );

        return $plain === false ? null : $plain;
    }

    /**
     * @return array{environment: string, enabled: bool, prod: array<string, mixed>, stage: array<string, mixed>}
     */
    private function all(): array
    {
        $stored = get_option(self::OPTION, []);
        $stored = is_array($stored) ? $stored : [];

        return [
            'environment' => is_string($stored['environment'] ?? null) ? $stored['environment'] : 'stage',
            'enabled' => ($stored['enabled'] ?? false) === true,
            'prod' => is_array($stored['prod'] ?? null) ? $stored['prod'] : [],
            'stage' => is_array($stored['stage'] ?? null) ? $stored['stage'] : [],
        ];
    }

    private function sanitizeBaseUrl(mixed $url): string
    {
        $url = is_string($url) ? rtrim(trim($url), '/') : '';

        // Credentials travel as Basic auth, so only HTTPS is accepted.
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false || !str_starts_with($url, 'https://')) {
            return self::DEFAULT_BASE_URL;
        }

        return $url;
    }

    private function key(): string
    {
        return sodium_crypto_generichash(wp_salt('auth'), '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }
}
