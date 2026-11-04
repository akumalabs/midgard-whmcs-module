<?php

declare(strict_types=1);

namespace MidgardWhmcs\Tests\Unit;

use Illuminate\Database\Capsule\Manager as Capsule;
use MidgardWhmcs\MetadataStore;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Terminate lifecycle contract — exercises the REAL midgard_TerminateAccount()
 * function, not just the pure helper.
 *
 * Born from the 2026-10-24 live incident: the catch block called
 * `MidgardApiException::isGone()` (a method that only exists on ApiClient),
 * so EVERY Terminate that reached the catch fatalled with "Call to undefined
 * method" and WHMCS reported "Manual Terminate Required" for every service.
 * The previous test only covered `ApiClient::isGone()` directly and could
 * never see a wrong class name at the call site.
 *
 * Seam: `midgard_client()` is defined inside `if (!function_exists(...))` in
 * midgard.php, so defining our stub BEFORE the require makes the module's own
 * definition a no-op. That only works in a FRESH process — another test in the
 * same run (IncludeGraphTest) may already have loaded midgard.php and installed
 * the real client first. Hence RunInSeparateProcess on every test.
 */
final class TerminateLifecycleTest extends TestCase
{
    private const MODULE_DIR = __DIR__ . '/../../modules/servers/midgard';

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_terminate_treats_404_as_success(): void
    {
        $this->bootModule(static function (): void {
            throw new \MidgardWhmcs\MidgardApiException('Not found', 404);
        });
        $this->seedService(12345, 900);

        $result = midgard_TerminateAccount(['serviceid' => 12345]);

        $this->assertSame('success', $result, '404 must be treated as already-destroyed');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_terminate_reports_real_errors_without_fatal(): void
    {
        $this->bootModule(static function (): void {
            throw new \MidgardWhmcs\MidgardApiException('Panel exploded', 500);
        });
        $this->seedService(12346, 901);

        $result = midgard_TerminateAccount(['serviceid' => 12346]);

        $this->assertStringStartsWith('Terminate failed:', $result);
        $this->assertStringContainsString('Panel exploded', $result);
    }

    /**
     * A transport timeout (code 0) is NOT "gone" — the destroy may or may not
     * have happened, so the operator must retry. Reporting success would
     * silently orphan a live VM.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_terminate_treats_timeout_as_failure(): void
    {
        $this->bootModule(static function (): void {
            throw new \MidgardWhmcs\MidgardApiException('HTTP request failed: Operation timed out', 0);
        });
        $this->seedService(12347, 902);

        $result = midgard_TerminateAccount(['serviceid' => 12347]);

        $this->assertStringStartsWith('Terminate failed:', $result);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_terminate_succeeds_on_clean_call(): void
    {
        $this->bootModule(static function (): void {
            // default: panel accepts the destroy
        });
        $this->seedService(12348, 903);

        $result = midgard_TerminateAccount(['serviceid' => 12348]);

        $this->assertSame('success', $result);
        $this->assertSame(
            [903],
            $GLOBALS['__TEST_TERMINATED'],
            'terminateServer must be called with the panel server id'
        );
    }

    /**
     * No panel binding (meta cleared / never provisioned) → nothing to call,
     * still a clean success (idempotent terminate).
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_terminate_without_panel_binding_succeeds_without_api_call(): void
    {
        $this->bootModule(static function (): void {
            throw new \RuntimeException('must not be called');
        });

        $result = midgard_TerminateAccount(['serviceid' => 12349]);

        $this->assertSame('success', $result);
        $this->assertSame([], $GLOBALS['__TEST_TERMINATED']);
    }

    /**
     * Boot a fresh module process: define the client seam first, then require
     * midgard.php (its function_exists guard makes our stub authoritative),
     * then wire an in-memory DB.
     *
     * @param callable(): void $onTerminate
     */
    private function bootModule(callable $onTerminate): void
    {
        if (! defined('WHMCS')) {
            define('WHMCS', 'unit-test');
        }

        $GLOBALS['__TEST_TERMINATE_BEHAVIOUR'] = $onTerminate;
        $GLOBALS['__TEST_TERMINATED'] = [];

        if (! function_exists('midgard_client')) {
            eval('
                function midgard_client(array $params) {
                    return new \MidgardWhmcs\Tests\Unit\FakeTerminateClient();
                }
            ');
        }

        require_once self::MODULE_DIR . '/midgard.php';

        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        $ref = new \ReflectionProperty(MetadataStore::class, 'schemaReady');
        $ref->setAccessible(true);
        $ref->setValue(null, false);

        // Terminate calls SyncService::resetHostingNetwork() which updates
        // tblhosting — the real WHMCS table. Provide the minimal shape.
        Capsule::schema()->create('tblhosting', static function ($table): void {
            $table->increments('id');
            $table->string('dedicatedip')->nullable();
            $table->text('assignedips')->nullable();
        });
    }

    private function seedService(int $serviceId, int $panelServerId): void
    {
        midgard_store()->upsert($serviceId, [
            'midgard_server_id' => $panelServerId,
            'midgard_provision_state' => 'ready',
        ]);
    }
}

if (! class_exists(FakeTerminateClient::class, false)) {
    /**
     * Minimal stand-in for ApiClient. Only the methods the Terminate path
     * touches exist; a missing method here means the lifecycle grew a new
     * dependency the test must model.
     */
    final class FakeTerminateClient
    {
        public function terminateServer(int $serverId): array
        {
            $GLOBALS['__TEST_TERMINATED'][] = $serverId;
            ($GLOBALS['__TEST_TERMINATE_BEHAVIOUR'])();

            return ['message' => 'Server deleted'];
        }
    }
}
