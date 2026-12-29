<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Controller;

use App\Doctrine\Identifier;
use App\Entity\Team;
use App\Form\TeamEditForm;
use App\Form\Toolbar\TeamToolbarForm;
use App\Form\Type\CustomerType;
use App\Form\Type\ProjectType;
use App\Repository\Query\TeamQuery;
use App\Repository\TeamRepository;
use App\User\TeamService;
use App\Utils\DataTable;
use App\Utils\PageSetup;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route(path: '/admin/teams')]
#[IsGranted('view_team')]
final class TeamController extends AbstractController
{
    public function __construct(
        private readonly TeamRepository $repository,
        private readonly TeamService $teamService,
    )
    {
    }

    #[Route(path: '/', defaults: ['page' => 1], name: 'admin_team', methods: ['GET'])]
    #[Route(path: '/page/{!page}', defaults: ['page' => 1], requirements: ['page' => '[1-9]\d*'], name: 'admin_team_paginated', methods: ['GET'])]
    public function listTeams(int $page, TeamRepository $repository, Request $request): Response
    {
        $query = new TeamQuery();
        $query->setPage($page);
        $query->setCurrentUser($this->getUser());

        $form = $this->getToolbarForm($query);
        if ($this->handleSearch($form, $request)) {
            return $this->redirectToRoute('admin_team');
        }

        $entries = $repository->getPagerfantaForQuery($query);

        $table = new DataTable('admin_teams', $query, $entries);
        $table->setSearchForm($form);
        $table->setPaginationRoute('admin_team_paginated');
        $table->setReloadEvents('kimai.teamUpdate');

        $table->addColumn('name', ['class' => 'alwaysVisible']);
        $table->addColumn('avatar', ['title' => 'team.member', 'translation_domain' => 'teams', 'class' => 'd-none d-sm-table-cell avatars avatar-list avatar-list-stacked', 'orderBy' => false]);
        $table->addColumn('amount', ['title' => 'amount', 'class' => 'd-sm-none text-center w-min', 'orderBy' => false]);
        $table->addColumn('actions', ['class' => 'actions']);

        $page = new PageSetup('teams');
        $page->setActionName('teams');
        $page->setHelp('teams.html');
        $page->setDataTable($table);

        return $this->render('team/index.html.twig', [
            'page_setup' => $page,
            'dataTable' => $table,
        ]);
    }

    #[Route(path: '/create', name: 'admin_team_create', methods: ['GET', 'POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[IsGranted('create_team')]
    public function createTeam(Request $request): Response
    {
        $team = $this->teamService->createNewTeam('');

        return $this->renderEditScreen($team, $request, true);
    }

    #[Route(path: '/{id}/duplicate', requirements: ['id' => Identifier::ROUTE_REQUIREMENT], name: 'team_duplicate', methods: ['GET', 'POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[IsGranted('create_team')]
    #[IsGranted('edit', 'team')]
    public function duplicateTeam(Team $team, Request $request): Response
    {
        $newTeam = clone $team;

        if (($name = $team->getName()) === null) {
            throw new BadRequestHttpException('Team with empty name cannot be duplicated');
        }

        $i = 1;
        do {
            $newName = \sprintf('%s (%s)', $name, $i++);
        } while ($this->repository->count(['name' => $newName]) > 0 && $i < 10);
        $newTeam->setName($newName);

        return $this->renderEditScreen($newTeam, $request, true);
    }

    #[Route(path: '/{id}/edit', requirements: ['id' => Identifier::ROUTE_REQUIREMENT], name: 'admin_team_edit', methods: ['GET', 'POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[IsGranted('edit', 'team')]
    public function editAction(Team $team, Request $request): Response
    {
        return $this->renderEditScreen($team, $request);
    }

    #[Route(path: '/{id}/edit_member', requirements: ['id' => Identifier::ROUTE_REQUIREMENT], name: 'admin_team_member', methods: ['GET', 'POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[IsGranted('edit', 'team')]
    public function editMemberAction(Team $team, Request $request): Response
    {
        $editForm = $this->createForm(TeamEditForm::class, $team, [
            'action' => $this->generateUrl('admin_team_member', ['id' => $team->getId()]),
            'method' => 'POST',
        ]);

        $editForm->handleRequest($request);

        if ($editForm->isSubmitted() && $editForm->isValid()) {
            try {
                $this->teamService->saveTeam($team);
                $this->flashSuccess('action.update.success');

                return $this->redirectToRoute('admin_team_edit', ['id' => $team->getId()]);
            } catch (\Exception $ex) {
                $this->flashUpdateException($ex);
            }
        }

        $page = new PageSetup('teams');
        $page->setHelp('teams.html');

        return $this->render('team/edit_member.html.twig', [
            'page_setup' => $page,
            'team' => $team,
            'form' => $editForm->createView(),
        ]);
    }

    private function renderEditScreen(Team $team, Request $request, bool $create = false): Response
    {
        $customerForm = null;
        $projectForm = null;

        if ($team->getId() === null) {
            $url = $this->generateUrl('admin_team_create');
        } else {
            $url = $this->generateUrl('admin_team_edit', ['id' => $team->getId()]);
        }

        $editForm = $this->createForm(TeamEditForm::class, $team, [
            'action' => $url,
            'method' => 'POST',
        ]);

        $editForm->handleRequest($request);

        if ($editForm->isSubmitted() && $editForm->isValid()) {
            try {
                $this->teamService->saveTeam($team);
                $this->flashSuccess('action.update.success');

                if ($create) {
                    // a really weird combination of permissions makes this possible
                    if ($this->isGranted('edit', $team)) {
                        return $this->redirectToRouteAfterCreate('admin_team_edit', ['id' => $team->getId()]);
                    }

                    return $this->redirectToRoute('admin_team');
                }

                return $this->redirectToRoute('admin_team_edit', ['id' => $team->getId()]);
            } catch (\Exception $ex) {
                $this->handleFormUpdateException($ex, $editForm);
            }
        }

        if (null !== $team->getId()) {
            $customerForm = $this->createFormWithName('team_customer_form', FormType::class, $team)
                ->add('customers', CustomerType::class, [
                    'label' => false,
                    'multiple' => true,
                    'expanded' => true,
                ]);

            $projectForm = $this->createFormWithName('team_project_form', FormType::class, $team)
                ->add('projects', ProjectType::class, [
                    'label' => false,
                    'multiple' => true,
                    'expanded' => true,
                ]);
        }

        $page = new PageSetup('teams');
        $page->setHelp('teams.html');

        return $this->render('team/edit.html.twig', [
            'page_setup' => $page,
            'team' => $team,
            'form' => $editForm->createView(),
            'customerForm' => $customerForm?->createView(),
            'projectForm' => $projectForm?->createView(),
        ]);
    }

    private function getToolbarForm(TeamQuery $query): FormInterface
    {
        return $this->createSearchForm(TeamToolbarForm::class, $query, [
            'action' => $this->generateUrl('admin_team', [
                'page' => $query->getPage(),
            ]),
        ]);
    }
}
