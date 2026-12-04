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

namespace GameQ\Tests\Filters;

/**
 * Class for testing Normalize filter
 *
 * @package GameQ\Tests\Filters
 */
class Normalize extends Base
{
    /**
     * Test the filter for Normalize
     *
     * @dataProvider loadData
     *
     * @param $protocol
     * @param $raw
     * @param $filtered
     */
    public function testFiltered($protocol, $raw, $filtered)
    {
        // Pop the key from the raw response
        $host = key($raw);

        // Create a mock server
        $server = $this->getMockBuilder('\GameQ\Server')
            ->setConstructorArgs([
                [
                    \GameQ\Server::SERVER_HOST => $host,
                    \GameQ\Server::SERVER_TYPE => $protocol,
                ],
            ])
            ->enableProxyingToOriginalMethods()
            ->getMock();

        // Create a mock filter
        $filter = $this->getMockBuilder('\GameQ\Filters\Normalize')
            ->enableProxyingToOriginalMethods()
            ->getMock();

        $this->assertEquals($filtered[$host], $filter->apply($raw[$host], $server));
    }

    /**
     * @dataProvider protocolResponses
     */
    public function testProtocolNormalization($type, array $responses, $gametype, $mod)
    {
        $server = new \GameQ\Server(['type' => $type, 'host' => '127.0.0.1:28960']);
        $protocol = $server->protocol();
        $protocol->packetResponse($responses);
        $raw = $protocol->processResponse();
        $filter = new \GameQ\Filters\Normalize();
        $result = $filter->apply($raw, $server);

        $this->assertSame($gametype, $result['gq_gametype']);
        $this->assertSame($mod, $result['gq_mod']);
        $this->assertSame(
            isset($raw['sv_hostname']) ? $raw['sv_hostname'] : $raw['hostname'],
            $result['gq_hostname']
        );
        $this->assertSame(isset($raw['mapname']) ? $raw['mapname'] : $raw['map'], $result['gq_mapname']);
        if (isset($raw['players'][0])) {
            $this->assertSame($raw['players'][0]['name'], $result['players'][0]['gq_name']);
            $this->assertSame(
                isset($raw['players'][0]['frags']) ? $raw['players'][0]['frags'] : $raw['players'][0]['score'],
                $result['players'][0]['gq_score']
            );
        }
    }

    public function protocolResponses()
    {
        $cases = [
            'CoD team deathmatch without a mod' => ['cod', 1, 'tdm', null],
            'CoD search and destroy without a mod' => ['cod', 2, 'sd', null],
            'CoD2 mod label takes priority over directory' => ['cod2', 1, 'tdm', 'IAF Custom eXtreme+'],
            'CoD2 custom mode and mod label' => ['cod2', 2, 'ctfb', '^3e^1X^3treme^2+^8'],
            'CoD4 preserves the advertised mod label' => ['cod4', 1, 'war', 'N/A'],
            'CoD4 domination without a mod' => ['cod4', 2, 'dom', null],
            'CoD UO base assault without a mod' => ['coduo', 1, 'bas', null],
            'CoD UO capture the flag without a mod' => ['coduo', 2, 'ctf', null],
            'CoD UO older protocol without a mod' => ['coduo', 3, 'bas', null],
            'CoD UO falls back to the mod directory' => ['coduo', 4, 'zomrotu', 'modsrotuv1'],
            'MW2 without a mod' => ['codmw2', 1, 'war', null],
            'MW2 falls back to the mod directory' => ['codmw2', 2, 'dm', 'mods/c32mapvote'],
            'MW2 older protocol without a mod' => ['codmw2', 3, 'war', null],
            'Quake3 stock normalization stays unchanged' => ['quake3', 1, 'baseq3', '0'],
            'Quake3 mod normalization stays unchanged' => ['quake3', 2, 'NoGhost', '4'],
            'Enemy Territory normalization stays unchanged' => ['et', 1, 'jaymod', '2'],
            'Source-based MW3 stays unchanged' => ['codmw3', 1, 'MW3 Game Description', 'modernwarfare3'],
        ];
        foreach ($cases as $name => $case) {
            $path = __DIR__ . '/../Protocols/Providers/' . ucfirst($case[0]) . '/' . $case[1] . '_response.txt';
            $cases[$name][1] = explode(PHP_EOL . '||' . PHP_EOL, file_get_contents($path));
        }
        $cases['World at War synthetic response'] = [
            'codwaw',
            [
                "\xFF\xFF\xFF\xFFstatusResponse\x0A"
                . "\\gamename\\Call of Duty: World at War\\g_gametype\\tdm\\fs_game\\mods/fixture"
                . "\\sv_hostname\\WaW fixture\\mapname\\mp_fixture\\sv_maxclients\\16\x0A"
                . "7 42 \"Fixture Player\"\x0A",
            ],
            'tdm',
            'mods/fixture',
        ];

        return $cases;
    }

    /**
     * @dataProvider minecraftResponses
     */
    public function testMinecraftNormalization($type, array $responses, array $mapping)
    {
        $server = new \GameQ\Server(['type' => $type, 'host' => '127.0.0.1:19132']);
        $server->protocol()->packetResponse($responses);
        $raw = $server->protocol()->processResponse();
        $result = (new \GameQ\Filters\Normalize())->apply($raw, $server);

        foreach ($mapping as $target => $source) {
            $this->assertSame($raw[$source], $result['gq_' . $target]);
        }
        $this->assertCount(isset($raw['players']) ? count($raw['players']) : 0, $result['players']);
        foreach ($result['players'] as $player) {
            $this->assertSame($player['player'], $player['gq_name']);
        }
    }

    public function minecraftResponses()
    {
        $queryMapping = [
            'hostname' => 'hostname', 'gametype' => 'game_id', 'mapname' => 'map',
            'numplayers' => 'numplayers', 'maxplayers' => 'maxplayers',
        ];
        $cases = [
            'Java Query keeps player and summary normalization' => ['minecraft', 'Minecraft/1', $queryMapping],
            'legacy PE keeps player and summary normalization' => ['minecraftpe', 'Minecraftpe/1', $queryMapping],
            'Bedrock without ports keeps summary normalization' => [
                'minecraftbe', 'Minecraftbe/3',
                [
                    'hostname' => 'motd_line_1', 'gametype' => 'edition', 'mod' => 'gamemode',
                    'numplayers' => 'num_players', 'maxplayers' => 'max_players',
                ],
            ],
        ];
        foreach ($cases as $name => $case) {
            $path = __DIR__ . '/../Protocols/Providers/' . $case[1] . '_response.txt';
            $cases[$name][1] = explode(PHP_EOL . '||' . PHP_EOL, file_get_contents($path));
        }

        return $cases;
    }

    /**
     * @dataProvider minecraftEncodings
     */
    public function testMinecraftQueryEncoding($type, $encoding)
    {
        $hostname = "GameQ \xC2\xA76Minecraft \xC3\xA9";
        $map = "caf\xC3\xA9";
        $plugins = "Fixture: plugin-\xC3\xA9";
        $details = [
            'hostname', iconv('UTF-8', $encoding, $hostname),
            'game_id', 'MINECRAFT', 'map', iconv('UTF-8', $encoding, $map),
            'plugins', iconv('UTF-8', $encoding, $plugins), 'numplayers', '1', 'maxplayers', '20',
        ];
        $response = "\x00\x10\x20\x30\x40splitnum\x00\x80\x00"
            . implode("\0", $details) . "\x00\x00\x01player_\x00\x00FixturePlayer\x00\x00";
        $server = new \GameQ\Server(['type' => $type, 'host' => '127.0.0.1:25565']);
        $server->protocol()->packetResponse([$response]);
        $raw = $server->protocol()->processResponse();
        $result = (new \GameQ\Filters\Normalize())->apply($raw, $server);

        $this->assertSame($hostname, $raw['hostname']);
        $this->assertSame($hostname, $result['gq_hostname']);
        $this->assertSame($map, $raw['map']);
        $this->assertSame($map, $result['gq_mapname']);
        $this->assertSame($plugins, $raw['plugins']);
        $this->assertSame('1', $result['gq_numplayers']);
        $this->assertSame('20', $result['gq_maxplayers']);
        $this->assertSame('FixturePlayer', $result['players'][0]['gq_name']);
    }

    public function minecraftEncodings()
    {
        return [
            'Java UTF-8 details' => ['minecraft', 'UTF-8'],
            'legacy Java ISO-8859-1 details' => ['minecraft', 'ISO-8859-1'],
            'Pocket Edition UTF-8 details' => ['minecraftpe', 'UTF-8'],
            'legacy Pocket Edition ISO-8859-1 details' => ['minecraftpe', 'ISO-8859-1'],
        ];
    }

    /**
     * Test for empty data pass to filter
     */
    public function testEmpty()
    {
        // Create a mock server
        $server = $this->getMockBuilder('\GameQ\Server')
            ->setConstructorArgs([
                [
                    \GameQ\Server::SERVER_HOST => '127.0.0.1:27015',
                    \GameQ\Server::SERVER_TYPE => 'css',
                ],
            ])
            ->enableProxyingToOriginalMethods()
            ->getMock();

        // Create a mock filter
        $filter = $this->getMockBuilder('\GameQ\Filters\Normalize')
            ->enableProxyingToOriginalMethods()
            ->getMock();

        $this->assertEmpty($filter->apply([], $server));
    }
}
