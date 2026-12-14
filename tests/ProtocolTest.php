<?php

declare(strict_types=1);

/*
 * Reference vectors from LocalRock-Web test/protocol.test.ts (which pins them against LocalRock's Kotlin tests
 * and local_roborock_server). Run: php tests/ProtocolTest.php
 */

require_once __DIR__ . '/../libs/RoborockProtocol.php';

$failed = 0;
$passed = 0;

function check(string $name, $actual, $expected): void
{
    global $failed, $passed;
    if ($actual === $expected) {
        $passed++;
        return;
    }
    $failed++;
    echo "FAIL $name\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n";
}

// crc32 (zlib)
check('crc empty', crc32(''), 0);
check('crc 123456789', crc32('123456789'), 0xcbf43926);

// timestamp permutation
check('ts 0', RoborockProtocol::EncodeTimestamp(0x00000000), '00000000');
check('ts 1', RoborockProtocol::EncodeTimestamp(0x00000001), '00010000');
check('ts 01234567', RoborockProtocol::EncodeTimestamp(0x01234567), '56371204');
check('ts 89abcdef', RoborockProtocol::EncodeTimestamp(0x89abcdef), 'debf9a8c');
check('ts deadbeef', RoborockProtocol::EncodeTimestamp(0xdeadbeef), 'eedfeadb');
check('ts 65f3a200', RoborockProtocol::EncodeTimestamp(0x65f3a200), '20305f6a');

// token
check('token 1', bin2hex(RoborockProtocol::DeriveToken('0123456789abcdef', 0x65f3a200)), '32d050fa0344d54409a480dc01881cfd');
check('token 2', bin2hex(RoborockProtocol::DeriveToken('local_key', 0x00000001)), '2dbdc6120e609595eec9432fae91d4bb');
check('token 3', bin2hex(RoborockProtocol::DeriveToken('zzzzzzzzzzzzzzzz', 0x10203040)), 'a544301d156fbfe770cd2faede0135e3');

// AES
$ct = RoborockProtocol::AesEcbEncrypt(hex2bin('00112233445566778899aabbccddeeff'), hex2bin('000102030405060708090a0b0c0d0e0f'));
check('aes fips first block', bin2hex(substr($ct, 0, 16)), '69c4e0d86a7b0430d8cdb78070b4c55a');
check('aes padded length', strlen($ct), 32);
$cbc = openssl_encrypt('Single block msg', 'AES-128-CBC', hex2bin('06a9214036b8a15b512e03d534120006'), OPENSSL_RAW_DATA, hex2bin('3dafba429d9eb430b422da802c9fac41'));
check('aes rfc3602', bin2hex(substr($cbc, 0, 16)), 'e353779c1079aeb82708942dbe77181a');

// frames
$payload1 = hex2bin('7b226964223a312c226d6574686f64223a226765745f737461747573222c22706172616d73223a5b5d7d');
$expected1 = '312e300000002a0000303965f3a200006500303e1446a698dd03df8245c4c0a4bb077624f06b4838d63be7fddb946e68ec87bfb8f641897d2bf479c7df520ca1ffb25872b4663e';
check('frame 1 encode', bin2hex(RoborockProtocol::EncodeFrame('0123456789abcdef', 101, $payload1, 42, 12345, 0x65f3a200)), $expected1);
$decoded = RoborockProtocol::DecodeFrame('0123456789abcdef', hex2bin($expected1));
check('frame 1 payload', $decoded['payload'] ?? null, $payload1);
check('frame 1 seq', $decoded['seq'] ?? null, 42);
check('frame 1 random', $decoded['random'] ?? null, 12345);
check('frame 1 ts', $decoded['timestamp'] ?? null, 0x65f3a200);
check('frame 1 protocol', $decoded['protocol'] ?? null, 101);
check('frame 1 valid', RoborockProtocol::HasValidFrame(hex2bin($expected1)), true);

check('frame 2 prefixed', bin2hex(RoborockProtocol::EncodeFrame('local_key', 101, 'test_payload', 1, 123, 0x65f3a300, true)),
    '00000027312e30000000010000007b65f3a300006500109b8a775a746e2433f2d9088a3496a0deca5abf55');
check('frame 3 prefixed', bin2hex(RoborockProtocol::EncodeFrame('0123456789abcdef', 101,
    hex2bin('7b226964223a322c226d6574686f64223a226170705f7374617274222c22706172616d73223a5b5d7d'), 7, 99, 0x65f3a400, true)),
    '00000047312e30000000070000006365f3a4000065003061f54f987001fb90a1aa770f9f4ea78fd519b9852a4c1344dc0f57160365e1affc1957a204b506ef24c2f44fcab0ff4e2c637c05');

$enc = RoborockProtocol::EncodeFrame('0123456789abcdef', 101, 'test', 9, 200, 0x65f3a500);
check('frame garbage skip', RoborockProtocol::DecodeFrame('0123456789abcdef', hex2bin('deadbeefcafe') . $enc)['payload'] ?? null, 'test');
$broken = $enc;
$broken[strlen($broken) - 1] = chr(ord($broken[strlen($broken) - 1]) ^ 0xff);
$threw = false;
try {
    RoborockProtocol::DecodeFrame('0123456789abcdef', $broken);
} catch (RuntimeException $e) {
    $threw = true;
}
check('frame bad crc throws', $threw, true);
check('frame bad crc invalid', RoborockProtocol::HasValidFrame($broken), false);

// payload survives the Latin-1 <-> UTF-8 round trip Symcon may apply
check('latin1 roundtrip', mb_convert_encoding(mb_convert_encoding($expected1, 'UTF-8', 'ISO-8859-1'), 'ISO-8859-1', 'UTF-8'), $expected1);

// RPC envelope
$req = RoborockProtocol::EncodeRpcRequest(1, 'get_map_v1', [], 5, ['security' => ['endpoint' => 'abc', 'nonce' => '00']]);
check('rpc inner', json_decode($req, true)['dps']['101'], '{"id":1,"method":"get_map_v1","params":[],"security":{"endpoint":"abc","nonce":"00"}}');
$resp = RoborockProtocol::DecodeRpcPayload('{"dps":{"102":"{\"id\":42,\"result\":[\"ok\"]}"},"t":1}');
check('rpc response id', $resp['rpc']['id'], 42);
$push = RoborockProtocol::DecodeRpcPayload('{"dps":{"121":8,"122":97},"t":1}');
check('push state', $push['dps']['121'], 8);
check('push battery', $push['dps']['122'], 97);

// Hawk
$ts = 1712345678;
check('hawk form', RoborockProtocol::HawkMac('user-anon', 'session-anon', 'contract-hawk-secret', '/user/app/info', $ts, 'contract-0', [],
    ['channelToken' => 'anon-app-token-0001', 'lang' => 'en', 'locale' => 'en-US', 'osType' => 'IOS', 'pushChannel' => 'APNS']),
    'pKZxsTCABg6kF0sEiodrNPow4QPejIDollJu2PBIpAc=');
check('hawk inbox', RoborockProtocol::HawkMac('user-anon', 'session-anon', 'contract-hawk-secret', '/user/inbox/latest', $ts, 'contract-1'),
    'MoX7siZAJBmLK6wK7p5idlA2LITGFZaaW8BlmRdlQlo=');
check('hawk query', RoborockProtocol::HawkMac('user-anon', 'session-anon', 'contract-hawk-secret', '/user/scene/order', $ts, 'contract-3', ['homeId' => '424242']),
    'B5dKZVbK2jjgagNQHizyPA+XyOQ+tlKVqd22yv3KohU=');
check('hawk header', RoborockProtocol::HawkHeader('user-anon', 'session-anon', 'contract-hawk-secret', '/v3/user/homes/424242', $ts, 'contract-2'),
    'Hawk id="user-anon",s="session-anon",ts="1712345678",nonce="contract-2",mac="6etEC/Ty110CGu6cPmBQcA6aZyU8G6KEWOaLImJAn1g="');

// MQTT
check('mqtt creds a', RoborockProtocol::MqttCredentials('1234567890', 'abcdef0123456789abcdef0123456789', 'zzzzzzzzzzzzzzzz'), ['c9cc7cc8', '898bf7dbb1fe7823']);
check('mqtt creds b', RoborockProtocol::MqttCredentials('42', '0123456789abcdef', '0123456789abcdef'), ['f7996f89', '99dc9b40748c5354']);
check('mqtt creds c', RoborockProtocol::MqttCredentials('user-id', 'session-secret', 'some-key-value'), ['4d905a77', 'bdcdeaa264143c7c']);
check('broker url', RoborockProtocol::ParseBrokerUrl('ssl://broker.local:8881'), ['host' => 'broker.local', 'port' => 8881, 'tls' => true]);
check('topic', RoborockProtocol::RequestTopic('42', 'c9cc7cc8', 'ABCDEF1234'), 'rr/m/i/42/c9cc7cc8/ABCDEF1234');

// map reply: build one the way the robot does and decode it
$nonce = random_bytes(16);
$endpoint = RoborockProtocol::MapEndpoint('some-rriot-k');
$map = 'rr' . random_bytes(100);
$body = openssl_encrypt(gzencode($map), 'AES-128-CBC', $nonce, OPENSSL_RAW_DATA, str_repeat("\0", 16));
$plain = str_pad($endpoint, 8, "\0") . str_repeat("\0", 8) . pack('v', 4711) . str_repeat("\0", 6) . $body;
$m = RoborockProtocol::DecodeMapPayload($plain, $endpoint, $nonce);
check('map request id', $m['requestId'] ?? null, 4711);
check('map data', $m['data'] ?? null, $map);

echo "$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
