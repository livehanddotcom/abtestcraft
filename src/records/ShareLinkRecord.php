<?php

declare(strict_types=1);

namespace livehand\abtestcraft\records;

use craft\db\ActiveRecord;
use yii\db\ActiveQueryInterface;

/**
 * Share link record
 *
 * @property int $id
 * @property int $testId
 * @property string $type
 * @property string $token
 * @property string|null $label
 * @property string|null $expiresAt
 * @property string|null $lastUsedAt
 * @property int|null $createdById
 * @property string $dateCreated
 * @property string $dateUpdated
 * @property string $uid
 */
class ShareLinkRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return '{{%abtestcraft_share_links}}';
    }

    public function getTest(): ActiveQueryInterface
    {
        return $this->hasOne(TestRecord::class, ['id' => 'testId']);
    }
}
