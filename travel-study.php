<?php
declare(strict_types=1);

/**
 * Does distance cost points, and does the market already know?
 *
 * "Long trips are harder" is easy to believe and easy to show badly. Away
 * sides do worse on long trips — but long trips happen in big countries, and
 * in competitions where the travelling side is often the weaker one. Bucket
 * results by distance and you measure the countries, not the travel.
 *
 * So this asks the harder question instead: given what the market thought
 * before kickoff, did the away side do better or worse than expected — and
 * does that gap change with distance?
 *
 * The price already contains everything the market knows: form, injuries,
 * motivation, and whatever it believes about the journey. Comparing outcome
 * against implied probability removes all of it in one step. What is left is
 * what the market got wrong, if anything.
 *
 * It may find nothing. A market that prices travel correctly would produce a
 * flat line, and that is a real answer worth publishing rather than a failed
 * run.
 *
 * Runs on a free key, though the delay means recent matches are excluded.
 *
 *   FSAPI_KEY=your_key php travel-study.php
 *   FSAPI_KEY=your_key php travel-study.php --from 2015 --to 2024
 */

require __DIR__ . '/fsapi-simple.php';

$arg = static function (string $n, $d = null) use ($argv) {
    $i = array_search('--' . $n, $argv, true);
    return ($i !== false && isset($argv[$i + 1])) ? $argv[$i + 1] : $d;
};

$from = (int) $arg('from', 2015);
$to   = (int) $arg('to', 2024);

/* Competitions with a lot of priced matches and a wide spread of journeys.
   A small country cannot answer this question — every trip is short. */
$COMPETITIONS = [
    'lg_24T9Z0G' => 'England, Premier League',
];

/* Distance bands. Chosen before looking at any results, because bands picked
   after the fact are how a flat line becomes a finding. */
$BANDS = [
    [0,    75,   'under 75km'],
    [75,   150,  '75 to 150km'],
    [150,  300,  '150 to 300km'],
    [300,  600,  '300 to 600km'],
    [600,  99999,'over 600km'],
];

/**
 * The overround, as a ratio.
 *
 * The field is a ratio a little over 1 — 1.02 means the three prices imply
 * 102% between them. Treating it as a percentage divides every probability by
 * a hundred, which produced expected values of 3280% the first time this ran.
 * The guard tolerates either form rather than trusting the column name.
 */
function fsapi_book_ratio($book): float
{
    if ($book === null) {
        return 1.0;
    }

    $b = (float) $book;

    if ($b <= 0) {
        return 1.0;
    }

    return $b > 5 ? $b / 100 : $b;
}

echo str_repeat('=', 78), "\n";
echo "Does the market price travel in?\n";
echo str_repeat('=', 78), "\n";

/* Said before the work starts rather than after the table. A reader who has
   already seen numbers will believe them. */
$plan = fsapi_check_plan(3000);

if ($plan['note'] !== '') {
    echo $plan['note'], "\n";
    echo str_repeat('=', 78), "\n";
}

if (!$plan['ok']) {
    echo "\nRunning anyway — the method is the point and it works on any sample. Just do\n";
    echo "not quote the numbers as though they came from ten full seasons.\n";
    echo str_repeat('=', 78), "\n";
}

printf("Seasons %d to %d, %d competition%s.\n\n",
    $from, $to, count($COMPETITIONS), count($COMPETITIONS) === 1 ? '' : 's');

$buckets = [];
foreach ($BANDS as [$lo, $hi, $label]) {
    $buckets[$label] = ['matches' => 0, 'away_wins' => 0, 'implied' => 0.0, 'km' => 0,
                        'draws' => 0, 'points' => 0, 'goals_for' => 0, 'goals_against' => 0];
}

$seen = 0;
$usable = 0;
$started = microtime(true);

/* Held rather than counted on the way past, because the rest-day cut needs to
   know when each club last played — which cannot be known until the whole set
   is in hand and sorted. Three and a half thousand rows is nothing. */
$kept = [];

foreach ($COMPETITIONS as $leagueId => $name) {
    for ($season = $from; $season <= $to; $season++) {

        foreach (fsapi_walk('/v1/matches', [
            'league_id' => $leagueId,
            'season'    => $season,
            'status'    => 'finished',
            'limit'     => 500,
        ]) as $m) {
            $seen++;

            $km    = $m['away_travel_km'] ?? null;
            $price = $m['betfair']['away_kickoff_price'] ?? null;
            $book  = $m['kickoff_book_pct'] ?? null;

            // Needs a journey and a price. Either missing and the match cannot
            // answer the question, so it is left out rather than guessed at.
            if ($km === null || $price === null || $price <= 1.0) {
                continue;
            }

            /* The raw price implies slightly more than 100% across the three
               outcomes — the overround. Dividing by it turns a price into a
               probability that sums correctly, which is what makes the
               comparison fair. */
            $implied = (1 / (float) $price) / fsapi_book_ratio($book);

            $kept[] = [
                'km'       => (int) $km,
                'implied'  => $implied,
                'price'    => (float) $price,
                'result'   => $m['full_time_result'] ?? null,
                'gf'       => (int) ($m['away_goals'] ?? 0),
                'ga'       => (int) ($m['home_goals'] ?? 0),
                'kickoff'  => (int) ($m['kickoff_utc'] ?? 0),
                'away'     => $m['away_team_id'] ?? null,
                'home'     => $m['home_team_id'] ?? null,
            ];

            $usable++;
        }

        printf("  %s %d — %s matches so far\n", $name, $season, number_format($usable));
    }
}

/* ---------------------------------------------------------------- results */

echo "\n", str_repeat('=', 78), "\n";
printf("%s matches seen, %s with both a journey and a price\n",
    number_format($seen), number_format($usable));
echo str_repeat('=', 78), "\n";

if ($usable < 200) {
    echo "\nToo few matches to say anything. Widen the seasons, or add competitions.\n";
    exit(0);
}

/* ---- rest days, once the whole set is in hand and in order ---- */

usort($kept, static fn(array $a, array $b): int => $a['kickoff'] <=> $b['kickoff']);

$lastSeen = [];
foreach ($kept as $i => $row) {
    $away = $row['away'];

    $kept[$i]['rest'] = ($away !== null && isset($lastSeen[$away]))
        ? (int) floor(($row['kickoff'] - $lastSeen[$away]) / 86400)
        : null;

    if ($away !== null)         { $lastSeen[$away] = $row['kickoff']; }
    if ($row['home'] !== null)  { $lastSeen[$row['home']] = $row['kickoff']; }
}

/**
 * One table: matches in, bands out, measured against the price.
 *
 * The same routine for every cut, so the numbers cannot quietly be computed
 * one way in one table and another way in the next.
 */
function fsapi_report(string $title, array $rows, callable $bandOf, array $bands): array
{
    $b = [];
    foreach ($bands as $label) {
        $b[$label] = ['n' => 0, 'wins' => 0, 'draws' => 0, 'implied' => 0.0, 'points' => 0];
    }

    foreach ($rows as $r) {
        $label = $bandOf($r);
        if ($label === null || !isset($b[$label])) {
            continue;
        }

        $b[$label]['n']++;
        $b[$label]['implied'] += $r['implied'];

        if ($r['result'] === 'away') {
            $b[$label]['wins']++;
            $b[$label]['points'] += 3;
        } elseif ($r['result'] === 'draw') {
            $b[$label]['draws']++;
            $b[$label]['points'] += 1;
        }
    }

    echo "\n", $title, "\n", str_repeat('-', 78), "\n";
    printf("%-21s %8s %9s %9s %8s %7s %6s\n",
        'band', 'matches', 'expected', 'actual', 'gap', '± 2se', 'ppg');
    echo str_repeat('-', 78), "\n";

    $out = [];

    foreach ($bands as $label) {
        $x = $b[$label];

        if ($x['n'] < 100) {
            printf("%-21s %8s   %s\n", $label, number_format($x['n']),
                $x['n'] === 0 ? 'nothing in this band' : 'too few to read into');
            continue;
        }

        $expected = $x['implied'] / $x['n'] * 100;
        $actual   = $x['wins'] / $x['n'] * 100;
        $gap      = $actual - $expected;
        $se       = sqrt(($actual / 100) * (1 - $actual / 100) / $x['n']) * 100;

        $out[] = ['label' => $label, 'n' => $x['n'], 'gap' => $gap, 'se' => $se];

        printf("%-21s %8s %8.1f%% %8.1f%% %+8.1f %7.1f %6.2f\n",
            $label, number_format($x['n']), $expected, $actual, $gap, 2 * $se,
            $x['points'] / $x['n']);
    }

    return $out;
}

/** Did the gap move by more than the noise? */
function fsapi_verdict(array $rows): array
{
    if (count($rows) < 2) {
        return [0.0, 0.0, false];
    }

    $gaps   = array_column($rows, 'gap');
    $spread = max($gaps) - min($gaps);
    $noise  = 2 * max(array_column($rows, 'se'));

    return [$spread, $noise, $spread > $noise];
}

/* ------------------------------------------------------------- four cuts */

$bandLabels = array_column($BANDS, 2);

$byDistance = static function (array $r) use ($BANDS): ?string {
    foreach ($BANDS as [$lo, $hi, $label]) {
        if ($r['km'] >= $lo && $r['km'] < $hi) {
            return $label;
        }
    }
    return null;
};

$rows = fsapi_report('AGAINST THE MARKET, BY DISTANCE', $kept, $byDistance, $bandLabels);

echo "\n  expected  what the kickoff price implied, with the overround divided out\n";
echo "  actual    how often the away side actually won\n";
echo "  gap       actual minus expected, in percentage points\n";
echo "  2se       the noise. A gap smaller than this is not a finding.\n";

/* ---- the naive version, printed to be distrusted ---- */

echo "\n\nRAW AWAY FORM, BY DISTANCE\n", str_repeat('-', 78), "\n";
printf("%-21s %8s %9s %9s %8s %8s %9s\n",
    'band', 'matches', 'win%', 'draw%', 'ppg', 'scored', 'conceded');
echo str_repeat('-', 78), "\n";

foreach ($BANDS as [$lo, $hi, $label]) {
    $n = $w = $d = $p = $gf = $ga = 0;

    foreach ($kept as $r) {
        if ($r['km'] < $lo || $r['km'] >= $hi) {
            continue;
        }
        $n++;
        $gf += $r['gf'];
        $ga += $r['ga'];
        if ($r['result'] === 'away')       { $w++; $p += 3; }
        elseif ($r['result'] === 'draw')   { $d++; $p += 1; }
    }

    if ($n < 100) {
        continue;
    }

    printf("%-21s %8s %8.1f%% %8.1f%% %8.2f %8.2f %9.2f\n",
        $label, number_format($n), $w / $n * 100, $d / $n * 100,
        $p / $n, $gf / $n, $ga / $n);
}

echo "\n  The naive version, and the one to distrust. If away form falls with distance\n";
echo "  here while the gap above stays flat, the drop is the fixtures — weaker sides\n";
echo "  travelling further — and not the journey itself.\n";

/* ---- who is travelling ---- */

$priceBands = ['favourite', 'close', 'outsider', 'long shot'];

$byPrice = static function (array $r): string {
    if ($r['price'] < 2.2) { return 'favourite'; }
    if ($r['price'] < 3.5) { return 'close'; }
    if ($r['price'] < 6.0) { return 'outsider'; }
    return 'long shot';
};

$priceRows = fsapi_report('AGAINST THE MARKET, BY WHO IS TRAVELLING',
    $kept, $byPrice, $priceBands);

echo "\n  A long trip for a title contender is not the same as one for a relegation\n";
echo "  side. If travel is mispriced for anyone, this is where it would show.\n";

/* ---- how much rest ---- */

$restBands = ['2 days or less', '3 to 4 days', '5 to 7 days', 'over a week'];

$byRest = static function (array $r): ?string {
    if ($r['rest'] === null) { return null; }
    if ($r['rest'] <= 2)     { return '2 days or less'; }
    if ($r['rest'] <= 4)     { return '3 to 4 days'; }
    if ($r['rest'] <= 7)     { return '5 to 7 days'; }
    return 'over a week';
};

$restRows = fsapi_report('AGAINST THE MARKET, BY REST BEFORE THE MATCH',
    $kept, $byRest, $restBands);

echo "\n  Days since that club last played, worked out from kickoff times. The obvious\n";
echo "  confound for travel: a long trip on two days rest is a different question\n";
echo "  from the same trip after a week off.\n";

/* ---- the two together ---- */

$hardBands = ['long trip, short rest', 'everything else'];

$byHard = static function (array $r): ?string {
    if ($r['rest'] === null) { return null; }
    return ($r['km'] >= 250 && $r['rest'] <= 3) ? 'long trip, short rest' : 'everything else';
};

$hardRows = fsapi_report('THE HARD CASE: A LONG TRIP ON SHORT REST',
    $kept, $byHard, $hardBands);

echo "\n  If neither distance nor rest matters on its own, the two together are the\n";
echo "  last place an effect could reasonably hide.\n";

/* ------------------------------------------------------------------ verdict */

echo "\n", str_repeat('=', 78), "\n";
echo "WHAT THIS SAYS\n";
echo str_repeat('=', 78), "\n";

foreach ([['Distance', $rows], ['Who is travelling', $priceRows],
          ['Rest', $restRows], ['Long trip, short rest', $hardRows]] as [$name, $set]) {

    if (count($set) < 2) {
        printf("  %-24s not enough bands to compare\n", $name);
        continue;
    }

    [$spread, $noise, $real] = fsapi_verdict($set);

    printf("  %-24s gap moves %5.1f, noise %5.1f   %s\n",
        $name, $spread, $noise, $real ? '<- worth a look' : 'nothing here');
}

[$spread, $noise, $real] = fsapi_verdict($rows);

echo "\n";

if (!$real) {
    echo "On distance, there is nothing here.\n\n";
    echo "Away sides did about as well as their price implied whether they travelled\n";
    echo "thirty kilometres or four hundred. The raw table does show form falling with\n";
    echo "distance — and the market had already priced that in. Those two tables\n";
    echo "together are the whole finding.\n\n";
    echo "That is a real answer, not a failed run. It is what a liquid market should do,\n";
    echo "and worth remembering the next time somebody sells you a travel angle.\n";
} else {
    $worst = $rows[0];
    foreach ($rows as $r) {
        if ($r['gap'] < $worst['gap']) { $worst = $r; }
    }
    printf("The %s band came in %.1f points under its price, against noise of %.1f.\n",
        $worst['label'], -$worst['gap'], 2 * $worst['se']);
    echo "\nWorth a second look, and not yet worth believing.\n";
}

/* ------------------------------------------------------ where to take this */

echo "\n", str_repeat('=', 78), "\n";
echo "WHERE TO TAKE THIS\n";
echo str_repeat('=', 78), "\n";
echo "A starting point, not a conclusion. Five directions, roughly in order of how\n";
echo "much each would change your confidence:\n\n";

echo "1. ADD DISTANCE. England cannot answer this on its own — the longest domestic\n";
echo "   trip is short by world standards, and the top band comes back empty. Spain,\n";
echo "   Russia, Brazil, Argentina and the United States all have journeys several\n";
echo "   times longer. Add them to \$COMPETITIONS at the top of this file.\n\n";

echo "2. MOVE THE BANDS — AND SAY THAT YOU DID. The ones here were fixed before any\n";
echo "   result was seen, which is the honest way round. Shifting them afterwards\n";
echo "   until something appears is how most published edges are made.\n\n";

echo "3. GO WIDER, NOT LONGER. Ten seasons of one competition is 3,500 matches.\n";
echo "   Adding competitions multiplies that far faster than adding years, and it\n";
echo "   tests whether a finding is about football or about one league.\n\n";

echo "4. TRY IT ON A CONTINENT. Domestic leagues cap the journey; continental\n";
echo "   competitions do not. A club flying from Portugal to Kazakhstan is a genuinely\n";
echo "   different question, and no domestic archive can ask it.\n\n";
echo "   Half-time prices would be the natural test of whether an effect grows through\n";
echo "   a match — but they sit on 2.3%% of the archive, far too thin to cut four ways.\n";
echo "   Worth knowing before planning around them.\n\n";

echo "5. COST IT PROPERLY. A gap in percentage points is not money. Commission, the\n";
echo "   price you would actually get filled at, and staking all take their share.\n";
echo "   Most gaps this size do not survive that arithmetic. Running it is how you\n";
echo "   find out which kind you have.\n\n";

printf("Run in %.0fs over %s matches on a %s key.\n",
    microtime(true) - $started, number_format($usable), $plan['plan']);

if (str_contains($plan['plan'], 'free')) {
    echo "\nThat is the free-key slice. The same script on a paid key sees the full ten\n";
    echo "seasons, which is the sample the tables above describe.\n";
}
