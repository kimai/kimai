<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Twig;

use App\DependencyInjection\Compiler\TwigSandboxCompilerPass;
use App\Twig\SecurityPolicy\StrictPolicy;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Environment;
use Twig\Extension\ExtensionInterface;
use Twig\Sandbox\Sandbox;
use Twig\Sandbox\SandboxInterface;
use Twig\TemplateWrapper;

/**
 * Renders user supplied templates (invoices and exports) in a dedicated and permanently sandboxed Twig environment.
 *
 * The environment is never used without the sandbox, so code from these templates (e.g. arrow functions)
 * is always executed under the StrictPolicy, even if it is called after rendering finished.
 */
final class TemplateSandbox implements SandboxInterface
{
    private readonly Sandbox $sandbox;

    public function __construct(
        #[Autowire(service: TwigSandboxCompilerPass::ENVIRONMENT)]
        private readonly Environment $environment
    )
    {
        $this->sandbox = new Sandbox($this->environment, new StrictPolicy());
    }

    public function render(string $name, array $context = []): string
    {
        return $this->sandbox->render($name, $context);
    }

    public function display(string $name, array $context = []): void
    {
        $this->sandbox->display($name, $context);
    }

    public function stream(string $name, array $context = []): iterable
    {
        return $this->sandbox->stream($name, $context);
    }

    public function renderBlock(string $name, string $block, array $context = []): string
    {
        return $this->sandbox->renderBlock($name, $block, $context);
    }

    public function displayBlock(string $name, string $block, array $context = []): void
    {
        $this->sandbox->displayBlock($name, $block, $context);
    }

    public function streamBlock(string $name, string $block, array $context = []): iterable
    {
        return $this->sandbox->streamBlock($name, $block, $context);
    }

    public function createTemplate(string $template, ?string $name = null): TemplateWrapper
    {
        return $this->sandbox->createTemplate($template, $name);
    }

    /**
     * Compiles the template (again), e.g. directly after a template file was uploaded or replaced.
     * This validates the syntax, the security policy is checked when the template is rendered.
     */
    public function compile(string $name): void
    {
        $autoReload = $this->environment->isAutoReload();
        $this->environment->enableAutoReload();
        try {
            $this->environment->load($name);
        } finally {
            if (!$autoReload) {
                $this->environment->disableAutoReload();
            }
        }
    }

    /**
     * Returns an extension of the sandboxed environment, e.g. to switch the locale before rendering.
     *
     * @template T of ExtensionInterface
     * @param class-string<T> $class
     * @return T
     */
    public function getExtension(string $class): ExtensionInterface
    {
        return $this->environment->getExtension($class);
    }
}
