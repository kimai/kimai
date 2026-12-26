<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Export\Base;

use App\Activity\ActivityStatisticService;
use App\Entity\Activity;
use App\Entity\ExportableItem;
use App\Entity\Project;
use App\Model\TimesheetCountedStatistic;
use App\Project\ProjectStatisticService;
use App\Repository\Query\TimesheetQuery;
use Symfony\Bundle\SecurityBundle\Security;

trait RendererTrait
{
    private function isRateVisible(TimesheetQuery $query, ?Security $security): bool
    {
        if ($security === null) {
            return false;
        }

        if ($security->getUser() === null) {
            // for command line export
            return true;
        }

        if (null !== $query->getUser()) {
            return $security->isGranted('view_rate_own_timesheet');
        }

        return $security->isGranted('view_rate_other_timesheet');
    }

    /**
     * @param 'budget'|'time' $permission
     */
    private function isBudgetVisible(string $permission, Project|Activity $subject, ?Security $security): bool
    {
        if ($security === null) {
            return false;
        }

        if ($security->getUser() === null) {
            // for command line export
            return true;
        }

        return $security->isGranted($permission, $subject);
    }

    /**
     * The totals include all records, even those which are not visible for the current user.
     *
     * @return array<string, int|float>
     */
    private function filterBudgetTotals(TimesheetCountedStatistic $statistic, bool $showMoney, bool $showTime): array
    {
        /** @var array<string, int|float> $totals */
        $totals = $statistic->jsonSerialize();

        foreach ($totals as $key => $value) {
            if (!(str_starts_with($key, 'rate') ? $showMoney : $showTime)) {
                $totals[$key] = 0;
            }
        }

        return $totals;
    }

    /**
     * FIXME use statistic events to calculate budgets and do NOT iterate all results!
     *
     * @param ExportableItem[] $exportItems
     * @return array<mixed>
     */
    protected function calculateSummary(array $exportItems): array
    {
        $summary = [];

        foreach ($exportItems as $exportItem) {
            $customerId = 'none';
            $projectId = 'none';
            $activityId = 'none';
            $userId = 'none';
            $customer = null;
            $currency = null;

            if (null !== ($project = $exportItem->getProject())) {
                $projectId = $project->getId();
                $customer = $project->getCustomer();
                if ($customer !== null) {
                    $customerId = $customer->getId();
                    $currency = $customer->getCurrency();
                }
            }

            if (null !== ($activity = $exportItem->getActivity())) {
                $activityId = $exportItem->getActivity()->getId();
            }

            if (null !== ($user = $exportItem->getUser())) {
                $userId = $user->getId();
            }

            $id = $customerId . '_' . $projectId;
            $type = $exportItem->getType();
            $category = $exportItem->getCategory();

            if (!isset($summary[$id])) {
                $summary[$id] = [
                    'customer' => '',
                    'customer_item' => null,
                    'project' => '',
                    'project_item' => null,
                    'activities' => [],
                    'currency' => $currency,
                    'rate' => 0,
                    'rate_internal' => 0,
                    'duration' => 0,
                    'type' => [],
                    'types' => [],
                    'users' => []
                ];

                if ($customer !== null) {
                    $summary[$id]['customer'] = $customer->getName();
                    $summary[$id]['customer_item'] = $customer;
                }

                if ($project !== null) {
                    $summary[$id]['project'] = $project->getName();
                    $summary[$id]['project_item'] = $project;
                }
            }

            if (!isset($summary[$id]['type'][$type])) {
                $summary[$id]['type'][$type] = [
                    'rate' => 0,
                    'rate_internal' => 0,
                    'duration' => 0,
                ];
            }

            if (!isset($summary[$id]['types'][$type][$category])) {
                $summary[$id]['types'][$type][$category] = [
                    'rate' => 0,
                    'rate_internal' => 0,
                    'duration' => 0,
                ];
            }

            if (!isset($summary[$id]['activities'][$activityId])) {
                $summary[$id]['activities'][$activityId] = [
                    'activity' => '',
                    'currency' => $currency,
                    'rate' => 0,
                    'rate_internal' => 0,
                    'duration' => 0,
                    'users' => []
                ];

                if ($activity !== null) {
                    $summary[$id]['activities'][$activityId]['activity'] = $activity->getName();
                    $summary[$id]['activities'][$activityId]['activity_item'] = $activity;
                }
            }

            if (!isset($summary[$id]['users'][$userId])) {
                $summary[$id]['users'][$userId] = [
                    'user' => $user,
                    'rate' => 0,
                    'rate_internal' => 0,
                    'duration' => 0,
                ];
            }
            if (!isset($summary[$id]['activities'][$activityId]['users'][$userId])) {
                $summary[$id]['activities'][$activityId]['users'][$userId] = [
                    'user' => $user,
                    'rate' => 0,
                    'rate_internal' => 0,
                    'duration' => 0,
                ];
            }

            $duration = $exportItem->getDuration();
            if (null === $duration) {
                $duration = 0;
            }

            $rate = $exportItem->getRate();
            $internalRate = $exportItem->getInternalRate() ?? 0;

            // rate
            $summary[$id]['rate'] += $rate;
            $summary[$id]['type'][$type]['rate'] += $rate;
            $summary[$id]['types'][$type][$category]['rate'] += $rate;
            $summary[$id]['users'][$userId]['rate'] += $rate;
            $summary[$id]['activities'][$activityId]['rate'] += $rate;
            $summary[$id]['activities'][$activityId]['users'][$userId]['rate'] += $rate;

            // internal rate
            $summary[$id]['rate_internal'] += $internalRate;
            $summary[$id]['type'][$type]['rate_internal'] += $internalRate;
            $summary[$id]['types'][$type][$category]['rate_internal'] += $internalRate;
            $summary[$id]['users'][$userId]['rate_internal'] += $internalRate;
            $summary[$id]['activities'][$activityId]['rate_internal'] += $internalRate;
            $summary[$id]['activities'][$activityId]['users'][$userId]['rate_internal'] += $internalRate;

            // duration
            $summary[$id]['duration'] += $duration;
            $summary[$id]['type'][$type]['duration'] += $duration;
            $summary[$id]['types'][$type][$category]['duration'] += $duration;
            $summary[$id]['users'][$userId]['duration'] += $duration;
            $summary[$id]['activities'][$activityId]['duration'] += $duration;
            $summary[$id]['activities'][$activityId]['users'][$userId]['duration'] += $duration;
        }

        asort($summary);

        return $summary;
    }

    /**
     * Budgets are only included if the current user has the "budget" (money) or "time" permission for the project.
     *
     * @param ExportableItem[] $exportItems
     * @param TimesheetQuery $query
     * @param ProjectStatisticService $projectStatisticService
     * @return array<mixed>
     */
    protected function calculateProjectBudget(array $exportItems, TimesheetQuery $query, ProjectStatisticService $projectStatisticService, ?Security $security = null): array
    {
        $summary = [];
        $projects = [];
        $showMoney = [];
        $showTime = [];
        $empty = new TimesheetCountedStatistic();

        foreach ($exportItems as $exportItem) {
            $customerId = 'none';
            $projectId = 'none';
            $time = 0;
            $money = 0;

            if (null !== ($project = $exportItem->getProject())) {
                $customerId = $project->getCustomer()?->getId();
                $projectId = $project->getId();
                $projects[] = $project;
                $showMoney[$projectId] ??= $this->isBudgetVisible('budget', $project, $security);
                $showTime[$projectId] ??= $this->isBudgetVisible('time', $project, $security);
                $time = $showTime[$projectId] ? $project->getTimeBudget() : 0;
                $money = $showMoney[$projectId] ? $project->getBudget() : 0;
            }

            $id = $customerId . '_' . $projectId;

            if (!isset($summary[$id])) {
                $summary[$id] = [
                    'totals' => $empty->jsonSerialize(),
                    'time' => $time,
                    'money' => $money,
                    'time_left' => null,
                    'money_left' => null,
                    'time_left_total' => null,
                    'money_left_total' => null,
                ];
            }
        }

        $today = $this->getToday($query);

        $allBudgets = $projectStatisticService->getBudgetStatisticModelForProjects($projects, $today);

        foreach ($allBudgets as $projectId => $statisticModel) {
            $project = $statisticModel->getProject();
            $id = $project->getCustomer()?->getId() . '_' . $projectId;
            $total = $statisticModel->getStatisticTotal();
            if ($total === null) {
                continue;
            }
            $moneyVisible = $showMoney[$projectId] ?? false;
            $timeVisible = $showTime[$projectId] ?? false;
            $summary[$id]['totals'] = $this->filterBudgetTotals($total, $moneyVisible, $timeVisible);
            if ($timeVisible && $statisticModel->hasTimeBudget()) {
                $summary[$id]['time_left'] = $statisticModel->getTimeBudgetOpenRelative();
                $summary[$id]['time_left_total'] = $statisticModel->getTimeBudgetOpen();
            }
            if ($moneyVisible && $statisticModel->hasBudget()) {
                $summary[$id]['money_left'] = $statisticModel->getBudgetOpenRelative();
                $summary[$id]['money_left_total'] = $statisticModel->getBudgetOpen();
            }
        }

        return $summary;
    }

    private function getToday(TimesheetQuery $query): \DateTime
    {
        $end = $query->getEnd();

        if ($end !== null) {
            return $end;
        }

        if ($query->getCurrentUser() !== null) {
            $timezone = $query->getCurrentUser()->getTimezone();

            return new \DateTime('now', new \DateTimeZone($timezone));
        }

        if ($query->getUser() !== null) {
            $timezone = $query->getUser()->getTimezone();

            return new \DateTime('now', new \DateTimeZone($timezone));
        }

        return new \DateTime();
    }

    /**
     * Budgets are only included if the current user has the "budget" (money) or "time" permission for the activity.
     *
     * @param ExportableItem[] $exportItems
     * @param TimesheetQuery $query
     * @param ActivityStatisticService $activityStatisticService
     * @return array<mixed>
     */
    protected function calculateActivityBudget(array $exportItems, TimesheetQuery $query, ActivityStatisticService $activityStatisticService, ?Security $security = null): array
    {
        $summary = [];
        $activities = [];
        $showMoney = [];
        $showTime = [];
        $empty = new TimesheetCountedStatistic();

        foreach ($exportItems as $exportItem) {
            $customerId = 'none';
            $projectId = 'none';

            if (null === ($activity = $exportItem->getActivity())) {
                continue;
            }

            if ($activity->isGlobal()) {
                continue;
            }

            $activities[] = $activity;

            if (null !== ($project = $exportItem->getProject())) {
                $projectId = $project->getId();
                $customerId = $project->getCustomer()?->getId();
            }

            $id = $customerId . '_' . $projectId;

            if (!isset($summary[$id])) {
                $summary[$id] = [];
            }

            $activityId = $activity->getId();
            $showMoney[$activityId] ??= $this->isBudgetVisible('budget', $activity, $security);
            $showTime[$activityId] ??= $this->isBudgetVisible('time', $activity, $security);

            if (!isset($summary[$id][$activityId])) {
                $summary[$id][$activityId] = [
                    'totals' => $empty->jsonSerialize(),
                    'time' => $showTime[$activityId] ? $activity->getTimeBudget() : 0,
                    'money' => $showMoney[$activityId] ? $activity->getBudget() : 0,
                    'time_left' => null,
                    'money_left' => null,
                    'time_left_total' => null,
                    'money_left_total' => null,
                ];
            }
        }

        $today = $this->getToday($query);

        $allBudgets = $activityStatisticService->getBudgetStatisticModelForActivities($activities, $today);

        foreach ($allBudgets as $activityId => $statisticModel) {
            $project = $statisticModel->getActivity()->getProject();
            if ($project === null) {
                continue;
            }
            $id = $project->getCustomer()?->getId() . '_' . $project->getId();
            $total = $statisticModel->getStatisticTotal();
            $moneyVisible = $showMoney[$activityId] ?? false;
            $timeVisible = $showTime[$activityId] ?? false;
            if ($total !== null) {
                $summary[$id][$activityId]['totals'] = $this->filterBudgetTotals($total, $moneyVisible, $timeVisible);
            }
            if ($timeVisible && $statisticModel->hasTimeBudget()) {
                $summary[$id][$activityId]['time_left'] = $statisticModel->getTimeBudgetOpenRelative();
                $summary[$id][$activityId]['time_left_total'] = $statisticModel->getTimeBudgetOpen();
            }
            if ($moneyVisible && $statisticModel->hasBudget()) {
                $summary[$id][$activityId]['money_left'] = $statisticModel->getBudgetOpenRelative();
                $summary[$id][$activityId]['money_left_total'] = $statisticModel->getBudgetOpen();
            }
        }

        return $summary;
    }
}
