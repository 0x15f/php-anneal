<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';

use Elide\Support\Filesystem;

if (! extension_loaded('curl')) {
    throw new RuntimeException('The socket benchmark requires the PHP curl extension.');
}

// Real TCP transport around a single persistent Laravel kernel, not FPM or Octane.
$smoke = in_array('--smoke', $argv, true);
$diagnostics = in_array('--diagnostics', $argv, true);
$options = ['mode' => 'stock', 'pairs' => $smoke ? 2 : 20, 'requests' => $smoke ? 16 : 5000, 'concurrency' => $smoke ? 2 : 8, 'warmup' => $smoke ? 8 : 256];
foreach ($argv as $argument) {
    if (preg_match('/^--(mode|pairs|requests|concurrency|warmup)=(.+)$/', $argument, $match)) {
        $options[$match[1]] = $match[1] === 'mode' ? $match[2] : filter_var($match[2], FILTER_VALIDATE_INT);
    }
}
if (! in_array($options['mode'], ['constructors', 'guarded', 'stock', 'immutable', 'stages', 'pure', 'instances', 'di-only'], true)) {
    throw new InvalidArgumentException('Choose a compiled application benchmark mode.');
}
foreach (['pairs', 'requests', 'concurrency', 'warmup'] as $key) {
    if (! is_int($options[$key]) || $options[$key] < 1) {
        throw new InvalidArgumentException($key.' must be a positive integer.');
    }
}
$command = [PHP_BINARY];
foreach (['opcache.enable_cli', 'opcache.jit', 'opcache.jit_buffer_size'] as $setting) {
    $command = [...$command, '-d', $setting.'='.ini_get($setting)];
}
$command = [...$command, '-d', 'opcache.file_update_protection=0'];
$root = null;
$worker = null;
$pipes = [];
try {
    $export = proc_open([...$command, __DIR__.'/application.php', '--cached-graphs', '--export-fixture'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $exportPipes);
    if (! is_resource($export)) {
        throw new RuntimeException('Could not export the synthetic application fixture.');
    }
    $output = stream_get_contents($exportPipes[1]);
    $error = stream_get_contents($exportPipes[2]);
    fclose($exportPipes[1]);
    fclose($exportPipes[2]);
    if (proc_close($export) !== 0 || $error !== '') {
        throw new RuntimeException('Fixture export failed: '.$error.$output);
    }
    $candidate = realpath(trim($output));
    $temporaryDirectory = realpath(sys_get_temp_dir());
    if ($candidate === false || $temporaryDirectory === false || dirname($candidate) !== $temporaryDirectory
        || ! preg_match('/^elide-application-benchmark-[a-f0-9]{12}$/', basename($candidate)) || ! is_file($candidate.'/run.php')) {
        throw new RuntimeException('Fixture export returned an unexpected path.');
    }
    $root = $candidate;
    $run = file_get_contents($root.'/run.php');
    $boundary = strpos($run, '$samples = [];');
    if ($boundary === false || substr_count($run, '$samples = [];') !== 1) {
        throw new RuntimeException('Application fixture bootstrap boundary changed.');
    }
    $server = substr($run, 0, $boundary).<<<'SERVER'

// The transport is harness infrastructure; report startup failures to stderr.
restore_error_handler();
restore_exception_handler();
$listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($listener === false) { throw new RuntimeException('Loopback bind failed: '.$error); }
stream_set_blocking($listener, false);
$status = opcache_get_status(false);
echo json_encode(['address' => stream_socket_get_name($listener, false), 'php' => PHP_VERSION, 'laravel' => \Composer\InstalledVersions::getPrettyVersion('laravel/framework'), 'runtime_flags' => array_combine(['opcache.enable_cli', 'opcache.file_update_protection', 'opcache.jit', 'opcache.jit_buffer_size'], array_map(ini_get(...), ['opcache.enable_cli', 'opcache.file_update_protection', 'opcache.jit', 'opcache.jit_buffer_size'])), 'opcache' => $status['opcache_enabled'] ?? false, 'jit' => $status['jit']['on'] ?? false, 'constructor_ready' => $constructorReady, 'method_ready' => $methodReady, 'graph_ready' => $graphReady, 'validation_success_ready' => $validationReady, 'validation_results_ready' => $validationResultsReady, 'cached_graph_ready' => $cachedReady, 'pure_graph_ready' => $pureReady, 'internal_warmup_requests' => $smoke ? 8 : 1024])."\n";
flush();
$clients = []; $buffers = [];
while (true) {
    $read = [$listener, ...array_values($clients)]; $write = null; $except = null;
    if (stream_select($read, $write, $except, 1) === false) { throw new RuntimeException('Socket selection failed.'); }
    foreach ($read as $socket) {
        if ($socket === $listener) {
            while (($client = @stream_socket_accept($listener, 0)) !== false) {
                stream_set_blocking($client, false); $id = (int) $client; $clients[$id] = $client; $buffers[$id] = '';
            }
            continue;
        }
        $id = (int) $socket; $chunk = fread($socket, 65536);
        if ($chunk === false || ($chunk === '' && feof($socket))) { fclose($socket); unset($clients[$id], $buffers[$id]); continue; }
        $buffers[$id] .= $chunk;
        while (($end = strpos($buffers[$id], "\r\n\r\n")) !== false) {
            $lines = explode("\r\n", substr($buffers[$id], 0, $end));
            if (! preg_match('~^(POST) (/bench) HTTP/1\.[01]$~', array_shift($lines), $match)) { throw new RuntimeException('Unexpected synthetic request.'); }
            $headers = []; foreach ($lines as $line) { [$name, $value] = explode(':', $line, 2); $headers[strtolower($name)] = trim($value); }
            $length = (int) ($headers['content-length'] ?? 0);
            if ($length < 0 || $length > 1048576) { throw new RuntimeException('Invalid synthetic content length.'); }
            if (strlen($buffers[$id]) < $end + 4 + $length) { break; }
            $body = substr($buffers[$id], $end + 4, $length); $buffers[$id] = substr($buffers[$id], $end + 4 + $length);
            $request = \Illuminate\Http\Request::create($match[2], $match[1], server: ['HTTP_ACCEPT' => $headers['accept'] ?? '', 'CONTENT_TYPE' => $headers['content-type'] ?? ''], content: $body);
            $response = $kernel->handle($request);
            $kernel->terminate($request, $response); $app->forgetScopedInstances();
            $body = $response->getContent();
            $wire = 'HTTP/1.1 '.$response->getStatusCode()." OK\r\nContent-Type: application/json\r\nContent-Length: ".strlen($body)."\r\nConnection: keep-alive\r\n\r\n".$body;
            stream_set_blocking($socket, true);
            while ($wire !== '') { $written = fwrite($socket, $wire); if ($written === false || $written === 0) { throw new RuntimeException('Response write failed.'); } $wire = substr($wire, $written); }
            stream_set_blocking($socket, false);
        }
    }
}
SERVER;
    Filesystem::write($root.'/socket.php', $server);
    $raw = [];
    $executionOrder = [];
    for ($pair = 0; $pair < $options['pairs']; $pair++) {
        $modes = $pair % 2 === 0 ? ['native', $options['mode']] : [$options['mode'], 'native'];
        foreach ($modes as $position => $mode) {
            $startedAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
            $executionOrder[] = ['pair' => $pair, 'mode' => $mode, 'order' => $position, 'started_at_utc' => $startedAt];
            $worker = proc_open([...$command, $root.'/socket.php', $mode, 'measure', 'constructors', 'graphs', 'cached'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $root.'/server.log', 'a']], $pipes);
            if (! is_resource($worker)) {
                throw new RuntimeException('Could not launch persistent HTTP worker.');
            }
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 30);
            do {
                $ready = fgets($pipes[1]);
            } while ($ready !== false && trim($ready) === '');
            if ($ready === false) {
                throw new RuntimeException('Worker failed to start: '.file_get_contents($root.'/server.log'));
            }
            try {
                $state = json_decode($ready, true, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException $error) {
                throw new RuntimeException('Worker startup failed: '.$ready.file_get_contents($root.'/server.log'), 0, $error);
            }
            if (! preg_match('/^127\.0\.0\.1:[0-9]+$/', $state['address'] ?? '')) {
                throw new RuntimeException('Worker did not bind an ephemeral loopback address.');
            }
            $url = 'http://'.$state['address'].'/bench';
            loadHttp($url, $options['warmup'], $options['concurrency'], $diagnostics);
            $row = loadHttp($url, $options['requests'], $options['concurrency'], $diagnostics);
            proc_terminate($worker);
            fclose($pipes[1]);
            proc_close($worker);
            $worker = null;
            $endedAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
            $executionOrder[array_key_last($executionOrder)]['ended_at_utc'] = $endedAt;
            $raw[$mode][] = ['pair' => $pair, 'mode' => $mode, 'order' => $position, 'started_at_utc' => $startedAt, 'ended_at_utc' => $endedAt, ...$state, ...$row];
        }
    }
    $ratios = [];
    foreach ($raw['native'] as $i => $native) {
        if ($native['response_hash'] !== $raw[$options['mode']][$i]['response_hash']) {
            throw new RuntimeException('Native and compiled canonical response hashes differ.');
        }
        $ratios[] = $raw[$options['mode']][$i]['throughput'] / $native['throughput'];
    }
    $logs = array_map(log(...), $ratios);
    $mean = array_sum($logs) / count($logs);
    $variance = count($logs) > 1 ? array_sum(array_map(static fn ($value) => ($value - $mean) ** 2, $logs)) / (count($logs) - 1) : 0;
    // 1.96 is conservative relative to one-sided 95% t with >= 10 pairs.
    $lower = count($logs) >= 10 ? exp($mean - 1.96 * sqrt($variance / count($logs))) : null;
    echo json_encode(['server' => 'custom single persistent PHP worker; real loopback HTTP/1.1; not FPM/Octane', 'timing' => 'client wall clock includes TCP, HTTP transfer and complete kernel handle/terminate/scoped reset; client response verification excluded', 'options' => $options, 'php' => PHP_VERSION, 'smoke' => $smoke, 'diagnostics' => $diagnostics, 'confidence' => ['level' => 0.95, 'sidedness' => 'one-sided', 'critical_value' => 1.96, 'minimum_pairs' => 10, 'required_throughput_ratio' => 1.30, 'required_throughput_ratio_60_percent' => 1.60], 'paired_throughput_ratios' => $ratios, 'geometric_mean_ratio' => exp($mean), 'conservative_lower_bound' => $lower, 'accepted_30_percent' => ! $smoke && ! $diagnostics && $lower !== null && $lower >= 1.30, 'accepted_60_percent' => ! $smoke && ! $diagnostics && $lower !== null && $lower >= 1.60, 'execution_order' => $executionOrder, 'raw' => $raw], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
} finally {
    if (is_resource($worker)) {
        proc_terminate($worker);
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        proc_close($worker);
    }
    if ($root !== null) {
        Filesystem::remove($root);
    }
}

/** Fixed-count concurrent HTTP client; inspect every response after timing. */
function loadHttp(string $url, int $requests, int $concurrency, bool $diagnostics = false): array
{
    $multi = curl_multi_init();
    $handles = [];
    $responses = [];
    $sent = 0;
    $payload = json_encode(['name' => ' Example ', 'items' => [['count' => 1], ['count' => 2], ['count' => 3]]], JSON_THROW_ON_ERROR);
    $add = static function () use ($multi, &$handles, &$sent, $url, $payload, $diagnostics): void {
        $handle = curl_init($url);
        curl_setopt_array($handle, [CURLOPT_HEADER => $diagnostics, CURLOPT_PROXY => '', CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload, CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', 'Expect:'], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1]);
        $handles[spl_object_id($handle)] = $handle;
        curl_multi_add_handle($multi, $handle);
        $sent++;
    };
    $components = ['exec_ns' => 0, 'drain_replenish_ns' => 0, 'select_ns' => 0, 'select_calls' => 0, 'max_select_ns' => 0, 'select_over_100ms' => 0];
    $usage = $diagnostics ? getrusage() : [];
    $start = hrtime(true);
    try {
        for ($i = 0; $i < min($concurrency, $requests); $i++) {
            $add();
        }
        do {
            $componentStart = $diagnostics ? hrtime(true) : 0;
            $result = curl_multi_exec($multi, $active);
            if ($diagnostics) {
                $components['exec_ns'] += hrtime(true) - $componentStart;
                $componentStart = hrtime(true);
            }
            $added = false;
            if ($result !== CURLM_OK) {
                throw new RuntimeException('Concurrent HTTP client failed: '.curl_multi_strerror($result));
            }
            while (($info = curl_multi_info_read($multi)) !== false) {
                $handle = $info['handle'];
                if ($info['result'] !== CURLE_OK) {
                    throw new RuntimeException('HTTP transfer failed: '.curl_error($handle));
                }
                $responses[] = ['status' => curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => curl_multi_getcontent($handle), 'header_bytes' => $diagnostics ? curl_getinfo($handle, CURLINFO_HEADER_SIZE) : 0, 'us' => curl_getinfo($handle, CURLINFO_TOTAL_TIME) * 1e6];
                curl_multi_remove_handle($multi, $handle);
                unset($handles[spl_object_id($handle)]);
                if ($sent < $requests) {
                    $add();
                    $added = true;
                }
            }
            if ($diagnostics) {
                $components['drain_replenish_ns'] += hrtime(true) - $componentStart;
            }
            // Newly queued handles must be driven before waiting on their sockets.
            // https://curl.se/libcurl/c/curl_multi_perform.html
            if ($handles !== [] && ! $added) {
                $componentStart = $diagnostics ? hrtime(true) : 0;
                $selected = curl_multi_select($multi, 1.0);
                if ($diagnostics) {
                    $wait = hrtime(true) - $componentStart;
                    $components['select_ns'] += $wait;
                    $components['select_calls']++;
                    $components['max_select_ns'] = max($components['max_select_ns'], $wait);
                    $components['select_over_100ms'] += $wait > 100000000 ? 1 : 0;
                }
                if ($selected === -1) {
                    usleep(1000);
                }
            }
        } while ($handles !== []);
        $elapsed = hrtime(true) - $start;
    } finally {
        foreach ($handles as $handle) {
            curl_multi_remove_handle($multi, $handle);
        }
        curl_multi_close($multi);
    }
    if (count($responses) !== $requests) {
        throw new RuntimeException('HTTP response count mismatch.');
    }
    $endUsage = $diagnostics ? getrusage() : [];
    if ($diagnostics) {
        $components['client_cpu_ms'] = 0;
        foreach (['utime', 'stime'] as $kind) {
            $components['client_cpu_ms'] += (($endUsage['ru_'.$kind.'.tv_sec'] - $usage['ru_'.$kind.'.tv_sec']) * 1000)
                + (($endUsage['ru_'.$kind.'.tv_usec'] - $usage['ru_'.$kind.'.tv_usec']) / 1000);
        }
    }
    $serverTotals = [];
    $hash = hash_init('sha256');
    $scopes = [];
    foreach ($responses as $response) {
        if ($response['header_bytes'] > 0) {
            $headers = substr($response['body'], 0, $response['header_bytes']);
            $response['body'] = substr($response['body'], $response['header_bytes']);
            if (preg_match('/^X-Elide-Timing: ([^\r\n]+)$/mi', $headers, $timing)) {
                foreach (json_decode(base64_decode(trim($timing[1]), true), true, flags: JSON_THROW_ON_ERROR) as $name => $value) {
                    if (! is_numeric($value)) {
                        throw new RuntimeException('Invalid server diagnostic timing.');
                    }
                    $serverTotals[$name] = ($serverTotals[$name] ?? 0) + $value;
                }
            }
        }
        $data = json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR);
        $scope = $data['scope'] ?? null;
        if ($response['status'] !== 200 || ! is_int($scope) || $scope < 1 || $data !== ['name' => 'Example', 'counts' => [1, 2, 3], 'graph' => 4, 'scope' => $scope, 'hops' => 3, 'job' => $scope + 2, 'event' => [$scope + 2]]) {
            throw new RuntimeException('Socket HTTP correctness failed: '.$response['body']);
        }
        $scopes[] = $scope;
        $data['scope'] = 0;
        $data['job'] = 2;
        $data['event'] = [2];
        hash_update($hash, json_encode($data, JSON_THROW_ON_ERROR));
    }
    sort($scopes);
    if (count(array_unique($scopes)) !== $requests || $requests - 1 !== $scopes[$requests - 1] - $scopes[0]) {
        throw new RuntimeException('Socket worker scope lifecycle did not advance exactly once per request.');
    }
    $times = array_column($responses, 'us');
    sort($times);

    return ['client_diagnostics' => $diagnostics ? $components : null, 'server_diagnostics' => $serverTotals, 'requests' => $requests, 'throughput' => $requests * 1e9 / $elapsed, 'elapsed_ms' => $elapsed / 1e6, 'p50_us' => $times[(int) floor(($requests - 1) * 0.50)], 'p95_us' => $times[(int) floor(($requests - 1) * 0.95)], 'p99_us' => $times[(int) floor(($requests - 1) * 0.99)], 'response_hash' => hash_final($hash)];
}
