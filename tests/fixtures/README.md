# Test-Fixtures

Die Dateien in diesem Verzeichnis sind **anonymisierte Platzhalter-Fixtures** für automatisierte Tests:

- `isoft_safe_plus_get_device_data.json`: Nachgebildete `myjudo.eu`-Antwort (`get device data`) für eine `i-soft SAFE+` (`0x33`) inkl. Hex-Registerblöcken (`1`, `2`, `3`, `7`, `8`, `93`, `94`, `790`, `791`, `792`).
- `isoft_plus_combined_data.json`: Nachgebildete `my-judo.com:8124`-Antwort (`device/combined data`) für eine `i-soft plus` inkl. `Tableread 0/1/2`.

## Hinweis zur Anonymisierung

Da aktuell keine echten Live-Mitschnitte von Hardware im Repository vorliegen, wurden diese Fixtures auf Basis der im Modul geparsten Datenstrukturen als Platzhalter erstellt. Alle identifizierenden Felder (`serialnumber`, `serial number`, Gerätenummern) sind durch neutrale Platzhalterwerte (`00000000`, `00000001`) ersetzt; Benutzernamen, Passwörter und Session-Tokens sind nicht enthalten.

Beim späteren Ersetzen oder Ergänzen durch reale API-Mitschnitte müssen stets folgende Felder vor dem Commit entfernt bzw. anonymisiert werden:
- `serialnumber` / `serial number`
- `token`, `user`, `password`, `nohash`
- etwaige gerätespezifische IDs oder E-Mail-Adressen
