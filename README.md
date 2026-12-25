# Football Travel Calculator

**Does distance cost points, and does the market already know?**

A study built on [footballsoccerapi.com](https://footballsoccerapi.com).

> **On keys.** This walks ten seasons, and a free key reaches only a delayed slice of the archive.
> The script checks which key you have and says so before it starts. It will still run, and the
> numbers will still be real, but the sample will not be the one described here. Every figure
> below is from a paid key. A free key is the right way to check the shape of the data before
> deciding, not the right way to reproduce the result.

```bash
FSAPI_KEY=your_key php travel-study.php
```

## The question

"Long trips are harder" is easy to believe and easy to show badly.

Away sides do worse on long journeys, but long journeys happen in big countries, and in
competitions where the travelling side is often the weaker one. Bucket results by distance and you
have measured the countries, not the travel.

So this asks a harder question. **Given what the market thought before kickoff, did the away side
do better or worse than expected, and does that gap change with distance?**

The kickoff price already contains everything the market knows: form, injuries, rest, motivation,
and whatever it believes about the journey. Comparing the outcome against the implied probability
removes all of it in one step. What is left is what the market got wrong, if anything.

## What it does

For every finished match with both a journey and a kickoff price:

1. Turns the away price into an implied probability, dividing out the overround so the three
   outcomes sum to 100%.
2. Buckets the match by how far the away side travelled.
3. Compares how often away sides actually won against what the prices implied.

Distance bands are fixed in the script and were chosen before any results were looked at. Bands
picked afterwards are how a flat line becomes a finding.

## Reading the output

```
distance           matches     avg km   expected     actual       gap
------------------------------------------------------------------------
under 75km           1,204         48      28.4%      28.1%      -0.3
75 to 150km          2,891        112      27.9%      28.2%      +0.3
...
```

**expected** is what the kickoff price implied. **actual** is what happened. **gap** is the
difference in percentage points.

A gap of zero means the market priced that band correctly. The script prints two standard errors
on the noisiest band so a gap can be read against the noise rather than on its own.

## The result

Ten seasons of the Premier League, 3,500 matches with both a journey and a price.

```
band                   matches  expected    actual      gap  ± 2se    ppg
under 75km                 707     32.8%     33.1%     +0.3     3.5   1.25
75 to 150km                709     31.9%     34.0%     +2.1     3.6   1.27
150 to 300km             1,614     31.7%     31.9%     +0.2     2.3   1.19
300 to 600km               470     30.8%     31.1%     +0.3     4.3   1.15
```

**Away form does fall with distance.** Points per game drops from 1.25 on a short trip to 1.15 on
a long one, and goals conceded rise from 1.54 to 1.60. Bucket the results and there is your
travel effect.

**And the market had already priced it.** Against the kickoff price the gap is +0.3, +2.1, +0.2,
+0.3, a move of 1.8 points in total against noise of 4.3. That is a flat line.

Those two tables together are the whole finding. **The drop is real and it is not news.** It is
the fixtures: weaker sides travel further on average, and the price knew.

Three further cuts say the same thing:

| cut | gap moves | noise | |
|---|---|---|---|
| Distance | 1.8 | 4.3 | nothing here |
| Who is travelling | 1.2 | 3.5 | nothing here |
| Rest before the match | 3.5 | 6.4 | nothing here |
| Long trip on short rest | 2.5 | 6.6 | nothing here |

Favourites, outsiders, two days rest, a week off, and the hard case of a long trip on short rest.
None of them beat their own noise.

## What counts as a result

**A flat line is a result.** If away sides do about as well as their price implied whether they
travelled twenty miles or five hundred, then distance costs points *and the market already knows*.
That is what you should expect from a liquid market, and it is worth knowing the next time
somebody sells you a travel angle.

**A gap outside the noise is interesting but not finished.** Before believing it: check it holds
in other competitions, other seasons, and that it survives commission. A single-competition result
on one date range is where most published edges come from, and where most of them die.

## Extending it

The competition list at the top of the script has one entry. Add more from
[`/v1/leagues`](https://footballsoccerapi.com/documentation/leagues): countries with long
domestic journeys are the interesting ones, since a small country cannot answer this question at
all.

```php
$COMPETITIONS = [
    'lg_24T9Z0G' => 'England, Premier League',
    // add your own
];
```

## The data

Travel distance is the great-circle distance between the two clubs' grounds, held on **556,507
matches**, 81.7% of the archive. Kickoff prices are exchange prices on **365,444 matches**.

Both come from the same archive the API serves, so every figure here can be checked against
[`/v1/matches`](https://footballsoccerapi.com/documentation/matches) directly. The distance
between any two clubs is also its own endpoint:

```
/v1/teams/{id}/distance/{opponent_id}
```

## Help

For the data or your key, use the [support page](https://footballsoccerapi.com/support). `php tests/run.php` checks the study without a key.

## Licence

MIT. The client bundled here (`fsapi-simple.php`) is the one-file version from
[footballsoccerapi-php](https://github.com/FootballSoccerAPI/footballsoccerapi-php).
