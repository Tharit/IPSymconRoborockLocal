<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/RoborockProtocol.php';

/**
 * Roborock Local Server: the account connection to a local_roborock_server.
 *
 * Chain:  Roborock Local Vacuum (children) -> Roborock Local Server (this splitter) -> MQTT Client -> Client Socket (TLS)
 *
 * - HTTPS: logs in with email + PIN, reads the home (devices with duid and localKey, room names).
 * - MQTT:  configures its MQTT Client / Client Socket parents with the derived credentials, publishes
 *          encrypted "1.0" frames to rr/m/i/{u}/{user}/{duid}, receives replies on rr/m/o/{u}/{user}/{duid}.
 *          Symcon's MQTT Client carries the binary frames as UTF-8 encoded bytes (verified in 0.1).
 *
 * Children talk to it with ForwardData:
 *   {"Function":"Rpc", "Duid", "Method", "Params", "Timeout"?}  -> {"ok":true,"result":..} | {"ok":false,"error":..}
 *   {"Function":"Map", "Duid"}                                   -> {"ok":true,"map":"<base64 of the gunzipped rr map>"}
 *   {"Function":"Devices"} / {"Function":"Rooms"}               -> the device list / {roomId: name} of the home
 * and receive {"Duid", "Type":"push", "Dps":{...}} for unsolicited status messages.
 */
class RoborockLocalServer extends IPSModule
{
    private const MQTT_CLIENT = '{F7A0DD2E-7684-95C0-64C2-D2A9DC47577B}';
    private const MQTT_TX = '{043EA491-0325-4ADD-8FC2-A30C8EEB4D3F}';
    private const CLIENT_SOCKET = '{3CFF0FD9-E306-41DB-9B5A-9D06D38576C3}';
    private const TO_CHILDREN = '{23AE496E-C7B9-460E-9956-E2B6D4DDE8D6}';

    private const REPLY_TIMEOUT_MS = 10000;
    private const MAP_TIMEOUT_MS = 20000;

    public function Create()
    {
        //Never delete this line!
        parent::Create();

        $this->ConnectParent(self::MQTT_CLIENT);

        $this->RegisterPropertyString('ServerURL', '');
        $this->RegisterPropertyString('Email', '');
        $this->RegisterPropertyString('PIN', '');
        $this->RegisterPropertyBoolean('VerifyTLS', true);

        // login response (uid, token, rruid, rriot) and the fingerprint of the settings it was made with
        $this->RegisterAttributeString('UserData', '');
        $this->RegisterAttributeString('LoginFingerprint', '');
        // duid => {name, localKey, model, online, pv}
        $this->RegisterAttributeString('Devices', '{}');
        // room id (as in get_room_mapping) => name
        $this->RegisterAttributeString('Rooms', '{}');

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
        $this->PatchForm($form['actions'], $options);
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
        return implode("\n", $lines);
    }

    /** Re-reads the devices and rooms of the home with the current session. */
    public function UpdateDevices(): string
    {
        try {
            $this->FetchHome();
        } catch (Throwable $e) {
            return $e->getMessage();
        }
        return sprintf($this->Translate('%d devices.'), count($this->GetDevices()));
    }

    /** The configuration of the MQTT Client and Client Socket. */
    public function ShowParentConfiguration(): string
    {
        return $this->ParentReport();
    }

    /** Sends one command to a device and returns its answer (result or error) as JSON. For testing. */
    public function SendCommand(string $Duid, string $Method, string $Params): string
    {
        $params = $Params === '' ? [] : json_decode($Params, true);
        if ($Params !== '' && json_last_error() !== JSON_ERROR_NONE) {
            return $this->Translate('Params are not valid JSON') . ': ' . json_last_error_msg();
        }
        $reply = $this->Rpc($Duid, $Method, $params, self::REPLY_TIMEOUT_MS);
        return json_encode($reply['ok'] ? $reply['result'] : ['error' => $reply['error']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    // ================================================================ data flow

    /** Requests from the vacuum instances. */
    public function ForwardData($JSONString)
    {
        $data = json_decode($JSONString, true);
        switch ($data['Function'] ?? '') {
            case 'Rpc':
                $timeout = (int) ($data['Timeout'] ?? self::REPLY_TIMEOUT_MS);
                return json_encode($this->Rpc((string) $data['Duid'], (string) $data['Method'], $data['Params'] ?? [], $timeout));
            case 'Map':
                return json_encode($this->RequestMap((string) $data['Duid']));
            case 'Devices':
                $devices = [];
                foreach ($this->GetDevices() as $duid => $device) {
                    unset($device['localKey']);
                    $devices[$duid] = $device;
                }
                return json_encode($devices);
            case 'Rooms':
                // names given in the app after the login land on the server: read them again, at most every 10 s
                if (time() - (int) $this->GetBuffer('HomeFetched') >= 10) {
                    $this->SetBuffer('HomeFetched', (string) time());
                    try {
                        $this->FetchHome();
                    } catch (Throwable $e) {
                        $this->SendDebug('Home', 'room names not refreshed: ' . $e->getMessage(), 0);
                    }
                }
                return $this->ReadAttributeString('Rooms');
        }
        return json_encode(['ok' => false, 'error' => 'unknown function']);
    }

    /** Messages from the MQTT Client. */
    public function ReceiveData($JSONString)
    {
        $data = json_decode($JSONString, true);
        if (!is_array($data) || !isset($data['Topic'])) {
            return '';
        }
        $topic = (string) $data['Topic'];
        if (strpos($topic, 'rr/m/o/') !== 0) {
            return '';
        }
        $duid = substr($topic, strrpos($topic, '/') + 1);
        $device = $this->GetDevices()[$duid] ?? null;
        if ($device === null) {
            return '';
        }

        // Symcon hands the binary payload over as UTF-8 encoded bytes
        $binary = mb_convert_encoding((string) ($data['Payload'] ?? ''), 'ISO-8859-1', 'UTF-8');
        try {
            $frame = RoborockProtocol::DecodeFrame($device['localKey'], $binary);
        } catch (Throwable $e) {
            $this->SendDebug('<- ' . $duid, 'decode failed: ' . $e->getMessage(), 0);
            return '';
        }
        if ($frame === null) {
            $this->SendDebug('<- ' . $duid, 'no frame in ' . strlen($binary) . ' bytes', 0);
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
        if ($rpc !== null && isset($rpc['id']) && ($rpc['result'] ?? null) !== ['retry']
            && $this->GetBuffer('Pending' . $rpc['id']) !== '') {
            // ["retry"] is provisional; the real answer follows with the same id.
            // Only for requests still waiting: a late answer (after a timeout, or get_map_v1's ["ok"] after the map)
            // would otherwise stay behind and be taken as the answer to a later request with the same id.
            $this->SetBuffer('Reply' . $rpc['id'], json_encode($rpc));
        }
        if (count($decoded['dps']) > 0) {
            $this->SendDataToChildren(json_encode([
                'DataID' => self::TO_CHILDREN,
                'Duid'   => $duid,
                'Type'   => 'push',
                'Dps'    => $decoded['dps'],
            ]));
        }
        return '';
    }

    // ================================================================ login and home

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

        $this->FetchHome();
        $this->ConfigureParents();
    }

    private function FetchHome(): void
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
        $rooms = [];
        foreach ($home['rooms'] ?? [] as $room) {
            if (isset($room['id'])) {
                $rooms[(string) $room['id']] = (string) ($room['name'] ?? '');
            }
        }
        $this->WriteAttributeString('Devices', json_encode($devices));
        $this->WriteAttributeString('Rooms', json_encode($rooms, JSON_FORCE_OBJECT));
        $this->SendDebug('Home', sprintf('%d devices, %d rooms', count($devices), count($rooms)), 0);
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
    private function ConfigureParents(): void
    {
        $user = $this->GetUserData();
        if ($user === null) {
            throw new RuntimeException('Not logged in');
        }
        $broker = RoborockProtocol::ParseBrokerUrl($user['rriot']['r']['m']);
        [$mqttUser, $mqttPassword] = RoborockProtocol::MqttCredentials($user['rriot']['u'], $user['rriot']['s'], $user['rriot']['k']);

        $mqttId = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        if ($mqttId === 0) {
            throw new RuntimeException('No MQTT Client parent');
        }
        $report = [];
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
    }

    /** Sets the properties that exist on the instance and applies them if something changed. */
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

    /** Sends a request and waits for the answer. */
    private function Rpc(string $duid, string $method, $params, int $timeoutMs, array $extraInner = [], ?int $id = null): array
    {
        try {
            $id = $this->Publish($duid, $method, $params, $extraInner, $id);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        $raw = $this->WaitForBuffer('Reply' . $id, $timeoutMs);
        $this->EndRequest($id);
        if ($raw === null) {
            return ['ok' => false, 'error' => 'timeout'];
        }
        $reply = json_decode($raw, true);
        if (isset($reply['error'])) {
            return ['ok' => false, 'error' => $reply['error']];
        }
        return ['ok' => true, 'result' => $reply['result'] ?? null];
    }

    /** get_map_v1; the robot answers with a protocol 301 frame (or an RPC error). */
    private function RequestMap(string $duid): array
    {
        $user = $this->GetUserData();
        if ($user === null) {
            return ['ok' => false, 'error' => 'not logged in'];
        }
        $endpoint = RoborockProtocol::MapEndpoint((string) $user['rriot']['k']);
        $nonce = random_bytes(16);
        $id = $this->NewRequestId();
        $this->SetBuffer('MapNonce' . $id, bin2hex($nonce));
        try {
            $this->Publish($duid, 'get_map_v1', [], ['security' => ['endpoint' => $endpoint, 'nonce' => bin2hex($nonce)]], $id);
        } catch (Throwable $e) {
            $this->EndRequest($id);
            $this->SetBuffer('MapNonce' . $id, '');
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        $deadline = microtime(true) + self::MAP_TIMEOUT_MS / 1000;
        $result = null;
        do {
            $map = $this->GetBuffer('Map' . $id);
            if ($map !== '') {
                $result = ['ok' => true, 'map' => $map];
                break;
            }
            $reply = $this->GetBuffer('Reply' . $id);
            if ($reply !== '') {
                // The robot acknowledges get_map_v1 with ["ok"] and sends the map as a separate 301 frame, in
                // either order. Only an error ends the wait.
                $this->SetBuffer('Reply' . $id, '');
                $decoded = json_decode($reply, true);
                if (isset($decoded['error'])) {
                    $result = ['ok' => false, 'error' => $decoded['error']];
                    break;
                }
            }
            IPS_Sleep(50);
        } while (microtime(true) < $deadline);
        $this->EndRequest($id);
        $this->SetBuffer('Map' . $id, '');
        $this->SetBuffer('MapNonce' . $id, '');
        return $result ?? ['ok' => false, 'error' => 'timeout'];
    }

    /** Encrypts and publishes one request; returns its id. */
    private function Publish(string $duid, string $method, $params, array $extraInner = [], ?int $id = null): int
    {
        $device = $this->GetDevices()[$duid] ?? null;
        if ($device === null) {
            throw new RuntimeException($this->Translate('Unknown device') . ': ' . $duid);
        }
        $user = $this->GetUserData();
        if ($user === null) {
            throw new RuntimeException($this->Translate('Not logged in'));
        }
        if (!$this->HasActiveParent()) {
            throw new RuntimeException($this->Translate('MQTT Client is not connected'));
        }
        $id ??= $this->NewRequestId();
        $this->SetBuffer('Pending' . $id, '1');
        $ts = time();
        $plain = RoborockProtocol::EncodeRpcRequest($id, $method, $params, $ts, $extraInner);
        $frame = RoborockProtocol::EncodeFrame($device['localKey'], RoborockProtocol::RPC_REQUEST, $plain, random_int(100000, 999999), random_int(10000, 99999), $ts);

        [$mqttUser] = RoborockProtocol::MqttCredentials($user['rriot']['u'], $user['rriot']['s'], $user['rriot']['k']);
        $this->SendDebug('-> ' . $duid, $plain, 0);
        $this->SendDataToParent(json_encode([
            'DataID'           => self::MQTT_TX,
            'PacketType'       => 3,
            'QualityOfService' => 0,
            'Retain'           => false,
            'Topic'            => RoborockProtocol::RequestTopic($user['rriot']['u'], $mqttUser, $duid),
            'Payload'          => mb_convert_encoding($frame, 'UTF-8', 'ISO-8859-1'),
        ], JSON_UNESCAPED_SLASHES));
        return $id;
    }

    /** A request id no running request uses; replies are matched to it until EndRequest. */
    private function NewRequestId(): int
    {
        do {
            $id = random_int(10000, 32767);
        } while ($this->GetBuffer('Pending' . $id) !== '');
        return $id;
    }

    /** Stops accepting replies for the id and drops one that arrived. */
    private function EndRequest(int $id): void
    {
        $this->SetBuffer('Pending' . $id, '');
        $this->SetBuffer('Reply' . $id, '');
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

    private function HandleMap(string $duid, string $payload): void
    {
        if (strlen($payload) < 24) {
            return;
        }
        // the request id sits in the clear part of the payload; it tells which nonce decrypts the rest
        $id = ord($payload[16]) | (ord($payload[17]) << 8);
        $nonce = $this->GetBuffer('MapNonce' . $id);
        if ($nonce === '') {
            $this->SendDebug('<- ' . $duid . ' map', 'unrequested map for request ' . $id, 0);
            return;
        }
        $user = $this->GetUserData();
        try {
            $map = RoborockProtocol::DecodeMapPayload($payload, RoborockProtocol::MapEndpoint((string) $user['rriot']['k']), hex2bin($nonce));
        } catch (Throwable $e) {
            $this->SendDebug('<- ' . $duid . ' map', 'decode failed: ' . $e->getMessage(), 0);
            return;
        }
        if ($map === null) {
            return;
        }
        $this->SendDebug('<- ' . $duid . ' map', sprintf('request %d, %d bytes', $id, strlen($map['data'])), 0);
        $this->SetBuffer('Map' . $id, base64_encode($map['data']));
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

    private function PatchForm(array &$elements, array $options): void
    {
        foreach ($elements as &$element) {
            if (($element['name'] ?? '') === 'TestDevice') {
                $element['options'] = $options;
                $element['value'] = $options[0]['value'];
            }
            if (isset($element['items'])) {
                $this->PatchForm($element['items'], $options);
            }
        }
    }
}
