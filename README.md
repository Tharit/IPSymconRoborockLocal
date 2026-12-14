# Roborock Local for IP-Symcon

Controls Roborock vacuums through a [local_roborock_server](https://github.com/Python-roborock/local_roborock_server)
(Roborock's cloud backend running on your own LAN), without the Roborock cloud.

Version 0.1 is a **transport test**. It does not control anything yet.

## How it talks to the server

```
Roborock Local Server (splitter) ──► MQTT Client ──► Client Socket (TLS) ──► server :8881 ──► vacuum
        │
        └── HTTPS :555: login (email + PIN), home with devices (duid, localKey)
```

- **Login:** `POST /api/v5/auth/email/login/code` with `{"email","code"}`. Email and code are the server's
  `protocol_login_email` and `protocol_login_pin`. The answer contains `rriot` {u, s, h, k, r.m}.
  Every login starts a new session on the server, so the module logs in only when URL, email or PIN change,
  or when you press **Log in**.
- **Devices:** `GET /api/v1/getHomeDetail` (header `Authorization: <token>`), then `GET /v3/user/homes/{id}` (Hawk).
- **MQTT:** the module works out the credentials (`md5(u:k)[2..10]`, `md5(s:k)[16..]`) and writes them, with the broker
  from `rriot.r.m`, into its MQTT Client and Client Socket.
  - It publishes to `rr/m/i/{u}/{user}/{duid}` and receives on `rr/m/o/{u}/{user}/{duid}`.
  - Payloads are binary "1.0" frames, AES-128-ECB encrypted with the device's `localKey`.

The protocol code (`libs/RoborockProtocol.php`) is ported from LocalRock-Web. `tests/ProtocolTest.php` checks it
against LocalRock-Web's reference vectors:

```
php tests/ProtocolTest.php
```

## Transport test

What we need to find out:

1. Which property names the MQTT Client and Client Socket use (ClientID, UserName, Password, Host, Port, UseSSL, VerifyPeer, VerifyHost, Open).
2. Whether the MQTT Client receives the replies at all (does it subscribe to `#`?).
3. How the MQTT Client carries binary payloads in the data flow: as UTF-8 encoded bytes, or as hex.
4. Whether a large binary reply (the map, protocol 301) arrives intact.

Steps:

1. Add this repository in Module Control and create an instance **Roborock Local Server**.
   This also creates an MQTT Client, and the Client Socket below it if Symcon does not.
2. Enter the server URL (e.g. `https://api-roborock.example.com:555`), the email and the PIN, then apply.
3. Press **Log in and fetch devices**. The popup lists the devices, then the configuration of the MQTT Client and
   Client Socket. Any property the module could not set shows up as `missing` in the debug output
   (`ConfigureParents`); that answers question 1.
4. Pick a device and press **Test get_status (both payload encodings)**. The module sends `get_status` twice: once
   with the frame as UTF-8 encoded bytes, once as hex. The popup shows which one the robot answered and how received
   frames were encoded (questions 2 and 3).
5. Press **Test map**. The map should arrive within a few seconds, decrypt, and start with `7272 (rr)` (question 4).
6. **Send** sends any command, e.g. `get_consumable` with params `[]`.

Please send back the popups and the instance debug output (it hides tokens and keys).

If no MQTT messages arrive at all, check that the Client Socket is open and the MQTT Client status is active.
The server logs `invalid_mqtt_credentials` if the credentials did not reach the MQTT Client.
