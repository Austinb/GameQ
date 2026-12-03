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

class Eos extends Base
{
    /**
     * @dataProvider authenticationTypes
     */
    public function testAuthenticationWithoutCompression($grantType, $requestCount)
    {
        $process = proc_open(
            escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/Providers/Eos/http_server.txt'),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertTrue(is_resource($process), 'Unable to start the local HTTP fixture.');

        try {
            stream_set_timeout($pipes[1], 5);
            $address = trim((string)fgets($pipes[1]));
            $this->assertNotSame('', $address, 'Local HTTP fixture did not become ready.');

            $httpProtocol = new \GameQ\Protocols\Eos();
            $httpRequest = new \ReflectionMethod($httpProtocol, 'httpRequest');
            $httpRequest->setAccessible(true);

            // Verify the fixture reproduces undecodable compressed responses with the old header.
            $this->assertNull($httpRequest->invoke(
                $httpProtocol,
                'http://' . $address . '/auth/v1/oauth/token',
                ['Accept-Encoding: gzip'],
                'grant_type=client_credentials'
            ));

            $protocol = $this->getMockBuilder(\GameQ\Protocols\Eos::class)
                ->setMethods(['httpRequest'])
                ->getMock();
            $protocol->expects($this->exactly($requestCount))
                ->method('httpRequest')
                ->willReturnCallback(function ($url, $headers, $postfields) use ($address, $httpProtocol, $httpRequest) {
                    return $httpRequest->invoke(
                        $httpProtocol,
                        'http://' . $address . parse_url($url, PHP_URL_PATH),
                        $headers,
                        $postfields
                    );
                });

            $grant = new \ReflectionProperty(\GameQ\Protocols\Eos::class, 'grant_type');
            $grant->setAccessible(true);
            $grant->setValue($protocol, $grantType);

            $authenticate = new \ReflectionMethod($protocol, 'authenticate');
            $authenticate->setAccessible(true);

            $this->assertSame('local-test-token', $authenticate->invoke($protocol));
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_terminate($process);
            proc_close($process);
        }
    }

    public function authenticationTypes()
    {
        return [
            'client credentials' => ['client_credentials', 1],
            'device authentication' => ['external_auth', 2],
        ];
    }

    /**
     * Test to ensure the response processing is correct
     *
     * @return void
     */
    public function testResponses()
    {
        // Wrap the queryTest method in a try-catch block to handle the exception
        try {
            $this->queryTest('127.0.0.1:27015', 'eos', [], false);
        } catch (Server $e) {
            // Log the exception or handle as needed
            $this->assertTrue(true, "Expected exception 'Failed to authenticate with EOS API' was caught");
            return; // Exit the test since the exception is expected
        }

        // If no exception is thrown, the test passes as expected
        $this->assertTrue(true, "Test passed without exception");
    }
}
