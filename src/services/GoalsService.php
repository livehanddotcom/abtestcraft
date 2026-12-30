<?php

declare(strict_types=1);

namespace livehand\abtestcraft\services;

use Craft;
use craft\base\Component;
use craft\helpers\DateTimeHelper;
use craft\helpers\Json;
use livehand\abtestcraft\helpers\TestedPages;
use livehand\abtestcraft\models\Goal;
use livehand\abtestcraft\models\Test;
use livehand\abtestcraft\records\GoalRecord;
use DateTime;

/**
 * Goals service - CRUD operations for conversion goals
 */
class GoalsService extends Component
{
    /**
     * Get all goals for a test
     */
    public function getGoalsByTestId(int $testId): array
    {
        $records = GoalRecord::find()
            ->where(['testId' => $testId])
            ->orderBy(['sortOrder' => SORT_ASC, 'id' => SORT_ASC])
            ->all();

        return array_map(fn($record) => $this->createModelFromRecord($record), $records);
    }

    /**
     * Get enabled goals for a test
     */
    public function getEnabledGoalsByTestId(int $testId): array
    {
        $records = GoalRecord::find()
            ->where(['testId' => $testId, 'isEnabled' => true])
            ->orderBy(['sortOrder' => SORT_ASC, 'id' => SORT_ASC])
            ->all();

        return array_map(fn($record) => $this->createModelFromRecord($record), $records);
    }

    /**
     * Several tests' enabled goals, in one query
     *
     * @param int[] $testIds
     * @return array<int, Goal[]> By test ID, in each test's order
     */
    public function getEnabledGoalsByTestIds(array $testIds): array
    {
        $goals = array_fill_keys($testIds, []);
        if ($testIds === []) {
            return [];
        }
        /** @var GoalRecord[] $records */
        $records = GoalRecord::find()
            ->where(['testId' => $testIds, 'isEnabled' => true])
            ->orderBy(['sortOrder' => SORT_ASC, 'id' => SORT_ASC])
            ->all();
        foreach ($records as $record) {
            $goals[(int) $record->testId][] = $this->createModelFromRecord($record);
        }

        return $goals;
    }

    /**
     * Get a goal by ID
     */
    public function getGoalById(int $id): ?Goal
    {
        $record = GoalRecord::findOne($id);

        if (!$record) {
            return null;
        }

        return $this->createModelFromRecord($record);
    }

    /**
     * Get a goal by test ID and type
     */
    public function getGoalByTestAndType(int $testId, string $goalType): ?Goal
    {
        $record = GoalRecord::findOne([
            'testId' => $testId,
            'goalType' => $goalType,
        ]);

        if (!$record) {
            return null;
        }

        return $this->createModelFromRecord($record);
    }

    /**
     * Save a goal
     */
    public function saveGoal(Goal $goal): bool
    {
        if (!$goal->validate()) {
            return false;
        }

        if ($goal->id) {
            $record = GoalRecord::findOne($goal->id);
            if (!$record) {
                return false;
            }
        } else {
            $record = new GoalRecord();
        }

        $record->testId = $goal->testId;
        $record->goalType = $goal->goalType;
        $record->isEnabled = $goal->isEnabled;
        $record->config = $goal->config;
        $record->sortOrder = $goal->sortOrder;

        if (!$record->save()) {
            $goal->addErrors($record->getErrors());
            return false;
        }

        $goal->id = (int) $record->id;
        $goal->dateCreated = DateTimeHelper::toDateTime($record->dateCreated) ?: null;
        $goal->dateUpdated = DateTimeHelper::toDateTime($record->dateUpdated) ?: null;
        $goal->uid = $record->uid;

        return true;
    }

    /**
     * Save multiple goals for a test (replaces all existing goals)
     */
    public function saveGoalsForTest(Test $test, array $goalsData): bool
    {
        if (!$test->id) {
            return false;
        }

        $transaction = Craft::$app->getDb()->beginTransaction();
        try {
            // Delete existing goals
            GoalRecord::deleteAll(['testId' => $test->id]);

            // Save new goals
            $sortOrder = 0;
            foreach ($goalsData as $goalData) {
                if (!($goalData['isEnabled'] ?? false)) {
                    continue;
                }

                $goal = new Goal();
                $goal->testId = $test->id;
                $goal->goalType = $goalData['goalType'];
                $goal->isEnabled = true;
                $goal->config = $goalData['config'] ?? null;
                $goal->sortOrder = $sortOrder++;

                if (!$this->saveGoal($goal)) {
                    $transaction->rollBack();
                    return false;
                }
            }

            $transaction->commit();
            // The script on the test's pages has its goals in it
            TestedPages::forget();
            return true;
        } catch (\Exception $e) {
            $transaction->rollBack();
            Craft::error('Failed to save goals for test: ' . $e->getMessage(), 'abtestcraft');
            return false;
        }
    }

    /**
     * Delete a goal
     */
    public function deleteGoal(Goal $goal): bool
    {
        if (!$goal->id) {
            return false;
        }

        $record = GoalRecord::findOne($goal->id);

        if (!$record) {
            return false;
        }

        return (bool) $record->delete();
    }

    /**
     * Delete all goals for a test
     */
    public function deleteGoalsByTestId(int $testId): bool
    {
        return (bool) GoalRecord::deleteAll(['testId' => $testId]);
    }

    /**
     * Get goals config for JavaScript tracking
     *
     * @param Goal[]|null $goals The test's enabled goals, when they're loaded already
     */
    public function getGoalsJsConfig(int $testId, ?array $goals = null): array
    {
        $goals ??= $this->getEnabledGoalsByTestId($testId);

        $config = [];
        foreach ($goals as $goal) {
            // Commerce goals are counted on the server only
            if ($goal->isServerSide()) {
                continue;
            }
            $config[$goal->goalType] = $goal->toJsConfig();
        }

        return $config;
    }

    /**
     * Create default goals from legacy test data
     * Used for backward compatibility when migrating from single-goal to multi-goal
     */
    public function createDefaultGoalsFromLegacy(Test $test): bool
    {
        if (!$test->id || !$test->goalType) {
            return false;
        }

        // Check if goals already exist
        $existingGoals = $this->getGoalsByTestId($test->id);
        if (!empty($existingGoals)) {
            return true; // Already migrated
        }

        $goal = new Goal();
        $goal->testId = $test->id;
        $goal->goalType = $test->goalType;
        $goal->isEnabled = true;

        // Build config based on legacy goalType and goalValue
        switch ($test->goalType) {
            case Goal::TYPE_PAGE:
                $goal->setPageConfig($test->goalValue ?? '', Goal::MATCH_EXACT);
                break;
            case Goal::TYPE_DOWNLOAD:
                $extensions = $test->goalValue
                    ? array_map('trim', explode(',', $test->goalValue))
                    : ['pdf', 'doc', 'docx', 'zip'];
                $goal->setDownloadConfig($extensions);
                break;
            case Goal::TYPE_FORM:
                $goal->setFormConfig(
                    '.freeform-form, form',
                    Goal::SUCCESS_ANY,
                    null
                );
                break;
            // Phone and Email don't need config
        }

        return $this->saveGoal($goal);
    }

    /**
     * Create model from record
     */
    private function createModelFromRecord(GoalRecord $record): Goal
    {
        $goal = new Goal();
        // Cast integer columns (may be strings depending on DB driver)
        $goal->id = (int) $record->id;
        $goal->testId = (int) $record->testId;
        $goal->goalType = $record->goalType;
        $goal->isEnabled = (bool) $record->isEnabled;
        $goal->config = is_string($record->config) ? Json::decode($record->config) : $record->config;
        $goal->sortOrder = $record->sortOrder !== null ? (int) $record->sortOrder : null;
        $goal->dateCreated = DateTimeHelper::toDateTime($record->dateCreated) ?: null;
        $goal->dateUpdated = DateTimeHelper::toDateTime($record->dateUpdated) ?: null;
        $goal->uid = $record->uid;

        return $goal;
    }
}
