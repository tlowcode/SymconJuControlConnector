# JuControlDevice

## Deutsch

Gerätemodul (`type: 3`, Prefix `JCD`, GUID `{017837A8-4FBD-DA9C-8A3A-EEE53D12DA69}`) für JUDO-Wasserenthärtungsanlagen (`i-soft safe` `0x33`/`0x56`, `i-soft SAFE+` `0x57`, `i-soft K SAFE+` `0x42`/`0x51`/`0x67`, `i-soft plus`).

> **Upgrade von v1.3:** Alle 42 v1.3-Variablen-Idents und Archiv-Historien bleiben erhalten. Siehe [MIGRATION.md](../MIGRATION.md).

### Eigenschaften
| Eigenschaft | Typ | Standard | Beschreibung |
|---|---|---|---|
| `SerialNumber` | String | `""` | Gerätenummer (Seriennummer) der Anlage |
| `DeviceType` | String | `0x33` | Gerätetyp (`0x33`, `0x56`, `0x57`, `0x42`, `0x51`, `0x67`, `i-soft plus`) |
| `ShowWaterSceneConfig` | Boolean | `true` | Wasserszenen-Konfigurationsvariablen anzeigen |
| `ShowDiagnosticVariables` | Boolean | `true` | Erweiterte Diagnose- und Servicevariablen anzeigen |
| `VariableNameLanguage` | String | `auto` | Sprache der Variablennamen (`auto`, `de`, `en`) |

Meldet die Cloud für die Seriennummer eine andere Gerätekennung derselben Familie, gilt diese für Kommandos und für die Obergrenze von `setSaltStock` (25 kg bei der `i-soft K SAFE+`, sonst 50 kg).

### Variablennamen-Migration & Reset
- Beim ersten `ApplyChanges()` nach einem Update von v1.x (oder einer früheren `testing-v2`-Version) werden Variablen mit bekannten Standardnamen automatisch auf die Standardnamen in der gewählten Sprache umbenannt. Eigene Nutzernamen bleiben erhalten.
- **Sprache der Variablennamen:** `auto` richtet sich nach der Betriebssystemsprache des Symcon-Servers (`IPS_GetSystemLanguage()`), nicht nach der Sprache der Konsole. Läuft der Server mit englischem Betriebssystem (z. B. Docker oder Linux mit `en_US`), entstehen englische Namen. Mit **Deutsch** oder **Englisch** wird die Sprache fest gewählt. Ändert sich die Sprache, werden Standardnamen beim Speichern umbenannt.
- Jeder Lauf wird im Meldungsfenster unter `JuControlDevice` protokolliert (Systemsprache, gewählte Sprache, Anzahl umbenannter und übersprungener Variablen mit Grund).
- Über den Button **„Variablennamen neu setzen“** im Formular lässt sich dies jederzeit wiederholen (Checkbox **„Auch eigene Variablennamen überschreiben“** standardmäßig aus).
- Variablen mit Kindobjekten (Ereignisse, Skripte, Links) werden beim Ausblenden einer Gruppe nie gelöscht, sondern sicher versteckt (`IPS_SetHidden`) und ihre Aktion deaktiviert. Wird die Gruppe wieder eingeschaltet, erscheinen sie wieder; vom Anwender ausgeblendete Variablen bleiben ausgeblendet.

### Wichtiger Hinweis zu „Wasserstop öffnen“ / „Sleep aus“ (`index=73`)
Geräteseitig öffnet das JUDO-Kommando `index=73` den Leckageschutz **und** beendet gleichzeitig einen aktiven Urlaubs- oder Sleepmodus.

### Statusvariablen (Auswahl & Gruppen)
- **Kern (`core`):** `deviceState`, `deviceType`, `deviceSN`, `deviceID`, `swVersion`, `hwVersion`, `ccuVersion`, `inputHardness`, `targetHardness`, `saltLevel`, `rangeSaltPercent`, `rangeSaltDays`, `currentFlow`, `totalWater`, `totalRegeneration`, `Regeneration` *(schaltbar: nur Start)*, `InstallationDate`, `nextService`, `nextServiceDate`, `totalService`, `waterToday`, `waterYesterday`, `setSaltStock` *(schaltbar)*
- **Leckageschutz (`leakage_protection`):** `waterStop` *(schaltbar)*, `wsMaxPeriodOfUse` *(schaltbar)*, `wsMaxQuantity` *(schaltbar)*, `wsMaxWaterFlow` *(schaltbar)*, `wsHolidayMode` *(schaltbar)*, `holiday` *(schaltbar)*, `sleepMode` *(schaltbar)*, `wsSleepModeDuration` *(schaltbar)*, `leakageReason`, `activeWarning`, `microLeakAuto` *(schaltbar)*, `microLeakAction` *(schaltbar)*, `microLeakDetected`, `startMicroLeakTest` *(schaltbar)*
- **Wasserszenen (`water_scenes`):** `activeScene` *(schaltbar)*, `remainingTime`, `Hardness_Normal/Shower/Heater/Watering/Washing` *(schaltbar)*, `Time_Shower/Heater/Watering/Washing` *(schaltbar)*
- **Notstrommodul (`emergency_supply`, dynamisch):** `hasEmergencySupply`, `batteryState`, `batteryRuntime`, `upsOnBattery`, `upsLowBattery`, `batteryVoltage`, `startBatteryTest` *(schaltbar)*
- **Diagnose (`diagnostics`, optional):** `softWaterTotal`, `operatingHours`, `requestedServices`, `dataStale`, `firmwareUpdateAvailable`, `hardnessUnit`, `leakageProtectionDisabled`

### PHP-Befehlsreferenz
- `JCD_RefreshData(int $InstanceID): bool` — Fordert beim verbundenen Gateway ein sofortiges Update an.
- `JCD_TestConnection(int $InstanceID): bool` — Prüft die Verbindung über das verbundene Gateway.
- `JCD_ResetVariableNames(int $InstanceID, bool $OverwriteCustomNames = false): int` — Setzt Variablennamen auf die lokalisierten Standardnamen zurück und liefert die Anzahl der umbenannten Variablen.

### Geplant für v2.1+
Lokale JUDO REST-API (`JuControlLocalGateway`, `i-soft PRO`), weitere Gerätetypen (`ZEWA i-SAFE`, `i-dos`), Härte-Einheit/Gerätesprache setzen, Geräteuhr.

---

## English

Device module (`type: 3`, prefix `JCD`, GUID `{017837A8-4FBD-DA9C-8A3A-EEE53D12DA69}`) for JUDO water softeners (`i-soft safe` `0x33`/`0x56`, `i-soft SAFE+` `0x57`, `i-soft K SAFE+` `0x42`/`0x51`/`0x67`, `i-soft plus`).

> **Upgrading from v1.3:** All 42 v1.3 variable idents and archive histories are preserved. See [MIGRATION.md](../MIGRATION.md).

### Properties
| Property | Type | Default | Description |
|---|---|---|---|
| `SerialNumber` | String | `""` | Device serial number |
| `DeviceType` | String | `0x33` | Device type (`0x33`, `0x56`, `0x57`, `0x42`, `0x51`, `0x67`, `i-soft plus`) |
| `ShowWaterSceneConfig` | Boolean | `true` | Show water scene configuration variables |
| `ShowDiagnosticVariables` | Boolean | `true` | Show extended diagnostic and service variables |
| `VariableNameLanguage` | String | `auto` | Language of variable names (`auto`, `de`, `en`) |

If the cloud reports a different device type of the same family for the serial number, that type is used for commands and for the maximum of `setSaltStock` (25 kg for the `i-soft K SAFE+`, 50 kg otherwise).

### Variable Name Migration & Reset
- On the first `ApplyChanges()` after upgrading, variables with known default names are automatically renamed to the standard names in the selected language while preserving custom user-defined names.
- **Variable name language:** `auto` follows the operating system language of the Symcon server (`IPS_GetSystemLanguage()`), not the console language. On servers with an English OS (e.g. Docker or Linux with `en_US`) names are English. Choose **German** or **English** to fix the language. When the language changes, default names are renamed on save.
- Every run is logged in the message log under `JuControlDevice` (system language, selected language, renamed and skipped variables with reason).
- The **“Reset variable names”** button allows re-running this at any time (with an optional **“Also overwrite custom variable names”** checkbox, off by default).
- Variables with child objects (events, scripts, links) are never deleted when hiding a group; they are safely hidden (`IPS_SetHidden`) and their action is disabled. They reappear when the group is shown again; variables hidden by the user stay hidden.

### Side Effect of Opening Water Stop / Stopping Sleep (`index=73`)
On JUDO SAFE devices, command `index=73` opens the leakage protection valve **and** simultaneously ends an active holiday or sleep mode.

### PHP Function Reference
- `JCD_RefreshData(int $InstanceID): bool` — Requests an immediate refresh from the connected gateway.
- `JCD_TestConnection(int $InstanceID): bool` — Tests the connection via the connected gateway.
- `JCD_ResetVariableNames(int $InstanceID, bool $OverwriteCustomNames = false): int` — Resets variable names to localized standard names and returns the number of renamed variables.

### Planned for v2.1+
Local JUDO REST API (`JuControlLocalGateway`, `i-soft PRO`), additional device types (`ZEWA i-SAFE`, `i-dos`), setting hardness unit/device language, and device clock settings.
