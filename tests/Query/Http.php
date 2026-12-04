<?php
/**
 * This file is part of GameQ.
 *
 * GameQ is free software; you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

namespace GameQ\Tests\Query;

use GameQ\Query\Http as HttpQuery;
use GameQ\Tests\TestBase;

class Http extends TestBase
{
    public function testStalledConnectionsShareTimeout()
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $this->assertNotFalse($listener, $error . ' (' . $errno . ')');
        $address = stream_socket_get_name($listener, false);
        $port = (int)substr(strrchr($address, ':'), 1);
        $request = [
            'host' => '127.0.0.1',
            'port' => $port,
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
            'request' => "GET / HTTP/1.0\r\n\r\n",
        ];
        $start = microtime(true);
        $responses = (new HttpQuery())->requestAll([$request, $request, $request], 1);
        $elapsed = microtime(true) - $start;
        fclose($listener);

        $this->assertLessThan(2.5, $elapsed);
        $this->assertCount(3, $responses);
        foreach ($responses as $response) {
            $this->assertSame('HTTPS request timed out.', $response['error']);
        }
    }

    /**
     * @dataProvider responseData
     */
    public function testResponseFraming($wire, $eof, $expected)
    {
        $method = new \ReflectionMethod(HttpQuery::class, 'parseResponse');
        $method->setAccessible(true);
        $this->assertSame($expected, $method->invoke(new HttpQuery(), $wire, $eof));
    }

    public function responseData()
    {
        return [
            ["HTTP/1.1 200 OK\r\nContent-Length: 3\r\n\r\nabc", false, ['status' => 200, 'body' => 'abc']],
            ["HTTP/1.0 403 Forbidden\r\n\r\nno", true, ['status' => 403, 'body' => 'no']],
            ["HTTP/1.1 200 OK\r\nContent-Length: 4\r\n\r\nabc", false, null],
            ["HTTP/1.1 200 OK\r\nContent-Length: 4\r\n\r\nabc", true, ['error' => 'Truncated HTTPS response.']],
            ["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabc\r\n0\r\n\r\n",
                false, ['status' => 200, 'body' => 'abc']],
            ["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nab",
                false, null],
            ["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabcXX",
                true, ['error' => 'Invalid chunked HTTPS response.']],
            ["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n3\r\nabc\r\n0\r\n",
                true, ['error' => 'Invalid chunked HTTPS response.']],
        ];
    }
}
