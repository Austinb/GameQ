<?php
/**
 * This file is part of GameQ.
 *
 * GameQ is free software; you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

namespace GameQ\Query;

/**
 * Concurrent HTTPS requests using nonblocking PHP streams.
 */
class Http
{
    const MAX_RESPONSE_SIZE = 16777216;

    /**
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     * @SuppressWarnings(PHPMD.NPathComplexity)
     *
     * @param array $requests
     * @param int|float $timeout
     * @return array
     */
    public function requestAll(array $requests, $timeout)
    {
        $deadline = microtime(true) + max(0, $timeout);
        $pending = [];
        $results = [];
        foreach ($requests as $id => $request) {
            $ssl = $request['ssl'];
            if (!isset($ssl['peer_name'])) {
                $ssl['peer_name'] = trim($request['host'], '[]');
            }
            $context = stream_context_create(['ssl' => $ssl]);
            $errno = 0;
            $errstr = '';
            $socket = @stream_socket_client(
                sprintf('tcp://%s:%d', $request['host'], $request['port']),
                $errno,
                $errstr,
                0,
                STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT,
                $context
            );
            if ($socket === false) {
                $results[$id] = ['error' => 'Connection failed.'];
                continue;
            }
            stream_set_blocking($socket, false);
            $pending[$id] = [
                'socket' => $socket,
                'phase' => 'tls',
                'request' => $request['request'],
                'data' => '',
            ];
        }

        while (!empty($pending) && microtime(true) < $deadline) {
            $read = [];
            $write = [];
            foreach ($pending as $item) {
                if ($item['phase'] !== 'write') {
                    $read[] = $item['socket'];
                }
                if ($item['phase'] !== 'read') {
                    $write[] = $item['socket'];
                }
            }
            $except = null;
            $remaining = max(0, $deadline - microtime(true));
            $seconds = (int)$remaining;
            $microseconds = (int)(($remaining - $seconds) * 1000000);
            $selected = @stream_select($read, $write, $except, $seconds, $microseconds);
            if ($selected === false) {
                foreach ($pending as $id => $item) {
                    $results[$id] = ['error' => 'Unable to select HTTPS sockets.'];
                    fclose($item['socket']);
                }
                return $results;
            }
            if ($selected === 0) {
                break;
            }

            $readyRead = [];
            foreach ($read as $socket) {
                $readyRead[(int)$socket] = true;
            }
            $readyWrite = [];
            foreach ($write as $socket) {
                $readyWrite[(int)$socket] = true;
            }
            $waitingTls = false;
            $waitingWrite = false;
            foreach ($pending as $id => &$item) {
                $socket = $item['socket'];
                $socketId = (int)$socket;
                if ($item['phase'] === 'tls' && (isset($readyRead[$socketId]) || isset($readyWrite[$socketId]))) {
                    // PHP 5.6's TLS_CLIENT includes only TLS 1.0.
                    $methods = STREAM_CRYPTO_METHOD_TLS_CLIENT
                        | STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
                    $crypto = @stream_socket_enable_crypto($socket, true, $methods);
                    if ($crypto === false) {
                        $results[$id] = ['error' => 'TLS connection failed.'];
                    } elseif ($crypto === true) {
                        $item['phase'] = 'write';
                    } else {
                        $waitingTls = true;
                    }
                }
                if ($item['phase'] === 'write' && isset($readyWrite[$socketId])) {
                    $written = @fwrite($socket, $item['request']);
                    if ($written === false || ($written === 0 && feof($socket))) {
                        $results[$id] = ['error' => 'HTTPS request write failed.'];
                    } else {
                        $item['request'] = $written >= strlen($item['request'])
                            ? '' : substr($item['request'], $written);
                        if ($item['request'] === '') {
                            $item['phase'] = 'read';
                        } elseif ($written === 0) {
                            $waitingWrite = true;
                        }
                    }
                }
                if ($item['phase'] === 'read' && isset($readyRead[$socketId])) {
                    do {
                        $data = @fread($socket, 32768);
                        if ($data === false) {
                            $results[$id] = ['error' => 'HTTPS response read failed.'];
                        } else {
                            $item['data'] .= $data;
                            if (strlen($item['data']) > self::MAX_RESPONSE_SIZE) {
                                $results[$id] = ['error' => 'HTTPS response is too large.'];
                            } else {
                                $response = $this->parseResponse($item['data'], feof($socket));
                                if ($response !== null) {
                                    $results[$id] = $response;
                                }
                            }
                        }
                    } while ($data !== false && $data !== '' && !isset($results[$id])
                        && microtime(true) < $deadline);
                }
                if (isset($results[$id])) {
                    fclose($socket);
                    unset($pending[$id]);
                }
            }
            unset($item);
            // A TLS operation may need input while its socket remains writable.
            if ($waitingTls || $waitingWrite) {
                usleep(1000);
            }
        }
        foreach ($pending as $id => $item) {
            fclose($item['socket']);
            $results[$id] = ['error' => 'HTTPS request timed out.'];
        }

        return $results;
    }

    /**
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     * @SuppressWarnings(PHPMD.NPathComplexity)
     *
     * @param string $data
     * @param bool $eof
     * @return array|null
     */
    private function parseResponse($data, $eof)
    {
        $end = strpos($data, "\r\n\r\n");
        if ($end === false) {
            return $eof ? ['error' => 'Invalid HTTPS response headers.'] : null;
        }
        $lines = explode("\r\n", substr($data, 0, $end));
        if (!preg_match('/^HTTP\/\d+\.\d+ (\d{3})(?:\s|$)/', array_shift($lines), $status)) {
            return ['error' => 'Invalid HTTPS status.'];
        }
        $length = null;
        $chunked = false;
        foreach ($lines as $line) {
            if (preg_match('/^Content-Length:\s*(\d+)\s*$/i', $line, $match)) {
                if ($length !== null && $length !== $match[1]) {
                    return ['error' => 'Invalid HTTPS response length.'];
                }
                $length = $match[1];
            } elseif (preg_match('/^Transfer-Encoding:\s*(.+)$/i', $line, $match)) {
                $chunked = strtolower(trim($match[1])) === 'chunked';
            }
        }
        $body = substr($data, $end + 4);
        if ($chunked) {
            $body = $this->decodeChunks($body);
            if ($body === null) {
                return $eof ? ['error' => 'Invalid chunked HTTPS response.'] : null;
            }
        } elseif ($length !== null) {
            if ((float)$length > self::MAX_RESPONSE_SIZE) {
                return ['error' => 'HTTPS response is too large.'];
            }
            if (strlen($body) < (int)$length) {
                return $eof ? ['error' => 'Truncated HTTPS response.'] : null;
            }
            $body = substr($body, 0, (int)$length);
        } elseif (!$eof) {
            return null;
        }

        return ['status' => (int)$status[1], 'body' => $body];
    }

    /**
     * @param string $data
     * @return string|null
     */
    private function decodeChunks($data)
    {
        $body = '';
        while (true) {
            $end = strpos($data, "\r\n");
            if ($end === false || !preg_match('/^([0-9a-f]+)(?:;[^\r\n]*)?$/i', substr($data, 0, $end), $match)) {
                return null;
            }
            $length = hexdec($match[1]);
            if ($length > self::MAX_RESPONSE_SIZE) {
                return null;
            }
            $data = substr($data, $end + 2);
            if ($length === 0) {
                return substr($data, 0, 2) === "\r\n" || strpos($data, "\r\n\r\n") !== false ? $body : null;
            }
            if (!$this->hasCompleteChunk($data, $length)) {
                return null;
            }
            $body .= substr($data, 0, $length);
            $data = substr($data, $length + 2);
        }
    }

    /**
     * @param string $data
     * @param int $length
     * @return bool
     */
    private function hasCompleteChunk($data, $length)
    {
        return strlen($data) >= $length + 2 && substr($data, $length, 2) === "\r\n";
    }
}
