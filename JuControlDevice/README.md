# JuControlDevice
Instanz einer JUDO Wasserenthärtungsanlage. Ab Version 2.0 bezieht das Gerät seine Daten über ein `JuControlCloudGateway` und hat keine eigene Anmeldung mehr.

### Inhaltsverzeichnis

1. [Funktionsumfang](#1-funktionsumfang)
2. [Voraussetzungen](#2-voraussetzungen)
3. [Einrichten der Instanzen in IP-Symcon](#3-einrichten-der-instanzen-in-ip-symcon)
4. [Upgrade von Version 1.x](#4-upgrade-von-version-1x)
5. [Status-Codes](#5-status-codes)
6. [PHP-Befehlsreferenz](#6-php-befehlsreferenz)

### 1. Funktionsumfang

Zeigt Zustand, Wasserhärte, Salzvorrat, Wasserszenen, Urlaubs- und Schlafmodus sowie Batterie- und Notstromdaten der Anlage an und steuert sie. Unterstützte Gerätetypen:

* JUDO i-soft safe (0x33, 0x56) und i-soft SAFE+ (0x57)
* JUDO i-soft K SAFE+ (0x42, 0x51, 0x67), die Variablen entsprechen der Safe-Familie
* JUDO i-soft plus

Aktionen werden über das `JuControlCloudGateway` als Befehl gesendet. Eine Variable ändert sich erst, wenn der Befehl bestätigt wurde. Die Statusvariablen werden durch Zustandsmeldungen des Gateways aktualisiert.

### 2. Voraussetzungen

- IP-Symcon ab Version 8.2
- Eine Instanz `JuControlCloudGateway` mit gültigen Zugangsdaten

### 3. Einrichten der Instanzen in IP-Symcon

1. Eine Instanz `JuControlCloudGateway` anlegen und Benutzername sowie Passwort eintragen.
2. Eine Instanz `JuControlDevice` anlegen. Das Gateway wird als übergeordnete Instanz gewählt.
3. Gerätetyp und Gerätenummer (Seriennummer) eintragen.
4. Die Konfiguration speichern. Der Status wechselt auf `Aktiv (102)`, sobald Gateway und Gerät erreichbar sind.

Die Optionen **Wasserszenen-Variablen anzeigen** und **Diagnose-Variablen anzeigen** blenden die jeweiligen Variablen aus. Beim Ausblenden werden diese Variablen entfernt. Beim Wieder-Einblenden werden sie neu angelegt.

**Sprache der Variablennamen:** Die Einstellung **Automatisch** richtet sich nach der Betriebssystemsprache des Symcon-Servers, nicht nach der Sprache der Konsole. Läuft der Server mit englischem Betriebssystem (z. B. Docker oder Linux mit `en_US`), entstehen englische Namen. Mit **Deutsch** oder **Englisch** wird die Sprache fest gewählt. Beim Speichern werden Standardnamen in die gewählte Sprache umbenannt, eigene Namen bleiben erhalten. Jeder Lauf wird im Meldungsfenster unter `JuControlDevice` protokolliert.

### 4. Upgrade von Version 1.x

Bestehende Instanzen behalten ihre Objekt-IDs, Variablen-Idents und Verläufe. Für das Upgrade gilt:

- Die bisherigen Felder Benutzername, Passwort und Aktualisierungsintervall werden nicht mehr benötigt. Die Zugangsdaten stehen jetzt im Gateway.
- Ist die Gerätenummer leer, zeigt die Konfiguration einen Hinweis. Ist sie in der Variable `deviceSN` aus Version 1.x vorhanden, kann sie mit **Seriennummer aus Bestandsdaten übernehmen** übernommen werden. Danach speichern.
- Die Timer `RefreshTimer` und `SleepTimer` aus Version 1.x werden entfernt. Die Abfrage übernimmt das Gateway.
- Die Funktionen `JCD_Wakeup` und `JCD_SendCommand` sind entfernt. Verwenden Sie stattdessen die Variablen-Aktionen.
- Die Funktionen `JCD_RefreshData` und `JCD_TestConnection` bleiben erhalten.

### 5. Status-Codes

| Code | Bedeutung |
|------|-----------|
| 102 | Aktiv |
| 202 | Falscher Geräte-Typ erkannt |
| 203 | Das Gerät ist nicht erreichbar |
| 204 | Gerät nicht gefunden |
| 205 | Die Angaben sind noch unvollständig (Gerätetyp oder Gerätenummer fehlt) |
| 206 | Kein Cloud-Gateway verbunden |
| 207 | Cloud-Gateway nicht erreichbar |

### 6. PHP-Befehlsreferenz

`boolean JCD_RefreshData(integer $InstanzID);`
Fordert beim Gateway eine Aktualisierung aller Geräte an. Liefert `true`, wenn das Gateway die Anfrage angenommen hat.

`boolean JCD_TestConnection(integer $InstanzID);`
Prüft die Verbindung über das Gateway. Liefert `true` bei Erfolg.

Beispiel:

```php
JCD_RefreshData(12345);
```

Variablen werden über `RequestAction` gesteuert, zum Beispiel:

```php
RequestAction(IPS_GetObjectIDByIdent('waterStop', 12345), true);
```
