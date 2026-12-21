# Changelog

All notable changes to `SymconJuControlConnector` are documented in this file.

## [2.0.0] - 2026-12-18

### Architecture & Compatibility
- Raised minimum Symcon version to **9.0** (`IPSModuleStrict`, Variable Presentations, `GetCompatibleParents()`, PHP `8.3`–`8.5`).
- Introduced transport-agnostic Gateway/Device/Configurator architecture with a zero-dependency PSR-4 autoloader (`libs/autoload.php`).
- Removed **JuControlCloudDiscovery** of earlier 2.0 test versions, because a discovery instance has to work without credentials. An existing instance loses its module and can be deleted; gateway, configurator and devices are not affected.
- Cloud-only v2.0 release; local JUDO REST API (`JuControlLocalGateway`, `i-soft PRO` local) is planned for **v2.1+** pending verified hardware captures.

### Added
- **JuControlCloudGateway** (`type: 1`, prefix `JCG`): Central cloud credentials, token rotation, 1x re-auth retry, lazy login for `my-judo.com:8124`, semaphore-protected OptiSoft relay access, per-serial command cooldown, non-blocking follow-up timers, hourly statistics timer (`get_chart_data`), daily update check (`check-update`), and anonymized diagnostic report.
- **JuControlConfigurator** (`type: 4`, prefix `JCC`): Lists all devices from the connected gateway with device type, family, status, and transport, matching existing instances per parent. Instances on the same gateway that the cloud does not report are listed as well.
- **JuControlDevice** (`type: 3`, prefix `JCD`, in-place migration on existing GUID `{017837A8-4FBD-DA9C-8A3A-EEE53D12DA69}`):
  - IP-Symcon 8.x Variable Presentations replacing legacy global `JCD.*` profiles while preserving all 42 v1.3 variable idents, types, object IDs, and archive histories.
  - **„Variablennamen neu setzen“** button renames variables with known default names (protecting custom user names by default). The module never renames existing variables on its own.
  - Safe handling of variables with child objects (hide + disable action instead of deleting).
  - New optional groups and actions: leakage reason & active warnings, daily/yesterday consumption (`waterToday`/`waterYesterday`), UPS/battery details & battery test, micro-leak test & configuration, diagnostics (`softWaterTotal`, `operatingHours`, `dataStale`, `firmwareUpdateAvailable`, `leakageProtectionDisabled`).
  - The salt stock can be set after refilling via the existing variable `saltLevel` (Safe family). The separate variable `setSaltStock` of earlier 2.0 test versions is removed, or hidden if it has child objects.
  - Expanded Safe-family support (`0x33`, `0x56`, `0x57`, `0x42`, `0x51`, `0x67`, 25 kg salt tank for K SAFE+).

### Fixed
- Corrected raw water hardness scaling (`int(raw / 2) + 2`, K3).
- Corrected holiday active flag (`792/0` bit 0) vs. configured holiday mode (`792/18`, K4) and 2-step holiday start sequence (K5).
- Variable names stayed English with a German console: `Translate()` follows the server OS language (`IPS_GetSystemLanguage()`), not the console language. New property `VariableNameLanguage` (`auto`/`de`/`en`). The reset button writes its diagnosis to the debug output.
- Corrected hex encoding for normal hardness (`index=60`/`201`, K1/K2) and sleep duration (`index=171`, K7).
- Corrected 16-bit LE bitshift bug in `i-soft plus` decoding and MSB-only valve decoding (K9).
- Completed `i-soft plus` (OptiSoft) cloud parity: wired `set_scene_hardness` (`set waterscene <slug>`), `get_optisoft_waterscene` polling overlay, `contract / service date` fallback when `service date === '0'`, and offline device resync (`show` → `sync_judo_device`) when `EnableOptiSoftRelay` is active.
- Commands and the salt tank limit use the device type reported by the cloud instead of the configured one. A K SAFE+ (`0x67`) set up as `0x33` was read correctly, but ignored every command.
- Registers with empty, truncated or non-hex data (`st=OK` without content, typically around 03:00) keep their last usable content. Setting the holiday mode or the micro-leak options afterwards no longer resets the other bits of `792/18`; without any usable register 792 the command is rejected. Two such commands in a row keep each other's bits and take over changes the cloud reports in between.
- An unusable or missing register after a command no longer reverts the variable to the value before the command.
- Invalid data in a single register no longer aborts the poll for all devices.
- Ending a water scene clears its timer in the cloud. The device already returned to the normal hardness, but the cloud kept reporting the scene until it expired.
- Variables hidden by the user stay hidden when the instance is saved or updated; only variables hidden by the module itself become visible again.
- Failed or rejected commands, including delayed follow-up commands, are written to the message log together with their cause. Network errors are logged without account name and serial number.
- A single failed poll no longer changes the status of gateway and devices. From the third failure in a row (or a rejected login) the outage is logged once, the recovery once.
- Eliminated `Regeneration = false` fatal error, missing ident warnings, and secret/token leaks in debug logs.

## [1.3.0] - 2023-02-14
- Legacy monolithic `JuControlDevice` supporting `i-soft SAFE+` (`0x33`) and `i-soft plus`.
