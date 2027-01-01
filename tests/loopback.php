<?php

/*
 * MIT License
 *
 * Copyright (c) 2026 vp817
 * Copyright (c) 2026 Laith98Dev
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in all
 * copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
 * SOFTWARE.
 */

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
	$prefix = "Laith98Dev\\nethernet\\";
	if (str_starts_with($class, $prefix)) {
		require __DIR__ . "/../src/" . substr($class, strlen($prefix)) . ".php";
	}
});

use Laith98Dev\nethernet\NetherNetClient;
use Laith98Dev\nethernet\NetherNetListener;
use Laith98Dev\nethernet\NetherNetServer;
use Laith98Dev\nethernet\NetherNetSession;
use Laith98Dev\nethernet\ServerInformation;
use NetherNet\NetherNetException;
use NetherNet\Server;

$checks = 0;
$failed = 0;
$runDeadline = microtime(true) + 38;

function check(bool $ok, string $name): void
{
	global $checks, $failed;
	++$checks;
	if (!$ok) {
		++$failed;
		echo "FAIL: $name\n";
	}
}

function waitFor(callable $condition, array $peers, string $name): void
{
	global $runDeadline;
	$deadline = min(microtime(true) + 10, $runDeadline);
	while (!$condition() && microtime(true) < $deadline) {
		foreach ($peers as $peer) {
			$peer->tick();
		}
		usleep(1_000);
	}
	check($condition(), $name);
}

function lanDiscoveryWorks(string $name): bool
{
	$key = hash("sha256", pack("P", 0xdeadbeef), true);
	$plain = pack("v", 20) . pack("v", 0) . pack("P", 12345) . str_repeat("\0", 8);
	$packet = hash_hmac("sha256", $plain, $key, true) . openssl_encrypt($plain, "aes-256-ecb", $key, OPENSSL_RAW_DATA);
	$socket = stream_socket_client("udp://127.0.0.1:19198", $errno, $error, 2);
	if ($socket === false) {
		return false;
	}
	stream_set_timeout($socket, 2);
	fwrite($socket, $packet);
	$answer = fread($socket, 65535);
	fclose($socket);
	if ($answer === false || strlen($answer) < 56) {
		return false;
	}
	$answerPlain = openssl_decrypt(substr($answer, 32), "aes-256-ecb", $key, OPENSSL_RAW_DATA);
	if ($answerPlain === false || !hash_equals(substr($answer, 0, 32), hash_hmac("sha256", $answerPlain, $key, true))) {
		return false;
	}
	$header = unpack("vlength/vtype", $answerPlain);
	if ($header === false || $header["type"] !== 1 || strlen($answerPlain) < 24) {
		return false;
	}
	$hexLength = unpack("Vlength", substr($answerPlain, 20, 4));
	$hex = substr($answerPlain, 24, $hexLength["length"]);
	$data = hex2bin($hex);
	return $data !== false && str_contains($data, $name);
}

final class LoopbackListener implements NetherNetListener
{
	/** @var list<string> */
	public array $packets = [];
	public int $connects = 0;
	public int $disconnects = 0;
	public ?NetherNetSession $session = null;
	/** @var null|callable(NetherNetSession): void */
	public $onConnect = null;

	public function onConnect(NetherNetSession $session): void
	{
		++$this->connects;
		$this->session = $session;
		if ($this->onConnect !== null) {
			($this->onConnect)($session);
		}
	}

	public function onPacket(NetherNetSession $session, string $payload, int $channel): void
	{
		$this->packets[] = $payload;
	}

	public function onDisconnect(NetherNetSession $session): void
	{
		++$this->disconnects;
	}
}

$operatorKey = sys_get_temp_dir() . "/nethernet-loopback-" . bin2hex(random_bytes(8)) . ".pem";

function makeServer(int $port, LoopbackListener $listener, string $operatorKey, array $options = []): NetherNetServer
{
	$server = new NetherNetServer(
		"127.0.0.1:$port",
		new ServerInformation("loopback-$port", 2177, "1.26.60"),
		$listener,
		$operatorKey,
		"",
		true,
		true,
		null,
		null,
		0,
		$options
	);
	$server->start();
	return $server;
}

try {
	check(NetherNetServer::resolveUrl("0.0.0.0:19132", null, null) === "http://0.0.0.0:19132", "plain default url");
	check(NetherNetServer::resolveUrl("0.0.0.0:19132", "cert", "key") === "https://0.0.0.0:19132", "tls default url");
	check(NetherNetServer::resolveUrl("http://a:1", null, null) === "http://a:1", "http url");
	check(NetherNetServer::resolveUrl("HTTPS://a:1", "cert", "key") === "HTTPS://a:1", "https url unchanged");
	check(NetherNetServer::resolveUrl("a:1, b:2", null, null) === "http://a:1,http://b:2", "inherited plain scheme");
	check(NetherNetServer::resolveUrl("https://a:1,b:2,http://c:3", "cert", "key") === "https://a:1,https://b:2,http://c:3", "mixed schemes");
	check(NetherNetServer::resolveUrl(",a:1,,", null, null) === "http://a:1", "empty addresses skipped");
	foreach (
		[
			["", null, null],
			[",", null, null],
			["https://a:1", null, null],
			["http://a:1", "cert", "key"],
			["ftp://a:1", null, null],
			["a:1,ftp://b:2", null, null],
			["a:1", "cert", null]
		] as [$url, $cert, $key]
	) {
		try {
			NetherNetServer::resolveUrl($url, $cert, $key);
			check(false, "invalid url $url");
		} catch (\InvalidArgumentException) {
			check(true, "invalid url $url");
		}
	}

	foreach ([-1, 5] as $limit) {
		$server = new NetherNetServer("127.0.0.1:19199", new ServerInformation(), new LoopbackListener(), $operatorKey, "", true, true, null, null, 0, ["max_messages_per_sec" => $limit]);
		check(true, "message limit $limit accepted");
		$server->close();
	}
	try {
		new NetherNetServer("127.0.0.1:19199", new ServerInformation(), new LoopbackListener(), $operatorKey, "", true, true, null, null, 0, ["max_messages_per_sec" => -2]);
		check(false, "message limit -2 rejected");
	} catch (NetherNetException) {
		check(true, "message limit -2 rejected");
	}
	try {
		new NetherNetServer("127.0.0.1:19199", new ServerInformation(), new LoopbackListener(), $operatorKey, "", true, true, null, null, 0, ["max_messages_per_sec" => "5"]);
		check(false, "message limit string rejected");
	} catch (\InvalidArgumentException) {
		check(true, "message limit string rejected");
	}
	try {
		new NetherNetServer("127.0.0.1:19199", new ServerInformation(), new LoopbackListener(), $operatorKey, "", true, true, null, null, 0, ["mtu" => -1]);
		check(false, "negative mtu rejected");
	} catch (NetherNetException) {
		check(true, "negative mtu rejected");
	}

	$queryListener = new LoopbackListener();
	$queryServer = new NetherNetServer("127.0.0.1:19191,127.0.0.1:19192", new ServerInformation("query name"), $queryListener, $operatorKey, "", true, true);
	$queryServer->start();
	$queryClient = new NetherNetClient(new LoopbackListener());
	check($queryClient->query("http://127.0.0.1:19191")?->getName() === "query name", "query first address");
	check($queryClient->query("http://127.0.0.1:19192")?->getName() === "query name", "query second address");
	try {
		$used = makeServer(19191, new LoopbackListener(), $operatorKey);
		$used->close();
		check(false, "used port rejected");
	} catch (NetherNetException) {
		check(true, "used port rejected");
	}
	$queryServer->close();

	$serverListener = new LoopbackListener();
	$server = makeServer(19193, $serverListener, $operatorKey);
	$clientListener = new LoopbackListener();
	$client = new NetherNetClient($clientListener);
	$clientSession = $client->connect("http://127.0.0.1:19193", null, null, 10_000, true);
	waitFor(static fn(): bool => $serverListener->session !== null && $clientListener->connects === 1, [$server, $client], "connected");
	$large = str_repeat("x", 300 * 1024);
	check($clientSession->send($large) === Server::SEND_SUCCESS, "large client packet sent");
	waitFor(static fn(): bool => $serverListener->packets === [$large], [$server, $client], "large client packet received");
	check($serverListener->session?->send($large) === Server::SEND_SUCCESS, "large server packet sent");
	waitFor(static fn(): bool => $clientListener->packets === [$large], [$server, $client], "large server packet received");
	check($clientSession->send("unreliable", false) === Server::SEND_SUCCESS, "unreliable packet sent");
	waitFor(static fn(): bool => in_array("unreliable", $serverListener->packets, true), [$server, $client], "unreliable packet received");
	$client->close();
	$server->close();

	$kickListener = new LoopbackListener();
	$kickServer = makeServer(19194, $kickListener, $operatorKey);
	$kickClientListener = new LoopbackListener();
	$kickClient = new NetherNetClient($kickClientListener);
	$kickClient->connect("http://127.0.0.1:19194", null, null, 10_000, true);
	waitFor(static fn(): bool => $kickListener->session !== null, [$kickServer, $kickClient], "kick connected");
	$expected = [];
	for ($i = 0; $i < 10; ++$i) {
		$expected[] = str_repeat(chr(65 + $i), 200 * 1024);
		check($kickListener->session->send($expected[$i]) === Server::SEND_SUCCESS, "kick packet $i sent");
	}
	$expected[] = "bye";
	check($kickListener->session->send("bye") === Server::SEND_SUCCESS, "kick marker sent");
	$kickListener->session->disconnect();
	waitFor(static fn(): bool => $kickClientListener->packets === $expected && $kickClientListener->disconnects === 1, [$kickServer, $kickClient], "kick drains packets in order");
	$kickClient->close();
	$kickServer->close();

	$closeListener = new LoopbackListener();
	$closeServer = makeServer(19195, $closeListener, $operatorKey);
	$closeClientListener = new LoopbackListener();
	$closeClient = new NetherNetClient($closeClientListener);
	$closeClient->connect("http://127.0.0.1:19195", null, null, 10_000, true);
	waitFor(static fn(): bool => $closeListener->session !== null, [$closeServer, $closeClient], "close connected");
	check($closeListener->session->send("closing") === Server::SEND_SUCCESS, "closing marker sent");
	$started = microtime(true);
	$closeServer->close();
	$elapsed = microtime(true) - $started;
	waitFor(static fn(): bool => $closeClientListener->packets === ["closing"] && $closeClientListener->disconnects === 1, [$closeClient], "close drains packet");
	check($elapsed < 4, "close duration");
	$closeClient->close();

	foreach ([[19196, 50, 1000, false], [19197, -1, 6000, true]] as [$port, $limit, $count, $all]) {
		$limitListener = new LoopbackListener();
		$limitServer = makeServer($port, $limitListener, $operatorKey, ["max_messages_per_sec" => $limit]);
		$limitClientListener = new LoopbackListener();
		$limitClient = new NetherNetClient($limitClientListener);
		$limitSession = $limitClient->connect("http://127.0.0.1:$port", null, null, 10_000, true);
		waitFor(static fn(): bool => $limitListener->session !== null, [$limitServer, $limitClient], "limit $limit connected");
		for ($i = 0; $i < $count; ++$i) {
			$limitSession->send("m$i");
		}
		if ($all) {
			waitFor(static fn(): bool => count($limitListener->packets) === $count, [$limitServer, $limitClient], "unlimited receives all packets");
		} else {
			waitFor(static fn(): bool => $limitListener->disconnects === 1, [$limitServer, $limitClient], "limited client disconnected");
			// a burst of 4 seconds, plus what the time in between allows
			$received = count($limitListener->packets);
			check($received >= $limit * 4 && $received <= $limit * 8, "limited client got $received packets through");
		}
		$limitClient->close();
		$limitServer->close();
	}

	$lanServer = new NetherNetServer("127.0.0.1:19198", new ServerInformation("lan discovery"), new LoopbackListener(), $operatorKey, "", true, true);
	try {
		$lanServer->startLan();
		check(false, "lan before start rejected");
	} catch (NetherNetException) {
		check(true, "lan before start rejected");
	}
	check($lanServer->getSignalingStatus() === Server::SIGNALING_OFF, "signaling off before start");
	$lanServer->start();
	$lanServer->startLan(19198);
	try {
		$lanServer->startLan(19198);
		check(false, "used lan port rejected");
	} catch (NetherNetException) {
		check(true, "used lan port rejected");
	}
	$otherServer = makeServer(19190, new LoopbackListener(), $operatorKey);
	try {
		$otherServer->startLan(19198);
		check(false, "lan port of another server rejected");
	} catch (NetherNetException $e) {
		check(str_contains($e->getMessage(), "19198"), "lan port of another server rejected");
	}
	$otherServer->close();
	if (extension_loaded("openssl")) {
		check(lanDiscoveryWorks("lan discovery"), "lan discovery response");
	}
	$lanServer->stopLan();
	$lanServer->startLan(19198);
	check(true, "lan restarts");
	$lanServer->startSignaling("ws://127.0.0.1:1", "MCToken test", "12345");
	waitFor(static fn(): bool => $lanServer->getSignalingStatus() === Server::SIGNALING_DISCONNECTED, [$lanServer], "signaling disconnects");
	$lanServer->stopSignaling();
	check($lanServer->getSignalingStatus() === Server::SIGNALING_OFF, "signaling stops");
	try {
		$lanServer->startSignaling("ws://127.0.0.1:1", "MCToken test", "");
		check(false, "empty network id rejected");
	} catch (NetherNetException $e) {
		check(!str_contains(print_r($e->getTrace(), true), "MCToken"), "token hidden in the stack trace");
	}
	try {
		$lanServer->startSignaling("ws://127.0.0.1:1", "MCToken test", "12345", 7);
		check(false, "invalid signaling type rejected");
	} catch (\ValueError) {
		check(true, "invalid signaling type rejected");
	}
	try {
		$lanServer->startLan(70000);
		check(false, "invalid lan port rejected");
	} catch (\ValueError) {
		check(true, "invalid lan port rejected");
	}
	$lanServer->close();
} catch (\Throwable $e) {
	check(false, $e::class . ": " . $e->getMessage());
} finally {
	@unlink($operatorKey);
}

if ($failed === 0) {
	echo "nethernet " . phpversion("nethernet") . " OK on PHP " . PHP_VERSION . " ($checks checks)\n";
	exit(0);
}
echo "FAILED $failed of $checks\n";
exit(1);
