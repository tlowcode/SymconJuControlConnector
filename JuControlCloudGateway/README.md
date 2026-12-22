# JuControlCloudGateway

## Deutsch

Zentrales I/O-Gateway-Modul (`type: 1`, Prefix `JCG`) für die Kommunikation mit der JUDO JuControl Cloud (`myjudo.eu` und optional `my-judo.com:8124` für `i-soft plus`).

### Funktionsumfang
- Einmalige Hinterlegung der Cloud-Zugangsdaten für alle JUDO-Geräte im Account
- Automatische Token-Rotation und einmaliger Re-Auth-Retry bei abgelaufener Sitzung
- Lazy-Login für `my-judo.com:8124` (ein Ausfall von Port 8124 beeinträchtigt `i-soft SAFE+`-Geräte nicht)
- Semaphore-gesicherte Sequenzierung für das OptiSoft-Relay (`i-soft plus`)
- Zentrales Polling mit exponentiellem Backoff, Per-Seriennummer-Cooldown nach Schreibbefehlen und nicht-blockierenden Follow-Up-Timern
- Einzelne gescheiterte Abrufe stehen nur im Debug; ab dem dritten Fehlschlag in Folge wechselt der Status, und im Meldungsprotokoll steht eine Warnung, bei Erholung ein Hinweis
- Separater Statistik-Timer (`get_chart_data`) und täglicher Firmware-Update-Check (`check-update`, nur lesend)
- Anonymisierter Diagnose-Report im ausklappbaren Diagnose-Panel (ohne Passwörter/Tokens)

### Eigenschaften
| Eigenschaft | Typ | Standard | Beschreibung |
|---|---|---|---|
| `Username` | String | `""` | Benutzername (`myjudo.eu`) |
| `Password` | String | `""` | Passwort (`myjudo.eu`) |
| `RefreshInterval` | Integer | `60` | Abrufintervall in Sekunden (`0` = manuell, sonst mind. `15`) |
| `StatsIntervalMinutes` | Integer | `60` | Statistik-Intervall in Minuten (`0` = deaktiviert) |
| `EnableOptiSoftRelay` | Boolean | `true` | OptiSoft-Relay (`my-judo.com:8124`) aktivieren |

### PHP-Befehlsreferenz
- `JCG_TestConnection(int $InstanceID): bool` — Prüft die Cloud-Verbindung.
- `JCG_Poll(int $InstanceID): bool` — Löst sofort einen Datenabruf für alle Geräte aus.
- `JCG_PollStats(int $InstanceID): bool` — Aktualisiert Verbrauchsstatistiken (`get_chart_data`) und Update-Status.
- `JCG_GetDiagnosticReport(int $InstanceID): string` — Liefert einen anonymisierten JSON-Diagnosebericht.

---

## English

Central I/O gateway module (`type: 1`, prefix `JCG`) for communicating with the JUDO JuControl Cloud (`myjudo.eu` and optional `my-judo.com:8124` for `i-soft plus`).

### Features
- Single credential store shared by all JUDO devices in the account
- Automatic token rotation and single re-auth retry on expired sessions
- Lazy login for `my-judo.com:8124` (port 8124 outages do not affect `i-soft SAFE+` devices)
- Semaphore-protected sequencing for the OptiSoft relay (`i-soft plus`)
- Central polling with exponential backoff, per-serial command cooldown, and non-blocking follow-up timers
- Single failed polls only appear in the debug output; from the third failure in a row the status changes and the message log shows one warning, followed by one notice on recovery
- Separate statistics timer (`get_chart_data`) and daily read-only firmware update check (`check-update`)
- Anonymized diagnostic report in the Diagnostics expansion panel (no passwords/tokens)

### Properties
| Property | Type | Default | Description |
|---|---|---|---|
| `Username` | String | `""` | `myjudo.eu` username |
| `Password` | String | `""` | `myjudo.eu` password |
| `RefreshInterval` | Integer | `60` | Polling interval in seconds (`0` = manual, otherwise min. `15`) |
| `StatsIntervalMinutes` | Integer | `60` | Statistics interval in minutes (`0` = disabled) |
| `EnableOptiSoftRelay` | Boolean | `true` | Enable OptiSoft relay (`my-judo.com:8124`) |

### PHP Function Reference
- `JCG_TestConnection(int $InstanceID): bool` — Tests the cloud connection.
- `JCG_Poll(int $InstanceID): bool` — Triggers an immediate poll for all devices.
- `JCG_PollStats(int $InstanceID): bool` — Refreshes consumption statistics (`get_chart_data`) and update status.
- `JCG_GetDiagnosticReport(int $InstanceID): string` — Returns an anonymized JSON diagnostic report.
