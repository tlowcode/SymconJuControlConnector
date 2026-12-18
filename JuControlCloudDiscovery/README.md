# JuControlCloudDiscovery

## Deutsch

Discovery-Modul (`type: 5`, Prefix `JCDD`) für die JUDO JuControl Cloud (`myjudo.eu` / `my-judo.com:8124`).

### Funktionsweise
Da die JUDO Cloud keine anonyme Geräteliste ohne Anmeldung bereitstellt, werden im Formular einmalig die `myjudo.eu`-Zugangsdaten eingegeben. Nach Klick auf **„JUDO Cloud durchsuchen“** meldet sich das Modul an der Cloud an, listet das gefundene Konto mit allen erkannten Geräten auf und legt per 1-Klick-Erstellung automatisch das **JuControlCloudGateway** und den verbundenen **JuControlConfigurator** an.

Bereits vorhandene `JuControlCloudGateway`- und `JuControlConfigurator`-Instanzen werden automatisch erkannt und zugeordnet, sodass keine Duplikate entstehen.

### Eigenschaften
| Eigenschaft | Typ | Beschreibung |
|---|---|---|
| `Username` | String | Benutzername für `myjudo.eu` |
| `Password` | String | Passwort für `myjudo.eu` |
| `EnableOptiSoftRelay` | Boolean | OptiSoft-Relay (`my-judo.com:8124`) für `i-soft plus` im anzulegenden Gateway aktivieren |

---

## English

Discovery module (`type: 5`, prefix `JCDD`) for the JUDO JuControl Cloud (`myjudo.eu` / `my-judo.com:8124`).

### How It Works
Because the JUDO Cloud does not expose an anonymous device list without authentication, enter your `myjudo.eu` credentials in the form, save, and click **“Search JUDO Cloud”**. The module logs in, lists your account with all detected devices, and provides a 1-click creation chain that automatically creates **JuControlCloudGateway** and connects a **JuControlConfigurator**.

Existing `JuControlCloudGateway` and `JuControlConfigurator` instances are automatically detected and matched to prevent duplicates.

### Properties
| Property | Type | Description |
|---|---|---|
| `Username` | String | `myjudo.eu` username |
| `Password` | String | `myjudo.eu` password |
| `EnableOptiSoftRelay` | Boolean | Enable OptiSoft relay (`my-judo.com:8124`) for `i-soft plus` in the created gateway |
