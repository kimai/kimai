<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Export\Timesheet;

use App\Export\Base\PDFRenderer;
use App\Export\Base\RendererTrait;
use App\Pdf\HtmlToPdfConverter;
use App\Pdf\MPdfConverter;
use App\Pdf\PdfRendererTrait;
use App\Project\ProjectStatisticService;
use App\Tests\Mocks\FileHelperFactory;
use App\Tests\TemplateSandboxTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;

#[CoversClass(PDFRendererTrait::class)]
#[CoversClass(RendererTrait::class)]
#[CoversClass(PDFRenderer::class)]
#[Group('integration')]
class PdfRendererTest extends AbstractRendererTestCase
{
    use TemplateSandboxTrait;

    public function testConfiguration(): void
    {
        $sut = new PDFRenderer(
            $this->createEmptyTemplateSandbox(),
            $this->createMock(HtmlToPdfConverter::class),
            $this->createMock(ProjectStatisticService::class),
            'pdf',
            'pdf',
            'export/pdf-layout.html.twig'
        );

        self::assertEquals('pdf', $sut->getId());
        self::assertEquals('pdf', $sut->getTitle());
    }

    public function testRender(): void
    {
        $kernel = self::bootKernel();
        /** @var Environment $twig */
        $twig = self::getContainer()->get('twig');
        /** @var RequestStack $stack */
        $stack = self::getContainer()->get('request_stack');
        /** @var string $cacheDir */
        $cacheDir = $kernel->getContainer()->getParameter('kernel.cache_dir');
        $converter = new MPdfConverter((new FileHelperFactory($this))->create(), $cacheDir);
        $request = new Request();
        $request->setLocale('en');
        $stack->push($request);

        $sut = new PDFRenderer(
            $this->getTemplateSandbox(),
            $converter,
            $this->createMock(ProjectStatisticService::class),
            'pdf',
            'pdf',
            'export/pdf-layout.html.twig'
        );

        $response = $this->render($sut);

        $prefix = date('Ymd');
        self::assertEquals('application/pdf', $response->headers->get('Content-Type'));
        self::assertEquals('attachment; filename=' . $prefix . '-Customer_Name-project_name.pdf', $response->headers->get('Content-Disposition'));

        self::assertNotEmpty($response->getContent());
    }
}
