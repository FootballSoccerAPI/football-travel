<?php
// php tests/run.php
declare(strict_types=1);
$s = stream_socket_server('tcp://127.0.0.1:0');
$at = stream_socket_get_name($s, false);
fclose($s);
$once = sys_get_temp_dir() . '/fsapi-once-' . substr(strrchr($at, ':'), 1);
@unlink($once);
$server = proc_open([PHP_BINARY, '-S', $at, __DIR__ . '/server.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
register_shutdown_function(function () use ($server, $once) {
    proc_terminate($server);
    @unlink($once);
});
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', (int) substr(strrchr($at, ':'), 1)); $i++) {
    usleep(50000);
}
putenv("FSAPI_BASE=http://$at");
putenv('FSAPI_KEY=test');
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../travel-study.php') . ' --from 2020 --to 2021 2>&1', $out, $code);
$text = implode("\n", $out);
$bad = 0;
foreach ([
    'it finishes, past a busy answer' => $code === 0,
    'every page of both seasons is read' => str_contains($text, '600 matches seen, 600 with both a journey and a price'),
    'the price is turned into a chance' => (bool) preg_match('/under 75km\s+200\s+25\.0%\s+25\.0%\s+\+0\.0/', $text),
    'a market that is right shows nothing' => str_contains($text, 'On distance, there is nothing here.'),
    'no warnings' => !preg_match('/\b(?:Warning|Notice|Deprecated|Fatal)\b/', $text),
] as $what => $ok) {
    echo $ok ? 'ok   ' : 'BAD  ', $what, "\n";
    $bad += (int) !$ok;
}
echo $bad ? "\n$text\n" : '';
exit($bad ? 1 : 0);
