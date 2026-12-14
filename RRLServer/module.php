<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/RoborockProtocol.php';

/**
 * Roborock Local Server: the account connection to a local_roborock_server.
 *
 * Chain:  [vacuum instances] -> Roborock Local Server (this splitter) -> MQTT Client -> Client Socket (TLS)
 *
 * - HTTPS: logs in with email + PIN, reads the home (devices with duid and localKey).
 * - MQTT:  configures its MQTT Client / Client Socket parents with the derived credentials, publishes
 *          encrypted "1.0" frames to rr/m/i/{u}/{user}/{duid}, receives replies on rr/m/o/{u}/{user}/{duid}.
 *
 * Version 0.1 is the transport test: it finds out how Symcon's MQTT Client carries the binary payloads
 * (UTF-8 encoded bytes or hex) and whether replies and maps arrive intact. There are no child modules yet.
 */
class RoborockLocalServer extends IPSModule
{
    private const MQTT_CLIENT = '{F7A0DD2E-7684-95C0-64C2-D2A9DC47577B}';
    private const MQTT_TX = '{043EA491-0325-4ADD-8FC2-A30C8EEB4D3F}';
    private const CLIENT_SOCKET = '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}';

    // PayloadEncoding property
    private const ENC_AUTO = 0;
    private const ENC_UTF8 = 1;
    private const ENC_HEX = 2;
    private const ENC_NAMES = [self::ENC_UTF8 => 'utf8', self::ENC_HEX => 'hex'];

    private const REPLY_TIMEOUT_MS = 10000;

    public function Create()
    {
        //Never delete this line!
        parent::Create();

        $this->ConnectParent(self::MQTT_CLIENT);

        $this->RegisterPropertyString('ServerURL', '');
        $this->RegisterPropertyString('Email', '');
        $this->RegisterPropertyString('PIN', '');
        $this->RegisterPropertyBoolean('VerifyTLS', true);
        $this->RegisterPropertyInteger('PayloadEncoding', self::ENC_AUTO);

        // login response (uid, token, rruid, rriot) and the fingerprint of the settings it was made with
        $this->RegisterAttributeString('UserData', '');
        $this->RegisterAttributeString('LoginFingerprint', '');
        // duid => {name, localKey, model, online}
        $this->RegisterAttributeString('Devices', '{}');
        // payload encoding seen on received frames: '', 'utf8' or 'hex'
        $this->RegisterAttributeString('DetectedEncoding', '');

        $this->RegisterMessage(0, IPS_KERNELSTARTED);
    }

    public function ApplyChanges()
    {
        //Never delete this line!
        parent::ApplyChanges();

        if (!$this->IsConfigured()) {
            $this->SetReceiveDataFilter('.*NOTHING-CONFIGURED.*');
            $this->SetStatus(104);
            return;
        }
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }

        // logging in issues a new session on the server each time, so only do it when the settings changed
        try {
            if ($this->ReadAttributeString('UserData') === '' || $this->ReadAttributeString('LoginFingerprint') !== $this->Fingerprint()) {
                $this->DoLogin();
            } else {
                $this->ConfigureParents();
            }
            $this->UpdateFilter();
            $this->SetStatus(102);
        } catch (Throwable $e) {
            $this->SendDebug('ApplyChanges', $e->getMessage(), 0);
            $this->SetStatus(201);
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
        $options = [];
        foreach ($this->GetDevices() as $duid => $device) {
            $options[] = ['caption' => sprintf('%s (%s, %s)', $device['name'], $device['model'], $duid), 'value' => $duid];
        }
        if (count($options) === 0) {
            $options[] = ['caption' => $this->Translate('(log in first)'), 'value' => ''];
        }
        $detected = $this->ReadAttributeString('DetectedEncoding');
        $diagnostics = sprintf(
            $this->Translate('Received MQTT messages: %d. Payload encoding seen on received frames: %s.'),
            (int) $this->GetBuffer('RxCount'),
            $detected === '' ? $this->Translate('none yet') : $detected
        );
        $this->PatchForm($form['actions'], $options, $diagnostics);
        return json_encode($form);
    }

    // ================================================================ public functions (RRL_*)

    /** Logs in again, fetches the devices and configures the MQTT parents. */
    public function Login(): string
    {
        try {
            $this->DoLogin();
            $this->UpdateFilter();
            $this->SetStatus(102);
        } catch (Throwable $e) {
            $this->SetStatus(201);
            return $this->Translate('Login failed') . ': ' . $e->getMessage();
        }
        $lines = [$this->Translate('Logged in.'), ''];
        foreach ($this->GetDevices() as $duid => $device) {
            $lines[] = sprintf('%s: %s, %s, %s', $duid, $device['name'], $device['model'], $device['online'] ? 'online' : 'offline');
        }
        $lines[] = '';
        $lines[] = $this->ParentReport();
        return implode("\n", $lines);
    }

    /** Re-reads the devices of the home with the current session. */
    public function UpdateDevices(): string
    {
        try {
            $this->FetchDevices();
        } catch (Throwable $e) {
            return $e->getMessage();
        }
        return sprintf($this->Translate('%d devices.'), count($this->GetDevices()));
    }

    /** The configuration of the MQTT Client and Client Socket, to check property names and values. */
    public function ShowParentConfiguration(): string
    {
        return $this->ParentReport();
    }

    /**
     * Transport test: sends get_status once with the payload as UTF-8 encoded bytes and once as hex,
     * and reports which of them the robot answered.
     */
    public function TestStatus(string $Duid): string
    {
        $lines = [];
        foreach ([self::ENC_UTF8, self::ENC_HEX] as $encoding) {
            $name = self::ENC_NAMES[$encoding];
            try {
                $start = microtime(true);
                $id = $this->SendRpc($Duid, 'get_status', [], [], $encoding);
                $reply = $this->WaitForReply($id, 6000);
                if ($reply === null) {
                    $lines[] = sprintf('%s: %s', $name, $this->Translate('no reply within 6 s'));
                } else {
                    $lines[] = sprintf('%s: %s %d ms: %s', $name, $this->Translate('reply after'), (int) ((microtime(true) - $start) * 1000), json_encode($reply['result'] ?? $reply['error'] ?? $reply));
                }
            } catch (Throwable $e) {
                $lines[] = sprintf('%s: %s', $name, $e->getMessage());
            }
        }
        $detected = $this->ReadAttributeString('DetectedEncoding');
        $lines[] = '';
        $lines[] = $this->Translate('Payload encoding seen on received frames') . ': ' . ($detected === '' ? $this->Translate('none yet') : $detected);
        $lines[] = $this->Translate('Received MQTT messages') . ': ' . (int) $this->GetBuffer('RxCount');
        return implode("\n", $lines);
    }

    /** Sends one command and returns the robot's answer (result or error) as JSON. */
    public function SendCommand(string $Duid, string $Method, string $Params): string
    {
        $params = $Params === '' ? [] : json_decode($Params, true);
        if ($Params !== '' && json_last_error() !== JSON_ERROR_NONE) {
            return $this->Translate('Params are not valid JSON') . ': ' . json_last_error_msg();
        }
        try {
            $id = $this->SendRpc($Duid, $Method, $params);
            $reply = $this->WaitForReply($id, self::REPLY_TIMEOUT_MS);
        } catch (Throwable $e) {
            return $e->getMessage();
        }
        if ($reply === null) {
            return $this->Translate('No reply within 10 s');
        }
        return json_encode(isset($reply['error']) ? ['error' => $reply['error']] : ($reply['result'] ?? null), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    /** Transport test for large binary replies: requests the map and reports what arrived. */
    public function TestMap(string $Duid): string
    {
        $user = $this->GetUserData();
        if ($user === null) {
            return $this->Translate('Not logged in');
        }
        $endpoint = RoborockProtocol::MapEndpoint((string) $user['rriot']['k']);
        $nonce = random_bytes(16);
        try {
            $id = $this->NewRequestId();
            $this->SetBuffer('MapRequest', json_encode(['id' => $id, 'endpoint' => $endpoint, 'nonce' => bin2hex($nonce)]));
            $start = microtime(true);
            $this->SendRpc($Duid, 'get_map_v1', [], ['security' => ['endpoint' => $endpoint, 'nonce' => bin2hex($nonce)]], null, $id);
        } catch (Throwable $e) {
            return $e->getMessage();
        }
        $result = $this->WaitForBuffer('Map' . $id, 15000);
        if ($result === null) {
            $reply = $this->ReadReply($id);
            return $reply !== null
                ? $this->Translate('No map, but an RPC reply') . ': ' . json_encode($reply)
                : $this->Translate('No map within 15 s');
        }
        $info = json_decode($result, true);
        return sprintf(
            "%s %d ms\n%s: %d bytes\n%s: %d bytes, %s %s\n%s: %s",
            $this->Translate('Map after'),
            (int) ((microtime(true) - $start) * 1000),
            $this->Translate('Encrypted payload'),
            $info['payloadSize'],
            $this->Translate('Map'),
            $info['size'],
            $this->Translate('starts with'),
            $info['magic'],
            $this->Translate('First 32 bytes'),
            $info['head']
        );
    }

    // ================================================================ data flow

    public function ReceiveData($JSONString)
    {
        $data = json_decode($JSONString, true);
        if (!is_array($data) || !isset($data['Topic'])) {
            return '';
        }
        $this->SetBuffer('RxCount', (string) ((int) $this->GetBuffer('RxCount') + 1));
        $topic = (string) $data['Topic'];
        $raw = (string) ($data['Payload'] ?? '');

        if (strpos($topic, 'rr/m/o/') !== 0) {
            return '';
        }
        $duid = substr($topic, strrpos($topic, '/') + 1);
        $device = $this->GetDevices()[$duid] ?? null;
        if ($device === null) {
            $this->SendDebug('<- ' . $duid, 'unknown device, ' . strlen($raw) . ' chars', 0);
            return '';
        }

        [$binary, $encoding] = $this->DetectPayload($raw);
        if ($binary === null) {
            $this->SendDebug('<- ' . $duid, 'no valid frame in payload (' . strlen($raw) . ' chars): ' . bin2hex(substr($raw, 0, 48)), 0);
            return '';
        }
        if ($this->ReadAttributeString('DetectedEncoding') !== $encoding) {
            $this->WriteAttributeString('DetectedEncoding', $encoding);
            $this->SendDebug('Payload encoding', 'received frames are ' . $encoding . ' encoded', 0);
        }

        try {
            $frame = RoborockProtocol::DecodeFrame($device['localKey'], $binary);
        } catch (Throwable $e) {
            $this->SendDebug('<- ' . $duid, 'decode failed: ' . $e->getMessage(), 0);
            return '';
        }
        if ($frame === null) {
            return '';
        }

        if ($frame['protocol'] === RoborockProtocol::MAP_RESPONSE) {
            $this->HandleMap($duid, $frame['payload']);
            return '';
        }

        $this->SendDebug('<- ' . $duid . ' [' . $frame['protocol'] . ']', $frame['payload'], 0);
        try {
            $decoded = RoborockProtocol::DecodeRpcPayload($frame['payload']);
        } catch (Throwable $e) {
            return '';
        }
        $rpc = $decoded['rpc'];
        if ($rpc !== null && isset($rpc['id'])) {
            if (($rpc['result'] ?? null) === ['retry']) {
                // provisional; the real answer follows with the same id
                return '';
            }
            $this->SetBuffer('Reply' . $rpc['id'], json_encode($rpc));
        }
        if (count($decoded['dps']) > 0) {
            $this->SendDebug('<- ' . $duid . ' push', json_encode($decoded['dps']), 0);
        }
        return '';
    }

    // ================================================================ login and devices

    private function DoLogin(): void
    {
        $response = $this->Http('POST', '/api/v5/auth/email/login/code', [
            'email' => $this->ReadPropertyString('Email'),
            'code'  => $this->ReadPropertyString('PIN'),
        ]);
        $user = $response['data'] ?? null;
        foreach (['u', 's', 'h', 'k'] as $key) {
            if (!isset($user['rriot'][$key])) {
                throw new RuntimeException('Login response has no rriot.' . $key);
            }
        }
        if (!isset($user['token'], $user['rriot']['r']['m'])) {
            throw new RuntimeException('Login response has no token or MQTT URL');
        }
        $this->WriteAttributeString('UserData', json_encode($user));
        $this->WriteAttributeString('LoginFingerprint', $this->Fingerprint());
        $this->SendDebug('Login', 'ok, MQTT ' . $user['rriot']['r']['m'] . ', u=' . $user['rriot']['u'], 0);

        $this->FetchDevices();
        $this->ConfigureParents();
    }

    private function FetchDevices(): void
    {
        $user = $this->GetUserData();
        if ($user === null) {
            throw new RuntimeException('Not logged in');
        }
        $detail = $this->Http('GET', '/api/v1/getHomeDetail', null, ['Authorization: ' . $user['token']]);
        $homeId = $detail['data']['rrHomeId'] ?? $detail['data']['id'] ?? $detail['data']['homeId'] ?? null;
        if ($homeId === null) {
            throw new RuntimeException('getHomeDetail returned no home id');
        }

        $path = '/v3/user/homes/' . $homeId;
        $home = $this->Http('GET', $path, null, [$this->HawkAuthorization($user, $path)])['data'] ?? [];

        $models = [];
        foreach ($home['products'] ?? [] as $product) {
            $models[$product['id'] ?? ''] = $product['model'] ?? '';
        }
        $devices = [];
        foreach (array_merge($home['devices'] ?? [], $home['receivedDevices'] ?? []) as $device) {
            if (!isset($device['duid'], $device['localKey'])) {
                continue;
            }
            $devices[$device['duid']] = [
                'name'     => (string) ($device['name'] ?? $device['duid']),
                'localKey' => (string) $device['localKey'],
                'model'    => (string) ($models[$device['productId'] ?? ''] ?? ''),
                'online'   => (bool) ($device['online'] ?? false),
                'pv'       => (string) ($device['pv'] ?? ''),
            ];
        }
        $this->WriteAttributeString('Devices', json_encode($devices));
        $this->SendDebug('Devices', implode(', ', array_map(static fn ($d, $k) => $k . ' ' . $d['model'] . ' pv=' . $d['pv'], $devices, array_keys($devices))), 0);
    }

    private function HawkAuthorization(array $user, string $path, array $query = []): string
    {
        $rriot = $user['rriot'];
        return 'Authorization: ' . RoborockProtocol::HawkHeader($rriot['u'], $rriot['s'], $rriot['h'], $path, time(), bin2hex(random_bytes(8)), $query);
    }

    /** JSON request against the server; throws unless HTTP 2xx and {"code":200}. */
    private function Http(string $method, string $path, ?array $jsonBody = null, array $headers = []): array
    {
        $url = rtrim($this->ReadPropertyString('ServerURL'), '/') . $path;
        $headers[] = 'Accept: application/json';
        $ch = curl_init($url);
        $options = [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_SSL_VERIFYPEER => $this->ReadPropertyBoolean('VerifyTLS'),
            CURLOPT_SSL_VERIFYHOST => $this->ReadPropertyBoolean('VerifyTLS') ? 2 : 0,
        ];
        if ($jsonBody !== null) {
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_POSTFIELDS] = json_encode($jsonBody);
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $options);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($body === false) {
            throw new RuntimeException($method . ' ' . $path . ': ' . $error);
        }
        $this->SendDebug('HTTP ' . $method . ' ' . $path, $status . ' ' . $this->MaskSecrets((string) $body), 0);
        $json = json_decode((string) $body, true);
        if ($status < 200 || $status >= 300 || !is_array($json) || ($json['code'] ?? null) !== 200) {
            $reason = is_array($json) ? (($json['msg'] ?? '') . ' ' . json_encode($json['data'] ?? null)) : substr((string) $body, 0, 200);
            throw new RuntimeException(sprintf('%s %s: HTTP %d %s', $method, $path, $status, $reason));
        }
        return $json;
    }

    // ================================================================ MQTT parents

    /** Writes the broker address and the derived credentials into the MQTT Client and its Client Socket. */
    private function ConfigureParents(): array
    {
        $user = $this->GetUserData();
        if ($user === null) {
            throw new RuntimeException('Not logged in');
        }
        $broker = RoborockProtocol::ParseBrokerUrl($user['rriot']['r']['m']);
        [$mqttUser, $mqttPassword] = RoborockProtocol::MqttCredentials($user['rriot']['u'], $user['rriot']['s'], $user['rriot']['k']);

        $report = [];
        $mqttId = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if ($mqttId === 0) {
            throw new RuntimeException('No MQTT Client parent');
        }
        $report['MQTT Client'] = $this->SetProperties($mqttId, [
            'ClientID' => 'symcon-rrl-' . $this->InstanceID,
            'UserName' => $mqttUser,
            'Password' => $mqttPassword,
        ]);

        $socketId = IPS_GetInstance($mqttId)['ConnectionID'];
        if ($socketId === 0) {
            $socketId = IPS_CreateInstance(self::CLIENT_SOCKET);
            IPS_SetName($socketId, 'Roborock Local MQTT Socket');
            IPS_ConnectInstance($mqttId, $socketId);
        }
        $report['Client Socket'] = $this->SetProperties($socketId, [
            'Host'       => $broker['host'],
            'Port'       => $broker['port'],
            'UseSSL'     => $broker['tls'],
            'VerifyPeer' => $this->ReadPropertyBoolean('VerifyTLS'),
            'VerifyHost' => $this->ReadPropertyBoolean('VerifyTLS'),
            'Open'       => true,
        ]);
        $this->SendDebug('ConfigureParents', json_encode($report), 0);
        return $report;
    }

    /**
     * Sets the properties that exist on the instance and applies them if something changed.
     * Property names of the MQTT Client and Client Socket are not documented; missing ones are reported.
     *
     * @return array name => 'set' | 'unchanged' | 'missing'
     */
    private function SetProperties(int $instanceId, array $wanted): array
    {
        $current = json_decode(IPS_GetConfiguration($instanceId), true);
        $result = [];
        $changed = false;
        foreach ($wanted as $name => $value) {
            if (!array_key_exists($name, $current)) {
                $result[$name] = 'missing';
                continue;
            }
            if ($current[$name] === $value) {
                $result[$name] = 'unchanged';
                continue;
            }
            IPS_SetProperty($instanceId, $name, $value);
            $result[$name] = 'set';
            $changed = true;
        }
        if ($changed) {
            IPS_ApplyChanges($instanceId);
        }
        return $result;
    }

    private function ParentReport(): string
    {
        $lines = [];
        $id = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        $depth = 0;
        while ($id > 0 && $depth++ < 3) {
            $instance = IPS_GetInstance($id);
            $config = json_decode(IPS_GetConfiguration($id), true) ?: [];
            if (isset($config['Password']) && $config['Password'] !== '') {
                $config['Password'] = '***';
            }
            $lines[] = sprintf('%s (#%d, %s, status %d)', IPS_GetName($id), $id, $instance['ModuleInfo']['ModuleName'], $instance['InstanceStatus']);
            $lines[] = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            $id = $instance['ConnectionID'];
        }
        return count($lines) > 0 ? implode("\n", $lines) : $this->Translate('No parent instance');
    }

    private function UpdateFilter(): void
    {
        $user = $this->GetUserData();
        // only the response topics of this session: rr/m/o/{u}/...
        $this->SetReceiveDataFilter($user === null ? '.*NOTHING-CONFIGURED.*' : '.*' . preg_quote((string) $user['rriot']['u'], '/') . '.*');
    }

    // ================================================================ RPC

    /** Encrypts and publishes one request; returns its id. */
    private function SendRpc(string $duid, string $method, $params, array $extraInner = [], ?int $encoding = null, ?int $id = null): int
    {
        $user = $this->GetUserData();
        if ($user === null) {
            throw new RuntimeException($this->Translate('Not logged in'));
        }
        $device = $this->GetDevices()[$duid] ?? null;
        if ($device === null) {
            throw new RuntimeException($this->Translate('Unknown device') . ': ' . $duid);
        }
        if (!$this->HasActiveParent()) {
            throw new RuntimeException($this->Translate('MQTT Client is not connected'));
        }
        $id ??= $this->NewRequestId();
        $ts = time();
        $plain = RoborockProtocol::EncodeRpcRequest($id, $method, $params, $ts, $extraInner);
        $frame = RoborockProtocol::EncodeFrame($device['localKey'], RoborockProtocol::RPC_REQUEST, $plain, random_int(100000, 999999), random_int(10000, 99999), $ts);

        $encoding ??= $this->TxEncoding();
        [$mqttUser] = RoborockProtocol::MqttCredentials($user['rriot']['u'], $user['rriot']['s'], $user['rriot']['k']);
        $topic = RoborockProtocol::RequestTopic($user['rriot']['u'], $mqttUser, $duid);
        $this->SendDebug('-> ' . $duid . ' [' . self::ENC_NAMES[$encoding] . ']', $plain, 0);
        $this->SendDataToParent(json_encode([
            'DataID'           => self::MQTT_TX,
            'PacketType'       => 3,
            'QualityOfService' => 0,
            'Retain'           => false,
            'Topic'            => $topic,
            'Payload'          => $encoding === self::ENC_HEX ? bin2hex($frame) : mb_convert_encoding($frame, 'UTF-8', 'ISO-8859-1'),
        ], JSON_UNESCAPED_SLASHES));
        return $id;
    }

    private function NewRequestId(): int
    {
        return random_int(10000, 32767);
    }

    private function TxEncoding(): int
    {
        $mode = $this->ReadPropertyInteger('PayloadEncoding');
        if ($mode !== self::ENC_AUTO) {
            return $mode;
        }
        return $this->ReadAttributeString('DetectedEncoding') === 'hex' ? self::ENC_HEX : self::ENC_UTF8;
    }

    private function WaitForReply(int $id, int $timeoutMs): ?array
    {
        $raw = $this->WaitForBuffer('Reply' . $id, $timeoutMs);
        return $raw === null ? null : json_decode($raw, true);
    }

    private function ReadReply(int $id): ?array
    {
        $raw = $this->GetBuffer('Reply' . $id);
        $this->SetBuffer('Reply' . $id, '');
        return $raw === '' ? null : json_decode($raw, true);
    }

    /** Waits for ReceiveData (another thread) to fill a buffer; empties it again. */
    private function WaitForBuffer(string $name, int $timeoutMs): ?string
    {
        $deadline = microtime(true) + $timeoutMs / 1000;
        do {
            $value = $this->GetBuffer($name);
            if ($value !== '') {
                $this->SetBuffer($name, '');
                return $value;
            }
            IPS_Sleep(50);
        } while (microtime(true) < $deadline);
        return null;
    }

    /** The binary frame from the MQTT payload and how it was encoded, or [null, ''] if no valid frame is found. */
    private function DetectPayload(string $payload): array
    {
        $candidates = [];
        if ($payload !== '' && strlen($payload) % 2 === 0 && ctype_xdigit($payload)) {
            $candidates['hex'] = hex2bin($payload);
        }
        $candidates['utf8'] = mb_convert_encoding($payload, 'ISO-8859-1', 'UTF-8');
        $candidates['raw'] = $payload;
        foreach ($candidates as $encoding => $binary) {
            if ($binary !== false && RoborockProtocol::HasValidFrame($binary)) {
                return [$binary, $encoding];
            }
        }
        return [null, ''];
    }

    private function HandleMap(string $duid, string $payload): void
    {
        $request = json_decode($this->GetBuffer('MapRequest'), true);
        if (!is_array($request)) {
            $this->SendDebug('<- ' . $duid . ' map', 'unrequested map, ' . strlen($payload) . ' bytes', 0);
            return;
        }
        try {
            $map = RoborockProtocol::DecodeMapPayload($payload, $request['endpoint'], hex2bin($request['nonce']));
        } catch (Throwable $e) {
            $this->SendDebug('<- ' . $duid . ' map', 'decode failed: ' . $e->getMessage(), 0);
            return;
        }
        if ($map === null) {
            $this->SendDebug('<- ' . $duid . ' map', 'for another endpoint', 0);
            return;
        }
        $this->SendDebug('<- ' . $duid . ' map', sprintf('request %d, %d bytes', $map['requestId'], strlen($map['data'])), 0);
        $this->SetBuffer('MapRequest', '');
        $this->SetBuffer('Map' . $request['id'], json_encode([
            'payloadSize' => strlen($payload),
            'size'        => strlen($map['data']),
            'magic'       => bin2hex(substr($map['data'], 0, 2)) . ' (' . preg_replace('/[^\x20-\x7e]/', '.', substr($map['data'], 0, 2)) . ')',
            'head'        => bin2hex(substr($map['data'], 0, 32)),
        ]));
    }

    // ================================================================ helpers

    private function IsConfigured(): bool
    {
        return $this->ReadPropertyString('ServerURL') !== '' && $this->ReadPropertyString('Email') !== '' && $this->ReadPropertyString('PIN') !== '';
    }

    private function Fingerprint(): string
    {
        return md5($this->ReadPropertyString('ServerURL') . "\n" . $this->ReadPropertyString('Email') . "\n" . $this->ReadPropertyString('PIN'));
    }

    private function GetUserData(): ?array
    {
        $user = json_decode($this->ReadAttributeString('UserData'), true);
        return is_array($user) ? $user : null;
    }

    private function GetDevices(): array
    {
        $devices = json_decode($this->ReadAttributeString('Devices'), true);
        return is_array($devices) ? $devices : [];
    }

    private function MaskSecrets(string $body): string
    {
        return preg_replace('/"(token|localKey|[ushk])":"[^"]*"/', '"$1":"***"', $body);
    }

    private function PatchForm(array &$elements, array $options, string $diagnostics): void
    {
        foreach ($elements as &$element) {
            if (($element['name'] ?? '') === 'TestDevice') {
                $element['options'] = $options;
                $element['value'] = $options[0]['value'];
            }
            if (($element['name'] ?? '') === 'Diagnostics') {
                $element['caption'] = $diagnostics;
            }
            if (isset($element['items'])) {
                $this->PatchForm($element['items'], $options, $diagnostics);
            }
        }
    }
}
