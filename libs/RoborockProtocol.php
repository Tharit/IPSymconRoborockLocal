<?php

declare(strict_types=1);

/**
 * Roborock protocol helpers for local_roborock_server, free of Symcon functions so tests/ can run them.
 *
 * Ported from LocalRock-Web (server/protocol/*.ts) and checked against its test vectors (tests/ProtocolTest.php).
 * Only frame version "1.0" is implemented, as in LocalRock and LocalRock-Web.
 */
class RoborockProtocol
{
    public const RPC_REQUEST = 101;
    public const RPC_RESPONSE = 102;
    public const MAP_RESPONSE = 301;

    public const SALT = 'TXdfu$jyZ#TZHsg4';

    private const HEADER_LEN = 19; // "1.0" + seq u32 + random u32 + timestamp u32 + protocol u16 + length u16

    // ---------------------------------------------------------------- frame

    /** The 8 hex digits of the timestamp, reordered as the firmware expects. */
    public static function EncodeTimestamp(int $timestamp): string
    {
        $hex = sprintf('%08x', $timestamp & 0xFFFFFFFF);
        $out = '';
        foreach ([5, 6, 3, 7, 1, 2, 0, 4] as $i) {
            $out .= $hex[$i];
        }
        return $out;
    }

    /** AES-128 key for one frame (binary, 16 bytes). */
    public static function DeriveToken(string $localKey, int $timestamp): string
    {
        return md5(self::EncodeTimestamp($timestamp) . $localKey . self::SALT, true);
    }

    public static function AesEcbEncrypt(string $plain, string $key): string
    {
        $out = openssl_encrypt($plain, 'AES-128-ECB', $key, OPENSSL_RAW_DATA);
        if ($out === false) {
            throw new RuntimeException('AES-ECB encryption failed');
        }
        return $out;
    }

    public static function AesEcbDecrypt(string $cipher, string $key): string
    {
        $out = openssl_decrypt($cipher, 'AES-128-ECB', $key, OPENSSL_RAW_DATA);
        if ($out === false) {
            throw new RuntimeException('AES-ECB decryption failed (wrong local key?)');
        }
        return $out;
    }

    public static function AesCbcDecrypt(string $cipher, string $key, string $iv): string
    {
        $out = openssl_decrypt($cipher, 'AES-128-CBC', $key, OPENSSL_RAW_DATA, $iv);
        if ($out === false) {
            throw new RuntimeException('AES-CBC decryption failed');
        }
        return $out;
    }

    /** One "1.0" frame as sent over MQTT (no length prefix unless $prefixed, which the TCP transport uses). */
    public static function EncodeFrame(string $localKey, int $protocol, string $payload, int $seq, int $random, int $timestamp, bool $prefixed = false): string
    {
        $encrypted = $payload === '' ? '' : self::AesEcbEncrypt($payload, self::DeriveToken($localKey, $timestamp));
        if (strlen($encrypted) > 0xFFFF) {
            throw new RuntimeException('Payload too large for one frame');
        }
        $body = '1.0' . pack('NNNnn', $seq & 0xFFFFFFFF, $random & 0xFFFFFFFF, $timestamp & 0xFFFFFFFF, $protocol & 0xFFFF, strlen($encrypted)) . $encrypted;
        $frame = $body . pack('N', crc32($body));
        return $prefixed ? pack('N', strlen($frame)) . $frame : $frame;
    }

    /**
     * Finds and decodes one "1.0" frame in $data (leading bytes are skipped).
     * Returns null when no complete frame is present; throws on CRC or decryption errors.
     *
     * @return array{protocol:int, payload:string, seq:int, random:int, timestamp:int}|null
     */
    public static function DecodeFrame(string $localKey, string $data): ?array
    {
        $start = strpos($data, '1.0');
        if ($start === false || strlen($data) - $start < self::HEADER_LEN) {
            return null;
        }
        $h = unpack('Nseq/Nrandom/Ntimestamp/nprotocol/nlength', $data, $start + 3);
        $bodyLen = self::HEADER_LEN + $h['length'];
        if (strlen($data) - $start < $bodyLen + 4) {
            return null;
        }
        $body = substr($data, $start, $bodyLen);
        $crc = unpack('N', $data, $start + $bodyLen)[1];
        if ($crc !== crc32($body)) {
            throw new RuntimeException('CRC32 mismatch');
        }
        $cipher = substr($body, self::HEADER_LEN);
        $payload = $cipher === '' ? '' : self::AesEcbDecrypt($cipher, self::DeriveToken($localKey, $h['timestamp']));
        return [
            'protocol'  => $h['protocol'],
            'payload'   => $payload,
            'seq'       => $h['seq'],
            'random'    => $h['random'],
            'timestamp' => $h['timestamp'],
        ];
    }

    /** True when $data contains a complete "1.0" frame whose CRC matches; no key needed. */
    public static function HasValidFrame(string $data): bool
    {
        $start = strpos($data, '1.0');
        if ($start === false || strlen($data) - $start < self::HEADER_LEN + 4) {
            return false;
        }
        $len = unpack('n', $data, $start + 17)[1];
        $bodyLen = self::HEADER_LEN + $len;
        if (strlen($data) - $start < $bodyLen + 4) {
            return false;
        }
        return unpack('N', $data, $start + $bodyLen)[1] === crc32(substr($data, $start, $bodyLen));
    }

    // ---------------------------------------------------------------- RPC envelope

    /** {"dps":{"101":"{\"id\":..,\"method\":..,\"params\":..}"},"t":..} */
    public static function EncodeRpcRequest(int $id, string $method, $params, int $timestamp, array $extraInner = []): string
    {
        $inner = array_merge(['id' => $id, 'method' => $method, 'params' => $params], $extraInner);
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
        return json_encode(['dps' => ['101' => json_encode($inner, $flags)], 't' => $timestamp], $flags);
    }

    /**
     * Decodes the plaintext of a 102 frame or an unsolicited push.
     *
     * @return array{rpc: ?array, dps: array} rpc = inner {id,result,error} of dps 102, dps = all other dps values
     */
    public static function DecodeRpcPayload(string $payload): array
    {
        $outer = json_decode($payload, true);
        if (!is_array($outer) || !isset($outer['dps']) || !is_array($outer['dps'])) {
            throw new RuntimeException('Payload has no dps object');
        }
        $rpc = null;
        $dps = [];
        foreach ($outer['dps'] as $key => $value) {
            if ((string) $key === '102' && is_string($value)) {
                $inner = json_decode($value, true);
                $rpc = is_array($inner) ? $inner : null;
            } else {
                $dps[(string) $key] = $value;
            }
        }
        return ['rpc' => $rpc, 'dps' => $dps];
    }

    // ---------------------------------------------------------------- map (protocol 301)

    /** endpoint = base64(md5(rriot.k)[8..14]) */
    public static function MapEndpoint(string $rriotK): string
    {
        return base64_encode(substr(md5($rriotK, true), 8, 6));
    }

    /**
     * Decodes the plaintext of a 301 frame. Returns null when it is meant for another endpoint.
     *
     * @return array{requestId:int, data:string}|null data = gunzipped map
     */
    public static function DecodeMapPayload(string $payload, string $endpoint, string $nonce): ?array
    {
        if (strlen($payload) < 24) {
            throw new RuntimeException('Map payload too short: ' . strlen($payload));
        }
        if (strpos(substr($payload, 0, 8), $endpoint) !== 0) {
            return null;
        }
        $requestId = ord($payload[16]) | (ord($payload[17]) << 8);
        $gz = self::AesCbcDecrypt(substr($payload, 24), $nonce, str_repeat("\0", 16));
        $data = @gzdecode($gz);
        if ($data === false) {
            throw new RuntimeException('Map payload is not gzip');
        }
        return ['requestId' => $requestId, 'data' => $data];
    }

    // ---------------------------------------------------------------- HTTPS auth

    /** Keys sorted, unencoded k=v joined with '&'. */
    public static function HawkParamString(array $params): string
    {
        ksort($params, SORT_STRING);
        $parts = [];
        foreach ($params as $k => $v) {
            $parts[] = $k . '=' . $v;
        }
        return implode('&', $parts);
    }

    /** base64(HMAC-SHA256(h, "u:s:nonce:ts:md5(path):md5(query)|'':md5(form)|''")) */
    public static function HawkMac(string $id, string $session, string $key, string $path, int $ts, string $nonce, array $query = [], ?array $form = null): string
    {
        $queryHash = count($query) === 0 ? '' : md5(self::HawkParamString($query));
        $formHash = $form === null ? '' : md5(self::HawkParamString($form));
        $prestr = implode(':', [$id, $session, $nonce, (string) $ts, md5($path), $queryHash, $formHash]);
        return base64_encode(hash_hmac('sha256', $prestr, $key, true));
    }

    public static function HawkHeader(string $id, string $session, string $key, string $path, int $ts, string $nonce, array $query = [], ?array $form = null): string
    {
        $mac = self::HawkMac($id, $session, $key, $path, $ts, $nonce, $query, $form);
        return sprintf('Hawk id="%s",s="%s",ts="%d",nonce="%s",mac="%s"', $id, $session, $ts, $nonce, $mac);
    }

    // ---------------------------------------------------------------- MQTT

    /** @return array{0:string,1:string} [username, password] from rriot u/s/k */
    public static function MqttCredentials(string $u, string $s, string $k): array
    {
        return [substr(md5($u . ':' . $k), 2, 8), substr(md5($s . ':' . $k), 16)];
    }

    /** @return array{host:string, port:int, tls:bool} from rriot.r.m, e.g. ssl://host:8881 */
    public static function ParseBrokerUrl(string $url): array
    {
        if (!preg_match('~^(ssl|tls|mqtts|tcp|mqtt)://([^:/]+):(\d+)/?$~i', trim($url), $m)) {
            throw new RuntimeException('Unexpected MQTT URL: ' . $url);
        }
        return ['host' => $m[2], 'port' => (int) $m[3], 'tls' => in_array(strtolower($m[1]), ['ssl', 'tls', 'mqtts'], true)];
    }

    public static function RequestTopic(string $u, string $mqttUser, string $duid): string
    {
        return 'rr/m/i/' . $u . '/' . $mqttUser . '/' . $duid;
    }

    public static function ResponseTopic(string $u, string $mqttUser, string $duid): string
    {
        return 'rr/m/o/' . $u . '/' . $mqttUser . '/' . $duid;
    }
}
