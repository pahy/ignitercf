# IgniterCF - Cloudflare Cache Purge für TYPO3

> [!WARNING]
> Diese Extension ist Work in Progress und noch nicht produktionsreif. Nutzung auf eigene Gefahr.

Automatisches Purgen des Cloudflare-Caches bei Content-Änderungen in TYPO3 v12/v13.

> **[English Version](README.md)**

## Inbetriebnahme

### 1. Cloudflare API-Token erstellen

1. Öffne das [Cloudflare Dashboard](https://dash.cloudflare.com/)
2. Gehe zu **Profil** (oben rechts) → **API Tokens**
3. Klicke **Create Token**
4. Wähle **Custom Token** → **Get started**
5. Konfiguriere:
   - **Token name:** `TYPO3 IgniterCF`
   - **Permissions:**
     - Zone → Cache Purge → Purge
   - **Zone Resources:**
     - Include → Specific zone → Wähle deine Zone(s)
6. Klicke **Continue to summary** → **Create Token**
7. Token kopieren (wird nur einmal angezeigt)

### 2. Zone ID ermitteln

1. Im Cloudflare Dashboard → Wähle deine Domain
2. Auf der Übersichtsseite rechts: **Zone ID**
3. Kopiere diese ID

### 3. Environment-Variablen setzen

In `.env` (TYPO3-Root):

```env
# Zone ID (site-spezifisch oder global):
IGNITERCF_ZONE_MAIN=deine-zone-id
IGNITERCF_ZONE_ID=fallback-zone-id  # Globaler Fallback

# API Token (site-spezifisch oder global):
IGNITERCF_TOKEN_MAIN=dein-cloudflare-api-token
IGNITERCF_API_TOKEN=fallback-token  # Globaler Fallback

# Multi-Domain Beispiel:
IGNITERCF_ZONE_MAIN=abc123def456
IGNITERCF_ZONE_SHOP=xyz789ghi012
IGNITERCF_TOKEN_MAIN=token-fuer-main-zone
IGNITERCF_TOKEN_SHOP=token-fuer-shop-zone
```

**Namenskonvention:** Site-Identifier wird uppercase, Bindestriche werden Unterstriche:
- `main` → `IGNITERCF_ZONE_MAIN` / `IGNITERCF_TOKEN_MAIN`
- `my-shop` → `IGNITERCF_ZONE_MY_SHOP` / `IGNITERCF_TOKEN_MY_SHOP`

### 4. Site Configuration erweitern (Alternative zu Environment-Variablen)

Falls du keine Environment-Variablen für die Zone ID verwendest, bearbeite `config/sites/{site-identifier}/config.yaml`:

```yaml
# Am Ende der Datei hinzufügen:
cloudflare:
  zoneId: 'deine-zone-id-hier'  # Optional wenn IGNITERCF_ZONE_* gesetzt ist
  enabled: true
```

**Beispiel für Multi-Domain (config.yaml):**

```yaml
# config/sites/main/config.yaml
cloudflare:
  zoneId: 'abc123def456'
  enabled: true

# config/sites/shop/config.yaml
cloudflare:
  zoneId: 'xyz789ghi012'  # Andere Zone!
  enabled: true
```

> **Hinweis:** Environment-Variablen haben Vorrang vor config.yaml Einstellungen.

### 5. Extension Configuration (optional)

Im TYPO3 Backend: **Settings → Extension Configuration → ignitercf**

| Setting | Default | Beschreibung |
|---------|---------|--------------|
| Enable Cloudflare Integration | ✓ | Globaler Kill-Switch |
| Allow purging in Development context | ✗ | Im TYPO3-Context `Development` wird standardmäßig nichts gepurged. Schützt die Live-Zone vor lokalen/DDEV-Instanzen mit denselben Zugangsdaten. (`IGNITERCF_ALLOW_IN_DEVELOPMENT=1`) |
| Cloudflare API Timeout | 10 s | Maximale Dauer eines API-Requests (der Purge läuft beim Speichern im Backend) |
| Cloudflare API Retries | 2 | Wiederholungen bei HTTP 429, 5xx und Netzwerkfehlern (exponentielles Backoff) |
| Purge on Clear All Caches | ✓ | Bei "Clear all caches" auch CF purgen |
| Auto-Purge on Content Change | ✓ | Bei Content-Änderungen automatisch purgen |
| Enable Cache-Control Middleware | ✓ | Verhindert CF-Caching für BE-User |
| Debug Mode | ✗ | Verbose Logging |

**Account-eigene API-Tokens** werden von Cloudflare über `/accounts/{id}/tokens/verify` geprüft. Dafür
`IGNITERCF_ACCOUNT_ID` (oder `cloudflare.accountId` in der Site-Config) setzen.

**Zeitgesteuerte Veröffentlichung** (Start-/Endzeit) löst kein Speichern aus. Den Command
`ignitercf:purge:scheduled` regelmäßig (z. B. alle 5 Minuten) im Scheduler ausführen.

### 6. Cache leeren

```bash
ddev typo3 cache:flush
# oder
./vendor/bin/typo3 cache:flush
```

### 7. Testen

#### Test 1: Auto-Purge bei Content-Änderung
1. Bearbeite ein Content-Element im Backend
2. Speichere
3. Prüfe Log: `var/log/typo3_*.log`
   ```bash
   grep -i cloudflare var/log/typo3_*.log | tail -5
   ```
4. Erwartete Ausgabe: `Cloudflare cache purged`

#### Test 2: Middleware (Cache-Control Header)
```bash
# Ohne BE-Cookie (sollte KEINEN no-store Header haben):
curl -I https://deine-domain.de/

# Mit BE-Cookie (sollte no-store Header haben):
curl -I -H "Cookie: be_typo_user=test" https://deine-domain.de/
```

#### Test 3: Cache-Dropdown
1. Im Backend oben rechts auf das Cache-Icon klicken
2. "Clear Cloudflare Cache (All Zones)" sollte erscheinen
3. Klicken

#### Test 4: Context-Menu
1. Rechtsklick auf eine Seite im Seitenbaum
2. "Clear Cloudflare Cache" auswählen
3. Bestätigen

#### Test 5: Verbindungstest
Teste deine Cloudflare-Konfiguration (Token-Gültigkeit + Zone-Zugriff):

**Via CLI:**
```bash
# Alle Sites testen:
vendor/bin/typo3 ignitercf:test:connection

# Spezifische Site testen:
vendor/bin/typo3 ignitercf:test:connection main
```

**Via Backend-Modul:**
1. Gehe zu **System → IgniterCF → Configuration**
2. Klicke **Test** Button neben einer konfigurierten Site
3. Ergebnisse zeigen Token- und Zone-Status

---

## Troubleshooting

### Problem: "Cloudflare API Token is not configured"

**Lösung:** Prüfe Environment Variable:
```bash
# In DDEV:
ddev exec printenv | grep IGNITERCF

# Lokal:
printenv | grep IGNITERCF
```

Variable muss Site-Identifier entsprechen (uppercase, Bindestriche → Unterstriche).

### Problem: Purge funktioniert nicht

**Check 1:** API-Token gültig?
```bash
curl -X GET "https://api.cloudflare.com/client/v4/user/tokens/verify" \
  -H "Authorization: Bearer DEIN_TOKEN"
```

**Check 2:** Zone-ID korrekt?
- Cloudflare Dashboard → Domain → Übersicht → Zone-ID

**Check 3:** Log prüfen
```bash
grep -i "cloudflare\|ignitercf" var/log/typo3_*.log
```

### Problem: Backend-Preview wird gecacht

**Lösung 1:** Middleware aktiv?
- Extension Configuration → "Enable Cache-Control Middleware" aktivieren

**Lösung 2:** Cloudflare Cache Rule einrichten:
1. Cloudflare Dashboard → Caching → Cache Rules
2. Neue Rule: `Cookie contains "be_typo_user"` → Cache: Bypass

### Debug-Modus aktivieren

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

## Konfigurationsübersicht

| Was | Wo | Beispiel |
|-----|-----|----------|
| Zone ID | Environment Variable | `IGNITERCF_ZONE_MAIN=abc123` |
| Zone ID (Fallback) | Site config.yaml | `cloudflare.zoneId: 'abc123'` |
| API Token | Environment Variable | `IGNITERCF_TOKEN_MAIN=...` |
| Globale Settings | Extension Configuration | Backend → Settings |
| Site aktivieren/deaktivieren | Site config.yaml | `cloudflare.enabled: false` |

**Lookup-Reihenfolge (Zone ID & API Token):**
1. `IGNITERCF_ZONE_{SITE}` / `IGNITERCF_TOKEN_{SITE}` (site-spezifisch)
2. `IGNITERCF_ZONE_ID` / `IGNITERCF_API_TOKEN` (globaler Fallback)
3. Site config.yaml (Legacy)

---

## Funktionen

- Auto-Purge bei Content-Änderungen (pages, tt_content)
- Multi-Site / Multi-Zone Support
- "Clear all caches" Integration
- Cache-Dropdown Eintrag
- Context-Menu im Seitenbaum
- CLI Commands für automatisierte Purges
- Console-Commands, die im Scheduler laufen
- Verbindungstest (Token + Zone-Verifizierung)
- Backend-Modul mit Statistiken und Konfigurations-Status
- Middleware verhindert CF-Caching für BE-User
- Batch-Purge (max. 30 URLs pro Request)
- TYPO3 v12 + v13 kompatibel

---

## CLI Commands

IgniterCF bietet Console Commands für Cache-Purging via Kommandozeile.

### Alle Zones purgen

```bash
vendor/bin/typo3 ignitercf:purge:all

# In DDEV:
ddev typo3 ignitercf:purge:all
```

### Spezifische Zone purgen

```bash
vendor/bin/typo3 ignitercf:purge:zone --site=main

# In DDEV:
ddev typo3 ignitercf:purge:zone --site=my-shop
```

### Spezifische Seite purgen

```bash
# Alle Sprachen:
vendor/bin/typo3 ignitercf:purge:page --page=123

# Spezifische Sprache:
vendor/bin/typo3 ignitercf:purge:page --page=123 --language=1

# In DDEV:
ddev typo3 ignitercf:purge:page --page=123
```

### Verbindung testen

Teste Cloudflare API-Token und Zone-Zugriff für deine Sites:

```bash
# Alle konfigurierten Sites testen:
vendor/bin/typo3 ignitercf:test:connection

# Spezifische Site testen:
vendor/bin/typo3 ignitercf:test:connection main

# In DDEV:
ddev typo3 ignitercf:test:connection
```

Ausgabe zeigt:
- Token-Gültigkeit (aktiv/abgelaufen/ungültig)
- Zone-Zugriff (erreichbar/verboten/nicht gefunden)
- Antwortzeit

---

## Scheduler

Alle Commands laufen im Scheduler: **System → Scheduler → Add task → „Execute console commands (scheduler)“**,
dann das Command wählen und die Optionen ausfüllen.

| Command | Optionen | Zweck |
|---------|----------|-------|
| `ignitercf:purge:all` | - | Alle konfigurierten Zones purgen |
| `ignitercf:purge:zone` | `--site` | Zone einer Site purgen |
| `ignitercf:purge:page` | `--page`, `--language` | Eine Seite purgen (Sprache -1/leer = alle) |
| `ignitercf:purge:scheduled` | `--since` | Seiten purgen, deren Start-/Endzeit erreicht wurde (alle 5 Minuten) |
| `ignitercf:chart:generate` | `--days` | Statistik für Dashboard/Modul vorberechnen |
| `ignitercf:test:connection` | `site` | Token und Zone prüfen, speist den Status im Modul |
| `ignitercf:logs:purge` | - | Log-Einträge löschen, die älter als `logRetentionDays` sind |

Ein fehlgeschlagenes Command erscheint im Scheduler-Modul (rote Task) und im Log.

### Upgrade von 1.x

Version 2.0 entfernt die IgniterCF-eigenen Scheduler-Tasks und die E-Mail-Fehlerbenachrichtigung
(Einstellungen `errorNotification*`). Den Upgrade-Wizard **IgniterCF: Convert Scheduler tasks to console
commands** ausführen (Admin Tools → Upgrade → Upgrade Wizard oder `vendor/bin/typo3 upgrade:run ignitercfMigrateSchedulerTasks`).
Bestehende Tasks behalten Zeitplan, Gruppe und Parameter.

---

## Support

Bei Problemen: Debug-Modus aktivieren und Logs prüfen (`var/log/typo3_ignitercf_*.log`).

---

**Author:** Patrick Hayder  
**Lizenz:** GPL-2.0-or-later  
**Nicht affiliiert mit:** Cloudflare, Inc.
