# NetherNet

NetherNet php implementation.

## What it can do

- [Host a server](#hosting-a-server) over HTTP or HTTPS, on IPv4 and IPv6
- [Connect to other servers](#connecting-to-a-server) like the game does, also to experiences that [have no address](#servers-without-an-address)
- Show your server as a [LAN game](#lan-games)
- Let [Xbox friends](#joining-through-xbox-friends) join without an open port
- Refuse [banned or not whitelisted players](#bans-and-whitelist) before they connect

## Installing

You need PHP 8.2 or newer, and it has to be a ZTS build.

Download the extension for your PHP version from the [releases](https://github.com/ArabSkillsNetwork/NetherNet/releases). They are built for the PHP from [PHP-Binaries](https://github.com/ArabSkillsNetwork/PHP-Binaries). If you use another PHP you may have to [build it yourself](#building-the-extension).

Put the file in the extension folder of your PHP and add it to `php.ini`:

```ini
; Windows
extension=php_nethernet.dll
; Linux and macOS
extension=nethernet.so
```

The library is not on Packagist, so composer needs to know where the repository is:

```sh
composer config repositories.nethernet vcs https://github.com/ArabSkillsNetwork/NetherNet
composer require laith98dev/nethernet
```

## Hosting a server

```php
<?php

require "vendor/autoload.php";

use Laith98Dev\nethernet\NetherNetListener;
use Laith98Dev\nethernet\NetherNetServer;
use Laith98Dev\nethernet\NetherNetSession;
use Laith98Dev\nethernet\ServerInformation;

class MyListener implements NetherNetListener
{
	public function onConnect(NetherNetSession $session): void
	{
		echo $session->getName() . " joined\n";
	}

	public function onPacket(NetherNetSession $session, string $payload, int $channel): void
	{
		echo strlen($payload) . " bytes from " . $session->getName() . "\n";
	}

	public function onDisconnect(NetherNetSession $session): void
	{
		echo $session->getName() . " left\n";
	}
}

$information = new ServerInformation("Dedicated Server", 2177, "1.26.50", "Bedrock level");
$server = new NetherNetServer("0.0.0.0:19132", $information, new MyListener());
$server->start();

while (true) {
	$server->tick();
	usleep(50000);
}
```

`ServerInformation` is what the game shows in the server list. Set the protocol and version to the game version you support. When something changes, like for example the player count, call `$information->setPlayers(5)` and the next `tick()` sends it.

> [!IMPORTANT]
> The operator key (`operator_key.pem`) is created on the first start. Back it up and keep using the same file, because clients remember it.

### Listener

| Method | Usage |
| ------ |------ |
| `onConnect` | When a player has joined and you can send to them. |
| `onPacket` | When a player sent something. `$payload` is one complete payload. |
| `onDisconnect` | When the connection is gone. |

### Session

| Method | What it does |
| ------ | ------------ |
| `getName()`, `getXuid()` | The verified name and xuid of the player. If `$allow_unauthenticated` is true, then both are empty for players without a verified account. |
| `getAddress()`, `getPort()` | Where the player is connecting from. |
| `send($payload, $reliable = true)` | Sends a payload. It returns `Server::SEND_SUCCESS` if it worked, or one of the other `Server::SEND_*` values. |
| `disconnect()` | Kicks the player. What you sent before it still arrives as long as you keep calling `tick()`. |

`Server` here is `NetherNet\Server`, the class from the extension.

### Stopping

Call `$server->close()`. This can take up to 3 seconds, because it waits for players to get what was already sent.

### Listening addresses

You can give up to 4 addresses separated by commas, for example `"0.0.0.0:19132,[2001:db8::1]:19132"`. `[::]` accepts both IPv4 and IPv6. To use HTTPS, set `$tls_cert_path` and `$tls_key_path`.

## Connecting to a server

```php
$client = new NetherNetClient(new MyListener());
$session = $client->connect("http://play.example.com:19132", $token, $key);
$session->send($payload);

while (!$session->isClosed()) {
	$client->tick();
	usleep(50000);
}
```

`connect()` blocks until the connection is open, 15 seconds at most unless you change `$timeout_ms`. If it fails it throws a `NetherNet\NetherNetException`. After that the same listener methods are called as on a server.

`$token` is the player's login token and `$key` is the P-384 private key it was made for, as PEM text. If the server doesn't check accounts you can leave both out. Servers that don't send an identity are refused unless you set `$allow_missing_identity`.

To only read the server info use `$client->query("http://play.example.com:19132")`. It returns a `ServerInformation`, or `null` if the server didn't answer.

### Remembering servers

`FingerprintPinStore` saves the key fingerprint of every `http://` server you join. If a server has another key the next time, `connect()` throws.

```php
$client = new NetherNetClient(new MyListener(), new FingerprintPinStore("servers.json"));
```

If a server changed its key and you still trust it, call `forget($url)` on the store.

### Servers without an address

Some experiences in the game's server tab have no ip and port, there is only a NetherNet id. To join one you have to go through the signaling service:

```php
$session = $client->connectSignaling(
	"wss://...",      // signalingUri of the service
	"MCToken ...",    // Authorization header
	$server_id,       // netherNetId of the server
	$token,
	$key
);
```

You have to get the id and the `MCToken` yourself. The relay servers of the service are not used, so the server itself has to be reachable.

## LAN games

Call `$server->startLan()` after `start()` and the server shows up as a LAN game for everyone on the same network. `stopLan()` hides it again.

The game only looks on UDP port 7551, so one server per machine can use it. If the port is taken it throws. Minecraft uses it too, but on Windows the server can still start next to it. Players without an account need `$allow_unauthenticated`.

> [!WARNING]
> Do not open UDP 7551 to the internet, this is only for local networks.

## Joining through Xbox friends

Friends can join through the Xbox signaling service even if you have no open port. Start it after `start()`:

```php
$server->startSignaling(
	"wss://...",      // signalingUri of the service
	"MCToken ...",    // Authorization header
	"1234567890"      // same id as in the Xbox session
);
```

It connects in the background and `getSignalingStatus()` tells you how it is going. On `Server::SIGNALING_UNAUTHORIZED` or `Server::SIGNALING_DISCONNECTED`, get a new token and start it again. Players who are already in stay connected.

Leave `$ice_port` at 0 for this. Joining without an open port works because of the relay servers, and those can't be used with a fixed port.

Your program has to do the Microsoft login and get the token. It also has to create the Xbox session, because that is what puts the server in the friends list. Use a separate account for the server. The service only keeps one connection per account, and only Xbox friends of that account see the server.

These parts of the session are needed to join:

```json
{
	"TransportLayer": 2,
	"SupportedConnections": [
		{ "ConnectionType": 7, "HostIpAddress": "", "HostPort": 0, "NetherNetId": "1234567890", "PmsgId": "..." }
	],
	"nonces": { "<xuid of the player>": "<16 random hex characters>" }
}
```

`PmsgId` is the `pmid` inside the token (the part after `MCToken` is a JWT). The game sends its messages to that id.

Every time a player joins the session you have to add a code for them to `nonces`. Until then their game stays at "Connecting to multiplayer game" and your server doesn't see them.

## Bans and whitelist

Call these after `start()`. All of it is off by default, so filling a list does nothing until you turn its check on with `setRejectPolicy()`:

```php
$server->setBannedNames(["SomePlayer"]);
$server->setBannedIps(["203.0.113.7"]);

$server->setWhitelist(["Friend1", "Friend2"]);
$server->setWhitelistEnabled(true);

$server->setCapacity($players_online, $max_players);
$server->setRejectPolicy(banned: true, notWhitelisted: true, whenFull: true);
```

Each call replaces the whole list, and upper or lower case in names does not matter. Call `setCapacity()` again when the player count changes.

## Server options

These are arguments of the `NetherNetServer` constructor:

| Argument | Default | Use |
| -------- | ------- | --- |
| `$operator_key_path` | `operator_key.pem` | Where the operator key is. |
| `$operator_domain` | none | The domain sent with the server's identity. |
| `$allow_unauthenticated` | `false` | Accept players without a verified account. The server can then also start without internet. |
| `$tls_cert_path`, `$tls_key_path` | none | PEM files for HTTPS. With a trusted certificate the game doesn't ask players if they trust the server. |
| `$ice_port` | random | One UDP port for all game traffic, so you can open it in a firewall. |
| `$network_options` | `[]` | The options below. |

And these go in the `$network_options` array:

| Option | Default | Use |
| ------ | ------- | --- |
| `advertise_addresses` | none | Public IPs to offer when the server is behind NAT, Docker or a cloud VM. 8 at most. |
| `mtu` | automatic | Try 1000 or 900 if players on VPN or mobile data can't finish joining. |
| `trusted_proxies` | none | IPs of your reverse proxies. 16 at most. |
| `real_ip_header` | `X-Forwarded-For` | The header those proxies put the player's IP in. |
| `max_messages_per_sec` | 1000 | Messages one player may send per second, with a burst of 4 seconds. Players over it are disconnected. -1 turns it off. |

For example:

```php
$server = new NetherNetServer(
	"0.0.0.0:19132",
	$information,
	$listener,
	ice_port: 19133,
	network_options: [
		"advertise_addresses" => ["203.0.113.7"],
		"mtu" => 1000
	]
);
```

## Building the extension

You need at least CMake 3.22, OpenSSL 3 and the [CNetherNet](https://github.com/vp817/CNetherNet) repository next to this one. If it is somewhere else, use `-DCNETHERNET_DIR=<path>`.

### Windows

Download the devel pack of your PHP version (ZTS) and put it in `C:/php-sdk/php-devpack`, or use `-DPHP_DEV_DIR=<path>`.

```sh
cmake -S ext -B build -G "Visual Studio 18 2026" -A x64 -T v143,version=14.44 -DOPENSSL_ROOT_DIR="C:/Program Files/OpenSSL-Win64"
cmake --build build --config Release
```

The dll ends up in `build/Release`. Add `-DPHP_BIN_DIR=<php dir>` to copy it into the `ext` folder of that PHP after every build.

If PHP refuses to load it, the build id probably doesn't match. Run `php -i | findstr "PHP Extension Build"` and pass what it says with `-DPHP_BUILD_ID`.

### Linux

You need `build-essential`, `cmake` and `libssl-dev`, and the headers of the same PHP version (`make install-headers` in the PHP source).

```sh
cmake -S ext -B build -DCMAKE_BUILD_TYPE=Release -DPHP_INCLUDE_DIR=<headers>/include/php -DOPENSSL_SSL_LIBRARY=<php>/lib/libssl.so -DOPENSSL_CRYPTO_LIBRARY=<php>/lib/libcrypto.so
cmake --build build --target php_nethernet
```

You get `build/nethernet.so`. Build it on the server itself or on a distro that is not newer, because it needs the same glibc.

[build.yml](.github/workflows/build.yml) has every step for Windows, Linux and macOS.

## Tests

```sh
php tests/loopback.php
```

It starts servers and clients in the same process and sends data both ways.

## Debugging

Set the environment variable `NN_DEBUG=1` to print what the C library is doing to stderr. `2` and `3` also print the libdatachannel logs.

## License

[MIT](LICENSE)
