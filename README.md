# IgniterCF - Cloudflare Cache Purge for TYPO3

> [!WARNING]
> This extension is work in progress and not yet production-ready. Use at your own risk.

Automatically purge Cloudflare cache when content changes in TYPO3 v12/v13.

> **[Deutsche Version / German Version](README.de.md)**

## Getting Started

### 1. Create Cloudflare API Token

1. Open the [Cloudflare Dashboard](https://dash.cloudflare.com/)
2. Go to **Profile** (top right) > **API Tokens**
3. Click **Create Token**
4. Select **Custom Token** > **Get started**
5. Configure:
   - **Token name:** `TYPO3 IgniterCF`
   - **Permissions:**
     - Zone > Cache Purge > Purge
   - **Zone Resources:**
     - Include > Specific zone > Select your zone(s)
6. Click **Continue to summary** > **Create Token**
7. Copy the token (displayed only once)

### 2. Get Zone ID

1. In Cloudflare Dashboard, select your domain
2. On the Overview page, find **Zone ID** on the right side
3. Copy this ID

### 3. Set Environment Variables

In `.env` (TYPO3 root):

```env
# Zone ID (site-specific or global):
IGNITERCF_ZONE_MAIN=your-zone-id
IGNITERCF_ZONE_ID=fallback-zone-id  # Global fallback

# API Token (site-specific or global):
IGNITERCF_TOKEN_MAIN=your-cloudflare-api-token
IGNITERCF_API_TOKEN=fallback-token  # Global fallback

# Multi-domain example:
IGNITERCF_ZONE_MAIN=abc123def456
IGNITERCF_ZONE_SHOP=xyz789ghi012
IGNITERCF_TOKEN_MAIN=token-for-main-zone
IGNITERCF_TOKEN_SHOP=token-for-shop-zone
```

**Naming convention:** Site identifier becomes uppercase, hyphens become underscores:
- `main` → `IGNITERCF_ZONE_MAIN` / `IGNITERCF_TOKEN_MAIN`
- `my-shop` → `IGNITERCF_ZONE_MY_SHOP` / `IGNITERCF_TOKEN_MY_SHOP`

### 4. Configure Site (Alternative to Environment Variables)

If not using environment variables for Zone ID, edit `config/sites/{site-identifier}/config.yaml`:

```yaml
# Add at the end of the file:
cloudflare:
  zoneId: 'your-zone-id-here'  # Optional if IGNITERCF_ZONE_* is set
  enabled: true
```

**Multi-domain example (config.yaml):**

```yaml
# config/sites/main/config.yaml
cloudflare:
  zoneId: 'abc123def456'
  enabled: true

# config/sites/shop/config.yaml
cloudflare:
  zoneId: 'xyz789ghi012'  # Different zone!
  enabled: true
```

> **Note:** Environment variables take precedence over config.yaml settings.

### 5. Extension Configuration (optional)

In TYPO3 Backend: **Settings > Extension Configuration > ignitercf**

| Setting | Default | Description |
|---------|---------|-------------|
| Enable Cloudflare Integration | Yes | Global kill switch |
| Allow purging in Development context | No | By default nothing is purged when the TYPO3 context is `Development`. Protects the live zone from local/DDEV instances that share its credentials. (`IGNITERCF_ALLOW_IN_DEVELOPMENT=1`) |
| Cloudflare API Timeout | 10 s | Max. duration of one API request (a purge runs while saving in the backend) |
| Cloudflare API Retries | 2 | Retries after HTTP 429, 5xx or network errors (exponential backoff, `Retry-After` honoured) |
| Purge on Clear All Caches | Yes | Also purge CF on "Clear all caches" |
| Auto-Purge on Content Change | Yes | Automatically purge on content changes |
| Enable Cache-Control Middleware | Yes | Prevent CF caching for BE users |
| Debug Mode | No | Verbose logging |

### 6. Clear Cache

```bash
vendor/bin/typo3 cache:flush

# Or with DDEV:
ddev typo3 cache:flush
```

### 7. Test

#### Test 1: Auto-Purge on Content Change
1. Edit a content element in the backend
2. Save
3. Check log: `var/log/typo3_*.log`
   ```bash
   grep -i cloudflare var/log/typo3_*.log | tail -5
   ```
4. Expected output: `Cloudflare cache purged`

#### Test 2: Middleware (Cache-Control Header)
```bash
# Without BE cookie (should NOT have no-store header):
curl -I https://your-domain.com/

# With BE cookie (should have no-store header):
curl -I -H "Cookie: be_typo_user=test" https://your-domain.com/
```

#### Test 3: Cache Dropdown
1. In backend, click the cache icon (top right)
2. "Clear Cloudflare Cache (All Zones)" should appear
3. Click it

#### Test 4: Context Menu
1. Right-click on a page in the page tree
2. Select "Clear Cloudflare Cache"
3. Confirm

#### Test 5: Connection Test
Test your Cloudflare configuration (token validity + zone access):

**Via CLI:**
```bash
# Test all sites:
vendor/bin/typo3 ignitercf:test:connection

# Test specific site:
vendor/bin/typo3 ignitercf:test:connection main
```

**Via Backend Module:**
1. Go to **System > IgniterCF > Configuration**
2. Click **Test** button next to a configured site
3. Results show token and zone status

---

## Troubleshooting

### Problem: "Cloudflare API Token is not configured"

**Solution:** Check environment variable:
```bash
# In DDEV:
ddev exec printenv | grep IGNITERCF

# Local:
printenv | grep IGNITERCF
```

Variable must match site identifier (uppercase, hyphens become underscores).

### Problem: Purge not working

**Check 1:** Is API token valid?
```bash
curl -X GET "https://api.cloudflare.com/client/v4/user/tokens/verify" \
  -H "Authorization: Bearer YOUR_TOKEN"
```

**Check 2:** Is Zone ID correct?
- Cloudflare Dashboard > Domain > Overview > Zone ID

**Check 3:** Check log
```bash
grep -i "cloudflare\|ignitercf" var/log/typo3_*.log
```

### Problem: Backend preview is cached

**Solution 1:** Is middleware active?
- Extension Configuration > "Enable Cache-Control Middleware" enabled

**Solution 2:** Set up Cloudflare Cache Rule:
1. Cloudflare Dashboard > Caching > Cache Rules
2. New Rule: `Cookie contains "be_typo_user"` > Cache: Bypass

### Enable Debug Mode

```php
// config/system/additional.php
$GLOBALS['TYPO3_CONF_VARS']['LOG']['Pahy']['Ignitercf']['writerConfiguration'] = [
    \TYPO3\CMS\Core\Log\LogLevel::DEBUG => [
        \TYPO3\CMS\Core\Log\Writer\FileWriter::class => [
            'logFileInfix' => 'ignitercf'
        ],
    ],
];
```

Log: `var/log/typo3_ignitercf_*.log`

---

## Configuration Overview

| What | Where | Example |
|------|-------|---------|
| Zone ID | Environment Variable | `IGNITERCF_ZONE_MAIN=abc123` |
| Zone ID (fallback) | Site config.yaml | `cloudflare.zoneId: 'abc123'` |
| API Token | Environment Variable | `IGNITERCF_TOKEN_MAIN=...` |
| Global Settings | Extension Configuration | Backend > Settings |
| Enable/disable site | Site config.yaml | `cloudflare.enabled: false` |

**Account-owned API tokens:** Cloudflare verifies them via `/accounts/{id}/tokens/verify` instead of
`/user/tokens/verify`. Set `IGNITERCF_ACCOUNT_ID` (or `cloudflare.accountId` in the site config) so the
connection test uses the right endpoint.

**Lookup Order (Zone ID & API Token):**
1. `IGNITERCF_ZONE_{SITE}` / `IGNITERCF_TOKEN_{SITE}` (site-specific)
2. `IGNITERCF_ZONE_ID` / `IGNITERCF_API_TOKEN` (global fallback)
3. Site config.yaml (legacy)

---

## Features

- Auto-purge on content changes (pages, tt_content), including hiding, deleting, moving, copying and
  restoring. Also purges the old URL after a slug change and the parent page (menus, page lists).
  Purging happens once per save, after TYPO3 flushed its own page cache.
- Exit code and messages reflect the real outcome (AJAX, CLI and Scheduler report Cloudflare errors)
- Multi-site / multi-zone support
- "Clear all caches" integration
- Cache dropdown entry
- Context menu in page tree
- CLI commands for automated purges
- Console commands that run as Scheduler tasks
- Connection test (token + zone verification)
- Backend module with statistics and configuration status
- Middleware prevents CF caching for BE users
- Batch purge (max 30 URLs per request)
- TYPO3 v12 + v13 compatible

---

## CLI Commands

IgniterCF provides console commands for cache purging via command line.

### Purge All Zones

```bash
vendor/bin/typo3 ignitercf:purge:all

# With DDEV:
ddev typo3 ignitercf:purge:all
```

### Purge Specific Zone

```bash
vendor/bin/typo3 ignitercf:purge:zone --site=main

# With DDEV:
ddev typo3 ignitercf:purge:zone --site=my-shop
```

### Purge Specific Page

```bash
# All languages:
vendor/bin/typo3 ignitercf:purge:page --page=123

# Specific language:
vendor/bin/typo3 ignitercf:purge:page --page=123 --language=1

# With DDEV:
ddev typo3 ignitercf:purge:page --page=123
```

### Purge Scheduled Publications

Pages and content elements with a start or end time change without anyone saving them. Run this command
from the Scheduler (e.g. every 5 minutes); it purges the pages whose start/end time was reached since the
previous run:

```bash
vendor/bin/typo3 ignitercf:purge:scheduled             # window = since the previous run
vendor/bin/typo3 ignitercf:purge:scheduled --dry-run   # only list the pages
vendor/bin/typo3 ignitercf:purge:scheduled --since="-1 day"
```

If a purge fails, the window is not advanced and the next run retries.

### Test Connection

Test Cloudflare API token and zone access for your sites:

```bash
# Test all configured sites:
vendor/bin/typo3 ignitercf:test:connection

# Test specific site:
vendor/bin/typo3 ignitercf:test:connection main

# With DDEV:
ddev typo3 ignitercf:test:connection
```

Output shows:
- Token validity (active/expired/invalid)
- Zone access (accessible/forbidden/not found)
- Response time

---

## Scheduler

All commands can be run from the Scheduler: **System > Scheduler > Add task > "Execute console commands (scheduler)"**,
then pick the command and fill in its options.

| Command | Options | Purpose |
|---------|---------|---------|
| `ignitercf:purge:all` | - | Purge all configured zones |
| `ignitercf:purge:zone` | `--site` | Purge one site's zone |
| `ignitercf:purge:page` | `--page`, `--language` | Purge one page (language -1/omitted = all) |
| `ignitercf:purge:scheduled` | `--since` | Purge pages whose start/end time was reached (run every 5 minutes) |
| `ignitercf:chart:generate` | `--days` | Pre-compute the dashboard/module statistics |
| `ignitercf:test:connection` | `site` | Verify token and zone, feeds the status in the module |
| `ignitercf:logs:purge` | - | Delete log entries older than `logRetentionDays` |

A failed command shows up in the Scheduler module (red task) and in the log.

### Upgrading from 1.x

Version 2.0 removed the IgniterCF-specific Scheduler tasks and the e-mail error notification
(`errorNotification*` settings). Run the upgrade wizard **IgniterCF: Convert Scheduler tasks to console
commands** (Admin Tools > Upgrade > Upgrade Wizard, or `vendor/bin/typo3 upgrade:run ignitercfMigrateSchedulerTasks`).
Existing task records keep their schedule, group and parameters.

---

## Support

For issues: Enable debug mode and check logs (`var/log/typo3_ignitercf_*.log`).

---

**Author:** Patrick Hayder  
**License:** GPL-2.0-or-later  
**Not affiliated with:** Cloudflare, Inc.
