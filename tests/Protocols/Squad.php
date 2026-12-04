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
use GameQ\Server;
use GameQ\Tests\Protocols\Fixtures\Eos\SquadProtocol;

/**
 * Test Class for Squad
 *
 * @package GameQ\Tests\Protocols
 */
class Squad extends Base
{
    /**
     * Test responses for Squad
     *
     * @dataProvider loadData
     *
     * @param $responses
     * @param $result
     */
    public function testLegacySourceResponses($responses, $result)
    {
        // Pull the first key off the array this is the server ip:port
        $server = key($result);

        $expected = $result[$server];
        $expected['gq_type'] = 'source';
        $expected['gq_name'] = 'Source Server';
        $testResult = $this->queryTest(
            $server,
            'source',
            $responses,
            false,
            ['query_port' => $expected['gq_port_query']]
        );

        $this->assertEqualsDelta($expected, $testResult, 0.000000001);
    }

    public function testEosQueryAndSessionSelection()
    {
        $server = $this->makeServer();
        $protocol = new SquadProtocol($this->credentials(), [
            ['access_token' => 'device-token'],
            ['access_token' => 'auth-token'],
            ['sessions' => [
                $this->session('0.0.0.0:7788', 7788),
                $this->session('0.0.0.0:9999', 7787),
            ]],
        ]);
        $protocol->beforeSend($server);
        $result = $protocol->processResponse();
        $normalized = (new \GameQ\Filters\Normalize())->apply($result, $server);

        $this->assertSame('Squad test', $normalized['gq_hostname']);
        $this->assertSame('TestMap', $normalized['gq_mapname']);
        $this->assertSame(76, $normalized['gq_numplayers']);
        $this->assertSame(100, $normalized['gq_maxplayers']);
        $this->assertFalse($normalized['gq_password']);
        $this->assertSame('test-version', $result['version']);
        $this->assertSame('test-team', $result['rules']['TEAMONE_s']);
        $this->assertSame([], $normalized['players']);
        $this->assertSame(7787, $server->portQuery());
        $this->assertSame('eos', $server->protocol()->getProtocol());
        $this->assertCount(1, $protocol->packetResponse());
        $this->assertFalse(strpos($protocol->packetResponse()[0], 'token'));
        $this->assertSame('deviceModel=PC', $protocol->requests[0]['body']);
        $this->assertNotFalse(strpos($protocol->requests[1]['body'], 'grant_type=external_auth'));
        $this->assertNotFalse(strpos($protocol->requests[1]['body'], 'external_auth_token=device-token'));
        $query = json_decode($protocol->requests[2]['body'], true);
        $this->assertSame('attributes.ADDRESS_s', $query['criteria'][0]['key']);
        $this->assertSame('192.0.2.1', $query['criteria'][0]['value']);
    }

    /**
     * @dataProvider boundAddresses
     */
    public function testBoundAddressMatchesGamePort($bound)
    {
        $protocol = new SquadProtocol($this->credentials(), [
            ['access_token' => 'device-token'],
            ['access_token' => 'auth-token'],
            ['sessions' => [$this->session($bound, null)]],
        ]);
        $protocol->beforeSend($this->makeServer());
        $this->assertSame('Squad test', $protocol->processResponse()['hostname']);
    }

    public function boundAddresses()
    {
        return [['192.0.2.1:7787'], ['0.0.0.0:7787']];
    }

    public function testMissingCredentialsFailExplicitly()
    {
        $protocol = new \GameQ\Protocols\Squad();
        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('eos_client_id');
        $protocol->beforeSend($this->makeServer());
    }

    public function testAuthFailureHidesTokens()
    {
        $protocol = new SquadProtocol($this->credentials(), [
            ['access_token' => 'device-token'],
            ['error' => 'invalid_client'],
        ]);
        try {
            $protocol->beforeSend($this->makeServer());
            $this->fail('Expected authentication to fail.');
        } catch (ProtocolException $exception) {
            $this->assertSame('Squad EOS authentication failed.', $exception->getMessage());
            $this->assertSame([], $protocol->packetResponse());
        }
    }

    public function testDeviceAuthFailureIsExplicit()
    {
        $protocol = new SquadProtocol($this->credentials(), [['error' => 'invalid_client']]);
        try {
            $protocol->beforeSend($this->makeServer());
            $this->fail('Expected device authentication to fail.');
        } catch (ProtocolException $exception) {
            $this->assertSame('Squad EOS device authentication failed.', $exception->getMessage());
            $this->assertSame([], $protocol->packetResponse());
        }
    }

    public function testMatchmakingFailureIsExplicit()
    {
        $protocol = new SquadProtocol($this->credentials(), [
            ['access_token' => 'device-token'],
            ['access_token' => 'auth-token'],
            ['error' => 'not_authorized'],
        ]);
        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('matchmaking request failed');
        $protocol->beforeSend($this->makeServer());
    }

    public function testDifferentPortIsNotSelected()
    {
        $protocol = new SquadProtocol($this->credentials(), [
            ['access_token' => 'device-token'],
            ['access_token' => 'auth-token'],
            ['sessions' => [$this->session('0.0.0.0:7788', 7788)]],
        ]);
        $protocol->beforeSend($this->makeServer());
        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('specified game port');
        $protocol->processResponse();
    }

    public function testDifferentAddressIsNotSelected()
    {
        $session = $this->session('0.0.0.0:7787', 7787);
        $session['attributes']['ADDRESS_s'] = '192.0.2.2';
        $protocol = new SquadProtocol($this->credentials(), [
            ['access_token' => 'device-token'],
            ['access_token' => 'auth-token'],
            ['sessions' => [$session]],
        ]);
        $protocol->beforeSend($this->makeServer());
        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('specified game port');
        $protocol->processResponse();
    }

    public function testSeparateQueryPortIsRejected()
    {
        $server = new Server([
            'type' => 'squad',
            'host' => '192.0.2.1:7787',
            'options' => ['query_port' => 27165] + $this->credentials(),
        ]);
        $protocol = new SquadProtocol($this->credentials(), []);
        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('game port');
        $protocol->beforeSend($server);
    }

    public function testRepeatedQueriesReplaceResponse()
    {
        $first = $this->session('0.0.0.0:7787', 7787);
        $second = $first;
        $second['totalPlayers'] = 0;
        $protocol = new SquadProtocol($this->credentials(), [
            ['access_token' => 'device-token'],
            ['access_token' => 'auth-token'],
            ['sessions' => [$first]],
            ['access_token' => 'device-token'],
            ['access_token' => 'auth-token'],
            ['sessions' => [$second]],
        ]);
        $server = $this->makeServer();
        $protocol->beforeSend($server);
        $this->assertSame(76, $protocol->processResponse()['numplayers']);
        $protocol->beforeSend($server);
        $this->assertSame(0, $protocol->processResponse()['numplayers']);
        $this->assertCount(1, $protocol->packetResponse());
    }

    private function credentials()
    {
        return ['eos_client_id' => 'test-client', 'eos_client_secret' => 'test-secret'];
    }

    private function makeServer()
    {
        return new Server(['type' => 'squad', 'host' => '192.0.2.1:7787', 'options' => $this->credentials()]);
    }

    private function session($bound, $port)
    {
        return [
            'attributes' => [
                'ADDRESSBOUND_s' => $bound,
                'GAMESERVER_PORT_l' => $port,
                'SERVERNAME_s' => 'Squad test',
                'MAPNAME_s' => 'TestMap',
                'PASSWORD_b' => false,
                'GAMEVERSION_s' => 'test-version',
                'TEAMONE_s' => 'test-team',
            ],
            'settings' => ['maxPublicPlayers' => 100],
            'totalPlayers' => 76,
        ];
    }
}
