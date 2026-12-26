<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Export\Renderer;

use App\Activity\ActivityStatisticService;
use App\Export\Base\HtmlRenderer;
use App\Project\ProjectStatisticService;
use App\Twig\TemplateSandbox;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Bundle\SecurityBundle\Security;

final class HtmlRendererFactory
{
    public function __construct(
        private readonly TemplateSandbox $sandbox,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly ProjectStatisticService $projectStatisticService,
        private readonly ActivityStatisticService $activityStatisticService,
        private readonly Security $security,
    ) {
    }

    public function create(string $id, string $template, string $title = 'print'): HtmlRenderer
    {
        return new HtmlRenderer(
            $this->sandbox,
            $this->dispatcher,
            $this->projectStatisticService,
            $this->activityStatisticService,
            $id,
            $title,
            $template,
            $this->security,
        );
    }
}
