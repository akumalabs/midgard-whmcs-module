<?php

declare(strict_types=1);

namespace MidgardWhmcs\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Static call-site guard (audit checklist #13 sibling).
 *
 * Born from the live incident 2026-10-24: `midgard_TerminateAccount()` called
 * `MidgardApiException::isGone($e)` while `isGone()` is a static method on
 * `ApiClient`. Every Terminate that reached the catch block fatalled with
 * "Call to undefined method MidgardApiException::isGone()" → WHMCS surfaced
 * "Manual Terminate Required" and NO service could ever be terminated.
 *
 * Why the existing suite missed it: `TerminateIdempotencyTest` only tested the
 * pure helper `ApiClient::isGone()` directly. A wrong CLASS name at the call
 * site is invisible to that - PHP resolves static calls at runtime, so the
 * call site is never exercised by a unit test (ApiClient is `final`, so it
 * cannot be subclassed into a fake either).
 *
 * This test reads the real entry files and proves every `X::method(` static
 * call resolves to a method that actually exists on X. It is deliberately
 * textual + reflection-based: it needs no WHMCS boot, no HTTP, and no
 * database - and it fails loudly the moment a class name is mistyped.
 */
final class StaticCallSiteGuardTest extends TestCase
{
    private const MODULE_DIR = __DIR__ . '/../../modules/servers/midgard';

    /** Entry files that ship to prod and run outside the test harness. */
    private const ENTRY_FILES = ['midgard.php', 'ajax.php', 'hooks.php', 'callback.php'];

    public function test_every_static_call_in_entry_files_resolves_to_a_real_method(): void
    {
        $violations = [];
        $classMap = $this->buildClassMap();

        foreach (self::ENTRY_FILES as $file) {
            $path = self::MODULE_DIR . '/' . $file;
            if (! is_file($path)) {
                continue;
            }

            $source = (string) file_get_contents($path);
            $imports = $this->parseUseStatements($source);

            // ClassName::method(  - skip $var::, self::, static::, parent::
            if (! preg_match_all('/(?<![\$>:\w])([A-Z][A-Za-z0-9_\\\\]*)::([a-zA-Z_][a-zA-Z0-9_]*)\s*\(/', $source, $m, PREG_SET_ORDER)) {
                continue;
            }

            foreach ($m as $hit) {
                [$whole, $class, $method] = $hit;

                if (in_array($class, ['self', 'static', 'parent'], true)) {
                    continue;
                }

                $fqcn = $this->resolveClass($class, $imports, $classMap);
                if ($fqcn === null) {
                    continue;
                }

                // Multi-class files (ApiClient.php ships MidgardApiException
                // too) are invisible to PSR-4, so the map is authoritative and
                // we load the declaring file ourselves. This is exactly the
                // blind spot that let the 2026-10-24 Terminate bug ship.
                if (! class_exists($fqcn, false) && isset($classMap[$fqcn])) {
                    require_once $classMap[$fqcn];
                }

                if (! class_exists($fqcn, false)) {
                    continue;
                }

                if (! method_exists($fqcn, $method)) {
                    $violations[] = sprintf(
                        '%s: %s::%s() - method does not exist on %s',
                        $file,
                        $class,
                        $method,
                        $fqcn
                    );
                }
            }
        }

        $this->assertSame(
            [],
            $violations,
            "Static call sites referencing nonexistent methods (these fatal at runtime, never in unit tests):\n  - "
            . implode("\n  - ", $violations)
        );
    }

    /**
     * The exact line from the incident, pinned so a regression is unambiguous
     * even if the generic guard above is ever loosened.
     */
    public function test_terminate_uses_api_client_is_gone_not_the_exception_class(): void
    {
        $source = (string) file_get_contents(self::MODULE_DIR . '/midgard.php');

        $this->assertStringContainsString(
            'ApiClient::isGone(',
            $source,
            'Terminate idempotency must call ApiClient::isGone()'
        );
        $this->assertStringNotContainsString(
            'MidgardApiException::isGone(',
            $source,
            'MidgardApiException has no isGone() - calling it fatals every Terminate'
        );
    }

    /**
     * @return array<string, string> alias (lowercase) => fully-qualified class
     */
    private function parseUseStatements(string $source): array
    {
        $imports = [];
        if (preg_match_all('/^use\s+([A-Za-z0-9_\\\\]+)(?:\s+as\s+([A-Za-z0-9_]+))?\s*;/m', $source, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                $fqcn = $hit[1];
                $alias = isset($hit[2]) && $hit[2] !== ''
                    ? $hit[2]
                    : substr($fqcn, (int) strrpos($fqcn, '\\') + 1);
                $imports[strtolower($alias)] = $fqcn;
            }
        }

        return $imports;
    }

    /**
     * @param array<string, string> $imports
     * @param array<string, string> $classMap fqcn => declaring file
     */
    private function resolveClass(string $class, array $imports, array $classMap = []): ?string
    {
        $lower = strtolower($class);

        // Unqualified: an imported alias, else the module namespace.
        if (! str_contains($class, '\\')) {
            if (isset($imports[$lower])) {
                return $imports[$lower];
            }

            $moduleNs = 'MidgardWhmcs\\' . $class;
            if (isset($classMap[$moduleNs])) {
                return $moduleNs;
            }

            return isset($classMap[$class]) ? $class : null;
        }

        // Qualified: try as-is, then under the module namespace.
        if (isset($classMap[$class])) {
            return $class;
        }
        $scoped = 'MidgardWhmcs\\' . ltrim($class, '\\');

        return isset($classMap[$scoped]) ? $scoped : null;
    }

    /**
     * Map every class the module declares (in lib/ and the entry files) to the
     * file that declares it. PSR-4 only resolves one-class-per-file, so a
     * second class in the same file (MidgardApiException lives inside
     * ApiClient.php) is otherwise invisible - the exact blind spot that hid
     * the 2026-10-24 Terminate bug.
     *
     * @return array<string, string>
     */
    private function buildClassMap(): array
    {
        $map = [];
        $files = array_merge(
            glob(self::MODULE_DIR . '/lib/*.php') ?: [],
            array_map(static fn (string $f): string => self::MODULE_DIR . '/' . $f, self::ENTRY_FILES)
        );

        foreach ($files as $file) {
            if (! is_file($file)) {
                continue;
            }
            $source = (string) file_get_contents($file);
            $namespace = '';
            if (preg_match('/^namespace\s+([A-Za-z0-9_\\\\]+)\s*;/m', $source, $nsHit)) {
                $namespace = $nsHit[1];
            }
            if (preg_match_all('/^(?:final\s+|abstract\s+)?(?:class|interface|trait)\s+([A-Za-z_][A-Za-z0-9_]*)/m', $source, $m, PREG_SET_ORDER)) {
                foreach ($m as $hit) {
                    $fqcn = $namespace !== '' ? $namespace . '\\' . $hit[1] : $hit[1];
                    $map[$fqcn] = $file;
                }
            }
        }

        return $map;
    }
}
