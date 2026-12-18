# JuControlConfigurator

Konfigurator-Instanz zum Erkennen und 1-Klick-Anlegen von JUDO Geräten über ein verbundenes `JuControlCloudGateway`.

### Inhaltsverzeichnis

1. [Funktionsumfang](#1-funktionsumfang)
2. [Voraussetzungen](#2-voraussetzungen)
3. [Einrichten in IP-Symcon](#3-einrichten-in-ip-symcon)

### 1. Funktionsumfang

- Fragt alle bekannten Geräte über das verbundene Gateway ab (`GetDevices`).
- Zeigt Name, Seriennummer, Klartext-Gerätetyp, Online-Status und Transport an.
- Ordnet bereits am selben Gateway angelegte `JuControlDevice`-Instanzen über ihre Seriennummer zu (keine Duplikate). Instanzen an einem anderen Gateway werden nicht fälschlich zugeordnet.
- Bietet für unterstützte Gerätefamilien (`i-soft safe`, `i-soft SAFE+`, `i-soft K SAFE+`, `i-soft plus`) eine 1-Klick-Anlage mit vorausgefüllter `SerialNumber` und `DeviceType`.
- Nicht unterstützte Gerätefamilien (z. B. `i-soft PRO`, `ZEWA`, `i-dos`, `SOFTwell`, `Bioquell`) werden sichtbar als **Nicht unterstützt (geplant)** ohne Erstellen-Schaltfläche angezeigt.

### 2. Voraussetzungen

- IP-Symcon ab Version 8.2
- Eine eingerichtete Instanz `JuControlCloudGateway`

### 3. Einrichten in IP-Symcon

1. Instanz `JuControlConfigurator` anlegen und als übergeordnete Instanz das `JuControlCloudGateway` wählen.
2. Über **Geräte neu laden** kann bei Bedarf ein frischer Abruf vom Gateway ausgelöst werden.
3. Gewünschtes Gerät in der Liste auswählen und auf **Erstellen** klicken.
