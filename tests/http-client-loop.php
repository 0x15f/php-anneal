<?php

declare(strict_types=1);

// A deterministic multi-handle driver: newly added transfers have no descriptors
// until exec starts them. Waiting before that is an invariant failure, not a timer.

namespace AnnealHttpClientTest;

use RuntimeException;

$source = file_get_contents(dirname(__DIR__).'/benchmarks/http.php');
$function = substr($source, strpos($source, 'function loadHttp('));
if (in_array('--legacy', $argv, true)) {
    $function = str_replace('$added = true;', '$active++;', $function);
    $function = str_replace('$handles !== [] && ! $added', '$active > 0', $function);
    $function = str_replace('} while ($handles !== []);', '} while ($active > 0);', $function);
}
eval('namespace AnnealHttpClientTest; use RuntimeException;'.$function);

function curl_multi_init(): object
{
    return (object) ['handles' => [], 'messages' => [], 'scope' => 0, 'waits' => 0];
}
function curl_init(string $url): object
{
    return (object) ['state' => 'queued', 'scope' => 0];
}
function curl_setopt_array(object $handle, array $options): bool
{
    return true;
}
function curl_multi_add_handle(object $multi, object $handle): int
{
    $multi->handles[spl_object_id($handle)] = $handle;

    return CURLM_OK;
}
function curl_multi_exec(object $multi, &$active): int
{
    $active = 0;
    foreach ($multi->handles as $handle) {
        if ($handle->state === 'queued') {
            $handle->state = 'running';
            $active++;
        } elseif ($handle->state === 'running') {
            $handle->state = 'done';
            $handle->scope = ++$multi->scope;
            $multi->messages[] = ['handle' => $handle, 'result' => CURLE_OK];
        }
    }

    return CURLM_OK;
}
function curl_multi_info_read(object $multi): array|false
{
    return array_shift($multi->messages) ?? false;
}
function curl_getinfo(object $handle, int $option): int|float
{
    return $option === CURLINFO_RESPONSE_CODE ? 200 : 0.000001;
}
function curl_multi_getcontent(object $handle): string
{
    return json_encode(['name' => 'Example', 'counts' => [1, 2, 3], 'graph' => 4, 'scope' => $handle->scope, 'hops' => 3, 'job' => $handle->scope + 2, 'event' => [$handle->scope + 2]], JSON_THROW_ON_ERROR);
}
function curl_multi_remove_handle(object $multi, object $handle): int
{
    unset($multi->handles[spl_object_id($handle)]);

    return CURLM_OK;
}
function curl_multi_select(object $multi, float $timeout): int
{
    foreach ($multi->handles as $handle) {
        if ($handle->state === 'queued') {
            throw new RuntimeException('Client waited before driving a newly queued transfer.');
        }
    }
    $multi->waits++;

    return 1;
}
function curl_multi_close(object $multi): void {}

foreach ([1, 2, 8] as $concurrency) {
    $result = loadHttp('http://127.0.0.1/unused', 17, $concurrency);
    if ($result['requests'] !== 17) {
        throw new RuntimeException('Client stopped before all replacement handles completed.');
    }
}
echo "PASS: queued transfers are driven before waiting; replacement handles complete at concurrency 1, 2 and 8.\n";
