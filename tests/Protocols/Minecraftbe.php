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

/**
 * Test Class for Minecraft Bedrock Edition
 *
 * @package GameQ\Tests\Protocols
 */
class Minecraftbe extends Base
{
    /**
     * @dataProvider optionalStatusFields
     */
    public function testOptionalStatusFields(array $optional, array $expected)
    {
        $server = new \GameQ\Server(['type' => 'minecraftbe', 'host' => '127.0.0.1:19132']);
        $fields = array_merge(['MCPE', 'Bedrock fixture', '2225', '1.26.60', '42', '100'], $optional);
        $server->protocol()->packetResponse([$this->statusResponse($fields)]);
        $raw = $server->protocol()->processResponse();
        $result = (new \GameQ\Filters\Normalize())->apply($raw, $server);

        foreach ($expected as $key => $value) {
            $this->assertArrayHasKey($key, $raw);
            $this->assertSame($value, $raw[$key]);
        }
        $this->assertSame('Bedrock fixture', $result['gq_hostname']);
        $this->assertSame('MCPE', $result['gq_gametype']);
        $this->assertSame(42, $result['gq_numplayers']);
        $this->assertSame(100, $result['gq_maxplayers']);
        $this->assertSame($expected['gamemode'], $result['gq_mod']);
        $this->assertSame(1, $result['gq_dedicated']);
        $this->assertSame([], $result['players']);
    }

    public function optionalStatusFields()
    {
        $identifier = '18446744073709551615';
        $cases = [
            'six required fields only' => [[], [null, null, null, null, null, null]],
            'Hive and Galaxite omit numeric mode and ports' => [
                [$identifier, 'Fixture world', 'Survival'],
                [$identifier, 'Fixture world', 'Survival', null, null, null],
            ],
            'zero numeric mode and ports are preserved' => [
                [$identifier, 'Fixture world', 'Survival', '0', '0', '0'],
                [$identifier, 'Fixture world', 'Survival', 0, 0, 0],
            ],
            'complete status preserves optional values' => [
                [$identifier, 'Fixture world', 'Survival', '1', '19132', '19133'],
                [$identifier, 'Fixture world', 'Survival', 1, 19132, 19133],
            ],
        ];
        foreach ($cases as $name => $case) {
            $cases[$name][1] = array_combine(
                ['server_uid', 'motd_line_2', 'gamemode', 'gamemode_numeric', 'port_ipv4', 'port_ipv6'],
                $case[1]
            );
        }

        return $cases;
    }

    public function testRejectsMissingRequiredFields()
    {
        $this->expectException(\GameQ\Exception\Protocol::class);
        $this->expectExceptionMessage('Incomplete RakNet server information.');
        $protocol = new \GameQ\Protocols\Minecraftbe();
        $protocol->packetResponse([$this->statusResponse(['MCPE', 'Incomplete status', '2225', '1.26.60', '42'])]);
        $protocol->processResponse();
    }

    protected function statusResponse(array $fields)
    {
        $status = implode(';', $fields);

        return "\x1c" . str_repeat("\0", 16) . \GameQ\Protocols\Raknet::OFFLINE_MESSAGE_DATA_ID
            . pack('n', strlen($status)) . $status;
    }

    /**
     * Test responses for Minecraft Bedrock Edition
     *
     * @dataProvider loadData
     *
     * @param $responses
     * @param $result
     */
    public function testResponses($responses, $result)
    {
        // Pull the first key off the array this is the server ip:port
        $server = key($result);

        $testResult = $this->queryTest(
            $server,
            'minecraftbe',
            $responses
        );

        $this->assertEquals($result[$server], $testResult);
    }
}
