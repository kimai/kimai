<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Export\Renderer;

use App\Export\Base\PDFRenderer;
use App\Export\Base\RendererTrait;
use App\Pdf\HtmlToPdfConverter;
use App\Pdf\MPdfConverter;
use App\Pdf\PdfRendererTrait;
use App\Project\ProjectStatisticService;
use App\Tests\Mocks\FileHelperFactory;
use App\Tests\TemplateCheckTrait;
use App\Tests\TemplateSandboxTrait;
use App\Tests\TwigAppVariableTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Twig\Environment;
use Twig\Sandbox\SecurityError;

#[CoversClass(PDFRendererTrait::class)]
#[CoversClass(RendererTrait::class)]
#[CoversClass(PDFRenderer::class)]
#[Group('integration')]
class PdfRendererTest extends AbstractRendererTestCase
{
    use TemplateCheckTrait;
    use TemplateSandboxTrait;
    use TwigAppVariableTrait;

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
        self::assertEquals([], $sut->getPdfOptions());

        $sut->setPdfOption('foo', 'bar');
        $sut->setPdfOption('bar1', 'foo1');
        self::assertEquals(['foo' => 'bar', 'bar1' => 'foo1'], $sut->getPdfOptions());
    }

    public function testRenderAttachment(): void
    {
        $kernel = self::bootKernel();
        /** @var Environment $twig */
        $twig = self::getContainer()->get('twig');
        /** @var string $cacheDir */
        $cacheDir = $kernel->getContainer()->getParameter('kernel.cache_dir');
        $converter = new MPdfConverter((new FileHelperFactory($this))->create(), $cacheDir);

        $this->prepareTwigAppVariable();

        $sut = new PDFRenderer(
            $this->getTemplateSandbox(),
            $converter,
            $this->createMock(ProjectStatisticService::class),
            'pdf',
            'pdf',
            'export/pdf-layout.html.twig'
        );

        $prefix = date('Ymd');

        $response = $this->render($sut);
        self::assertEquals('application/pdf', $response->headers->get('Content-Type'));
        self::assertEquals('attachment; filename=' . $prefix . '-Customer_Name-project_name.pdf', $response->headers->get('Content-Disposition'));
        self::assertNotEmpty($response->getContent());
    }

    public function testRenderInline(): void
    {
        $kernel = self::bootKernel();
        /** @var Environment $twig */
        $twig = self::getContainer()->get('twig');
        /** @var string $cacheDir */
        $cacheDir = $kernel->getContainer()->getParameter('kernel.cache_dir');
        $converter = new MPdfConverter((new FileHelperFactory($this))->create(), $cacheDir);

        $this->prepareTwigAppVariable();

        $sut = new PDFRenderer(
            $this->getTemplateSandbox(),
            $converter,
            $this->createMock(ProjectStatisticService::class),
            'pdf',
            'pdf',
            'export/pdf-layout.html.twig'
        );

        $prefix = date('Ymd');

        $sut->setDispositionInline(true);
        $response = $this->render($sut);
        self::assertEquals('application/pdf', $response->headers->get('Content-Type'));
        self::assertEquals('inline; filename=' . $prefix . '-Customer_Name-project_name.pdf', $response->headers->get('Content-Disposition'));
        self::assertNotEmpty($response->getContent());
    }

    public function testRenderAll(): void
    {
        $kernel = self::bootKernel();
        /** @var string $cacheDir */
        $cacheDir = $kernel->getContainer()->getParameter('kernel.cache_dir');
        $converter = new MPdfConverter((new FileHelperFactory($this))->create(), $cacheDir);

        $this->prepareTwigAppVariable();

        $templates = $this->findExportTemplates('*.pdf.twig');

        self::assertGreaterThanOrEqual(1, \count($templates));

        foreach ($templates as $filename => $template) {
            $this->checkTemplate($filename, 'export', function () use ($converter, $template, $filename): void {
                $sut = new PDFRenderer($this->getTemplateSandbox(), $converter, $this->createMock(ProjectStatisticService::class), 'pdf', 'pdf', $template);

                try {
                    $response = $this->render($sut);
                } catch (SecurityError $ex) {
                    self::assertTrue($this->isSecurityTemplate($filename), $ex->getMessage());

                    return;
                }

                self::assertEquals('application/pdf', $response->headers->get('Content-Type'));
                self::assertStringContainsString('attachment; filename', $response->headers->get('Content-Disposition') ?? '');
                self::assertNotEmpty($response->getContent());
            });
        }

        $this->assertNoTemplateErrors();
    }
}
