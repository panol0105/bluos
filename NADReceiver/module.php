<?php

declare(strict_types=1);

/**
 * NAD AV-Receiver (z. B. T778) für IP-Symcon
 *
 * Steuerung über das NAD-Textprotokoll per TCP (Port 23, Client Socket als
 * übergeordnete Instanz). Befehle wie "Main.Power=On", Abfragen mit "?".
 * Der Receiver meldet Änderungen (Fernbedienung, Front) selbst.
 *
 * Automatik: Klangmodus je Quelle (z. B. BluOS → Enhanced Stereo) und
 * Kopplung an eine BluOS-Player-Instanz (Wiedergabe schaltet ein/um).
 */
class NADReceiver extends IPSModule
{
    private const CLIENT_SOCKET = '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}';
    private const DATA_TX = '{79827379-F36E-4ADA-8A95-5F8D1DC92FA9}';
    private const BLUOS_MODULE = '{875FB144-EC7E-428F-80EA-7B5437AFF90D}';

    // Profilwert => [Wert im NAD-Protokoll, Anzeigename]
    private const MODES = [
        0  => ['None', 'Stereo (ohne Bearbeitung)'],
        1  => ['EnhancedStereo', 'Enhanced Stereo'],
        2  => ['StereoDownmix', 'Stereo-Downmix'],
        3  => ['AnalogBypass', 'Analog Bypass'],
        4  => ['EARS', 'EARS'],
        5  => ['DolbySurround', 'Dolby Surround'],
        6  => ['NeuralX', 'DTS Neural:X'],
        7  => ['ProLogic', 'Dolby Pro Logic'],
        8  => ['PLIIMovie', 'Pro Logic II Movie'],
        9  => ['PLIIMusic', 'Pro Logic II Music'],
        10 => ['SurroundEX', 'Dolby Surround EX'],
        11 => ['NEO6Cinema', 'DTS Neo:6 Cinema'],
        12 => ['NEO6Music', 'DTS Neo:6 Music']
    ];

    private const STATUS_QUERIES = [
        'Main.Model?', 'Main.Power?', 'Main.Source?', 'Main.Volume?', 'Main.Mute?', 'Main.ListeningMode?',
        'Main.Dirac?', 'Main.Bass?', 'Main.Treble?', 'Main.Audio.CODEC?', 'Main.Audio.Rate?', 'Main.Audio.Channels?',
        'Main.ControlStandby?'
    ];

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyInteger('Port', 23);
        $this->RegisterPropertyFloat('MaxVolume', 0.0);

        // Kopplung an BluOS
        $this->RegisterPropertyInteger('BluOSInstance', 0);
        $this->RegisterPropertyInteger('BluOSSource', 0);           // 0 = automatisch anhand des Quellennamens
        $this->RegisterPropertyBoolean('AutoPowerOn', true);

        // Klangmodus-Automatik
        $this->RegisterPropertyString('SourceModes', '[]');         // [{"Source": n, "Mode": "EnhancedStereo"}]
        $this->RegisterPropertyBoolean('ReapplyOnFormatChange', true);
        $this->RegisterPropertyInteger('ModeDelay', 2);
        $this->RegisterPropertyBoolean('VolumeOnSourceSwitch', false);  // Einschaltlautstärke auch beim Umschalten

        $this->RegisterPropertyBoolean('Zone2', false);

        $this->RegisterAttributeString('Sources', '{}');            // {"1": "BluOS", ...}
        $this->RegisterAttributeString('SourcesEnabled', '{}');     // {"1": true, ...}

        $this->RegisterTimer('ApplyMode', 0, 'NAD_ApplySourceMode($_IPS[\'TARGET\']);');
        $this->RegisterTimer('BluOSSwitch', 0, 'NAD_SwitchToBluOS($_IPS[\'TARGET\']);');
        $this->RegisterTimer('Poll', 0, 'NAD_RequestStatus($_IPS[\'TARGET\']);');

        $this->RequireParent(self::CLIENT_SOCKET);
        $this->SetVisualizationType(1);
    }

    public function Destroy()
    {
        parent::Destroy();
        if (!IPS_InstanceExists($this->InstanceID)) {
            if (IPS_VariableProfileExists('NAD.Sources.' . $this->InstanceID)) {
                IPS_DeleteVariableProfile('NAD.Sources.' . $this->InstanceID);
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
        $this->RegisterMessage($this->InstanceID, FM_CONNECT);
        $this->RegisterMessage($this->InstanceID, FM_DISCONNECT);

        $this->CreateProfiles();

        $this->RegisterVariableBoolean('Power', 'Ein/Aus', '~Switch', 10);
        $this->EnableAction('Power');
        $this->RegisterVariableInteger('Source', 'Quelle', 'NAD.Sources.' . $this->InstanceID, 20);
        $this->EnableAction('Source');
        $this->RegisterVariableFloat('Volume', 'Lautstärke', 'NAD.Volume', 30);
        $this->EnableAction('Volume');
        $this->RegisterVariableBoolean('Mute', 'Stumm', '~Switch', 40);
        $this->EnableAction('Mute');
        $this->RegisterVariableInteger('ListeningMode', 'Klangmodus', 'NAD.ListeningMode', 50);
        $this->EnableAction('ListeningMode');
        $this->RegisterVariableInteger('Dirac', 'Dirac Live', 'NAD.Dirac', 60);
        $this->EnableAction('Dirac');
        $this->RegisterVariableFloat('Bass', 'Bass', 'NAD.Tone', 70);
        $this->EnableAction('Bass');
        $this->RegisterVariableFloat('Treble', 'Höhen', 'NAD.Tone', 80);
        $this->EnableAction('Treble');
        $this->RegisterVariableString('AudioInfo', 'Audioformat', '', 90);

        $zone2 = $this->ReadPropertyBoolean('Zone2');
        $this->MaintainVariable('Zone2Power', 'Zone 2 Ein/Aus', VARIABLETYPE_BOOLEAN, '~Switch', 100, $zone2);
        $this->MaintainVariable('Zone2Source', 'Zone 2 Quelle', VARIABLETYPE_INTEGER, 'NAD.Sources.' . $this->InstanceID, 110, $zone2);
        $this->MaintainVariable('Zone2Volume', 'Zone 2 Lautstärke', VARIABLETYPE_FLOAT, 'NAD.Volume', 120, $zone2);
        $this->MaintainVariable('Zone2Mute', 'Zone 2 Stumm', VARIABLETYPE_BOOLEAN, '~Switch', 130, $zone2);
        if ($zone2) {
            foreach (['Zone2Power', 'Zone2Source', 'Zone2Volume', 'Zone2Mute'] as $ident) {
                $this->EnableAction($ident);
            }
        }

        // BluOS-Player beobachten
        $bluos = $this->ReadPropertyInteger('BluOSInstance');
        if ($bluos > 0 && IPS_InstanceExists($bluos)) {
            $this->RegisterReference($bluos);
            $powerID = @IPS_GetObjectIDByIdent('Power', $bluos);
            if ($powerID !== false) {
                $this->RegisterMessage($powerID, VM_UPDATE);
            }
        }

        // Client Socket einrichten
        $parentID = $this->GetParentID();
        if ($parentID > 0) {
            $this->RegisterMessage($parentID, IM_CHANGESTATUS);
            $host = trim($this->ReadPropertyString('Host'));
            if ($host !== '' && (IPS_GetProperty($parentID, 'Host') !== $host
                || (int) IPS_GetProperty($parentID, 'Port') !== $this->ReadPropertyInteger('Port')
                || !IPS_GetProperty($parentID, 'Open'))) {
                IPS_SetProperty($parentID, 'Host', $host);
                IPS_SetProperty($parentID, 'Port', $this->ReadPropertyInteger('Port'));
                IPS_SetProperty($parentID, 'Open', true);
                @IPS_ApplyChanges($parentID);
            }
        }

        $this->SetTimerInterval('Poll', 300 * 1000);

        if (IPS_GetKernelRunlevel() != KR_READY) {
            return;
        }
        if (trim($this->ReadPropertyString('Host')) === '') {
            $this->SetStatus(104);
            return;
        }
        $this->UpdateConnectionStatus();
        $this->RequestStatus();
    }

    public function GetConfigurationForParent()
    {
        return json_encode([
            'Host' => trim($this->ReadPropertyString('Host')),
            'Port' => $this->ReadPropertyInteger('Port'),
            'Open' => trim($this->ReadPropertyString('Host')) !== ''
        ]);
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        switch ($Message) {
            case IPS_KERNELSTARTED:
            case FM_CONNECT:
            case FM_DISCONNECT:
                $this->ApplyChanges();
                return;
            case IM_CHANGESTATUS:
                $this->UpdateConnectionStatus();
                if ($Data[0] == IS_ACTIVE) {
                    $this->RequestStatus();
                }
                return;
            case VM_UPDATE:
                $bluos = $this->ReadPropertyInteger('BluOSInstance');
                if ($bluos > 0 && $SenderID == @IPS_GetObjectIDByIdent('Power', $bluos) && $Data[0] && $Data[1]) {
                    $this->OnBluOSPlay();
                }
                return;
        }
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'Power':
                $this->SetPower((bool) $Value);
                break;
            case 'Source':
                $this->SetSource((int) $Value);
                break;
            case 'Volume':
                $this->SetVolume((float) $Value);
                break;
            case 'VolumeStep':
                $this->Send('Main.Volume' . ((int) $Value > 0 ? '+' : '-'));
                break;
            case 'Mute':
                $this->SetMute((bool) $Value);
                break;
            case 'ListeningMode':
                if (isset(self::MODES[(int) $Value])) {
                    $this->SetListeningMode(self::MODES[(int) $Value][0]);
                }
                break;
            case 'Dirac':
                $this->SetDirac((int) $Value);
                break;
            case 'TileSaveVolume':
                $this->SetSourceVolume((int) $this->GetValue('Source'), $Value === '' ? '' : $this->FormatNumber((float) $this->GetValue('Volume')));
                break;
            case 'TileSaveRule':
                $mode = self::MODES[(int) $this->GetValue('ListeningMode')][0] ?? '';
                $this->SetSourceRule((int) $this->GetValue('Source'), $mode, (int) $this->GetValue('Dirac'));
                break;
            case 'Bass':
            case 'Treble':
                $value = max(-10, min(10, round((float) $Value)));
                $this->Send('Main.' . $Ident . '=' . $this->FormatNumber($value));
                $this->SetValue($Ident, (float) $value);
                break;
            case 'Zone2Power':
                $this->Send('Zone2.Power=' . ($Value ? 'On' : 'Off'));
                $this->SetValueSafe('Zone2Power', (bool) $Value);
                break;
            case 'Zone2Source':
                $this->Send('Zone2.Source=' . (int) $Value);
                $this->SetValueSafe('Zone2Source', (int) $Value);
                break;
            case 'Zone2Volume':
                $value = min((float) $Value, $this->ReadPropertyFloat('MaxVolume'));
                $this->Send('Zone2.Volume=' . $this->FormatNumber($value));
                $this->SetValueSafe('Zone2Volume', $value);
                break;
            case 'Zone2Mute':
                $this->Send('Zone2.Mute=' . ($Value ? 'On' : 'Off'));
                $this->SetValueSafe('Zone2Mute', (bool) $Value);
                break;
            case 'TileRefresh':
                $this->RequestStatus();
                break;
            default:
                throw new Exception('Ungültiger Ident: ' . $Ident);
        }
        $this->PushTile();
    }

    // ---------------------------------------------------------------------
    // Öffentliche Funktionen (NAD_*)
    // ---------------------------------------------------------------------

    public function SetPower(bool $On)
    {
        $this->Send('Main.Power=' . ($On ? 'On' : 'Off'));
        if ($On && !$this->GetValue('Power')) {
            $this->SetBuffer('PendingPowerOnVolume', '1');
        }
        $this->SetValue('Power', $On);
        if ($On) {
            $this->ScheduleModeApply(false, 4);
        }
    }

    public function SetSource(int $Source)
    {
        $this->Send('Main.Source=' . $Source);
    }

    public function SetVolume(float $Volume)
    {
        $Volume = min($Volume, $this->ReadPropertyFloat('MaxVolume'));
        $Volume = max(-92.0, round($Volume * 2) / 2);
        $this->Send('Main.Volume=' . $this->FormatNumber($Volume));
        $this->SetValue('Volume', $Volume);
    }

    public function SetMute(bool $Mute)
    {
        $this->Send('Main.Mute=' . ($Mute ? 'On' : 'Off'));
        $this->SetValue('Mute', $Mute);
    }

    /** Klangmodus setzen, z. B. "EnhancedStereo". Gilt als manuelle Wahl für die aktuelle Quelle. */
    public function SetListeningMode(string $Mode)
    {
        $this->SetBuffer('ManualModeSource', (string) $this->GetValue('Source'));
        $this->Send('Main.ListeningMode=' . $Mode);
        $index = $this->ModeIndex($Mode);
        if ($index !== null) {
            $this->SetValue('ListeningMode', $index);
        }
    }

    /** Beliebigen NAD-Befehl senden, z. B. "Main.Sleep=30" oder "Main.Dimmer?". */
    public function SendCommand(string $Command)
    {
        return $this->Send($Command);
    }

    /** Fragt alle Werte und die Quellennamen ab. */
    public function RequestStatus()
    {
        $queries = self::STATUS_QUERIES;
        for ($i = 1; $i <= 11; $i++) {
            $queries[] = 'Source' . $i . '.Name?';
            $queries[] = 'Source' . $i . '.Enabled?';
        }
        if ($this->ReadPropertyBoolean('Zone2')) {
            array_push($queries, 'Zone2.Power?', 'Zone2.Source?', 'Zone2.Volume?', 'Zone2.Mute?');
        }
        return $this->Send(implode("\r", $queries));
    }

    /** Erlaubt das Einschalten über das Netzwerk aus dem Standby (Einstellung im Receiver). */
    public function EnableNetworkStandby()
    {
        return $this->Send('Main.ControlStandby=On');
    }

    /** Wendet die Regel der aktuellen Quelle an: Klangmodus und Dirac-Filter (wird automatisch aufgerufen). */
    public function ApplySourceMode()
    {
        $this->SetTimerInterval('ApplyMode', 0);
        if (!$this->GetValue('Power')) {
            return false;
        }
        $source = (int) $this->GetValue('Source');
        $rule = $this->GetRuleForSource($source);
        $applied = false;

        if ($rule['mode'] !== '' && $this->GetBuffer('ManualModeSource') !== (string) $source) {
            $current = self::MODES[$this->GetValue('ListeningMode')][0] ?? $this->GetBuffer('RawMode');
            if ($current !== $rule['mode']) {
                $this->SendDebug('Automatik', 'Quelle ' . $source . ' → Klangmodus ' . $rule['mode'], 0);
                $this->Send('Main.ListeningMode=' . $rule['mode']);
            }
            $applied = true;
        }
        // Einschaltlautstärke der Quelle (erst nach dem Umschalten auf BluOS, falls das noch aussteht)
        if ($this->GetBuffer('PendingPowerOnVolume') === '1' && $this->GetTimerInterval('BluOSSwitch') == 0) {
            $this->SetBuffer('PendingPowerOnVolume', '');
            if ($rule['volume'] !== null) {
                $volume = min($rule['volume'], $this->ReadPropertyFloat('MaxVolume'));
                $this->SendDebug('Automatik', 'Quelle ' . $source . ' → Einschaltlautstärke ' . $this->FormatNumber($volume) . ' dB', 0);
                $this->Send('Main.Volume=' . $this->FormatNumber($volume));
                $applied = true;
            }
        }
        if ($rule['dirac'] >= 0 && $this->GetBuffer('ManualDiracSource') !== (string) $source) {
            if ((int) $this->GetValue('Dirac') !== $rule['dirac']) {
                $this->SendDebug('Automatik', 'Quelle ' . $source . ' → Dirac ' . ($rule['dirac'] == 0 ? 'aus' : 'Filter ' . $rule['dirac']), 0);
                $this->Send('Main.Dirac=' . $rule['dirac']);
            }
            $applied = true;
        }
        return $applied;
    }

    /** Einschaltlautstärke einer Quelle speichern, z. B. "-35" (dB). Leerer Text = Lautstärke nicht ändern. */
    public function SetSourceVolume(int $Source, string $Volume)
    {
        if ($Source <= 0) {
            return false;
        }
        $rules = $this->GetModeRows();
        $rule = $rules[$Source] ?? ['mode' => '', 'dirac' => -1, 'volume' => null];
        $rule['volume'] = $this->ParseVolume($Volume);
        $rules[$Source] = $rule;
        $this->SaveRules($rules);
        return true;
    }

    private function SaveRules(array $rules)
    {
        $rows = [];
        foreach ($rules as $number => $rule) {
            $rows[] = [
                'Source' => $number,
                'Mode'   => $rule['mode'],
                'Dirac'  => $rule['dirac'],
                'Volume' => $rule['volume'] === null ? '' : $this->FormatNumber($rule['volume'])
            ];
        }
        IPS_SetProperty($this->InstanceID, 'SourceModes', json_encode($rows));
        IPS_ApplyChanges($this->InstanceID);
    }

    private function ParseVolume($value): ?float
    {
        $value = trim(str_replace([',', 'dB', ' '], ['.', '', ''], (string) $value));
        if ($value === '' || !is_numeric($value)) {
            return null;
        }
        return max(-92.0, min(19.0, round((float) $value * 2) / 2));
    }

    /** Dirac-Filter setzen (0 = aus, 1–3 = Filter). Gilt als manuelle Wahl für die aktuelle Quelle. */
    public function SetDirac(int $Filter)
    {
        $Filter = max(0, min(3, $Filter));
        $this->SetBuffer('ManualDiracSource', (string) $this->GetValue('Source'));
        $this->Send('Main.Dirac=' . $Filter);
        $this->SetValue('Dirac', $Filter);
    }

    /**
     * Automatik-Regel für eine Quelle setzen und speichern.
     * $Mode: Klangmodus wie "EnhancedStereo" oder "" (nicht ändern), $Dirac: 0–3 oder -1 (nicht ändern).
     */
    public function SetSourceRule(int $Source, string $Mode, int $Dirac)
    {
        if ($Source <= 0) {
            return false;
        }
        $rules = $this->GetModeRows();
        $rules[$Source] = ['mode' => $Mode, 'dirac' => max(-1, min(3, $Dirac)), 'volume' => $rules[$Source]['volume'] ?? null];
        $this->SaveRules($rules);
        // Neue Regel gilt sofort, eigene Wahl ist damit "übernommen"
        $this->SetBuffer('ManualModeSource', '');
        $this->SetBuffer('ManualDiracSource', '');
        $this->PushTile();
        return true;
    }

    /** Schaltet auf die BluOS-Quelle (nach dem Einschalten per Timer). */
    public function SwitchToBluOS()
    {
        $this->SetTimerInterval('BluOSSwitch', 0);
        $source = $this->GetBluOSSource();
        if ($source > 0 && (int) $this->GetValue('Source') !== $source) {
            $this->Send('Main.Source=' . $source);   // Quellwechsel löst die Klangmodus-Regel aus
        } else {
            $this->ScheduleModeApply(false);
        }
    }

    // ---------------------------------------------------------------------
    // Empfang
    // ---------------------------------------------------------------------

    public function ReceiveData($JSONString)
    {
        $data = json_decode($JSONString, true);
        $buffer = $this->GetBuffer('Rx') . mb_convert_encoding((string) ($data['Buffer'] ?? ''), 'ISO-8859-1', 'UTF-8');
        $lines = preg_split('/[\r\n]+/', $buffer);
        $this->SetBuffer('Rx', substr((string) array_pop($lines), -500));
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line !== '') {
                $this->ProcessLine($line);
            }
        }
        $this->PushTile();
        return '';
    }

    private function ProcessLine(string $line)
    {
        if (!preg_match('/^([A-Za-z0-9.]+)=(.*)$/', $line, $m)) {
            return;
        }
        [, $key, $value] = $m;
        $this->SendDebug('Empfang', $key . ' = ' . $value, 0);

        if (preg_match('/^Source(\d+)\.(Name|Enabled)$/', $key, $s)) {
            $attribute = $s[2] === 'Name' ? 'Sources' : 'SourcesEnabled';
            $list = json_decode($this->ReadAttributeString($attribute), true) ?: [];
            $list[$s[1]] = $s[2] === 'Name' ? $value : $value === 'Yes';
            ksort($list);
            $this->WriteAttributeString($attribute, json_encode($list));
            $this->UpdateSourceProfile();
            return;
        }

        switch ($key) {
            case 'Main.Power':
                $on = $value === 'On';
                $wasOn = (bool) $this->GetValue('Power');
                $this->SetValue('Power', $on);
                if ($on && !$wasOn) {
                    $this->SetBuffer('PendingPowerOnVolume', '1');
                    $this->ScheduleModeApply(false);
                }
                break;
            case 'Main.Source':
                $source = (int) $value;
                $changed = $source !== (int) $this->GetValue('Source');
                $this->SetValue('Source', $source);
                if ($changed) {
                    $this->SetBuffer('ManualModeSource', '');
                    $this->SetBuffer('ManualDiracSource', '');
                    if ($this->ReadPropertyBoolean('VolumeOnSourceSwitch')) {
                        $this->SetBuffer('PendingPowerOnVolume', '1');
                    }
                    $this->ScheduleModeApply(false);
                }
                break;
            case 'Main.Volume':
                $this->SetValue('Volume', (float) $value);
                break;
            case 'Main.Mute':
                $this->SetValue('Mute', $value === 'On');
                break;
            case 'Main.ListeningMode':
                $this->SetBuffer('RawMode', $value);
                $index = $this->ModeIndex($value);
                $this->SetValue('ListeningMode', $index ?? -1);
                break;
            case 'Main.Dirac':
                $this->SetValue('Dirac', (int) $value);
                break;
            case 'Main.Bass':
            case 'Main.Treble':
                $this->SetValue(substr($key, 5), (float) $value);
                break;
            case 'Main.Audio.CODEC':
            case 'Main.Audio.Rate':
            case 'Main.Audio.Channels':
                $audio = json_decode($this->GetBuffer('Audio') ?: '{}', true);
                $field = substr($key, 11);
                $changed = isset($audio[$field]) && $audio[$field] !== $value;
                $audio[$field] = $value;
                $this->SetBuffer('Audio', json_encode($audio));
                $this->SetValue('AudioInfo', $this->FormatAudio($audio));
                if ($changed && $this->ReadPropertyBoolean('ReapplyOnFormatChange')) {
                    $this->ScheduleModeApply(true);
                }
                break;
            case 'Main.Model':
                $this->SetBuffer('Model', $value);
                break;
            case 'Main.ControlStandby':
                $this->SetBuffer('ControlStandby', $value);
                if ($value === 'Off') {
                    $this->SendDebug('Hinweis', 'Steuerung im Standby ist aus: Der Receiver lässt sich im Standby nicht über das Netzwerk einschalten.', 0);
                }
                break;
            case 'Zone2.Power':
                $this->SetValueSafe('Zone2Power', $value === 'On');
                break;
            case 'Zone2.Source':
                $this->SetValueSafe('Zone2Source', (int) $value);
                break;
            case 'Zone2.Volume':
                $this->SetValueSafe('Zone2Volume', (float) $value);
                break;
            case 'Zone2.Mute':
                $this->SetValueSafe('Zone2Mute', $value === 'On');
                break;
        }
    }

    // ---------------------------------------------------------------------
    // Automatik
    // ---------------------------------------------------------------------

    /**
     * @param bool $formatChange true: ausgelöst durch neues Audioformat. Dann wird eine
     *                           manuelle Wahl für diese Quelle nicht überschrieben.
     */
    private function ScheduleModeApply(bool $formatChange, int $extraDelay = 0)
    {
        if ($formatChange) {
            // Nur planen, wenn es für diese Quelle noch etwas automatisch zu setzen gibt
            $source = (string) $this->GetValue('Source');
            $rule = $this->GetRuleForSource((int) $source);
            $needMode = $rule['mode'] !== '' && $this->GetBuffer('ManualModeSource') !== $source;
            $needDirac = $rule['dirac'] >= 0 && $this->GetBuffer('ManualDiracSource') !== $source;
            if (!$needMode && !$needDirac) {
                return;
            }
        }
        $delay = max(1, $this->ReadPropertyInteger('ModeDelay')) + $extraDelay;
        $this->SetTimerInterval('ApplyMode', $delay * 1000);
    }

    private function OnBluOSPlay()
    {
        $this->SendDebug('BluOS', 'Wiedergabe gestartet', 0);
        if (!$this->ReadPropertyBoolean('AutoPowerOn')) {
            if ($this->GetValue('Power') && (int) $this->GetValue('Source') === $this->GetBluOSSource()) {
                $this->ScheduleModeApply(false);
            }
            return;
        }
        if (!$this->GetValue('Power')) {
            $this->Send('Main.Power=On');
            $this->SetTimerInterval('BluOSSwitch', 4000);   // Receiver braucht einen Moment nach dem Einschalten
        } else {
            $this->SwitchToBluOS();
        }
    }

    private function GetBluOSSource(): int
    {
        $configured = $this->ReadPropertyInteger('BluOSSource');
        if ($configured > 0) {
            return $configured;
        }
        foreach (json_decode($this->ReadAttributeString('Sources'), true) ?: [] as $number => $name) {
            if (stripos((string) $name, 'blu') !== false) {
                return (int) $number;
            }
        }
        return 0;
    }

    /**
     * Regeln aus der Einstellung: [Quelle => ['mode' => 'EnhancedStereo'|'', 'dirac' => 0..3|-1]].
     * Ohne gespeicherte Regeln gilt: BluOS → Enhanced Stereo, Dirac unverändert.
     */
    private function GetModeRows(): array
    {
        $saved = json_decode($this->ReadPropertyString('SourceModes'), true);
        $rules = [];
        if (is_array($saved) && count($saved) > 0) {
            foreach ($saved as $row) {
                $source = (int) ($row['Source'] ?? 0);
                if ($source > 0) {
                    $rules[$source] = [
                        'mode'   => (string) ($row['Mode'] ?? ''),
                        'dirac'  => isset($row['Dirac']) && $row['Dirac'] !== '' ? (int) $row['Dirac'] : -1,
                        'volume' => $this->ParseVolume($row['Volume'] ?? '')
                    ];
                }
            }
            ksort($rules);
            return $rules;
        }
        $bluos = $this->GetBluOSSource();
        if ($bluos > 0) {
            $rules[$bluos] = ['mode' => 'EnhancedStereo', 'dirac' => -1, 'volume' => null];
        }
        return $rules;
    }

    private function GetRuleForSource(int $source): array
    {
        return $this->GetModeRows()[$source] ?? ['mode' => '', 'dirac' => -1, 'volume' => null];
    }

    // ---------------------------------------------------------------------
    // Konfigurationsformular
    // ---------------------------------------------------------------------

    public function GetConfigurationForm()
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);
        $sources = json_decode($this->ReadAttributeString('Sources'), true) ?: [];
        $enabled = json_decode($this->ReadAttributeString('SourcesEnabled'), true) ?: [];
        $rules = $this->GetModeRows();

        $rows = [];
        $options = [['caption' => 'Automatisch (Quelle mit „BluOS“ im Namen)', 'value' => 0]];
        foreach ($sources as $number => $name) {
            if (isset($enabled[$number]) && !$enabled[$number]) {
                continue;
            }
            $volume = $rules[(int) $number]['volume'] ?? null;
            $rows[] = ['Source' => (int) $number, 'Name' => $number . ': ' . $name, 'Mode' => $rules[(int) $number]['mode'] ?? '', 'Dirac' => $rules[(int) $number]['dirac'] ?? -1, 'Volume' => $volume === null ? '' : $this->FormatNumber($volume)];
            $options[] = ['caption' => $number . ': ' . $name, 'value' => (int) $number];
        }
        if (count($rows) == 0) {
            foreach ($rules as $number => $rule) {
                $rows[] = ['Source' => $number, 'Name' => 'Quelle ' . $number, 'Mode' => $rule['mode'], 'Dirac' => $rule['dirac'], 'Volume' => $rule['volume'] === null ? '' : $this->FormatNumber($rule['volume'])];
            }
        }

        $modeOptions = [['caption' => '– nicht ändern –', 'value' => '']];
        foreach (self::MODES as $mode) {
            $modeOptions[] = ['caption' => $mode[1], 'value' => $mode[0]];
        }

        $this->FillForm($form['elements'], 'SourceModes', function (&$element) use ($rows, $modeOptions) {
            $element['values'] = $rows;
            foreach ($element['columns'] as &$column) {
                if ($column['name'] === 'Mode') {
                    $column['edit']['options'] = $modeOptions;
                }
            }
        });
        $this->FillForm($form['elements'], 'BluOSSource', function (&$element) use ($options) {
            $element['options'] = $options;
        });
        if ($this->GetBuffer('ControlStandby') === 'Off') {
            array_unshift($form['elements'], ['type' => 'Label', 'bold' => true, 'caption' => '⚠ Am Receiver ist „Steuerung im Standby“ aus. Er lässt sich dann im Standby nicht über das Netzwerk einschalten. Unten „Netzwerk-Standby aktivieren“ drücken.']);
        }
        return json_encode($form);
    }

    private function FillForm(array &$elements, string $name, callable $fill): bool
    {
        foreach ($elements as &$element) {
            if (($element['name'] ?? '') === $name) {
                $fill($element);
                return true;
            }
            if (isset($element['items']) && $this->FillForm($element['items'], $name, $fill)) {
                return true;
            }
        }
        return false;
    }

    // ---------------------------------------------------------------------
    // Kachel
    // ---------------------------------------------------------------------

    public function GetVisualizationTile()
    {
        return file_get_contents(__DIR__ . '/module.html')
            . '<script>handleMessage(' . json_encode(json_encode(['state' => $this->BuildTileState()], JSON_INVALID_UTF8_SUBSTITUTE)) . ');</script>';
    }

    private function BuildTileState(): array
    {
        $sources = [];
        $names = json_decode($this->ReadAttributeString('Sources'), true) ?: [];
        $enabled = json_decode($this->ReadAttributeString('SourcesEnabled'), true) ?: [];
        foreach ($names as $number => $name) {
            if (!isset($enabled[$number]) || $enabled[$number]) {
                $sources[] = ['n' => (int) $number, 'name' => $name];
            }
        }
        $modes = [];
        foreach (self::MODES as $index => $mode) {
            $modes[] = ['v' => $index, 'name' => $mode[1]];
        }
        $source = (int) $this->GetValue('Source');
        $rule = $this->GetRuleForSource($source);
        $zone2 = $this->ReadPropertyBoolean('Zone2');
        return [
            'connected'  => $this->IsParentActive(),
            'model'      => $this->GetBuffer('Model'),
            'power'      => (bool) $this->GetValue('Power'),
            'source'     => $source,
            'sources'    => $sources,
            'volume'     => (float) $this->GetValue('Volume'),
            'maxVolume'  => $this->ReadPropertyFloat('MaxVolume'),
            'mute'       => (bool) $this->GetValue('Mute'),
            'mode'       => (int) $this->GetValue('ListeningMode'),
            'rawMode'    => $this->GetBuffer('RawMode'),
            'modes'      => $modes,
            'rule'       => $rule['mode'] !== '' ? (self::MODES[$this->ModeIndex($rule['mode']) ?? -1][1] ?? $rule['mode']) : '',
            'ruleDirac'  => $rule['dirac'],
            'ruleVolume' => $rule['volume'],
            'manual'     => $this->GetBuffer('ManualModeSource') === (string) $source,
            'manualDirac' => $this->GetBuffer('ManualDiracSource') === (string) $source,
            'sourceName' => (string) ($names[(string) $source] ?? ''),
            'dirac'      => (int) $this->GetValue('Dirac'),
            'bass'       => (float) $this->GetValue('Bass'),
            'treble'     => (float) $this->GetValue('Treble'),
            'audio'      => (string) $this->GetValue('AudioInfo'),
            'standbyOff' => $this->GetBuffer('ControlStandby') === 'Off',
            'zone2'      => $zone2 ? [
                'power'  => (bool) $this->GetValueSafe('Zone2Power', false),
                'source' => (int) $this->GetValueSafe('Zone2Source', 0),
                'volume' => (float) $this->GetValueSafe('Zone2Volume', -40.0),
                'mute'   => (bool) $this->GetValueSafe('Zone2Mute', false)
            ] : null
        ];
    }

    private function PushTile()
    {
        $json = json_encode(['state' => $this->BuildTileState()], JSON_INVALID_UTF8_SUBSTITUTE);
        if (md5($json) !== $this->GetBuffer('TileHash')) {
            $this->SetBuffer('TileHash', md5($json));
            $this->UpdateVisualizationValue($json);
        }
    }

    // ---------------------------------------------------------------------
    // Hilfsfunktionen
    // ---------------------------------------------------------------------

    private function Send(string $command): bool
    {
        if (!$this->IsParentActive()) {
            $this->SendDebug('Senden', 'Keine Verbindung: ' . $command, 0);
            return false;
        }
        $this->SendDebug('Senden', str_replace("\r", ' | ', $command), 0);
        try {
            $this->SendDataToParent(json_encode([
                'DataID' => self::DATA_TX,
                'Buffer' => mb_convert_encoding("\r" . $command . "\r", 'UTF-8', 'ISO-8859-1')
            ]));
        } catch (Throwable $e) {
            $this->SendDebug('Senden', 'Fehler: ' . $e->getMessage(), 0);
            return false;
        }
        return true;
    }

    private function GetParentID(): int
    {
        return (int) (IPS_GetInstance($this->InstanceID)['ConnectionID'] ?? 0);
    }

    private function IsParentActive(): bool
    {
        $parentID = $this->GetParentID();
        return $parentID > 0 && IPS_GetInstance($parentID)['InstanceStatus'] == IS_ACTIVE;
    }

    private function UpdateConnectionStatus()
    {
        if (trim($this->ReadPropertyString('Host')) === '') {
            $this->SetStatus(104);
        } else {
            $this->SetStatus($this->IsParentActive() ? 102 : 201);
        }
        $this->PushTile();
    }

    private function ModeIndex(string $mode): ?int
    {
        foreach (self::MODES as $index => $entry) {
            if (strcasecmp($entry[0], $mode) === 0) {
                return $index;
            }
        }
        return null;
    }

    private function FormatNumber(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');
    }

    private function FormatAudio(array $audio): string
    {
        $parts = [];
        if (!empty($audio['CODEC'])) {
            $parts[] = $audio['CODEC'];
        }
        if (!empty($audio['Rate'])) {
            $parts[] = $audio['Rate'] . ' kHz';
        }
        if (!empty($audio['Channels'])) {
            $parts[] = $audio['Channels'];
        }
        return implode(' · ', $parts);
    }

    private function SetValueSafe(string $ident, $value)
    {
        if (@IPS_GetObjectIDByIdent($ident, $this->InstanceID) !== false) {
            $this->SetValue($ident, $value);
        }
    }

    private function GetValueSafe(string $ident, $default)
    {
        return @IPS_GetObjectIDByIdent($ident, $this->InstanceID) !== false ? $this->GetValue($ident) : $default;
    }

    private function UpdateSourceProfile()
    {
        $profile = 'NAD.Sources.' . $this->InstanceID;
        $names = json_decode($this->ReadAttributeString('Sources'), true) ?: [];
        $enabled = json_decode($this->ReadAttributeString('SourcesEnabled'), true) ?: [];
        $signature = md5(json_encode([$names, $enabled]));
        if ($signature === $this->GetBuffer('SourceSignature')) {
            return;
        }
        $this->SetBuffer('SourceSignature', $signature);
        foreach (IPS_GetVariableProfile($profile)['Associations'] as $association) {
            IPS_SetVariableProfileAssociation($profile, $association['Value'], '', '', -1);
        }
        foreach ($names as $number => $name) {
            if (!isset($enabled[$number]) || $enabled[$number]) {
                IPS_SetVariableProfileAssociation($profile, (int) $number, $name, '', -1);
            }
        }
    }

    private function CreateProfiles()
    {
        $sources = 'NAD.Sources.' . $this->InstanceID;
        if (!IPS_VariableProfileExists($sources)) {
            IPS_CreateVariableProfile($sources, VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileIcon($sources, 'Speaker');
            for ($i = 1; $i <= 9; $i++) {
                IPS_SetVariableProfileAssociation($sources, $i, 'Quelle ' . $i, '', -1);
            }
        }
        if (!IPS_VariableProfileExists('NAD.Volume')) {
            IPS_CreateVariableProfile('NAD.Volume', VARIABLETYPE_FLOAT);
            IPS_SetVariableProfileValues('NAD.Volume', -80, 10, 0.5);
            IPS_SetVariableProfileDigits('NAD.Volume', 1);
            IPS_SetVariableProfileText('NAD.Volume', '', ' dB');
            IPS_SetVariableProfileIcon('NAD.Volume', 'Intensity');
        }
        if (!IPS_VariableProfileExists('NAD.Tone')) {
            IPS_CreateVariableProfile('NAD.Tone', VARIABLETYPE_FLOAT);
            IPS_SetVariableProfileValues('NAD.Tone', -10, 10, 1);
            IPS_SetVariableProfileDigits('NAD.Tone', 0);
            IPS_SetVariableProfileText('NAD.Tone', '', ' dB');
        }
        if (!IPS_VariableProfileExists('NAD.ListeningMode')) {
            IPS_CreateVariableProfile('NAD.ListeningMode', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileIcon('NAD.ListeningMode', 'Melody');
            IPS_SetVariableProfileAssociation('NAD.ListeningMode', -1, 'Anderer', '', -1);
            foreach (self::MODES as $index => $mode) {
                IPS_SetVariableProfileAssociation('NAD.ListeningMode', $index, $mode[1], '', -1);
            }
        }
        if (!IPS_VariableProfileExists('NAD.Dirac')) {
            IPS_CreateVariableProfile('NAD.Dirac', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileAssociation('NAD.Dirac', 0, 'Aus', '', -1);
            for ($i = 1; $i <= 3; $i++) {
                IPS_SetVariableProfileAssociation('NAD.Dirac', $i, 'Filter ' . $i, '', -1);
            }
        }
    }
}
