<?php

declare(strict_types=1);

namespace MidgardWhmcs;

final class Config
{
    public const MODE_ADMIN = 'admin';
    public const MODE_RESELLER = 'reseller';

    public const ADMIN_BASE_PATH = '/api/v1/admin';
    public const RESELLER_BASE_PATH = '/api/v1/reseller';

    /** Literal prefix in the server Access Hash field that selects reseller mode. */
    private const RESELLER_TOKEN_PREFIX = 'reseller|';

    public static function panelBaseUrl(array $params): string
    {
        $raw = trim((string) ($params['serverhostname'] ?? ''));
        if ($raw === '') {
            throw new \RuntimeException('Midgard panel hostname is not configured.');
        }

        if (! str_contains($raw, '://')) {
            $raw = 'https://' . $raw;
        }

        $parts = parse_url($raw);
        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            throw new \RuntimeException('Midgard panel URL must use HTTPS.');
        }
        if (empty($parts['host']) || isset($parts['user'], $parts['pass'], $parts['query'], $parts['fragment'])) {
            throw new \RuntimeException('Midgard panel URL is invalid.');
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : 443;
        if ($port < 1 || $port > 65535) {
            throw new \RuntimeException('Midgard panel URL port is invalid.');
        }

        return rtrim($raw, '/');
    }

    /**
     * Resolve the API token from the server Access Hash, stripping the
     * reseller-mode prefix when present.
     *
     * Backward compatible 100%: an Access Hash WITHOUT the "reseller|"
     * prefix returns the value unchanged (admin mode), exactly as before.
     */
    public static function apiToken(array $params): string
    {
        $token = self::resolveRawToken($params);
        if ($token === '') {
            throw new \RuntimeException('Midgard API token is not configured (Server Access Hash).');
        }

        return self::stripResellerPrefix($token);
    }

    /**
     * Connection mode derived from the server Access Hash field:
     *   "reseller|<token>" → reseller mode (scoped token, /api/v1/reseller)
     *   "<token>"          → admin mode (unchanged legacy behaviour)
     */
    public static function mode(array $params): string
    {
        return self::isResellerToken(self::resolveRawToken($params))
            ? self::MODE_RESELLER
            : self::MODE_ADMIN;
    }

    /**
     * API base path for this connection: /api/v1/reseller in reseller
     * mode, /api/v1/admin otherwise (legacy default).
     */
    public static function basePath(array $params): string
    {
        return self::mode($params) === self::MODE_RESELLER
            ? self::RESELLER_BASE_PATH
            : self::ADMIN_BASE_PATH;
    }

    private static function resolveRawToken(array $params): string
    {
        $token = trim((string) ($params['serveraccesshash'] ?? ''));
        if ($token === '') {
            $token = trim((string) ($params['serverpassword'] ?? ''));
        }

        return self::plaintext($token);
    }

    /**
     * WHMCS encrypts the Server Access Hash and Password columns at rest.
     *
     * WHMCS core hands those values to module functions ALREADY decrypted, so
     * the legacy behaviour (use the value as-is) is correct on every native
     * path: CreateAccount, Suspend, Terminate, ClientArea. But this module also
     * reads tblservers directly (hooks.php cron, ReconcileEngine, ajax.php,
     * CallbackHandler) to assemble params for the panel, and there the column
     * holds the CIPHERTEXT. Sending that as a Bearer token yields a 401
     * `Unauthenticated.` on every one of those paths while the native paths
     * keep working - a split that looks like a panel fault and is not.
     *
     * Detection: a real panel token is a Sanctum personal access token,
     * `<id>|<40 chars of [A-Za-z0-9]>` (or the `reseller|` prefixed form), so
     * it contains a `|` and no characters outside the base62 alphabet plus the
     * prefix separator. WHMCS ciphertext is a long base64 blob with no `|` and
     * a mixed `+/=` alphabet, which never parses as a token. Only such a value
     * is passed to decrypt(), so a plaintext token is never mangled and a
     * decrypt() that fails cannot turn a working token into an empty one.
     */
    private static function plaintext(string $value): string
    {
        if ($value === '' || self::looksLikeApiToken($value)) {
            return $value;
        }

        if (! function_exists('decrypt')) {
            return $value;
        }

        $decrypted = @\decrypt($value);
        if (! is_string($decrypted) || trim($decrypted) === '') {
            return $value;
        }

        return trim($decrypted);
    }

    /**
     * A Sanctum token (optionally with the reseller prefix) has a pipe
     * separator and an otherwise alphanumeric body.
     */
    private static function looksLikeApiToken(string $value): bool
    {
        return str_contains($value, '|') && preg_match('/^[A-Za-z0-9]+(\|[A-Za-z0-9]+)+$/', $value) === 1;
    }

    private static function isResellerToken(string $token): bool
    {
        return str_starts_with($token, self::RESELLER_TOKEN_PREFIX);
    }

    private static function stripResellerPrefix(string $token): string
    {
        if (! self::isResellerToken($token)) {
            return $token;
        }

        $stripped = trim(substr($token, strlen(self::RESELLER_TOKEN_PREFIX)));
        if ($stripped === '') {
            throw new \RuntimeException('Midgard reseller API token is empty after the "reseller|" prefix.');
        }

        return $stripped;
    }

    public static function option(array $params, string $key, string $default = ''): string
    {
        $value = self::resolveOptionValue($params, $key);
        if ($value === null) {
            $value = $params[$key] ?? $default;
        }

        return trim((string) $value);
    }

    public static function intOption(array $params, string $key, int $default = 0): int
    {
        $raw = self::option($params, $key, (string) $default);
        if ($raw === '') {
            return $default;
        }

        if (! preg_match('/^-?\d+$/', $raw)) {
            return $default;
        }

        $value = filter_var($raw, FILTER_VALIDATE_INT);
        return $value === false ? $default : (int) $value;
    }

    public static function boundedIntOption(array $params, string $key, int $default, int $min, int $max): int
    {
        $value = self::intOption($params, $key, $default);
        if ($value < $min || $value > $max) {
            return $default;
        }

        return $value;
    }

    public static function boolOption(array $params, string $key, bool $default = false): bool
    {
        $raw = strtolower(self::option($params, $key, $default ? '1' : '0'));
        return in_array($raw, ['1', 'on', 'true', 'yes'], true);
    }

    /**
     * @return array{
     *   location_id: int,
     *   os_image_id: int,
     *   valid: bool,
     *   errors: array<string, string>
     * }
     */
    public static function validateCriticalProvisioningIds(array $params): array
    {
        $locationId = self::intOption($params, 'location_id', 0);
        $osImageId = self::intOption($params, 'os_image_id', 0);
        $errors = [];

        if ($locationId <= 0) {
            $errors['location_id'] = 'Location must be selected via Configurable Options. Run "Sync Catalog" on a Midgard service to generate them.';
        }
        if ($osImageId <= 0) {
            $errors['os_image_id'] = 'OS Image must be selected via Configurable Options. Run "Sync Catalog" on a Midgard service to generate them.';
        }

        return [
            'location_id' => $locationId,
            'os_image_id' => $osImageId,
            'valid' => $errors === [],
            'errors' => $errors,
        ];
    }

    private static function resolveOptionValue(array $params, string $key): mixed
    {
        $configOptions = is_array($params['configoptions'] ?? null)
            ? $params['configoptions']
            : [];

        $value = null;
        $aliases = self::aliasesForKey($key);

        // 1. Exact key match in configoptions.
        if (array_key_exists($key, $configOptions)) {
            $value = $configOptions[$key];
        }

        // 2. Normalized / alias match in configoptions.
        if ($value === null) {
            foreach ($configOptions as $optionKey => $optionValue) {
                $normalizedOption = self::normalizeOptionKey((string) $optionKey);
                if (
                    $normalizedOption === self::normalizeOptionKey($key)
                    || in_array($normalizedOption, $aliases, true)
                ) {
                    $value = $optionValue;
                    break;
                }
            }
        }

        // 3. configoption_{key} flat params.
        if ($value === null) {
            $flatKey = 'configoption_' . $key;
            if (array_key_exists($flatKey, $params)) {
                $value = $params[$flatKey];
            }
        }

        // 4. configoption_* flat params with alias matching.
        if ($value === null) {
            foreach ($params as $paramKey => $paramValue) {
                if (! is_string($paramKey) || ! str_starts_with(strtolower($paramKey), 'configoption_')) {
                    continue;
                }

                $suffix = substr($paramKey, strlen('configoption_'));
                $normalizedSuffix = self::normalizeOptionKey($suffix);
                if (
                    $normalizedSuffix === self::normalizeOptionKey($key)
                    || in_array($normalizedSuffix, $aliases, true)
                ) {
                    $value = $paramValue;
                    break;
                }
            }
        }

        if ($value === null) {
            $configOptionIndex = self::configOptionIndexForKey($key);
            if ($configOptionIndex !== null) {
                $numericKey = 'configoption' . $configOptionIndex;
                if (array_key_exists($numericKey, $params)) {
                    $value = $params[$numericKey];
                }
            }
        }

        // WHMCS dropdown and configurable options use "ID|Display Name" format.
        // Extract just the ID portion for numeric fields like location_id / os_image_id.
        return self::extractIdFromLabel($value);
    }

    /**
     * If a value is in "ID|Display Name" format, return just the ID.
     * Otherwise return the value unchanged.
     */
    private static function extractIdFromLabel(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $pipePos = strpos($value, '|');
        if ($pipePos === false) {
            return $value;
        }

        $idPart = trim(substr($value, 0, $pipePos));
        if (ctype_digit($idPart)) {
            return $idPart;
        }

        return $value;
    }

    private static function normalizeOptionKey(string $key): string
    {
        return strtolower((string) preg_replace('/[^a-z0-9]/i', '', $key));
    }

    /**
     * Return normalized aliases for a given internal key.
     *
     * This allows admins to name configurable options with human-readable
     * names like "Locations" or "OS" instead of the exact internal key.
     *
     * @return list<string>
     */
    private static function aliasesForKey(string $key): array
    {
        $map = [
            'location_id' => ['location', 'locations', 'locationid', 'loc'],
            'os_image_id' => ['os', 'osimage', 'osimageid', 'ostemplate', 'image', 'template'],
        ];

        $normalized = self::normalizeOptionKey($key);

        foreach ($map as $mapKey => $aliases) {
            if (self::normalizeOptionKey($mapKey) === $normalized) {
                return array_map(self::normalizeOptionKey(...), $aliases);
            }
        }

        return [];
    }

    public static function configOptionIndexForKey(string $key): ?int
    {
        if (! function_exists('midgard_ConfigOptions')) {
            return null;
        }

        $configOptions = midgard_ConfigOptions();
        if (! is_array($configOptions)) {
            return null;
        }

        $target = self::normalizeOptionKey($key);
        $index = 1;

        foreach (array_keys($configOptions) as $optionKey) {
            if (self::normalizeOptionKey((string) $optionKey) === $target) {
                return $index;
            }
            $index++;
        }

        return null;
    }
}
