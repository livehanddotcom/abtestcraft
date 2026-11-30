<?php

declare(strict_types=1);

namespace livehand\abtestcraft\records;

use craft\db\ActiveRecord;

/**
 * Something that happened to a test, or a note about it
 *
 * @property int $id
 * @property int $testId
 * @property string $type
 * @property int|null $userId
 * @property array|string|null $data
 * @property string|null $note
 * @property int|null $noteUserId
 * @property \DateTime|string|null $noteUpdatedAt
 * @property \DateTime|string $eventAt
 * @property \DateTime|string $dateCreated
 * @property \DateTime|string $dateUpdated
 * @property string $uid
 */
class ActivityRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%abtestcraft_activity}}';
    }
}
