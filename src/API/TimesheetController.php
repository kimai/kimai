<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\API;

use App\API\Serializer\RateExclusionStrategy;
use App\Doctrine\Identifier;
use App\Entity\Timesheet;
use App\Entity\User;
use App\Event\RecentActivityEvent;
use App\Event\TimesheetDuplicatePostEvent;
use App\Event\TimesheetDuplicatePreEvent;
use App\Event\TimesheetMetaDefinitionEvent;
use App\Form\API\TimesheetApiEditForm;
use App\Repository\ActivityRepository;
use App\Repository\CustomerRepository;
use App\Repository\ProjectRepository;
use App\Repository\Query\TimesheetQuery;
use App\Repository\TagRepository;
use App\Repository\TimesheetRepository;
use App\Repository\UserRepository;
use App\Timesheet\TimesheetService;
use App\Timesheet\TrackingMode\TrackingModeInterface;
use App\Utils\SearchTerm;
use App\Validator\MetaFieldValidator;
use App\Validator\ValidationFailedException;
use FOS\RestBundle\Controller\Annotations as Rest;
use FOS\RestBundle\Request\ParamFetcherInterface;
use FOS\RestBundle\View\View;
use FOS\RestBundle\View\ViewHandlerInterface;
use OpenApi\Attributes as OA;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints;

#[Route(path: '/timesheets')]
#[IsGranted('API')]
#[OA\Tag(name: 'Timesheet')]
final class TimesheetController extends BaseApiController
{
    private const array GROUPS_ENTITY = ['Default', 'Entity', 'Timesheet', 'Timesheet_Entity', 'Not_Expanded'];
    private const array GROUPS_ENTITY_FULL = ['Default', 'Entity', 'Timesheet', 'Timesheet_Entity', 'Expanded'];
    private const array GROUPS_FORM = ['Default', 'Entity', 'Timesheet', 'Not_Expanded'];
    private const array GROUPS_COLLECTION = ['Default', 'Collection', 'Timesheet', 'Not_Expanded'];
    private const array GROUPS_COLLECTION_FULL = ['Default', 'Collection', 'Timesheet', 'Expanded'];
    public const int RECENT_ACTIVITIES_MAX_SIZE = 100;

    public function __construct(
        private readonly ViewHandlerInterface $viewHandler,
        private readonly TimesheetRepository $repository,
        private readonly TagRepository $tagRepository,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly TimesheetService $service,
        private readonly AuthorizationCheckerInterface $security
    ) {
    }

    protected function getTrackingMode(): TrackingModeInterface
    {
        return $this->service->getActiveTrackingMode();
    }

    /**
     * The rate groups are always requested, the per-record permission filtering
     * is applied by the RateExclusionStrategy.
     *
     * @param array<string> $groups
     * @param array<string> $rateGroups
     */
    private function renderRateAwareView(View $view, array $groups, array $rateGroups): Response
    {
        $context = $view->getContext();
        $context->setGroups(array_merge($groups, $rateGroups));
        $context->addExclusionStrategy(new RateExclusionStrategy($this->security));

        return $this->viewHandler->handle($view);
    }

    /**
     * @param iterable<Timesheet> $timesheets
     * @param array<string> $groups
     */
    private function renderCollection(iterable $timesheets, array $groups): Response
    {
        return $this->renderRateAwareView(new View($timesheets, Response::HTTP_OK), $groups, ['Timesheet_Rate']);
    }

    /**
     * @param array<string> $groups
     */
    private function renderEntity(Timesheet $timesheet, array $groups): Response
    {
        return $this->renderRateAwareView(new View($timesheet, Response::HTTP_OK), $groups, ['Timesheet_Rate', 'Timesheet_Entity_Rate']);
    }

    /**
     * Fetch timesheets
     */
    #[IsGranted(new Expression("is_granted('view_own_timesheet') or is_granted('view_other_timesheet')"))]
    #[OA\Response(response: 200, description: 'Returns a collection of timesheets. The datetime fields are given in the users local time including the timezone offset (ISO-8601).', content: new OA\JsonContent(type: 'array', items: new OA\Items(ref: '#/components/schemas/TimesheetCollection')))]
    #[Route(methods: ['GET'], path: '', name: 'get_timesheets')]
    #[Rest\QueryParam(name: 'user', requirements: '\d+|all', strict: true, nullable: true, description: "User ID to filter timesheets. Needs permission 'view_other_timesheet', pass 'all' to fetch data for all user (default: current user)")]
    #[Rest\QueryParam(name: 'users', map: true, requirements: '\d+', strict: true, nullable: true, default: [], description: 'List of user IDs to filter, e.g.: users[]=1&users[]=2 (ignored if user=all)')]
    #[Rest\QueryParam(name: 'customer', requirements: '\d+', strict: true, nullable: true, description: 'Customer ID to filter timesheets')]
    #[Rest\QueryParam(name: 'customers', map: true, requirements: '\d+', strict: true, nullable: true, default: [], description: 'List of customer IDs to filter, e.g.: customers[]=1&customers[]=2')]
    #[Rest\QueryParam(name: 'project', requirements: '\d+', strict: true, nullable: true, description: 'Project ID to filter timesheets')]
    #[Rest\QueryParam(name: 'projects', map: true, requirements: '\d+', strict: true, nullable: true, default: [], description: 'List of project IDs to filter, e.g.: projects[]=1&projects[]=2')]
    #[Rest\QueryParam(name: 'activity', requirements: '\d+', strict: true, nullable: true, description: 'Activity ID to filter timesheets')]
    #[Rest\QueryParam(name: 'activities', map: true, requirements: '\d+', strict: true, nullable: true, default: [], description: 'List of activity IDs to filter, e.g.: activities[]=1&activities[]=2')]
    #[Rest\QueryParam(name: 'page', requirements: '\d+', strict: true, nullable: true, description: 'The page to display, renders a 404 if not found (default: 1)')]
    #[Rest\QueryParam(name: 'size', requirements: '\d+', strict: true, nullable: true, description: 'The amount of entries for each page (default: 50, max: 500)')]
    #[Rest\QueryParam(name: 'tags', map: true, strict: true, nullable: true, default: [], description: 'List of tag names, e.g. tags[]=bar&tags[]=foo')]
    #[Rest\QueryParam(name: 'orderBy', requirements: 'id|begin|end|rate', strict: true, nullable: true, description: 'The field by which results will be ordered. Allowed values: id, begin, end, rate (default: begin)')]
    #[Rest\QueryParam(name: 'order', requirements: 'ASC|DESC', strict: true, nullable: true, description: 'The result order. Allowed values: ASC, DESC (default: DESC)')]
    #[Rest\QueryParam(name: 'begin', requirements: [new Constraints\DateTime(format: 'Y-m-d\TH:i:s')], strict: true, nullable: true, description: 'Only records started at or after this date-time will be included (format: HTML5 datetime-local, e.g. YYYY-MM-DDThh:mm:ss)')]
    #[Rest\QueryParam(name: 'end', requirements: [new Constraints\DateTime(format: 'Y-m-d\TH:i:s')], strict: true, nullable: true, description: 'Only records started at or before this date-time will be included (format: HTML5 datetime-local, e.g. YYYY-MM-DDThh:mm:ss)')]
    #[Rest\QueryParam(name: 'exported', requirements: '0|1', strict: true, nullable: true, description: 'Use this flag if you want to filter for export state. Allowed values: 0=not exported, 1=exported (default: all)')]
    #[Rest\QueryParam(name: 'active', requirements: '0|1', strict: true, nullable: true, description: 'Filter for running/active records. Allowed values: 0=stopped, 1=active (default: all)')]
    #[Rest\QueryParam(name: 'billable', requirements: '0|1', strict: true, nullable: true, description: 'Filter for non-/billable records. Allowed values: 0=non-billable, 1=billable (default: all)')]
    #[Rest\QueryParam(name: 'full', requirements: '0|1|true|false', strict: true, nullable: true, description: 'Allows to fetch full objects including subresources. Allowed values: 0|1|false|true (default: false)')]
    #[Rest\QueryParam(name: 'term', description: 'Free search term', nullable: true)]
    #[Rest\QueryParam(name: 'modified_after', requirements: [new Constraints\DateTime(format: 'Y-m-d\TH:i:s')], strict: true, nullable: true, description: 'Only records changed after this date will be included. You need to pass in a UTC date-time, as this field is stored in UTC (format: HTML5 datetime-local, e.g. YYYY-MM-DDThh:mm:ss)')]
    public function cgetAction(ParamFetcherInterface $paramFetcher, CustomerRepository $customerRepository, ProjectRepository $projectRepository, ActivityRepository $activityRepository, UserRepository $userRepository): Response
    {
        $query = new TimesheetQuery(false);
        $this->prepareQuery($query, $paramFetcher);
        $seeAll = false;

        if ($this->isGranted('view_other_timesheet')) {
            /** @var array<int> $users */
            $users = $paramFetcher->get('users');
            $userId = $paramFetcher->get('user');

            if ('all' === $userId) {
                $seeAll = true;
            } elseif (\is_string($userId) && $userId !== '') {
                $users[] = (int) $userId;
            }

            if (!$seeAll) {
                foreach ($userRepository->findByIds($users) as $user) {
                    // filtering by user requires access to the user account, which is stricter than the access to a
                    // single timesheet by design, see RolePermissionManager::checkTeamAccessTimesheet()
                    if (!$this->isGranted('access_user', $user)) {
                        throw $this->createAccessDeniedException('Cannot access user: ' . $user->getId());
                    }
                    $query->addUser($user);
                }
            }
        }

        if ($seeAll) {
            $query->setUser(null);
        } elseif (!$query->hasUsers()) {
            $query->setUser($this->getUser());
        }

        /** @var array<int> $customers */
        $customers = $paramFetcher->get('customers');
        $cu = $paramFetcher->get('customer');
        if (\is_string($cu) && $cu !== '') {
            $customers[] = $cu;
        }

        foreach ($customerRepository->findByIds(array_unique($customers)) as $customer) {
            if (!$this->isGranted('access', $customer)) {
                throw $this->createAccessDeniedException('Cannot access Customer: ' . $customer->getId());
            }
            $query->addCustomer($customer);
        }

        /** @var array<int> $projects */
        $projects = $paramFetcher->get('projects');
        $pr = $paramFetcher->get('project');
        if (\is_string($pr) && $pr !== '') {
            $projects[] = $pr;
        }

        foreach ($projectRepository->findByIds(array_unique($projects)) as $project) {
            if (!$this->isGranted('access', $project)) {
                throw $this->createAccessDeniedException('Cannot access Project: ' . $project->getId());
            }
            $query->addProject($project);
        }

        /** @var array<int> $activities */
        $activities = $paramFetcher->get('activities');
        $ac = $paramFetcher->get('activity');
        if (\is_string($ac) && $ac !== '') {
            $activities[] = $ac;
        }

        foreach ($activityRepository->findByIds(array_unique($activities)) as $activity) {
            if (!$this->isGranted('access', $activity)) {
                throw $this->createAccessDeniedException('Cannot access Activity: ' . $activity->getId());
            }
            $query->addActivity($activity);
        }

        /** @var array<string> $tags */
        $tags = $paramFetcher->get('tags');
        if (\is_array($tags) && \count($tags) > 0) {
            $tagsByName = $this->tagRepository->findTagsByName($tags, true);
            if (\count($tagsByName) === 0) {
                throw new BadRequestHttpException('Given tags were not found');
            }
            foreach ($tagsByName as $tag) {
                $query->addTag($tag);
            }
        }

        $factory = $this->getDateTimeFactory();

        $begin = $paramFetcher->get('begin');
        if (\is_string($begin) && $begin !== '') {
            $query->setBegin($factory->createDateTime($begin));
        }

        $end = $paramFetcher->get('end');
        if (\is_string($end) && $end !== '') {
            $query->setEnd($factory->createDateTime($end));
        }

        $active = $paramFetcher->get('active');
        if (\is_string($active) && $active !== '') {
            $active = (int) $active;
            if ($active === 1) {
                $query->setState(TimesheetQuery::STATE_RUNNING);
            } elseif ($active === 0) {
                $query->setState(TimesheetQuery::STATE_STOPPED);
            }
        }

        $billable = $paramFetcher->get('billable');
        if (\is_string($billable) && $billable !== '') {
            $billable = (int) $billable;
            if ($billable === 1) {
                $query->setBillable(true);
            } elseif ($billable === 0) {
                $query->setBillable(false);
            }
        }

        $exported = $paramFetcher->get('exported');
        if (\is_string($exported) && $exported !== '') {
            $exported = (int) $exported;
            if ($exported === 1) {
                $query->setExported(TimesheetQuery::STATE_EXPORTED);
            } elseif ($exported === 0) {
                $query->setExported(TimesheetQuery::STATE_NOT_EXPORTED);
            }
        }

        $term = $paramFetcher->get('term');
        if (\is_string($term) && $term !== '') {
            $query->setSearchTerm(new SearchTerm($term));
        }

        $modifiedAfter = $paramFetcher->get('modified_after');
        if (\is_string($modifiedAfter)) {
            $query->setModifiedAfter(new \DateTimeImmutable($modifiedAfter, new \DateTimeZone('UTC')));
        }

        $data = $this->repository->getPagerfantaForQuery($query);

        $groups = self::GROUPS_COLLECTION;

        $full = $paramFetcher->get('full');
        if ($full === '1' || $full === 'true') {
            $groups = self::GROUPS_COLLECTION_FULL;
        }

        return $this->renderCollection($data, $groups);
    }

    /**
     * Fetch timesheet
     */
    // includes records of privileged users without team by design, see RolePermissionManager::checkTeamAccessTimesheet()
    #[IsGranted('view', 'timesheet')]
    #[OA\Response(response: 200, description: 'Returns one timesheet. Be aware that the datetime fields are given in the users local time including the timezone offset via ISO 8601.', content: new OA\JsonContent(ref: '#/components/schemas/TimesheetEntity'))]
    #[OA\Parameter(name: 'id', in: 'path', description: 'Timesheet ID to fetch', required: true)]
    #[Route(methods: ['GET'], path: '/{id}', name: 'get_timesheet', requirements: ['id' => Identifier::ROUTE_REQUIREMENT])]
    public function getAction(Timesheet $timesheet): Response
    {
        return $this->renderEntity($timesheet, self::GROUPS_ENTITY);
    }

    /**
     * Create timesheet
     */
    #[IsGranted('create_own_timesheet')]
    #[OA\Post(description: 'Creates a new timesheet for the current user and returns it afterwards.', responses: [new OA\Response(response: 200, description: 'Returns the new created timesheet', content: new OA\JsonContent(ref: '#/components/schemas/TimesheetEntity'))])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/TimesheetEditForm'))]
    #[Route(methods: ['POST'], path: '', name: 'post_timesheet')]
    #[Rest\QueryParam(name: 'full', strict: true, nullable: true, description: 'Allows to fetch fully serialized objects including subresources (TimesheetExpanded). Allowed values: true (default: false)')]
    public function postAction(Request $request, ParamFetcherInterface $paramFetcher): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $timesheet = $this->service->createNewTimesheet($user, $request);

        $mode = $this->getTrackingMode();

        $form = $this->createForm(TimesheetApiEditForm::class, $timesheet, [
            'include_rate' => $this->isGranted('edit_rate', $timesheet),
            'include_exported' => $this->isGranted('edit_export', $timesheet),
            'include_billable' => $this->isGranted('edit_billable', $timesheet),
            'include_user' => $this->isGranted('create_other_timesheet'),
            'allow_begin_datetime' => $mode->canUpdateTimesWithAPI(),
            'allow_end_datetime' => $mode->canUpdateTimesWithAPI(),
            'date_format' => self::DATE_FORMAT,
        ]);

        $form->submit($request->request->all(), false);

        if ($form->isValid()) {
            try {
                $this->service->saveTimesheet($timesheet);

                if (null !== $paramFetcher->get('full')) {
                    return $this->renderEntity($timesheet, self::GROUPS_ENTITY_FULL);
                }

                return $this->renderEntity($timesheet, self::GROUPS_ENTITY);
            } catch (ValidationFailedException $ex) {
                $form->addError(new FormError($ex->getMessage()));
            }
        }

        $view = new View($form);
        $view->getContext()->setGroups(self::GROUPS_FORM);

        return $this->viewHandler->handle($view);
    }

    /**
     * Update timesheet
     */
    // includes records of privileged users without team by design, see RolePermissionManager::checkTeamAccessTimesheet()
    #[IsGranted('edit', 'timesheet')]
    #[OA\Patch(description: 'Update timesheet, you can pass all or just a subset of the attributes.', responses: [new OA\Response(response: 200, description: 'Returns the updated timesheet', content: new OA\JsonContent(ref: '#/components/schemas/TimesheetEntity'))])]
    #[OA\Parameter(name: 'id', in: 'path', description: 'Timesheet ID to update', required: true)]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/TimesheetEditForm'))]
    #[Route(methods: ['PATCH'], path: '/{id}', name: 'patch_timesheet', requirements: ['id' => Identifier::ROUTE_REQUIREMENT])]
    public function patchAction(Request $request, Timesheet $timesheet): Response
    {
        $event = new TimesheetMetaDefinitionEvent($timesheet);
        $this->dispatcher->dispatch($event);

        $mode = $this->getTrackingMode();

        $form = $this->createForm(TimesheetApiEditForm::class, $timesheet, [
            'include_rate' => $this->isGranted('edit_rate', $timesheet),
            'include_exported' => $this->isGranted('edit_export', $timesheet),
            'include_billable' => $this->isGranted('edit_billable', $timesheet),
            'include_user' => $this->isGranted('edit_other_timesheet'),
            'allow_begin_datetime' => $mode->canUpdateTimesWithAPI(),
            'allow_end_datetime' => $mode->canUpdateTimesWithAPI(),
            'date_format' => self::DATE_FORMAT,
        ]);

        $form->setData($timesheet);
        $form->submit($request->request->all(), false);

        if (false === $form->isValid()) {
            $view = new View($form, Response::HTTP_OK);
            $view->getContext()->setGroups(self::GROUPS_FORM);

            return $this->viewHandler->handle($view);
        }

        $this->service->saveTimesheet($timesheet);

        return $this->renderEntity($timesheet, self::GROUPS_ENTITY);
    }

    /**
     * Delete timesheet
     */
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    // includes records of privileged users without team by design, see RolePermissionManager::checkTeamAccessTimesheet()
    #[IsGranted('delete', 'timesheet')]
    #[OA\Delete(responses: [new OA\Response(response: 204, description: 'Delete one timesheet')])]
    #[OA\Parameter(name: 'id', in: 'path', description: 'Timesheet ID to delete', required: true)]
    #[Route(methods: ['DELETE'], path: '/{id}', name: 'delete_timesheet', requirements: ['id' => Identifier::ROUTE_REQUIREMENT])]
    public function deleteAction(Timesheet $timesheet): Response
    {
        $this->service->deleteTimesheet($timesheet);

        $view = new View(null, Response::HTTP_NO_CONTENT);

        return $this->viewHandler->handle($view);
    }

    /**
     * Fetch recent user activities
     */
    #[IsGranted('view_own_timesheet')]
    #[OA\Response(response: 200, description: 'Returns a collection of recent user activities (always the latest entry of a unique working set grouped by customer, project and activity)', content: new OA\JsonContent(type: 'array', items: new OA\Items(ref: '#/components/schemas/TimesheetCollectionExpanded')))]
    #[Route(methods: ['GET'], path: '/recent', name: 'recent_timesheet')]
    #[Rest\QueryParam(name: 'begin', requirements: [new Constraints\DateTime(format: 'Y-m-d\TH:i:s')], strict: true, nullable: true, description: 'Only records started at or after this date-time will be included (format: HTML5 datetime-local, e.g. YYYY-MM-DDThh:mm:ss)')]
    #[Rest\QueryParam(name: 'size', requirements: '\d+', strict: true, nullable: true, description: 'The amount of entries (default: 10, maximum: ' . self::RECENT_ACTIVITIES_MAX_SIZE . ')')]
    public function recentAction(ParamFetcherInterface $paramFetcher): Response
    {
        $user = $this->getUser();
        $begin = null;
        $limit = 10;

        $reqLimit = $paramFetcher->get('size');
        if (\is_string($reqLimit) && $reqLimit !== '') {
            $limit = min((int) $reqLimit, self::RECENT_ACTIVITIES_MAX_SIZE);
        }

        $reqBegin = $paramFetcher->get('begin');
        if (\is_string($reqBegin)) {
            $begin = $this->getDateTimeFactory($user)->createDateTime($reqBegin);
        }

        $data = $this->repository->getRecentActivities($user, $begin, $limit);

        $recentActivity = new RecentActivityEvent($user, $data);
        $this->dispatcher->dispatch($recentActivity);

        $recent = $recentActivity->getRecentActivities();

        return $this->renderCollection($recent, self::GROUPS_COLLECTION_FULL);
    }

    /**
     * Fetch active timesheets
     */
    #[IsGranted('view_own_timesheet')]
    #[OA\Response(response: 200, description: 'Returns a collection of active timesheets for the current user', content: new OA\JsonContent(type: 'array', items: new OA\Items(ref: '#/components/schemas/TimesheetCollectionExpanded')))]
    #[Route(methods: ['GET'], path: '/active', name: 'active_timesheet')]
    public function activeAction(): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $data = $this->repository->getActiveEntries($user);

        return $this->renderCollection($data, self::GROUPS_COLLECTION_FULL);
    }

    /**
     * Stop active timesheet
     */
    #[IsGranted('stop', 'timesheet')]
    #[OA\Response(response: 200, description: 'Stops an active timesheet and returns it afterwards.', content: new OA\JsonContent(ref: '#/components/schemas/TimesheetEntity'))]
    #[OA\Parameter(name: 'id', in: 'path', description: 'Timesheet ID to stop', required: true)]
    #[Route(methods: ['PATCH'], path: '/{id}/stop', name: 'stop_timesheet', requirements: ['id' => Identifier::ROUTE_REQUIREMENT])]
    public function stopAction(Timesheet $timesheet): Response
    {
        $this->service->stopTimesheet($timesheet);

        return $this->renderEntity($timesheet, self::GROUPS_ENTITY);
    }

    /**
     * Restart timesheet
     *
     * The restarted timesheet will be created for the current user
     */
    #[IsGranted('start', 'timesheet')]
    #[OA\Response(response: 200, description: 'Restart a timesheet for the same customer, project, activity combination. The current user will be the owner of the new record. Kimai tries to stop running records, which is expected to fail depending on the configured rules. Data will be copied from the original record if requested.', content: new OA\JsonContent(ref: '#/components/schemas/TimesheetEntity'))]
    #[OA\Parameter(name: 'id', in: 'path', description: 'Timesheet ID to restart', required: true)]
    #[Route(methods: ['PATCH'], path: '/{id}/restart', name: 'restart_timesheet', requirements: ['id' => Identifier::ROUTE_REQUIREMENT])]
    #[Rest\RequestParam(name: 'copy', requirements: 'all', strict: true, nullable: true, description: 'Whether data should be copied to the new entry. Allowed values: all (default: nothing is copied)')]
    #[Rest\RequestParam(name: 'begin', requirements: [new Constraints\DateTime(format: 'Y-m-d\TH:i:s')], strict: true, nullable: true, description: 'Changes the restart date to the given one (default: now)')]
    public function restartAction(Timesheet $timesheet, ParamFetcherInterface $paramFetcher): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $copyTimesheet = $this->service->createNewTimesheet($user);

        $factory = $this->getDateTimeFactory();

        $begin = $factory->createDateTime();
        $beginTmp = $paramFetcher->get('begin');
        if (\is_string($beginTmp)) {
            if (!$this->getTrackingMode()->canUpdateTimesWithAPI()) {
                throw $this->createAccessDeniedException('Cannot set begin in the current tracking mode');
            }
            $begin = $factory->createDateTime($beginTmp);
        }

        $copyTimesheet
            ->setBegin($begin)
            ->setActivity($timesheet->getActivity())
            ->setProject($timesheet->getProject())
        ;

        $copy = $paramFetcher->get('copy');
        if ($copy === 'all') {
            // we do NOT copy rates, as those should always be calculated from the configured settings
            $copyTimesheet->setDescription($timesheet->getDescription());
            $copyTimesheet->setBillable($timesheet->isBillable());

            foreach ($timesheet->getTags() as $tag) {
                $copyTimesheet->addTag($tag);
            }

            foreach ($timesheet->getMetaFields() as $metaField) {
                $metaNew = clone $metaField;
                $copyTimesheet->setMetaField($metaNew);
            }
        }

        // needs to be executed AFTER copying the values!
        // the event triggered in prepareNewTimesheet() will add meta fields first. Afterwards
        // setMetaField() will merge meta fields and if we merge in the existing ones from the copied record,
        // it will fail, because they do not have a type assigned
        $this->service->prepareNewTimesheet($copyTimesheet);

        $this->service->restartTimesheet($copyTimesheet, $timesheet);

        return $this->renderEntity($copyTimesheet, self::GROUPS_ENTITY);
    }

    /**
     * Duplicate timesheet
     */
    #[IsGranted('duplicate', 'timesheet')]
    #[OA\Response(response: 200, description: 'Duplicates a timesheet, resetting the export state only.', content: new OA\JsonContent(ref: '#/components/schemas/TimesheetEntity'))]
    #[OA\Parameter(name: 'id', in: 'path', description: 'Timesheet ID to duplicate', required: true)]
    #[Route(methods: ['PATCH'], path: '/{id}/duplicate', name: 'duplicate_timesheet', requirements: ['id' => Identifier::ROUTE_REQUIREMENT])]
    public function duplicateAction(Timesheet $timesheet): Response
    {
        $copyTimesheet = clone $timesheet;

        $this->dispatcher->dispatch(new TimesheetDuplicatePreEvent($copyTimesheet, $timesheet));
        $this->service->saveTimesheet($copyTimesheet);
        $this->dispatcher->dispatch(new TimesheetDuplicatePostEvent($copyTimesheet, $timesheet));

        return $this->renderEntity($copyTimesheet, self::GROUPS_ENTITY);
    }

    /**
     * Toggle timesheet export state
     */
    #[IsGranted('edit_export', 'timesheet')]
    #[OA\Response(response: 200, description: 'Switches the exported state on the record and therefor locks / unlocks it for further updates. Needs edit_export_*_timesheet permission.', content: new OA\JsonContent(ref: '#/components/schemas/TimesheetEntity'))]
    #[OA\Parameter(name: 'id', in: 'path', description: 'Timesheet ID to switch export state', required: true)]
    #[Route(methods: ['PATCH'], path: '/{id}/export', name: 'export_timesheet', requirements: ['id' => Identifier::ROUTE_REQUIREMENT])]
    public function exportAction(Timesheet $timesheet): Response
    {
        if ($timesheet->isExported() && !$this->isGranted('edit_exported_timesheet')) {
            throw $this->createAccessDeniedException('User cannot edit an exported timesheet');
        }

        $timesheet->setExported(!$timesheet->isExported());

        $this->service->saveTimesheet($timesheet);

        return $this->renderEntity($timesheet, self::GROUPS_ENTITY);
    }

    /**
     * Update timesheet custom-field
     */
    #[IsGranted('edit', 'timesheet')]
    #[OA\Response(response: 200, description: 'Sets the value of an existing/configured meta-field. You cannot create unknown meta-fields, if the given name is not a configured meta-field, this will return an exception.', content: new OA\JsonContent(ref: '#/components/schemas/TimesheetEntity'))]
    #[OA\Parameter(name: 'id', in: 'path', description: 'Timesheet ID to set the meta-field value for', required: true)]
    #[Route(methods: ['PATCH'], path: '/{id}/meta', requirements: ['id' => Identifier::ROUTE_REQUIREMENT])]
    #[Rest\RequestParam(name: 'name', requirements: [new Constraints\Type('string')], strict: true, nullable: false, description: 'The meta-field name')]
    #[Rest\RequestParam(name: 'value', strict: true, nullable: false, description: 'The meta-field value')]
    public function metaAction(Timesheet $timesheet, ParamFetcherInterface $paramFetcher, MetaFieldValidator $metaFieldValidator): Response
    {
        $event = new TimesheetMetaDefinitionEvent($timesheet);
        $this->dispatcher->dispatch($event);

        $name = $paramFetcher->get('name');
        $value = $paramFetcher->get('value');

        if (\is_string($name) && str_starts_with($name, '_')) {
            throw $this->createAccessDeniedException('Cannot modify internal field: ' . $name);
        }

        if (!\is_string($name) || null === ($meta = $timesheet->getMetaField($name))) {
            throw $this->createNotFoundException('Unknown meta-field requested');
        }

        $metaFieldValidator->validate($timesheet, $meta, $value);
        $meta->setValue($value);

        $this->service->saveTimesheet($timesheet);

        return $this->renderEntity($timesheet, self::GROUPS_ENTITY);
    }
}
