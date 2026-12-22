# JuControlConfigurator

## Deutsch

Konfigurator-Modul (`type: 4`, Prefix `JCC`) zum Auflisten und Anlegen von `JuControlDevice`-Instanzen am verbundenen `JuControlCloudGateway`.

### Funktionsumfang
- Fragt die Geräteliste über den DataFlow vom verbundenen Gateway ab (inkl. Button **„Geräte neu laden“**)
- Zeigt für jedes Gerät **Name**, **Seriennummer**, **Gerätetyp**, **Familie**, **Status** und **Transport** an
- Erkennt bestehende `JuControlDevice`-Instanzen am selben Parent anhand der Seriennummer (keine Duplikate)
- Listet auch Instanzen am selben Parent auf, die die Cloud nicht meldet, ohne Seriennummer oder mit doppelt vergebener Seriennummer (rot dargestellt)
- Bietet 1-Klick-Anlage für unterstützte Enthärter (`i-soft safe`, `i-soft SAFE+`, `i-soft K SAFE+`, `i-soft plus`)
- Listet noch nicht unterstützte Familien (`i-soft PRO`, `SOFTwell`, `ZEWA i-SAFE`, `i-dos`) transparent als *„Nicht unterstützt (geplant)“*

---

## English

Configurator module (`type: 4`, prefix `JCC`) for listing and creating `JuControlDevice` instances on a connected `JuControlCloudGateway`.

### Features
- Fetches the device list from the connected gateway via DataFlow (including a **“Reload devices”** button)
- Displays **Name**, **Serial Number**, **Device Type**, **Family**, **Status**, and **Transport**
- Matches existing `JuControlDevice` instances on the same parent by serial number (no duplicates)
- Also lists instances on the same parent that the cloud does not report, or that have no or a duplicate serial number (shown in red)
- Provides 1-click creation for supported softeners (`i-soft safe`, `i-soft SAFE+`, `i-soft K SAFE+`, `i-soft plus`)
- Displays unsupported families (`i-soft PRO`, `SOFTwell`, `ZEWA i-SAFE`, `i-dos`) transparently as *“Not supported (planned)”*
