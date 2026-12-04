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
use GameQ\Protocol;
use GameQ\Server;

class Satisfactory extends Base
{
    /**
     * @dataProvider loadData
     */
    public function testCapturedResponse($responses, $result)
    {
        $server = new Server(['type' => 'satisfactory', 'host' => key($result)]);
        $server->protocol()->packetResponse($responses);
        $actual = $server->protocol()->processResponse();
        $expected = current($result);
        foreach (array_keys($expected) as $key) {
            if (strpos($key, 'gq_') === 0) {
                unset($expected[$key]);
            }
        }
        $this->assertEquals($expected, $actual);
        $normalized = (new \GameQ\Filters\Normalize())->apply($actual, $server);
        $this->assertSame($actual['hostname'], $normalized['gq_hostname']);
    }

    public function testCookieAndVariableLengthName()
    {
        $server = new Server(['type' => 'satisfactory', 'host' => '127.0.0.1:7777']);
        $protocol = $server->protocol();
        $protocol->beforeSend($server);
        $cookie = substr($protocol->getPacket(Protocol::PACKET_STATUS), 4, 8);
        $name = "Factory \xc3\xa9";
        $response = "\xd5\xf6\x01\x01" . $cookie . "\x03" . pack('V', 12345)
            . "\x01\x00\x00\x00\x00\x00\x00\x80" . "\x01\x09" . pack('v', 42)
            . pack('v', strlen($name)) . $name . "\x01";
        $protocol->packetResponse([$response]);
        $result = $protocol->processResponse();
        $this->assertSame($name, $result['hostname']);
        $this->assertSame('8000000000000001', $result['server_flags']);
        $this->assertTrue($result['modded']);
        $this->assertSame([9 => 42], $result['substates']);

        $protocol->packetResponse([substr_replace($response, str_repeat("\0", 8), 4, 8)]);
        $this->expectException(ProtocolException::class);
        $protocol->processResponse();
    }

    /**
     * @dataProvider invalidPackets
     */
    public function testInvalidPackets($response)
    {
        $protocol = new \GameQ\Protocols\Satisfactory();
        $protocol->packetResponse([$response]);
        $this->expectException(ProtocolException::class);
        $protocol->processResponse();
    }

    public function invalidPackets()
    {
        $valid = file_get_contents(__DIR__ . '/Providers/Satisfactory/1_response.txt');

        return [
            'bad header' => [substr_replace($valid, "\0", 0, 1)],
            'truncated substate' => [substr($valid, 0, 32)],
            'truncated name' => [substr_replace($valid, "\x40\x00", -3, 2)],
            'missing terminator' => [substr($valid, 0, -1)],
            'invalid terminator' => [substr($valid, 0, -1) . "\x00"],
            'trailing data' => [$valid . "\x01"],
        ];
    }

    public function testHttpsStateAndErrors()
    {
        $protocol = new \GameQ\Protocols\Satisfactory();
        $decode = new \ReflectionMethod($protocol, 'decodeGameState');
        $decode->setAccessible(true);
        $state = $decode->invoke($protocol, '{"data":{"serverGameState":'
            . '{"numConnectedPlayers":3,"playerLimit":8,"activeSessionName":"Factory"}}}');
        $this->assertSame(3, $state['numConnectedPlayers']);
        $this->assertSame(8, $state['playerLimit']);
    }

    /**
     * @dataProvider invalidHttpsResponses
     */
    public function testInvalidHttpsState($response)
    {
        $protocol = new \GameQ\Protocols\Satisfactory();
        $decode = new \ReflectionMethod($protocol, 'decodeGameState');
        $decode->setAccessible(true);
        $this->expectException(ProtocolException::class);
        $decode->invoke($protocol, $response);
    }

    public function invalidHttpsResponses()
    {
        return [
            ['{'],
            ['{"errorCode":"insufficient_scope"}'],
            ['{"data":{"serverGameState":{"numConnectedPlayers":"3","playerLimit":8}}}'],
            ['{"data":{"serverGameState":{"numConnectedPlayers":-1,"playerLimit":8}}}'],
            ['{"data":{"serverGameState":{"numConnectedPlayers":3}}}'],
        ];
    }

    public function testHttpsPlayerCountsAreNormalized()
    {
        $server = new Server([
            'type' => 'satisfactory',
            'host' => '127.0.0.1:7777',
            'options' => ['api_token' => 'token'],
        ]);
        $protocol = $server->protocol();
        $protocol->beforeSend($server);
        $response = file_get_contents(__DIR__ . '/Providers/Satisfactory/1_response.txt');
        $response = substr_replace($response, substr($protocol->getPacket(Protocol::PACKET_STATUS), 4, 8), 4, 8);
        $protocol->packetResponse([$response]);
        $result = $protocol->processResponse();
        $result['gq_online'] = true;
        $request = $protocol->additionalHttpRequest($result);
        $this->assertNotFalse(strpos($request['request'], "Authorization: Bearer token\r\n"));
        $protocol->applyAdditionalHttpResponse($result, [
            'status' => 200,
            'body' => '{"data":{"serverGameState":{"numConnectedPlayers":3,"playerLimit":8}}}',
        ]);
        $result = (new \GameQ\Filters\Normalize())->apply($result, $server);
        $this->assertSame(3, $result['gq_numplayers']);
        $this->assertSame(8, $result['gq_maxplayers']);
    }

    /**
     * @dataProvider httpsHosts
     */
    public function testHttpsHostHeader($host, $address, $authority)
    {
        \GameQ\Tests\MockDNS::mockHosts(['fixture.example' => '127.0.0.1']);
        $server = new Server([
            'id' => 'custom-id',
            'type' => 'satisfactory',
            'host' => $host,
            'options' => [
                'api_token' => 'token',
                'query_port' => 8123,
                'https_peer_name' => 'certificate.example',
            ],
        ]);
        $protocol = $server->protocol();
        $protocol->beforeSend($server);
        $result = ['gq_online' => true];
        $request = $protocol->additionalHttpRequest($result);
        $this->assertSame($address, $request['host']);
        $this->assertSame(8123, $request['port']);
        $this->assertSame('certificate.example', $request['ssl']['peer_name']);
        $this->assertNotFalse(strpos($request['request'], "\r\nHost: " . $authority . ":8123\r\n"));
    }

    public function httpsHosts()
    {
        return [
            ['fixture.example:7777', '127.0.0.1', 'fixture.example'],
            ['127.0.0.1:7777', '127.0.0.1', '127.0.0.1'],
            ['[::1]:7777', '[::1]', '[::1]'],
        ];
    }

    public function testHttpsFailureKeepsUdpStatus()
    {
        $server = new Server([
            'type' => 'satisfactory',
            'host' => '127.0.0.1:7777',
            'options' => ['api_token' => "invalid\r\ntoken"],
        ]);
        $protocol = $server->protocol();
        $protocol->beforeSend($server);
        $response = file_get_contents(__DIR__ . '/Providers/Satisfactory/1_response.txt');
        $response = substr_replace($response, substr($protocol->getPacket(Protocol::PACKET_STATUS), 4, 8), 4, 8);
        $protocol->packetResponse([$response]);
        $result = $protocol->processResponse();
        $result['gq_online'] = true;
        $this->assertNull($protocol->additionalHttpRequest($result));
        $this->assertSame('Invalid Satisfactory API token.', $result['api_error']);
        $this->assertArrayNotHasKey('numplayers', $result);
    }

    public function testHttpsErrorsAndOfflineServers()
    {
        $server = new Server([
            'type' => 'satisfactory',
            'host' => '127.0.0.1:7777',
            'options' => ['api_token' => 'token'],
        ]);
        $protocol = $server->protocol();
        $protocol->beforeSend($server);
        $result = ['gq_online' => false];
        $this->assertNull($protocol->additionalHttpRequest($result));
        $this->assertArrayNotHasKey('api_error', $result);

        $result['gq_online'] = true;
        $protocol->applyAdditionalHttpResponse($result, ['status' => 403, 'body' => '']);
        $this->assertSame('Satisfactory HTTPS state query returned HTTP 403.', $result['api_error']);
    }

    public function testConcurrentHttpsQueries()
    {
        if (DIRECTORY_SEPARATOR !== '/' || !extension_loaded('openssl')) {
            $this->markTestSkipped('The local HTTPS fixture requires OpenSSL and a POSIX shell.');
        }
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $csr = openssl_csr_new(['commonName' => 'GameQ fixture'], $key);
        $certificate = openssl_csr_sign($csr, null, $key, 1);
        $this->assertTrue(openssl_x509_export($certificate, $certPem));
        $this->assertTrue(openssl_pkey_export($key, $keyPem));
        $path = tempnam(sys_get_temp_dir(), 'gameq-tls-');
        $this->assertNotFalse($path);
        $this->assertNotFalse(file_put_contents($path, $certPem . $keyPem));
        $processes = [];
        $query = new \GameQ\GameQ();
        $query->setOption('timeout', 1);
        \GameQ\Tests\MockDNS::mockHosts(['fixture.example' => '127.0.0.1']);
        try {
            foreach (['success', 'stall', 'stall', 'untrusted', 'wrong-peer', 'large'] as $index => $mode) {
                $process = proc_open(
                    'exec ' . escapeshellarg(PHP_BINARY) . ' '
                    . escapeshellarg(__DIR__ . '/Fixtures/Satisfactory/HttpsServer.php')
                    . ' ' . escapeshellarg($path) . ' ' . escapeshellarg($mode),
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes
                );
                $this->assertTrue(is_resource($process), 'Unable to start HTTPS fixture.');
                $processes[] = [$process, $pipes];
                stream_set_timeout($pipes[1], 5);
                $address = trim((string)fgets($pipes[1]));
                $this->assertNotSame('', $address, 'HTTPS fixture did not become ready.');
                $options = [
                    'api_token' => 'test-token',
                    'https_ca_file' => $path,
                    'https_peer_name' => 'GameQ fixture',
                ];
                if ($mode === 'untrusted') {
                    unset($options['https_ca_file']);
                } elseif ($mode === 'wrong-peer') {
                    $options['https_peer_name'] = 'wrong-host';
                }
                $query->addServer([
                    'id' => 'fixture-' . $index,
                    'type' => 'satisfactory',
                    'host' => str_replace('127.0.0.1', 'fixture.example', $address),
                    'options' => $options,
                ]);
            }
            $start = microtime(true);
            $results = $query->process();
            $elapsed = microtime(true) - $start;
            $this->assertLessThan(2.5, $elapsed);
            $this->assertTrue($results['fixture-0']['gq_online']);
            $this->assertSame(3, $results['fixture-0']['gq_numplayers']);
            $this->assertSame(8, $results['fixture-0']['gq_maxplayers']);
            foreach ([1 => 'timed out', 2 => 'timed out', 3 => 'TLS connection failed',
                4 => 'TLS connection failed'] as $index => $error) {
                $this->assertTrue($results['fixture-' . $index]['gq_online']);
                $this->assertNotFalse(strpos($results['fixture-' . $index]['api_error'], $error));
                $this->assertNull($results['fixture-' . $index]['gq_numplayers']);
            }
            $this->assertSame(3, $results['fixture-5']['gq_numplayers']);
            $this->assertSame(100000, strlen($results['fixture-5']['game_state']['padding']));
        } finally {
            foreach ($processes as $child) {
                foreach ($child[1] as $pipe) {
                    fclose($pipe);
                }
                proc_terminate($child[0]);
                proc_close($child[0]);
            }
            unlink($path);
        }
    }
}
