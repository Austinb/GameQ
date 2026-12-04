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

/**
 * rFactor 2 uses the client port plus 2 as its default query port.
 * Set the query_port option if the server uses a different query port.
 * Previously, rfactor2 queried the host port directly. If the host contained
 * the query port, use the client port as the host and set query_port explicitly.
 *
 * @package GameQ\Protocols
 * @author Austin Bischoff <austin@codebeard.com>
 * @author Jesse Lukas <eranio@g-one.org>
 */
class Rfactor2 extends Source
{
    /**
     * String name of this protocol class
     *
     * @var string
     */
    protected $name = 'rfactor2';

    /**
     * Longer string name of this protocol class
     *
     * @var string
     */
    protected $name_long = "rFactor2";

    /**
     * @var int
     */
    protected $port_diff = 2;
}
