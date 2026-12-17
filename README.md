# BluOS-Player und NAD-Receiver für IP-Symcon

Die Bibliothek enthält zwei Module:

- **BluOSPlayer**: steuert Bluesound- und andere BluOS-Player (NAD, DALI, PSB, Monitor Audio …) direkt im lokalen Netz über die BluOS-Schnittstelle (HTTP, Port 11000). Es braucht weder Cloud noch Konto. Lege pro Player eine Instanz an.
- **NADReceiver**: steuert den Verstärkerteil eines NAD-AV-Receivers (z. B. T778) und stellt den Klangmodus je Quelle automatisch ein, etwa Enhanced Stereo bei BluOS. Siehe Abschnitt „NAD-Receiver“ weiter unten.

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

- **Große, breite Kachel:** links der Player, rechts die Reiter „Favoriten“, „Musik“, „Liste“ und „Räume“.
- **Hohe, schmale Kachel:** unten eine Symbolleiste mit Player, Favoriten, Musik, Liste und Räume.
- **Flache Kachel:** Mini-Cover im Kopf, darunter Tasten und Lautstärke.
- **Kleine Kacheln (z. B. iPhone 1×1 oder 2×1):** nur Status, Ein/Aus und Wiedergabetasten. Die volle Bedienung öffnest du über die Vergrößern-Taste von Symcon.

Den Raumnamen zeigt Symcon als Kacheltitel an, die Kachel hält die von Symcon vorgegebenen Ränder für Titel und Vergrößern-Taste frei. Auf iPhone und iPad sind die Bedienflächen automatisch größer. Benötigt wird iOS/iPadOS 16.2 oder neuer.

### Kopfzeile

- **Raumname und Status**, z. B. „Gruppe mit Küche“.
- **Bewegungsmelder-Taste** (Männchen, nur wenn ein Bewegungsmelder eingestellt ist): zeigt den Countdown bis zum Auto-Aus, z. B. „20′“. Antippen pausiert das Auto-Aus bis morgen früh 4 Uhr („Pause“), erneutes Antippen aktiviert es wieder.
- **Sleep-Timer** (Mond): antippen schaltet durch 15 → 30 → 60 → 90 Minuten → aus. Die Zahl zeigt die Restzeit. Nach Ablauf wird der Player ausgeschaltet (in Gruppen gilt die Einstellung „Ausschalten, wenn gruppiert“).
- **Einstellungen** (Zahnrad): siehe unten
- **Ein/Aus**

### Einstellungen in der Kachel (Zahnrad)

- **Einschaltlautstärke:** Schalter an, Lautstärke per Regler wählen oder **„Aktuelle Lautstärke übernehmen“** antippen. Beim Einschalten über Symcon (Kachel, Variable, Skript, KNX) stellt der Player diese Lautstärke ein.
- **Auch bei Start aus BluOS-App oder Spotify:** Die Einschaltlautstärke gilt dann auch, wenn die Musik außerhalb von Symcon startet, z. B. in der BluOS-App, per Spotify Connect oder über die Tasten am Gerät. Gemeint ist der Wechsel von „aus“ (Stopp/Pause) zu „spielt“. Drehst du danach lauter, bleibt das so, bis der Player wieder aus war.

Die Einstellung gilt je Player und steht auch in den Einstellungen der Instanz unter „Ein- und Ausschalten“. Beide Stellen zeigen denselben Wert.

### Player

Cover, Titel, Fortschrittsbalken mit Zeitanzeige (antippen zum Spulen, soweit die Quelle das erlaubt), Zufall, Zurück, Play/Pause, Weiter, Wiederholen (aus → alle → Titel) und Lautstärke. Bei Radio, Spotify und Eingängen sind Zufall und Wiederholen ausgegraut, weil es dort keine Warteschlange gibt.

### Musik: Radio, Amazon Music, Spotify und mehr

Unter **Musik** stöberst und suchst du direkt in allen Diensten, die du in der BluOS-App verknüpft hast, z. B. TuneIn-Radio, Radio Paradise, Amazon Music, TIDAL, Qobuz, Deezer oder deiner Musikbibliothek. Was dort erscheint, liefert der Player selbst. Du siehst also dieselben Dienste wie in der BluOS-App.

- Antippen öffnet einen Eintrag, die runde Play-Taste spielt ihn sofort (z. B. ein ganzes Album).
- Ein einzelner Titel startet und danach läuft das Album bzw. die Playlist weiter.
- Hat ein Dienst eine Suche, erscheint oben ein Suchfeld (z. B. Radiosender suchen bei TuneIn).
- **Eingänge** (Bluetooth, Optisch, HDMI ARC …) findest du ebenfalls hier.

**Spotify** läuft bei BluOS über Spotify Connect, der Player selbst kann Spotify nicht durchsuchen. Deshalb nutzt das Modul dafür das offizielle Symcon-Modul **„Spotify“** aus dem Module Store:

1. Spotify-Modul installieren, eine Instanz anlegen und mit deinem Spotify-Konto verbinden (Spotify Premium ist für die Fernsteuerung nötig).
2. In der BluOS-Instanz unter „Spotify (optional)“ diese Spotify-Instanz auswählen.
3. Falls der Player in der Spotify-App anders heißt als in BluOS, den Namen dort eintragen.
4. Den Player einmal in der Spotify-App als Lautsprecher auswählen, damit Spotify ihn kennt.

Danach erscheint unter „Musik“ ganz oben **Spotify** mit deinen Playlists, gespeicherten Alben und der Spotify-Suche. Abgespielt wird immer auf dem Player der jeweiligen Kachel.

### Liste (Warteschlange)

Zeigt die Titel der aktuellen Warteschlange, der laufende Titel ist markiert. Antippen springt zu diesem Titel. Die Liste aktualisiert sich bei jedem Titelwechsel.

### Meine Favoriten (Symcon-Favoriten)

BluOS-Presets lassen sich nur in der BluOS-App anlegen, das schreibt BluOS so vor. Deshalb hat das Modul zusätzlich eine eigene Favoritenliste:

- **Unter „Musik“** steht neben jedem abspielbaren Eintrag ein **Stern ☆**: Radiosender, Alben, Playlists, Spotify-Playlists, Eingänge … Antippen speichert ihn mit Bild als Favorit.
- **Unter „Favoriten“** speichert **„Aktuellen Sender speichern“** den gerade laufenden Radiosender, Stream oder Eingang. Bei Alben und Playlists aus der Warteschlange geht das nicht, die speicherst du über den Stern unter „Musik“.
- Deine Favoriten erscheinen im Reiter „Favoriten“ unter **„Meine Favoriten“**, darunter folgen die BluOS-Presets.
- **Bearbeiten:** Pfeile verschieben, ✕ löscht, Antippen des Namens benennt um.
- Zusätzlich gibt es die Variable **„Symcon-Favorit“** (Auswahl startet den Favoriten) für Skripte, Ereignisse und Sprachassistenten.

Über das **⋯-Menü** neben einem Eintrag unter „Musik“ erreichst du die Aktionen des jeweiligen Dienstes, z. B. „Zu Favoriten hinzufügen“ (Favorit beim Dienst selbst, etwa bei TIDAL oder Deezer), „Als Nächstes spielen“ oder „Ans Ende der Warteschlange“. Welche Aktionen es gibt, entscheidet der Dienst.

### Welche Favoriten auf der Kachel erscheinen

In den Einstellungen der Instanz findest du unter **„Kachel: Favoriten-Auswahl“** eine Liste aller Favoriten des Players:

- **Haken setzen:** Der Favorit erscheint auf der Kachel, ohne Haken bleibt er verborgen.
- **Reihenfolge:** Zeilen per Ziehen verschieben, so sortiert erscheinen die Favoriten auf der Kachel.
- **Eigener Name:** Optional einen kürzeren Namen für die Kachel eintragen, z. B. „Jazz“ statt „Jazz-Radio“. In der BluOS-App bleibt der Name unverändert.
- **Neue Favoriten:** Legst du in der BluOS-App einen Favoriten an, erscheint er automatisch am Ende der Liste und auf der Kachel. Das kannst du mit „Neue Favoriten automatisch anzeigen“ abschalten. Gelöschte Favoriten verschwinden von selbst.
- **Neu laden:** „Favoriten vom Player neu laden“ holt die aktuelle Liste sofort.

Solange du nichts einstellst, zeigt die Kachel alle Favoriten in der Reihenfolge der BluOS-App. Die Auswahl gilt nur für die Kachel. Die Variable „Favorit“ und Skripte können weiterhin alle Favoriten starten. Auch „Favorit beim Einschalten“ wählst du jetzt per Name aus einer Liste.

### Räume

- **Schalter** pro Raum: Raum zur Gruppe dazuschalten oder herausnehmen.
- **Lautstärkeregler und Stumm** pro Raum: So machst du z. B. vom Wohnzimmer aus die Küche leiser, egal ob gruppiert oder nicht.
- **Lautstärke ganze Gruppe** (− / +): alle Räume der Gruppe gemeinsam leiser oder lauter, erscheint nur bei einer Gruppe.
- **Alle Räume:** Alle Player spielen die Musik dieser Gruppe bzw. dieses Raums.
- **Gruppe auflösen** bzw. **Gruppe verlassen** trennt wieder.

Die Bilder (Cover und Favoriten) holt das Modul selbst vom Player und schickt sie verkleinert an die Kachel. Deshalb funktioniert die Kachel auch über den Fernzugriff, ohne dass dein Handy den Player direkt erreichen muss.

Die Variablen bleiben trotzdem erhalten. Damit funktionieren Skripte, Ereignisse, Sprachassistenten und Bewegungsmelder weiter.

## KNX: Favoriten per Nummer starten

Ein KNX-Taster oder eine Visualisierung sendet einen 1-Byte-Wert (0–255) auf eine Gruppenadresse, und der Player startet den Favoriten mit dieser Nummer.

1. In Symcon unter dem KNX-Gateway eine **KNX-Instanz (EIS 6 / DPT 5.010, 1 Byte ohne Vorzeichen, 0–255)** für die Gruppenadresse anlegen.
2. In der BluOS-Instanz unter **„KNX: Favoriten per Nummer starten“** die Variable dieser KNX-Instanz auswählen.
3. **Nummerierung** wählen:
   - *Reihenfolge wie in der Kachel* (Standard): 1, 2, 3 … zählt erst „Meine Favoriten“, dann die BluOS-Presets, genau wie sie auf der Kachel stehen. Ausgeblendete Favoriten zählen nicht mit.
   - *Preset-ID aus der BluOS-App*: Nummer = Speicherplatz des Presets in BluOS.
   - *Position in „Meine Favoriten“*: nur die Symcon-Favoriten, 1 = erster.
4. **Wert 0** schaltet den Player aus (abschaltbar). Nummern ohne Favorit werden ignoriert und im Debug-Fenster vermerkt.

Jedes Telegramm startet den Favoriten, auch wenn derselbe Wert zweimal hintereinander kommt. War der Player aus, gilt vorher die Einschaltlautstärke. Die aktuelle Zuordnung „Nummer → Favorit“ steht in der Instanz unten in der Liste **„Nummern für KNX“**. Auf der Kachel trägt jeder Favorit seine Nummer als kleines Abzeichen, solange eine KNX-Variable eingestellt ist.

Tipp: Wenn du die Reihenfolge auf der Kachel änderst, ändern sich bei der Standard-Nummerierung auch die Nummern. Für feste Nummern auf KNX-Tastern ist „Preset-ID aus der BluOS-App“ am stabilsten.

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
- **Favorit beim Einschalten**: Auswahl per Name aus den Favoriten des Players.
- **Einschaltlautstärke** (0 = nicht ändern) und **„auch bei Start aus BluOS-App, Spotify o. Ä.“**: siehe „Einstellungen in der Kachel“.
- **Ausschalten bedeutet**: Stopp oder Pause.
- **Ausschalten, wenn gruppiert**:
  - *Nur diesen Player aus der Gruppe lösen* (Standard): Die anderen Räume spielen weiter. Ausnahme: Schaltest du in einer Zweiergruppe den Master aus, endet die Musik auch im zweiten Raum, weil die Quelle am Master hängt. Ab drei Playern übernehmen die übrigen die Gruppe.
  - *Ganze Gruppe stoppen*
- **KNX**: siehe „KNX: Favoriten per Nummer starten“.
- **Spotify (optional)**: Spotify-Instanz und ggf. Name des Players in Spotify (siehe oben).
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
BLUOS_SetSleepTimer(12345, 30);      // in 30 Minuten ausschalten, 0 = Sleep-Timer aus
BLUOS_PauseMotionOff(12345, true);   // Auto-Aus per Bewegungsmelder bis morgen 4 Uhr pausieren
BLUOS_Seek(12345, 90);               // im Titel auf 1:30 springen
BLUOS_PlayQueueItem(12345, 0);       // ersten Titel der Warteschlange spielen
BLUOS_SetRepeat(12345, 1);           // 0 = aus, 1 = alle, 2 = Titel
BLUOS_SetShuffle(12345, true);
BLUOS_AddFavorite(12345, 'Radio Bob', '/Play?url=TuneIn%3As12345', '');  // Symcon-Favorit anlegen (Name, Abspiel-Pfad, Bild)
echo BLUOS_GetFavoriteList(12345);   // Symcon-Favoriten als JSON (id, name, url)
BLUOS_PlayFavorite(12345, 'a1b2c3d4e5');
BLUOS_RenameFavorite(12345, 'a1b2c3d4e5', 'Bob');
BLUOS_MoveFavorite(12345, 'a1b2c3d4e5', -1);
BLUOS_DeleteFavorite(12345, 'a1b2c3d4e5');
echo BLUOS_GetPresetList(12345);
BLUOS_SetPowerOnVolume(12345, 20, true); // Einschaltlautstärke 20 %, auch bei Start aus der BluOS-App (0 = aus)
BLUOS_StartFavoriteNumber(12345, 3);     // Favorit Nr. 3 wie per KNX, 0 = ausschalten
echo BLUOS_GetFavoriteNumbers(12345);    // Zuordnung Nummer → Favorit als JSON
BLUOS_Update(12345);
```

## Hinweise

- **Kein echtes Standby:** Die BluOS-Schnittstelle kennt keinen Befehl zum Ein- oder Ausschalten. „Aus“ bedeutet deshalb Stopp oder Pause. Die Player gehen danach von selbst in ihren Ruhemodus.
- **Favoriten anlegen:** Presets kannst du nur in der BluOS-App anlegen oder löschen.
- **Gruppen-Lautstärke:** Lautstärke und Stumm gelten für jeden Player einzeln. Die ganze Gruppe änderst du in der Kachel unter „Räume“ oder per `BLUOS_ChangeGroupVolume` an der Master-Instanz.
- **Musikdienste:** Unter „Musik“ erscheinen nur Dienste, die in der BluOS-App verknüpft sind. Amazon Music muss also vorher in der BluOS-App angemeldet sein. Aufbau und Suche liefert jeder Dienst selbst, deshalb sieht es je nach Dienst etwas unterschiedlich aus.
- **Spotify-Fehlermeldung „Spotify kennt den Player noch nicht“:** Wähle den Player einmal in der Spotify-App als Lautsprecher aus, oder trage unter „Spotify (optional)“ den Namen ein, den die Spotify-App für den Player anzeigt.
- **Bilder in „Musik“:** Bilder aus dem Internet (https) lädt dein Gerät direkt, lokale Bilder vom Player und unverschlüsselte Senderlogos liefert das Modul verkleinert mit aus.
- **Cover von Streamingdiensten:** Diese Cover lädt Symcon teilweise direkt aus dem Internet. Der Symcon-Server braucht dafür Internetzugang.
- **Fehlersuche:** Öffne bei Problemen das Debug-Fenster der Instanz. Dort siehst du alle Anfragen und Antworten. Zum Test kannst du im Browser `http://<IP>:11000/Status` aufrufen.

---

# NAD-Receiver (Modul „NADReceiver“)

Für NAD-AV-Receiver mit Netzwerkanschluss, z. B. **T778** (auch T777, T787, T758 V3 u. a. mit dem gleichen Protokoll). Gesteuert wird der Verstärkerteil: Ein/Aus, Quelle, Lautstärke, Stumm, Klangmodus, Dirac Live, Bass/Höhen und Zone 2. Den eingebauten BluOS-Teil des T778 steuerst du wie jeden anderen Player mit einer **BluOSPlayer**-Instanz.

## Einrichtung

1. **Steuerung im Standby am Receiver einschalten.** Sonst lässt sich der Receiver aus dem Standby nicht über das Netzwerk einschalten. Das geht am Gerät (Setup-Menü) oder nach dem ersten Verbinden über die Schaltfläche **„Netzwerk-Standby am Receiver aktivieren“** in der Instanz (Befehl `Main.ControlStandby=On`).
2. **Instanz „NADReceiver“ anlegen.** Symcon legt automatisch einen **Client Socket** dazu an. Trage die IP-Adresse des Receivers ein, Port 23 ist voreingestellt. IP und Port übernimmt das Modul in den Client Socket.
3. **Unter „Kopplung mit BluOS“** die BluOSPlayer-Instanz des T778 auswählen.
4. **Optional unter „Automatik je Quelle: Klangmodus, Dirac, Einschaltlautstärke“** pro Quelle Klangmodus, Dirac-Filter und Einschaltlautstärke festlegen.

Die Quellennamen liest das Modul aus dem Receiver. Deaktivierte Quellen werden ausgeblendet.

## Automatik: Klangmodus und Dirac je Quelle

Pro Quelle legst du fest, welcher **Klangmodus** und welcher **Dirac-Live-Filter** (aus, Filter 1–3 oder „nicht ändern“) automatisch eingestellt werden. Beispiel: BluOS → Enhanced Stereo mit Dirac Filter 2, TV → Dolby Surround mit Filter 1, Plattenspieler → Stereo ohne Dirac. **Ohne eigene Einstellung gilt: BluOS → Enhanced Stereo, Dirac unverändert.** Die BluOS-Quelle erkennt das Modul am Namen, du kannst sie aber auch fest auswählen.

Einstellen geht auf zwei Wegen:
- in den Einstellungen der Instanz in der Liste „Regeln je Quelle“ (Spalten „Klangmodus“ und „Dirac Live“), oder
- direkt in der Kachel: Klangmodus und Dirac-Filter wählen, dann **„Für BluOS merken“** antippen. Die Taste erscheint, sobald die aktuelle Einstellung von der gespeicherten Regel abweicht.

Klangmodus und Dirac werden gesetzt:
- beim Umschalten auf die Quelle (nach einer kurzen Verzögerung, Standard 2 Sekunden, damit der Receiver das Signal erkannt hat),
- beim Einschalten des Receivers,
- wenn die BluOS-Wiedergabe startet,
- nach einem Wechsel des Audioformats (z. B. 44,1 → 96 kHz), weil der Receiver dabei oft auf seinen Standardmodus zurückspringt.

**Ausnahme:** Änderst du Klangmodus oder Dirac-Filter selbst über Symcon, bleibt deine Wahl bis zum nächsten Quellwechsel bestehen.

**BluOS-Wiedergabe schaltet ein und um:** Startet auf dem BluOS-Teil die Wiedergabe (App, Favorit, Spotify Connect …), schaltet das Modul den Receiver ein, wechselt auf die BluOS-Quelle und setzt Klangmodus und Dirac-Filter der BluOS-Regel. Abschaltbar in der Instanz.

## Einschaltlautstärke je Quelle

In derselben Liste hat jede Quelle die Spalte **„Einschaltlautstärke (dB)“**, z. B. BluOS −35, TV −28,5, Plattenspieler −30. Leer heißt: Lautstärke nicht ändern. Erlaubt sind −92 bis +19 dB in 0,5-dB-Schritten, Komma oder Punkt sind egal. Die „Höchste erlaubte Lautstärke“ der Instanz gilt auch hier.

Gesetzt wird die Lautstärke:
- beim **Einschalten des Receivers** (Kachel, Skript, Fernbedienung, Taste am Gerät), und zwar die der Quelle, die danach aktiv ist,
- beim **Einschalten durch BluOS-Wiedergabe** erst nach dem Umschalten auf die BluOS-Quelle, also mit dem BluOS-Wert,
- optional auch bei jedem **Umschalten der Quelle** im laufenden Betrieb (Haken „Einschaltlautstärke auch beim Umschalten auf die Quelle setzen“, Standard aus).

In der Kachel steht unter der Lautstärke „Einschaltlautstärke für BluOS: −31,5 dB“. **„Auf −27 dB ändern“** speichert die gerade eingestellte Lautstärke für die aktuelle Quelle, **„Entfernen“** löscht den Wert. Ist noch keiner gespeichert, heißt die Taste „Aktuelle übernehmen: −27 dB“.

## Kachel

- **Kopf:** aktuelle Quelle und Klangmodus, Ein/Aus
- **Lautstärke** in dB mit − / +, Regler und Stumm. Daneben das Audioformat, z. B. „PCM · 44.1 kHz · 2/0.0“. Darunter die Einschaltlautstärke der aktuellen Quelle (siehe oben).
- **Quelle:** alle aktiven Quellen als Tasten
- **Klangmodus:** alle Modi als Tasten. Der Modus der Automatik für die aktuelle Quelle ist gestrichelt umrandet, darunter steht die Regel, z. B. „Automatik für BluOS: Enhanced Stereo · Dirac Filter 2“.
- **Klang:** Dirac Live (aus, Filter 1–3, der Filter der Regel ist gestrichelt umrandet), Bass, Höhen
- **Zone 2** (wenn aktiviert): ein/aus, Quelle, Lautstärke, Stumm

Kleine Kacheln zeigen nur Ein/Aus und die Lautstärke.

## Befehle für Skripte

```php
NAD_SetPower(23456, true);
NAD_SetSource(23456, 1);
NAD_SetVolume(23456, -32.5);             // dB, begrenzt auf „Höchste erlaubte Lautstärke“
NAD_SetMute(23456, false);
NAD_SetListeningMode(23456, 'EnhancedStereo');
NAD_SetDirac(23456, 2);                  // 0 = aus, 1–3 = Filter
NAD_SetSourceRule(23456, 1, 'EnhancedStereo', 2);  // Regel für Quelle 1 speichern ('' bzw. -1 = nicht ändern)
NAD_SetSourceVolume(23456, 1, '-35');   // Einschaltlautstärke für Quelle 1 in dB ('' = keine)
NAD_ApplySourceMode(23456);              // Regel der aktuellen Quelle jetzt anwenden
NAD_SendCommand(23456, 'Main.Sleep=30'); // beliebiger NAD-Befehl
NAD_RequestStatus(23456);
NAD_EnableNetworkStandby(23456);
```

Klangmodi im Protokoll: `None` (Stereo ohne Bearbeitung), `EnhancedStereo`, `StereoDownmix`, `AnalogBypass`, `EARS`, `DolbySurround`, `NeuralX`, `ProLogic`, `PLIIMovie`, `PLIIMusic`, `SurroundEX`, `NEO6Cinema`, `NEO6Music`. Welche davon dein Receiver anbietet, hängt von Modell, Firmware und Eingangssignal ab. Nicht unterstützte Modi ignoriert der Receiver.

## Hinweise

- **Receiver ganz aus:** Ist „Steuerung im Standby“ aus, schließt der Receiver im Standby die Netzwerkverbindung. Die Instanz zeigt dann „Keine Verbindung“. Schaltet er sich wieder ein (z. B. weil BluOS-Wiedergabe startet), verbindet sich das Modul automatisch neu und setzt den Klangmodus.
- **Nur eine Verbindung:** Manche NAD-Receiver erlauben nur eine Telnet-Verbindung gleichzeitig. Läuft parallel eine andere Steuerung (z. B. Home Assistant) auf Port 23, kann eine von beiden die Verbindung verlieren.
- **Fehlersuche:** Das Debug-Fenster der Instanz zeigt jeden gesendeten Befehl und jede Rückmeldung des Receivers.
