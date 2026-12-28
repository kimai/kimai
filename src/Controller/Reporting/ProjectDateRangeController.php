<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Controller\Reporting;

use App\Controller\AbstractController;
use App\Entity\Customer;
use App\Form\Model\DateRange;
use App\Project\ProjectStatisticService;
use App\Reporting\ProjectDateRange\ProjectDateRangeExporter;
use App\Reporting\ProjectDateRange\ProjectDateRangeForm;
use App\Reporting\ProjectDateRange\ProjectDateRangeQuery;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * @phpstan-import-type CustomerProjects from ProjectDateRangeExporter
 */
final class ProjectDateRangeController extends AbstractController
{
    #[Route(path: '/reporting/project_daterange', name: 'report_project_daterange', methods: ['GET', 'POST'])]
    #[IsGranted('report:project')]
    #[IsGranted(new Expression("is_granted('budget_any', 'project')"))]
    public function __invoke(Request $request, ProjectStatisticService $service): Response
    {
        $data = $this->getData($request, $service);

        return $this->render('reporting/project/daterange.html.twig', [
            'report_title' => 'report_project_daterange',
            'entries' => $data['entries'],
            'form' => $data['form']->createView(),
            'queryBegin' => $data['begin'],
            'queryEnd' => $data['end'],
        ]);
    }

    #[Route(path: '/reporting/project_daterange/export', name: 'report_project_daterange_export', methods: ['GET'])]
    #[IsGranted('report:project')]
    #[IsGranted(new Expression("is_granted('budget_any', 'project')"))]
    public function export(Request $request, ProjectStatisticService $service, ProjectDateRangeExporter $exporter): BinaryFileResponse
    {
        $data = $this->getData($request, $service);

        // same as in the report view: '1' shows one row per customer
        $groupByCustomer = $data['query']->getView() === '1';
        $showRates = $this->isGranted('view_rate_other_timesheet');

        $file = $exporter->export($data['entries'], $groupByCustomer, $showRates);

        $filename = 'kimai-export-projects_' . $data['begin']->format('Y-m') . '.xlsx';

        $response = new BinaryFileResponse($file);
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename));
        $response->deleteFileAfterSend(true);

        return $response;
    }

    /**
     * @return array{form: FormInterface<ProjectDateRangeQuery>, query: ProjectDateRangeQuery, begin: \DateTime, end: \DateTime, entries: array<int|string, CustomerProjects>}
     */
    private function getData(Request $request, ProjectStatisticService $service): array
    {
        $dateFactory = $this->getDateTimeFactory();
        $user = $this->getUser();

        $defaultStart = $dateFactory->getStartOfMonth();
        $query = new ProjectDateRangeQuery($defaultStart, $user);
        $form = $this->createFormForGetRequest(ProjectDateRangeForm::class, $query, [
            'timezone' => $user->getTimezone()
        ]);
        $form->submit($request->query->all(), false);

        $begin = $query->getMonth() ?? $defaultStart;

        $dateRange = new DateRange(true);
        $dateRange->setBegin($begin);
        $end = $dateFactory->getEndOfMonth($dateRange->getBegin()); // this resets the time

        $dateRange->setEnd($end);

        $projects = $service->findProjectsForDateRange($query, $dateRange);
        $entries = $service->getBudgetStatisticModelForProjectsByDateRange($projects, $begin, $end, $end);

        $byCustomer = [];
        foreach ($entries as $entry) {
            /** @var Customer $customer */
            $customer = $entry->getProject()->getCustomer();
            if (!isset($byCustomer[$customer->getId()])) {
                $byCustomer[$customer->getId()] = ['customer' => $customer, 'projects' => []];
            }
            $byCustomer[$customer->getId()]['projects'][] = $entry;
        }

        return [
            'form' => $form,
            'query' => $query,
            'begin' => $begin,
            'end' => $end,
            'entries' => $byCustomer,
        ];
    }
}
