# SymconJuControlConnector (v2.0)

IP-Symcon-Modulbibliothek (`>= 8.2`, PHP `8.3`–`8.5`) zur Anbindung von JUDO-Wasserenthärtungsanlagen über die JUDO JuControl Cloud (`myjudo.eu` / `my-judo.com:8124`).

> **Upgrade von v1.x?** Bitte unbedingt die [Migrationsanleitung (MIGRATION.md)](MIGRATION.md) lesen. Bestehende `JuControlDevice`-Instanzen und Archiv-Historien bleiben erhalten.
> **Lokale JUDO REST-API:** Geplant für eine spätere Version (`v2.1+`), sobald verifizierte Hardware-Mitschnitte vorliegen. v2.0 ist ein reines Cloud-Release.

---

## Enthaltene Module (Deutsch)

| Modul | Typ | Beschreibung | Dokumentation |
|---|---|---|---|
| **JuControlCloudDiscovery** | Discovery (`type: 5`) | Sucht per `myjudo.eu`-Login das Cloud-Konto und legt Gateway + Konfigurator mit einem Klick an | [DE/EN](JuControlCloudDiscovery/README.md) |
| **JuControlCloudGateway** | I/O (`type: 1`) | Zentrale Cloud-Verbindung, Token-Verwaltung, zentrales Polling, Statistik-Timer und Diagnose | [DE/EN](JuControlCloudGateway/README.md) |
| **JuControlConfigurator** | Konfigurator (`type: 4`) | Listet alle Geräte des Gateways mit Typ und Familie und legt `JuControlDevice`-Instanzen an | [DE/EN](JuControlConfigurator/README.md) |
| **JuControlDevice** | Device (`type: 3`) | Statusvariablen (IP-Symcon 8.x Presentations) und Schaltaktionen für JUDO-Enthärter | [DE/EN](JuControlDevice/README.md) |

### Unterstützte Geräte (v2.0 Cloud)
- **i-soft safe / SAFE+** (`0x33`, `0x56`, `0x57`)
- **i-soft K SAFE+** (`0x42`, `0x51`, `0x67`)
- **i-soft plus** (`i-soft plus` über OptiSoft-Relay `my-judo.com:8124`)
- Weitere Gerätetypen (`i-soft PRO`, `SOFTwell`, `ZEWA i-SAFE`, `i-dos`) werden im Konfigurator erkannt und als *„Nicht unterstützt (geplant)“* angezeigt.

### Schnellstart (Neuinstallation)
1. **JuControlCloudDiscovery** anlegen, `myjudo.eu`-Zugangsdaten eintragen, speichern und **„JUDO Cloud durchsuchen“** klicken.
2. Im gefundenen Konto auf **„Erstellen“** klicken — legt automatisch `JuControlCloudGateway` und `JuControlConfigurator` an.
3. Im `JuControlConfigurator` die gewünschten Geräte per Klick anlegen.

---

## Included Modules (English)

IP-Symcon module library (`>= 8.2`, PHP `8.3`–`8.5`) for JUDO water softeners via the JUDO JuControl Cloud (`myjudo.eu` / `my-judo.com:8124`).

> **Upgrading from v1.x?** Please read [MIGRATION.md](MIGRATION.md). Existing `JuControlDevice` instances, variable IDs, and archive histories are preserved.
> **Local JUDO REST API:** Planned for a future release (`v2.1+`) once verified hardware captures are available. v2.0 is a Cloud-only release.

| Module | Type | Description | Docs |
|---|---|---|---|
| **JuControlCloudDiscovery** | Discovery (`type: 5`) | Discovers your JUDO Cloud account via login and creates Gateway + Configurator in one click | [DE/EN](JuControlCloudDiscovery/README.md) |
| **JuControlCloudGateway** | I/O (`type: 1`) | Central cloud connection, token lifecycle, shared polling, statistics timer, and diagnostics | [DE/EN](JuControlCloudGateway/README.md) |
| **JuControlConfigurator** | Configurator (`type: 4`) | Lists all devices from the gateway with type/family and creates `JuControlDevice` instances | [DE/EN](JuControlConfigurator/README.md) |
| **JuControlDevice** | Device (`type: 3`) | Status variables (IP-Symcon 8.x Presentations) and interactive actions for JUDO softeners | [DE/EN](JuControlDevice/README.md) |

### Changelog
Siehe [CHANGELOG.md](CHANGELOG.md).
