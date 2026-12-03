<?php
/**
 * This file is part of GameQ.
 *
 * GameQ is free software; you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * GameQ is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Lesser General Public License for more details.
 *
 * You should have received a copy of the GNU Lesser General Public License
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 */

namespace GameQ\Tests\Protocols;

class Tshock extends Base
{
    /**
     * @dataProvider persistentResponses
     */
    public function testPersistentHttpStatusResponse($mode, $online)
    {
        $responses = $this->statusResponses();
        $response = explode("\r\n\r\n", $responses['populated collections'][0], 2);
        $status = json_decode($response[1], true);
        $status['players'] = array_fill(0, 12, $status['players'][0]);
        $status['playercount'] = 12;
        $process = proc_open(
            escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/Fixtures/Tshock/HttpServer.php')
            . ' ' . escapeshellarg($mode),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertTrue(is_resource($process), 'Unable to start the local HTTP fixture.');

        try {
            $body = json_encode($status) . "\n";
            $this->assertSame(strlen($body), fwrite($pipes[0], $body));
            fclose($pipes[0]);
            unset($pipes[0]);
            stream_set_timeout($pipes[1], 5);
            $address = trim((string)fgets($pipes[1]));
            $this->assertNotSame('', $address, 'Local HTTP fixture did not become ready.');
            $port = (int)substr(strrchr($address, ':'), 1);
            $query = new \GameQ\GameQ();
            $query->setOption('timeout', 1);
            $query->addServer([
                'type' => 'tshock', 'host' => '127.0.0.1:7777',
                'options' => ['query_port' => $port],
            ]);
            $start = microtime(true);
            $results = $query->process();
            $elapsed = microtime(true) - $start;
            $servers = $query->getServers();
            $server = reset($servers);
            $result = $results[$server->id()];

            $this->assertLessThan(2, $elapsed, 'Incomplete responses must respect the overall timeout.');
            $this->assertSame($online, $result['gq_online']);
            if (!$online) {
                return;
            }
            $this->assertSame(12, $result['gq_numplayers']);
            $this->assertCount(12, $result['players']);
            $this->assertSame('Fixture Player', $result['players'][11]['gq_name']);
            $this->assertSame(['AutoSave' => 1, 'DisableBuild' => 0, 'SpawnProtectionRadius' => 10], $result['rules']);
            $this->assertSame('', stream_get_contents($pipes[2]));
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_terminate($process);
            proc_close($process);
        }
    }

    public function persistentResponses()
    {
        return [
            'delayed Content-Length body' => ['length', true],
            'delayed chunked body' => ['chunked', true],
            'stalled Content-Length body' => ['stalled', false],
        ];
    }

    /**
     * @dataProvider queryAddresses
     */
    public function testHostHeaderUsesQueryAddress($host, $address)
    {
        $server = new \GameQ\Server([
            'type' => 'tshock', 'host' => $host, 'options' => ['query_port' => 7878],
        ]);
        $protocol = $server->protocol();
        $protocol->beforeSend($server);
        $request = $protocol->getPacket(\GameQ\Protocol::PACKET_STATUS);
        $this->assertNotFalse(strpos($request, "\r\nHost: " . $address . ":7878\r\n"));

        $server->port_query = 7879;
        $protocol->beforeSend($server);
        $request = $protocol->getPacket(\GameQ\Protocol::PACKET_STATUS);
        $this->assertNotFalse(strpos($request, "\r\nHost: " . $address . ":7879\r\n"));
        $this->assertFalse(strpos($request, "\r\nHost: " . $address . ":7878\r\n"));
    }

    public function queryAddresses()
    {
        return [
            'IPv4' => ['127.0.0.1:7777', '127.0.0.1'],
            'IPv6' => ['[::1]:7777', '[::1]'],
        ];
    }

    /**
     * @dataProvider statusResponses
     */
    public function testOptionalStatusCollections($response, array $players, array $rules)
    {
        $server = new \GameQ\Server(['type' => 'tshock', 'host' => '127.0.0.1:7777']);
        $server->protocol()->packetResponse([$response]);
        $raw = $server->protocol()->processResponse();
        $result = (new \GameQ\Filters\Normalize())->apply($raw, $server);

        $this->assertSame($players, isset($raw['players']) ? $raw['players'] : []);
        $this->assertSame($rules, $raw['rules']);
        $this->assertSame(54, $raw['numplayers']);
        $this->assertSame(54, $result['gq_numplayers']);
        $this->assertSame('Penguin Games', $result['gq_hostname']);
        $this->assertSame('Penguin Games', $result['gq_mapname']);
        $this->assertSame(99999, $result['gq_maxplayers']);
        $this->assertSame(0, $result['gq_password']);
        $this->assertSame(7777, $raw['game_port']);
        $this->assertSame('1.4.4.9 (PC/Mobile)', $raw['serverversion']);
        $this->assertSame('6.14:41:30', $raw['uptime']);
        $this->assertSame(1, $raw['dedicated']);
        $this->assertCount(count($players), $result['players']);
        foreach ($result['players'] as $player) {
            $this->assertSame($player['nickname'], $player['gq_name']);
            $this->assertSame($player['team'], $player['gq_team']);
        }
    }

    /**
     * Summary from #712; optional collection entries are synthetic.
     */
    public function statusResponses()
    {
        $summary = [
            'status' => 200,
            'name' => 'Penguin Games',
            'serverversion' => '1.4.4.9 (PC/Mobile)',
            'tshockversion' => '4.4.0.15',
            'port' => 7777,
            'playercount' => 54,
            'maxplayers' => 99999,
            'world' => 'Penguin Games',
            'uptime' => '6.14:41:30',
            'serverpassword' => false,
        ];
        $players = [
            [
                'nickname' => 'Fixture Player',
                'username' => 'fixture',
                'group' => 'default',
                'active' => true,
                'state' => 10,
                'team' => 0,
            ],
        ];
        $rules = ['AutoSave' => true, 'DisableBuild' => false, 'SpawnProtectionRadius' => 10];
        $expectedPlayers = $players;
        $expectedPlayers[0]['active'] = 1;
        $expectedRules = ['AutoSave' => 1, 'DisableBuild' => 0, 'SpawnProtectionRadius' => 10];
        $cases = [
            'players and rules omitted' => [[], [], []],
            'players omitted' => [['rules' => $rules], [], $expectedRules],
            'rules omitted' => [['players' => $players], $expectedPlayers, []],
            'empty collections' => [['players' => [], 'rules' => new \stdClass()], [], []],
            'null collections' => [['players' => null, 'rules' => null], [], []],
            'populated collections' => [
                ['players' => $players, 'rules' => $rules], $expectedPlayers, $expectedRules,
            ],
        ];
        foreach ($cases as $name => $case) {
            $cases[$name][0] = "HTTP/1.0 200 OK\r\nContent-Type: application/json\r\n\r\n"
                . json_encode(array_merge($summary, $case[0]));
        }
        foreach (['populated collections', 'players and rules omitted'] as $name) {
            $response = explode("\r\n\r\n", $cases[$name][0], 2);
            $chunked = '';
            foreach (str_split($response[1], 23) as $chunk) {
                $chunked .= '00000000000000000000' . dechex(strlen($chunk))
                    . ";fixture=true\r\n" . $chunk . "\r\n";
            }
            $cases['chunked ' . $name] = [
                "HTTP/1.1 200 OK\r\ntRaNsFeR-EnCoDiNg: ChUnKeD\r\n\r\n"
                . $chunked . "00000000000000000000\r\nX-Fixture-Trailer: {ignored}\r\n\r\n",
                $cases[$name][1],
                $cases[$name][2],
            ];
        }

        return $cases;
    }

    /**
     * @dataProvider invalidResponses
     */
    public function testRejectsInvalidResponse($response)
    {
        $this->expectException(\GameQ\Exception\Protocol::class);
        $protocol = new \GameQ\Protocols\Tshock();
        $protocol->packetResponse([$response]);
        $protocol->processResponse();
    }

    public function invalidResponses()
    {
        $responses = $this->statusResponses();
        $response = explode("\r\n\r\n", $responses['players and rules omitted'][0], 2);
        $body = $response[1];
        $headers = "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n";
        $length = dechex(strlen($body));

        return [
            'invalid JSON' => ['{"status":200,}'],
            'error status without optional collections' => ['{"status":403}'],
            'missing terminal chunk' => [$headers . $length . "\r\n" . $body . "\r\n"],
            'invalid chunk size' => [$headers . "invalid\r\n" . $body . "\r\n0\r\n\r\n"],
            'invalid chunk terminator' => [$headers . $length . "\r\n" . $body . "\n0\r\n\r\n"],
            'oversized chunk length' => [$headers . "ffffffffffffffffffffffff\r\n" . $body],
        ];
    }
}
