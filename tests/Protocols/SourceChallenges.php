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

use GameQ\Buffer;
use GameQ\Protocol;
use GameQ\Protocols\Source as SourceProtocol;

class SourceChallenges extends Base
{
    /**
     * @dataProvider challengeReplies
     */
    public function testFollowUpOnlyUnansweredRequests($protocol_class, array $responses, array $expected)
    {
        $protocol = new $protocol_class();
        $protocol->challengeParseAndApply(new Buffer("\xFF\xFF\xFF\xFF\x41old!"));
        $packets = $protocol->getPacket();

        $this->assertSame($expected, $protocol->getFollowUpPackets($responses));
        $this->assertSame($packets, $protocol->getPacket(), 'Follow-ups must not rewrite the initial request templates.');
    }

    public function challengeReplies()
    {
        $compressed = require __DIR__ . '/Fixtures/Source/CompressedRules.php';
        $header = "\xFF\xFF\xFF\xFF";
        $token = "\x05%s\x08";
        $replies = [
            $header . "I\x11A2S fixture\x00de_dust2\x00cstrike\x00Counter-Strike\x00"
                . pack('vCCC', 10, 1, 16, 0) . "dw\x00\x01v\x00",
            $header . "D\x00",
            $header . "E\x00\x00",
        ];
        $requests = [
            Protocol::PACKET_DETAILS => SourceProtocol::A2S_INFO_REQUEST . $token,
            Protocol::PACKET_PLAYERS => $header . 'U' . $token,
            Protocol::PACKET_RULES => $header . 'V' . $token,
        ];
        $cases = [];
        for ($mask = 0; $mask < 8; ++$mask) {
            $responses = [$header . 'Aold!', $header . 'A' . $token];
            $expected = $requests;
            foreach (array_keys($requests) as $index => $type) {
                if ($mask & (1 << $index)) {
                    $responses[] = $replies[$index];
                    unset($expected[$type]);
                }
            }
            $cases['completed reply mask ' . $mask] = [SourceProtocol::class, $responses, $expected];
        }
        $cases['silence alone does not resend players or rules'] = [SourceProtocol::class, [$replies[0]], []];
        $cases['compressed rules already answered'] = [
            SourceProtocol::class,
            array_merge([$header . 'A' . $token, $replies[0]], array_reverse($compressed['packets'])),
            [Protocol::PACKET_PLAYERS => $requests[Protocol::PACKET_PLAYERS]],
        ];
        $cases['legacy WON requests are not A2S requests'] = [
            \GameQ\Protocols\Won::class, [$header . 'A' . $token], [],
        ];

        return $cases;
    }
}
