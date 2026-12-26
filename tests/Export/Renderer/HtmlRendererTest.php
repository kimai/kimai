<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Export\Renderer;

use App\Activity\ActivityStatisticService;
use App\Entity\User;
use App\Export\Base\HtmlRenderer;
use App\Export\Base\RendererTrait;
use App\Project\ProjectStatisticService;
use App\Tests\TemplateSandboxTrait;
use App\Tests\TwigAppVariableTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Twig\Environment;
use Twig\Sandbox\SecurityError;

#[CoversClass(RendererTrait::class)]
#[CoversClass(HtmlRenderer::class)]
#[Group('integration')]
class HtmlRendererTest extends AbstractRendererTestCase
{
    use TemplateSandboxTrait;
    use TwigAppVariableTrait;

    public function testConfiguration(): void
    {
        $sut = new HtmlRenderer(
            $this->createEmptyTemplateSandbox(),
            new EventDispatcher(),
            $this->createMock(ProjectStatisticService::class),
            $this->createMock(ActivityStatisticService::class)
        );

        self::assertEquals('html', $sut->getId());
        self::assertEquals('print', $sut->getTitle());
    }

    public function testRender(): void
    {
        /** @var Environment $twig */
        $twig = self::getContainer()->get('twig');

        $this->prepareTwigAppVariable();

        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn(new User());
        $security->method('isGranted')->willReturn(true);

        $sut = $this->createRenderer($security);

        $response = $this->render($sut);

        $content = $response->getContent();

        self::assertStringContainsString('<h2 id="doc-title" contenteditable="true"', $content);
        self::assertStringContainsString('<h3 class="card-title" id="doc-summary" contenteditable="true" data-original="Summary">Summary</h3>', $content);
        self::assertEquals(1, substr_count($content, 'id="export-summary"'));
        self::assertEquals(1, substr_count($content, 'id="export-records"'));
        self::assertEquals(1, substr_count($content, 'id="summary-project"'));
        self::assertEquals(1, substr_count($content, 'id="summary-activity"'));

        self::assertStringContainsString('<td>Customer Name</td>', $content);
        self::assertStringContainsString('<td>project name</td>', $content);
        self::assertStringContainsString('<span class="duration-format" data-duration-decimal="1.94" data-duration="1:56">1:56</span>', $content);
        self::assertStringContainsString('<td class="cost summary-rate">€2,437.12</td>', $content);
        self::assertStringContainsString('-€100.92', $content);

        // 5 times in the "full list" and once in the "summary with activities"
        self::assertEquals(7, substr_count($content, 'activity description'));
        self::assertEquals(1, substr_count($content, '<td>activity description</td>'));
    }

    private function createRenderer(?Security $security): HtmlRenderer
    {
        return new HtmlRenderer(
            $this->getTemplateSandbox(),
            new EventDispatcher(),
            $this->createMock(ProjectStatisticService::class),
            $this->createMock(ActivityStatisticService::class),
            'html',
            'print',
            'export/print.html.twig',
            $security
        );
    }

    public function testRenderShowsRatesOnCommandLine(): void
    {
        $this->prepareTwigAppVariable();

        // no authenticated user
        $content = $this->render($this->createRenderer($this->createMock(Security::class)))->getContent();

        self::assertIsString($content);
        self::assertStringContainsString('€2,437.12', $content);
    }

    public function testRenderHidesRatesWithoutSecurity(): void
    {
        $this->prepareTwigAppVariable();

        $content = $this->render($this->createRenderer(null))->getContent();

        self::assertIsString($content);
        self::assertStringNotContainsString('€', $content);
    }

    public function testRenderAll(): void
    {
        $this->prepareTwigAppVariable();

        // the default templates are not part of the "@export" namespace
        $templates = array_merge(['export/print.html.twig' => '', 'timesheet/export.html.twig' => ''], $this->findExportTemplates('*.html.twig'));

        self::assertGreaterThanOrEqual(2, \count($templates));

        foreach ($templates as $template => $filename) {
            $sut = new HtmlRenderer(
                $this->getTemplateSandbox(),
                new EventDispatcher(),
                $this->createMock(ProjectStatisticService::class),
                $this->createMock(ActivityStatisticService::class),
                'html',
                'print',
                $template
            );

            try {
                $response = $this->render($sut);
            } catch (SecurityError $ex) {
                self::assertTrue($this->isSecurityTemplate($filename), $template . ': ' . $ex->getMessage());
                continue;
            }

            self::assertEquals('text/html', $response->headers->get('Content-Type'), $template);
            self::assertNotEmpty($response->getContent(), $template);
        }
    }
}
