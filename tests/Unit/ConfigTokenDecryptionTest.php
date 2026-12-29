<?php

declare(strict_types=1);

namespace MidgardWhmcs\Tests\Unit;

use MidgardWhmcs\Config;
use PHPUnit\Framework\TestCase;

/**
 * WHMCS encrypts the Server Access Hash and Password columns at rest.
 *
 * WHMCS core passes those values to module entry points already decrypted, so
 * CreateAccount / Suspend / Terminate / ClientArea always worked. The module
 * ALSO reads tblservers directly to build params for the panel (hooks.php cron,
 * ReconcileEngine, ajax.php, CallbackHandler) - there the column holds the
 * ciphertext. Sending that as a Bearer token produced a 401 Unauthenticated on
 * every direct-query path while the native paths stayed 200, which read as a
 * panel fault: the credentials email queue stopped draining and the client
 * area's power / password / reset actions all failed.
 *
 * Contract: a token that is ciphertext is decrypted before use; a token that is
 * already plaintext is never touched.
 */
final class ConfigTokenDecryptionTest extends TestCase
{
    /** A realistic Sanctum personal access token: "<id>|<40 base62 chars>". */
    private const PLAIN_TOKEN = '11|aBcDeFgHiJkLmNoPqRsTuVwXyZ0123456789abcd';

    public function test_a_plaintext_access_hash_token_is_used_unchanged(): void
    {
        $params = ['serveraccesshash' => self::PLAIN_TOKEN];

        $this->assertSame(self::PLAIN_TOKEN, Config::apiToken($params));
    }

    public function test_an_encrypted_access_hash_is_decrypted_before_use(): void
    {
        $params = ['serveraccesshash' => encrypt(self::PLAIN_TOKEN)];

        // The ciphertext must never reach the panel as a Bearer token.
        $this->assertSame(self::PLAIN_TOKEN, Config::apiToken($params));
    }

    public function test_an_encrypted_password_is_decrypted_when_the_access_hash_is_empty(): void
    {
        $params = [
            'serveraccesshash' => '',
            'serverpassword' => encrypt(self::PLAIN_TOKEN),
        ];

        $this->assertSame(self::PLAIN_TOKEN, Config::apiToken($params));
    }

    public function test_a_plaintext_password_is_used_unchanged(): void
    {
        $params = [
            'serveraccesshash' => '',
            'serverpassword' => self::PLAIN_TOKEN,
        ];

        $this->assertSame(self::PLAIN_TOKEN, Config::apiToken($params));
    }

    public function test_an_encrypted_reseller_token_keeps_its_prefix_and_mode(): void
    {
        $params = ['serveraccesshash' => encrypt('reseller|' . self::PLAIN_TOKEN)];

        $this->assertSame(Config::MODE_RESELLER, Config::mode($params));
        $this->assertSame(self::PLAIN_TOKEN, Config::apiToken($params));
        $this->assertSame(Config::RESELLER_BASE_PATH, Config::basePath($params));
    }

    public function test_a_plaintext_reseller_token_still_selects_reseller_mode(): void
    {
        $params = ['serveraccesshash' => 'reseller|' . self::PLAIN_TOKEN];

        $this->assertSame(Config::MODE_RESELLER, Config::mode($params));
        $this->assertSame(self::PLAIN_TOKEN, Config::apiToken($params));
    }

    public function test_an_undecryptable_blob_is_passed_through_rather_than_emptied(): void
    {
        // decrypt() returns '' for anything it cannot open (WHMCS key rotation,
        // a value written by another cipher). Emptying the token would turn a
        // working credential into "token is not configured" - a worse failure
        // than the panel's own 401, which at least names the real problem.
        $blob = 'not-a-token-and-not-decryptable-by-this-key';

        $this->assertSame($blob, Config::apiToken(['serveraccesshash' => $blob]));
    }

    public function test_an_empty_access_hash_and_password_still_reports_missing(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Midgard API token is not configured');

        Config::apiToken(['serveraccesshash' => '', 'serverpassword' => '']);
    }
}
