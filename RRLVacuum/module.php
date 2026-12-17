<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/RoborockMap.php';

/**
 * Roborock Local Vacuum: one robot behind a Roborock Local Server instance.
 *
 * Status: the robot's pushes (dps 120-124, 133) update at once; get_status is polled on top, faster while it works.
 * Map:    get_map_v1, parsed to a compact form for the tile, refreshed while the robot works and when it stops.
 * Tile:   HTML SDK (full-screen capable). The tile sends requestAction('Tile', json) and gets
 *         {status|map|rooms|maps|consumables|roomModes|toast} messages.
 *
 * Status codes, commands and lifetimes follow LocalRock-Web (MIT, (c) 2026 Sidon Kodraliu), shared/codes.ts and
 * server/vacuum/commands.ts.
 */
class RoborockLocalVacuum extends IPSModule
{
    private const TO_PARENT = '{055E1B28-D325-41AD-9E34-AFDB11EC9DB7}';

    private const STATES = [
        0 => 'Getting info', 1 => 'Starting', 2 => 'Sleeping', 3 => 'Idle', 4 => 'Remote control', 5 => 'Cleaning',
        6 => 'Returning home', 7 => 'Remote controlling', 8 => 'Charging', 9 => 'Charging error', 10 => 'Paused',
        11 => 'Spot cleaning', 12 => 'Error', 13 => 'Shutting down', 14 => 'Updating', 15 => 'Docking',
        16 => 'Going to target', 17 => 'Zoned cleaning', 18 => 'Room cleaning', 22 => 'Emptying the bin',
        23 => 'Washing mop', 24 => 'Idle', 26 => 'Going to wash mop', 27 => 'Drying mop', 29 => 'Mapping',
        100 => 'Fully charged', 101 => 'Offline', 103 => 'Saving map',
    ];
    /** States in which the robot is out working: fast status and map refresh. */
    private const ACTIVE_STATES = [1, 4, 5, 6, 7, 11, 15, 16, 17, 18, 26, 29];
    private const PAUSED = 10;
    private const OFFLINE = 101;

    private const ERRORS = [
        1 => 'LiDAR sensor error', 2 => 'Bumper stuck', 3 => 'Wheels suspended', 4 => 'Cliff sensor error',
        5 => 'Main brush jammed', 6 => 'Side brush jammed', 7 => 'The robot is stuck, or main wheels are jammed',
        8 => 'The robot is trapped or stuck', 9 => 'Dustbin not installed', 10 => 'Filter is wet or blocked',
        11 => 'Strong magnetic field detected', 12 => 'Low battery', 13 => 'Charging error', 14 => 'Temperature protection',
        15 => 'The wall sensor is dirty', 16 => 'Robot is tilted', 17 => 'Side brush error', 18 => 'Vacuum fan error',
        19 => 'Dock not connected to power', 20 => 'The optical flow sensor is dirty', 21 => 'Vertical bumper error',
        22 => 'Dock locator error', 23 => 'Unable to return to dock', 24 => 'No-go zone or invisible wall detected',
        26 => 'Wall sensor error', 27 => 'Jammed mop module', 28 => 'The robot may be on a carpet',
        29 => 'Unable to cross the carpet', 32 => 'No dustbin or filter installed',
    ];

    private const FAN_POWERS = [105 => 'Off', 101 => 'Quiet', 102 => 'Balanced', 103 => 'Turbo', 104 => 'Max', 106 => 'Per room'];
    private const WATER_LEVELS = [200 => 'Off', 201 => 'Low', 202 => 'Medium', 203 => 'High', 204 => 'Per room'];
    private const FAN_PER_ROOM = 106;
    private const WATER_PER_ROOM = 204;
    private const MOP_STANDARD = 300;

    /** get_consumable field => [variable prefix, caption, lifetime in hours] */
    private const CONSUMABLES = [
        'main_brush_work_time' => ['MainBrush', 'Main brush', 300],
        'side_brush_work_time' => ['SideBrush', 'Side brush', 200],
        'filter_work_time'     => ['Filter', 'Filter', 150],
        'sensor_dirty_time'    => ['Sensors', 'Sensors', 30],
    ];

    /** Polls without an answer before the robot counts as offline. */
    private const OFFLINE_AFTER_MISSES = 2;

    public function Create()
    {
        //Never delete this line!
        parent::Create();

        $this->RegisterPropertyString('Duid', '');
        $this->RegisterPropertyInteger('StatusIntervalActive', 10);
        $this->RegisterPropertyInteger('StatusIntervalIdle', 60);
        $this->RegisterPropertyInteger('MapIntervalActive', 8);

        // fan power and water level to return to when per-room settings are switched off
        $this->RegisterAttributeInteger('ManualFanPower', 102);
        $this->RegisterAttributeInteger('ManualWaterLevel', 201);
        // the tile's controls as last left: mode, repetitions, rooms, zones, target (see module.html)
        $this->RegisterAttributeString('TileControls', '{}');

        $this->RegisterTimer('StatusTimer', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'TimerStatus\', 0);');
        $this->RegisterTimer('MapTimer', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'TimerMap\', 0);');
        $this->RegisterTimer('LoadTimer', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'TimerLoad\', 0);');
        $this->RegisterTimer('FollowUpTimer', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'TimerFollowUp\', 0);');

        $this->SetVisualizationType(2); // INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN

        $this->RegisterMessage(0, IPS_KERNELSTARTED);
    }

    public function ApplyChanges()
    {
        //Never delete this line!
        parent::ApplyChanges();

        $this->RegisterVariables();

        $duid = $this->ReadPropertyString('Duid');
        if ($duid === '') {
            $this->SetReceiveDataFilter('.*NOTHING-CONFIGURED.*');
            $this->SetTimerInterval('StatusTimer', 0);
            $this->SetTimerInterval('MapTimer', 0);
            $this->SetStatus(104);
            return;
        }
        $this->SetReceiveDataFilter('.*"Duid":"' . preg_quote($duid, '/') . '".*');
        $this->SetStatus(102);

        if (IPS_GetKernelRunlevel() === KR_READY) {
            // the first load talks to the robot; do it outside ApplyChanges
            $this->SetTimerInterval('LoadTimer', 1000);
        }
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === IPS_KERNELSTARTED) {
            $this->ApplyChanges();
        }
    }

    public function GetConfigurationForm()
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true);
        $options = [['caption' => '-', 'value' => '']];
        if ($this->HasActiveParent()) {
            $devices = json_decode((string) $this->SendDataToParent(json_encode(['DataID' => self::TO_PARENT, 'Function' => 'Devices'])), true);
            foreach (is_array($devices) ? $devices : [] as $duid => $device) {
                $options[] = ['caption' => sprintf('%s (%s)', $device['name'], $device['model']), 'value' => (string) $duid];
            }
        }
        $current = $this->ReadPropertyString('Duid');
        if ($current !== '' && !in_array($current, array_column($options, 'value'), true)) {
            $options[] = ['caption' => $current, 'value' => $current];
        }
        foreach ($form['elements'] as &$element) {
            if (($element['name'] ?? '') === 'Duid') {
                $element['options'] = $options;
            }
        }
        return json_encode($form);
    }

    // ================================================================ tile

    public function GetVisualizationTile()
    {
        $html = file_get_contents(__DIR__ . '/module.html');
        return $html . '<script>handleMessage(' . json_encode($this->FullTileState(), JSON_HEX_TAG | JSON_HEX_AMP) . ');</script>';
    }

    // ================================================================ public functions (RRL_*)

    /** Reads get_status and updates the variables. */
    public function UpdateStatus(): bool
    {
        $result = $this->Rpc('get_status', [], 6000);
        if ($result === null) {
            $misses = (int) $this->GetBuffer('Misses') + 1;
            $this->SetBuffer('Misses', (string) $misses);
            if ($misses >= self::OFFLINE_AFTER_MISSES) {
                $this->SetOffline();
            }
            return false;
        }
        $status = isset($result[0]) && is_array($result[0]) ? $result[0] : $result;
        if (!is_array($status) || !isset($status['state'])) {
            $this->SendDebug('Status', 'not a status: ' . json_encode($result), 0);
            return false;
        }
        $this->ApplyStatus($status);
        return true;
    }

    /** Fetches and parses the map and sends it to the tile. */
    public function UpdateMap(): bool
    {
        $reply = json_decode((string) $this->SendDataToParent(json_encode(['DataID' => self::TO_PARENT, 'Function' => 'Map', 'Duid' => $this->ReadPropertyString('Duid')])), true);
        $this->SetBuffer('MapAttempt', (string) time());
        if (!($reply['ok'] ?? false)) {
            return $this->MapFailed('Map request failed: ' . (is_array($reply) ? json_encode($reply['error'] ?? null) : 'no answer from the server instance'));
        }
        try {
            $map = RoborockMap::Parse(base64_decode($reply['map']));
        } catch (Throwable $e) {
            return $this->MapFailed('Map could not be read: ' . $e->getMessage());
        }
        $json = json_encode($map);
        $this->SendDebug('Map', sprintf('%dx%d, %d segments, %d path points, %d bytes to the tile', $map['w'], $map['h'], count($map['segments']), count($map['path']) / 2, strlen($json)), 0);
        $previous = json_decode($this->GetBuffer('Map'), true);
        $this->SetBuffer('Map', $json);
        $this->SetBuffer('MapError', '');
        $this->Tile(['map' => $map, 'mapError' => '']);
        // new segments: the rooms changed (other map, or the robot split a room)
        if (!is_array($previous) || $previous['segments'] !== $map['segments']) {
            $this->UpdateRooms();
        }
        return true;
    }

    /**
     * The parsed map (see RoborockMap::Parse), fetched first if none is loaded yet. Everything in robot millimetres;
     * grid cell (cx, cy), row 0 at the top: x = (cx + left) * 50, y = (h - 1 - cy + top) * 50.
     */
    public function GetMap(): array
    {
        $map = json_decode($this->GetBuffer('Map'), true);
        if (!is_array($map)) {
            $this->UpdateMap();
            $map = json_decode($this->GetBuffer('Map'), true);
        }
        if (!is_array($map)) {
            throw new RuntimeException($this->GetBuffer('MapError') ?: $this->Translate('No map available'));
        }
        return $map;
    }

    /** The last known status: state, battery, error, fan, water, cleaning job, map flag (as shown in the tile). */
    public function GetStatus(): array
    {
        $status = $this->TileStatus(json_decode($this->GetBuffer('Status'), true) ?: []);
        $status['fanText'] = self::FAN_POWERS[$status['fan']] ?? '';
        $status['waterText'] = self::WATER_LEVELS[$status['water']] ?? '';
        return $status;
    }

    private function MapFailed(string $error): bool
    {
        $this->SendDebug('Map', $error, 0);
        $this->SetBuffer('MapError', $error);
        $this->Tile(['mapError' => $error]);
        return false;
    }

    /** Re-reads the robot's room table and the room names. */
    public function UpdateRooms(): bool
    {
        $mapping = $this->Rpc('get_room_mapping', [], 6000);
        $names = json_decode((string) $this->SendDataToParent(json_encode(['DataID' => self::TO_PARENT, 'Function' => 'Rooms'])), true);
        $names = is_array($names) ? $names : [];
        $rooms = [];
        foreach (is_array($mapping) ? $mapping : [] as $row) {
            if (is_array($row) && count($row) >= 2) {
                $segment = (int) $row[0];
                $rooms[$segment] = ['id' => $segment, 'name' => $names[(string) $row[1]] ?? ''];
            }
        }
        // segments on the map without a table entry
        $map = json_decode($this->GetBuffer('Map'), true);
        foreach (is_array($map) ? $map['segments'] : [] as $segment) {
            $rooms[$segment] ??= ['id' => $segment, 'name' => ''];
        }
        foreach ($rooms as &$room) {
            if ($room['name'] === '') {
                $room['name'] = sprintf($this->Translate('Room %d'), $room['id']);
            }
        }
        ksort($rooms);
        $this->SetBuffer('Rooms', json_encode(array_values($rooms)));
        $this->Tile(['rooms' => array_values($rooms)]);
        return $mapping !== null;
    }

    /** Rooms of the current map: [['id' => segment id, 'name' => ...], ...]. The ids are what CleanRooms takes. */
    public function GetRooms(): array
    {
        $rooms = json_decode($this->GetBuffer('Rooms'), true);
        if (!is_array($rooms)) {
            $this->UpdateRooms();
            $rooms = json_decode($this->GetBuffer('Rooms'), true);
        }
        return is_array($rooms) ? $rooms : [];
    }

    /** Cleans the rooms in the given order, each $Repeat times (1-3). */
    public function CleanRooms(array $Rooms, int $Repeat): bool
    {
        $rooms = array_values(array_unique(array_map('intval', $Rooms)));
        if (count($rooms) === 0) {
            throw new InvalidArgumentException($this->Translate('No rooms given'));
        }
        $repeat = max(1, min(3, $Repeat));
        if (count($rooms) > 1) {
            $this->ApplyCleanOrder($rooms);
        }
        if ($this->Rpc('app_segment_clean', [['segments' => $rooms, 'repeat' => $repeat]], 10000) !== null) {
            return $this->AfterStart();
        }
        // older firmware takes the bare list
        $this->Command('app_segment_clean', $rooms);
        return $this->AfterStart();
    }

    /** Cleans rectangles [[x1, y1, x2, y2], ...] in robot millimetres, each $Repeat times (1-3). */
    public function CleanZones(array $Zones, int $Repeat): bool
    {
        $repeat = max(1, min(3, $Repeat));
        $params = [];
        foreach ($Zones as $zone) {
            if (!is_array($zone) || count($zone) < 4) {
                throw new InvalidArgumentException($this->Translate('A zone needs x1, y1, x2, y2'));
            }
            [$x1, $y1, $x2, $y2] = array_map('intval', array_values($zone));
            $params[] = [min($x1, $x2), min($y1, $y2), max($x1, $x2), max($y1, $y2), $repeat];
        }
        if (count($params) === 0) {
            throw new InvalidArgumentException($this->Translate('No zones given'));
        }
        $this->Command('app_zoned_clean', $params);
        return $this->AfterStart();
    }

    /** Sends the robot to a point in robot millimetres. */
    public function GoTo(int $X, int $Y): bool
    {
        $this->Command('app_goto_target', [$X, $Y]);
        return $this->AfterStart();
    }

    /** Starts a full clean. */
    public function Start(): bool
    {
        $this->Command('app_start');
        return $this->AfterStart();
    }

    public function Pause(): bool
    {
        $this->Command('app_pause');
        $this->UpdateStatus();
        return true;
    }

    /** Continues a paused clean, of whichever kind it was. */
    public function Resume(): bool
    {
        $status = json_decode($this->GetBuffer('Status'), true) ?: [];
        switch ((int) ($status['in_cleaning'] ?? 0)) {
            case 2:
                $this->Command('resume_zoned_clean');
                break;
            case 3:
                $this->Command('resume_segment_clean');
                break;
            default:
                $this->Command('app_start');
        }
        return $this->AfterStart();
    }

    /** Ends the current job; the robot stays where it is. */
    public function Stop(): bool
    {
        $this->Command('app_stop');
        $this->UpdateStatus();
        return true;
    }

    public function ReturnHome(): bool
    {
        $this->Command('app_charge');
        return $this->AfterStart();
    }

    /** The robot says where it is. */
    public function Locate(): bool
    {
        $this->Command('find_me');
        return true;
    }

    /** [['key' => 'main_brush_work_time', 'name' => ..., 'percent' => .., 'hoursLeft' => .., 'lifetime' => ..], ...] */
    public function GetConsumables(): array
    {
        $result = $this->Command('get_consumable');
        $data = isset($result[0]) && is_array($result[0]) ? $result[0] : $result;
        $list = [];
        foreach (self::CONSUMABLES as $key => [$prefix, $caption, $lifetime]) {
            if (!isset($data[$key])) {
                continue;
            }
            $usedHours = (int) $data[$key] / 3600;
            $percent = (int) max(0, min(100, ceil(100 * (1 - $usedHours / $lifetime))));
            $hoursLeft = (int) max(0, floor($lifetime - $usedHours));
            $this->SetValueIfChanged($prefix . 'Life', $percent);
            $this->SetValueIfChanged($prefix . 'Hours', $hoursLeft);
            $list[] = ['key' => $key, 'name' => $caption, 'percent' => $percent, 'hoursLeft' => $hoursLeft, 'lifetime' => $lifetime];
        }
        $this->SetBuffer('Consumables', json_encode($list));
        $this->Tile(['consumables' => $list]);
        return $list;
    }

    /**
     * Totals since the robot was set up: ['time' => seconds, 'area' => m², 'count' => cleaning runs]. They only grow,
     * so differences between two readings give e.g. the cleaning since the dust bin was last emptied.
     */
    public function GetCleanSummary(): array
    {
        $result = $this->Command('get_clean_summary');
        if (is_array($result) && array_is_list($result) && count($result) >= 3 && !is_array($result[0])) {
            // older firmware: [time, area, count, [record ids]]
            [$time, $area, $count] = $result;
        } else {
            $data = isset($result[0]) && is_array($result[0]) ? $result[0] : $result;
            if (!is_array($data) || !isset($data['clean_time'], $data['clean_area'], $data['clean_count'])) {
                throw new RuntimeException($this->Translate('Unexpected answer') . ': ' . json_encode($result));
            }
            [$time, $area, $count] = [$data['clean_time'], $data['clean_area'], $data['clean_count']];
        }
        $summary = ['time' => (int) $time, 'area' => round((int) $area / 1000000, 1), 'count' => (int) $count];
        $this->SetValueIfChanged('TotalCleanTime', round($summary['time'] / 3600, 1));
        $this->SetValueIfChanged('TotalCleanArea', $summary['area']);
        $this->SetValueIfChanged('TotalCleanCount', $summary['count']);
        return $summary;
    }

    /** Resets a consumable after replacing it: main_brush_work_time, side_brush_work_time, filter_work_time or sensor_dirty_time. */
    public function ResetConsumable(string $Consumable): bool
    {
        if (!isset(self::CONSUMABLES[$Consumable])) {
            throw new InvalidArgumentException($this->Translate('Unknown consumable') . ': ' . $Consumable);
        }
        $this->Command('reset_consumable', [$Consumable]);
        $this->GetConsumables();
        return true;
    }

    /** Saved maps: [['flag' => .., 'name' => .., 'current' => bool], ...] */
    public function GetMaps(): array
    {
        $result = $this->Command('get_multi_maps_list');
        $info = (isset($result[0]) && is_array($result[0]) ? $result[0] : $result)['map_info'] ?? [];
        $status = json_decode($this->GetBuffer('Status'), true) ?: [];
        $current = isset($status['map_status']) ? ((int) $status['map_status']) >> 2 : -1;
        $maps = [];
        foreach ($info as $entry) {
            $flag = (int) ($entry['mapFlag'] ?? -1);
            $name = (string) ($entry['name'] ?? '');
            $maps[] = ['flag' => $flag, 'name' => $name !== '' ? $name : sprintf($this->Translate('Map %d'), $flag + 1), 'current' => $flag === $current];
        }
        $this->SetBuffer('Maps', json_encode($maps));
        $this->Tile(['maps' => $maps]);
        return $maps;
    }

    /** Loads a saved map (flag from GetMaps). The robot needs a few seconds; map and rooms follow. */
    public function LoadMap(int $MapFlag): bool
    {
        $map = json_decode($this->GetBuffer('Map'), true);
        $this->Command('load_multi_map', [$MapFlag], 20000);
        // the robot reports the new map flag before it serves the new map: fetch until the map really changed
        $this->SetBuffer('MapSwitch', json_encode(['grid' => md5($map['grid'] ?? ''), 'until' => time() + 40]));
        $this->SetTimerInterval('LoadTimer', 3000);
        return true;
    }

    /** One step after LoadMap: fetch the map; again in 3 s while it is still the old one. */
    private function FollowMapSwitch(array $switch): void
    {
        $this->UpdateStatus();
        $this->UpdateMap();
        $map = json_decode($this->GetBuffer('Map'), true);
        $unchanged = md5($map['grid'] ?? '') === $switch['grid'];
        if ($unchanged && time() < $switch['until']) {
            $this->SendDebug('LoadMap', 'robot still serves the previous map, retrying', 0);
            $this->SetTimerInterval('LoadTimer', 3000);
            return;
        }
        $this->SetBuffer('MapSwitch', '');
        if ($unchanged) {
            $this->Tile(['toast' => ['text' => 'The robot still shows the previous map', 'error' => true]]);
        }
        foreach (['GetMaps', 'GetRoomSettings'] as $step) {
            try {
                $this->$step();
            } catch (Throwable $e) {
                $this->SendDebug($step, $e->getMessage(), 0);
            }
        }
        $this->UpdateRooms();
    }

    /** Fan power for the next clean: 101 quiet, 102 balanced, 103 turbo, 104 max, 105 off, 106 per room. */
    public function SetFanPower(int $FanPower): bool
    {
        if (!isset(self::FAN_POWERS[$FanPower])) {
            throw new InvalidArgumentException($this->Translate('Unknown fan power') . ': ' . $FanPower);
        }
        $this->Command('set_custom_mode', [$FanPower]);
        if ($FanPower !== self::FAN_PER_ROOM) {
            $this->WriteAttributeInteger('ManualFanPower', $FanPower);
        }
        $this->UpdateStatus();
        return true;
    }

    /** Water level for the next clean: 200 off, 201 low, 202 medium, 203 high, 204 per room. */
    public function SetWaterLevel(int $WaterLevel): bool
    {
        if (!isset(self::WATER_LEVELS[$WaterLevel])) {
            throw new InvalidArgumentException($this->Translate('Unknown water level') . ': ' . $WaterLevel);
        }
        $this->Command('set_water_box_custom_mode', [$WaterLevel]);
        if ($WaterLevel !== self::WATER_PER_ROOM) {
            $this->WriteAttributeInteger('ManualWaterLevel', $WaterLevel);
        }
        $this->UpdateStatus();
        return true;
    }

    /** Per-room settings on (each room uses its own fan power and water level) or off (one setting for all). */
    public function SetPerRoomMode(bool $Enabled): bool
    {
        $this->Command('set_custom_mode', [$Enabled ? self::FAN_PER_ROOM : $this->ReadAttributeInteger('ManualFanPower')]);
        $this->Command('set_water_box_custom_mode', [$Enabled ? self::WATER_PER_ROOM : $this->ReadAttributeInteger('ManualWaterLevel')]);
        $this->UpdateStatus();
        return true;
    }

    /** Per-room settings stored on the robot: [['room' => segment, 'fanPower' => .., 'waterLevel' => ..], ...] */
    public function GetRoomSettings(): array
    {
        $result = $this->Command('get_customize_clean_mode');
        $list = [];
        foreach (is_array($result) ? $result : [] as $entry) {
            if (is_array($entry) && isset($entry['segment'])) {
                $list[] = ['room' => (int) $entry['segment'], 'fanPower' => (int) ($entry['fan_power'] ?? 102), 'waterLevel' => (int) ($entry['water_box_mode'] ?? 201)];
            }
        }
        $this->SetBuffer('RoomModes', json_encode($list));
        $this->Tile(['roomModes' => $list]);
        return $list;
    }

    /** Stores fan power (101-105) and water level (200-203) for one room; used while per-room settings are on. */
    public function SetRoomSettings(int $Room, int $FanPower, int $WaterLevel): bool
    {
        if (!isset(self::FAN_POWERS[$FanPower]) || $FanPower === self::FAN_PER_ROOM || !isset(self::WATER_LEVELS[$WaterLevel]) || $WaterLevel === self::WATER_PER_ROOM) {
            throw new InvalidArgumentException($this->Translate('Invalid fan power or water level'));
        }
        if ($FanPower === 105 && $WaterLevel === 200) {
            throw new InvalidArgumentException($this->Translate('A room needs suction or water'));
        }
        $stored = json_decode($this->GetBuffer('RoomModes'), true);
        if (!is_array($stored)) {
            $stored = $this->GetRoomSettings();
        }
        // the robot takes the whole table: every room, defaults for those without settings
        $byRoom = [];
        foreach ($this->GetRooms() as $room) {
            $byRoom[$room['id']] = ['room' => $room['id'], 'fanPower' => 102, 'waterLevel' => 201];
        }
        foreach ($stored as $entry) {
            $byRoom[$entry['room']] = $entry;
        }
        $byRoom[$Room] = ['room' => $Room, 'fanPower' => $FanPower, 'waterLevel' => $WaterLevel];
        $data = [];
        foreach ($byRoom as $entry) {
            $data[] = ['fan_power' => $entry['fanPower'], 'mop_mode' => self::MOP_STANDARD, 'segment' => $entry['room'], 'water_box_mode' => $entry['waterLevel']];
        }
        $this->CommandWithData('set_customize_clean_mode', $data);
        $this->GetRoomSettings();
        return true;
    }

    // ================================================================ actions and data flow

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'TimerStatus':
                $this->UpdateStatus();
                return;
            case 'TimerMap':
                $this->UpdateMap();
                return;
            case 'TimerFollowUp':
                $this->RunFollowUp();
                return;
            case 'TimerLoad':
                $this->SetTimerInterval('LoadTimer', 0);
                $switch = json_decode($this->GetBuffer('MapSwitch'), true);
                if (is_array($switch)) {
                    $this->FollowMapSwitch($switch);
                } else {
                    $this->LoadAll();
                }
                return;
            case 'FanPower':
                $this->SetFanPower((int) $Value);
                return;
            case 'WaterLevel':
                $this->SetWaterLevel((int) $Value);
                return;
            case 'Tile':
                $this->TileAction(json_decode((string) $Value, true) ?: []);
                return;
        }
        throw new InvalidArgumentException('Unknown ident ' . $Ident);
    }

    /** Pushes from the robot, forwarded by the server instance. */
    public function ReceiveData($JSONString)
    {
        $data = json_decode($JSONString, true);
        if (($data['Duid'] ?? '') !== $this->ReadPropertyString('Duid') || ($data['Type'] ?? '') !== 'push') {
            return '';
        }
        $fields = [120 => 'error_code', 121 => 'state', 122 => 'battery', 123 => 'fan_power', 124 => 'water_box_mode', 133 => 'charge_status'];
        $update = [];
        foreach ($data['Dps'] as $code => $value) {
            if (isset($fields[(int) $code]) && is_numeric($value)) {
                $update[$fields[(int) $code]] = (int) $value;
            }
        }
        $this->SendDebug('Push', json_encode($data['Dps']), 0);
        if (count($update) > 0) {
            $status = json_decode($this->GetBuffer('Status'), true) ?: [];
            $this->ApplyStatus(array_merge($status, $update));
        }
        return '';
    }

    private function TileAction(array $action): void
    {
        if (($action['cmd'] ?? '') !== 'saveUi') {
            $this->SendDebug('Tile', json_encode($action), 0);
        }
        try {
            switch ($action['cmd'] ?? '') {
                case 'start':
                    $this->Start();
                    break;
                case 'pause':
                    $this->Pause();
                    break;
                case 'resume':
                    $this->Resume();
                    break;
                case 'stop':
                    $this->Stop();
                    break;
                case 'home':
                    $this->ReturnHome();
                    break;
                case 'locate':
                    $this->Locate();
                    break;
                case 'rooms':
                    $this->CleanRooms($action['rooms'] ?? [], (int) ($action['repeat'] ?? 1));
                    break;
                case 'zones':
                    $this->CleanZones($action['zones'] ?? [], (int) ($action['repeat'] ?? 1));
                    break;
                case 'goto':
                    $this->GoTo((int) $action['x'], (int) $action['y']);
                    break;
                case 'loadMap':
                    $this->LoadMap((int) $action['flag']);
                    $this->Tile(['toast' => ['text' => 'Loading map']]);
                    break;
                case 'fan':
                    $this->SetFanPower((int) $action['value']);
                    break;
                case 'water':
                    $this->SetWaterLevel((int) $action['value']);
                    break;
                case 'perRoom':
                    $this->SetPerRoomMode((bool) $action['value']);
                    break;
                case 'roomSetting':
                    $this->SetRoomSettings((int) $action['room'], (int) $action['fan'], (int) $action['water']);
                    break;
                case 'consumables':
                    $this->GetConsumables();
                    break;
                case 'roomModes':
                    $this->GetRoomSettings();
                    break;
                case 'resetConsumable':
                    $this->ResetConsumable((string) $action['key']);
                    $this->Tile(['toast' => ['text' => 'Counter reset']]);
                    break;
                case 'saveUi':
                    $this->SaveTileControls($action['ui'] ?? []);
                    break;
                case 'refresh':
                    $this->LoadAll();
                    break;
            }
        } catch (Throwable $e) {
            $this->SendDebug('Tile', 'failed: ' . $e->getMessage(), 0);
            $this->Tile(['toast' => ['text' => $e->getMessage(), 'error' => true]]);
        }
    }

    /** Keeps the tile's controls; only well-formed values. */
    private function SaveTileControls($ui): void
    {
        if (!is_array($ui)) {
            return;
        }
        $ints = static fn ($list, int $n) => is_array($list) && count($list) === $n ? array_map('intval', array_values($list)) : null;
        $zones = [];
        foreach (is_array($ui['zones'] ?? null) ? array_slice($ui['zones'], 0, 10) : [] as $zone) {
            if (($zone = $ints($zone, 4)) !== null) {
                $zones[] = $zone;
            }
        }
        $controls = [
            'mode'     => in_array($ui['mode'] ?? '', ['full', 'rooms', 'zones', 'goto'], true) ? $ui['mode'] : 'full',
            'repeat'   => max(1, min(3, (int) ($ui['repeat'] ?? 1))),
            'mapFlag'  => isset($ui['mapFlag']) ? (int) $ui['mapFlag'] : null,
            'selected' => is_array($ui['selected'] ?? null) ? array_values(array_map('intval', array_slice($ui['selected'], 0, 32))) : [],
            'zones'    => $zones,
            'target'   => $ints($ui['target'] ?? null, 2),
        ];
        $json = json_encode($controls);
        if ($json !== $this->ReadAttributeString('TileControls')) {
            $this->WriteAttributeString('TileControls', $json);
        }
    }

    // ================================================================ status

    /** Everything the tile needs at once. */
    private function LoadAll(): void
    {
        if ($this->ReadPropertyString('Duid') === '' || !$this->HasActiveParent()) {
            return;
        }
        if (!$this->UpdateStatus()) {
            $this->SetTimerInterval('StatusTimer', $this->ReadPropertyInteger('StatusIntervalIdle') * 1000);
            return;
        }
        foreach (['GetMaps', 'GetConsumables', 'GetCleanSummary', 'GetRoomSettings'] as $step) {
            try {
                $this->$step();
            } catch (Throwable $e) {
                $this->SendDebug($step, $e->getMessage(), 0);
            }
        }
        $segments = json_decode($this->GetBuffer('Map'), true)['segments'] ?? null;
        $this->UpdateMap();
        // UpdateMap re-reads the rooms only when the segments changed; names can change on their own
        if ((json_decode($this->GetBuffer('Map'), true)['segments'] ?? null) === $segments) {
            $this->UpdateRooms();
        }
    }

    private function ApplyStatus(array $status): void
    {
        $previous = json_decode($this->GetBuffer('Status'), true) ?: [];
        $this->SetBuffer('Status', json_encode($status));
        $this->SetBuffer('Misses', '0');

        $state = (int) ($status['state'] ?? 0);
        $error = (int) ($status['error_code'] ?? 0);
        $this->SetValueIfChanged('State', $state);
        $this->SetValueIfChanged('ErrorCode', $error);
        $this->SetValueIfChanged('Error', $error === 0 ? '' : $this->Translate(self::ERRORS[$error] ?? 'Error code') . (isset(self::ERRORS[$error]) ? '' : ' ' . $error));
        if (isset($status['battery'])) {
            $this->SetValueIfChanged('Battery', (int) $status['battery']);
        }
        if (isset($status['fan_power'])) {
            $this->SetValueIfChanged('FanPower', (int) $status['fan_power']);
        }
        if (isset($status['water_box_mode'])) {
            $this->SetValueIfChanged('WaterLevel', (int) $status['water_box_mode']);
        }
        if (isset($status['in_cleaning'])) {
            $this->SetValueIfChanged('InCleaning', (int) $status['in_cleaning'] !== 0);
        }
        if (isset($status['clean_time'])) {
            $this->SetValueIfChanged('CleanTime', intdiv((int) $status['clean_time'], 60));
        }
        if (isset($status['clean_area'])) {
            $this->SetValueIfChanged('CleanArea', round((int) $status['clean_area'] / 1000000, 1));
        }

        $wasActive = $this->IsActive($previous);
        $active = $this->IsActive($status);
        $this->UpdateTimers($status);
        $this->Tile(['status' => $this->TileStatus($status)]);

        // map and rooms follow the robot: a new map loaded, a job started or ended.
        // Not done here: this can run inside the data flow (a push), where waiting for the robot would block
        // the very messages it waits for. The FollowUp timer does it in its own thread.
        $mapChanged = isset($previous['map_status'], $status['map_status']) && $previous['map_status'] !== $status['map_status'];
        $followUp = json_decode($this->GetBuffer('FollowUp'), true) ?: [];
        if ($mapChanged) {
            $followUp['maps'] = true;
        }
        if (count($previous) > 0 && ($mapChanged || $wasActive !== $active)) {
            $followUp['map'] = true;
        }
        if ($wasActive && !$active) {
            $followUp['consumables'] = true;
            $followUp['summary'] = true;
        }
        if ((int) ($previous['in_cleaning'] ?? 0) !== 0 && (int) ($status['in_cleaning'] ?? 0) === 0) {
            // a job ended, also one that was paused and then stopped
            $followUp['summary'] = true;
        }
        if ($this->GetBuffer('Map') === '' && time() - (int) $this->GetBuffer('MapAttempt') >= 60) {
            // nothing loaded yet, e.g. the first load found the robot asleep
            $this->SetBuffer('MapAttempt', (string) time());
            $followUp += ['map' => true, 'maps' => true, 'consumables' => true, 'summary' => true];
        }
        if (count($followUp) > 0) {
            $this->SetBuffer('FollowUp', json_encode($followUp));
            $this->SetTimerInterval('FollowUpTimer', 200);
        }
    }

    private function RunFollowUp(): void
    {
        $this->SetTimerInterval('FollowUpTimer', 0);
        $followUp = json_decode($this->GetBuffer('FollowUp'), true) ?: [];
        $this->SetBuffer('FollowUp', '');
        foreach (['maps' => 'GetMaps', 'consumables' => 'GetConsumables', 'summary' => 'GetCleanSummary'] as $key => $step) {
            if (!empty($followUp[$key])) {
                try {
                    $this->$step();
                } catch (Throwable $e) {
                    $this->SendDebug($step, $e->getMessage(), 0);
                }
            }
        }
        if (!empty($followUp['map'])) {
            $this->UpdateMap();
        }
    }

    private function IsActive(array $status): bool
    {
        return in_array((int) ($status['state'] ?? 0), self::ACTIVE_STATES, true);
    }

    private function UpdateTimers(array $status): void
    {
        $active = $this->IsActive($status);
        $busy = $active || (int) ($status['state'] ?? 0) === self::PAUSED || (int) ($status['in_cleaning'] ?? 0) !== 0;
        $this->SetTimerInterval('StatusTimer', $this->ReadPropertyInteger($busy ? 'StatusIntervalActive' : 'StatusIntervalIdle') * 1000);
        $this->SetTimerInterval('MapTimer', $active ? $this->ReadPropertyInteger('MapIntervalActive') * 1000 : 0);
    }

    private function TileStatus(array $status): array
    {
        // before the first answer (after a restart or module update) the variables still hold the last known values
        $status += ['state' => $this->GetValue('State'), 'battery' => $this->GetValue('Battery')];
        $state = (int) $status['state'];
        $error = (int) ($status['error_code'] ?? 0);
        return [
            'online'     => $state !== self::OFFLINE,
            'state'      => $state,
            'stateText'  => self::STATES[$state] ?? ('State ' . $state),
            'active'     => $this->IsActive($status),
            'paused'     => $state === self::PAUSED,
            'error'      => $error,
            'errorText'  => $error === 0 ? '' : (self::ERRORS[$error] ?? 'Error code ' . $error),
            'battery'    => (int) $status['battery'],
            'charging'   => (int) ($status['charge_status'] ?? 0) === 1 || $state === 8,
            'fan'        => (int) ($status['fan_power'] ?? 0),
            'water'      => (int) ($status['water_box_mode'] ?? 0),
            'waterTank'  => (int) ($status['water_box_status'] ?? 0) === 1,
            'inCleaning' => (int) ($status['in_cleaning'] ?? 0),
            'cleanTime'  => (int) ($status['clean_time'] ?? 0),
            'cleanArea'  => round((int) ($status['clean_area'] ?? 0) / 1000000, 1),
            'mapFlag'    => isset($status['map_status']) ? ((int) $status['map_status']) >> 2 : -1,
        ];
    }

    /** Sets State to Offline; the next status from the robot (answer or push) replaces it. */
    private function SetOffline(): void
    {
        if ($this->GetValue('State') === self::OFFLINE) {
            return;
        }
        $this->SetValue('State', self::OFFLINE);
        $status = ['state' => self::OFFLINE] + (json_decode($this->GetBuffer('Status'), true) ?: []);
        $this->SetBuffer('Status', json_encode($status));
        // no map refresh, status at the idle interval
        $this->UpdateTimers($status);
        $this->Tile(['status' => $this->TileStatus($status)]);
    }

    private function AfterStart(): bool
    {
        // the robot takes a moment to change state
        IPS_Sleep(1500);
        $this->UpdateStatus();
        return true;
    }

    /** Puts the requested rooms first in the robot's cleaning order, where the robot keeps one. */
    private function ApplyCleanOrder(array $rooms): void
    {
        $stored = $this->Rpc('get_clean_sequence', [], 5000);
        if (!is_array($stored)) {
            return;
        }
        $stored = array_map('intval', $stored);
        $storedPicked = array_values(array_filter($stored, static fn ($s) => in_array($s, $rooms, true)));
        if ($storedPicked === $rooms) {
            return;
        }
        $order = array_values(array_unique(array_merge($rooms, $stored)));
        try {
            $this->CommandWithData('set_clean_sequence', $order);
        } catch (Throwable $e) {
            $this->SendDebug('CleanOrder', $e->getMessage(), 0);
        }
    }

    // ================================================================ RPC

    /** Sends a command; throws on error or timeout. */
    private function Command(string $method, $params = [], int $timeoutMs = 10000)
    {
        $reply = $this->Forward($method, $params, $timeoutMs);
        if (!$reply['ok']) {
            throw new RuntimeException($method . ': ' . $this->ErrorText($reply['error'] ?? null));
        }
        return $reply['result'];
    }

    /** Sends a command; null on error or timeout. */
    private function Rpc(string $method, $params, int $timeoutMs)
    {
        $reply = $this->Forward($method, $params, $timeoutMs);
        if (!$reply['ok']) {
            $this->SendDebug($method, 'failed: ' . $this->ErrorText($reply['error'] ?? null), 0);
            return null;
        }
        return $reply['result'];
    }

    /** {"data": .., "need_retry": 1} as newer firmware wants it, the bare data where that is refused (-10005). */
    private function CommandWithData(string $method, array $data)
    {
        $reply = $this->Forward($method, ['data' => $data, 'need_retry' => 1], 10000);
        if ($reply['ok']) {
            return $reply['result'];
        }
        return $this->Command($method, $data);
    }

    private function Forward(string $method, $params, int $timeoutMs): array
    {
        if (!$this->HasActiveParent()) {
            return ['ok' => false, 'error' => $this->Translate('Server instance is not connected')];
        }
        $reply = json_decode((string) $this->SendDataToParent(json_encode([
            'DataID'  => self::TO_PARENT,
            'Function' => 'Rpc',
            'Duid'    => $this->ReadPropertyString('Duid'),
            'Method'  => $method,
            'Params'  => $params,
            'Timeout' => $timeoutMs,
        ])), true);
        return is_array($reply) ? $reply : ['ok' => false, 'error' => 'no answer from the server instance'];
    }

    private function ErrorText($error): string
    {
        if (is_array($error)) {
            return trim(($error['message'] ?? '') . ' (' . ($error['code'] ?? '?') . ')');
        }
        return (string) $error;
    }

    // ================================================================ tile messages

    private function Tile(array $message): void
    {
        $this->UpdateVisualizationValue(json_encode($message));
    }

    private function FullTileState(): array
    {
        $status = json_decode($this->GetBuffer('Status'), true) ?: [];
        $decode = function (string $name) {
            $value = json_decode($this->GetBuffer($name), true);
            return is_array($value) ? $value : null;
        };
        return [
            'status'      => $this->TileStatus($status),
            'map'         => $decode('Map'),
            'mapError'    => $this->GetBuffer('MapError'),
            'ui'          => json_decode($this->ReadAttributeString('TileControls'), true) ?: new stdClass(),
            'rooms'       => $decode('Rooms') ?? [],
            'maps'        => $decode('Maps') ?? [],
            'consumables' => $decode('Consumables') ?? [],
            'roomModes'   => $decode('RoomModes') ?? [],
            'options'     => [
                'fan'   => array_map(static fn ($v, $n) => ['value' => $v, 'name' => $n], array_keys(self::FAN_POWERS), self::FAN_POWERS),
                'water' => array_map(static fn ($v, $n) => ['value' => $v, 'name' => $n], array_keys(self::WATER_LEVELS), self::WATER_LEVELS),
            ],
        ];
    }

    // ================================================================ variables

    private function RegisterVariables(): void
    {
        $states = [];
        foreach (self::STATES as $value => $caption) {
            $states[] = ['Value' => $value, 'Caption' => $this->Translate($caption)];
        }
        // offline is a state (101), not a separate variable
        $this->UnregisterVariable('Online');
        $this->RegisterVariableInteger('State', $this->Translate('State'), $this->ValueEnumeration($states), 2);
        $this->RegisterVariableInteger('Battery', $this->Translate('Battery'), '~Battery.100', 3);
        $this->RegisterVariableString('Error', $this->Translate('Error'), '', 4);
        $this->RegisterVariableInteger('ErrorCode', $this->Translate('Error code'), '', 5);
        $this->RegisterVariableBoolean('InCleaning', $this->Translate('Cleaning job running'), '~Switch', 6);
        $this->RegisterVariableInteger('CleanTime', $this->Translate('Cleaning time'), $this->ValuePresentation(' min', 0), 7);
        $this->RegisterVariableFloat('CleanArea', $this->Translate('Cleaned area'), $this->ValuePresentation(' m²', 1), 8);
        // totals since the robot was set up (get_clean_summary)
        $this->RegisterVariableFloat('TotalCleanTime', $this->Translate('Total cleaning time'), $this->ValuePresentation(' h', 1), 12);
        $this->RegisterVariableFloat('TotalCleanArea', $this->Translate('Total cleaned area'), $this->ValuePresentation(' m²', 1), 13);
        $this->RegisterVariableInteger('TotalCleanCount', $this->Translate('Number of cleanings'), $this->ValuePresentation('', 0), 14);

        $fan = [];
        foreach (self::FAN_POWERS as $value => $caption) {
            $fan[] = ['Value' => $value, 'Caption' => $this->Translate($caption)];
        }
        $water = [];
        foreach (self::WATER_LEVELS as $value => $caption) {
            $water[] = ['Value' => $value, 'Caption' => $this->Translate($caption)];
        }
        $this->RegisterVariableInteger('FanPower', $this->Translate('Fan power'), $this->Enumeration($fan), 10);
        $this->RegisterVariableInteger('WaterLevel', $this->Translate('Water level'), $this->Enumeration($water), 11);
        $this->EnableAction('FanPower');
        $this->EnableAction('WaterLevel');

        $position = 20;
        foreach (self::CONSUMABLES as [$prefix, $caption]) {
            $this->RegisterVariableInteger($prefix . 'Life', $this->Translate($caption), $this->ValuePresentation(' %', 0), $position++);
            $this->RegisterVariableInteger($prefix . 'Hours', $this->Translate($caption) . ' ' . $this->Translate('(hours left)'), $this->ValuePresentation(' h', 0), $position++);
        }
    }

    private function ValuePresentation(string $suffix, int $digits): array
    {
        return ['PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION, 'MIN' => 0, 'MAX' => 0, 'SUFFIX' => $suffix, 'DIGITS' => $digits];
    }

    /** Read-only mapping of values to texts. */
    private function ValueEnumeration(array $options): array
    {
        $intervals = [];
        foreach ($options as $option) {
            $intervals[] = [
                'IntervalMinValue' => $option['Value'], 'IntervalMaxValue' => $option['Value'],
                'ConstantActive' => true, 'ConstantValue' => $option['Caption'], 'ConversionFactor' => 1,
                'PrefixActive' => false, 'PrefixValue' => '', 'SuffixActive' => false, 'SuffixValue' => '',
                'DigitsActive' => false, 'DigitsValue' => 0, 'IconActive' => false, 'IconValue' => '',
                'ColorActive' => false, 'ColorValue' => -1,
            ];
        }
        return ['PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION, 'INTERVALS_ACTIVE' => true, 'INTERVALS' => json_encode($intervals)];
    }

    /** Selectable values. */
    private function Enumeration(array $options): array
    {
        $list = [];
        foreach ($options as $option) {
            $list[] = ['Value' => $option['Value'], 'Caption' => $option['Caption'], 'IconActive' => false, 'IconValue' => '', 'Color' => -1];
        }
        return ['PRESENTATION' => VARIABLE_PRESENTATION_ENUMERATION, 'OPTIONS' => json_encode($list)];
    }

    private function SetValueIfChanged(string $ident, $value): void
    {
        if ($this->GetValue($ident) !== $value) {
            $this->SetValue($ident, $value);
        }
    }
}
