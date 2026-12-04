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

class SourcePorts extends \GameQ\Tests\TestBase
{
    /**
     * @dataProvider advertisedPorts
     */
    public function testAdvertisedPorts($port, $tv_port)
    {
        $info = "\xFF\xFF\xFF\xFFI\x11A2S fixture\x00de_dust2\x00cstrike\x00Counter-Strike\x00"
            . pack('vCCC', 10, 1, 16, 0) . "dw\x00\x01v\x00";
        $flags = 0x20;
        $extra = '';
        if ($port !== null) {
            $flags |= 0x80;
            $extra .= pack('v', $port);
        }
        if ($tv_port !== null) {
            $flags |= 0x40;
            $extra .= pack('v', $tv_port) . "SourceTV fixture\x00";
        }
        $info .= chr($flags) . $extra . "fixture-keywords\x00";
        $source = new \GameQ\Protocols\Source();
        $source->packetResponse([$info]);
        $result = $source->processResponse();

        if ($port === null) {
            $this->assertArrayNotHasKey('port', $result);
        } else {
            $this->assertSame($port, $result['port']);
        }
        if ($tv_port === null) {
            $this->assertArrayNotHasKey('sourcetv_port', $result);
            $this->assertArrayNotHasKey('sourcetv_name', $result);
        } else {
            $this->assertSame($tv_port, $result['sourcetv_port']);
            $this->assertSame('SourceTV fixture', $result['sourcetv_name']);
        }
        $this->assertSame('A2S fixture', $result['hostname']);
        $this->assertSame('fixture-keywords', $result['keywords']);
    }

    public function advertisedPorts()
    {
        return [
            'zero and maximum' => [0, 65535],
            'below and at signed boundary' => [32767, 32768],
            'at and below signed boundary' => [32768, 32767],
            'maximum and zero' => [65535, 0],
            'client port only' => [64297, null],
            'SourceTV port only' => [null, 64299],
            'neither port' => [null, null],
        ];
    }
}
