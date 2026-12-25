<?php
// A small stand-in for the API: 300 matches a season, priced so that away sides win exactly as often as their price says.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
header('Content-Type: application/json');
if ($path === '/v1/usage') {
    exit(json_encode(['data' => ['plan' => 'archive'], 'meta' => []]));
}
// The first page of the first season fails once.
$once = sys_get_temp_dir() . '/fsapi-once-' . $_SERVER['SERVER_PORT'];
if (!is_file($once)) {
    touch($once);
    http_response_code(503);
    header('Retry-After: 1');
    exit('{"error":{"message":"Busy"}}');
}
$at = (int) ($_GET['cursor'] ?? 0);
$rows = [];
for ($n = $at; $n < min(300, $at + (int) $_GET['limit']); $n++) {
    $rows[] = ['away_travel_km' => [50, 100, 200][$n % 3], 'betfair' => ['away_kickoff_price' => 4.0], 'kickoff_book_pct' => 1.0, 'full_time_result' => intdiv($n, 3) % 4 === 0 ? 'away' : 'home',
        'away_goals' => 1, 'home_goals' => 1, 'kickoff_utc' => (int) $_GET['season'] * 31556952 + $n * 86400, 'away_team_id' => 'a' . $n % 20, 'home_team_id' => 'h' . $n % 20];
}
echo json_encode(['data' => $rows, 'meta' => ['next_cursor' => $at + 100 < 300 ? (string) ($at + 100) : null]]);
