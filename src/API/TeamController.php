<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\API;

use App\Doctrine\Identifier;
use App\Entity\Activity;
use App\Entity\Customer;
use App\Entity\Project;
use App\Entity\Team;
use App\Entity\TeamMember;
use App\Entity\User;
use App\Form\API\TeamApiEditForm;
use App\Repository\ActivityRepository;
use App\Repository\CustomerRepository;
use App\Repository\ProjectRepository;
use App\Repository\Query\TeamQuery;
use App\Repository\TeamRepository;
use App\User\TeamService;
use FOS\RestBundle\Controller\Annotations as Rest;
use FOS\RestBundle\Request\ParamFetcherInterface;
use FOS\RestBundle\View\View;
use FOS\RestBundle\View\ViewHandlerInterface;
use OpenApi\Attributes as OA;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route(path: '/teams')]
#[IsGranted('API')]
#[OA\Tag(name: 'Team')]
final class TeamController extends BaseApiController
{
    public const array GROUPS_ENTITY = ['Default', 'Entity', 'Team', 'Team_Entity', 'Not_Expanded'];
    private const array GROUPS_FORM = ['Default', 'Entity', 'Team', 'Team_Entity', 'Not_Expanded'];
    private const array GROUPS_COLLECTION = ['Default', 'Collection', 'Team'];

    public function __construct(
        private readonly ViewHandlerInterface $viewHandler,
        private readonly TeamRepository $repository,
        private readonly TeamService $teamService
    )
    {
    }

    private function loadTeamWithDependencies(Team $team): void
    {
        $loader = $this->repository->createTeamLoader(false, true);
        $loader->loadResults([$team]);
    }

    /**
     * Fetch teams
     */
    #[IsGranted('view_team')]
    #[OA\Response(response: 200, description: 'Returns a collection of teams', content: new OA\JsonContent(type: 'array', items: new OA\Items(ref: '#/components/schemas/TeamCollection')))]
    #[Route(methods: ['GET'], path: '', name: 'get_teams')]
    #[Rest\QueryParam(name: 'page', requirements: '\d+', strict: true, nullable: true, description: 'The page to display (default: 1). Renders a 404 if not found. Without "page" or "size", all items are returned.')]
    #[Rest\QueryParam(name: 'size', requirements: '\d+', strict: true, nullable: true, description: 'The amount of items for each page (default: 50, max: 500). Without "page" or "size", all items are returned.')]
    public function cgetAction(ParamFetcherInterface $paramFetcher): Response
    {
        $query = $this->prepareQuery(new TeamQuery(), $paramFetcher);

        if ($this->isPaginatedRequest($paramFetcher)) {
            $data = $this->repository->getPagerfantaForQuery($query);
        } else {
            $data = $this->repository->getTeamsForQuery($query);
        }

        $view = new View($data, 200);
        $view->getContext()->setGroups(self::GROUPS_COLLECTION);

        return $this->viewHandler->handle($view);
    }

    /**
     * Fetch team
     */
    #[IsGranted('view', 'team')]
    #[OA\Response(response: 200, description: 'Returns the team', content: new OA\JsonContent(ref: '#/components/schemas/Team'))]
    #[Route(methods: ['GET'], path: '/{id}', name: 'get_team', requirements: ['id' => Identifier::ROUTE_REQUIREMENT])]
    public function getAction(Team $team): Response
    {
        $this->loadTeamWithDependencies($team);

        $view = new View($team, 200);
        $view->getContext()->setGroups(self::GROUPS_ENTITY);

        return $this->viewHandler->handle($view);
    }

    /**
     * Delete team
     */
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[IsGranted('delete', 'team')]
    #[OA\Delete(responses: [new OA\Response(response: 204, description: 'Empty')])]
    #[OA\Parameter(name: 'id', in: 'path', description: 'Team ID to delete', required: true)]
    #[Route(methods: ['DELETE'], path: '/{id}', name: 'delete_team', requirements: ['id' => Identifier::ROUTE_REQUIREMENT])]
    public function deleteAction(Team $team): Response
    {
        $this->teamService->deleteTeam($team);

        $view = new View(null, Response::HTTP_NO_CONTENT);

        return $this->viewHandler->handle($view);
    }

    /**
     * Create team
     */
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[IsGranted('create_team')]
    #[OA\Post(description: 'Creates a new team and returns it afterwards', responses: [new OA\Response(response: 200, description: 'Returns the new created team', content: new OA\JsonContent(ref: '#/components/schemas/Team'))])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/TeamEditForm'))]
    #[Route(methods: ['POST'], path: '', name: 'post_team')]
    public function postAction(Request $request): Response
    {
        $team = $this->teamService->createNewTeam('');

        $form = $this->createForm(TeamApiEditForm::class, $team);
        $form->submit($request->request->all());

        if ($form->isValid()) {
            $this->teamService->saveTeam($team);
            $this->loadTeamWithDependencies($team);

            $view = new View($team, 200);
            $view->getContext()->setGroups(self::GROUPS_ENTITY);

            return $this->viewHandler->handle($view);
        }

        $view = new View($form);
        $view->getContext()->setGroups(self::GROUPS_FORM);

        return $this->viewHandler->handle($view);
    }

    /**
     * Update team
     */
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[IsGranted('edit', 'team')]
    #[OA\Patch(description: 'Update an existing team, you can pass all or just a subset of all attributes (passing members will replace all existing ones)', responses: [new OA\Response(response: 200, description: 'Returns the updated team', content: new OA\JsonContent(ref: '#/components/schemas/Team'))])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/TeamEditForm'))]
    #[OA\Parameter(name: 'id', in: 'path', description: 'Team ID to update', required: true)]
    #[Route(methods: ['PATCH'], path: '/{id}', name: 'patch_team', requirements: ['id' => Identifier::ROUTE_REQUIREMENT])]
    public function patchAction(Request $request, Team $team): Response
    {
        $hasMembers = $request->request->has('members');
        $existingMembers = $hasMembers ? $this->collectMembersByUserId($team) : [];

        $form = $this->createForm(TeamApiEditForm::class, $team);

        $form->setData($team);
        $form->submit($request->request->all(), false);

        if (false === $form->isValid()) {
            $view = new View($form, Response::HTTP_OK);
            $view->getContext()->setGroups(self::GROUPS_FORM);

            return $this->viewHandler->handle($view);
        }

        if ($hasMembers) {
            $this->replaceTeamMembersFromForm($team, $form, $existingMembers);
        }

        $this->teamService->saveTeam($team);
        $this->loadTeamWithDependencies($team);

        $view = new View($team, Response::HTTP_OK);
        $view->getContext()->setGroups(self::GROUPS_ENTITY);

        return $this->viewHandler->handle($view);
    }

    /**
     * @return array<int, array{member: TeamMember, user: User, teamlead: bool}>
     */
    private function collectMembersByUserId(Team $team): array
    {
        $members = [];

        foreach ($team->getMembers() as $member) {
            $user = $member->getUser();
            $userId = $user?->getId();

            if ($user === null || $userId === null) {
                continue;
            }

            $members[$userId] = [
                'member' => $member,
                'user' => $user,
                'teamlead' => $member->isTeamlead(),
            ];
        }

        return $members;
    }

    /**
     * @param array<int, array{member: TeamMember, user: User, teamlead: bool}> $existingMembers
     */
    private function replaceTeamMembersFromForm(Team $team, FormInterface $form, array $existingMembers): void
    {
        $desiredMembers = [];
        $seenUserIds = [];
        $submittedMembers = $form->get('members')->getData();

        if (!is_iterable($submittedMembers)) {
            return;
        }

        /** @var TeamMember $member */
        foreach ($submittedMembers as $member) {
            $user = $member->getUser();
            $userId = $user?->getId();

            if ($user === null || $userId === null) {
                continue;
            }

            if (isset($seenUserIds[$userId])) {
                continue;
            }

            $seenUserIds[$userId] = true;

            $desiredMembers[] = [
                'userId' => $userId,
                'user' => $user,
                'teamlead' => $member->isTeamlead(),
            ];
        }

        $existingMemberObjects = [];
        foreach ($existingMembers as $existingMember) {
            $existingMemberObjects[spl_object_id($existingMember['member'])] = true;
        }

        foreach ($team->getMembers() as $member) {
            if (!isset($existingMemberObjects[spl_object_id($member)])) {
                $team->removeMember($member);
            }
        }

        foreach ($existingMembers as $existingMember) {
            $member = $existingMember['member'];
            $member->setUser($existingMember['user']);
            $member->setTeamlead($existingMember['teamlead']);
            $member->setTeam($team);
        }

        foreach ($team->getMembers() as $member) {
            $team->removeMember($member);
        }

        $availableMembers = $existingMembers;
        $availableUserIds = array_keys($existingMembers);
        $desiredUserIds = array_column($desiredMembers, 'userId');

        foreach ($desiredMembers as $index => $desiredMember) {
            $targetUserId = $desiredMember['userId'];
            $member = null;

            if (isset($availableMembers[$targetUserId])) {
                $member = $availableMembers[$targetUserId]['member'];
                unset($availableMembers[$targetUserId]);
            } else {
                $reservedUserIds = [];
                foreach (\array_slice($desiredUserIds, $index + 1) as $remainingUserId) {
                    if (isset($availableMembers[$remainingUserId])) {
                        $reservedUserIds[$remainingUserId] = true;
                    }
                }

                $selectedUserId = null;
                foreach ($availableUserIds as $candidateUserId) {
                    if (!isset($availableMembers[$candidateUserId]) || isset($reservedUserIds[$candidateUserId])) {
                        continue;
                    }

                    $selectedUserId = $candidateUserId;
                    break;
                }

                if ($selectedUserId === null) {
                    foreach ($availableUserIds as $candidateUserId) {
                        if (!isset($availableMembers[$candidateUserId])) {
                            continue;
                        }

                        $selectedUserId = $candidateUserId;
                        break;
                    }
                }

                if ($selectedUserId !== null) {
                    $member = $availableMembers[$selectedUserId]['member'];
                    unset($availableMembers[$selectedUserId]);
                }
            }

            if ($member === null) {
                $member = new TeamMember();
            }

            $member->setTeam($team);
            $member->setUser($desiredMember['user']);
            $member->setTeamlead($desiredMember['teamlead']);
            $team->addMember($member);
        }

        foreach ($availableMembers as $availableMember) {
            $this->repository->removeTeamMember($availableMember['member']);
        }
    }

    /**
     * Add team member
     */
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[IsGranted('edit', 'team')]
    #[IsGranted('access_user', 'member')]
    #[OA\Post(responses: [new OA\Response(response: 200, description: 'Adds a new user to a team.', content: new OA\JsonContent(ref: '#/components/schemas/Team'))])]
    #[OA\Parameter(name: 'id', in: 'path', description: 'The team which will receive the new member', required: true)]
    #[OA\Parameter(name: 'userId', in: 'path', description: 'The team member to add (User ID)', required: true)]
    #[Route(methods: ['POST'], path: '/{id}/members/{userId}', name: 'post_team_member', requirements: ['id' => Identifier::ROUTE_REQUIREMENT, 'userId' => Identifier::ROUTE_REQUIREMENT])]
    public function postMemberAction(Team $team, #[MapEntity(mapping: ['userId' => 'id'])] User $member): Response
    {
        if ($member->isInTeam($team)) {
            throw new BadRequestHttpException('User is already member of the team');
        }

        $team->addUser($member);

        $this->teamService->saveTeam($team);
        $this->loadTeamWithDependencies($team);

        $view = new View($team, Response::HTTP_OK);
        $view->getContext()->setGroups(self::GROUPS_ENTITY);

        return $this->viewHandler->handle($view);
    }

    /**
     * Remove team member
     */
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[IsGranted('edit', 'team')]
    #[OA\Delete(responses: [new OA\Response(response: 200, description: 'Removes a user from the team. The teamlead cannot be removed.', content: new OA\JsonContent(ref: '#/components/schemas/Team'))])]
    #[OA\Parameter(name: 'id', in: 'path', description: 'The team from which the member will be removed', required: true)]
    #[OA\Parameter(name: 'userId', in: 'path', description: 'The team member to remove (User ID)', required: true)]
    #[Route(methods: ['DELETE'], path: '/{id}/members/{userId}', name: 'delete_team_member', requirements: ['id' => Identifier::ROUTE_REQUIREMENT, 'userId' => Identifier::ROUTE_REQUIREMENT])]
    public function deleteMemberAction(Team $team, #[MapEntity(mapping: ['userId' => 'id'])] User $member): Response
    {
        // SECURITY NOTE: this is intentional and NOT a missing authorization check.
        // Unlike postMemberAction(), this route deliberately does NOT check 'access_user' on $member.
        //
        // 'access_user' protects the ACQUISITION of access to a user: adding someone to a team makes the
        // teamlead their supervisor (see RolePermissionManager::checkUserAccess), which must not be possible
        // for disabled users or system accounts. Removing a member is the inverse operation: it only reduces
        // the members access and grants nothing to the caller. There is no "no team = visible to everyone"
        // fallback for users (unlike customers/projects/activities, which is why their revoke routes check
        // 'permissions'), so the reasoning behind those checks does not apply here.
        //
        // Anyone allowed to edit the team must be able to remove ALL of its members, including disabled users
        // and system accounts (e.g. cleaning up offboarded employees), which matches the web UI.
        // Adding 'access_user' here would make disabled members unremovable for teamleads - a regression.
        if (!$member->isInTeam($team)) {
            throw new BadRequestHttpException('User is not a member of the team');
        }

        if ($team->isTeamlead($member)) {
            throw new BadRequestHttpException('Cannot remove teamlead');
        }

        $team->removeUser($member);

        $this->teamService->saveTeam($team);
        $this->loadTeamWithDependencies($team);

        $view = new View($team, Response::HTTP_OK);
        $view->getContext()->setGroups(self::GROUPS_ENTITY);

        return $this->viewHandler->handle($view);
    }

    /**
     * Grant customer access
     *
     * The team is granted access to the customer.
     */
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[IsGranted('edit', 'team')]
    #[IsGranted('permissions', 'customer')]
    #[OA\Post(responses: [new OA\Response(response: 200, description: 'Returns the team including the customer', content: new OA\JsonContent(ref: '#/components/schemas/Team'))])]
    #[OA\Parameter(name: 'id', in: 'path', description: 'The team that is granted access', required: true)]
    #[OA\Parameter(name: 'customerId', in: 'path', description: 'The customer to grant acecess to (Customer ID)', required: true)]
    #[Route(methods: ['POST'], path: '/{id}/customers/{customerId}', name: 'post_team_customer', requirements: ['id' => Identifier::ROUTE_REQUIREMENT, 'customerId' => Identifier::ROUTE_REQUIREMENT])]
    public function postCustomerAction(Team $team, #[MapEntity(mapping: ['customerId' => 'id'])] Customer $customer, CustomerRepository $customerRepository): Response
    {
        if ($team->hasCustomer($customer)) {
            throw new BadRequestHttpException('Team has already access to customer');
        }

        $team->addCustomer($customer);
        $customerRepository->saveCustomer($customer);
        $this->loadTeamWithDependencies($team);

        $view = new View($team, Response::HTTP_OK);
        $view->getContext()->setGroups(self::GROUPS_ENTITY);

        return $this->viewHandler->handle($view);
    }

    /**
     * Revoke customer access
     *
     * This removes access to the customer from the team.
     */
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[IsGranted('edit', 'team')]
    #[IsGranted('permissions', 'customer')]
    #[OA\Delete(responses: [new OA\Response(response: 200, description: 'Returns the team without the customer', content: new OA\JsonContent(ref: '#/components/schemas/Team'))])]
    #[OA\Parameter(name: 'id', in: 'path', description: 'The team whose permission will be revoked', required: true)]
    #[OA\Parameter(name: 'customerId', in: 'path', description: 'The customer to remove (Customer ID)', required: true)]
    #[Route(methods: ['DELETE'], path: '/{id}/customers/{customerId}', name: 'delete_team_customer', requirements: ['id' => Identifier::ROUTE_REQUIREMENT, 'customerId' => Identifier::ROUTE_REQUIREMENT])]
    public function deleteCustomerAction(Team $team, #[MapEntity(mapping: ['customerId' => 'id'])] Customer $customer, CustomerRepository $customerRepository): Response
    {
        if (!$team->hasCustomer($customer)) {
            throw new BadRequestHttpException('Customer is not assigned to the team');
        }

        $team->removeCustomer($customer);
        $customerRepository->saveCustomer($customer);
        $this->loadTeamWithDependencies($team);

        $view = new View($team, Response::HTTP_OK);
        $view->getContext()->setGroups(self::GROUPS_ENTITY);

        return $this->viewHandler->handle($view);
    }

    /**
     * Grant project access
     *
     * The team is granted access to the project.
     */
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[IsGranted('edit', 'team')]
    #[IsGranted('permissions', 'project')]
    #[OA\Post(responses: [new OA\Response(response: 200, description: 'Returns the team including the project', content: new OA\JsonContent(ref: '#/components/schemas/Team'))])]
    #[OA\Parameter(name: 'id', in: 'path', description: 'The team that is granted access', required: true)]
    #[OA\Parameter(name: 'projectId', in: 'path', description: 'The project to grant acecess to (Project ID)', required: true)]
    #[Route(methods: ['POST'], path: '/{id}/projects/{projectId}', name: 'post_team_project', requirements: ['id' => Identifier::ROUTE_REQUIREMENT, 'projectId' => Identifier::ROUTE_REQUIREMENT])]
    public function postProjectAction(Team $team, #[MapEntity(mapping: ['projectId' => 'id'])] Project $project, ProjectRepository $projectRepository): Response
    {
        if ($team->hasProject($project)) {
            throw new BadRequestHttpException('Team has already access to project');
        }

        $team->addProject($project);
        $projectRepository->saveProject($project);
        $this->loadTeamWithDependencies($team);

        $view = new View($team, Response::HTTP_OK);
        $view->getContext()->setGroups(self::GROUPS_ENTITY);

        return $this->viewHandler->handle($view);
    }

    /**
     * Revoke project access
     *
     * This removes access to the project from the team.
     */
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[IsGranted('edit', 'team')]
    #[IsGranted('permissions', 'project')]
    #[OA\Delete(responses: [new OA\Response(response: 200, description: 'Returns the team without the project', content: new OA\JsonContent(ref: '#/components/schemas/Team'))])]
    #[OA\Parameter(name: 'id', in: 'path', description: 'The team whose permission will be revoked', required: true)]
    #[OA\Parameter(name: 'projectId', in: 'path', description: 'The project to remove (Project ID)', required: true)]
    #[Route(methods: ['DELETE'], path: '/{id}/projects/{projectId}', name: 'delete_team_project', requirements: ['id' => Identifier::ROUTE_REQUIREMENT, 'projectId' => Identifier::ROUTE_REQUIREMENT])]
    public function deleteProjectAction(Team $team, #[MapEntity(mapping: ['projectId' => 'id'])] Project $project, ProjectRepository $projectRepository): Response
    {
        if (!$team->hasProject($project)) {
            throw new BadRequestHttpException('Project is not assigned to the team');
        }

        $team->removeProject($project);
        $projectRepository->saveProject($project);
        $this->loadTeamWithDependencies($team);

        $view = new View($team, Response::HTTP_OK);
        $view->getContext()->setGroups(self::GROUPS_ENTITY);

        return $this->viewHandler->handle($view);
    }

    /**
     * Grant activity access
     *
     * The team is granted access to the activity.
     */
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[IsGranted('edit', 'team')]
    #[IsGranted('permissions', 'activity')]
    #[OA\Post(responses: [new OA\Response(response: 200, description: 'Returns the team including the activity', content: new OA\JsonContent(ref: '#/components/schemas/Team'))])]
    #[OA\Parameter(name: 'id', in: 'path', description: 'The team that is granted access', required: true)]
    #[OA\Parameter(name: 'activityId', in: 'path', description: 'The activity to grant acecess to (Activity ID)', required: true)]
    #[Route(methods: ['POST'], path: '/{id}/activities/{activityId}', name: 'post_team_activity', requirements: ['id' => Identifier::ROUTE_REQUIREMENT, 'activityId' => Identifier::ROUTE_REQUIREMENT])]
    public function postActivityAction(Team $team, #[MapEntity(mapping: ['activityId' => 'id'])] Activity $activity, ActivityRepository $activityRepository): Response
    {
        if ($team->hasActivity($activity)) {
            throw new BadRequestHttpException('Team has already access to activity');
        }

        $team->addActivity($activity);
        $activityRepository->saveActivity($activity);
        $this->loadTeamWithDependencies($team);

        $view = new View($team, Response::HTTP_OK);
        $view->getContext()->setGroups(self::GROUPS_ENTITY);

        return $this->viewHandler->handle($view);
    }

    /**
     * Revoke activity access
     *
     * This removes access to the activity from the team.
     */
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[IsGranted('edit', 'team')]
    #[IsGranted('permissions', 'activity')]
    #[OA\Delete(responses: [new OA\Response(response: 200, description: 'Returns the team without the activity', content: new OA\JsonContent(ref: '#/components/schemas/Team'))])]
    #[OA\Parameter(name: 'id', in: 'path', description: 'The team whose permission will be revoked', required: true)]
    #[OA\Parameter(name: 'activityId', in: 'path', description: 'The activity to remove (Activity ID)', required: true)]
    #[Route(methods: ['DELETE'], path: '/{id}/activities/{activityId}', name: 'delete_team_activity', requirements: ['id' => Identifier::ROUTE_REQUIREMENT, 'activityId' => Identifier::ROUTE_REQUIREMENT])]
    public function deleteActivityAction(Team $team, #[MapEntity(mapping: ['activityId' => 'id'])] Activity $activity, ActivityRepository $activityRepository): Response
    {
        if (!$team->hasActivity($activity)) {
            throw new BadRequestHttpException('Activity is not assigned to the team');
        }

        $team->removeActivity($activity);
        $activityRepository->saveActivity($activity);
        $this->loadTeamWithDependencies($team);

        $view = new View($team, Response::HTTP_OK);
        $view->getContext()->setGroups(self::GROUPS_ENTITY);

        return $this->viewHandler->handle($view);
    }
}
