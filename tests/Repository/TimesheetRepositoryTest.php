<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Repository;

use App\Entity\Activity;
use App\Entity\ActivityRate;
use App\Entity\Customer;
use App\Entity\CustomerRate;
use App\Entity\Project;
use App\Entity\ProjectRate;
use App\Entity\RateInterface;
use App\Entity\Tag;
use App\Entity\Team;
use App\Entity\Timesheet;
use App\Entity\TimesheetMeta;
use App\Entity\User;
use App\Repository\ActivityRepository;
use App\Repository\ProjectRepository;
use App\Repository\Query\TimesheetQuery;
use App\Repository\Query\TimesheetQueryHint;
use App\Repository\TimesheetRepository;
use App\Utils\Pagination;
use App\Utils\SearchTerm;
use Doctrine\ORM\PersistentCollection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

#[CoversClass(TimesheetRepository::class)]
#[Group('integration')]
class TimesheetRepositoryTest extends AbstractRepositoryTestCase
{
    public function testResultTypeForQueryState(): void
    {
        $em = $this->getEntityManager();
        /** @var TimesheetRepository $repository */
        $repository = $em->getRepository(Timesheet::class);

        $query = new TimesheetQuery();

        $result = $repository->getPagerfantaForQuery($query);
        self::assertInstanceOf(Pagination::class, $result);
        self::assertFalse($query->hasQueryHint(TimesheetQueryHint::CUSTOMER_META_FIELDS));
        self::assertFalse($query->hasQueryHint(TimesheetQueryHint::PROJECT_META_FIELDS));
        self::assertFalse($query->hasQueryHint(TimesheetQueryHint::ACTIVITY_META_FIELDS));

        $result = $repository->getTimesheetsForQuery($query, true);

        self::assertTrue($query->hasQueryHint(TimesheetQueryHint::CUSTOMER_META_FIELDS));
        self::assertTrue($query->hasQueryHint(TimesheetQueryHint::PROJECT_META_FIELDS));
        self::assertTrue($query->hasQueryHint(TimesheetQueryHint::ACTIVITY_META_FIELDS));
        self::assertIsArray($result);
    }

    public function testPaginationReturnsDistinctResultsWithIdenticalBegin(): void
    {
        $em = $this->getEntityManager();
        /** @var ActivityRepository $activityRepository */
        $activityRepository = $em->getRepository(Activity::class);
        $activity = $activityRepository->find(1);
        /** @var ProjectRepository $projectRepository */
        $projectRepository = $em->getRepository(Project::class);
        $project = $projectRepository->find(1);

        $user = $this->getUserByRole(User::ROLE_USER);
        /** @var TimesheetRepository $repository */
        $repository = $em->getRepository(Timesheet::class);

        // all records share the exact same begin, so the default "begin DESC"
        // order alone cannot produce a stable order across paginated queries
        $begin = new \DateTime('2015-06-15 10:00:00');
        $end = new \DateTime('2015-06-15 11:00:00');
        $amount = 20;
        for ($i = 0; $i < $amount; $i++) {
            $timesheet = new Timesheet();
            $timesheet
                ->setBegin(clone $begin)
                ->setEnd(clone $end)
                ->setUser($user)
                ->setActivity($activity)
                ->setProject($project);
            $em->persist($timesheet);
        }
        $em->flush();

        $pageSize = 5;
        $collected = [];
        $pages = (int) ceil($amount / $pageSize);
        for ($page = 1; $page <= $pages; $page++) {
            $query = new TimesheetQuery();
            $query->setUser($user);
            $query->setPage($page);
            $query->setPageSize($pageSize);
            $pager = $repository->getPagerfantaForQuery($query);
            /** @var Timesheet $timesheet */
            foreach ($pager->getCurrentPageResults() as $timesheet) {
                $collected[] = $timesheet->getId();
            }
        }

        self::assertCount($amount, $collected);
        self::assertCount($amount, array_unique($collected), 'Pagination returned the same timesheet on more than one page');
    }

    public function testGetQueryBuilderForQuery(): void
    {
        /** @var TimesheetRepository $repository */
        $repository = $this->getEntityManager()->getRepository(Timesheet::class);

        $query = new TimesheetQuery();
        $query->setMaxResults(7);
        $query->setOrderBy('customer');
        $query->setSearchTerm(new SearchTerm('foo:~'));

        $qb = $repository->getQueryBuilderForQuery($query);

        self::assertSame([Timesheet::class], $qb->getRootEntities());
        self::assertSame(['t'], $qb->getRootAliases());
        self::assertSame(7, $qb->getMaxResults());
        // joins which are required for sorting and searching
        self::assertContains('p', $qb->getAllAliases());
        self::assertContains('c', $qb->getAllAliases());
        self::assertContains('meta0', $qb->getAllAliases());
        self::assertSame('foo', $qb->getParameter('metaName0')?->getValue());
        // the builder is a valid query, which can be modified by the caller
        self::assertIsArray($qb->getQuery()->getResult());
    }

    public function testTimesheetResultCountsEveryTimesheetOnceForMissingMetaField(): void
    {
        $em = $this->getEntityManager();
        /** @var ActivityRepository $activityRepository */
        $activityRepository = $em->getRepository(Activity::class);
        $activity = $activityRepository->find(1);
        /** @var ProjectRepository $projectRepository */
        $projectRepository = $em->getRepository(Project::class);
        $project = $projectRepository->find(1);
        $user = $this->getUserByRole(User::ROLE_USER);

        // every timesheet has several meta-fields, the last one is not matched by the search
        foreach ([['one', 'two', 'three'], ['one', 'two'], ['one', 'foo']] as $names) {
            $timesheet = new Timesheet();
            $timesheet
                ->setBegin(new \DateTime('2015-07-15 10:00:00'))
                ->setEnd(new \DateTime('2015-07-15 11:00:00'))
                ->setUser($user)
                ->setActivity($activity)
                ->setProject($project);
            foreach ($names as $name) {
                $meta = new TimesheetMeta();
                $meta->setName($name);
                $meta->setValue('value');
                $timesheet->setMetaField($meta);
            }
            $em->persist($timesheet);
        }
        $em->flush();
        $em->clear();

        $query = new TimesheetQuery();
        $query->setBegin(new \DateTime('2015-07-15 00:00:00'));
        $query->setEnd(new \DateTime('2015-07-15 23:59:59'));
        $query->setSearchTerm(new SearchTerm('foo:~'));

        /** @var TimesheetRepository $repository */
        $repository = $em->getRepository(Timesheet::class);
        $result = $repository->getTimesheetResult($query);

        self::assertCount(2, $result->getResults());
        self::assertSame(2, $result->getStatistic()->getCount());
        self::assertSame(7200, $result->getStatistic()->getDuration());
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string>}>
     */
    public static function getLikeWildcardSearches(): iterable
    {
        yield 'percent' => ['0%d', ['100%done']];
        yield 'percent only' => ['%', ['100%done', 'e!%f']];
        yield 'underscore' => ['a_b', ['a_b']];
        yield 'escape character' => ['c!d', ['c!d']];
        yield 'escape character and percent' => ['e!%', ['e!%f']];
        yield 'backslash' => ['c\d', ['c\d']];
        yield 'excluded percent' => ['!%', ['1000done', 'a_b', 'axb', 'c!d', 'c\d']];
        yield 'meta-field percent' => ['foo:0%d', ['100%done']];
        yield 'meta-field underscore' => ['foo:a_b', ['a_b']];
        yield 'meta-field excluded underscore' => ['foo:!_', ['100%done', '1000done', 'axb', 'c!d', 'c\d', 'e!%f']];
    }

    /**
     * @param array<string> $expected
     */
    #[DataProvider('getLikeWildcardSearches')]
    public function testSearchTermMatchesLikeWildcardsLiterally(string $search, array $expected): void
    {
        $em = $this->getEntityManager();
        /** @var ActivityRepository $activityRepository */
        $activityRepository = $em->getRepository(Activity::class);
        $activity = $activityRepository->find(1);
        /** @var ProjectRepository $projectRepository */
        $projectRepository = $em->getRepository(Project::class);
        $project = $projectRepository->find(1);
        $user = $this->getUserByRole(User::ROLE_USER);

        foreach (['100%done', '1000done', 'a_b', 'axb', 'c!d', 'c\d', 'e!%f'] as $description) {
            $timesheet = new Timesheet();
            $timesheet
                ->setBegin(new \DateTime('2015-07-16 10:00:00'))
                ->setEnd(new \DateTime('2015-07-16 11:00:00'))
                ->setDescription($description)
                ->setUser($user)
                ->setActivity($activity)
                ->setProject($project);
            $meta = new TimesheetMeta();
            $meta->setName('foo');
            $meta->setValue($description);
            $timesheet->setMetaField($meta);
            $em->persist($timesheet);
        }
        $em->flush();
        $em->clear();

        $query = new TimesheetQuery();
        $query->setBegin(new \DateTime('2015-07-16 00:00:00'));
        $query->setEnd(new \DateTime('2015-07-16 23:59:59'));
        $query->setSearchTerm(new SearchTerm($search));

        /** @var TimesheetRepository $repository */
        $repository = $em->getRepository(Timesheet::class);
        $descriptions = array_map(fn (Timesheet $timesheet) => $timesheet->getDescription(), $repository->getTimesheetResult($query)->getResults());
        sort($descriptions);

        self::assertSame($expected, $descriptions);
    }

    public function testCountActiveEntriesForEntity(): void
    {
        $em = $this->getEntityManager();
        /** @var TimesheetRepository $repository */
        $repository = $em->getRepository(Timesheet::class);
        $user = $this->getUserByRole(User::ROLE_USER);

        $entities = [];
        foreach (['used', 'other'] as $name) {
            $customer = new Customer($name);
            $customer->setCountry('DE');
            $customer->setTimezone('Europe/Berlin');
            $project = new Project();
            $project->setName($name);
            $project->setCustomer($customer);
            $activity = new Activity();
            $activity->setName($name);
            $activity->setProject($project);
            $em->persist($customer);
            $em->persist($project);
            $em->persist($activity);
            $entities[$name] = [$customer, $project, $activity];
        }

        foreach ([null, null, new \DateTime('2026-01-01 11:00:00')] as $end) {
            $timesheet = new Timesheet();
            $timesheet->setBegin(new \DateTime('2026-01-01 10:00:00'));
            $timesheet->setEnd($end);
            $timesheet->setUser($user);
            $timesheet->setProject($entities['used'][1]);
            $timesheet->setActivity($entities['used'][2]);
            $em->persist($timesheet);
        }
        $em->flush();

        foreach ($entities['used'] as $entity) {
            self::assertEquals(2, $repository->countActiveEntriesForEntity($entity));
        }
        foreach ($entities['other'] as $entity) {
            self::assertEquals(0, $repository->countActiveEntriesForEntity($entity));
        }
    }

    public function testSave(): void
    {
        $em = $this->getEntityManager();
        /** @var ActivityRepository $activityRepository */
        $activityRepository = $em->getRepository(Activity::class);
        $activity = $activityRepository->find(1);
        /** @var ProjectRepository $projectRepository */
        $projectRepository = $em->getRepository(Project::class);
        $project = $projectRepository->find(1);

        $user = $this->getUserByRole(User::ROLE_USER);
        /** @var TimesheetRepository $repository */
        $repository = $em->getRepository(Timesheet::class);
        $timesheet = new Timesheet();
        $timesheet
            ->setBegin(new \DateTime())
            ->setEnd(new \DateTime())
            ->setDescription('foo')
            ->setUser($user)
            ->setActivity($activity)
            ->setProject($project);

        self::assertNull($timesheet->getId());
        $repository->save($timesheet);
        self::assertNotNull($timesheet->getId());
    }

    public function testSaveWithTags(): void
    {
        $em = $this->getEntityManager();
        /** @var ActivityRepository $activityRepository */
        $activityRepository = $em->getRepository(Activity::class);
        $activity = $activityRepository->find(1);
        /** @var ProjectRepository $projectRepository */
        $projectRepository = $em->getRepository(Project::class);
        $project = $projectRepository->find(1);

        $user = $this->getUserByRole(User::ROLE_USER);
        /** @var TimesheetRepository $repository */
        $repository = $em->getRepository(Timesheet::class);
        $tagOne = new Tag();
        $tagOne->setName('Travel');
        $tagTwo = new Tag();
        $tagTwo->setName('Picture');
        $timesheet = new Timesheet();
        $timesheet
            ->setBegin(new \DateTime())
            ->setEnd(new \DateTime())
            ->setDescription('foo')
            ->setUser($user)
            ->setActivity($activity)
            ->setProject($project)
            ->addTag($tagOne)
            ->addTag($tagTwo);

        self::assertNull($timesheet->getId());
        $repository->save($timesheet);
        self::assertNotNull($timesheet->getId());
        self::assertEquals(2, $timesheet->getTags()->count());
        $firstTag = $timesheet->getTags()->get(0);
        self::assertInstanceOf(Tag::class, $firstTag);
        self::assertEquals('Travel', $firstTag->getName());
        self::assertNotNull($firstTag->getId());
        $secondTag = $timesheet->getTags()->get(1);
        self::assertInstanceOf(Tag::class, $secondTag);
        self::assertEquals('Picture', $secondTag->getName());
        self::assertNotNull($secondTag->getId());
    }

    /**
     * The voters check the teams of project, customer and activity for every rendered row.
     * If those collections are not preloaded, Doctrine resolves them one by one, which adds
     * two queries per distinct project to every listing page.
     */
    public function testTimesheetResultPreloadsTeamAssignments(): void
    {
        $em = $this->getEntityManager();

        $user = $this->getUserByRole(User::ROLE_USER);

        $team = new Team('preload team');
        $team->addTeamlead($user);
        $em->persist($team);

        $customer = new Customer('preload customer');
        $customer->setCountry('DE');
        $customer->setTimezone('Europe/Berlin');
        $team->addCustomer($customer);
        $em->persist($customer);

        $project = new Project();
        $project->setName('preload project');
        $project->setCustomer($customer);
        $team->addProject($project);
        $em->persist($project);

        $activity = new Activity();
        $activity->setName('preload activity');
        $activity->setProject($project);
        $team->addActivity($activity);
        $em->persist($activity);

        $em->flush();

        $timesheet = new Timesheet();
        $timesheet->setBegin(new \DateTime('2021-04-01 10:00:00'))
            ->setEnd(new \DateTime('2021-04-01 11:00:00'))
            ->setUser($user)
            ->setProject($project)
            ->setActivity($activity);
        $em->persist($timesheet);
        $em->flush();
        $em->clear();

        /** @var TimesheetRepository $repository */
        $repository = $em->getRepository(Timesheet::class);

        $query = new TimesheetQuery();
        $query->setUser($this->getUserByRole(User::ROLE_USER));

        $results = $repository->getTimesheetResult($query)->getResults();
        self::assertNotEmpty($results);

        foreach ($results as $loaded) {
            $loadedProject = $loaded->getProject();
            self::assertInstanceOf(Project::class, $loadedProject);
            self::assertInstanceOf(PersistentCollection::class, $loadedProject->getTeams());
            self::assertTrue($loadedProject->getTeams()->isInitialized(), 'Project teams were not preloaded');

            $loadedCustomer = $loadedProject->getCustomer();
            self::assertInstanceOf(Customer::class, $loadedCustomer);
            self::assertInstanceOf(PersistentCollection::class, $loadedCustomer->getTeams());
            self::assertTrue($loadedCustomer->getTeams()->isInitialized(), 'Customer teams were not preloaded');

            $loadedActivity = $loaded->getActivity();
            self::assertInstanceOf(Activity::class, $loadedActivity);
            self::assertInstanceOf(PersistentCollection::class, $loadedActivity->getTeams());
            self::assertTrue($loadedActivity->getTeams()->isInitialized(), 'Activity teams were not preloaded');
        }
    }

    /**
     * Regression test for GHSA-c6j4-35fc-x3hw.
     *
     * The permission criteria only limited the results by project and customer
     * teams. Timesheets using an activity, which is limited to a team the current
     * user is not part of, were returned by the listing - although the voter
     * (and therefore every by-id route) rejects exactly those records.
     */
    public function testQueryDoesNotReturnTimesheetsWithForeignActivityTeam(): void
    {
        $em = $this->getEntityManager();

        $teamlead = $this->getUserByRole(User::ROLE_TEAMLEAD);
        $member = $this->getUserByRole(User::ROLE_USER);

        $ownTeam = new Team('GHSA-c6j4 own team');
        $ownTeam->addTeamlead($teamlead);
        $ownTeam->addUser($member);
        $em->persist($ownTeam);

        $foreignTeam = new Team('GHSA-c6j4 foreign team');
        $foreignTeam->addTeamlead($member);
        $em->persist($foreignTeam);

        $customer = new Customer('GHSA-c6j4 customer');
        $customer->setCountry('DE');
        $customer->setTimezone('Europe/Berlin');
        $em->persist($customer);

        $project = new Project();
        $project->setName('GHSA-c6j4 project');
        $project->setCustomer($customer);
        $em->persist($project);

        $visibleActivity = new Activity();
        $visibleActivity->setName('GHSA-c6j4 visible activity');
        $visibleActivity->setProject($project);
        $em->persist($visibleActivity);

        // only the foreign team may access this activity
        $restrictedActivity = new Activity();
        $restrictedActivity->setName('GHSA-c6j4 restricted activity');
        $restrictedActivity->setProject($project);
        $foreignTeam->addActivity($restrictedActivity);
        $em->persist($restrictedActivity);

        $em->flush();

        $visible = new Timesheet();
        $visible->setBegin(new \DateTime('2020-01-01 10:00:00'))
            ->setEnd(new \DateTime('2020-01-01 11:00:00'))
            ->setUser($member)
            ->setProject($project)
            ->setActivity($visibleActivity);
        $em->persist($visible);

        $restricted = new Timesheet();
        $restricted->setBegin(new \DateTime('2020-01-01 12:00:00'))
            ->setEnd(new \DateTime('2020-01-01 13:00:00'))
            ->setUser($member)
            ->setProject($project)
            ->setActivity($restrictedActivity);
        $em->persist($restricted);

        $em->flush();
        $em->clear();

        $teamlead = $this->getUserByRole(User::ROLE_TEAMLEAD);

        /** @var TimesheetRepository $repository */
        $repository = $em->getRepository(Timesheet::class);

        $query = new TimesheetQuery();
        $query->setCurrentUser($teamlead);

        $found = [];
        foreach ($repository->getPagerfantaForQuery($query)->getCurrentPageResults() as $timesheet) {
            self::assertInstanceOf(Timesheet::class, $timesheet);
            $found[] = $timesheet->getId();
        }

        self::assertContains($visible->getId(), $found);
        self::assertNotContains($restricted->getId(), $found);
    }

    /**
     * The same boundary has to be enforced when timesheets are fetched by ID,
     * see GHSA-c6j4-35fc-x3hw.
     */
    public function testFindTimesheetsByIdDoesNotReturnForeignActivityTeam(): void
    {
        $em = $this->getEntityManager();

        $teamlead = $this->getUserByRole(User::ROLE_TEAMLEAD);
        $member = $this->getUserByRole(User::ROLE_USER);

        $foreignTeam = new Team('GHSA-c6j4 foreign team by id');
        $foreignTeam->addTeamlead($member);
        $em->persist($foreignTeam);

        $customer = new Customer('GHSA-c6j4 customer by id');
        $customer->setCountry('DE');
        $customer->setTimezone('Europe/Berlin');
        $em->persist($customer);

        $project = new Project();
        $project->setName('GHSA-c6j4 project by id');
        $project->setCustomer($customer);
        $em->persist($project);

        $restrictedActivity = new Activity();
        $restrictedActivity->setName('GHSA-c6j4 restricted activity by id');
        $restrictedActivity->setProject($project);
        $foreignTeam->addActivity($restrictedActivity);
        $em->persist($restrictedActivity);

        $em->flush();

        $restricted = new Timesheet();
        $restricted->setBegin(new \DateTime('2020-02-01 12:00:00'))
            ->setEnd(new \DateTime('2020-02-01 13:00:00'))
            ->setUser($member)
            ->setProject($project)
            ->setActivity($restrictedActivity);
        $em->persist($restricted);

        $em->flush();
        $restrictedId = $restricted->getId();
        self::assertIsInt($restrictedId);
        $em->clear();

        $teamlead = $this->getUserByRole(User::ROLE_TEAMLEAD);

        /** @var TimesheetRepository $repository */
        $repository = $em->getRepository(Timesheet::class);

        self::assertCount(0, $repository->findTimesheetsById($teamlead, [$restrictedId]));
    }

    /**
     * A team restriction can be added to a project/activity after timesheets were already recorded against it.
     * getRecentActivityIds() must not "spend" one of its $limit slots on such a now-invisible combination, otherwise the caller
     * ends up with fewer than $limit recent activities even though older, visible ones exist.
     */
    public function testGetRecentActivityIdsHidesForeignTeamRestrictedActivity(): void
    {
        $em = $this->getEntityManager();

        $member = $this->getUserByRole(User::ROLE_USER);

        $foreignTeam = new Team('recent-activities foreign team');
        $foreignTeam->addTeamlead($this->getUserByRole(User::ROLE_TEAMLEAD));
        $em->persist($foreignTeam);

        $customer = new Customer('recent-activities customer');
        $customer->setCountry('DE');
        $customer->setTimezone('Europe/Berlin');
        $em->persist($customer);

        $project = new Project();
        $project->setName('recent-activities project');
        $project->setCustomer($customer);
        $em->persist($project);

        $visibleActivity = new Activity();
        $visibleActivity->setName('recent-activities visible activity');
        $visibleActivity->setProject($project);
        $em->persist($visibleActivity);

        // member is not part of the foreign team, so this activity is invisible to them
        $restrictedActivity = new Activity();
        $restrictedActivity->setName('recent-activities restricted activity');
        $restrictedActivity->setProject($project);
        $foreignTeam->addActivity($restrictedActivity);
        $em->persist($restrictedActivity);

        $em->flush();

        $visible = new Timesheet();
        $visible->setBegin(new \DateTime('2020-01-01 10:00:00'))
            ->setEnd(new \DateTime('2020-01-01 11:00:00'))
            ->setUser($member)
            ->setProject($project)
            ->setActivity($visibleActivity);
        $em->persist($visible);

        // recorded while the activity was still accessible, restricted afterwards
        $restricted = new Timesheet();
        $restricted->setBegin(new \DateTime('2020-01-01 12:00:00'))
            ->setEnd(new \DateTime('2020-01-01 13:00:00'))
            ->setUser($member)
            ->setProject($project)
            ->setActivity($restrictedActivity);
        $em->persist($restricted);

        $em->flush();
        $visibleId = $visible->getId();
        $restrictedId = $restricted->getId();
        self::assertIsInt($visibleId);
        self::assertIsInt($restrictedId);
        $em->clear();

        /** @var TimesheetRepository $repository */
        $repository = $em->getRepository(Timesheet::class);

        $ids = $repository->getRecentActivityIds($member, null, 1);

        self::assertContains($visibleId, $ids);
        self::assertNotContains($restrictedId, $ids);
    }

    /**
     * A teamlead viewing the calendar of a member they share a team with must not see recent activities of that member
     * on projects restricted to another team (one the teamlead is not part of).
     * The permissions of the requesting user apply, not the ones of the member.
     */
    public function testGetRecentActivitiesAppliesPermissionsOfCurrentUser(): void
    {
        $em = $this->getEntityManager();

        $teamlead = $this->getUserByRole(User::ROLE_TEAMLEAD);
        $member = $this->getUserByRole(User::ROLE_USER);

        $sharedTeam = new Team('recent-activities shared team');
        $sharedTeam->addTeamlead($teamlead);
        $sharedTeam->addUser($member);
        $em->persist($sharedTeam);

        // the teamlead is not part of this team
        $foreignTeam = new Team('recent-activities member-only team');
        $foreignTeam->addTeamlead($member);
        $em->persist($foreignTeam);

        $customer = new Customer('recent-activities shared customer');
        $customer->setCountry('DE');
        $customer->setTimezone('Europe/Berlin');
        $em->persist($customer);

        $visibleProject = new Project();
        $visibleProject->setName('recent-activities shared visible project');
        $visibleProject->setCustomer($customer);
        $em->persist($visibleProject);

        $restrictedProject = new Project();
        $restrictedProject->setName('recent-activities member-only project');
        $restrictedProject->setCustomer($customer);
        $foreignTeam->addProject($restrictedProject);
        $em->persist($restrictedProject);

        $activity = new Activity();
        $activity->setName('recent-activities shared activity');
        $em->persist($activity);

        $em->flush();

        $visible = new Timesheet();
        $visible->setBegin(new \DateTime('2020-03-01 10:00:00'))
            ->setEnd(new \DateTime('2020-03-01 11:00:00'))
            ->setUser($member)
            ->setProject($visibleProject)
            ->setActivity($activity);
        $em->persist($visible);

        $restricted = new Timesheet();
        $restricted->setBegin(new \DateTime('2020-03-01 12:00:00'))
            ->setEnd(new \DateTime('2020-03-01 13:00:00'))
            ->setUser($member)
            ->setProject($restrictedProject)
            ->setActivity($activity);
        $em->persist($restricted);

        $em->flush();
        $visibleId = $visible->getId();
        $restrictedId = $restricted->getId();
        self::assertIsInt($visibleId);
        self::assertIsInt($restrictedId);
        $em->clear();

        $teamlead = $this->getUserByRole(User::ROLE_TEAMLEAD);
        $member = $this->getUserByRole(User::ROLE_USER);

        /** @var TimesheetRepository $repository */
        $repository = $em->getRepository(Timesheet::class);

        // the member sees both records
        $ids = $repository->getRecentActivityIds($member, null, 50);
        self::assertContains($visibleId, $ids);
        self::assertContains($restrictedId, $ids);

        $ids = array_map(fn (Timesheet $t) => $t->getId(), $repository->getRecentActivities($member, null, 50));
        self::assertContains($visibleId, $ids);
        self::assertContains($restrictedId, $ids);

        // the teamlead only sees the record on the project accessible to them
        $ids = $repository->getRecentActivityIds($member, null, 50, $teamlead);
        self::assertContains($visibleId, $ids);
        self::assertNotContains($restrictedId, $ids);

        $ids = array_map(fn (Timesheet $t) => $t->getId(), $repository->getRecentActivities($member, null, 50, $teamlead));
        self::assertContains($visibleId, $ids);
        self::assertNotContains($restrictedId, $ids);

        // the restricted combination must not consume one of the limited slots
        $ids = $repository->getRecentActivityIds($member, null, 1, $teamlead);
        self::assertSame([$visibleId], array_map('intval', $ids));
    }

    /**
     * @return array{0: Customer, 1: Project, 2: Activity}
     */
    private function createRatesFixture(User $user, User $otherUser): array
    {
        $em = $this->getEntityManager();

        $customer = new Customer('rates customer');
        $customer->setCountry('DE');
        $customer->setTimezone('Europe/Berlin');
        $em->persist($customer);

        $project = new Project();
        $project->setName('rates project');
        $project->setCustomer($customer);
        $em->persist($project);

        $activity = new Activity();
        $activity->setName('rates activity');
        $activity->setProject($project);
        $em->persist($activity);

        // global rate: matches every user
        $activityRate = new ActivityRate();
        $activityRate->setActivity($activity);
        $activityRate->setRate(11.0);
        $em->persist($activityRate);

        // user specific rate: matches only $user
        $projectRate = new ProjectRate();
        $projectRate->setProject($project);
        $projectRate->setUser($user);
        $projectRate->setRate(22.0);
        $em->persist($projectRate);

        // user specific rate for another user: never matches $user
        $customerRate = new CustomerRate();
        $customerRate->setCustomer($customer);
        $customerRate->setUser($otherUser);
        $customerRate->setRate(33.0);
        $em->persist($customerRate);

        $em->flush();

        return [$customer, $project, $activity];
    }

    /**
     * @param array<RateInterface> $rates
     * @return array<float>
     */
    private function getRateValues(array $rates): array
    {
        $values = array_map(fn (RateInterface $rate) => $rate->getRate(), $rates);
        sort($values);

        return $values;
    }

    public function testFindMatchingRates(): void
    {
        $user = $this->getUserByRole(User::ROLE_USER);
        $otherUser = $this->getUserByRole(User::ROLE_TEAMLEAD);
        [, $project, $activity] = $this->createRatesFixture($user, $otherUser);

        /** @var TimesheetRepository $repository */
        $repository = $this->getEntityManager()->getRepository(Timesheet::class);

        $timesheet = new Timesheet();
        $timesheet->setUser($user)->setProject($project)->setActivity($activity);
        self::assertEquals([11.0, 22.0], $this->getRateValues($repository->findMatchingRates($timesheet)));

        $timesheet = new Timesheet();
        $timesheet->setUser($otherUser)->setProject($project)->setActivity($activity);
        self::assertEquals([11.0, 33.0], $this->getRateValues($repository->findMatchingRates($timesheet)));
    }

    public function testFindMatchingRatesWithUnsavedUser(): void
    {
        $user = $this->getUserByRole(User::ROLE_USER);
        $otherUser = $this->getUserByRole(User::ROLE_TEAMLEAD);
        [, $project, $activity] = $this->createRatesFixture($user, $otherUser);

        /** @var TimesheetRepository $repository */
        $repository = $this->getEntityManager()->getRepository(Timesheet::class);

        $newUser = new User();
        $newUser->setUserIdentifier('unsaved-rate-user');

        // only global rates can match a user that was not yet saved
        $timesheet = new Timesheet();
        $timesheet->setUser($newUser)->setProject($project)->setActivity($activity);
        self::assertEquals([11.0], $this->getRateValues($repository->findMatchingRates($timesheet)));
    }

    public function testFindMatchingRatesWithUnsavedEntities(): void
    {
        $user = $this->getUserByRole(User::ROLE_USER);
        $otherUser = $this->getUserByRole(User::ROLE_TEAMLEAD);
        [$customer, $project] = $this->createRatesFixture($user, $otherUser);

        /** @var TimesheetRepository $repository */
        $repository = $this->getEntityManager()->getRepository(Timesheet::class);

        // unsaved activity, e.g. created during an import
        $newActivity = new Activity();
        $newActivity->setName('unsaved activity');
        $timesheet = new Timesheet();
        $timesheet->setUser($user)->setProject($project)->setActivity($newActivity);
        self::assertEquals([22.0], $this->getRateValues($repository->findMatchingRates($timesheet)));

        // unsaved project for a saved customer
        $newProject = new Project();
        $newProject->setName('unsaved project');
        $newProject->setCustomer($customer);
        $timesheet = new Timesheet();
        $timesheet->setUser($otherUser)->setProject($newProject)->setActivity($newActivity);
        self::assertEquals([33.0], $this->getRateValues($repository->findMatchingRates($timesheet)));

        // unsaved customer, project and activity
        $newProject = new Project();
        $newProject->setName('unsaved project');
        $newProject->setCustomer(new Customer('unsaved customer'));
        $timesheet = new Timesheet();
        $timesheet->setUser($user)->setProject($newProject)->setActivity($newActivity);
        self::assertEquals([], $repository->findMatchingRates($timesheet));
    }
}
