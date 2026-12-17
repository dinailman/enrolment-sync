<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use CurlHandle;
use CURLFile;
use RuntimeException;

/**
 * The real API on PHP's own web server, started the way docker-compose.yml does.
 */
final readonly class ApiServer
{
    /**
     * @param resource $process
     */
    private function __construct(private mixed $process, private string $url)
    {
    }

    /**
     * @param array<string, string> $environment
     * @param array<string, string> $settings php.ini settings
     */
    public static function start(array $environment, array $settings = []): self
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $options = [];

        foreach ($settings as $name => $value) {
            array_push($options, '-d', "{$name}={$value}");
        }

        $root = dirname(__DIR__, 2);
        $process = proc_open(
            // setsid puts the server and its workers in a process group of their own.
            ['setsid', PHP_BINARY, ...$options, '-S', $address, '-t', "{$root}/public", "{$root}/public/index.php"],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            env_vars: ['PHP_CLI_SERVER_WORKERS' => '4'] + $environment,
        );
        $server = new self($process, "http://{$address}");

        $anyStatus = stream_context_create(['http' => ['ignore_errors' => true]]);

        for ($attempt = 0; $attempt < 200; $attempt++) {
            if (@file_get_contents($server->url, context: $anyStatus)) {
                return $server;
            }

            usleep(20_000);
        }

        throw new RuntimeException('The API did not start');
    }

    public function stop(): void
    {
        // To the whole group (a negative number), because the server doesn't stop its own workers.
        posix_kill(-proc_get_status($this->process)['pid'], 15);
        proc_close($this->process);
    }

    public function get(string $path): HttpResult
    {
        return $this->send($this->request('GET', $path));
    }

    public function post(string $path): HttpResult
    {
        return $this->send($this->request('POST', $path));
    }

    public function upload(string $file, string $name = 'enrolments.csv', string $field = 'file'): HttpResult
    {
        $request = $this->request('POST', '/api/previews');
        curl_setopt($request, CURLOPT_POSTFIELDS, [$field => new CURLFile($file, 'text/csv', $name)]);

        return $this->send($request);
    }

    /**
     * Sends POST requests that overlap.
     *
     * They start a moment apart, because PHP's web server sometimes gives two requests that arrive within
     * the same millisecond to one worker, which then handles them one after the other.
     *
     * @param list<string> $paths
     * @param callable(): void $meanwhile Called once all requests have been sent
     * @return list<HttpResult>
     */
    public function postTogether(array $paths, callable $meanwhile): array
    {
        $requests = array_map(fn (string $path): CurlHandle => $this->request('POST', $path), $paths);
        $multi = curl_multi_init();

        foreach ($requests as $request) {
            curl_multi_add_handle($multi, $request);

            for ($start = microtime(true); microtime(true) - $start < 0.1;) {
                curl_multi_exec($multi, $running);
                curl_multi_select($multi, 0.01);
            }
        }

        $meanwhile();

        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi, 0.02);
        } while ($running > 0);

        return array_map(
            fn (CurlHandle $request): HttpResult => $this->result($request, (string) curl_multi_getcontent($request)),
            $requests,
        );
    }

    private function request(string $method, string $path): CurlHandle
    {
        $request = curl_init($this->url . $path);
        curl_setopt_array($request, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true]);

        return $request;
    }

    private function send(CurlHandle $request): HttpResult
    {
        return $this->result($request, (string) curl_exec($request));
    }

    private function result(CurlHandle $request, string $body): HttpResult
    {
        return new HttpResult(
            curl_getinfo($request, CURLINFO_RESPONSE_CODE),
            (string) curl_getinfo($request, CURLINFO_CONTENT_TYPE),
            $body,
        );
    }
}
