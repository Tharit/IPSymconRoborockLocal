# Roborock Local for IP-Symcon

Controls Roborock vacuums through a [local_roborock_server](https://github.com/Python-roborock/local_roborock_server)
(Roborock's cloud backend running on your own LAN), without the Roborock cloud. Requires Symcon 9.1.

Version 0.2 is a first draft, tested so far with an S5 Max (vacuum and mop, no dock).

## Instances

```
Roborock Local Vacuum (one per robot)
        │
Roborock Local Server ──► MQTT Client ──► Client Socket (TLS) ──► server :8881 ──► robots
        │
        └── HTTPS :555: login (email + PIN), home with devices (duid, localKey) and room names
```

1. Create **Roborock Local Server**. Enter the server URL (e.g. `https://api-roborock.example.com:555`), and the server's
   `protocol_login_email` and `protocol_login_pin`. The module fills in the MQTT Client and Client Socket itself.
   It logs in only when URL, email or PIN change, or when you press **Log in**: every login starts a new session on the server.
2. Create **Roborock Local Vacuum** below it and pick the robot.

## Tile

The vacuum instance has its own tile (HTML SDK, also full screen):

- The map with rooms, walls, dock, robot, path, no-go and no-mop zones, virtual walls, carpets and obstacles.
  Zoom with the mouse wheel or two fingers, drag to pan, double-click to fit.
- Top: state, battery, map selection (with more than one saved map), locate, cleaning settings, consumables.
- Bottom while idle, four modes:
  - **Full**: clean everything.
  - **Rooms**: tap rooms; they are cleaned in the order you tap them (numbers on the map).
  - **Zones**: **+** adds a zone; drag it, resize it at the bottom right corner, remove it with ×.
  - **Go to**: tap a point, then **Go**.

  The chip `1×` sets the repetitions for rooms and zones.
- Bottom while the robot works: progress, pause or resume, stop, send home.
- **Cleaning settings**: suction and water for all rooms, or per room.
- **Consumables**: remaining life, and **Replaced** to reset a part (asks for confirmation).

## Variables

State (including Offline when the robot stops answering), battery, error (text and code), cleaning job running, cleaning time and area of the current job,
totals since the robot was set up (cleaning time, area, number of cleanings; refreshed when a job ends),
fan power and water level (switchable), and per consumable (main brush, side brush, filter, sensors) the life left in %
and in hours.

Status comes from the robot's own messages (state, battery, errors at once) plus `get_status` every 10 s while
it works and every 60 s while idle. The map refreshes every 8 s while it works. All three intervals can be set.

## Functions

| Function | |
|---|---|
| `RRL_GetStatus(int $id): array` | Last known state, battery, error, fan and water, running job, map flag |
| `RRL_GetMap(int $id): array` | Parsed map: grid, rooms, robot, dock, zones; everything in robot millimetres |
| `RRL_GetRooms(int $id): array` | Rooms of the current map, `[['id' => 16, 'name' => 'Küche'], ...]` |
| `RRL_CleanRooms(int $id, array $Rooms, int $Repeat)` | Cleans the rooms (ids from `GetRooms`) in that order, 1-3 times |
| `RRL_CleanZones(int $id, array $Zones, int $Repeat)` | Cleans rectangles `[[x1, y1, x2, y2], ...]` in robot millimetres |
| `RRL_GoTo(int $id, int $X, int $Y)` | Sends the robot to a point (robot millimetres) |
| `RRL_Start`, `RRL_Pause`, `RRL_Resume`, `RRL_Stop`, `RRL_ReturnHome`, `RRL_Locate` | |
| `RRL_GetCleanSummary(int $id): array` | Totals since setup: `['time' => s, 'area' => m², 'count' => n]` |
| `RRL_GetConsumables(int $id): array` | Life left per part |
| `RRL_ResetConsumable(int $id, string $Consumable)` | `main_brush_work_time`, `side_brush_work_time`, `filter_work_time`, `sensor_dirty_time` |
| `RRL_GetMaps(int $id): array`, `RRL_LoadMap(int $id, int $MapFlag)` | Saved maps, switch the map |
| `RRL_SetFanPower(int $id, int $FanPower)` | 101 quiet, 102 balanced, 103 turbo, 104 max, 105 off, 106 per room |
| `RRL_SetWaterLevel(int $id, int $WaterLevel)` | 200 off, 201 low, 202 medium, 203 high, 204 per room |
| `RRL_SetPerRoomMode(int $id, bool $Enabled)` | Per-room settings on or off |
| `RRL_GetRoomSettings(int $id): array`, `RRL_SetRoomSettings(int $id, int $Room, int $FanPower, int $WaterLevel)` | Settings per room |
| `RRL_UpdateStatus`, `RRL_UpdateMap`, `RRL_UpdateRooms` | Refresh now |

Server instance: `RRL_Login`, `RRL_UpdateDevices`, `RRL_ShowParentConfiguration`, `RRL_SendCommand` (any command, for testing).

## Tests

Protocol and map code run without Symcon:

```
php tests/ProtocolTest.php
php tests/MapTest.php ~/github/LocalRock-Web/test/fixtures/real_map_sample.bin
```

## Credits

Protocol, status codes and map format follow [LocalRock](https://github.com/DonSidro/LocalRock) and LocalRock-Web by
Sidon Kodraliu (MIT).
