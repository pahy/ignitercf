# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.0.0] - 2026-12-02

### Removed (breaking)
- **The IgniterCF Scheduler task classes** (`PurgeAllTask`, `PurgeZoneTask`, `PurgePageTask`,
  `PurgeOldLogsTask`, `GenerateChartDataTask`, `TestConnectionTask`) and their additional-field providers.
  Use the console commands through "Execute console commands" instead. The upgrade wizard
  `ignitercfMigrateSchedulerTasks` converts existing task records and keeps schedule, group and parameters.
- **E-mail error notification** and the settings `errorNotificationEmails`, `errorNotificationSenderEmail`,
  `errorNotificationSenderName` (and their `IGNITERCF_ERROR_NOTIFICATION_*` variables). A failed command
  shows up in the Scheduler module and in the log.

### Added
- `ignitercf:logs:purge` (replaces `PurgeOldLogsTask`).
- Upgrade wizard `ignitercfMigrateSchedulerTasks`, with functional tests.

### Changed
- EXT:install is a requirement (upgrade wizard). EXT:scheduler is only needed to schedule the commands.

## [1.5.1] - 2026-12-02

### Fixed
- **The container build failed in projects without EXT:dashboard or EXT:scheduler**, because the dashboard
  widgets and Scheduler tasks were registered unconditionally. They are now registered in
  `Configuration/Services.php` only when the package is installed (both are listed under `suggest`).
- Commands and tasks report the real reason when purging is off (Development guard vs. global switch).
- No more silent `catch` blocks: broken extension configuration, invalid chart cache or log timestamps
  and an unknown extension version are logged.
- The site status in the backend module showed the first 8 characters of the API token; it is fully masked.

### Changed
- `BackendController` (553 lines) is split into `ModuleStatusService`, `LogEntryPresenter` and
  `ModuleUserSettings`. Module labels now follow the backend user's language.
- Cloudflare API messages (token/zone check) are translatable; all 9 language files contain the
  new labels.

### Internal
- Scheduler tasks fetch services with `GeneralUtility::makeInstance()` instead of the `@internal`
  `GeneralUtility::getContainer()`; `Services.yaml` is grouped by reason and no longer overrides core's `SiteFinder`.

### Added
- Functional tests (SQLite) for the DataHandler hooks and the scheduled-publication query, GitHub
  Actions workflow (PHP 8.2-8.4, TYPO3 12.4 and 13.4).

## [1.5.0] - 2026-12-02

### Safety
- **Nothing is purged in the TYPO3 `Development` context anymore** unless `allowInDevelopment`
  (`IGNITERCF_ALLOW_IN_DEVELOPMENT=1`) is set. Before, a local/DDEV instance that shared the live
  credentials purged the production zone on every save and on "Clear all caches".
- No part of the API token is shown in diagnostics anymore (previously the first 8 characters).

### Fixed
- AJAX endpoints (context menu, cache dropdown), `ignitercf:purge:all`, `ignitercf:purge:page`, the
  Scheduler tasks and the "Clear all caches" hook reported success even when Cloudflare rejected the
  purge or nothing was purged. They now report the real result (HTTP 502 / exit code 1 / failed task).
- Stale pages stayed in Cloudflare after hiding, deleting, moving or copying pages or content, after a
  slug change (old URL) and after changing a page title (menus of the parent page).
- The purge ran before TYPO3 flushed its own page cache, so Cloudflare could re-fetch the old page.
  Purging now happens once at the end of a DataHandler run, after the page cache was flushed.
- 403/404 responses of the zone check were unreachable because Guzzle threw on HTTP errors; they now
  produce the intended "forbidden" / "not found" results.
- The middleware also prevents caching for frontend user sessions (`fe_typo_user`).
- Log cleanup could lose entries written during the rewrite; it now holds a lock. Statistics and the
  log table no longer load the whole log file into memory.

### Added
- `ignitercf:purge:scheduled` for pages whose start/end time was reached (run from the Scheduler).
- Settings `httpTimeout` (default 10 s) and `httpRetries` (default 2) with backoff for HTTP 429/5xx
  and network errors.
- `IGNITERCF_ACCOUNT_ID` / `cloudflare.accountId` to verify account-owned API tokens.
- Backend messages are translatable (English default, German included).
- PHPUnit unit tests (`composer install && vendor/bin/phpunit -c Build/UnitTests.xml`).

### Notes
- Purging also covers the parent page of changed pages (menus, lists). This can mean a few more URLs
  per save than before.
- Page trees that are deleted or moved purge at most 200 pages; larger trees are logged as a warning.

## [1.4.1] - 2026-01-22

### 🔧 Bug Fix - Cloudflare API Integration Improvements

#### API Token Configuration Validation
- **Issue:** Missing validation for API token configuration with multi-site setups
- **Fix:** Enhanced environment variable lookup order for site-specific tokens
- **Documentation:** Updated configuration guide with multi-domain examples
- **Testing:** All CLI commands tested with multiple sites

## [1.4.0] - 2026-01-10

### ✨ Features - CLI Commands and Scheduler Tasks

#### New Console Commands
- `ignitercf:purge:all` - Purge all configured zones
- `ignitercf:purge:zone` - Purge specific zone by site identifier
- `ignitercf:purge:page` - Purge specific page by UID

#### Scheduler Task Integration
- Three scheduler tasks for automated or scheduled purges
- Support for frequency-based execution (hourly, daily, weekly)
- Task configuration via TYPO3 scheduler module

#### Testing Command
- `ignitercf:test:connection` - Verify Cloudflare token and zone access
- Output shows token validity and zone accessibility
- Helpful for troubleshooting configuration issues

## [1.3.0] - 2026-01-05

### ✨ Features - Backend Module

#### Configuration Module
- **System > IgniterCF > Configuration** module added
- Shows all configured sites and their status
- Test button for each site to verify connectivity
- Display of required environment variables
- Visual indicators for successful/failed configuration

#### Dashboard
- Statistics dashboard for cache purge history
- Last 7 days purge count by zone
- Recent 20 log entries display
- Performance metrics and success rate

## [1.2.0] - 2025-12-15

### ✨ Features - Multi-Site Support Enhancement

#### Multi-Zone Configuration
- Support for multiple Cloudflare zones per TYPO3 installation
- Site-specific API tokens via environment variables
- Lookup order: Site-specific → Global fallback → Config.yaml
- Each site can have independent zone and token configuration

#### Environment Variables
- `IGNITERCF_ZONE_{SITE}` - Site-specific zone ID
- `IGNITERCF_TOKEN_{SITE}` - Site-specific API token
- `IGNITERCF_ZONE_ID` - Global fallback zone ID
- `IGNITERCF_API_TOKEN` - Global fallback API token

## [1.1.0] - 2025-12-01

### ✨ Features - Cache Control Middleware

#### Middleware Implementation
- Prevent Cloudflare from caching backend user pages
- Adds `Cache-Control: no-store` header for backend cookie presence
- Compatible with TYPO3 PSR-15 middleware stack
- Configurable via extension settings

### 🔧 Bug Fix - Context Menu Integration
- Fixed page tree context menu item rendering
- "Clear Cloudflare Cache" now appears reliably on right-click
- Works with all page tree actions

## [1.0.0] - 2025-11-15

### ✨ Initial Release

#### Core Features
- Auto-purge on page save
- Auto-purge on content element changes
- Integration with "Clear All Caches" backend action
- Cache dropdown entry for manual purge
- TYPO3 v12 & v13 support
- Batch purging (max 30 URLs per request)
- Error logging and debug mode

#### Cloudflare Integration
- API v4 communication
- Zone-based configuration
- Token-based authentication
- Multi-domain support ready

#### Configuration
- Extension settings in backend
- Environment variable support
- Site-specific configuration (config.yaml)

---

## Installation & Setup

See [README.md](README.md) for detailed installation and configuration instructions.

## License

GPL-2.0 or later - See LICENSE file

## Contributors

- Patrick Hayder (Author)
