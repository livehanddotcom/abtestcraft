<?php

declare(strict_types=1);

namespace livehand\abtestcraft\records;

use craft\db\ActiveRecord;
use craft\records\Element;
use craft\records\Site;
use livehand\abtestcraft\services\PageCacheService;
use yii\db\ActiveQueryInterface;

/**
 * Test record
 *
 * @property int $id
 * @property int $siteId
 * @property string $name
 * @property string $handle
 * @property string|null $hypothesis
 * @property string|null $variantDescription
 * @property string|null $learnings
 * @property string $status
 * @property int $controlEntryId
 * @property string $variantType
 * @property string $goalType
 * @property string|null $goalValue
 * @property string|null $primaryGoalType
 * @property \DateTime|string|null $scheduledStartAt
 * @property \DateTime|string|null $scheduledEndAt
 * @property bool $serveWinner
 * @property string $whenWinnerFound
 * @property array|string|null $guardrail
 * @property \DateTime|string|null $guardrailTriggeredAt
 * @property string|null $guardrailMessage
 * @property \DateTime|null $startedAt
 * @property \DateTime|null $endedAt
 * @property \DateTime|string|null $pausedAt
 * @property int $pausedSeconds
 * @property string|null $winnerVariant
 * @property \DateTime|null $significanceNotifiedAt
 * @property array|string|null $targeting
 * @property string|null $goalScope
 * @property bool $serveWinnerToGroup
 * @property \DateTime $dateCreated
 * @property \DateTime $dateUpdated
 * @property \DateTime|null $dateDeleted
 * @property string $uid
 */
class TestRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%abtestcraft_tests}}';
    }

    /**
     * Every change to a test (starting, pausing, ending, showing its winner, trashing it) goes through here: the
     * pages kept out of Blitz before routing may have changed
     */
    public function afterSave($insert, $changedAttributes): void
    {
        parent::afterSave($insert, $changedAttributes);
        PageCacheService::forgetTestedPages();
    }

    public function afterDelete(): void
    {
        parent::afterDelete();
        PageCacheService::forgetTestedPages();
    }

    public function getSite(): ActiveQueryInterface
    {
        return $this->hasOne(Site::class, ['id' => 'siteId']);
    }

    public function getControlEntry(): ActiveQueryInterface
    {
        return $this->hasOne(Element::class, ['id' => 'controlEntryId']);
    }

    public function getVisitors(): ActiveQueryInterface
    {
        return $this->hasMany(VisitorRecord::class, ['testId' => 'id']);
    }

    public function getDailyStats(): ActiveQueryInterface
    {
        return $this->hasMany(DailyStatsRecord::class, ['testId' => 'id']);
    }
}
