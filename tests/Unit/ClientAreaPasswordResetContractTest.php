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

        // Reset must clear the cached plaintext, not just re-mask the cell:
        // otherwise the copy action would hand the client the OLD password.
        $this->assertStringContainsString(
            'pwRevealed = false;',
            $tpl,
            'reveal state must be cleared after a successful change'
        );
        $this->assertMatchesRegularExpression(
            "/pwValue = '';\s*\n\s*if \(eyeBtn && pwCell\) \{ pwHide\(\); \}/",
            $tpl,
            'the cached plaintext must be dropped and the toggle returned to the masked eye state'
        );
    }

    /**
     * Master's layout: ONE toggle button. Masked -> eye (click reveals),
     * revealed -> copy icon (click copies). The old standalone copy button is
     * gone, so there must be no second button in the credential cluster.
     */
    public function testPasswordToggleSwapsIconAndAction(): void
    {
        $tpl = $this->templateSource();

        $this->assertStringNotContainsString(
            'id="mg-pw-copy"',
            $tpl,
            'the standalone copy button was replaced by the eye->copy toggle'
        );

        // Both icons must live inside the single toggle button.
        $eyeBtnPos = strpos($tpl, 'id="mg-pw-eye"');
        $this->assertNotFalse($eyeBtnPos, 'eye button missing');
        $btnEnd = strpos($tpl, '</button>', $eyeBtnPos);
        $btn = substr($tpl, $eyeBtnPos, $btnEnd - $eyeBtnPos);
        $this->assertStringContainsString('mg-icon-eye', $btn, 'eye icon must be inside the toggle');
        $this->assertStringContainsString('mg-icon-copy', $btn, 'copy icon must be inside the toggle');

        // Masked state: eye shown, copy hidden. Revealed: the reverse.
        $this->assertMatchesRegularExpression(
            "/function pwShow\(\)[\s\S]{0,600}?eyeIcon\.style\.display = 'none';[\s\S]{0,200}?copyIcon\.style\.display = '';/",
            $tpl,
            'revealed state must hide the eye and show the copy icon'
        );
        $this->assertMatchesRegularExpression(
            "/function pwHide\(\)[\s\S]{0,600}?eyeIcon\.style\.display = '';[\s\S]{0,200}?copyIcon\.style\.display = 'none';/",
            $tpl,
            'masked state must show the eye and hide the copy icon'
        );
    }

    /** Clicking the toggle while revealed copies instead of re-hiding. */
    public function testToggleCopiesWhenRevealed(): void
    {
        $tpl = $this->templateSource();

        $this->assertMatchesRegularExpression(
            "/if \(pwRevealed\) \{\s*\n\s*pwCopy\(pwValue\);\s*\n\s*return;/",
            $tpl,
            'a click while revealed must copy the password'
        );
    }

    /** Reset must sit inside the same credential cluster, after the toggle. */
    public function testResetSitsBesideTheToggle(): void
    {
        $tpl = $this->templateSource();

        $eyePos = strpos($tpl, 'id="mg-pw-eye"');
        $resetPos = strpos($tpl, 'id="mg-pw-reset"');
        $wrapEnd = strpos($tpl, '</span>', $eyePos);

        $this->assertNotFalse($resetPos, 'reset control missing');
        $this->assertNotFalse($wrapEnd, 'credential wrap must close');
        $this->assertGreaterThan($eyePos, $resetPos, 'reset comes after the toggle');
        $this->assertLessThan($wrapEnd, $resetPos, 'reset lives inside the credential cluster');
    }

    /**
     * Regression: the modal stayed open after a successful reset.
     *
     * closePwReset() is guarded on pwBusy so the client cannot dismiss the modal
     * mid-flight. The success handler runs while pwBusy is still true, so calling
     * the guarded closer there was a no-op and the modal only closed on the next
     * unrelated interaction. The success path must use the unguarded closer.
     */
    public function testSuccessPathClosesTheModalDespiteTheBusyGuard(): void
    {
        $tpl = $this->templateSource();

        // The guard must still exist (a client must not cancel mid-flight).
        $this->assertMatchesRegularExpression(
            '/function closePwReset\(\) \{\s*\n\s*if \(pwBusy\) \{ return; \}/',
            $tpl,
            'closePwReset must keep the busy guard'
        );

        // An unguarded closer must exist for the success path.
        $this->assertMatchesRegularExpression(
            '/function pwHideModal\(\) \{[\s\S]{0,200}?pwBackdrop\.className = .mg-modal-backdrop.;/',
            $tpl,
            'an unguarded pwHideModal() must exist for the success path'
        );

        // And the success handler must actually call it, not the guarded one.
        $successBlock = substr($tpl, (int) strpos($tpl, "api('password'"));
        $successBlock = substr($successBlock, 0, (int) strpos($successBlock, '.catch('));

        $this->assertStringContainsString(
            'pwHideModal();',
            $successBlock,
            'the success path must close the modal unconditionally'
        );
        $this->assertStringNotContainsString(
            'closePwReset();',
            $successBlock,
            'the success path must not use the busy-guarded closer'
        );
    }

    /**
     * The client area is a global product, not an Indonesian one. A stray
     * Indonesian string (banner, toast, hint, comment) is a user-visible defect
     * for every non-Indonesian customer, and it slipped through once already.
     */
    public function testTemplateContainsNoIndonesianText(): void
    {
        $tpl = $this->templateSource();

        // Words with no English meaning. "panel" and "browser" are English and
        // deliberately absent from this list.
        $indonesian = [
            'klik', 'silakan', 'mohon', 'harap', 'gagal', 'berhasil', 'belum',
            'sudah', 'tidak', 'bisa', 'harus', 'hanya', 'juga', 'atau', 'untuk',
            'dengan', 'dari', 'yang', 'tersebut', 'sedang', 'dimuat', 'diproses',
            'digunakan', 'dibuka', 'ditutup', 'dihapus', 'dibuat', 'diubah',
            'simpan', 'batal', 'tutup', 'kirim', 'masukkan', 'pilih', 'tunggu',
            'salah', 'kosong', 'wajib', 'diblokir', 'halaman', 'tombol', 'pesan',
            'kepada', 'sebagai', 'setelah', 'sebelum', 'karena', 'tetapi',
            'namun', 'jika', 'kalau', 'apabila', 'sedangkan', 'maupun', 'serta',
            'oleh', 'secara', 'terhadap', 'melalui', 'antara', 'tanpa', 'hingga',
            'sampai', 'selama', 'sesuai', 'terkait', 'berikut', 'demikian',
            'kolom', 'baris', 'urutan', 'mengisi',
        ];

        $found = [];
        foreach (explode("\n", $tpl) as $i => $line) {
            foreach ($indonesian as $word) {
                if (preg_match('/\b' . preg_quote($word, '/') . '\b/i', $line)) {
                    $found[] = ($i + 1) . ': [' . $word . '] ' . trim(substr($line, 0, 100));
                    break;
                }
            }
        }

        $this->assertSame(
            [],
            $found,
            "Indonesian text found in clientarea.tpl (client area must be English only):\n"
            . implode("\n", $found)
        );
    }

    /**
     * While a reset is in flight the close controls must be DISABLED, not merely
     * inert. A Cancel button that looks normal but silently does nothing (the
     * old behaviour, from closePwReset's pwBusy guard) reads as a broken panel.
     */
    public function testCloseControlsAreDisabledWhileInFlight(): void
    {
        $tpl = $this->templateSource();

        // A single place must own the busy state and touch every control.
        $this->assertMatchesRegularExpression(
            '/function pwSetBusy\(busy\) \{\s*\n\s*pwBusy = busy;/',
            $tpl,
            'pwSetBusy must own the busy flag'
        );

        $setBusy = substr($tpl, (int) strpos($tpl, 'function pwSetBusy'));
        $setBusy = substr($setBusy, 0, (int) strpos($setBusy, "\n            }\n"));

        foreach (['pwCancel', 'pwX', 'pwNew', 'pwConfirm', 'pwSubmit'] as $control) {
            $this->assertStringContainsString(
                'if (' . $control . ') { ' . $control . '.disabled = busy; }',
                $setBusy,
                $control . ' must be disabled while the request is in flight'
            );
        }

        // The submit path must go through it rather than poking pwBusy directly.
        $submitBlock = substr($tpl, (int) strpos($tpl, "if (pwSubmit) {"));
        $this->assertStringContainsString('pwSetBusy(true);', $submitBlock, 'submit must set the busy state');
        $this->assertStringNotContainsString(
            "pwBusy = true;",
            $submitBlock,
            'the submit path must not set pwBusy directly and skip the controls'
        );
    }

    /** Escape / backdrop / X / Cancel must all respect the busy guard. */
    public function testDismissPathsAreGuardedWhileInFlight(): void
    {
        $tpl = $this->templateSource();

        $this->assertMatchesRegularExpression(
            '/function closePwReset\(\) \{\s*\n\s*if \(pwBusy\) \{ return; \}/',
            $tpl,
            'closePwReset must keep the busy guard for user-initiated dismissal'
        );

        // All four user-initiated paths route through closePwReset.
        $this->assertStringContainsString("pwX.addEventListener('click', closePwReset)", $tpl, 'X must be guarded');
        $this->assertStringContainsString("pwCancel.addEventListener('click', closePwReset)", $tpl, 'Cancel must be guarded');
        $this->assertStringContainsString("if (e.key === 'Escape') { closePwReset(); }", $tpl, 'Escape must be guarded');
        $this->assertStringContainsString('if (e.target === pwBackdrop) { closePwReset(); }', $tpl, 'backdrop must be guarded');
    }

    /**
     * A dropped connection leaves fetch pending forever. Without a watchdog the
     * controls stay disabled with no way out, which is the exact trap that
     * disabling them would otherwise create.
     */
    public function testWatchdogFreesTheModalIfTheRequestNeverSettles(): void
    {
        $tpl = $this->templateSource();

        $this->assertMatchesRegularExpression(
            '/var PW_WATCHDOG_MS = \d+;/',
            $tpl,
            'the watchdog interval must be named and explicit'
        );

        // It must sit above the backend's own ceiling (30s cURL timeout).
        preg_match('/var PW_WATCHDOG_MS = (\d+);/', $tpl, $m);
        $this->assertGreaterThan(
            30000,
            (int) ($m[1] ?? 0),
            'the watchdog must outlast the backend timeout so a real answer wins'
        );

        // On fire it must re-enable the controls and say the outcome is unknown.
        $watchdog = substr($tpl, (int) strpos($tpl, 'pwWatchdog = setTimeout'));
        $watchdog = substr($watchdog, 0, 900);

        $this->assertStringContainsString('pwSetBusy(false);', $watchdog, 'the watchdog must re-enable the controls');
        $this->assertStringContainsString('timed out', $watchdog, 'the watchdog must tell the client it timed out');
        $this->assertStringContainsString(
            'may already have changed',
            $watchdog,
            'the watchdog must not claim the reset failed - the outcome is unknown'
        );

        // Every exit path must clear it, or a stale timer fires into a closed modal.
        $this->assertMatchesRegularExpression(
            '/function pwHideModal\(\) \{[\s\S]{0,200}?pwClearWatchdog\(\);/',
            $tpl,
            'closing the modal must clear the watchdog'
        );
    }

    /** A late settlement must not resurrect controls on a modal already closed. */
    public function testLateSettlementIsHarmless(): void
    {
        $tpl = $this->templateSource();

        $tail = substr($tpl, (int) strpos($tpl, "api('password'"));
        $tail = substr($tail, (int) strpos($tail, '.catch('));

        $this->assertStringContainsString('pwClearWatchdog();', $tail, 'the trailing handler must clear the watchdog');
        $this->assertStringContainsString('pwSetBusy(false);', $tail, 'the trailing handler must release the controls');
    }
}
