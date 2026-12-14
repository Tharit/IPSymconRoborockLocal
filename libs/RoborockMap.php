<?php

declare(strict_types=1);

/**
 * Parser for the Roborock "rr" map (the gunzipped get_map_v1 reply), free of Symcon functions.
 *
 * Block layout and ids follow LocalRock-Web's server/map/legacy.ts (MIT, (c) 2026 Sidon Kodraliu), with the
 * classic ids 4-7 and 11 from vacuum-map-parser-roborock. The result is meant for the tile: the image as a
 * run-length encoded grid of cell classes in screen orientation, everything else in robot millimetres.
 *
 * Coordinates: one cell is 50 mm. Cell (cx, cy) in screen orientation (row 0 at the top) is
 *   x_mm = (cx + left) * 50,  y_mm = ((h - 1 - cy) + top) * 50
 */
class RoborockMap
{
    public const MM_PER_CELL = 50;

    // grid cell classes
    public const CELL_NONE = 0;
    public const CELL_WALL = 1;
    public const CELL_FLOOR = 2;
    public const CELL_ROOM = 32;   // + segment id (1..31)
    public const FLAG_CARPET = 64;

    private const BLOCK_CHARGER = 1;
    private const BLOCK_IMAGE = 2;
    private const BLOCK_PATH = 3;
    private const BLOCK_GOTO_PATH = 4;
    private const BLOCK_GOTO_PREDICTED_PATH = 5;
    private const BLOCK_CURRENTLY_CLEANED_ZONES = 6;
    private const BLOCK_GOTO_TARGET = 7;
    private const BLOCK_ROBOT_POSITION = 8;
    private const BLOCK_FORBIDDEN_ZONES = 9;
    private const BLOCK_VIRTUAL_WALLS = 10;
    private const BLOCK_CURRENTLY_CLEANED_BLOCKS = 11;
    private const BLOCK_FORBIDDEN_MOP_ZONES = 12;
    private const BLOCK_CARPET_MAP = 17;
    private const BLOCK_CARPET_AREAS = 22;
    private const BLOCK_DIGEST = 1024;

    public static function IsMap(string $data): bool
    {
        return strlen($data) >= 20 && substr($data, 0, 2) === 'rr';
    }

    /**
     * @return array{w:int,h:int,left:int,top:int,grid:string,segments:int[],robot:?array,charger:?array,path:int[],
     *               gotoPath:int[],gotoTarget:?array,noGo:array,noMop:array,walls:array,carpets:array,
     *               cleanedZones:array,cleanedSegments:int[],obstacles:array}
     *         grid = base64 of runs (u8 class, u16le count), rows from the top
     */
    public static function Parse(string $b): array
    {
        if (!self::IsMap($b)) {
            throw new RuntimeException("Map has no 'rr' header");
        }
        $headerLen = self::U16($b, 2);
        if ($headerLen !== 20) {
            throw new RuntimeException('Unexpected map header length ' . $headerLen);
        }
        $len = strlen($b);

        $w = $h = $left = $top = 0;
        $pixels = null;
        $carpetMask = null;
        $map = [
            'robot'           => null,
            'charger'         => null,
            'path'            => [],
            'gotoPath'        => [],
            'gotoTarget'      => null,
            'noGo'            => [],
            'noMop'           => [],
            'walls'           => [],
            'carpets'         => [],
            'cleanedZones'    => [],
            'cleanedSegments' => [],
            'obstacles'       => [],
        ];

        $off = $headerLen;
        while ($off + 8 <= $len) {
            $type = self::U16($b, $off);
            $blockHeaderLen = self::U16($b, $off + 2);
            $dataLen = unpack('l', $b, $off + 4)[1];
            if ($blockHeaderLen < 8 || $blockHeaderLen > $len - $off || $dataLen < 0 || $dataLen > $len - $off - $blockHeaderLen) {
                throw new RuntimeException('Invalid map block at offset ' . $off);
            }
            $body = $off + $blockHeaderLen;
            if ($type === self::BLOCK_DIGEST) {
                break;
            }
            switch ($type) {
                case self::BLOCK_IMAGE:
                    if ($blockHeaderLen >= 28) {
                        $top = unpack('l', $b, $off + 12)[1];
                        $left = unpack('l', $b, $off + 16)[1];
                        $h = unpack('l', $b, $off + 20)[1];
                        $w = unpack('l', $b, $off + 24)[1];
                    }
                    if ($w > 0 && $h > 0 && $body + $w * $h <= $len) {
                        $pixels = substr($b, $body, $w * $h);
                    }
                    break;
                case self::BLOCK_CHARGER:
                    if ($dataLen >= 8) {
                        $map['charger'] = [unpack('l', $b, $body)[1], unpack('l', $b, $body + 4)[1]];
                    }
                    break;
                case self::BLOCK_ROBOT_POSITION:
                    if ($dataLen >= 8) {
                        $map['robot'] = [unpack('l', $b, $body)[1], unpack('l', $b, $body + 4)[1], $dataLen >= 12 ? unpack('l', $b, $body + 8)[1] : 0];
                    }
                    break;
                case self::BLOCK_PATH:
                    $map['path'] = self::U16List($b, $body, intdiv($dataLen, 2) & ~1);
                    break;
                case self::BLOCK_GOTO_PATH:
                case self::BLOCK_GOTO_PREDICTED_PATH:
                    $map['gotoPath'] = self::U16List($b, $body, intdiv($dataLen, 2) & ~1);
                    break;
                case self::BLOCK_GOTO_TARGET:
                    if ($dataLen >= 4) {
                        $map['gotoTarget'] = [self::U16($b, $body), self::U16($b, $body + 2)];
                    }
                    break;
                case self::BLOCK_CURRENTLY_CLEANED_ZONES:
                    // u32 count at off+8, then x0 y0 x1 y1 per zone
                    $count = $blockHeaderLen >= 12 ? self::U32($b, $off + 8) : 0;
                    for ($i = 0; $i < $count && ($i + 1) * 8 <= $dataLen; $i++) {
                        $map['cleanedZones'][] = self::U16List($b, $body + $i * 8, 4);
                    }
                    break;
                case self::BLOCK_CURRENTLY_CLEANED_BLOCKS:
                    $count = $blockHeaderLen >= 12 ? self::U32($b, $off + 8) : $dataLen;
                    for ($i = 0; $i < $count && $i < $dataLen; $i++) {
                        $map['cleanedSegments'][] = ord($b[$body + $i]);
                    }
                    break;
                case self::BLOCK_FORBIDDEN_ZONES:
                    $map['noGo'] = self::Quads($b, $off, $blockHeaderLen, $dataLen);
                    break;
                case self::BLOCK_FORBIDDEN_MOP_ZONES:
                    $map['noMop'] = self::Quads($b, $off, $blockHeaderLen, $dataLen);
                    break;
                case self::BLOCK_CARPET_AREAS:
                    $map['carpets'] = self::Quads($b, $off, $blockHeaderLen, $dataLen);
                    break;
                case self::BLOCK_VIRTUAL_WALLS:
                    $n = min(self::EntryCount($b, $off, $blockHeaderLen, $dataLen), intdiv($dataLen, 8));
                    for ($i = 0; $i < $n; $i++) {
                        $map['walls'][] = self::U16List($b, $body + $i * 8, 4);
                    }
                    break;
                case self::BLOCK_CARPET_MAP:
                    $carpetMask = substr($b, $body, $dataLen);
                    break;
                case 13:
                case 14:
                case 15:
                case 16:
                    // obstacles: u16 x, u16 y, u16 type, ... per record; 14 and 16 are the ignored ones
                    $count = self::EntryCount($b, $off, $blockHeaderLen, $dataLen);
                    $size = $count > 0 ? intdiv($dataLen, $count) : 0;
                    for ($i = 0; $size >= 4 && $i < $count; $i++) {
                        $p = $body + $i * $size;
                        $map['obstacles'][] = [self::U16($b, $p), self::U16($b, $p + 2), $size >= 6 ? self::U16($b, $p + 4) : 0, $type === 14 || $type === 16 ? 1 : 0];
                    }
                    break;
            }
            $off += $blockHeaderLen + $dataLen;
        }

        if ($pixels === null) {
            throw new RuntimeException('Map has no image block');
        }
        if ($carpetMask !== null && strlen($carpetMask) !== $w * $h) {
            $carpetMask = null;
        }

        // classify cells, rows from the top, and run-length encode
        $runs = '';
        $segments = [];
        $last = -1;
        $run = 0;
        for ($sy = 0; $sy < $h; $sy++) {
            $rowStart = ($h - 1 - $sy) * $w;
            for ($x = 0; $x < $w; $x++) {
                $v = ord($pixels[$rowStart + $x]);
                if ($v === 0) {
                    $class = self::CELL_NONE;
                } elseif (($v & 0x07) === 1) {
                    $class = self::CELL_WALL;
                } else {
                    $segment = ($v >> 3) & 0x1F;
                    if ($segment > 0) {
                        $class = self::CELL_ROOM + $segment;
                        $segments[$segment] = true;
                    } else {
                        $class = self::CELL_FLOOR;
                    }
                    if ($carpetMask !== null && (ord($carpetMask[$rowStart + $x]) & 1) === 1) {
                        $class |= self::FLAG_CARPET;
                    }
                }
                if ($class === $last && $run < 0xFFFF) {
                    $run++;
                } else {
                    if ($run > 0) {
                        $runs .= chr($last) . pack('v', $run);
                    }
                    $last = $class;
                    $run = 1;
                }
            }
        }
        if ($run > 0) {
            $runs .= chr($last) . pack('v', $run);
        }
        ksort($segments);

        return array_merge([
            'w'        => $w,
            'h'        => $h,
            'left'     => $left,
            'top'      => $top,
            'grid'     => base64_encode($runs),
            'segments' => array_keys($segments),
        ], $map);
    }

    private static function U16(string $b, int $off): int
    {
        return unpack('v', $b, $off)[1];
    }

    private static function U32(string $b, int $off): int
    {
        return unpack('V', $b, $off)[1];
    }

    /** @return int[] */
    private static function U16List(string $b, int $off, int $count): array
    {
        if ($count <= 0 || $off + $count * 2 > strlen($b)) {
            return [];
        }
        return array_values(unpack('v' . $count, $b, $off));
    }

    /** Entry count of a restriction block: u16 at off+8 of a 12-byte header; without one any payload counts as one. */
    private static function EntryCount(string $b, int $off, int $headerLen, int $dataLen): int
    {
        if ($headerLen >= 12) {
            return self::U16($b, $off + 8);
        }
        return $dataLen > 0 ? 1 : 0;
    }

    /** Quadrilaterals of four u16 x/y corners. */
    private static function Quads(string $b, int $off, int $headerLen, int $dataLen): array
    {
        $n = min(self::EntryCount($b, $off, $headerLen, $dataLen), intdiv($dataLen, 16));
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = self::U16List($b, $off + $headerLen + $i * 16, 8);
        }
        return $out;
    }
}
