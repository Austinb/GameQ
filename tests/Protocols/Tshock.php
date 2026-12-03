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
        return [
            'invalid JSON' => ['{"status":200,}'],
            'error status without optional collections' => ['{"status":403}'],
        ];
    }
}
