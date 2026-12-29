<?php

namespace FriendsOfRedaxo\SearchIt\Helper;

use rex_socket_exception;
use rex_socket_response;

/**
 * Makes the timeout of rex_socket effective for indexing requests.
 *
 * The core sets the timeout on the stream, but rex_socket_response reads the header in a loop that only ends at
 * EOF: after a timeout it just starts the next read. If the website does not answer because all PHP processes are
 * busy, the indexing process would wait forever - and occupy a PHP process itself while doing so.
 *
 * Here the timeout limits the whole request (connection and response are each limited to it). The response is read
 * completely before it is handed over, for the caller nothing changes.
 */
trait EffectiveTimeout
{
    protected function openConnection()
    {
        // the core uses default_socket_timeout (usually 60 seconds) for connecting
        $previous = ini_set('default_socket_timeout', (string) $this->timeout);
        try {
            parent::openConnection();
        } finally {
            if ($previous !== false) {
                ini_set('default_socket_timeout', $previous);
            }
        }
    }

    protected function writeRequest($method, $path, array $headers = [], $data = '')
    {
        // indexing only uses GET, and CONNECT for HTTPS through a proxy: there the connection stays open after the header
        if ($method !== 'GET' && $method !== 'CONNECT') {
            return parent::writeRequest($method, $path, $headers, $data);
        }

        $lines = [$method . ' ' . $path . ' HTTP/1.1'];
        foreach ($headers as $key => $value) {
            $lines[] = $key . ': ' . $value;
        }
        fwrite($this->stream, implode("\r\n", str_replace(["\r", "\n"], '', $lines)) . "\r\n\r\n");

        $deadline = microtime(true) + $this->timeout;
        $response = fopen('php://temp', 'w+b');
        while (!feof($this->stream)) {
            $remaining = max(0.001, $deadline - microtime(true));
            stream_set_timeout($this->stream, (int) $remaining, (int) (fmod($remaining, 1) * 1_000_000));
            $chunk = $method === 'CONNECT' ? fgets($this->stream) : fread($this->stream, 8192);
            if (stream_get_meta_data($this->stream)['timed_out'] || microtime(true) > $deadline) {
                fclose($this->stream);
                throw new rex_socket_exception('Timeout!');
            }
            if ($chunk === false) {
                break;
            }
            fwrite($response, $chunk);
            if ($method === 'CONNECT' && rtrim($chunk) === '') {
                break;
            }
        }
        if ($method === 'CONNECT') {
            stream_set_timeout($this->stream, $this->timeout);
        } else {
            fclose($this->stream);
        }
        rewind($response);

        return new rex_socket_response($response);
    }
}
