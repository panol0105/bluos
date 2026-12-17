<?php

declare(strict_types=1);

/**
 * BluOS Player für IP-Symcon
 *
 * Steuert einen BluOS-Player (Bluesound, NAD, DALI, PSB, ...) über die lokale
 * BluOS Custom Integration API (HTTP, Port 11000, XML-Antworten).
 *
 * Funktionen: Ein/Aus, Wiedergabe, Lautstärke, Stumm, Favoriten (Presets),
 * Cover als Bild-Medienobjekt, Gruppierung mehrerer Player, Abschaltung per
 * Bewegungsmelder.
 */
class BluOSPlayer extends IPSModule
{
    private const MODULE_ID = '{875FB144-EC7E-428F-80EA-7B5437AFF90D}';

    // Werte des Symcon-Profils ~PlaybackPreviousNext
    private const PB_PREV = 0;
    private const PB_STOP = 1;
    private const PB_PLAY = 2;
    private const PB_PAUSE = 3;
    private const PB_NEXT = 4;

    // Werte des Symcon-Profils ~Repeat
    private const REPEAT_OFF = 0;
    private const REPEAT_ALL = 1;
    private const REPEAT_ONE = 2;

    public function Create()
    {
        parent::Create();

        // Verbindung
        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyInteger('Port', 11000);
        $this->RegisterPropertyInteger('UpdateInterval', 10);

        // Ein/Aus
        $this->RegisterPropertyInteger('DefaultPreset', 0);
        $this->RegisterPropertyInteger('PowerOnVolume', 0);          // 0 = Lautstärke nicht ändern
        $this->RegisterPropertyBoolean('PowerOnVolumeAlways', true); // auch bei Start aus BluOS-App, Spotify …
        $this->RegisterPropertyInteger('OffMode', 0);       // 0 = Stopp, 1 = Pause
        $this->RegisterPropertyInteger('GroupOffMode', 0);  // 0 = nur diesen Player aus Gruppe lösen, 1 = ganze Gruppe stoppen

        // Bewegungsmelder
        $this->RegisterPropertyInteger('MotionVariable', 0);
        $this->RegisterPropertyInteger('MotionDelay', 15);
        $this->RegisterPropertyBoolean('MotionInvert', false);
        $this->RegisterPropertyBoolean('MotionResume', false);

        // Kachel: Auswahl und Reihenfolge der Favoriten
        $this->RegisterPropertyString('TileFavorites', '[]');
        $this->RegisterPropertyBoolean('ShowNewFavorites', true);

        // Spotify über das Symcon-Spotify-Modul
        $this->RegisterPropertyInteger('SpotifyInstance', 0);
        $this->RegisterPropertyString('SpotifyDevice', '');

        // KNX: Favorit per 1-Byte-Wert (DPT 5.010) starten
        $this->RegisterPropertyInteger('KNXVariable', 0);
        $this->RegisterPropertyInteger('KNXMode', 0);       // 0 = Reihenfolge wie in der Kachel, 1 = BluOS-Preset-ID, 2 = Symcon-Favorit Nr.
        $this->RegisterPropertyBoolean('KNXZeroOff', true);

        // Interner Zustand
        $this->RegisterAttributeString('State', '');
        $this->RegisterAttributeString('CoverURL', '');
        $this->RegisterAttributeString('PresetPrid', '');
        $this->RegisterAttributeString('GroupSignature', '');
        $this->RegisterAttributeString('MasterAddress', '');   // "ip:port" wenn dieser Player Mitglied einer Gruppe ist
        $this->RegisterAttributeString('Slaves', '[]');        // [[ip, port], ...] wenn dieser Player Gruppen-Master ist
        $this->RegisterAttributeString('Actions', '{}');       // skip/back-URLs bei Streams
        $this->RegisterAttributeBoolean('AutoOff', false);     // wurde durch Bewegungsmelder ausgeschaltet
        $this->RegisterAttributeInteger('MotionPausedUntil', 0); // Auto-Aus pausiert bis (Unix-Zeit)
        $this->RegisterAttributeString('SymconFavorites', '[]');   // eigene Favoriten [{id, name, url, image, text2}]

        $this->RegisterTimer('Update', 0, 'BLUOS_Update($_IPS[\'TARGET\']);');
        $this->RegisterTimer('MotionOff', 0, 'BLUOS_MotionTimeout($_IPS[\'TARGET\']);');
        $this->RegisterTimer('SleepOff', 0, 'BLUOS_SleepTimeout($_IPS[\'TARGET\']);');

        // Eigene Kachel (HTML-SDK)
        $this->SetVisualizationType(1);
    }

    public function Destroy()
    {
        parent::Destroy();

        // Profile nur entfernen, wenn die Instanz wirklich gelöscht wurde
        if (!IPS_InstanceExists($this->InstanceID)) {
            foreach (['BLUOS.Presets.', 'BLUOS.Group.', 'BLUOS.SymconFav.'] as $prefix) {
                if (IPS_VariableProfileExists($prefix . $this->InstanceID)) {
                    IPS_DeleteVariableProfile($prefix . $this->InstanceID);
                }
            }
        }
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        foreach ($this->GetMessageList() as $senderID => $messages) {
            foreach ($messages as $message) {
                $this->UnregisterMessage($senderID, $message);
            }
        }
        $this->RegisterMessage(0, IPS_KERNELSTARTED);

        $this->CreateProfiles();

        $this->RegisterVariableBoolean('Power', 'Ein/Aus', '~Switch', 10);
        $this->EnableAction('Power');

        $this->RegisterVariableInteger('Playback', 'Wiedergabe', '~PlaybackPreviousNext', 20);
        $this->EnableAction('Playback');

        $this->RegisterVariableInteger('Volume', 'Lautstärke', $this->ProfileOr('~Volume', '~Intensity.100'), 30);
        $this->EnableAction('Volume');

        $this->RegisterVariableBoolean('Mute', 'Stumm', $this->ProfileOr('~Mute', '~Switch'), 40);
        $this->EnableAction('Mute');

        $this->RegisterVariableInteger('Preset', 'Favorit', 'BLUOS.Presets.' . $this->InstanceID, 50);
        $this->EnableAction('Preset');
        $this->RegisterVariableInteger('SymconFavorite', 'Symcon-Favorit', 'BLUOS.SymconFav.' . $this->InstanceID, 55);
        $this->EnableAction('SymconFavorite');
        $this->UpdateFavoriteProfile();

        $this->RegisterVariableInteger('Group', 'Gruppe', 'BLUOS.Group.' . $this->InstanceID, 60);
        $this->EnableAction('Group');

        $this->RegisterVariableString('GroupInfo', 'Gruppenmitglieder', '', 65);

        $this->RegisterVariableString('Title', 'Titel', $this->ProfileOr('~Song', ''), 70);
        $this->RegisterVariableString('Artist', 'Interpret', $this->ProfileOr('~Artist', ''), 80);
        $this->RegisterVariableString('Album', 'Album / Info', '', 90);
        $this->RegisterVariableString('Service', 'Quelle', '', 95);

        $this->RegisterVariableInteger('Repeat', 'Wiederholen', $this->ProfileOr('~Repeat', 'BLUOS.Repeat'), 100);
        $this->EnableAction('Repeat');

        $this->RegisterVariableBoolean('Shuffle', 'Zufall', $this->ProfileOr('~Shuffle', '~Switch'), 110);
        $this->EnableAction('Shuffle');

        $this->GetCoverMediaID();

        // Bewegungsmelder überwachen
        $this->SetTimerInterval('MotionOff', 0);
        $motionID = $this->ReadPropertyInteger('MotionVariable');
        if ($motionID > 0 && IPS_VariableExists($motionID)) {
            $this->RegisterMessage($motionID, VM_UPDATE);
            $this->RegisterReference($motionID);
        }
        $knxID = $this->ReadPropertyInteger('KNXVariable');
        if ($knxID > 0 && IPS_VariableExists($knxID)) {
            $this->RegisterMessage($knxID, VM_UPDATE);
            $this->RegisterReference($knxID);
        }
        $spotifyID = $this->ReadPropertyInteger('SpotifyInstance');
        if ($spotifyID > 0 && IPS_InstanceExists($spotifyID)) {
            $this->RegisterReference($spotifyID);
        }

        if (IPS_GetKernelRunlevel() != KR_READY) {
            return;
        }

        if (trim($this->ReadPropertyString('Host')) === '') {
            $this->SetTimerInterval('Update', 0);
            $this->SetStatus(104);
            return;
        }

        $this->WriteAttributeString('PresetPrid', '');
        $this->WriteAttributeString('CoverURL', '');
        $this->WriteAttributeString('GroupSignature', '');
        $this->UpdateGroupProfile();
        $this->Update();
        $this->PushTile(true);
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message == IPS_KERNELSTARTED) {
            $this->ApplyChanges();
            return;
        }

        if ($Message == VM_UPDATE && $SenderID == $this->ReadPropertyInteger('KNXVariable') && $SenderID > 0) {
            // Jede Aktualisierung zählt, auch der gleiche Wert erneut (Taster zweimal gedrückt)
            $this->StartFavoriteNumber((int) $Data[0]);
            return;
        }

        if ($Message == VM_UPDATE && $SenderID == $this->ReadPropertyInteger('MotionVariable')) {
            $this->HandleMotion($this->IsMotion($Data[0]), (bool) $Data[1]);
            return;
        }

        if ($Message == VM_UPDATE) {
            // Gruppe oder Ein/Aus eines anderen Players hat sich geändert -> Raumliste in der Kachel aktualisieren
            $this->PushTile();
        }
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'Power':
                $Value ? $this->PowerOn() : $this->PowerOff();
                break;

            case 'Playback':
                switch ((int) $Value) {
                    case self::PB_PREV:
                        $this->Previous();
                        break;
                    case self::PB_STOP:
                        $this->Stop();
                        break;
                    case self::PB_PLAY:
                        $this->Play();
                        break;
                    case self::PB_PAUSE:
                        $this->Pause();
                        break;
                    case self::PB_NEXT:
                        $this->Next();
                        break;
                }
                break;

            case 'Volume':
                $this->SetVolume((int) $Value);
                break;

            case 'Mute':
                $this->SetMute((bool) $Value);
                break;

            case 'Preset':
                $this->PlayPreset((int) $Value);
                break;

            case 'Group':
                $target = (int) $Value;
                if ($target == 0) {
                    $this->LeaveGroup();
                } elseif ($target != $this->InstanceID) {
                    $this->JoinGroup($target);
                }
                break;

            case 'Repeat':
                $this->SetRepeat((int) $Value);
                break;

            case 'Shuffle':
                $this->SetShuffle((bool) $Value);
                break;

            case 'TileToggleRoom':
                $this->ToggleRoom((int) $Value);
                break;

            case 'TileLeaveGroup':
                $this->LeaveGroup();
                break;

            case 'TileGroupAll':
                $this->TileGroupAll();
                break;

            case 'TileGroupVolume':
                $this->TileGroupVolume((int) $Value);
                break;

            case 'TileRoomVolume':
                $data = json_decode((string) $Value, true);
                $id = (int) ($data['id'] ?? 0);
                if ($this->IsBluOSInstance($id)) {
                    if (isset($data['mute'])) {
                        BLUOS_SetMute($id, (bool) $data['mute']);
                    } else {
                        BLUOS_SetVolume($id, (int) ($data['volume'] ?? 0));
                    }
                }
                break;

            case 'TileSeek':
                $this->Seek((int) $Value);
                break;

            case 'TileSleep':
                $this->SetSleepTimer((int) $Value);
                break;

            case 'TileMotionPause':
                $this->PauseMotionOff((bool) $Value);
                break;

            case 'TileQueue':
                $this->SendQueue((string) $Value);
                break;

            case 'TileQueuePlay':
                $this->PlayQueueItem((int) $Value);
                break;

            case 'TileBrowse':
                $this->TileBrowse(json_decode((string) $Value, true) ?: []);
                break;

            case 'SymconFavorite':
                $favorites = $this->GetFavorites();
                if (isset($favorites[(int) $Value - 1])) {
                    $this->PlayFavorite($favorites[(int) $Value - 1]['id']);
                }
                break;

            case 'TileSettings':
                $data = json_decode((string) $Value, true) ?: [];
                $this->SetPowerOnVolume((int) ($data['powerOnVolume'] ?? 0), (bool) ($data['always'] ?? true));
                break;

            case 'TileFavAdd':
                $this->TileFavoriteAdd(json_decode((string) $Value, true) ?: []);
                break;

            case 'TileFavAddCurrent':
                $this->TileFavoriteAddCurrent();
                break;

            case 'TileFavPlay':
                $this->PlayFavorite((string) $Value);
                break;

            case 'TileFavDelete':
                $this->DeleteFavorite((string) $Value);
                break;

            case 'TileFavMove':
                $data = json_decode((string) $Value, true) ?: [];
                $this->MoveFavorite((string) ($data['id'] ?? ''), (int) ($data['delta'] ?? 0));
                break;

            case 'TileFavRename':
                $data = json_decode((string) $Value, true) ?: [];
                $this->RenameFavorite((string) ($data['id'] ?? ''), (string) ($data['name'] ?? ''));
                break;

            case 'TileBrowsePlay':
                $data = json_decode((string) $Value, true) ?: [];
                $this->TileBrowsePlay((string) ($data['url'] ?? ''), (string) ($data['nonce'] ?? ''));
                break;

            default:
                throw new Exception('Ungültiger Ident: ' . $Ident);
        }
    }

    // ---------------------------------------------------------------------
    // Öffentliche Funktionen (BLUOS_*)
    // ---------------------------------------------------------------------

    /** Liest Status, Lautstärke, Gruppierung und Cover vom Player. */
    public function Update()
    {
        $interval = $this->ReadPropertyInteger('UpdateInterval');
        $this->SetTimerInterval('Update', $interval > 0 ? max(5, $interval) * 1000 : 0);

        if (trim($this->ReadPropertyString('Host')) === '') {
            $this->SetStatus(104);
            return false;
        }

        $status = $this->Request('/Status');
        if ($status === null) {
            $this->SetStatus(201);
            $this->SetValueIfChanged('Power', false);
            $this->PushTile();
            return false;
        }
        $this->SetStatus(102);

        $this->ProcessStatus($status);

        $sync = $this->Request('/SyncStatus');
        if ($sync !== null) {
            $this->ProcessSyncStatus($sync);
        }

        $this->UpdateGroupProfile();
        $this->CheckMotionTimer();
        $this->PushTile();
        return true;
    }

    /** Einschalten: Pause fortsetzen, sonst Standard-Favorit oder letzte Quelle. */
    public function PowerOn()
    {
        $this->WriteAttributeBoolean('AutoOff', false);
        $this->ApplyPowerOnVolume();

        if ($this->GetValue('Mute')) {
            $this->Request('/Volume?mute=0');
        }

        $state = $this->ReadAttributeString('State');
        $preset = $this->ReadPropertyInteger('DefaultPreset');

        if ($state === 'pause') {
            $this->Request('/Play');
        } elseif ($preset > 0) {
            $this->Request('/Preset?id=' . $preset);
            $this->SetValueIfChanged('Preset', $preset);
        } else {
            $result = $this->Request('/Play');
            $newState = $result !== null ? (string) $result : '';
            if (!in_array($newState, ['play', 'stream', 'connecting'])) {
                // Gestoppte Queue lässt sich nicht fortsetzen -> ersten Favoriten starten
                $first = $this->GetFirstPresetID();
                if ($first !== null) {
                    $this->Request('/Preset?id=' . $first);
                    $this->SetValueIfChanged('Preset', $first);
                }
            }
        }

        $this->SetValueIfChanged('Power', true);
        $this->RefreshSoon();
    }

    /**
     * Ausschalten. Ist der Player gruppiert (und GroupOffMode = 0), wird nur
     * dieser Player aus der Gruppe gelöst, damit die anderen Räume weiterspielen.
     */
    public function PowerOff()
    {
        $isGrouped = $this->ReadAttributeString('MasterAddress') !== '' || count($this->GetSlaves()) > 0;

        if ($isGrouped && $this->ReadPropertyInteger('GroupOffMode') == 0) {
            $this->LeaveGroupInternal(true);
            IPS_Sleep(700);
            $this->Request('/Stop');
        } elseif ($this->ReadPropertyInteger('OffMode') == 1) {
            $this->Request('/Pause');
        } else {
            $this->Request('/Stop');
        }

        $this->SetValueIfChanged('Power', false);
        $this->RefreshSoon();
    }

    /**
     * Einschaltlautstärke speichern: 1–100 %, 0 = Lautstärke beim Einschalten nicht ändern.
     * $Always: auch anwenden, wenn die Wiedergabe außerhalb von Symcon startet (BluOS-App, Spotify …).
     */
    public function SetPowerOnVolume(int $Volume, bool $Always)
    {
        $Volume = max(0, min(100, $Volume));
        if ($Volume === $this->ReadPropertyInteger('PowerOnVolume') && $Always === $this->ReadPropertyBoolean('PowerOnVolumeAlways')) {
            return true;
        }
        IPS_SetProperty($this->InstanceID, 'PowerOnVolume', $Volume);
        IPS_SetProperty($this->InstanceID, 'PowerOnVolumeAlways', $Always);
        IPS_ApplyChanges($this->InstanceID);
        return true;
    }

    private function ApplyPowerOnVolume()
    {
        $volume = $this->ReadPropertyInteger('PowerOnVolume');
        if ($volume <= 0) {
            return;
        }
        // Nicht doppelt setzen (Symcon-Einschalten wird kurz danach auch als Start erkannt)
        if ((int) $this->GetBuffer('PowerOnVolumeAt') > time() - 20) {
            return;
        }
        $this->SetBuffer('PowerOnVolumeAt', (string) time());
        $this->SendDebug('Einschaltlautstärke', $volume . ' %', 0);
        $this->Request('/Volume?level=' . $volume . '&tell_slaves=0');
        $this->SetValueIfChanged('Volume', $volume);
    }

    public function Play()
    {
        $this->Request('/Play');
        $this->RefreshSoon();
    }

    public function Pause()
    {
        $this->Request('/Pause');
        $this->RefreshSoon();
    }

    public function Stop()
    {
        $this->Request('/Stop');
        $this->RefreshSoon();
    }

    public function Next()
    {
        $actions = json_decode($this->ReadAttributeString('Actions'), true);
        if (!empty($actions['skip'])) {
            $this->Request($actions['skip']);
        } else {
            $this->Request('/Skip');
        }
        $this->RefreshSoon();
    }

    public function Previous()
    {
        $actions = json_decode($this->ReadAttributeString('Actions'), true);
        if (!empty($actions['back'])) {
            $this->Request($actions['back']);
        } else {
            $this->Request('/Back');
        }
        $this->RefreshSoon();
    }

    public function SetVolume(int $Level)
    {
        $Level = max(0, min(100, $Level));
        $this->Request('/Volume?level=' . $Level . '&tell_slaves=0');
        $this->SetValueIfChanged('Volume', $Level);
        $this->RefreshSoon();
    }

    /** Lautstärke der ganzen Gruppe relativ ändern (in dB, z. B. +2 / -2). */
    public function ChangeGroupVolume(int $DeltaDb)
    {
        $this->Request('/Volume?db=' . $DeltaDb . '&tell_slaves=1');
        $this->RefreshSoon();
    }

    public function SetMute(bool $Mute)
    {
        $this->Request('/Volume?mute=' . ($Mute ? 1 : 0));
        $this->SetValueIfChanged('Mute', $Mute);
        $this->RefreshSoon();
    }

    public function PlayPreset(int $PresetID)
    {
        $this->WriteAttributeBoolean('AutoOff', false);
        $this->Request('/Preset?id=' . $PresetID);
        $this->SetValueIfChanged('Preset', $PresetID);
        $this->RefreshSoon();
    }

    public function SetRepeat(int $Repeat)
    {
        $map = [self::REPEAT_OFF => 2, self::REPEAT_ALL => 0, self::REPEAT_ONE => 1];
        if (!isset($map[$Repeat])) {
            return;
        }
        $this->Request('/Repeat?state=' . $map[$Repeat]);
        $this->SetValueIfChanged('Repeat', $Repeat);
    }

    public function SetShuffle(bool $Shuffle)
    {
        $this->Request('/Shuffle?state=' . ($Shuffle ? 1 : 0));
        $this->SetValueIfChanged('Shuffle', $Shuffle);
    }

    /** Liest die Favoriten (Presets) neu ein und aktualisiert das Auswahlprofil. */
    public function ReloadPresets()
    {
        $xml = $this->Request('/Presets');
        if ($xml === null) {
            return false;
        }

        $profile = 'BLUOS.Presets.' . $this->InstanceID;
        $this->ResetProfile($profile, 1, 'Star');
        $count = 0;
        $tilePresets = [];
        $tileImages = [];
        foreach ($xml->preset as $preset) {
            $id = (int) $preset['id'];
            $name = (string) $preset['name'];
            IPS_SetVariableProfileAssociation($profile, $id, $id . ': ' . $name, '', -1);
            $tilePresets[] = ['id' => $id, 'name' => $name];
            $image = (string) $preset['image'];
            if ($image !== '') {
                $data = $this->Download($this->ResolveImageURL($image));
                if ($data !== null) {
                    $url = $this->ToDataURL($data, 220);
                    if ($url !== '') {
                        $tileImages[(string) $id] = $url;
                    }
                }
            }
            $count++;
        }
        $this->SetBuffer('TilePresets', json_encode($tilePresets));
        $this->SetBuffer('TilePresetImages', json_encode((object) $tileImages));
        $this->UpdateVisualizationValue(json_encode(['presetImages' => (object) $tileImages]));
        if ($count == 0) {
            IPS_SetVariableProfileAssociation($profile, 0, 'Keine Favoriten', '', -1);
        }
        $this->WriteAttributeString('PresetPrid', (string) $xml['prid']);
        $this->SendDebug('Presets', $count . ' Favoriten geladen', 0);
        return true;
    }

    /** Gibt die Favoriten als lesbare Liste zurück (für Konfigurationsformular / Skripte). */
    public function GetPresetList()
    {
        $xml = $this->Request('/Presets');
        if ($xml === null) {
            return 'Player nicht erreichbar.';
        }
        $lines = [];
        foreach ($xml->preset as $preset) {
            $lines[] = 'ID ' . (int) $preset['id'] . ': ' . (string) $preset['name'];
        }
        return count($lines) ? implode("\n", $lines) : 'Keine Favoriten angelegt (in der BluOS-App anlegen).';
    }

    /** Diesen Player einer anderen BluOS-Instanz (bzw. deren Gruppe) zuordnen. */
    public function JoinGroup(int $MasterInstanceID)
    {
        if ($MasterInstanceID == $this->InstanceID || !$this->IsBluOSInstance($MasterInstanceID)) {
            echo 'Ungültige Master-Instanz.';
            return false;
        }

        // Ist der gewählte Player selbst Mitglied einer Gruppe, wird dessen Master verwendet
        [$masterIP, $masterPort] = $this->ResolveGroupMaster($MasterInstanceID);
        if ($masterIP === '') {
            echo 'Master-Player nicht erreichbar.';
            return false;
        }

        [$myIP, $myPort] = $this->GetOwnAddress();
        if ($masterIP === $myIP && $masterPort === $myPort) {
            return true;
        }

        // Bestehende Gruppe vorher verlassen
        if ($this->ReadAttributeString('MasterAddress') !== '' || count($this->GetSlaves()) > 0) {
            $this->LeaveGroupInternal(false);
            IPS_Sleep(500);
        }

        $this->RequestTo($masterIP, $masterPort, '/AddSlave?slave=' . urlencode($myIP) . '&port=' . $myPort);
        $this->WriteAttributeBoolean('AutoOff', false);
        $this->RefreshAllPlayersSoon();
        return true;
    }

    /** Fügt eine andere BluOS-Instanz der Gruppe dieses Players hinzu. */
    public function AddPlayer(int $SlaveInstanceID)
    {
        if (!$this->IsBluOSInstance($SlaveInstanceID) || $SlaveInstanceID == $this->InstanceID) {
            echo 'Ungültige Instanz.';
            return false;
        }
        return BLUOS_JoinGroup($SlaveInstanceID, $this->InstanceID);
    }

    /** Entfernt eine andere BluOS-Instanz aus der Gruppe dieses Players. */
    public function RemovePlayer(int $SlaveInstanceID)
    {
        if (!$this->IsBluOSInstance($SlaveInstanceID)) {
            echo 'Ungültige Instanz.';
            return false;
        }
        return BLUOS_LeaveGroup($SlaveInstanceID);
    }

    /** Gruppiert alle anderen BluOS-Instanzen mit diesem Player als Master. */
    public function GroupAll()
    {
        if ($this->ReadAttributeString('MasterAddress') !== '') {
            $this->LeaveGroupInternal(false);
            IPS_Sleep(500);
        }
        $ips = [];
        $ports = [];
        foreach ($this->GetOtherPlayers() as $id) {
            [$ip, $port] = $this->GetInstanceAddress($id);
            if ($ip !== '') {
                $ips[] = $ip;
                $ports[] = $port;
            }
        }
        if (count($ips) == 0) {
            return false;
        }
        $this->Request('/AddSlave?slaves=' . implode(',', array_map('rawurlencode', $ips)) . '&ports=' . implode(',', $ports));
        $this->RefreshAllPlayersSoon();
        return true;
    }

    /** Verlässt die Gruppe. Ist dieser Player Master, wird die ganze Gruppe aufgelöst. */
    public function LeaveGroup()
    {
        $this->LeaveGroupInternal(false);
        $this->RefreshAllPlayersSoon();
        return true;
    }

    /** Wird vom Timer aufgerufen, wenn die Nachlaufzeit ohne Bewegung abgelaufen ist. */
    public function MotionTimeout()
    {
        $this->SetTimerInterval('MotionOff', 0);

        $motionID = $this->ReadPropertyInteger('MotionVariable');
        if ($motionID > 0 && IPS_VariableExists($motionID) && $this->IsMotion(GetValue($motionID))) {
            return; // inzwischen wieder Bewegung
        }
        if ($this->IsMotionPaused()) {
            return;
        }

        if ($this->GetValue('Power')) {
            $this->SendDebug('Motion', 'Keine Bewegung - schalte aus', 0);
            $this->PowerOff();
            $this->WriteAttributeBoolean('AutoOff', true);
        }
    }

    // ---------------------------------------------------------------------
    // Statusverarbeitung
    // ---------------------------------------------------------------------

    private function ProcessStatus(SimpleXMLElement $xml)
    {
        $state = (string) $xml->state;
        $this->WriteAttributeString('State', $state);

        $playing = in_array($state, ['play', 'stream', 'connecting']);
        $wasPlaying = (bool) $this->GetValue('Power');
        $this->SetValueIfChanged('Power', $playing);
        if ($playing && !$wasPlaying && $this->GetBuffer('StatusSeen') === '1' && $this->ReadPropertyBoolean('PowerOnVolumeAlways')) {
            $this->ApplyPowerOnVolume();
        }
        $this->SetBuffer('StatusSeen', '1');

        if ($playing) {
            $playback = self::PB_PLAY;
        } elseif ($state === 'pause') {
            $playback = self::PB_PAUSE;
        } else {
            $playback = self::PB_STOP;
        }
        $this->SetValueIfChanged('Playback', $playback);

        // Laut API müssen title1..3 für die Anzeige verwendet werden
        $title1 = (string) $xml->title1 !== '' ? (string) $xml->title1 : (string) $xml->name;
        $title2 = (string) $xml->title2 !== '' ? (string) $xml->title2 : (string) $xml->artist;
        $title3 = (string) $xml->title3 !== '' ? (string) $xml->title3 : (string) $xml->album;
        $this->SetValueIfChanged('Title', $title1);
        $this->SetValueIfChanged('Artist', $title2);
        $this->SetValueIfChanged('Album', $title3);
        $this->SetValueIfChanged('Service', (string) $xml->service);
        $this->SetBuffer('Progress', json_encode([
            'secs'    => (int) $xml->secs,
            'totlen'  => isset($xml->totlen) && !isset($xml->streamUrl) ? (int) $xml->totlen : 0,
            'canSeek' => isset($xml->canSeek) ? (int) $xml->canSeek == 1 : (isset($xml->totlen) && !isset($xml->streamUrl)),
            'song'    => isset($xml->song) ? (int) $xml->song : -1,
            'stream'  => isset($xml->streamUrl),
            'streamUrl' => (string) $xml->streamUrl
        ]));

        if (isset($xml->repeat)) {
            $map = [0 => self::REPEAT_ALL, 1 => self::REPEAT_ONE, 2 => self::REPEAT_OFF];
            $this->SetValueIfChanged('Repeat', $map[(int) $xml->repeat] ?? self::REPEAT_OFF);
        }
        if (isset($xml->shuffle)) {
            $this->SetValueIfChanged('Shuffle', (int) $xml->shuffle == 1);
        }

        // Skip/Back bei Streams (Radio) laufen über eigene Action-URLs
        $actions = [];
        if (isset($xml->actions)) {
            foreach ($xml->actions->action as $action) {
                $url = (string) $action['url'];
                if ($url !== '') {
                    $actions[(string) $action['name']] = $url;
                }
            }
        }
        $this->WriteAttributeString('Actions', json_encode($actions));

        // Favoritenliste neu laden, wenn sich die Presets geändert haben
        $prid = (string) $xml->prid;
        if ($prid !== $this->ReadAttributeString('PresetPrid')) {
            $this->ReloadPresets();
        }

        $this->UpdateCover((string) $xml->image);
    }

    private function ProcessSyncStatus(SimpleXMLElement $xml)
    {
        // Lautstärke/Stumm aus SyncStatus, da /Status bei Gruppenmitgliedern die Werte des Masters liefert
        if (isset($xml['volume'])) {
            $volume = (int) $xml['volume'];
            if ($volume >= 0) {
                $this->SetValueIfChanged('Volume', $volume);
            }
        }
        $this->SetValueIfChanged('Mute', isset($xml['mute']) && (int) $xml['mute'] == 1);
        if (isset($xml['name'])) {
            $this->SetBuffer('PlayerName', (string) $xml['name']);
        }

        $masterAddress = '';
        if (isset($xml->master) && trim((string) $xml->master) !== '') {
            $port = isset($xml->master['port']) ? (int) $xml->master['port'] : 11000;
            $masterAddress = trim((string) $xml->master) . ':' . $port;
        }
        $slaves = [];
        foreach ($xml->slave as $slave) {
            $slaves[] = [(string) $slave['id'], isset($slave['port']) ? (int) $slave['port'] : 11000];
        }
        $this->WriteAttributeString('MasterAddress', $masterAddress);
        $this->WriteAttributeString('Slaves', json_encode($slaves));

        // Gruppenvariable und Info-Text
        if ($masterAddress !== '') {
            [$ip, $port] = explode(':', $masterAddress);
            $masterID = $this->FindInstanceByAddress($ip, (int) $port);
            $this->SetValueIfChanged('Group', $masterID);
            $masterName = $masterID > 0 ? IPS_GetName($masterID) : $ip;
            $this->SetValueIfChanged('GroupInfo', 'Mitglied der Gruppe von ' . $masterName);
        } elseif (count($slaves) > 0) {
            $this->SetValueIfChanged('Group', $this->InstanceID);
            $names = [];
            foreach ($slaves as [$ip, $port]) {
                $id = $this->FindInstanceByAddress($ip, $port);
                $names[] = $id > 0 ? IPS_GetName($id) : $ip;
            }
            $this->SetValueIfChanged('GroupInfo', 'Master für: ' . implode(', ', $names));
        } else {
            $this->SetValueIfChanged('Group', 0);
            $this->SetValueIfChanged('GroupInfo', 'Einzeln');
        }
    }

    private function UpdateCover(string $image)
    {
        if ($image === '') {
            return;
        }
        $image = $this->ResolveImageURL($image);
        if ($image === $this->ReadAttributeString('CoverURL')) {
            return;
        }

        $data = $this->Download($image);
        if ($data === null || strlen($data) < 100) {
            $this->SendDebug('Cover', 'Download fehlgeschlagen: ' . $image, 0);
            return;
        }
        IPS_SetMediaContent($this->GetCoverMediaID(), base64_encode($data));
        $this->WriteAttributeString('CoverURL', $image);
        $tileCover = $this->ToDataURL($data, 640);
        $this->SetBuffer('TileCover', $tileCover);
        $this->UpdateVisualizationValue(json_encode(['cover' => $tileCover]));
        $this->SendDebug('Cover', 'Aktualisiert: ' . $image, 0);
    }

    private function GetCoverMediaID(): int
    {
        $id = @IPS_GetObjectIDByIdent('Cover', $this->InstanceID);
        if ($id === false) {
            $id = IPS_CreateMedia(1); // Bild
            IPS_SetParent($id, $this->InstanceID);
            IPS_SetIdent($id, 'Cover');
            IPS_SetName($id, 'Cover');
            IPS_SetPosition($id, 120);
            IPS_SetMediaCached($id, true);
            IPS_SetMediaFile($id, 'media' . DIRECTORY_SEPARATOR . 'BluOS_Cover_' . $this->InstanceID . '.jpg', false);
        }
        return $id;
    }

    // ---------------------------------------------------------------------
    // Gruppierung
    // ---------------------------------------------------------------------

    /**
     * @param bool $keepOthersPlaying true: nur diesen Player herauslösen (Master bei 3+ Playern
     *                                gibt die Gruppe an die übrigen ab); false: Gruppe auflösen
     */
    private function LeaveGroupInternal(bool $keepOthersPlaying)
    {
        $masterAddress = $this->ReadAttributeString('MasterAddress');
        [$myIP, $myPort] = $this->GetOwnAddress();

        if ($masterAddress !== '') {
            // Dieser Player ist Mitglied -> beim Master abmelden
            [$ip, $port] = explode(':', $masterAddress);
            $this->RequestTo($ip, (int) $port, '/RemoveSlave?slave=' . urlencode($myIP) . '&port=' . $myPort);
            return;
        }

        $slaves = $this->GetSlaves();
        if (count($slaves) == 0) {
            return;
        }

        if ($keepOthersPlaying && count($slaves) >= 2) {
            // Master verlässt die Gruppe, die übrigen bilden eine neue Gruppe
            $this->Request('/RemoveSlave?slave=' . urlencode($myIP) . '&port=' . $myPort);
            return;
        }

        $ips = array_column($slaves, 0);
        $ports = array_column($slaves, 1);
        $this->Request('/RemoveSlave?slaves=' . implode(',', array_map('rawurlencode', $ips)) . '&ports=' . implode(',', $ports));
    }

    /** Liefert IP/Port des echten Gruppen-Masters zu einer Instanz. */
    private function ResolveGroupMaster(int $instanceID): array
    {
        [$ip, $port] = $this->GetInstanceAddress($instanceID);
        if ($ip === '') {
            return ['', 0];
        }
        $sync = $this->RequestTo($ip, $port, '/SyncStatus');
        if ($sync === null) {
            return ['', 0];
        }
        if (isset($sync->master) && trim((string) $sync->master) !== '') {
            return [trim((string) $sync->master), isset($sync->master['port']) ? (int) $sync->master['port'] : 11000];
        }
        return [$ip, $port];
    }

    private function GetSlaves(): array
    {
        $slaves = json_decode($this->ReadAttributeString('Slaves'), true);
        return is_array($slaves) ? $slaves : [];
    }

    private function UpdateGroupProfile()
    {
        $others = [];
        foreach ($this->GetOtherPlayers() as $id) {
            $others[$id] = IPS_GetName($id);
        }
        $signature = md5(json_encode($others));
        $profile = 'BLUOS.Group.' . $this->InstanceID;
        if ($signature === $this->ReadAttributeString('GroupSignature') && IPS_VariableProfileExists($profile)) {
            return;
        }

        $this->ResetProfile($profile, 1, 'Speaker');
        IPS_SetVariableProfileAssociation($profile, 0, 'Einzeln', '', -1);
        IPS_SetVariableProfileAssociation($profile, $this->InstanceID, 'Gruppen-Master', '', 0x2E7D32);
        foreach ($others as $id => $name) {
            IPS_SetVariableProfileAssociation($profile, $id, 'mit ' . $name, '', -1);
        }
        $this->WriteAttributeString('GroupSignature', $signature);

        // Gruppen- und Ein/Aus-Variablen der anderen Player beobachten (für die Raumliste der Kachel)
        $registered = $this->GetMessageList();
        foreach (array_keys($others) as $id) {
            foreach (['Group', 'Power'] as $ident) {
                $varID = @IPS_GetObjectIDByIdent($ident, $id);
                if ($varID !== false && !isset($registered[$varID])) {
                    $this->RegisterMessage($varID, VM_UPDATE);
                }
            }
        }
    }

    private function GetOtherPlayers(): array
    {
        $result = [];
        foreach (IPS_GetInstanceListByModuleID(self::MODULE_ID) as $id) {
            if ($id != $this->InstanceID && trim(IPS_GetProperty($id, 'Host')) !== '') {
                $result[] = $id;
            }
        }
        return $result;
    }

    private function IsBluOSInstance(int $id): bool
    {
        return IPS_InstanceExists($id) && IPS_GetInstance($id)['ModuleInfo']['ModuleID'] == self::MODULE_ID;
    }

    private function FindInstanceByAddress(string $ip, int $port): int
    {
        foreach (IPS_GetInstanceListByModuleID(self::MODULE_ID) as $id) {
            [$iip, $iport] = $this->GetInstanceAddress($id);
            if ($iip === $ip && $iport === $port) {
                return $id;
            }
        }
        return 0;
    }

    private function GetInstanceAddress(int $id): array
    {
        $host = trim((string) IPS_GetProperty($id, 'Host'));
        if ($host === '') {
            return ['', 0];
        }
        return [gethostbyname($host), (int) IPS_GetProperty($id, 'Port')];
    }

    private function GetOwnAddress(): array
    {
        return $this->GetInstanceAddress($this->InstanceID);
    }

    private function RefreshAllPlayersSoon()
    {
        IPS_Sleep(800);
        $this->Update();
        foreach ($this->GetOtherPlayers() as $id) {
            IPS_RunScriptText('BLUOS_Update(' . $id . ');');
        }
    }

    // ---------------------------------------------------------------------
    // Konfigurationsformular mit Favoritenliste
    // ---------------------------------------------------------------------

    public function GetConfigurationForm()
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);

        if ($this->GetBuffer('TilePresets') === '' && trim($this->ReadPropertyString('Host')) !== '') {
            $this->ReloadPresets();
        }
        $rows = $this->GetFavoriteRows();

        // Auswahl "Favorit beim Einschalten" mit Namen füllen
        $options = [['caption' => 'Keiner – letzte Quelle fortsetzen', 'value' => 0]];
        $known = [];
        foreach ($rows as $row) {
            $options[] = ['caption' => $row['PresetID'] . ': ' . $row['Name'], 'value' => $row['PresetID']];
            $known[] = $row['PresetID'];
        }
        $default = $this->ReadPropertyInteger('DefaultPreset');
        if ($default > 0 && !in_array($default, $known)) {
            $options[] = ['caption' => 'Favorit ' . $default . ' (nicht mehr vorhanden)', 'value' => $default];
        }

        $this->FillFormElement($form['elements'], 'TileFavorites', 'values', $rows);
        $this->FillFormElement($form['elements'], 'DefaultPreset', 'options', $options);
        $numbers = [];
        foreach ($this->GetNumberedFavorites() as $number => $entry) {
            $numbers[] = ['Number' => $number, 'Name' => $entry['name'], 'Type' => $entry['type'] === 'preset' ? 'BluOS-Preset' : 'Symcon-Favorit'];
        }
        if ($this->ReadPropertyBoolean('KNXZeroOff')) {
            array_unshift($numbers, ['Number' => 0, 'Name' => 'Ausschalten', 'Type' => '']);
        }
        $this->FillFormElement($form['actions'], 'KNXNumbers', 'values', $numbers);
        return json_encode($form);
    }

    /** Favoriten neu vom Player laden und das Formular aktualisieren (Schaltfläche im Formular). */
    public function ReloadFavoritesForm()
    {
        $this->ReloadPresets();
        $this->ReloadForm();
    }

    private function FillFormElement(array &$elements, string $name, string $key, $value): bool
    {
        foreach ($elements as &$element) {
            if (($element['name'] ?? '') === $name) {
                $element[$key] = $value;
                return true;
            }
            if (isset($element['items']) && $this->FillFormElement($element['items'], $name, $key, $value)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Verbindet die gespeicherte Auswahl (Reihenfolge, Häkchen, eigene Namen) mit den
     * aktuellen Favoriten des Players. Gelöschte Favoriten fallen weg, neue werden angehängt.
     */
    private function GetFavoriteRows(): array
    {
        $player = json_decode($this->GetBuffer('TilePresets') ?: '[]', true);
        $saved = json_decode($this->ReadPropertyString('TileFavorites'), true);
        if (!is_array($saved)) {
            $saved = [];
        }

        $names = [];
        foreach ($player as $preset) {
            $names[(int) $preset['id']] = $preset['name'];
        }

        $rows = [];
        $seen = [];
        foreach ($saved as $row) {
            $id = (int) ($row['PresetID'] ?? 0);
            if ($id <= 0 || isset($seen[$id]) || (count($names) > 0 && !isset($names[$id]))) {
                continue;
            }
            $seen[$id] = true;
            $rows[] = [
                'Show'     => (bool) ($row['Show'] ?? true),
                'PresetID' => $id,
                'Name'     => $names[$id] ?? (string) ($row['Name'] ?? ''),
                'Label'    => (string) ($row['Label'] ?? '')
            ];
        }

        $showNew = count($saved) == 0 || $this->ReadPropertyBoolean('ShowNewFavorites');
        foreach ($names as $id => $name) {
            if (!isset($seen[$id])) {
                $rows[] = ['Show' => $showNew, 'PresetID' => $id, 'Name' => $name, 'Label' => ''];
            }
        }
        return $rows;
    }

    /** Favoriten für die Kachel: nur angehakte, in der gewählten Reihenfolge, ggf. mit eigenem Namen. */
    /**
     * Startet einen Favoriten über seine Nummer (z. B. von einer KNX-Gruppenadresse, 1 Byte).
     * 0 = ausschalten (wenn eingestellt). Die Bedeutung der Nummer legt „KNXMode“ fest.
     */
    public function StartFavoriteNumber(int $Number)
    {
        if ($Number === 0 && $this->ReadPropertyBoolean('KNXZeroOff')) {
            $this->SendDebug('Nummer', '0 → ausschalten', 0);
            $this->PowerOff();
            return true;
        }
        $entry = $this->GetNumberedFavorites()[$Number] ?? null;
        if ($entry === null) {
            $this->SendDebug('Nummer', $Number . ' → kein Favorit mit dieser Nummer', 0);
            return false;
        }
        $this->SendDebug('Nummer', $Number . ' → ' . $entry['name'], 0);
        $this->WriteAttributeBoolean('AutoOff', false);
        if ($entry['type'] === 'preset') {
            $this->ApplyPowerOnVolumeIfOff();
            $this->PlayPreset((int) $entry['id']);
        } else {
            $this->ApplyPowerOnVolumeIfOff();
            $this->PlayFavorite((string) $entry['id']);
        }
        return true;
    }

    /** Nummer => Favorit, wie sie für KNX und StartFavoriteNumber gilt (als JSON). */
    public function GetFavoriteNumbers()
    {
        $list = [];
        foreach ($this->GetNumberedFavorites() as $number => $entry) {
            $list[] = ['number' => $number, 'name' => $entry['name'], 'type' => $entry['type']];
        }
        return json_encode($list);
    }

    private function GetNumberedFavorites(): array
    {
        $mode = $this->ReadPropertyInteger('KNXMode');
        $result = [];
        if ($mode === 1) {
            // Nummer = Preset-ID aus der BluOS-App
            foreach (json_decode($this->GetBuffer('TilePresets') ?: '[]', true) as $preset) {
                $result[(int) $preset['id']] = ['type' => 'preset', 'id' => (int) $preset['id'], 'name' => $preset['name']];
            }
        } elseif ($mode === 2) {
            foreach ($this->GetFavorites() as $index => $favorite) {
                $result[$index + 1] = ['type' => 'favorite', 'id' => $favorite['id'], 'name' => $favorite['name']];
            }
        } else {
            // Reihenfolge wie in der Kachel: erst „Meine Favoriten“, dann die angezeigten BluOS-Presets
            $number = 1;
            foreach ($this->GetFavorites() as $favorite) {
                $result[$number++] = ['type' => 'favorite', 'id' => $favorite['id'], 'name' => $favorite['name']];
            }
            foreach ($this->GetTilePresets() as $preset) {
                $result[$number++] = ['type' => 'preset', 'id' => (int) $preset['id'], 'name' => $preset['name']];
            }
        }
        return array_filter($result, fn ($k) => $k >= 1 && $k <= 255, ARRAY_FILTER_USE_KEY);
    }

    /** Für die Kachel: {"f:<id>": Nummer, "p:<id>": Nummer} */
    private function FavoriteNumberMap(): array
    {
        $map = [];
        foreach ($this->GetNumberedFavorites() as $number => $entry) {
            $map[($entry['type'] === 'preset' ? 'p:' : 'f:') . $entry['id']] = $number;
        }
        return $map;
    }

    /** Einschaltlautstärke, wenn der Player gerade aus ist (Favorit startet ihn). */
    private function ApplyPowerOnVolumeIfOff()
    {
        if (!$this->GetValue('Power')) {
            $this->ApplyPowerOnVolume();
        }
    }

    private function GetTilePresets(): array
    {
        $result = [];
        foreach ($this->GetFavoriteRows() as $row) {
            if ($row['Show']) {
                $label = trim($row['Label']);
                $result[] = ['id' => $row['PresetID'], 'name' => $label !== '' ? $label : $row['Name']];
            }
        }
        return $result;
    }

    // ---------------------------------------------------------------------
    // Eigene Kachel (HTML-SDK)
    // ---------------------------------------------------------------------

    public function GetVisualizationTile()
    {
        $initial = [
            'state'        => $this->BuildTileState(),
            'cover'        => $this->GetBuffer('TileCover'),
            'presetImages' => json_decode($this->GetBuffer('TilePresetImages') ?: '{}'),
            'favImages'    => (object) $this->GetFavoriteImages()
        ];
        return file_get_contents(__DIR__ . '/module.html')
            . '<script>handleMessage(' . json_encode(json_encode($initial, JSON_INVALID_UTF8_SUBSTITUTE)) . ');</script>';
    }

    /** Raum in der Kachel an-/abwählen: dazuschalten oder aus der Gruppe nehmen. */
    private function ToggleRoom(int $instanceID)
    {
        if (!$this->IsBluOSInstance($instanceID) || $instanceID == $this->InstanceID) {
            return;
        }
        $room = $this->FindRoom($instanceID);
        if ($room !== null && $room['member']) {
            if ($room['master']) {
                // Quelle der eigenen Gruppe abgewählt -> dieser Raum verlässt die Gruppe
                $this->LeaveGroup();
            } else {
                BLUOS_LeaveGroup($instanceID);
            }
        } else {
            BLUOS_JoinGroup($instanceID, $this->InstanceID);
        }
        $this->PushTile(true);
    }

    private function FindRoom(int $instanceID): ?array
    {
        foreach ($this->BuildTileState()['rooms'] as $room) {
            if ($room['id'] == $instanceID) {
                return $room;
            }
        }
        return null;
    }

    private function BuildTileState(): array
    {
        $groupKey = (int) $this->GetValue('Group');
        $role = $groupKey == 0 ? 'single' : ($groupKey == $this->InstanceID ? 'master' : 'member');

        $rooms = [];
        foreach ($this->GetOtherPlayers() as $id) {
            $groupID = @IPS_GetObjectIDByIdent('Group', $id);
            $powerID = @IPS_GetObjectIDByIdent('Power', $id);
            $group = $groupID !== false ? (int) GetValue($groupID) : 0;
            $member = $groupKey != 0 && ($id == $groupKey || $group == $groupKey);
            $groupName = '';
            if (!$member && $group != 0 && IPS_ObjectExists($group)) {
                $groupName = IPS_GetName($group);
            }
            $volumeID = @IPS_GetObjectIDByIdent('Volume', $id);
            $muteID = @IPS_GetObjectIDByIdent('Mute', $id);
            $rooms[] = [
                'id'        => $id,
                'name'      => IPS_GetName($id),
                'member'    => $member,
                'master'    => $member && $id == $groupKey,
                'playing'   => $powerID !== false ? (bool) GetValue($powerID) : false,
                'groupName' => $groupName,
                'volume'    => $volumeID !== false ? (int) GetValue($volumeID) : 0,
                'mute'      => $muteID !== false ? (bool) GetValue($muteID) : false
            ];
        }

        $progress = json_decode($this->GetBuffer('Progress') ?: '{}', true);
        $motionOffAt = (int) $this->GetBuffer('MotionOffAt');
        if ($this->GetTimerInterval('MotionOff') == 0) {
            $motionOffAt = 0;
        }

        return [
            'name'        => IPS_GetName($this->InstanceID),
            'online'      => $this->GetStatus() != 201,
            'power'       => (bool) $this->GetValue('Power'),
            'playback'    => (int) $this->GetValue('Playback'),
            'title'       => $this->GetValue('Title'),
            'artist'      => $this->GetValue('Artist'),
            'album'       => $this->GetValue('Album'),
            'service'     => $this->GetValue('Service'),
            'volume'      => (int) $this->GetValue('Volume'),
            'mute'        => (bool) $this->GetValue('Mute'),
            'preset'      => (int) $this->GetValue('Preset'),
            'presets'     => $this->GetTilePresets(),
            'presetsTotal' => count(json_decode($this->GetBuffer('TilePresets') ?: '[]', true)),
            'role'        => $role,
            'masterName'  => $role == 'member' && IPS_ObjectExists($groupKey) ? IPS_GetName($groupKey) : '',
            'rooms'       => $rooms,
            'secs'        => (int) ($progress['secs'] ?? 0),
            'totlen'      => (int) ($progress['totlen'] ?? 0),
            'canSeek'     => (bool) ($progress['canSeek'] ?? false),
            'song'        => (int) ($progress['song'] ?? -1),
            'stream'      => (bool) ($progress['stream'] ?? false),
            'repeat'      => (int) $this->GetValue('Repeat'),
            'shuffle'     => (bool) $this->GetValue('Shuffle'),
            'motionOffAt' => $motionOffAt,
            'motion'      => $this->ReadPropertyInteger('MotionVariable') > 0,
            'motionPausedUntil' => $this->IsMotionPaused() ? $this->ReadAttributeInteger('MotionPausedUntil') : 0,
            'sleepAt'     => $this->GetTimerInterval('SleepOff') > 0 ? (int) $this->GetBuffer('SleepAt') : 0,
            'spotify'     => $this->SpotifyAvailable(),
            'favorites'   => array_map(fn ($f) => ['id' => $f['id'], 'name' => $f['name'], 'text2' => $f['text2'] ?? '', 'url' => $f['url']], $this->GetFavorites()),
            'canSaveCurrent' => $this->GetCurrentFavoriteCandidate() !== null,
            'powerOnVolume' => $this->ReadPropertyInteger('PowerOnVolume'),
            'favNumbers'  => $this->ReadPropertyInteger('KNXVariable') > 0 ? $this->FavoriteNumberMap() : null,
            'powerOnVolumeAlways' => $this->ReadPropertyBoolean('PowerOnVolumeAlways')
        ];
    }

    /** Schickt den aktuellen Zustand an alle geöffneten Kacheln (nur bei Änderungen). */
    private function PushTile(bool $force = false)
    {
        $json = json_encode(['state' => $this->BuildTileState()], JSON_INVALID_UTF8_SUBSTITUTE);
        $hash = md5($json);
        if (!$force && $hash === $this->GetBuffer('TileHash')) {
            return;
        }
        $this->SetBuffer('TileHash', $hash);
        $this->UpdateVisualizationValue($json);
    }

    private function ResolveImageURL(string $image): string
    {
        if (stripos($image, 'http') === 0) {
            return $image;
        }
        $url = $this->BaseURL() . $image;
        if (strpos($url, '/Artwork') !== false && strpos($url, 'followRedirects') === false) {
            $url .= (strpos($url, '?') === false ? '?' : '&') . 'followRedirects=1';
        }
        return $url;
    }

    /** Bild als data-URL, bei Bedarf verkleinert (spart Datenmenge in der Kachel). */
    private function ToDataURL(string $data, int $maxSize): string
    {
        $info = @getimagesizefromstring($data);
        if ($info === false) {
            return '';
        }
        $mime = $info['mime'];
        if (function_exists('imagecreatefromstring') && ($info[0] > $maxSize || $info[1] > $maxSize)) {
            $image = @imagecreatefromstring($data);
            if ($image !== false) {
                $width = $info[0] >= $info[1] ? $maxSize : (int) round($info[0] * $maxSize / $info[1]);
                $scaled = imagescale($image, max(1, $width));
                if ($scaled !== false) {
                    ob_start();
                    imagejpeg($scaled, null, 82);
                    $data = ob_get_clean();
                    $mime = 'image/jpeg';
                }
            }
        }
        return 'data:' . $mime . ';base64,' . base64_encode($data);
    }

    // ---------------------------------------------------------------------
    // Symcon-Favoriten (eigene Liste, unabhängig von den BluOS-Presets)
    // ---------------------------------------------------------------------

    /** Fügt einen Favoriten hinzu. URL = Abspiel-Pfad des Players (z. B. "/Play?url=...") oder "sp:play:spotify:..." */
    public function AddFavorite(string $Name, string $URL, string $ImageURL)
    {
        $image = '';
        if ($ImageURL !== '') {
            $image = stripos($ImageURL, 'https://') === 0 ? $ImageURL : $this->ImageToDataURL($this->ResolveImageURL($ImageURL), 160);
        }
        return $this->StoreFavorite($Name, $URL, $image, '');
    }

    public function PlayFavorite(string $ID)
    {
        foreach ($this->GetFavorites() as $index => $favorite) {
            if ($favorite['id'] === $ID) {
                $this->SetValueIfChanged('SymconFavorite', $index + 1);
                $this->TileBrowsePlay($favorite['url'], '');
                return true;
            }
        }
        return false;
    }

    public function DeleteFavorite(string $ID)
    {
        $favorites = array_values(array_filter($this->GetFavorites(), fn ($f) => $f['id'] !== $ID));
        $this->SaveFavorites($favorites);
        return true;
    }

    public function RenameFavorite(string $ID, string $Name)
    {
        $Name = trim($Name);
        if ($Name === '') {
            return false;
        }
        $favorites = $this->GetFavorites();
        foreach ($favorites as &$favorite) {
            if ($favorite['id'] === $ID) {
                $favorite['name'] = mb_substr($Name, 0, 80);
            }
        }
        $this->SaveFavorites($favorites);
        return true;
    }

    /** Verschiebt einen Favoriten um $Delta Plätze (-1 = nach vorne, 1 = nach hinten). */
    public function MoveFavorite(string $ID, int $Delta)
    {
        $favorites = $this->GetFavorites();
        foreach ($favorites as $index => $favorite) {
            if ($favorite['id'] === $ID) {
                $target = max(0, min(count($favorites) - 1, $index + $Delta));
                array_splice($favorites, $index, 1);
                array_splice($favorites, $target, 0, [$favorite]);
                break;
            }
        }
        $this->SaveFavorites($favorites);
        return true;
    }

    /** Liefert die Symcon-Favoriten als JSON (ohne Bilder). */
    public function GetFavoriteList()
    {
        return json_encode(array_map(fn ($f) => ['id' => $f['id'], 'name' => $f['name'], 'url' => $f['url']], $this->GetFavorites()));
    }

    private function GetFavorites(): array
    {
        $favorites = json_decode($this->ReadAttributeString('SymconFavorites'), true);
        return is_array($favorites) ? $favorites : [];
    }

    private function SaveFavorites(array $favorites)
    {
        $this->WriteAttributeString('SymconFavorites', json_encode(array_values($favorites)));
        $this->UpdateFavoriteProfile();
        $this->SendTile(['favImages' => (object) $this->GetFavoriteImages()]);
        $this->PushTile(true);
    }

    private function GetFavoriteImages(): array
    {
        $images = [];
        foreach ($this->GetFavorites() as $favorite) {
            if (!empty($favorite['image'])) {
                $images[$favorite['id']] = $favorite['image'];
            }
        }
        return $images;
    }

    private function StoreFavorite(string $name, string $url, string $image, string $text2): bool
    {
        $name = trim($name);
        if ($name === '' || $url === '') {
            return false;
        }
        $favorites = $this->GetFavorites();
        foreach ($favorites as $favorite) {
            if ($favorite['url'] === $url) {
                return false; // schon vorhanden
            }
        }
        if (count($favorites) >= 60) {
            return false;
        }
        $favorites[] = ['id' => substr(md5($url . microtime()), 0, 10), 'name' => mb_substr($name, 0, 80), 'url' => $url, 'image' => $image, 'text2' => $text2];
        $this->SaveFavorites($favorites);
        return true;
    }

    private function TileFavoriteAdd(array $item)
    {
        $url = (string) ($item['url'] ?? '');
        if ($url === '' || !($url[0] === '/' || strpos($url, 'sp:play:') === 0)) {
            return;
        }
        $image = (string) ($item['image'] ?? '');
        if ($image !== '' && stripos($image, 'https://') !== 0) {
            $image = '';
        }
        if ($image === '' && !empty($item['imageKey'])) {
            $image = $this->ImageToDataURL((string) $item['imageKey'], 160);
        }
        $added = $this->StoreFavorite((string) ($item['name'] ?? ''), $url, $image, (string) ($item['text2'] ?? ''));
        $this->SendTile(['toast' => ['nonce' => '', 'text' => $added ? '★ „' . ($item['name'] ?? '') . '“ als Favorit gespeichert' : 'Ist schon ein Favorit.']]);
    }

    /** Laufenden Radiosender/Stream/Eingang als Favorit speichern. */
    private function TileFavoriteAddCurrent()
    {
        $candidate = $this->GetCurrentFavoriteCandidate();
        if ($candidate === null) {
            $this->SendTile(['toast' => ['nonce' => '', 'text' => 'Nur Radiosender, Streams und Eingänge lassen sich direkt speichern. Alben und Playlists speicherst du mit dem Stern unter „Musik“.']]);
            return;
        }
        $image = '';
        $cover = @IPS_GetObjectIDByIdent('Cover', $this->InstanceID);
        if ($cover !== false) {
            $content = base64_decode((string) @IPS_GetMediaContent($cover));
            if (strlen($content) > 100) {
                $image = $this->ToDataURL($content, 160);
            }
        }
        $added = $this->StoreFavorite($candidate['name'], $candidate['url'], $image, $candidate['text2']);
        $this->SendTile(['toast' => ['nonce' => '', 'text' => $added ? '★ „' . $candidate['name'] . '“ als Favorit gespeichert' : 'Ist schon ein Favorit.']]);
    }

    private function GetCurrentFavoriteCandidate(): ?array
    {
        $progress = json_decode($this->GetBuffer('Progress') ?: '{}', true);
        $stream = (string) ($progress['streamUrl'] ?? '');
        if ($stream === '' || stripos($stream, 'spotify') === 0 || !$this->GetValue('Power')) {
            return null;
        }
        $service = (string) $this->GetValue('Service');
        $title = (string) $this->GetValue('Title');
        // Bei Radio steht der Sendername meist in Titel oder Album/Info
        $name = $title !== '' ? $title : (string) $this->GetValue('Album');
        return ['name' => $name !== '' ? $name : $service, 'url' => '/Play?url=' . rawurlencode($stream), 'text2' => $service];
    }

    private function ImageToDataURL(string $url, int $size): string
    {
        $data = $this->Download($url);
        return $data !== null ? $this->ToDataURL($data, $size) : '';
    }

    private function UpdateFavoriteProfile()
    {
        $profile = 'BLUOS.SymconFav.' . $this->InstanceID;
        if (!IPS_VariableProfileExists($profile)) {
            return;
        }
        foreach (IPS_GetVariableProfile($profile)['Associations'] as $association) {
            IPS_SetVariableProfileAssociation($profile, $association['Value'], '', '', -1);
        }
        IPS_SetVariableProfileAssociation($profile, 0, '-', '', -1);
        foreach ($this->GetFavorites() as $index => $favorite) {
            IPS_SetVariableProfileAssociation($profile, $index + 1, $favorite['name'], '', -1);
        }
    }

    // ---------------------------------------------------------------------
    // Sleep-Timer, Spulen, Auto-Aus-Pause, Gruppenlautstärke
    // ---------------------------------------------------------------------

    /** Schaltet den Player nach X Minuten aus (0 = Sleep-Timer aus). */
    public function SetSleepTimer(int $Minutes)
    {
        if ($Minutes <= 0) {
            $this->SetTimerInterval('SleepOff', 0);
            $this->SetBuffer('SleepAt', '');
        } else {
            $this->SetTimerInterval('SleepOff', $Minutes * 60 * 1000);
            $this->SetBuffer('SleepAt', (string) (time() + $Minutes * 60));
        }
        $this->PushTile(true);
    }

    /** Wird vom Sleep-Timer aufgerufen. */
    public function SleepTimeout()
    {
        $this->SetTimerInterval('SleepOff', 0);
        $this->SetBuffer('SleepAt', '');
        if ($this->GetValue('Power')) {
            $this->PowerOff();
        }
        $this->PushTile(true);
    }

    /** Springt im aktuellen Titel an eine Position (Sekunden). */
    public function Seek(int $Seconds)
    {
        $this->Request('/Play?seek=' . max(0, $Seconds));
        $this->RefreshSoon();
    }

    /** Auto-Aus durch den Bewegungsmelder bis morgen früh 4 Uhr pausieren (true) oder wieder aktivieren (false). */
    public function PauseMotionOff(bool $Pause)
    {
        if ($Pause) {
            $until = strtotime('today 04:00');
            if ($until <= time()) {
                $until = strtotime('tomorrow 04:00');
            }
            $this->WriteAttributeInteger('MotionPausedUntil', $until);
            $this->SetTimerInterval('MotionOff', 0);
        } else {
            $this->WriteAttributeInteger('MotionPausedUntil', 0);
            $this->CheckMotionTimer();
        }
        $this->PushTile(true);
    }

    private function IsMotionPaused(): bool
    {
        $until = $this->ReadAttributeInteger('MotionPausedUntil');
        if ($until > 0 && time() >= $until) {
            $this->WriteAttributeInteger('MotionPausedUntil', 0);
            return false;
        }
        return $until > 0;
    }

    /** Ganze Gruppe lauter/leiser (dB), funktioniert von jedem Raum der Gruppe aus. */
    private function TileGroupVolume(int $delta)
    {
        $groupKey = (int) $this->GetValue('Group');
        if ($groupKey == 0 || $groupKey == $this->InstanceID) {
            $this->ChangeGroupVolume($delta);
        } elseif ($this->IsBluOSInstance($groupKey)) {
            BLUOS_ChangeGroupVolume($groupKey, $delta);
        }
        $this->RefreshAllPlayersSoon();
    }

    /** "Alle Räume": alle Player spielen die Musik dieser Gruppe. */
    private function TileGroupAll()
    {
        $groupKey = (int) $this->GetValue('Group');
        if ($groupKey != 0 && $groupKey != $this->InstanceID && $this->IsBluOSInstance($groupKey)) {
            BLUOS_GroupAll($groupKey);
        } else {
            $this->GroupAll();
        }
        $this->PushTile(true);
    }

    // ---------------------------------------------------------------------
    // Warteschlange
    // ---------------------------------------------------------------------

    /** Spielt einen Titel der Warteschlange (Position ab 0). */
    public function PlayQueueItem(int $Position)
    {
        $this->Request('/Play?seek=0&id=' . max(0, $Position));
        $this->RefreshSoon();
    }

    private function SendQueue(string $nonce)
    {
        $xml = $this->Request('/Playlist?start=0&end=199');
        $items = [];
        if ($xml !== null) {
            foreach ($xml->song as $song) {
                $items[] = [
                    'id'     => (int) $song['id'],
                    'title'  => (string) $song->title,
                    'artist' => (string) $song->art,
                    'album'  => (string) $song->alb
                ];
            }
        }
        $progress = json_decode($this->GetBuffer('Progress') ?: '{}', true);
        $this->SendTile(['queue' => [
            'nonce'   => $nonce,
            'error'   => $xml === null ? 'Warteschlange konnte nicht geladen werden.' : '',
            'name'    => $xml !== null ? (string) $xml['name'] : '',
            'length'  => $xml !== null ? (int) $xml['length'] : 0,
            'current' => (int) ($progress['song'] ?? -1),
            'stream'  => (bool) ($progress['stream'] ?? false),
            'items'   => $items
        ]]);
    }

    // ---------------------------------------------------------------------
    // Musik: Stöbern und Suchen (BluOS-Dienste, Eingänge, Spotify)
    // ---------------------------------------------------------------------

    private function TileBrowse(array $request)
    {
        $nonce = (string) ($request['nonce'] ?? '');
        $key = (string) ($request['key'] ?? '');
        $query = trim((string) ($request['q'] ?? ''));
        $append = (bool) ($request['append'] ?? false);

        if ($key === '') {
            $result = $this->BrowseRoot();
        } elseif ($key === 'inputs') {
            $result = ['title' => 'Eingänge', 'items' => $this->GetInputItems()];
        } elseif (strpos($key, 'sp:') === 0) {
            $result = $this->SpotifyBrowse($key, $query);
        } else {
            $path = '/Browse?key=' . rawurlencode($key) . ($query !== '' ? '&q=' . rawurlencode($query) : '');
            $xml = $this->Request($path);
            $result = $xml !== null ? $this->ParseBrowse($xml) : ['error' => 'Der Player hat nicht geantwortet.'];
        }

        // Bilder: https direkt laden lassen, lokale/http-Bilder über das Modul ausliefern
        $proxy = [];
        foreach ($result['items'] ?? [] as $index => $item) {
            $image = (string) ($item['image'] ?? '');
            if ($image === '' || stripos($image, 'https://') === 0) {
                continue;
            }
            $url = $this->ResolveImageURL($image);
            $result['items'][$index]['image'] = '';
            $result['items'][$index]['imageKey'] = $url;
            $proxy[$url] = true;
        }

        $result += ['title' => '', 'items' => [], 'searchKey' => '', 'nextKey' => '', 'error' => ''];
        $result['nonce'] = $nonce;
        $result['key'] = $key;
        $result['q'] = $query;
        $result['append'] = $append;
        $this->SendTile(['browse' => $result]);

        if (count($proxy) > 0) {
            $this->SendProxiedImages(array_slice(array_keys($proxy), 0, 80), $nonce);
        }
    }

    private function BrowseRoot(): array
    {
        $items = [];
        if ($this->SpotifyAvailable()) {
            $items[] = ['type' => 'link', 'text' => 'Spotify', 'text2' => 'Deine Playlists und Suche', 'browseKey' => 'sp:root', 'icon' => 'spotify'];
        }

        $hasInputs = false;
        $xml = $this->Request('/Browse');
        if ($xml !== null) {
            foreach ($this->ParseBrowse($xml)['items'] as $item) {
                if ($this->SpotifyAvailable() && stripos($item['text'], 'spotify') !== false) {
                    continue; // Spotify läuft über das Spotify-Modul
                }
                if (!empty($item['inputType'])) {
                    $hasInputs = true;
                }
                $items[] = $item;
            }
        }

        if (!$hasInputs && count($this->GetInputItems()) > 0) {
            $items[] = ['type' => 'link', 'text' => 'Eingänge', 'text2' => 'Bluetooth, Optisch, HDMI …', 'browseKey' => 'inputs', 'icon' => 'input'];
        }
        return [
            'title' => 'Musik',
            'items' => $items,
            'error' => $xml === null && count($items) == 0 ? 'Der Player hat nicht geantwortet.' : ''
        ];
    }

    private function ParseBrowse(SimpleXMLElement $xml): array
    {
        $result = [
            'title'     => (string) $xml['serviceName'],
            'searchKey' => (string) $xml['searchKey'],
            'nextKey'   => (string) $xml['nextKey'],
            'items'     => []
        ];
        foreach ($xml->children() as $child) {
            if ($child->getName() === 'item') {
                $result['items'][] = $this->ParseBrowseItem($child);
            } elseif ($child->getName() === 'category') {
                $result['items'][] = ['type' => 'section', 'text' => (string) $child['text']];
                foreach ($child->item as $item) {
                    $result['items'][] = $this->ParseBrowseItem($item);
                }
                if ((string) $child['nextKey'] !== '') {
                    $result['items'][] = ['type' => 'link', 'text' => 'Mehr …', 'browseKey' => (string) $child['nextKey']];
                }
            }
        }
        return $result;
    }

    private function ParseBrowseItem(SimpleXMLElement $item): array
    {
        $type = (string) $item['type'];
        $playURL = (string) $item['playURL'];
        // Einzelne Titel: mit autoplayURL läuft danach das Album/die Playlist weiter
        if ($type === 'track' && (string) $item['autoplayURL'] !== '') {
            $playURL = (string) $item['autoplayURL'];
        }
        if ($playURL === '' && (string) $item['URL'] !== '' && (string) $item['inputType'] !== '') {
            $playURL = '/Play?url=' . rawurlencode((string) $item['URL']);
        }
        return [
            'type'      => $type,
            'text'      => (string) $item['text'],
            'text2'     => (string) $item['text2'],
            'image'     => (string) $item['image'],
            'browseKey' => (string) $item['browseKey'],
            'playURL'   => $playURL,
            'inputType' => (string) $item['inputType'],
            'contextMenuKey' => (string) $item['contextMenuKey'],
            'actionURL' => (string) $item['actionURL']
        ];
    }

    private function GetInputItems(): array
    {
        $cached = $this->GetBuffer('InputItems');
        if ($cached !== '') {
            return json_decode($cached, true);
        }
        $items = [];
        $xml = $this->Request('/RadioBrowse?service=Capture');
        if ($xml !== null) {
            foreach ($xml->xpath('//item') ?: [] as $item) {
                $url = (string) $item['URL'];
                if ($url === '') {
                    continue;
                }
                $items[] = [
                    'type'      => 'audio',
                    'text'      => (string) $item['text'],
                    'text2'     => '',
                    'image'     => (string) $item['image'],
                    'browseKey' => '',
                    'playURL'   => '/Play?url=' . rawurlencode($url),
                    'inputType' => (string) $item['inputType'],
                    'icon'      => 'input'
                ];
            }
            $this->SetBuffer('InputItems', json_encode($items));
        }
        return $items;
    }

    private function TileBrowsePlay(string $url, string $nonce)
    {
        if (strpos($url, 'sp:play:') === 0) {
            $this->SpotifyPlay(substr($url, 8), $nonce);
            return;
        }
        // Nur Pfade auf diesem Player zulassen
        if (stripos($url, $this->BaseURL()) === 0) {
            $url = substr($url, strlen($this->BaseURL()));
        }
        if ($url === '' || $url[0] !== '/') {
            $this->SendTile(['toast' => ['nonce' => $nonce, 'text' => 'Dieser Eintrag lässt sich nicht direkt abspielen.']]);
            return;
        }
        $this->WriteAttributeBoolean('AutoOff', false);
        $result = $this->Request($url);
        if ($result === null) {
            $this->SendTile(['toast' => ['nonce' => $nonce, 'text' => 'Der Player konnte das nicht abspielen.']]);
        }
        $this->RefreshSoon();
    }

    /** Lädt Bilder (lokal vom Player oder per http) und schickt sie verkleinert an die Kachel. */
    private function SendProxiedImages(array $urls, string $nonce)
    {
        $cache = json_decode($this->GetBuffer('ImageCache') ?: '{}', true);
        $batch = [];
        foreach ($urls as $url) {
            if (!isset($cache[$url])) {
                $data = $this->Download($url);
                $cache[$url] = $data !== null ? $this->ToDataURL($data, 120) : '';
            }
            if ($cache[$url] !== '') {
                $batch[$url] = $cache[$url];
            }
            if (count($batch) >= 10) {
                $this->SendTile(['browseImages' => ['nonce' => $nonce, 'map' => $batch]]);
                $batch = [];
            }
        }
        if (count($batch) > 0) {
            $this->SendTile(['browseImages' => ['nonce' => $nonce, 'map' => $batch]]);
        }
        if (count($cache) > 150) {
            $cache = array_slice($cache, -150, null, true);
        }
        $this->SetBuffer('ImageCache', json_encode($cache));
    }

    private function SendTile(array $message)
    {
        $this->UpdateVisualizationValue(json_encode($message, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    // ---------------------------------------------------------------------
    // Spotify (über das Symcon-Spotify-Modul, Wiedergabe per Spotify Connect)
    // ---------------------------------------------------------------------

    private function SpotifyAvailable(): bool
    {
        $id = $this->ReadPropertyInteger('SpotifyInstance');
        return $id > 0 && IPS_InstanceExists($id) && function_exists('SPO_MakeAPIRequest');
    }

    private function SpotifyApi(string $method, string $path, string $body = ''): ?array
    {
        $response = @SPO_MakeAPIRequest($this->ReadPropertyInteger('SpotifyInstance'), $method, $path, $body);
        if ($response === false || $response === null) {
            $this->SendDebug('Spotify', $method . ' ' . $path . ' fehlgeschlagen', 0);
            return null;
        }
        if ($response === '') {
            return [];
        }
        $data = json_decode($response, true);
        if (!is_array($data) || isset($data['error'])) {
            $this->SendDebug('Spotify', $method . ' ' . $path . ' => ' . substr((string) $response, 0, 300), 0);
            return null;
        }
        return $data;
    }

    private function SpotifyImage(array $images): string
    {
        if (count($images) == 0) {
            return '';
        }
        // kleinstes Bild mit mindestens 120 px, sonst das größte
        usort($images, fn ($a, $b) => ($a['width'] ?? 0) <=> ($b['width'] ?? 0));
        foreach ($images as $image) {
            if (($image['width'] ?? 0) >= 120 || ($image['width'] ?? null) === null) {
                return (string) $image['url'];
            }
        }
        return (string) end($images)['url'];
    }

    private function SpotifyBrowse(string $key, string $query): array
    {
        if (!$this->SpotifyAvailable()) {
            return ['error' => 'Keine Spotify-Instanz eingerichtet.'];
        }
        $parts = explode(':', $key);

        if ($key === 'sp:root') {
            return [
                'title'     => 'Spotify',
                'searchKey' => 'sp:search',
                'items'     => [
                    ['type' => 'link', 'text' => 'Meine Playlists', 'browseKey' => 'sp:playlists', 'icon' => 'list'],
                    ['type' => 'link', 'text' => 'Gespeicherte Alben', 'browseKey' => 'sp:albums', 'icon' => 'album']
                ]
            ];
        }

        if ($parts[1] === 'playlists' || $parts[1] === 'albums') {
            $offset = (int) ($parts[2] ?? 0);
            $isAlbums = $parts[1] === 'albums';
            $data = $this->SpotifyApi('GET', ($isAlbums ? '/me/albums' : '/me/playlists') . '?limit=50&offset=' . $offset);
            if ($data === null) {
                return ['error' => 'Spotify hat nicht geantwortet. Ist das Spotify-Modul verbunden?'];
            }
            $items = [];
            foreach ($data['items'] ?? [] as $entry) {
                $object = $isAlbums ? ($entry['album'] ?? []) : $entry;
                if (empty($object['uri'])) {
                    continue;
                }
                $items[] = $this->SpotifyItem($object);
            }
            return [
                'title'     => $isAlbums ? 'Gespeicherte Alben' : 'Meine Playlists',
                'searchKey' => 'sp:search',
                'items'     => $items,
                'nextKey'   => !empty($data['next']) ? 'sp:' . $parts[1] . ':' . ($offset + 50) : ''
            ];
        }

        if ($parts[1] === 'pl' && isset($parts[2])) {
            $offset = (int) ($parts[3] ?? 0);
            $data = $this->SpotifyApi('GET', '/playlists/' . rawurlencode($parts[2]) . '/tracks?limit=50&offset=' . $offset);
            if ($data === null) {
                return ['error' => 'Playlist konnte nicht geladen werden.'];
            }
            $context = 'spotify:playlist:' . $parts[2];
            $items = [['type' => 'audio', 'text' => 'Ganze Playlist abspielen', 'playURL' => 'sp:play:' . $context, 'icon' => 'play']];
            foreach ($data['items'] ?? [] as $entry) {
                $track = $entry['track'] ?? null;
                if (!is_array($track) || empty($track['uri'])) {
                    continue;
                }
                $items[] = $this->SpotifyTrackItem($track, $context);
            }
            return [
                'title'   => 'Playlist',
                'items'   => $items,
                'nextKey' => !empty($data['next']) ? 'sp:pl:' . $parts[2] . ':' . ($offset + 50) : ''
            ];
        }

        if ($parts[1] === 'album' && isset($parts[2])) {
            $album = $this->SpotifyApi('GET', '/albums/' . rawurlencode($parts[2]));
            if ($album === null) {
                return ['error' => 'Album konnte nicht geladen werden.'];
            }
            $items = [['type' => 'audio', 'text' => 'Ganzes Album abspielen', 'playURL' => 'sp:play:' . $album['uri'], 'icon' => 'play']];
            $image = $this->SpotifyImage($album['images'] ?? []);
            foreach ($album['tracks']['items'] ?? [] as $track) {
                $track['album'] = ['images' => [], 'image_url' => $image];
                $items[] = $this->SpotifyTrackItem($track, $album['uri']);
            }
            return ['title' => (string) ($album['name'] ?? 'Album'), 'items' => $items];
        }

        if ($parts[1] === 'search') {
            if ($query === '') {
                return ['title' => 'Spotify-Suche', 'searchKey' => 'sp:search', 'items' => []];
            }
            $data = $this->SpotifyApi('GET', '/search?type=track,album,playlist,artist&limit=8&q=' . rawurlencode($query));
            if ($data === null) {
                return ['error' => 'Die Spotify-Suche ist fehlgeschlagen.'];
            }
            $items = [];
            $sections = ['tracks' => 'Titel', 'artists' => 'Künstler', 'albums' => 'Alben', 'playlists' => 'Playlists'];
            foreach ($sections as $section => $caption) {
                $entries = array_filter($data[$section]['items'] ?? [], fn ($e) => is_array($e) && !empty($e['uri']));
                if (count($entries) == 0) {
                    continue;
                }
                $items[] = ['type' => 'section', 'text' => $caption];
                foreach ($entries as $entry) {
                    $items[] = $section === 'tracks' ? $this->SpotifyTrackItem($entry, '') : $this->SpotifyItem($entry);
                }
            }
            return ['title' => 'Suche: ' . $query, 'searchKey' => 'sp:search', 'items' => $items];
        }

        return ['error' => 'Unbekannter Spotify-Eintrag.'];
    }

    private function SpotifyItem(array $object): array
    {
        $type = (string) ($object['type'] ?? '');
        $text2 = '';
        $browseKey = '';
        if ($type === 'playlist') {
            $text2 = trim(($object['owner']['display_name'] ?? '') . (isset($object['tracks']['total']) ? ' · ' . $object['tracks']['total'] . ' Titel' : ''), ' ·');
            $browseKey = 'sp:pl:' . $object['id'];
        } elseif ($type === 'album') {
            $text2 = implode(', ', array_column($object['artists'] ?? [], 'name'));
            $browseKey = 'sp:album:' . $object['id'];
        } elseif ($type === 'artist') {
            $text2 = 'Künstler';
        }
        return [
            'type'      => $type,
            'text'      => (string) ($object['name'] ?? ''),
            'text2'     => $text2,
            'image'     => $this->SpotifyImage($object['images'] ?? []),
            'browseKey' => $browseKey,
            'playURL'   => 'sp:play:' . $object['uri']
        ];
    }

    private function SpotifyTrackItem(array $track, string $context): array
    {
        $image = $track['album']['image_url'] ?? $this->SpotifyImage($track['album']['images'] ?? []);
        return [
            'type'      => 'track',
            'text'      => (string) ($track['name'] ?? ''),
            'text2'     => implode(', ', array_column($track['artists'] ?? [], 'name')),
            'image'     => (string) $image,
            'browseKey' => '',
            'playURL'   => 'sp:play:' . ($context !== '' ? $context . '|' . $track['uri'] : $track['uri'])
        ];
    }

    /** Spielt eine Spotify-URI auf diesem Player (Spotify Connect). $spec = "kontextUri" oder "kontextUri|titelUri". */
    private function SpotifyPlay(string $spec, string $nonce)
    {
        if (!$this->SpotifyAvailable()) {
            return;
        }
        [$uri, $track] = array_pad(explode('|', $spec, 2), 2, '');

        $deviceID = $this->FindSpotifyDevice();
        if ($deviceID === '') {
            $name = $this->GetSpotifyDeviceName();
            $this->SendTile(['toast' => ['nonce' => $nonce, 'text' => 'Spotify kennt den Player „' . $name . '“ noch nicht. Wähle ihn einmal in der Spotify-App als Lautsprecher aus und versuche es dann erneut.']]);
            return;
        }

        $body = strpos($uri, 'spotify:track:') === 0 ? ['uris' => [$uri]] : ['context_uri' => $uri];
        if ($track !== '') {
            $body['offset'] = ['uri' => $track];
        }
        $result = $this->SpotifyApi('PUT', '/me/player/play?device_id=' . rawurlencode($deviceID), json_encode($body));
        if ($result === null) {
            $this->SendTile(['toast' => ['nonce' => $nonce, 'text' => 'Spotify konnte die Wiedergabe nicht starten.']]);
            return;
        }
        $this->WriteAttributeBoolean('AutoOff', false);
        $this->SetTimerInterval('Update', 3000);
    }

    private function GetSpotifyDeviceName(): string
    {
        $name = trim($this->ReadPropertyString('SpotifyDevice'));
        if ($name === '') {
            $name = $this->GetBuffer('PlayerName');
        }
        return $name !== '' ? $name : IPS_GetName($this->InstanceID);
    }

    private function FindSpotifyDevice(): string
    {
        $data = $this->SpotifyApi('GET', '/me/player/devices');
        if ($data === null) {
            return '';
        }
        $wanted = mb_strtolower($this->GetSpotifyDeviceName());
        $fallback = '';
        foreach ($data['devices'] ?? [] as $device) {
            $name = mb_strtolower((string) ($device['name'] ?? ''));
            if ($name === $wanted) {
                return (string) $device['id'];
            }
            if ($fallback === '' && $wanted !== '' && (strpos($name, $wanted) !== false || strpos($wanted, $name) !== false)) {
                $fallback = (string) $device['id'];
            }
        }
        return $fallback;
    }

    // ---------------------------------------------------------------------
    // Bewegungsmelder
    // ---------------------------------------------------------------------

    private function IsMotion($value): bool
    {
        $motion = (bool) $value;
        return $this->ReadPropertyBoolean('MotionInvert') ? !$motion : $motion;
    }

    private function HandleMotion(bool $motion, bool $changed)
    {
        if ($motion) {
            if ($this->GetTimerInterval('MotionOff') > 0) {
                $this->SendDebug('Motion', 'Bewegung - Abschalt-Timer gestoppt', 0);
            }
            $this->SetTimerInterval('MotionOff', 0);
            if ($changed && $this->ReadPropertyBoolean('MotionResume') && $this->ReadAttributeBoolean('AutoOff')) {
                $this->SendDebug('Motion', 'Bewegung - schalte wieder ein', 0);
                $this->PowerOn();
            }
            $this->PushTile();
            return;
        }
        $this->StartMotionTimerIfNeeded();
        $this->PushTile();
    }

    /** Startet den Abschalt-Timer, wenn Musik läuft, aber keine Bewegung da ist. */
    private function CheckMotionTimer()
    {
        $motionID = $this->ReadPropertyInteger('MotionVariable');
        if ($motionID == 0 || !IPS_VariableExists($motionID)) {
            return;
        }
        if ($this->IsMotion(GetValue($motionID))) {
            $this->SetTimerInterval('MotionOff', 0);
        } else {
            $this->StartMotionTimerIfNeeded();
        }
    }

    private function StartMotionTimerIfNeeded()
    {
        if (!$this->GetValue('Power') || $this->IsMotionPaused()) {
            $this->SetTimerInterval('MotionOff', 0);
            return;
        }
        if ($this->GetTimerInterval('MotionOff') == 0) {
            $minutes = max(1, $this->ReadPropertyInteger('MotionDelay'));
            $this->SetTimerInterval('MotionOff', $minutes * 60 * 1000);
            $this->SetBuffer('MotionOffAt', (string) (time() + $minutes * 60));
            $this->SendDebug('Motion', 'Keine Bewegung - Abschaltung in ' . $minutes . ' min', 0);
        }
    }

    // ---------------------------------------------------------------------
    // Hilfsfunktionen
    // ---------------------------------------------------------------------

    private function RefreshSoon()
    {
        // Player braucht einen Moment für neue Metadaten/Cover
        $this->SetTimerInterval('Update', 1500);
    }

    private function BaseURL(): string
    {
        return 'http://' . trim($this->ReadPropertyString('Host')) . ':' . $this->ReadPropertyInteger('Port');
    }

    private function Request(string $path): ?SimpleXMLElement
    {
        return $this->HttpXml($this->BaseURL() . $path);
    }

    private function RequestTo(string $ip, int $port, string $path): ?SimpleXMLElement
    {
        return $this->HttpXml('http://' . $ip . ':' . $port . $path);
    }

    private function HttpXml(string $url): ?SimpleXMLElement
    {
        $body = $this->Download($url);
        if ($body === null) {
            return null;
        }
        $this->SendDebug('HTTP', $url . ' => ' . substr($body, 0, 400), 0);
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($body);
        libxml_use_internal_errors($previous);
        if ($xml === false) {
            // Manche Befehle antworten ohne XML - Verbindung war trotzdem erfolgreich
            return new SimpleXMLElement('<response/>');
        }
        return $xml;
    }

    private function Download(string $url): ?string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => 6,
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($body === false || $code < 200 || $code >= 300) {
            $this->SendDebug('HTTP-Fehler', $url . ' (' . ($error !== '' ? $error : 'HTTP ' . $code) . ')', 0);
            return null;
        }
        return $body;
    }

    private function SetValueIfChanged(string $ident, $value)
    {
        $id = @$this->GetIDForIdent($ident);
        if ($id === false || $id === 0) {
            return;
        }
        if (GetValue($id) !== $value) {
            $this->SetValue($ident, $value);
        }
    }

    private function GetFirstPresetID(): ?int
    {
        $xml = $this->Request('/Presets');
        if ($xml === null) {
            return null;
        }
        foreach ($xml->preset as $preset) {
            return (int) $preset['id'];
        }
        return null;
    }

    private function CreateProfiles()
    {
        foreach (['BLUOS.Presets.' . $this->InstanceID => 'Star', 'BLUOS.Group.' . $this->InstanceID => 'Speaker', 'BLUOS.SymconFav.' . $this->InstanceID => 'Star'] as $name => $icon) {
            if (!IPS_VariableProfileExists($name)) {
                IPS_CreateVariableProfile($name, 1);
                IPS_SetVariableProfileIcon($name, $icon);
                IPS_SetVariableProfileAssociation($name, 0, '-', '', -1);
            }
        }
        if (!IPS_VariableProfileExists('~Repeat') && !IPS_VariableProfileExists('BLUOS.Repeat')) {
            IPS_CreateVariableProfile('BLUOS.Repeat', 1);
            IPS_SetVariableProfileIcon('BLUOS.Repeat', 'Repeat');
            IPS_SetVariableProfileAssociation('BLUOS.Repeat', self::REPEAT_OFF, 'Aus', '', -1);
            IPS_SetVariableProfileAssociation('BLUOS.Repeat', self::REPEAT_ALL, 'Alle', '', -1);
            IPS_SetVariableProfileAssociation('BLUOS.Repeat', self::REPEAT_ONE, 'Titel', '', -1);
        }
    }

    private function ResetProfile(string $name, int $type, string $icon)
    {
        if (IPS_VariableProfileExists($name)) {
            foreach (IPS_GetVariableProfile($name)['Associations'] as $association) {
                IPS_SetVariableProfileAssociation($name, $association['Value'], '', '', -1);
            }
        } else {
            IPS_CreateVariableProfile($name, $type);
        }
        IPS_SetVariableProfileIcon($name, $icon);
    }

    private function ProfileOr(string $preferred, string $fallback): string
    {
        return IPS_VariableProfileExists($preferred) ? $preferred : $fallback;
    }
}
