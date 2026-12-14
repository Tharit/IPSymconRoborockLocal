<?php

declare(strict_types=1);

/*
 * Parses a real "rr" map. The sample is LocalRock-Web's test/fixtures/real_map_sample.bin (not copied here):
 *   php tests/MapTest.php ~/github/LocalRock-Web/test/fixtures/real_map_sample.bin
 */

require_once __DIR__ . '/../libs/RoborockMap.php';

$file = $argv[1] ?? '';
if (!is_file($file)) {
    fwrite(STDERR, "usage: php tests/MapTest.php <real_map_sample.bin>\n");
    exit(2);
}

$failed = 0;
function check(string $name, $actual, $expected): void
{
    global $failed;
    if ($actual !== $expected) {
        $failed++;
        echo "FAIL $name\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n";
    }
}

$start = microtime(true);
$map = RoborockMap::Parse(file_get_contents($file));
$ms = (int) ((microtime(true) - $start) * 1000);

check('width', $map['w'], 439);
check('height', $map['h'], 516);
check('left', $map['left'], 315);
check('top', $map['top'], 142);
check('segments', $map['segments'], [16, 17, 18, 19, 20, 21, 22, 23, 24, 25, 26]);
check('robot', $map['robot'], [25553, 25152, 90]);
check('charger', $map['charger'], [25552, 24972]);
check('path points', count($map['path']), 5307 * 2);
check('path first', array_slice($map['path'], 0, 2), [25555, 25206]);
check('walls', count($map['walls']), 1);

// the runs cover the image exactly
$runs = base64_decode($map['grid']);
$cells = 0;
for ($i = 0; $i + 2 < strlen($runs); $i += 3) {
    $cells += unpack('v', $runs, $i + 1)[1];
}
check('grid cells', $cells, 439 * 516);

echo sprintf("parsed in %d ms, grid %d bytes base64, %s\n", $ms, strlen($map['grid']), $failed === 0 ? 'all ok' : "$failed failed");
exit($failed === 0 ? 0 : 1);
