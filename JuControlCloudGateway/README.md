# JuControlCloudGateway

Zentrales I/O-Gateway (`type: 1`, `IPSModuleStrict`) für die JUDO JuControl Cloud (`www.myjudo.eu:443/interface/` sowie optional `www.my-judo.com:8124/` für `i-soft plus`).

## Funktionen

- Zentrales Polling aller Geräte eines JUDO-Accounts mit einem gemeinsamen `get device data`-Aufruf und Verteilung per DataFlow an verbundene `JuControlDevice`-Instanzen.
- Nicht-blockierender Start (wartet auf `KR_READY`), exponentielles Backoff bei Fehlern (bis max. 300 s), Per-Seriennummer-Cooldown nach Schreibbefehlen sowie nicht-blockierende Ausführung mehrstufiger Webapp-Sequenzen (Urlaubsstart K5, Szenen-Wiederholung K8).
- Separates Statistik-Intervall für `get_chart_data` (Tages-/Vortagesverbrauch) und täglichen `check-update`-Abruf.
- Concurrency-Schutz per `IPS_SemaphoreEnter` um alle `my-judo.com:8124`-Sequenzen.
- Ausklappbares Diagnose-Panel inkl. anonymisiertem Diagnose-Report.

## PHP-Befehlsreferenz

- `JCG_TestConnection(int $InstanzID): bool` – Prüft Login und Erreichbarkeit der JUDO Cloud.
- `JCG_Poll(int $InstanzID): bool` – Ruft alle Gerätezustände manuell ab und verteilt sie an verbundene Kind-Instanzen.
- `JCG_PollStats(int $InstanzID): bool` – Ruft Verbrauchsstatistiken (`get_chart_data`) und Firmware-Update-Status (`check-update`) ab.
- `JCG_GetDiagnosticReport(int $InstanzID): string` – Gibt einen anonymisierten JSON-Diagnosereport zurück (ohne Passwörter, Tokens oder Klartext-Seriennummern).
- `JCG_GetEventList(int $InstanzID, int $Offset = 0): string` – Gibt die Ereignis-/Meldungsliste als JSON zurück.
