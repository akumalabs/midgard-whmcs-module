<?php

declare(strict_types=1);

namespace MidgardWhmcs\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Contract tests for the client-area Reset Password feature.
 *
 * Scope: the client area calls the SAME admin endpoint the panel's Settings tab
 * uses (POST /api/v1/admin/servers/{id}/reset-password), so the two surfaces can
 * never diverge. These are source-scan contracts, matching the module's
 * no-mock-seam strategy.
 *
 * Panel-side truth verified directly from midgard-panel-src:
 *   - routes/api.php:189  POST /servers/{server}/reset-password -> resetPassword
 *   - AdminServerController::resetPassword validates
 *     min:8|max:16 + letters + mixedCase + numbers + symbols + CloudInitSafePassword
 *   - it answers {message, method: guest_agent|cloud_init, reboot_required}
 *   - it refuses (403) when the server has SSH keys assigned, and when suspended
 */
class ClientAreaPasswordResetContractTest extends TestCase
{
    private function methodSource(ReflectionClass $ref, string $name): string
    {
        $file = $ref->getFileName();
        $lines = file($file);
        $start = $ref->getMethod($name)->getStartLine();
        $end = $ref->getMethod($name)->getEndLine();

        return implode('', array_slice($lines, $start - 1, $end - $start + 1));
    }

    private function ajaxSource(): string
    {
        return (string) file_get_contents(
            dirname(__DIR__, 2) . '/modules/servers/midgard/ajax.php'
        );
    }

    private function templateSource(): string
    {
        return (string) file_get_contents(
            dirname(__DIR__, 2) . '/modules/servers/midgard/templates/clientarea.tpl'
        );
    }

    public function testApiClientHasResetServerPassword(): void
    {
        $ref = new ReflectionClass(\MidgardWhmcs\ApiClient::class);

        $this->assertTrue(
            $ref->hasMethod('resetServerPassword'),
            'ApiClient::resetServerPassword() missing'
        );

        $source = $this->methodSource($ref, 'resetServerPassword');

        $this->assertStringContainsString(
            "'/servers/' . \$serverId . '/reset-password'",
            $source,
            'must target the admin reset-password endpoint (same one the panel Settings tab calls)'
        );
        $this->assertStringContainsString("'password'", $source, 'must send the password field');
        $this->assertStringContainsString('$this->post(', $source, 'reset-password is a POST');
    }

    public function testAjaxHasPasswordCase(): void
    {
        $src = $this->ajaxSource();

        $this->assertStringContainsString("case 'password':", $src, 'ajax must expose a password action');
        $this->assertStringContainsString(
            'resetServerPassword(',
            $src,
            'the action must call the ApiClient method'
        );
    }

    /**
     * The panel's rule is the authority; the client area must not accept a
     * password the panel will reject, and must not be laxer than it.
     */
    public function testAjaxEnforcesThePanelPasswordRule(): void
    {
        $src = $this->ajaxSource();

        // Isolate the password case so assertions cannot be satisfied by the
        // rebuild case (which has a similar rule).
        $start = strpos($src, "case 'password':");
        $this->assertNotFalse($start, "case 'password' missing");
        $end = strpos($src, "case 'sso':", $start);
        $this->assertNotFalse($end, "case 'sso' must follow the password case");
        $case = substr($src, $start, $end - $start);

        $this->assertStringContainsString('strlen($newPassword) < 8', $case, 'min length 8');
        $this->assertStringContainsString('strlen($newPassword) > 16', $case, 'max length 16');
        $this->assertStringContainsString("'/[a-z]/'", $case, 'lowercase required');
        $this->assertStringContainsString("'/[A-Z]/'", $case, 'uppercase required');
        $this->assertStringContainsString("'/\\d/'", $case, 'digit required');
        $this->assertStringContainsString("'/[^A-Za-z0-9]/'", $case, 'symbol required');
    }

    public function testAjaxRequiresConfirmationToMatch(): void
    {
        $src = $this->ajaxSource();
        $start = strpos($src, "case 'password':");
        $end = strpos($src, "case 'sso':", $start);
        $case = substr($src, $start, $end - $start);

        $this->assertStringContainsString('confirm_password', $case, 'confirm field must be read');
        $this->assertStringContainsString(
            '$confirmPassword !== $newPassword',
            $case,
            'a mismatch must be rejected'
        );
    }

    /**
     * The panel picks guest_agent (immediate) or cloud_init (needs reboot).
     * Promising "immediately" unconditionally would be a lie on the cloud-init
     * path, so the response must carry the panel's own reboot_required.
     */
    public function testAjaxRelaysPanelRebootRequirement(): void
    {
        $src = $this->ajaxSource();
        $start = strpos($src, "case 'password':");
        $end = strpos($src, "case 'sso':", $start);
        $case = substr($src, $start, $end - $start);

        $this->assertStringContainsString('reboot_required', $case, 'must read reboot_required from the panel');
        $this->assertStringContainsString('method', $case, 'must read the method the panel used');
    }

    /** A panel refusal (SSH keys assigned / suspended) must reach the client. */
    public function testAjaxSurfacesPanelRefusalReason(): void
    {
        $src = $this->ajaxSource();
        $start = strpos($src, "case 'password':");
        $end = strpos($src, "case 'sso':", $start);
        $case = substr($src, $start, $end - $start);

        $this->assertStringContainsString('MidgardApiException', $case, 'must catch the API exception');
        $this->assertStringContainsString('$e->getMessage()', $case, 'must relay the panel message, not a generic one');
    }

    /** Passwords must never reach the WHMCS module log. */
    public function testAjaxLogsWithoutPasswordValues(): void
    {
        $src = $this->ajaxSource();
        $start = strpos($src, "case 'password':");
        $end = strpos($src, "case 'sso':", $start);
        $case = substr($src, $start, $end - $start);

        $this->assertStringContainsString('logModuleCall(', $case, 'the action should be logged');
        $this->assertMatchesRegularExpression(
            "/\['new_password',\s*'confirm_password'\]/",
            $case,
            'both password fields must be in the log redaction list'
        );
    }

    public function testTemplateHasResetControlAndModal(): void
    {
        $tpl = $this->templateSource();

        $this->assertStringContainsString('id="mg-pw-reset"', $tpl, 'reset trigger missing');
        $this->assertStringContainsString('id="mg-pwreset-backdrop"', $tpl, 'reset modal missing');
        $this->assertStringContainsString('id="mg-pwreset-new"', $tpl, 'new password field missing');
        $this->assertStringContainsString('id="mg-pwreset-confirm"', $tpl, 'confirm field missing');
        $this->assertStringContainsString('id="mg-pwreset-submit"', $tpl, 'submit button missing');
        $this->assertStringContainsString('id="mg-pwreset-cancel"', $tpl, 'cancel button missing');
    }

    /** The trigger must only exist where actions are allowed (reseller mode hides it). */
    public function testResetControlIsGatedByActionsEnabled(): void
    {
        $tpl = $this->templateSource();

        $posIf = strrpos(substr($tpl, 0, (int) strpos($tpl, 'id="mg-pw-reset"')), '{if $midgardActionsEnabled}');
        $this->assertNotFalse($posIf, 'reset control must sit inside the actions-enabled gate');
    }

    public function testTemplateCallsThePasswordAction(): void
    {
        $tpl = $this->templateSource();

        $this->assertStringContainsString("api('password'", $tpl, 'JS must call the password action');
        $this->assertStringContainsString('new_password', $tpl, 'JS must send new_password');
        $this->assertStringContainsString('confirm_password', $tpl, 'JS must send confirm_password');
    }

    /** The reveal row would otherwise keep showing the OLD password. */
    public function testTemplateClearsTheRevealRowAfterReset(): void
    {
        $tpl = $this->templateSource();

        $this->assertStringContainsString(
            "var pwValue = \$('mg-password-value');",
            $tpl,
            'the reveal row must be reset after a successful change'
        );
    }
}
