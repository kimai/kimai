<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\API;

use App\API\Serializer\BudgetExclusionStrategy;
use App\Customer\CustomerService;
use App\Entity\Customer;
use App\Entity\CustomerComment;
use App\Entity\CustomerRate;
use App\Form\API\CommentApiForm;
use App\Form\API\CustomerApiEditForm;
use App\Form\API\CustomerRateApiForm;
use App\Repository\CustomerRateRepository;
use App\Repository\CustomerRepository;
use App\Repository\Query\CustomerQuery;
use App\Utils\SearchTerm;
use App\Validator\MetaFieldValidator;
use FOS\RestBundle\Controller\Annotations as Rest;
use FOS\RestBundle\Request\ParamFetcherInterface;
use FOS\RestBundle\View\View;
use FOS\RestBundle\View\ViewHandlerInterface;
use OpenApi\Attributes as OA;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\GoneHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints;

#[Route(path: '/customers')]
#[IsGranted('API')]
#[OA\Tag(name: 'Customer')]
final class CustomerController extends BaseApiController
{
    private const GROUPS_COMMENT = ['Default', 'Not_Expanded'];
    private const GROUPS_ENTITY = ['Default', 'Entity', 'Customer', 'Customer_Entity'];
    private const GROUPS_COLLECTION = ['Default', 'Collection', 'Customer'];
    private const GROUPS_RATE = ['Default', 'Entity', 'Customer_Rate'];

    public function __construct(
        private readonly ViewHandlerInterface $viewHandler,
        private readonly CustomerRepository $repository,
        private readonly CustomerRateRepository $customerRateRepository,
        private readonly CustomerService $customerService,
        private readonly AuthorizationCheckerInterface $security
    ) {
    }

    /**
     * The budget groups are always requested, the per-record permission filtering
     * is applied by the BudgetExclusionStrategy.
     *
     * @param array<string> $groups
     */
    private function renderBudgetAwareView(View $view, array $groups): Response
    {
        $context = $view->getContext();
        $context->setGroups(array_merge($groups, ['Budget_Money', 'Budget_Time']));
        $context->addExclusionStrategy(new BudgetExclusionStrategy($this->security));

        return $this->viewHandler->handle($view);
    }

    private function renderEntity(Customer $customer): Response
    {
        return $this->renderBudgetAwareView(new View($customer, Response::HTTP_OK), self::GROUPS_ENTITY);
    }

    /**
     * Fetch customers
     */
    #[OA\Response(response: 200, description: 'Returns a collection of customers', content: new OA\JsonContent(type: 'array', items: new OA\Items(ref: '#/components/schemas/CustomerCollection')))]
    #[Route(methods: ['GET'], path: '', name: 'get_customers')]
    #[Rest\QueryParam(name: 'visible', requirements: '1|2|3', default: 1, strict: true, nullable: true, description: 'Visibility status to filter customers: 1=visible, 2=hidden, 3=both')]
    #[Rest\QueryParam(name: 'order', requirements: 'ASC|DESC', strict: true, nullable: true, description: 'The result order. Allowed values: ASC, DESC (default: ASC)')]
    #[Rest\QueryParam(name: 'orderBy', requirements: 'id|name', strict: true, nullable: true, description: 'The field by which results will be ordered. Allowed values: id, name (default: name)')]
    #[Rest\QueryParam(name: 'term', description: 'Free search term', nullable: true)]
    #[Rest\QueryParam(name: 'full', requirements: '0|1', strict: true, nullable: true, description: 'Allows to fetch objects with full details (needs `details_customer` permission). Allowed values: 0|1 (default: 0)')]
    #[Rest\QueryParam(name: 'page', requirements: '\d+', strict: true, nullable: true, description: 'The page to display (default: 1). Renders a 404 if not found. Without "page" or "size", all items are returned.')]
    #[Rest\QueryParam(name: 'size', requirements: '\d+', strict: true, nullable: true, description: 'The amount of items for each page (default: 50, max: 500). Without "page" or "size", all items are returned.')]
    public function cgetAction(ParamFetcherInterface $paramFetcher): Response
    {
        $query = new CustomerQuery();
        $query->loadTeams();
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
            $data = $this->repository->getCustomersForQuery($query);
        }

        $groups = self::GROUPS_COLLECTION;
        if ($paramFetcher->get('full') === '1' && $this->isGranted('details_customer')) {
            $groups = array_merge($groups, ['Customer_Details']);
        }

        return $this->renderBudgetAwareView(new View($data, Response::HTTP_OK), $groups);
    }

    /**
     * Fetch customer
     */
    #[OA\Response(response: 200, description: 'Returns one customer entity', content: new OA\JsonContent(ref: '#/components/schemas/CustomerEntity'))]
    #[Route(methods: ['GET'], path: '/{id}', name: 'get_customer', requirements: ['id' => '\d+'])]
    #[IsGranted('view', 'customer')]
    public function getAction(Customer $customer): Response
    {
        return $this->renderEntity($customer);
    }

    /**
     * Create customer
     */
    #[OA\Post(description: 'Creates a new customer and returns it afterwards', responses: [new OA\Response(response: 200, description: 'Returns the new created customer', content: new OA\JsonContent(ref: '#/components/schemas/CustomerEntity'))])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/CustomerEditForm'))]
    #[Route(methods: ['POST'], path: '', name: 'post_customer')]
    public function postAction(Request $request, CustomerService $customerService): Response
    {
        if (!$this->isGranted('create_customer')) {
            throw $this->createAccessDeniedException('User cannot create customers');
        }

        $customer = $customerService->createNewCustomer('');

        $form = $this->createForm(CustomerApiEditForm::class, $customer, [
            'include_budget' => $this->isGranted('budget', $customer),
            'include_time' => $this->isGranted('time', $customer),
        ]);

        $form->submit($request->request->all(), false);

        if (false === $form->isValid()) {
            return $this->viewHandler->handle(new View($form, Response::HTTP_BAD_REQUEST));
        }

        $this->customerService->saveCustomer($customer);

        return $this->renderEntity($customer);
    }

    /**
     * Update customer
     */
    #[IsGranted('edit', 'customer')]
    #[OA\Patch(description: 'Update an existing customer, you can pass all or just a subset of all attributes', responses: [new OA\Response(response: 200, description: 'Returns the updated customer', content: new OA\JsonContent(ref: '#/components/schemas/CustomerEntity'))])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/CustomerEditForm'))]
    #[OA\Parameter(name: 'id', in: 'path', description: 'Customer ID to update', required: true)]
    #[Route(methods: ['PATCH'], path: '/{id}', name: 'patch_customer', requirements: ['id' => '\d+'])]
    public function patchAction(Request $request, Customer $customer): Response
    {
        $this->customerService->loadMetaFields($customer);

        $form = $this->createForm(CustomerApiEditForm::class, $customer, [
            'include_budget' => $this->isGranted('budget', $customer),
            'include_time' => $this->isGranted('time', $customer),
        ]);

        $form->setData($customer);
        $form->submit($request->request->all(), false);

        if (false === $form->isValid()) {
            return $this->viewHandler->handle(new View($form, Response::HTTP_BAD_REQUEST));
        }

        $this->customerService->saveCustomer($customer);

        return $this->renderEntity($customer);
    }

    /**
     * Delete customer
     *
     * [DANGER] This will also delete ALL linked projects, project activities and timesheets.
     * Do you want to use `PATCH` instead and mark it as inactive with `{visible: false}`?
     */
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[IsGranted('delete', 'customer')]
    #[OA\Delete(responses: [new OA\Response(response: 204, description: 'Delete one customer')])]
    #[OA\Parameter(name: 'id', description: 'Customer ID to delete', in: 'path', required: true)]
    #[Route(path: '/{id}', name: 'delete_customer', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function deleteAction(Customer $customer): Response
    {
        $this->customerService->deleteCustomer($customer);

        $view = new View(null, Response::HTTP_NO_CONTENT);

        return $this->viewHandler->handle($view);
    }

    /**
     * Update customer custom-field
     */
    #[IsGranted('edit', 'customer')]
    #[OA\Response(response: 200, description: 'Sets the value of an existing/configured meta-field. You cannot create unknown meta-fields, if the given name is not a configured meta-field, this will return an exception.', content: new OA\JsonContent(ref: '#/components/schemas/CustomerEntity'))]
    #[OA\Parameter(name: 'id', in: 'path', description: 'Customer record ID to set the meta-field value for', required: true)]
    #[Route(methods: ['PATCH'], path: '/{id}/meta', requirements: ['id' => '\d+'])]
    #[Rest\RequestParam(name: 'name', requirements: [new Constraints\Type('string')], strict: true, nullable: false, description: 'The meta-field name')]
    #[Rest\RequestParam(name: 'value', strict: true, nullable: false, description: 'The meta-field value')]
    public function metaAction(Customer $customer, ParamFetcherInterface $paramFetcher, MetaFieldValidator $metaFieldValidator): Response
    {
        $this->customerService->loadMetaFields($customer);

        $name = $paramFetcher->get('name');
        $value = $paramFetcher->get('value');

        if (\is_string($name) && str_starts_with($name, '_')) {
            throw $this->createAccessDeniedException('Cannot modify internal field: ' . $name);
        }

        if (null === ($meta = $customer->getMetaField($name))) {
            throw $this->createNotFoundException('Unknown meta-field requested');
        }

        $metaFieldValidator->validate($customer, $meta, $value);
        $meta->setValue($value);

        $this->customerService->saveCustomer($customer);

        return $this->renderEntity($customer);
    }

    /**
     * Fetch rates for customer
     */
    #[IsGranted('edit', 'customer')]
    #[OA\Response(response: 200, description: 'Returns a collection of customer rate entities', content: new OA\JsonContent(type: 'array', items: new OA\Items(ref: '#/components/schemas/CustomerRate')))]
    #[OA\Parameter(name: 'id', in: 'path', description: 'The customer whose rates will be returned', required: true)]
    #[Route(methods: ['GET'], path: '/{id}/rates', name: 'get_customer_rates', requirements: ['id' => '\d+'])]
    public function getRatesAction(Customer $customer): Response
    {
        $rates = $this->customerRateRepository->getRatesForCustomer($customer);

        $view = new View($rates, 200);
        $view->getContext()->setGroups(self::GROUPS_RATE);

        return $this->viewHandler->handle($view);
    }

    /**
     * Delete rate for customer
     */
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[IsGranted('edit', 'customer')]
    #[OA\Delete(responses: [new OA\Response(response: 204, description: 'Returns no content: 204 on successful delete')])]
    #[OA\Parameter(name: 'id', in: 'path', description: 'The customer whose rate will be removed', required: true)]
    #[OA\Parameter(name: 'rateId', in: 'path', description: 'The rate to remove', required: true)]
    #[Route(methods: ['DELETE'], path: '/{id}/rates/{rateId}', name: 'delete_customer_rate', requirements: ['id' => '\d+', 'rateId' => '\d+'])]
    public function deleteRateAction(Customer $customer, #[MapEntity(mapping: ['rateId' => 'id'])] CustomerRate $rate): Response
    {
        if ($rate->getCustomer() !== $customer) {
            throw $this->createNotFoundException();
        }

        $this->customerRateRepository->deleteRate($rate);

        $view = new View(null, Response::HTTP_NO_CONTENT);

        return $this->viewHandler->handle($view);
    }

    /**
     * Add rate for customer
     */
    #[IsGranted('edit', 'customer')]
    #[OA\Post(responses: [new OA\Response(response: 200, description: 'Returns the new created rate', content: new OA\JsonContent(ref: '#/components/schemas/CustomerRate'))])]
    #[OA\Parameter(name: 'id', in: 'path', description: 'The customer to add the rate for', required: true)]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/CustomerRateForm'))]
    #[Route(methods: ['POST'], path: '/{id}/rates', name: 'post_customer_rate', requirements: ['id' => '\d+'])]
    public function postRateAction(Customer $customer, Request $request): Response
    {
        $rate = new CustomerRate();
        $rate->setCustomer($customer);

        $form = $this->createForm(CustomerRateApiForm::class, $rate, [
            'method' => 'POST',
        ]);

        $form->setData($rate);
        $form->submit($request->request->all(), false);

        if (false === $form->isValid()) {
            return $this->viewHandler->handle(new View($form, Response::HTTP_BAD_REQUEST));
        }

        $this->customerRateRepository->saveRate($rate);

        $view = new View($rate, Response::HTTP_OK);
        $view->getContext()->setGroups(self::GROUPS_RATE);

        return $this->viewHandler->handle($view);
    }

    /**
     * Fetch comments for customer
     */
    #[IsGranted('view', 'customer')]
    #[IsGranted('comments', 'customer')]
    #[OA\Response(response: 200, description: 'Returns a collection of customer comments', content: new OA\JsonContent(type: 'array', items: new OA\Items(ref: '#/components/schemas/Comment')))]
    #[OA\Parameter(name: 'id', description: 'The customer whose comments will be returned', in: 'path', required: true)]
    #[Route(path: '/{id}/comments', name: 'get_customer_comments', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function getCommentsAction(#[MapEntity(mapping: ['id' => 'id'])] Customer $customer): Response
    {
        $comments = $this->repository->getComments($customer);

        $view = new View($comments, 200);
        $view->getContext()->setGroups(self::GROUPS_COMMENT);

        return $this->viewHandler->handle($view);
    }

    /**
     * Add comment for customer
     */
    #[IsGranted('view', 'customer')]
    #[IsGranted('comments', 'customer')]
    #[OA\Post(responses: [new OA\Response(response: 200, description: 'Returns the newly created customer comment', content: new OA\JsonContent(ref: '#/components/schemas/Comment'))])]
    #[OA\Parameter(name: 'id', description: 'The customer to add the comment for', in: 'path', required: true)]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/CommentForm'))]
    #[Route(path: '/{id}/comments', name: 'post_customer_comment', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function postCommentAction(#[MapEntity(mapping: ['id' => 'id'])] Customer $customer, Request $request): Response
    {
        $comment = new CustomerComment($customer);
        $comment->setCreatedBy($this->getUser());

        $form = $this->createForm(CommentApiForm::class, $comment, [
            'method' => 'POST',
        ]);

        $form->setData($comment);
        $form->submit($request->request->all(), false);

        if (false === $form->isValid()) {
            return $this->viewHandler->handle(new View($form, Response::HTTP_BAD_REQUEST));
        }

        $this->repository->saveComment($comment);

        $view = new View($comment, 200);
        $view->getContext()->setGroups(self::GROUPS_COMMENT);

        return $this->viewHandler->handle($view);
    }

    /**
     * Pin customer comment
     *
     * This toggles the `pinned` status of the given comment.
     */
    #[IsGranted('view', 'customer')]
    #[IsGranted('edit', 'customer')]
    #[IsGranted('comments', 'customer')]
    #[OA\Patch(responses: [new OA\Response(response: 200, description: 'Returns the updated customer comment', content: new OA\JsonContent(ref: '#/components/schemas/Comment'))])]
    #[OA\Parameter(name: 'id', description: 'The customer whose comment will be pinned or unpinned', in: 'path', required: true)]
    #[OA\Parameter(name: 'comment', description: 'The comment whose pinned status will be toggled', in: 'path', required: true)]
    #[Route(path: '/{id}/comments/{comment}/pin', name: 'toggle_customer_comment_pin', requirements: ['id' => '\d+', 'comment' => '\d+'], methods: ['PATCH'])]
    public function toggleCommentPin(#[MapEntity(mapping: ['id' => 'id'])] Customer $customer, #[MapEntity(mapping: ['comment' => 'id'])] CustomerComment $comment): Response
    {
        if ($comment->getCustomer() !== $customer) {
            throw $this->createAccessDeniedException(\sprintf('Comment %s does not belong to customer %s', $comment->getId(), $customer->getId()));
        }

        $comment->setPinned(!$comment->isPinned());
        $this->repository->saveComment($comment);

        $view = new View($comment, 200);
        $view->getContext()->setGroups(self::GROUPS_COMMENT);

        return $this->viewHandler->handle($view);
    }

    /**
     * Delete customer comment
     */
    #[IsGranted('view', 'customer')]
    #[IsGranted('edit', 'customer')]
    #[IsGranted('comments', 'customer')]
    #[OA\Delete(responses: [new OA\Response(response: 204, description: 'Returns no content: 204 on successful delete')])]
    #[OA\Parameter(name: 'id', description: 'The customer whose comment will be removed', in: 'path', required: true)]
    #[OA\Parameter(name: 'comment', description: 'The comment to remove', in: 'path', required: true)]
    #[Route(path: '/{id}/comments/{comment}', name: 'delete_customer_comment', requirements: ['id' => '\d+', 'comment' => '\d+'], methods: ['DELETE'])]
    public function deleteCommentAction(#[MapEntity(mapping: ['id' => 'id'])] Customer $customer, #[MapEntity(mapping: ['comment' => 'id'])] CustomerComment $comment): Response
    {
        if ($comment->getCustomer() !== $customer) {
            throw $this->createAccessDeniedException(\sprintf('Comment %s does not belong to customer %s', $comment->getId(), $customer->getId()));
        }

        $this->repository->deleteComment($comment);

        return $this->viewHandler->handle(new View(null, Response::HTTP_NO_CONTENT));
    }

    /**
     * Create team for customer
     *
     * REMOVED: this endpoint was removed, use `POST /api/teams/` instead.
     */
    #[OA\Post(description: 'REMOVED: this endpoint was removed, use `POST /api/teams/` instead.', responses: [new OA\Response(response: 410, description: 'This endpoint was removed')], deprecated: true)]
    #[OA\Parameter(name: 'id', description: 'The customer to create a default team for', in: 'path', required: true)]
    #[Route(path: '/{id}/team', name: 'post_customer_team', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function postDefaultTeamAction(): Response
    {
        throw new GoneHttpException('This endpoint was removed, use "POST /api/teams/" instead.');
    }
}
