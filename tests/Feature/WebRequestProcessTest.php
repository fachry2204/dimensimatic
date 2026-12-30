<?php

namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Tests\TestCase;

class WebRequestProcessTest extends TestCase
{
    public function test_windows_tools_work_from_a_web_request(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') $this->markTestSkipped('Windows only.');
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $server = new Process([PHP_BINARY, '-S', $address, base_path('tests/Fixtures/web-process-router.php')], base_path());
        $server->start();
        try {
            for ($i = 0, $body = false; $body === false && $i < 50; $i++) {
                usleep(200_000);
                $body = @file_get_contents('http://'.$address.'/');
            }
            $this->assertSame('{"exit":0,"found":true}', $body, $server->getErrorOutput());
        } finally {
            $server->stop(0);
        }
    }
}
