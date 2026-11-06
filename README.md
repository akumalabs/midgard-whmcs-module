# Midgard WHMCS Module

WHMCS **server module** that provisions and manages Midgard panel services from
inside WHMCS — one product maps to one VM, billed and lifecycle-managed the WHMCS
way.

**Repository**: https://github.com/akumalabs/midgard-whmcs-module

## What it does

- **Create** — preflight (resources + IPs) → panel create → WHMCS service `Active`
- **Suspend / Unsuspend / Terminate** — mirrors panel power state
- **Change Package** — pushes new CPU / RAM / disk / bandwidth / backup limits
- **Client area** — replaces the default overview with a panel-style server card
  (specs, IPs, credentials, power controls, rebuild, console, rename)
- **Password delivery** — initial password sent once via a merge variable; never
  stored in WHMCS `service_password`
- **Cron sync** — reconciles install state, renames, and error detail every run
- **Build-completed webhook** — panel pushes `server.build.completed` so the
  password email goes out immediately instead of waiting for cron

## Repository layout

```
modules/servers/midgard/
  midgard.php              module entrypoint (lifecycle + client area)
  ajax.php                 client-area AJAX actions
  callback.php             build-completed webhook receiver
  hooks.php                AfterCronJob sync hook
  lib/                     API client, sync service, metadata store, helpers
  templates/clientarea.tpl WHMCS-native overview replacement
tests/Unit/                contract + lifecycle tests (phpunit)
.github/workflows/         release: test → build ZIP on tag
```

## Install

1. Download the release ZIP (`midgard-whmcs-module-vX.Y.Z.zip`).
2. Extract into the WHMCS root so this path exists:
   `modules/servers/midgard/midgard.php`
3. Flush WHMCS template cache (`templates_c/`) and restart php-fpm.
4. In WHMCS admin → **System Settings → Servers**:
   - **Hostname** — Midgard panel base URL (e.g. `https://panel.example.com`)
   - **Access Hash** — Midgard API token
     - admin token (plain) → all calls go to `/api/v1/admin`
     - reseller mode → prefix with `reseller|` → calls go to `/api/v1/reseller`
5. Assign module `midgard` to the target product.

## Module commands (WHMCS server-module functions)

These are the entry points WHMCS calls. Names are fixed by the WHMCS contract —
`midgard_<Name>` where `<Name>` is the WHMCS event.

| Function | Triggered by | What it does |
|---|---|---|
| `midgard_MetaData` | module load | Declares display name, API version, and the `ClientArea` capability |
| `midgard_ConfigOptions` | product settings page | Renders the product options (location, OS image, cpu, RAM, disk, bandwidth, backup/snapshot limits, default IPv4/IPv6, welcome template) |
| `midgard_TestConnection` | "Test Connection" button | Validates host + token against the panel, and registers the build-completed webhook (`POST /webhook-registration`, idempotent) |
| `midgard_registerCallbackWebhook` | internal, called by `TestConnection` / `CreateAccount` | Generates (once) the 64-hex shared secret and calls the panel's `/webhook-registration`, persisting the result in `mod_midgard_install_settings`. Idempotent — safe to re-run on every connection test |
| `midgard_AdminCustomButtonArray` | admin service page | Declares the **Refresh from Panel** button and maps it to `midgard_RefreshFromPanel` |
| `midgard_CreateAccount` | order paid / accepted | Preflight (resources + IPs) → panel `POST /servers` → stores `midgard_server_id` / `uuid` → service `Active`. On reuse it detects an existing mapping instead of creating a duplicate; a `404` clears the stale mapping and retries fresh |
| `midgard_SuspendAccount` | invoice overdue / admin suspend | Panel power-off + mark suspended. Idempotent |
| `midgard_UnsuspendAccount` | invoice paid / admin unsuspend | Panel power-on + clear suspended flag |
| `midgard_TerminateAccount` | order cancelled / admin terminate | Deletes the panel server. **404 from the panel = already gone = success** (idempotent). A real failure returns a message, never a fatal — this is the path that used to crash with `isGone()` |
| `midgard_ChangePackage` | product upgrade/downgrade | Pushes `cpu`, `memory`, `disk`, `bandwidth_limit`, `backup_limit` to the panel via `updateServerResources`. Disk shrink is refused by the panel |
| `midgard_ClientArea` | client clicks the service | Renders `templates/clientarea.tpl` and injects the initial state (specs, IPs, OS, masked password) |
| `midgard_AdminServicesTabFields` | admin opens the service | Adds the editable **Midgard Server ID** field and read-only diagnostics |
| `midgard_AdminServicesTabFieldsSave` | admin saves the tab | Blank → unbinds the service; a value → validates the server exists and the owner matches, then binds and syncs |
| `midgard_RefreshFromPanel` | **Refresh from Panel** button | Forces a full identity / network / state / metadata resync from the panel |

### Admin custom button

| Button | Calls | Use |
|---|---|---|
| **Refresh from Panel** | `midgard_RefreshFromPanel` | After a manual panel-side change, or when the client area shows stale specs/IPs. Blocked with a clear message if `midgard_server_id` is missing |

### Internal helpers

Not WHMCS callbacks — shared plumbing, listed so nobody duplicates them:

| Helper | Purpose |
|---|---|
| `midgard_client($params)` | Builds the `ApiClient` (base path from admin vs reseller token). This is also the **test seam** — lifecycle tests predefine it |
| `midgard_store()` | Returns the `MetadataStore` bound to the WHMCS DB |
| `midgard_generatePassword()` / `midgard_generateServerName()` / `midgard_generateHostname()` | Deterministic generators for credentials and identity |
| `midgard_setHostingStatus()` / `midgard_resolveHostingStatus()` | Writes and reads `tblhosting.domainstatus` safely |
| `midgard_extractServerOwnerId()` / `midgard_extractNetworkSummary()` | Normalises panel payloads |
| `midgard_clientName($params)` | Builds the panel display name from the WHMCS client (`firstname lastname`, falling back to the email local-part) |
| `midgard_preflightFailureMessage()` | Turns a preflight failure into a human message for the admin |
| `midgard_logDiagnostic()` | Structured `logModuleCall` wrapper |

## Client-area AJAX actions

`ajax.php` handles these `action` values (all gated on service ownership):

| Action | What it does |
|---|---|
| `status` | Live panel status + specs refresh |
| `power` | `start` / `stop` / `restart` / `kill` / `shutdown` |
| `rebuild` | Reinstall with a selected OS image, optional new password |
| `osimages` | Lists rebuildable OS templates |
| `credentials` | Returns the current password **on demand** (never in initial HTML) |
| `identity` | Server name / hostname + rename |
| `refresh` | Re-poll the panel and re-render the card |
| `sso` | One-click login to the panel for this server |

## Product module settings

| Setting | Meaning |
|---|---|
| `location_id` | Midgard location for new servers |
| `os_image_id` | default OS template |
| `cpu` | vCPU cores |
| `memory_gb` | RAM in GB |
| `disk_gb` | disk in GB |
| `bandwidth_tb` | monthly bandwidth allowance |
| `backup_limit` | allowed backup count |
| `snapshot_limit` | allowed snapshot count |
| `default_ipv4` | assign an IPv4 at create |
| `default_ipv6` | assign an IPv6 at create |
| `welcome_email_template` | WHMCS email template name for the password mail |

## Lifecycle behaviour

| Event | Behaviour |
|---|---|
| Preflight fail | service stays `Pending`, reason stored in `midgard_last_error` |
| Create accepted | service becomes `Active` immediately (provisioning continues async in the panel) |
| Install fails later | service stays `Active`; state tracked in module metadata and shown in client area |
| Reuse (recovery) | `Active` + `midgard_server_id` → immediate success; non-Active retry with an id → syncs instead of duplicating; 404 → stale mapping cleared, fresh create allowed |
| Terminate | idempotent — a `404` from the panel means the VM is already gone, treated as success; real errors surface as a message, never a fatal |
| Server name | always from the Midgard random-name API |

## Metadata

Stored in `mod_midgard_service_meta`:

| Key | Purpose |
|---|---|
| `midgard_user_id` | panel user bound to the service |
| `midgard_server_id` | panel server ID (numeric) |
| `midgard_server_uuid` | panel server UUID |
| `midgard_provision_state` | `installing` / `ready` / `failed` |
| `midgard_last_error` | last operational error, shown to admin |
| `midgard_password_email_sent_at` | dispatch idempotency for the one-time mail |
| `midgard_pending_password` | queued password awaiting a `ready` gate |
| `midgard_os_distro` | distro from the panel's OS image (drives User: root vs Administrator) |
| `midgard_os_name` | display OS name |
| `midgard_server_name` / `midgard_server_hostname` | identity cache |
| `midgard_vmid` | Proxmox VMID |
| `midgard_addresses` | assigned IPs (JSON) |
| `midgard_stats_json` | last stats snapshot |
| `midgard_runtime_status` | live panel status |
| `midgard_live_*` | live cpu / memory / disk / limits |

> Adding a new meta key **requires** registering it in `MetadataStore` — keys not
> registered there are silently dropped on persist. This has caused two
> production bugs; treat it as a hard rule.

## Client area

`templates/clientarea.tpl` renders a two-column card:

- **Left**: VMID, Hostname, CPU, RAM, Disk, OS
- **Right**: Location, Bandwidth, IPv4, IPv6, User, Password

Details that matter:

- **Password is never in the initial HTML.** The template ships a masked
  placeholder; the value is fetched on demand via the `credentials` AJAX action
  and cached in JS for the page lifetime. Two separate buttons — eye (toggle
  show/hide) and copy — not a single state-changing button.
- **User is derived** from `midgard_os_distro` (`windows` → `Administrator`,
  otherwise `root`). This is the provisioning source of truth, not a guest probe.
- **Rename** — pencil next to the server name. Renaming the *name* is silent;
  changing the *hostname* shows a toast: "Reboot the server for the hostname
  change to take effect inside the OS." (Cloud-init sets the hostname at build
  time only — see the panel README.)

## Build-completed webhook

`TestConnection` and `CreateAccount` register the install with the panel
(`POST /webhook-registration {url, secret}`, idempotent; the 64-hex secret and
registered flag live in `mod_midgard_install_settings`). The panel then pushes
`server.build.completed` to `callback.php`:

- `X-Midgard-Signature: sha256=hmac_sha256(timestamp . "." . rawBody, secret)`,
  verified with `hash_equals` and a ±300s window (401 otherwise)
- `data.server_id` maps to meta `midgard_server_id`; a shared panel server may
  back several services, so all candidates are processed
- The same live gate as the cron flush worker
  (`SyncService::credentialsEmailGate`) must report `ready` before the email goes
  out, via the same `PasswordMailer::sendOneTime` path
- Always JSON: `200 {status: sent|already_sent|not_ready|no_service}`;
  401 bad signature/stale timestamp; 500 internal

The `AfterCronJob` flush worker stays fully operational as the delivery safety net
— the webhook only makes delivery faster.

## Email merge variable

```
{$midgard_server_password}
```

Sent once via WHMCS `SendEmail`. Dispatch is idempotent on
`service_id + server_uuid`, so concurrency cannot double-send.

## Admin rebind

- **Admin Services** tab exposes an editable `Midgard Server ID`.
- Blank → unbinds the service from its panel server.
- Value → validates the server exists and the owner matches `midgard_user_id`,
  then binds and syncs metadata.
- **Refresh from Panel** forces an identity/network/state sync.

## Development

```bash
composer install
composer test          # phpunit — full suite
```

Tests live in `tests/Unit/` and run without a WHMCS install: a function shim
provides `logModuleCall`, `Capsule` runs against SQLite in memory, and lifecycle
tests predefine the `midgard_client()` seam in a separate process.

Notable guards:

- `StaticCallSiteGuardTest` — parses every `X::method()` call in the entry files
  and fails if the method does not exist on `X`. Born from a live incident where
  `MidgardApiException::isGone()` (a method that only exists on `ApiClient`)
  fatalled every Terminate.
- `TerminateLifecycleTest` — runs the real `midgard_TerminateAccount()` against a
  stub client, proving 404 → success, 500/timeout → failure message.

## Release

- Tag format `vX.Y.Z`; pushing a tag triggers the release workflow
- Workflow runs the full test suite **before** building, so a red suite can never
  produce a ZIP
- Output: `midgard-whmcs-module-vX.Y.Z.zip` (contains only
  `modules/servers/midgard/` — no tests, no `.git`)

## Troubleshooting

| Symptom | Cause / fix |
|---|---|
| `TestConnection` fails | wrong host or token in the WHMCS server record |
| `CreateAccount` preflight message | node lacks resources or IPs — check the panel |
| "Manual Terminate Required" | the panel rejected the delete; the message now shows the real cause |
| No SSO button | meta `midgard_server_uuid` missing — run Refresh from Panel |
| Password row empty | `credentials` AJAX failed; check the panel's `/password` endpoint and the token's scope |
| User shows `root` on Windows | `midgard_os_distro` not hydrated — Refresh from Panel |

## License

Copyright (c) 2026 Akuma Labs. All rights reserved.
Proprietary and confidential.
