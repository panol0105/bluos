# BluOS-Player für IP-Symcon

Steuert Bluesound- und andere BluOS-Player (NAD, DALI, PSB, Monitor Audio …) direkt im lokalen Netz über die BluOS-Schnittstelle (HTTP, Port 11000). Es braucht weder Cloud noch Konto. Lege pro Player eine Instanz an.

Voraussetzung: Symcon ab 7.1 (eigene Kachel per HTML-SDK), ausgelegt für Symcon 9.x.

## Funktionen

| Variable | Bedeutung |
|---|---|
| Ein/Aus | **Ein:** setzt eine Pause fort, sonst wird der eingestellte Standard-Favorit gestartet, sonst die letzte Quelle, sonst der erste Favorit. **Aus:** Stopp oder Pause, je nach Einstellung. |
| Wiedergabe | Zurück / Stopp / Play / Pause / Weiter. Bei Radiostreams wird „Weiter“ über die Aktions-URL des Senders ausgeführt. |
| Lautstärke, Stumm | Gilt nur für diesen Player, auch wenn er in einer Gruppe ist. |
| Favorit | Auswahlliste mit den Presets aus der BluOS-App. Die Liste wird automatisch neu eingelesen, wenn du in der App Presets änderst. |
| Gruppe | „Einzeln“ / „Gruppen-Master“ / „mit Küche“ usw. Wählst du einen Player aus, der selbst schon Mitglied einer Gruppe ist, landet dieser Player automatisch in derselben Gruppe. |
| Gruppenmitglieder | Info-Text, z. B. „Master für: Küche, Bad“. |
| Titel, Interpret, Album / Info, Quelle | Metadaten des laufenden Titels |
| Wiederholen, Zufall | Wiederholungs- und Zufallsmodus der Warteschlange |
| Cover (Bild) | Albumcover bzw. Senderlogo als Bild-Medienobjekt |

## Eigene Kachel

Jede Player-Instanz bringt eine eigene Kachel für die Kachel-Visualisierung mit. Ziehe dafür einfach die Instanz (oder einen Link darauf) in die Visualisierung. Die Kachel nutzt die Farben deines Symcon-Themes, funktioniert also hell wie dunkel, und passt sich der Kachelgröße an:

- **Große, breite Kachel:** links der Player mit Cover, Titel, Fortschritt, Tasten und Lautstärke, rechts umschaltbar „Favoriten“ (Raster mit Bildern) oder „Räume“.
- **Hohe, schmale Kachel:** unten die Reiter „Player“, „Favoriten“ und „Räume“.
- **Flache Kachel:** Mini-Cover im Kopf, darunter Tasten und Lautstärke.

Im Kopf siehst du Raumname, Gruppenstatus (z. B. „Gruppe mit Küche“) und, wenn der Bewegungsmelder gerade herunterzählt, „Auto-Aus in 12 min“. Rechts sitzt die Ein/Aus-Taste.

Unter **Räume** schaltest du andere Räume per Schalter dazu oder weg. „Gruppe auflösen“ bzw. „Gruppe verlassen“ trennt alles wieder.

Die Bilder (Cover und Favoriten) holt das Modul selbst vom Player und schickt sie verkleinert an die Kachel. Deshalb funktioniert die Kachel auch über den Fernzugriff, ohne dass dein Handy den Player direkt erreichen muss.

Die Variablen bleiben trotzdem erhalten. Damit funktionieren Skripte, Ereignisse, Sprachassistenten und Bewegungsmelder weiter.

## Installation

**Variante A: eigenes Git-Repository (empfohlen)**
1. Lade den Ordner `BluOS` in ein (privates) GitHub- oder GitLab-Repository hoch.
2. Füge in Symcon unter *Kern Instanzen → Modules* (Module Control) die Repository-URL hinzu.

**Variante B: lokal kopieren**
1. Kopiere den Ordner `BluOS` in das Modulverzeichnis von Symcon:
   - Linux / SymBox: `/var/lib/symcon/modules/`
   - Windows: `C:\ProgramData\Symcon\modules\`
2. Starte den Symcon-Dienst neu.

Lege danach pro Player über *Instanz hinzufügen* die Instanz „BluOSPlayer“ an und trage die IP-Adresse ein. **Wichtig:** Richte im Router für jeden Player eine feste IP-Adresse (DHCP-Reservierung) ein. Die IP-Adressen findest du in der BluOS-App unter *Einstellungen → Diagnose*.

## Einstellungen

- **Aktualisierungsintervall** (Standard 10 s): Nach jedem Befehl wird der Status ohnehin nach etwa 1,5 s neu gelesen.
- **Favorit beim Einschalten**: Preset-ID (die Schaltfläche „Favoriten neu einlesen“ zeigt alle IDs an).
- **Ausschalten bedeutet**: Stopp oder Pause.
- **Ausschalten, wenn gruppiert**:
  - *Nur diesen Player aus der Gruppe lösen* (Standard): Die anderen Räume spielen weiter. Ausnahme: Schaltest du in einer Zweiergruppe den Master aus, endet die Musik auch im zweiten Raum, weil die Quelle am Master hängt. Ab drei Playern übernehmen die übrigen die Gruppe.
  - *Ganze Gruppe stoppen*
- **Bewegungsmelder**: Boolean-Variable (Bewegung oder Präsenz) und Nachlaufzeit in Minuten. Läuft Musik und es gibt so lange keine Bewegung, wird der Player ausgeschaltet; gilt eine Gruppe, gilt die Regel oben. Optional:
  - „invertiert“, falls dein Melder `false` bei Bewegung liefert
  - „bei erneuter Bewegung wieder einschalten“, das greift nur, wenn der Bewegungsmelder vorher ausgeschaltet hat

## Befehle für Skripte

```php
BLUOS_PowerOn(12345);
BLUOS_PowerOff(12345);
BLUOS_PlayPreset(12345, 3);          // Favorit mit ID 3
BLUOS_SetVolume(12345, 25);
BLUOS_SetMute(12345, true);
BLUOS_Play(12345); BLUOS_Pause(12345); BLUOS_Stop(12345); BLUOS_Next(12345); BLUOS_Previous(12345);
BLUOS_JoinGroup(12345, 23456);       // 12345 spielt mit 23456 (bzw. dessen Gruppe)
BLUOS_AddPlayer(23456, 12345);       // dasselbe, von der Master-Seite aus
BLUOS_RemovePlayer(23456, 12345);    // 12345 aus der Gruppe nehmen
BLUOS_GroupAll(23456);               // alle Player zu 23456 hinzufügen ("Party-Modus")
BLUOS_LeaveGroup(12345);             // verlassen bzw. als Master die Gruppe auflösen
BLUOS_ChangeGroupVolume(23456, 2);   // ganze Gruppe +2 dB (Master-Instanz verwenden)
echo BLUOS_GetPresetList(12345);
BLUOS_Update(12345);
```

## Hinweise

- **Kein echtes Standby:** Die BluOS-Schnittstelle kennt keinen Befehl zum Ein- oder Ausschalten. „Aus“ bedeutet deshalb Stopp oder Pause. Die Player gehen danach von selbst in ihren Ruhemodus.
- **Favoriten anlegen:** Presets kannst du nur in der BluOS-App anlegen oder löschen.
- **Gruppen-Lautstärke:** Lautstärke und Stumm gelten für jeden Player einzeln. Die Lautstärke der ganzen Gruppe änderst du mit `BLUOS_ChangeGroupVolume` an der Master-Instanz.
- **Cover von Streamingdiensten:** Diese Cover lädt Symcon teilweise direkt aus dem Internet. Der Symcon-Server braucht dafür Internetzugang.
- **Fehlersuche:** Öffne bei Problemen das Debug-Fenster der Instanz. Dort siehst du alle Anfragen und Antworten. Zum Test kannst du im Browser `http://<IP>:11000/Status` aufrufen.
