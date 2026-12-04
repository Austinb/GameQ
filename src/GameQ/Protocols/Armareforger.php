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

namespace GameQ\Protocols;

use GameQ\Buffer;

/**
 * Arma Reforger A2S protocol.
 *
 * The query port is configured independently of the game port.
 *
 * @package GameQ\Protocols
 */
class Armareforger extends Source
{
    /**
     * Reforger's player response contains placeholder records rather than player details.
     *
     * @var array
     */
    protected $packets = [
        self::PACKET_CHALLENGE => "\xFF\xFF\xFF\xFF\x56\x00\x00\x00\x00",
        self::PACKET_DETAILS => self::A2S_INFO_REQUEST,
        self::PACKET_RULES => "\xFF\xFF\xFF\xFF\x56%s",
    ];

    /**
     * @var string
     */
    protected $name = 'armareforger';

    /**
     * @var string
     */
    protected $name_long = 'Arma Reforger';

    /**
     * @var null|string
     */
    protected $join_link = null;

    /**
     * @param int $clientPort
     * @return int
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function findQueryPort($clientPort)
    {
        return 17777;
    }

    /**
     * Reforger encodes the advertised A2S port in network byte order.
     *
     * @param Buffer $buffer
     * @return array
     * @throws \GameQ\Exception\Protocol
     */
    protected function processDetails(Buffer $buffer)
    {
        $result = parent::processDetails($buffer);
        if (isset($result['port'])) {
            $result['port'] = (($result['port'] & 0xFF) << 8) | ($result['port'] >> 8);
        }

        return $result;
    }

    /**
     * A direct RULES reply means the preliminary request needed no challenge.
     *
     * @param Buffer $challenge_buffer
     * @return bool
     * @throws \GameQ\Exception\Protocol
     */
    public function challengeParseAndApply(Buffer $challenge_buffer)
    {
        if ($challenge_buffer->lookAhead(5) === "\xFF\xFF\xFF\xFFE") {
            return $this->challengeApply("\x00\x00\x00\x00");
        }

        return parent::challengeParseAndApply($challenge_buffer);
    }
}
