<?php

declare(strict_types=1);

namespace livehand\abtestcraft\helpers;

use craft\db\Query;
use craft\helpers\Db;
use DateTime;
use livehand\abtestcraft\ABTestCraft;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\services\CommerceService;
use livehand\abtestcraft\services\TrackingService;
use yii\db\Expression;

/**
 * The visitors behind a test's conversions: when they came, and whether they were counted then. Results go by how
 * many visitors there are, and two things can make a winner of a version that isn't better:
 *
 * - Visitors were missed when they came (TrackingService::recordMissedVisitor()). Those found later are only known
 *   because they came back or reached a goal, and nobody knows how many others there were. So the versions are also
 *   compared by the visitors who were counted when they came (amongCounted()).
 * - The traffic split was changed. One version's visitors are newer then, and had less time to convert. So the
 *   versions are also compared by their conversions alone (bySplit()). That helps, too, if those missed in one version
 *   convert less often than others (all of them with an old browser, say).
 */
final class ConvertedVisitors
{
    /**
     * @param array<string, int> $visitors
     * @param array<string, int> $missed How many of them were missed when they came
     * @param array<array<string, int>|null> $splits Each traffic split the test had, the one of now first: shares in
     *     percent, null if nobody knows
     * @param array<array{variant: string, split: int, isMissed: bool, visitors: int, sum: float, squares: float}> $rows
     *     The converted ones, those alike together. `sum`: what they add up to, each of them 1 or what they spent.
     */
    private function __construct(
        private readonly array $visitors,
        private readonly array $missed,
        private readonly array $splits,
        private readonly array $rows,
        private readonly bool $isRevenue,
    ) {
    }

    /**
     * Those who converted on a goal
     *
     * @param string $goal Its type, or TrackingService::ANY_GOAL
     * @param array<string, int> $visitors
     * @param array<string, int> $missed
     */
    public static function onGoal(Test $test, string $goal, array $visitors, array $missed): self
    {
        $converted = (new Query())
            ->select(['visitorId', 'amount' => new Expression('1')])
            ->from('{{%abtestcraft_visitor_goals}}')
            ->where(['testId' => $test->id, 'goalType' => $goal]);

        return self::read($test, $converted, $visitors, $missed, false);
    }

    /**
     * Those who bought something
     *
     * @param float|null $cap What one visitor counts at most, as in the results
     * @param array<string, int> $visitors
     * @param array<string, int> $missed
     */
    public static function whoBought(Test $test, ?float $cap, array $visitors, array $missed): self
    {
        [$amount, $refunded] = CommerceService::amountColumns();
        $spent = "GREATEST(SUM([[{$amount}]] - [[{$refunded}]]), 0)";
        // (Written out: with a number given as a string, MySQL compares them as strings)
        $spent = $cap === null ? $spent : "LEAST({$spent}, " . sprintf('%.6F', $cap) . ')';
        $converted = (new Query())
            ->select(['visitorId', 'amount' => new Expression($spent)])
            ->from(CommerceService::ORDERS_TABLE)
            ->where(['testId' => $test->id, 'excluded' => false])
            ->groupBy(['visitorId']);

        return self::read($test, $converted, $visitors, $missed, true);
    }

    /**
     * @param Query $converted Each one's visitorId and amount
     * @param array<string, int> $visitors
     * @param array<string, int> $missed
     */
    private static function read(
        Test $test,
        Query $converted,
        array $visitors,
        array $missed,
        bool $isRevenue,
    ): self {
        $splits = ABTestCraft::getInstance()->activity->splitsOf($test);
        $first = array_key_last($splits);
        $cases = $since = [];
        foreach (array_slice($splits, 0, $first) as $i => ['from' => $from]) {
            $cases[] = "WHEN [[v.dateCreated]] >= :since$i THEN $i";
            $since[":since$i"] = Db::prepareDateForDb((new DateTime())->setTimestamp($from));
        }
        $split = $cases === [] ? '0' : 'CASE ' . implode(' ', $cases) . " ELSE $first END";
        // (Each one is looked up by itself, with the table's index. Joined, PostgreSQL can compare every visitor with
        // every other one, as long as its statistics don't know of the test yet: a minute for 6,000 conversions)
        $of = fn(string $table): Query => (new Query())
            ->from(['v' => "{{%abtestcraft_$table}}"])
            ->where(['v.testId' => $test->id])
            ->andWhere('[[v.visitorId]] = [[c.visitorId]]');
        $each = (new Query())
            ->select([
                'came' => $of('visitors')->select([new Expression("CONCAT([[v.variant]], ' ', $split)", $since)]),
                'isMissed' => $of('visitor_goals')
                    ->andWhere(['v.goalType' => TrackingService::MISSED])
                    ->select([new Expression('COUNT(*)')]),
                'amount' => 'c.amount',
            ])
            ->from(['c' => $converted]);
        $query = (new Query())
            ->select([
                'came',
                'isMissed',
                'visitors' => 'COUNT(*)',
                'sum' => 'SUM([[amount]])',
                'squares' => 'SUM([[amount]] * [[amount]])',
            ])
            ->from(['converted' => $each])
            ->groupBy(['came', 'isMissed']);
        $rows = [];
        foreach ($query->all() as $row) {
            [$variant, $split] = explode(' ', (string) $row['came']) + [1 => '0'];
            $rows[] = [
                'variant' => $variant,
                'split' => (int) $split,
                'isMissed' => (bool) $row['isMissed'],
                'visitors' => (int) $row['visitors'],
                'sum' => (float) $row['sum'],
                'squares' => (float) $row['squares'],
            ];
        }

        return new self($visitors, $missed, array_column($splits, 'shares'), $rows, $isRevenue);
    }

    /** The share of them who came before the traffic split was last changed */
    public function shareBeforeLastChange(): float
    {
        $before = array_filter($this->rows, fn(array $row): bool => $row['split'] > 0);

        return array_sum(array_column($before, 'visitors')) / max(1, array_sum(array_column($this->rows, 'visitors')));
    }

    /**
     * A version's visitors who were counted when they came: how many, and what the converted ones of them add up to
     *
     * @return array{n: int, sum: float, sumSq: float}
     */
    public function counted(string $version): array
    {
        $rows = array_filter(
            $this->rows,
            fn(array $row): bool => !$row['isMissed'] && $row['variant'] === $version
        );

        return [
            'n' => ($this->visitors[$version] ?? 0) - ($this->missed[$version] ?? 0),
            'sum' => array_sum(array_column($rows, 'sum')),
            'sumSq' => array_sum(array_column($rows, 'squares')),
        ];
    }

    /**
     * One version against another, by the visitors who were counted when they came
     *
     * @return array{p: float, better: bool} The p-value, and whether the second one does better
     */
    public function amongCounted(string $first, string $second): array
    {
        [$a, $b] = [$this->counted($first), $this->counted($second)];
        if (min($a['n'], $b['n']) <= 0) {
            return ['p' => 1.0, 'better' => false];
        }
        $pValue = $this->isRevenue
            ? Statistics::welchTest($a, $b)['pValue'] ?? null
            : Statistics::rateDifferencePValue($a['n'], (int) $a['sum'], $b['n'], (int) $b['sum']);

        return ['p' => $pValue ?? 1.0, 'better' => $b['sum'] / $b['n'] > $a['sum'] / $a['n']];
    }

    /** One version against another, by the conversions alone and the traffic split there was when each visitor came */
    public function bySplit(string $first, string $second): ConversionsBySplit
    {
        $result = new ConversionsBySplit();
        foreach ($this->splits as $split => $shares) {
            $ofBoth = ($shares[$first] ?? 0) + ($shares[$second] ?? 0);
            if ($ofBoth === 0) {
                continue;
            }
            $sums = [$first => 0.0, $second => 0.0];
            $squares = 0.0;
            foreach ($this->rows as $row) {
                if ($row['split'] === $split && isset($sums[$row['variant']])) {
                    $sums[$row['variant']] += $row['sum'];
                    $squares += $row['squares'];
                }
            }
            $result->add($shares[$second] / $ofBoth, $sums[$first], $sums[$second], $squares);
        }

        return $result;
    }
}
