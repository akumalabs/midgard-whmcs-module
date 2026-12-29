# Changelog

## 2026-12-29 - decrypt the Server Access Hash before using it

WHMCS stores the Server Access Hash and Password columns encrypted at rest and
hands them to module entry points already decrypted. The module also reads
`tblservers` directly to build params for the panel (the credentials-email cron,
`ReconcileEngine`, `ajax.php`, `CallbackHandler`) - there the column holds the
CIPHERTEXT, so the panel received a Bearer token that could never authenticate.

Symptom: from one moment to the next every direct-query path answered `401
Unauthenticated.` (credentials email queue stopped draining, client-area power /
password / reset actions failed) while `CreateAccount`, `Suspend`, `Terminate`
and the client-area page render kept returning 200 - a split that reads like a
panel fault and is not. The trigger is a WHMCS upgrade that started encrypting
the Access Hash field on save.

`Config::resolveRawToken()` now decrypts the value when it is not already a
Sanctum token (`<id>|<40 base62>`, optionally `reseller|`-prefixed). Detection is
by shape, so a plaintext token is never passed through `decrypt()`, and a value
that `decrypt()` cannot open is passed through unchanged rather than emptied -
"token is not configured" would be a worse failure than the panel's own 401.

Files: `lib/Config.php`. Test: `tests/Unit/ConfigTokenDecryptionTest.php`
(8 contracts, mutation-checked). Suite 196/196.

## 2026-12-10 - client-area Reset Password

Adds password reset to the WHMCS client area, using the same admin endpoint as
the panel's Settings tab (`POST /api/v1/admin/servers/{id}/reset-password`) so
the two surfaces cannot diverge.

- New "Reset" control beside the password reveal/copy cluster, opening a modal
  with New Password + Confirm Password and the panel's exact rule
  (8-16 chars, uppercase, lowercase, number, symbol).
- The panel chooses guest agent (immediate) or cloud-init (reboot required); the
  success toast reflects the panel's own `reboot_required` instead of always
  claiming the change is instant.
- Panel refusals are surfaced verbatim: SSH keys assigned, suspended server.
- The reveal row is cleared after a change so it never keeps showing the old
  password.
- Passwords are redacted from `logModuleCall`.

Files: `lib/ApiClient.php` (`resetServerPassword`), `ajax.php` (`case
'password'`), `templates/clientarea.tpl`. Test:
`tests/Unit/ClientAreaPasswordResetContractTest.php` (11 contracts).



## Unreleased

- **Feature: token-info capability discovery (reseller Fase B) — plain reseller tokens now just work.** `TestConnection` runs a connection bootstrap: `GET /api/v1/token-info` (a neutral endpoint any valid token can reach, shipped with panel `e0b36ae`) reports the token's `type`, `base_path` and `dormant` flag; the normalized answer is cached install-wide (`mod_midgard_install_settings`, key `connection_token_info`) and every `ApiClient` construction site (`midgard_client`, `SyncService`, `CallbackRegistrar`) resolves its base path through `TokenInfoStore::resolveBasePath()` — explicit `reseller|` prefix wins, then the cached discovery, then the legacy admin default. A fresh install without a cached answer behaves byte-for-byte as before; an older panel (no token-info endpoint) is swallowed and keeps legacy behaviour. Discovery runs BEFORE the connectivity probe — an unprefixed reseller token must already use the reseller surface when the probe fires, or it would 403 against /admin first. A DORMANT token caches the RESELLER path so later calls surface the actionable `403 dormant_token` instead of a generic admin-surface denial. +10 tests (116/116).

- **Fix: build-completed webhook 500 + http callback registration (production hotfix 2026-09-16).** Three stacked issues surfaced by the first live webhook order: (1) the callback classes (`CallbackRegistrar`/`CallbackRequestVerifier`/`CallbackHandler`) were missing from `midgard.php`'s eager require block — registration worked (lazy require in the TestConnection/CreateAccount path) but `callback.php` died with `Class "CallbackRegistrar" not found` → catch-all 500 on every panel push; the classes now load eagerly in `midgard.php` AND belt-and-suspenders in `callback.php` itself. (2) The registered callback URL honored the http:// System URL — behind Cloudflare the push was trapped in a 301 (after the followed redirect the signed POST degrades to a GET the endpoint can never verify); `callbackUrl()` now forces https, mirroring Config's rejection of plaintext panel URLs. (3) The "registered" flag stored a timestamp, so a bad/stale URL would never be re-sent; the flag now stores the registered URL and any mismatch re-registers with the SAME secret (the panel upserts per token) — self-healing for the production http:// row. +3 tests (106/106).

- **Feature: reseller connection mode + build-completed webhook (contract f2-c2).** A server Access Hash of `reseller|<token>` now selects the panel's scoped reseller surface: `Config::mode()`/`Config::basePath()` expose the mode, and every request goes to `/api/v1/reseller` instead of `/api/v1/admin` (`ApiClient` takes the base path in its constructor — default `/api/v1/admin`, so a hash WITHOUT the prefix behaves byte-for-byte as before). The reseller mode sends no extra headers (Authorization bearer only) so the panel's `api.ip.allowlist` for admin never interferes. Build-completed push (`C2`): `CallbackRegistrar` (new lib) registers the install once — 64-hex secret persisted to the new `mod_midgard_install_settings` KV table (created lazily in `MetadataStore::ensureSchema()`) BEFORE the HTTP call, flag written only on success; called from `TestConnection` and the start of `CreateAccount`, failures logged only (never block provisioning). The panel POSTs `{event: "server.build.completed", data: {...}}` signed with `X-Midgard-Signature: sha256=hmac(timestamp . "." . rawBody)` to the new `modules/servers/midgard/callback.php`, which verifies via `CallbackRequestVerifier` (pure, unit-testable — `hash_equals` + ±300s window, 401 on failure), maps `data.server_id` → all candidate services (shared panels), re-runs the same `SyncService::credentialsEmailGate` as the cron worker, and delivers via the same `PasswordMailer::sendOneTime` async path — 200 `{status: sent|already_sent|not_ready|no_service}`; 4xx/5xx only for auth (401) or internal (500) errors. The AfterCronJob flush worker remains fully intact as the delivery safety net. +37 tests (103/103).

- **Fix: terminated services left an orphan pending dispatch row that deferred `provision_state_unknown` forever.** `MetadataStore::clear()` (terminate + reuse-path 404 reset) now also deletes the service's PENDING credentials-email dispatch (sent rows are kept as audit trail / re-arm basis). Prod fingerprint: service 159 — meta row gone, dispatch row still pending, gate unable to resolve a server id. Plus hygiene: `finalizePasswordDispatch()` now clears `last_error` on success, so sent rows no longer display stale pre-gate errors (160 showed an old `gate_error` despite being sent). +2 sqlite regression tests (66/66).
- **Fix: email gate deferred forever — panel post-build status is `running` (FinalizeVmStepJob), and the real prod blocker was a mixed-file deploy.** Two stacked issues: (1) The gate's status mapper initially recognized only `running`/`stopped` as ready; the enum also has `install_failed`/`suspended`/`deleting` (and a never-written `installed` case) — mapper now maps running/stopped/installed → ready and defers explicitly on the rest. Correction: the build chain's FinalizeVmStepJob sets `status = 'running'` on success, so `running` IS the post-build value; `installed` is defensive only. (2) Prod log `cronPasswordEmailFlush: gate_error: Call to undefined method SyncService::credentialsEmailGate()` = NEW hooks.php + OLD lib/SyncService.php on the server (partial extract or stale opcache) — zip audited complete; fix is full re-extract + php-fpm/opcache restart. +4 mapper regression tests (64/64).
- **Feature: credentials email is now gated on server readiness (mail-after-build, mirrors VirtFusion).** The AfterCronJob flush worker resolves the server's live provision state from the panel (`GET /servers/{id}` → `ProvisionStateMapper`) before every send attempt: only a `ready` server mails; `installing`/unknown/panel-unreachable defers to the next cron tick WITHOUT burning a queue attempt (`last_error` carries the `waiting: ...` reason); `failed` never mails. Decision core is isolated in `ProvisionGate` (fail-closed on unknown states) with unit tests. Note: the pre-gate behavior (mail as soon as meta exists) never shipped to prod — the gate lands in the same release as the async fast path.
- **Perf: provisioning create is now fully async from WHMCS's perspective.** The panel already provisions in a background job and returns the formatted server (addresses included) in its 201; the module no longer spends 3+ extra API round-trips after create (ensure-IPv4 → ensure-IPv6 → normalize → consolidated sync). Module meta is hydrated locally from the 201 payload (`SyncService::hydrateFromServerData()`), and the legacy sequential chain only runs as a genuine fallback (no pre-resolved address_ids AND the required IPv4 missing from the payload). Typical create now closes in ~1-2 API round-trips instead of 5+.
- Same-session safety: capacity problems still surface synchronously — preflight (422 `preflight_failed` → service back to Pending) and address resolution both run BEFORE create, so a full node / exhausted IP pool still errors immediately in WHMCS, never a fake success.

- **Fix: one-time credentials email never sent (queue silently lost the password).** `MetadataStore::upsert()` had no `midgard_pending_password` column in its schema, in `get()`, or in its write payload — so `PasswordMailer::queue()` sealed the password into the meta array and the blob was silently dropped on write. The cron worker then found nothing to unseal, returned silently, and burned all 5 queue attempts with `last_error` never recorded (prod incident 2026-09-14, services 155/156/157). The column now exists end-to-end (create + additive migration + get + upsert) and regression tests prove the sealed blob survives read-modify-write cycles. Both silent-return paths in `sendOneTime()` (async, dispatch-hash owned) now throw so failures are visible in `last_error` + WHMCS Module Logs.
- **Fix: password generator could leak ambiguous characters.** The class-guarantee guards drew digits via `random_int(0,9)` (can inject `0`/`1`) and letters via `chr()` (can inject `I`/`O`/`l`) — bypassing the ambiguity-free alphabet that deliberately excludes them. Guards now draw from the same ambiguity-free classes.

- **Fix: credentials email could be silently stranded forever.** `claimPasswordDispatch()` returned null on a duplicate dispatch key — if a claim row survived from an interrupted attempt (e.g. a 504'd create), every later `queue()` call aborted without sealing the password or marking the row queued, so the cron worker skipped it indefinitely. Duplicate claims now recycle the row: previously-sent rows re-arm for a new email, stuck (claimed-never-queued) rows re-arm with attempts/errors reset, and already-queued unsent rows keep worker state. Covered by real-sqlite lifecycle tests.
- Diagnostic log entry `passwordEmailQueued` written when a dispatch is queued (visible in WHMCS Module Logs).

- **Password generator: first character is now always alphanumeric.** The password is embedded by PVE into cloud-init user-data YAML; a leading YAML indicator (`@`, `|`, `>`, `` ` ``, …) could break cloudbase-init's parse (UserDataPlugin ScannerError) and the VM booted with no working password. Guard replacements also never touch position 0 anymore. Panel-side: new `App\Rules\CloudInitSafePassword` validation (matching fix for client-entered create/reinstall passwords).
- **Async credentials email (fix WHMCS-side 504):** `CreateAccount` no longer sends the one-time password email synchronously. `PasswordMailer::queue()` seals the password into service metadata (WHMCS `encrypt()` when available, reversible base64 fallback) and marks the dispatch row queued; the WHMCS cron worker (`AfterCronJob` → `midgard_cronFlushQueuedPasswordEmails`) delivers it with retry (attempt cap 5, `last_error` recorded per row). A slow SMTP server can no longer push provisioning past the PHP-FPM limit, and a failed send can no longer return an error AFTER the server was created (old path set the service back to Pending post-create). Queue failure itself is non-fatal: service still activates, warning recorded in `midgard_last_error`.
- MetadataStore: additive lazy migration for `mod_midgard_email_dispatch` (`queued_at`, `queue_attempts`, `last_error`) + queue accessors (`queuePasswordDispatch`, `pendingPasswordDispatches`, `pendingDispatchForService`, …).
- `PasswordMailer::sendOneTime()` gains an optional `$dispatchHash` param: cron borrows the queued row (kept on failure for retry), sync callers keep the old claim/release behavior. Sealed password is wiped from metadata after successful delivery.
- Cron email flush resolves the WHMCS client id from `tblhosting.userid` (meta `midgard_user_id` is the PANEL user id — never valid as a localAPI userid).
- Switched create flow to recovery-only reuse semantics (`Active + server_id` short-circuit, non-Active reuse sync path, 404 stale mapping self-heal).
- Removed WHMCS post-create IPv4 verification gate for fresh creates; strict IPv4 remains preflight/create responsibility.
- Added admin bind/unbind workflow for `midgard_server_id` via `AdminServicesTabFieldsSave` with existence/owner validation.
- Added admin custom action `Refresh from Panel` for explicit metadata sync.
- Expanded operator README with rebind workflow and updated provisioning behavior notes.

## v0.1.0

- Bootstrap WHMCS server module structure (`midgard`)
- Added create/suspend/unsuspend/terminate/change-package actions
- Added preflight-first create flow with random-name enforced
- Added one-time password email dispatch using `{$midgard_server_password}`
- Added operational provisioning state sync and client-area status/spec/SSO blocks
- Added release workflow to build installable ZIP artifacts on tags
