<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Twig;

use App\Entity\Team;
use App\Entity\User;
use App\Tests\TemplateSandboxTrait;
use App\Twig\TemplateSandbox;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;
use Twig\Error\SyntaxError;
use Twig\Extension\CoreExtension;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\Sandbox\SecurityNotAllowedMethodError;
use Twig\Sandbox\SecurityNotAllowedTagError;
use Twig\Sandbox\SecurityNotAllowedTestError;

#[CoversClass(TemplateSandbox::class)]
class TemplateSandboxTest extends KernelTestCase
{
    use TemplateSandboxTrait;

    /**
     * @param array<string, string> $templates
     */
    private function createEnvironment(array $templates = []): Environment
    {
        return new Environment(new ArrayLoader($templates));
    }

    /**
     * @param array<string, string> $templates
     */
    private function createSandbox(array $templates): TemplateSandbox
    {
        return new TemplateSandbox($this->createEnvironment($templates));
    }

    public function testEnvironmentIsPermanentlySandboxed(): void
    {
        $environment = $this->createEnvironment();
        $sandbox = new TemplateSandbox($environment);

        self::assertTrue($environment->hasExtension(SandboxExtension::class));
        self::assertTrue($environment->getExtension(SandboxExtension::class)->isSandboxed());
    }

    public function testEnvironmentCannotBeShared(): void
    {
        $environment = new Environment(new ArrayLoader());
        new TemplateSandbox($environment);

        $this->expectException(\LogicException::class);

        new TemplateSandbox($environment);
    }

    public function testRendering(): void
    {
        $sandbox = $this->createSandbox([
            'page' => '{% block title %}{{ name|upper }}{% endblock %}-{{ [1, 2]|map(x => x * 2)|join(",") }}',
        ]);

        self::assertSame('FOO-2,4', $sandbox->render('page', ['name' => 'foo']));
        self::assertSame('FOO-2,4', implode('', iterator_to_array($sandbox->stream('page', ['name' => 'foo']), false)));
        self::assertSame('FOO', $sandbox->renderBlock('page', 'title', ['name' => 'foo']));
        self::assertSame('FOO', implode('', iterator_to_array($sandbox->streamBlock('page', 'title', ['name' => 'foo']), false)));
        self::assertSame('BAR', $sandbox->createTemplate('{{ name|upper }}')->render(['name' => 'bar']));

        $this->expectOutputString('FOO-2,4FOO');
        $sandbox->display('page', ['name' => 'foo']);
        $sandbox->displayBlock('page', 'title', ['name' => 'foo']);
    }

    public function testSecurityPolicyIsApplied(): void
    {
        $sandbox = $this->createSandbox(['page' => '{% apply upper %}foo{% endapply %}']);

        $this->expectException(SecurityNotAllowedTagError::class);

        $sandbox->render('page');
    }

    public static function getAllowedTests(): array
    {
        return [
            // allowed by Twig, not checked by the policy
            ['foo is defined'],
            ['unknown is not defined and nothing is null and nothing is none'],
            ["'' is empty"],
            ['1 is same as(1)'],
            ['4 is divisible by(2)'],
            ['4 is even and 3 is odd'],
            ['[1] is iterable and [1] is sequence and {a: 1} is mapping'],
            ['(1 == 1) is true and (1 == 2) is false'],
            // allowed by the policy
            ["value is constant('PHP_INT_MAX')"],
            ['5 is number'],
            ['date is weekend'],
            ['date is not today'],
            ['{user: user, date: date} is not work_day'],
            ['date is not working_day(user)'],
        ];
    }

    #[DataProvider('getAllowedTests')]
    public function testAllowedTests(string $expression): void
    {
        $context = [
            'foo' => 'bar',
            'nothing' => null,
            'value' => PHP_INT_MAX,
            'date' => new \DateTimeImmutable('2020-01-04 12:00:00'),
            'user' => new User(),
        ];

        self::assertSame('y', $this->getTemplateSandbox()->createTemplate('{{ (' . $expression . ") ? 'y' : 'n' }}")->render($context));
    }

    public static function getForbiddenTests(): array
    {
        return [
            ['foo is rootform'],
            ["foo is selectedchoice('bar')"],
        ];
    }

    #[DataProvider('getForbiddenTests')]
    public function testForbiddenTests(string $expression): void
    {
        $template = $this->getTemplateSandbox()->createTemplate('{{ (' . $expression . ") ? 'y' : 'n' }}");

        $this->expectException(SecurityNotAllowedTestError::class);

        $template->render(['foo' => 'bar']);
    }

    /**
     * Code from a sandboxed template, that is executed after rendering finished, must still be checked.
     * Before, the sandbox was switched off after rendering, so a stored arrow function ran without any checks.
     */
    public function testTemplateCodeIsSandboxedAfterRendering(): void
    {
        $sink = new class() {
            public ?\Closure $callback = null;

            public function getCallback(\Closure $callback): string
            {
                $this->callback = $callback;

                return '';
            }
        };
        $team = new Team('original');

        $sandbox = $this->createSandbox(['page' => "{{ sink.getCallback(t => t.setName('pwned')) }}"]);
        self::assertSame('', $sandbox->render('page', ['sink' => $sink]));
        self::assertInstanceOf(\Closure::class, $sink->callback);

        try {
            ($sink->callback)($team);
            self::fail('Expected security error');
        } catch (SecurityNotAllowedMethodError) {
        }

        self::assertSame('original', $team->getName());
    }

    public function testCompile(): void
    {
        $environment = $this->createEnvironment(['good' => '{{ "foo"|upper }}', 'broken' => '{{ "foo"|upper( }}']);
        $sandbox = new TemplateSandbox($environment);

        $sandbox->compile('good');
        self::assertFalse($environment->isAutoReload());

        try {
            $sandbox->compile('broken');
            self::fail('Expected syntax error');
        } catch (SyntaxError) {
        }

        self::assertFalse($environment->isAutoReload());
    }

    public function testCompileKeepsAutoReload(): void
    {
        $environment = $this->createEnvironment(['good' => '{{ "foo"|upper }}']);
        $sandbox = new TemplateSandbox($environment);
        $environment->enableAutoReload();

        $sandbox->compile('good');

        self::assertTrue($environment->isAutoReload());
    }

    public function testGetExtension(): void
    {
        $environment = $this->createEnvironment();
        $sandbox = new TemplateSandbox($environment);

        self::assertSame($environment->getExtension(CoreExtension::class), $sandbox->getExtension(CoreExtension::class));
    }

    public function testApplicationEnvironmentIsNotSandboxed(): void
    {
        $sandbox = $this->getTemplateSandbox();

        // extensions and globals of the application are available
        self::assertSame('FOO-y', $sandbox->createTemplate('{{ "foo"|upper }}-{{ app is defined ? "y" : "n" }}')->render());

        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);
        self::assertFalse($twig->hasExtension(SandboxExtension::class));
    }
}
