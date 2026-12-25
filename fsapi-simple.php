<?php
declare(strict_types=1);

/**
 * footballsoccerapi.com: the simple version.
 *
 * One file, two functions, no classes, no namespaces, no autoloader, nothing
 * to install. Drop it next to your script, require it, and go.
 *
 *   require 'fsapi-simple.php';
 *   $matches = fsapi_get('/v1/matches', ['country' => 'England', 'limit' => 5]);
 *
 * The full client in src/ does more, typed exceptions, cursor walking, batch
 * chunking, and you should use it if you are building something that has to
 * keep working. This is for the other case: a script, a cron job, a quick
 * check of whether the data is what you need before you commit to anything.
 *
 * Set your key once at the top, or in the environment as FSAPI_KEY.
 */

/** Your key. Or leave it and set FSAPI_KEY in the environment. */
const FSAPI_KEY = '';

/**
 * Ask the API for something. Returns the data, or throws with a plain reason.
 *
 * @param  string               $path   e.g. '/v1/matches'
 * @param  array<string,mixed>  $params e.g. ['country' => 'England']
 * @return mixed                The data. Arrays for lists, an array for one thing.
 */
function fsapi_get(string $path, array $params = [])
{
    $result = fsapi_call($path, $params);
    return $result['data'];
}

/**
 * The same, but keeping the meta.
 *
 * The meta says how old the archive is and how many rows matched, which is
 * worth having when you are about to quote a number at somebody.
 *
 * @return array{data:mixed,meta:array<string,mixed>}
 */
function fsapi_call(string $path, array $params = []): array
{
    $key = FSAPI_KEY !== '' ? FSAPI_KEY : (string) getenv('FSAPI_KEY');

    if ($key === '') {
        throw new RuntimeException(
            'No API key. Either set FSAPI_KEY at the top of ' . basename(__FILE__)
            . ', or put it in the environment:' . PHP_EOL
            . '  FSAPI_KEY=fsa_live_... php your-script.php' . PHP_EOL
            . 'A free key takes a minute: https://footballsoccerapi.com/free-key'
        );
    }

    $clean = [];
    foreach ($params as $k => $v) {
        if ($v === null || $v === '') {
            continue;
        }
        $clean[$k] = is_bool($v) ? ($v ? 'true' : 'false') : $v;
    }

    // FSAPI_BASE is for testing against a stand-in.
    $url = (getenv('FSAPI_BASE') ?: 'https://api.footballsoccerapi.com') . '/' . ltrim($path, '/')
         . ($clean ? '?' . http_build_query($clean) : '');

    /* A dropped connection or a busy minute is tried again: a study of ten
       seasons should not be lost to one bad call. */
    for ($try = 1; ; $try++) {
        $wait = 2 ** $try;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_HTTPHEADER     => ['X-API-Key: ' . $key, 'Accept: application/json'],
            CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$wait): int {
                if (preg_match('/^retry-after:\s*(\d+)/i', $line, $m)) {
                    $wait = max(1, min(60, (int) $m[1]));
                }
                return strlen($line);
            },
        ]);

        $body   = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err    = curl_error($ch);
        curl_close($ch);

        $again = $body === false || $status >= 500
              || ($status === 429 && !str_contains((string) $body, 'quota'));

        if (!$again || $try >= 4) {
            break;
        }

        sleep($wait);
    }

    if ($body === false) {
        throw new RuntimeException('Could not reach the API: ' . $err);
    }

    $json = json_decode((string) $body, true);

    /* Not JSON means something other than the API answered, a proxy, or a
       challenge page. Worth saying, because it sends you to the right layer. */
    if (!is_array($json)) {
        throw new RuntimeException(
            'The API returned ' . $status . ' without a JSON body. Something between you '
            . 'and it may have intercepted the request.'
        );
    }

    if ($status >= 400) {
        $e = $json['error'] ?? [];
        $message = (string) ($e['message'] ?? 'Request failed with ' . $status);

        // The API says what plan a refusal needs, so repeat it rather than
        // leaving a bare 403.
        if (isset($e['needs_plan'])) {
            $message .= PHP_EOL . 'Needs the ' . $e['needs_plan'] . ' plan; you have '
                      . ($e['your_plan'] ?? 'none') . '.';
        }

        throw new RuntimeException($message, $status);
    }

    return ['data' => $json['data'] ?? null, 'meta' => $json['meta'] ?? []];
}

/**
 * Every row matching the filters, paging for you.
 *
 * Uses the cursor, so a whole season streams without holding it all in memory
 * and without you counting pages.
 *
 * @param  array<string,mixed> $params
 * @return Generator<int,array<string,mixed>>
 */
function fsapi_walk(string $path, array $params = []): Generator
{
    $cursor = null;

    do {
        $res = fsapi_call($path, $params + ['limit' => 100]
                          + ($cursor !== null ? ['cursor' => $cursor] : []));

        foreach ((array) $res['data'] as $row) {
            yield $row;
        }

        // The same cursor twice would go round for ever.
        $last   = $cursor;
        $cursor = $res['meta']['next_cursor'] ?? null;
    } while ($cursor !== null && $cursor !== '' && $cursor !== $last);
}

/**
 * What your key actually reaches, and whether that is enough.
 *
 * The free key is genuinely useful, but it sees a delayed slice of the
 * archive. A study that walks ten seasons will run happily on it, print a
 * smaller table, and look exactly as convincing as the real thing, which is
 * the worst way to be wrong, because nothing about the output says so.
 *
 * So a script that needs depth should say so before it starts, not leave
 * somebody to draw a conclusion from a tenth of the data.
 *
 * @param  int   $wantMatches  roughly how many matches the script needs
 * @return array{plan:string,ok:bool,note:string}
 */
function fsapi_check_plan(int $wantMatches = 0): array
{
    try {
        $u = fsapi_get('/v1/usage');
    } catch (Throwable $e) {
        // Not being able to ask is not a reason to stop.
        return ['plan' => 'unknown', 'ok' => true, 'note' => ''];
    }

    $plan = strtolower((string) ($u['plan'] ?? $u['plan_name'] ?? 'unknown'));
    $free = str_contains($plan, 'free');

    if (!$free) {
        return ['plan' => $plan, 'ok' => true,
                'note' => 'Key: ' . $plan . ' - full archive depth.'];
    }

    return [
        'plan' => $plan,
        'ok'   => $wantMatches < 500,
        'note' =>
            "Key: free\n\n"
          . "  A free key reaches a delayed slice of the archive. A study like this will\n"
          . "  still run and still print a table, but on far fewer matches than it looks.\n"
          . "  The numbers will be real; the sample will not be the one described.\n\n"
          . "  Every figure here is reproducible on a paid key. What a free key is good\n"
          . "  for is checking the shape of the data before deciding.",
    ];
}
