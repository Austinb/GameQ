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

use GameQ\Exception\Protocol as ProtocolException;

class Palworld extends Base
{
    public function loadData()
    {
        $providers = parent::loadData();
        foreach ($providers as &$provider) {
            if (count($provider[0]) === 1) {
                $provider[0] = preg_split('/\r?\n\|\|\r?\n/', $provider[0][0]);
            }
        }

        return $providers;
    }

    /**
     * @dataProvider loadData
     */
    public function testCapturedResponse($responses, $result)
    {
        $server = key($result);
        $actual = $this->queryTest(
            $server,
            'palworld',
            $responses,
            true,
            ['query_port' => $result[$server]['gq_port_query'], 'admin_password' => 'fixture']
        );
        $this->assertEqualsDelta($result[$server], $actual, 0.0000001);
    }

    public function testSequentialQueriesAndRepeatedProcess()
    {
        $process = proc_open(
            escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/Fixtures/Palworld/HttpServer.php'),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertTrue(is_resource($process), 'Unable to start the HTTP fixture.');
        try {
            $read = [$pipes[1]];
            $write = null;
            $except = null;
            $this->assertSame(1, stream_select($read, $write, $except, 5));
            $port = (int)trim(fgets($pipes[1]));
            $this->assertGreaterThan(0, $port);
            $query = new \GameQ\GameQ();
            $query->setOption('debug', true);
            $query->setOption('timeout', 2);
            $query->setOption('stream_timeout', 50000);
            $query->addServer([
                'type' => 'palworld',
                'host' => '127.0.0.1:8211',
                'options' => ['query_port' => $port, 'admin_password' => 'fixture'],
            ]);
            for ($iteration = 0; $iteration < 2; $iteration++) {
                $results = $query->process();
                $result = reset($results);
                $this->assertTrue($result['gq_online']);
                $this->assertSame('Fixture World', $result['gq_hostname']);
                $this->assertSame(3, $result['gq_numplayers']);
                $this->assertSame(32, $result['gq_maxplayers']);
                $this->assertSame('Fixture Player', $result['players'][0]['gq_name']);
                $this->assertSame(12, $result['players'][0]['gq_ping']);
                $this->assertSame('fixture-id', $result['players'][0]['playerId']);
                $this->assertSame(20, $result['players'][0]['level']);
                $this->assertSame(
                    ['ExpRate' => 1.5, 'bIsPvP' => true, 'nested' => ['enabled' => true]],
                    $result['settings']
                );
                $this->assertSame(8211, $result['gq_port_client']);
                $this->assertSame($port, $result['gq_port_query']);
            }
            $this->assertSame('', stream_get_contents($pipes[2]));
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_terminate($process);
            proc_close($process);
        }
    }

    public function testDefaultPortAndMissingPassword()
    {
        $server = new \GameQ\Server(['type' => 'palworld', 'host' => '127.0.0.1:9000']);
        $this->assertSame(8212, $server->portQuery());
        $this->expectException(ProtocolException::class);
        $server->protocol()->beforeSend($server);
    }

    /**
     * @dataProvider invalidResponses
     */
    public function testInvalidResponses($responses)
    {
        $protocol = new \GameQ\Protocols\Palworld();
        $protocol->packetResponse($responses);
        $this->expectException(ProtocolException::class);
        $protocol->processResponse();
    }

    public function invalidResponses()
    {
        $info = $this->response(200, '{"servername":"Fixture","version":"1"}');
        $metrics = $this->response(200, '{"currentplayernum":0,"maxplayernum":32}');
        $players = $this->response(200, '{"players":[]}');
        $settings = $this->response(200, '{"ExpRate":1.5}');

        return [
            'unauthorized' => [[$this->response(401, 'Unauthorized')]],
            'missing settings' => [[$info . $metrics . $players]],
            'truncated response' => [[$info . $metrics . $players . substr($settings, 0, -1)]],
            'invalid JSON' => [[$info . $metrics . $this->response(200, '{') . $settings]],
            'invalid player' => [[$info . $metrics . $this->response(200, '{"players":[{"name":1}]}') . $settings]],
            'invalid metrics' => [[$info . $this->response(200, '{"currentplayernum":"0","maxplayernum":32}')
                . $players . $settings]],
            'invalid settings' => [[$info . $metrics . $players . $this->response(200, '[]')]],
        ];
    }

    private function response($status, $body)
    {
        return "HTTP/1.1 $status\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body;
    }
}
