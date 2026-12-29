<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\API;

use App\API\Serializer\UserEntityExclusionStrategy;
use App\Doctrine\Identifier;
use App\Entity\AccessToken;
use App\Entity\Role;
use App\Entity\User;
use App\Entity\UserPreference;
use App\Event\PrepareUserEvent;
use App\Form\API\UserApiCreateForm;
use App\Form\API\UserApiEditForm;
use App\Repository\AccessTokenRepository;
use App\Repository\Query\UserQuery;
use App\Repository\RoleRepository;
use App\Repository\UserRepository;
use App\User\UserService;
use App\Utils\SearchTerm;
use App\Validator\MetaFieldValidator;
use FOS\RestBundle\Controller\Annotations as Rest;
use FOS\RestBundle\Request\ParamFetcherInterface;
use FOS\RestBundle\View\View;
use FOS\RestBundle\View\ViewHandlerInterface;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route(path: '/users')]
#[IsGranted('API')]
#[OA\Tag(name: 'User')]
final class UserController extends BaseApiController
{
    private const array GROUPS_ENTITY = ['Default', 'Entity', 'User', 'User_Entity'];
    private const array GROUPS_FORM = ['Default', 'Entity', 'User', 'User_Entity'];
    private const array GROUPS_COLLECTION = ['Default', 'Collection', 'User'];
    private const array GROUPS_COLLECTION_FULL = ['Default', 'Collection', 'User', 'User_Entity'];

    public function __construct(
        private readonly ViewHandlerInterface $viewHandler,
        private readonly UserRepository $repository
    ) {
    }

    /**
     * Embedded users (like the supervisor) are not prepared for the current viewer,
     * so only the given users will be serialized including their detail fields.
     *
     * @param array<string> $groups
     * @param iterable<User> $users the users which were prepared via PrepareUserEvent
     */
    private function renderUserView(View $view, array $groups, iterable $users): Response
    {
        $context = $view->getContext();
        $context->setGroups($groups);
        $context->addExclusionStrategy(new UserEntityExclusionStrategy($users));

        return $this->viewHandler->handle($view);
    }

    /**
     * Use only for users which were prepared via PrepareUserEvent.
     */
    private function renderEntity(User $user): Response
    {
        return $this->renderUserView(new View($user, Response::HTTP_OK), self::GROUPS_ENTITY, [$user]);
    }

    /**
     * Fetch users
     */
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[IsGranted('view_user')]
    #[OA\Response(response: 200, description: 'Returns a collection of users. Required permission: view_user', content: new OA\JsonContent(type: 'array', items: new OA\Items(ref: '#/components/schemas/UserCollection')))]
    #[Route(methods: ['GET'], path: '', name: 'get_users')]
    #[Rest\QueryParam(name: 'visible', requirements: '1|2|3', default: 1, strict: true, nullable: true, description: 'Visibility status to filter users: 1=visible, 2=hidden, 3=all')]
    #[Rest\QueryParam(name: 'orderBy', requirements: 'id|username|alias|email', strict: true, nullable: true, description: 'The field by which results will be ordered. Allowed values: id, username, alias, email (default: username)')]
    #[Rest\QueryParam(name: 'order', requirements: 'ASC|DESC', strict: true, nullable: true, description: 'The result order. Allowed values: ASC, DESC (default: ASC)')]
    #[Rest\QueryParam(name: 'term', description: 'Free search term', nullable: true)]
    #[Rest\QueryParam(name: 'full', requirements: '0|1|true|false', strict: true, nullable: true, description: 'Allows to fetch full objects including subresources. Allowed values: 0|1|false|true (default: false)')]
    #[Rest\QueryParam(name: 'page', requirements: '\d+', strict: true, nullable: true, description: 'The page to display (default: 1). Renders a 404 if not found. Without "page" or "size", all items are returned.')]
    #[Rest\QueryParam(name: 'size', requirements: '\d+', strict: true, nullable: true, description: 'The amount of items for each page (default: 50, max: 500). Without "page" or "size", all items are returned.')]
    public function cgetAction(ParamFetcherInterface $paramFetcher, EventDispatcherInterface $dispatcher): Response
    {
        $query = new UserQuery();
        $this->prepareQuery($query, $paramFetcher);

        $visible = $paramFetcher->get('visible');
        if (is_numeric($visible)) {
            $query->setVisibility((int) $visible);
        }

        $term = $paramFetcher->get('term');
        if (\is_string($term) && $term !== '') {
            $query->setSearchTerm(new SearchTerm($term));
        }

        if ($this->isPaginatedRequest($paramFetcher)) {
            $data = $this->repository->getPagerfantaForQuery($query);
        } else {
            $data = $this->repository->getUsersForQuery($query);
        }
        $view = new View($data, Response::HTTP_OK);

        $full = $paramFetcher->get('full');
        if ($full === '1' || $full === 'true') {
            // we need to prepare the user preferences, which is done via an EventSubscriber
            foreach ($data as $user) {
                $dispatcher->dispatch(new PrepareUserEvent($user));
            }

            return $this->renderUserView($view, self::GROUPS_COLLECTION_FULL, $data);
        }

        $view->getContext()->setGroups(self::GROUPS_COLLECTION);

        return $this->viewHandler->handle($view);
    }

    /**
     * Fetch user
     */
    #[IsGranted('view', 'profile')]
    #[OA\Response(response: 200, description: 'Return one user entity.', content: new OA\JsonContent(ref: '#/components/schemas/UserEntity'))]
    #[OA\Parameter(name: 'id', in: 'path', description: 'User ID to fetch', required: true)]
    #[Route(methods: ['GET'], path: '/{id}', name: 'get_user', requirements: ['id' => Identifier::ROUTE_REQUIREMENT])]
    public function getAction(User $profile, EventDispatcherInterface $dispatcher): Response
    {
        // we need to prepare the user preferences, which is done via an EventSubscriber
        $event = new PrepareUserEvent($profile);
        $dispatcher->dispatch($event);

        return $this->renderEntity($profile);
    }

    /**
     * Fetch current user
     */
    #[OA\Response(response: 200, description: 'Return the current user entity.', content: new OA\JsonContent(ref: '#/components/schemas/UserEntity'))]
    #[Route(methods: ['GET'], path: '/me', name: 'me_user')]
    public function meAction(): Response
    {
        // the current user was already prepared, see UserProfileSubscriber
        return $this->renderEntity($this->getUser());
    }

    /**
     * Create user
     */
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[IsGranted('create_user')]
    #[OA\Post(description: 'Creates a new user and returns it afterwards', responses: [new OA\Response(response: 200, description: 'Returns the new created user', content: new OA\JsonContent(ref: '#/components/schemas/UserEntity'))])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/UserCreateForm'))]
    #[Route(path: '', name: 'post_user', methods: ['POST'])]
    public function postAction(Request $request, UserService $userService, EventDispatcherInterface $dispatcher): Response
    {
        $user = $userService->createNewUser();

        $form = $this->createForm(UserApiCreateForm::class, $user, [
            'include_roles' => $this->isGranted('roles', $user),
            'include_active_flag' => true,
            'include_preferences' => true,
        ]);

        $form->submit($request->request->all());

        if ($form->isValid()) {
            $user = $userService->saveNewUser($user);

            $dispatcher->dispatch(new PrepareUserEvent($user));

            return $this->renderEntity($user);
        }

        $view = new View($form);
        $view->getContext()->setGroups(self::GROUPS_FORM);

        return $this->viewHandler->handle($view);
    }

    /**
     * Update an existing user
     */
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[IsGranted('edit', 'profile')]
    #[OA\Patch(description: 'Update an existing user, you can pass all or just a subset of all attributes (passing roles will replace all existing ones). The field email is not available for your own account.', responses: [new OA\Response(response: 200, description: 'Returns the updated user', content: new OA\JsonContent(ref: '#/components/schemas/UserEntity'))])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/UserEditForm'))]
    #[OA\Parameter(name: 'id', in: 'path', description: 'User ID to update', required: true)]
    #[Route(methods: ['PATCH'], path: '/{id}', name: 'patch_user', requirements: ['id' => Identifier::ROUTE_REQUIREMENT])]
    public function patchAction(Request $request, User $profile, EventDispatcherInterface $dispatcher, Security $security): Response
    {
        $dispatcher->dispatch(new PrepareUserEvent($profile));

        // a stolen API token must not be usable to take over the account by changing the email and requesting a login link
        $canEditEmail = ($profile->getId() !== $this->getUser()->getId() || $security->getToken()?->hasAttribute('api-token') !== true);

        $form = $this->createForm(UserApiEditForm::class, $profile, [
            'include_email' => $canEditEmail,
            'include_roles' => $this->isGranted('roles', $profile),
            'include_active_flag' => ($profile->getId() !== $this->getUser()->getId()),
            'include_preferences' => $this->isGranted('preferences', $profile),
            'include_supervisor' => $this->isGranted('supervisor', $profile),
            'include_password_reset' => $this->isGranted('roles', $profile),
        ]);

        $form->setData($profile);
        $form->submit($request->request->all(), false);

        if (false === $form->isValid()) {
            $view = new View($form, Response::HTTP_OK);
            $view->getContext()->setGroups(self::GROUPS_FORM);

            return $this->viewHandler->handle($view);
        }

        $this->repository->saveUser($profile);

        return $this->renderEntity($profile);
    }

    /**
     * Delete a user role
     */
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[IsGranted('role_permissions')]
    #[OA\Delete(description: 'Deletes the role and removes it from every user owning it.', responses: [new OA\Response(response: 204, description: 'Empty')], x: ['internal' => true])]
    #[OA\Parameter(name: 'id', description: 'The role ID to delete', in: 'path', required: true)]
    #[Route(path: '/roles/{id}', name: 'delete_user_role', requirements: ['id' => Identifier::ROUTE_REQUIREMENT], methods: ['DELETE'])]
    public function deleteRole(Role $role, RoleRepository $roleRepository): Response
    {
        $name = $role->getName();

        // workaround, as roles is still a string array on users table
        // until this is changed, the users must be manually updated
        if ($name !== null) {
            foreach ($this->repository->findUsersWithRole($name) as $user) {
                $user->removeRole($name);
                $this->repository->saveUser($user);
            }
        }

        $roleRepository->deleteRole($role);

        return $this->viewHandler->handle(new View(null, Response::HTTP_NO_CONTENT));
    }

    /**
     * Delete API token
     *
     * This ONLY works if the given API token exists and belongs to the current user
     */
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[OA\Delete(responses: [new OA\Response(response: 200, description: 'Success if the token could be deleted.')])]
    #[OA\Parameter(name: 'id', in: 'path', description: 'The API token ID to remove', required: true)]
    #[Route(methods: ['DELETE'], path: '/api-token/{id}', name: 'delete_api_token', requirements: ['id' => Identifier::ROUTE_REQUIREMENT])]
    public function deleteAccessToken(AccessToken $accessToken, AccessTokenRepository $accessTokenRepository): Response
    {
        $user = $this->getUser();
        if (!$this->isGranted('api-token', $user)) {
            throw $this->createAccessDeniedException('User has no access to API tokens');
        }

        if (!$this->isGranted('api-token', $accessToken->getUser())) {
            throw $this->createAccessDeniedException('You are not allowed to delete this access token');
        }

        $accessTokenRepository->deleteAccessToken($accessToken);

        $view = new View(null, Response::HTTP_OK);
        $view->getContext()->setGroups(self::GROUPS_ENTITY);

        return $this->viewHandler->handle($view);
    }

    /**
     * Update user preferences
     */
    #[IsGranted('preferences', 'profile')]
    #[OA\Response(response: 200, description: 'Sets the value of a configured preference. You cannot create unknown or update disabled preferences.', content: new OA\JsonContent(ref: '#/components/schemas/UserEntity'))]
    #[OA\Parameter(name: 'id', description: 'User ID to set the custom-field value for', in: 'path', required: true)]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(type: 'array', items: new OA\Items(new Model(type: UserPreference::class))))]
    #[Route(path: '/{id}/preferences', requirements: ['id' => Identifier::ROUTE_REQUIREMENT], methods: ['PATCH'])]
    public function updateUserPreference(User $profile, Request $request, EventDispatcherInterface $dispatcher, UserService $userService, MetaFieldValidator $metaFieldValidator): Response
    {
        $event = new PrepareUserEvent($profile, false);
        $dispatcher->dispatch($event);
        $dirty = false;

        foreach ($request->request->all() as $preference) {
            // why is this not handled by FosRestBundle ?
            if (!\is_array($preference)) {
                throw new BadRequestHttpException('Invalid request, array expected');
            }

            if (!\array_key_exists('name', $preference) || !\array_key_exists('value', $preference)) {
                throw new BadRequestHttpException('Missing required parameter "name" or "value"');
            }

            if (!\is_string($preference['name'])) {
                throw new BadRequestHttpException('Invalid parameter "name", string expected');
            }

            $name = $preference['name'];
            $value = $preference['value'];

            if (null === ($meta = $profile->getPreference($name)) || $meta->getName() === null) {
                throw $this->createNotFoundException(\sprintf('Unknown custom-field "%s" requested', $name));
            }

            // the name is normalized and dots (.) are replaced with underscores (_)
            // a string like ..pw_reset.. is normalized to __pw_reset__

            if (str_starts_with($meta->getName(), '_')) {
                throw $this->createAccessDeniedException('Cannot modify internal preference: ' . $name);
            }

            if (!$meta->isEnabled()) {
                throw $this->createAccessDeniedException('User tried to update preference: ' . $name);
            }

            $metaFieldValidator->validateUserPreference($profile, $meta, $value);
            // like the form layer: the JSON decoder converts null to an empty string, which is
            // not the same as "not configured" for preferences with a fallback like internal_rate
            $meta->setValue($value === '' ? null : $value);
            $dirty = true;
        }

        if ($dirty) {
            $userService->saveUser($profile);
        }

        return $this->renderEntity($profile);
    }
}
