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
        $this->RegisterPropertyInteger('OffMode', 0);       // 0 = Stopp, 1 = Pause
        $this->RegisterPropertyInteger('GroupOffMode', 0);  // 0 = nur diesen Player aus Gruppe lösen, 1 = ganze Gruppe stoppen

        // Bewegungsmelder
        $this->RegisterPropertyInteger('MotionVariable', 0);
        $this->RegisterPropertyInteger('MotionDelay', 15);
        $this->RegisterPropertyBoolean('MotionInvert', false);
        $this->RegisterPropertyBoolean('MotionResume', false);

        // Interner Zustand
        $this->RegisterAttributeString('State', '');
        $this->RegisterAttributeString('CoverURL', '');
        $this->RegisterAttributeString('PresetPrid', '');
        $this->RegisterAttributeString('GroupSignature', '');
        $this->RegisterAttributeString('MasterAddress', '');   // "ip:port" wenn dieser Player Mitglied einer Gruppe ist
        $this->RegisterAttributeString('Slaves', '[]');        // [[ip, port], ...] wenn dieser Player Gruppen-Master ist
        $this->RegisterAttributeString('Actions', '{}');       // skip/back-URLs bei Streams
        $this->RegisterAttributeBoolean('AutoOff', false);     // wurde durch Bewegungsmelder ausgeschaltet

        $this->RegisterTimer('Update', 0, 'BLUOS_Update($_IPS[\'TARGET\']);');
        $this->RegisterTimer('MotionOff', 0, 'BLUOS_MotionTimeout($_IPS[\'TARGET\']);');

        // Eigene Kachel (HTML-SDK)
        $this->SetVisualizationType(1);
    }

    public function Destroy()
    {
        parent::Destroy();

        // Profile nur entfernen, wenn die Instanz wirklich gelöscht wurde
        if (!IPS_InstanceExists($this->InstanceID)) {
            foreach (['BLUOS.Presets.', 'BLUOS.Group.'] as $prefix) {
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
        $this->SetValueIfChanged('Power', $playing);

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
            'secs'   => (int) $xml->secs,
            'totlen' => isset($xml->totlen) && !isset($xml->streamUrl) ? (int) $xml->totlen : 0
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
    // Eigene Kachel (HTML-SDK)
    // ---------------------------------------------------------------------

    public function GetVisualizationTile()
    {
        $initial = [
            'state'        => $this->BuildTileState(),
            'cover'        => $this->GetBuffer('TileCover'),
            'presetImages' => json_decode($this->GetBuffer('TilePresetImages') ?: '{}')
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
            $rooms[] = [
                'id'        => $id,
                'name'      => IPS_GetName($id),
                'member'    => $member,
                'master'    => $member && $id == $groupKey,
                'playing'   => $powerID !== false ? (bool) GetValue($powerID) : false,
                'groupName' => $groupName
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
            'presets'     => json_decode($this->GetBuffer('TilePresets') ?: '[]', true),
            'role'        => $role,
            'masterName'  => $role == 'member' && IPS_ObjectExists($groupKey) ? IPS_GetName($groupKey) : '',
            'rooms'       => $rooms,
            'secs'        => (int) ($progress['secs'] ?? 0),
            'totlen'      => (int) ($progress['totlen'] ?? 0),
            'motionOffAt' => $motionOffAt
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
        if (!$this->GetValue('Power')) {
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
        foreach (['BLUOS.Presets.' . $this->InstanceID => 'Star', 'BLUOS.Group.' . $this->InstanceID => 'Speaker'] as $name => $icon) {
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
