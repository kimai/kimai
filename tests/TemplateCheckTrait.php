<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests;

use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Checks many templates in one test: failures are collected, so one broken template does not hide the others.
 */
trait TemplateCheckTrait
{
    /**
     * @var array<string>
     */
    private array $templateErrors = [];

    /**
     * Runs the check and remembers its failure. Finish the test with assertNoTemplateErrors().
     *
     * Templates are loaded by their basename, so the directory of the given file is searched first:
     * otherwise a template would be hidden by another one with the same name.
     *
     * @param string $filename absolute filename or the name of a template that is shipped with Kimai
     * @param callable(): void $check
     */
    protected function checkTemplate(string $filename, string $namespace, callable $check): void
    {
        if (is_file($filename)) {
            $twig = self::getContainer()->get('twig');
            self::assertInstanceOf(Environment::class, $twig);
            $loader = $twig->getLoader();
            self::assertInstanceOf(FilesystemLoader::class, $loader);

            $directory = \dirname($filename);
            $loader->setPaths(array_values(array_unique([$directory, ...$loader->getPaths($namespace)])), $namespace);
        }

        try {
            $check();
        } catch (\Throwable $ex) {
            // Twig lists all existing keys if one is missing, which hides the relevant part of the message
            $message = preg_replace('/ for sequence\/mapping with keys ".*" does not exist/s', ' does not exist', $ex->getMessage());
            $this->templateErrors[] = \sprintf('%s: %s', str_replace(\dirname(__DIR__) . '/', '', $filename), trim($message ?? $ex->getMessage()));
        }
    }

    protected function assertNoTemplateErrors(): void
    {
        self::assertCount(
            0,
            $this->templateErrors,
            \sprintf("%s template(s) failed:\n- %s\n", \count($this->templateErrors), implode("\n- ", $this->templateErrors))
        );
    }
}
