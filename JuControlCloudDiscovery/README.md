# JuControlCloudDiscovery

Discovery-Modul (`type: 5`) für die JUDO JuControl Cloud (`myjudo.eu` / `my-judo.com:8124`).

## Funktionsweise

Da die JUDO Cloud keine anonyme Geräteliste ohne Anmeldung bereitstellt, werden im Discovery-Formular einmalig die `myjudo.eu`-Zugangsdaten eingegeben. Nach Klick auf **„JUDO Cloud durchsuchen“** meldet sich das Modul an der Cloud an, listet das gefundene Konto mit allen erkannten Geräten auf und legt per 1-Klick-Erstellung automatisch das **JuControlCloudGateway** und den verbundenen **JuControlConfigurator** an.

Bereits vorhandene `JuControlCloudGateway`- und `JuControlConfigurator`-Instanzen werden automatisch erkannt und zugeordnet.
