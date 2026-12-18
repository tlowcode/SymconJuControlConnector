# Migrationsanleitung: v1.3 auf v2.0

Version `2.0` stellt `SymconJuControlConnector` auf die moderne IP-Symcon-8.2-Architektur (`IPSModuleStrict`, Variable Presentations, Gateway/Device/Configurator/Discovery) um. Die bestehende Modul-GUID von `JuControlDevice` (`{017837A8-4FBD-DA9C-8A3A-EEE53D12DA69}`) bleibt erhalten (**In-Place-Migration**), sodass **alle bestehenden Variablen-IDs und Archiv-Historien** bewahrt werden.

---

## 1. Voraussetzungen
- **IP-Symcon >= 8.2** (PHP 8.3–8.5)
- Vollständiges **Backup** Ihrer IP-Symcon-Installation vor dem Update

---

## 2. Schritt-für-Schritt-Migration

1. **Modul im Module Store auf v2.0 aktualisieren.**
   - Bestehende `JuControlDevice`-Instanzen behalten alle Variablen und Archive, wechseln aber zunächst kontrolliert in den Status **„Kein Gateway verbunden“** (Status `206`), da die Zugangsdaten in das zentrale Gateway gewandert sind.
   - Veraltete v1.3-Timer (`RefreshTimer`, `SleepTimer`) werden beim ersten `ApplyChanges()` automatisch bereinigt.

2. **Cloud-Gateway anlegen** (eine der beiden Varianten):
   - **Variante A (empfohlen):** Instanz **JuControlCloudDiscovery** anlegen, `myjudo.eu`-Zugangsdaten eintragen, speichern, **„JUDO Cloud durchsuchen“** klicken und per 1-Klick **JuControlCloudGateway + JuControlConfigurator** anlegen.
   - **Variante B (manuell):** Neue I/O-Instanz **JuControlCloudGateway** anlegen, `Benutzername`, `Passwort` und `Aktualisierungsintervall` (Standard `60 s`) eintragen und speichern. Mit **„Verbindung testen“** prüfen.

3. **Bestehende `JuControlDevice`-Instanz(en) mit dem Gateway verbinden:**
   - Bestehende `JuControlDevice`-Instanz öffnen → oben rechts auf **„Gateway ändern“** klicken → das neu angelegte **JuControlCloudGateway** auswählen.
   - Falls `Gerätenummer` (`SerialNumber`) in v1.3 leer war, bietet das Formular einen Button zur Übernahme aus der bestehenden Variable `deviceSN`.
   - **„Änderungen übernehmen“** klicken.

4. **Verifikation:**
   - Status wechselt auf **Aktiv**, aktuelle Messwerte werden geladen und bestehende Archiv-Graphen laufen nahtlos weiter.
   - Bei mehreren JUDO-Geräten Schritt 3 pro Device-Instanz wiederholen — alle nutzen **dasselbe** `JuControlCloudGateway`.

---

## 3. Variablennamen-Migration & Button „Variablennamen neu setzen“

IP-Symcon benennt bereits existierende Variablen bei einem Modul-Update nicht automatisch um. Deshalb führt `JuControlDevice` beim ersten `ApplyChanges()` nach dem Update eine **automatische, einmalige Namens-Migration** durch:
- Variablen, deren aktueller Name einem bekannten Standardnamen entspricht (englischer Basisname, v1.3-Name oder früherer `testing-v2`-Name), werden automatisch auf den aktuellen lokalisierten deutschen Standardnamen umbenannt.
- **Vom Nutzer selbst vergebene Namen bleiben unverändert.**

Zusätzlich steht im Konfigurationsformular von `JuControlDevice` jederzeit der Button **„Variablennamen neu setzen“** zur Verfügung:
- Standardmäßig bleiben eigene Variablennamen geschützt.
- Nur wenn die Checkbox **„Auch eigene Variablennamen überschreiben“** (Standard: aus) explizit aktiviert wird, werden auch individuell umbenannte Variablen auf die Standardnamen zurückgesetzt.

> **Hinweis zu Variablen mit Kindobjekten:** Werden optionale Variablengruppen (z. B. Diagnose oder Wasserszenen) deaktiviert, löscht v2.0 keine Variablen, an denen Ereignisse, Skripte oder Links hängen. Stattdessen werden diese Variablen sicher ausgeblendet (`IPS_SetHidden`) und ihre Aktion deaktiviert.

---

## 4. Korrigierte Werte & bekannte Verhaltensänderungen

- **Rohwasserhärte (`inputHardness`, K3):** Die Berechnung wurde gemäß JUDO-Webapp auf `int(raw / 2) + 2` korrigiert. Der angezeigte Wert sinkt gegenüber v1.3 spürbar (einmaliger Sprung im Archiv).
- **Urlaubsmodus (`holiday`, K4):** `holiday` zeigt jetzt zuverlässig an, ob der Urlaubsmodus tatsächlich **aktiv** ist (Register `792/0` Bit 0), getrennt vom konfigurierten Modus `wsHolidayMode` (`792/18`).
- **Wunschwasserhärte >= 10 °dH (`Hardness_Normal`, `activeScene = 0`, K1/K2):** Werte werden nun korrekt hexadezimal kodiert gesendet.
- **Erweiterte Safe-Familie (K6):** Gerätetypen `0x33`, `0x56`, `0x57`, `0x42`, `0x51`, `0x67` werden einheitlich als kompatible Safe-Familie erkannt (kein falscher Status „Falscher Geräte-Typ“ mehr).
- **Seiteneffekt „Wasserstop öffnen“ / „Sleep aus“ (`index=73`, K11):** Das Öffnen des Leckageschutzes über JUDO-Index `73` beendet geräteseitig zugleich einen aktiven Urlaubs- oder Sleepmodus.

---

## 5. Breaking Changes & Aufräumen

- **Entfernte Properties auf `JuControlDevice`:** `Username`, `Password`, `RefreshRate` (jetzt zentral im `JuControlCloudGateway`).
- **Öffentliche PHP-Funktionen (`JCD_*`):**
  - `JCD_RefreshData(int $id): bool` und `JCD_TestConnection(int $id): bool` bleiben als Kompatibilitäts-Wrapper erhalten und delegieren an das Gateway.
  - `JCD_Wakeup` und das versehentlich öffentliche `JCD_SendCommand` wurden entfernt.
- **Globale `JCD.*`-Variablenprofile:** v2.0 nutzt IP-Symcon 8.x Variable Presentations und legt keine neuen `JCD.*`-Profile an. Alte globale Profile werden nicht automatisch gelöscht und können bei Bedarf manuell entfernt werden.
