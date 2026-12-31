<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Twig\SecurityPolicy;

use App\Tests\TemplateSandboxTrait;
use App\Twig\SecurityPolicy\ClosureGuardExtension;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;
use Twig\Error\Error;
use Twig\ExpressionParser\InfixExpressionParserInterface;
use Twig\Loader\ArrayLoader;
use Twig\Sandbox\Sandbox;
use Twig\Sandbox\SecurityError;
use Twig\Sandbox\SecurityPolicy;

#[CoversClass(ClosureGuardExtension::class)]
class ClosureGuardExtensionTest extends KernelTestCase
{
    use TemplateSandboxTrait;

    private function createEnvironment(string $template): Environment
    {
        $twig = new Environment(new ArrayLoader(['test' => $template]));
        $twig->addExtension(new ClosureGuardExtension());

        return $twig;
    }

    /**
     * Uses a policy that allows all filters with arrow functions. The StrictPolicy of the TemplateSandbox
     * forbids some of them (e.g. "find" and "reduce"), so the guard would not be reached.
     */
    private function createSandbox(string $template): Sandbox
    {
        $policy = new SecurityPolicy(['set'], ['map', 'filter', 'sort', 'find', 'reduce', 'join', 'first', 'escape']);
        $policy->setStrict(true);

        return new Sandbox($this->createEnvironment($template), $policy);
    }

    public static function getForeignClosureData(): array
    {
        return [
            'map' => ["{{ ['a']|map(cb)|join }}"],
            'map named' => ["{{ ['a']|map(arrow: cb)|join }}"],
            'filter' => ["{{ ['a']|filter(cb)|join }}"],
            'sort' => ["{{ ['b', 'a']|sort(cb)|join }}"],
            'find' => ["{{ ['a']|find(cb) }}"],
            'reduce' => ["{{ ['a']|reduce(cb, '') }}"],
            'has some' => ["{{ (['a'] has some cb) ? 'y' : 'n' }}"],
            'has every' => ["{{ (['a'] has every cb) ? 'y' : 'n' }}"],
            'variable' => ['{% set f = cb %}{{ [1]|map(f)|join }}'],
            'filter result' => ["{{ ['a']|map([cb]|first)|join }}"],
            'arrow in variable' => ['{% set f = x => x %}{{ [1]|map(f)|join }}'],
        ];
    }

    #[DataProvider('getForeignClosureData')]
    public function testForeignClosureIsRejectedInSandbox(string $template): void
    {
        $this->expectException(SecurityError::class);
        $this->expectExceptionMessageIsOrContains('Sandboxed templates must pass arrow functions directly');

        $this->createSandbox($template)->render('test', ['cb' => strtoupper(...)]);
    }

    #[DataProvider('getForeignClosureData')]
    public function testForeignClosureIsRejectedInTemplateSandbox(string $template): void
    {
        $template = $this->getTemplateSandbox()->createTemplate($template);

        $this->expectException(SecurityError::class);

        $template->render(['cb' => strtoupper(...)]);
    }

    public function testStringCallableIsRejectedInSandbox(): void
    {
        $this->expectException(Error::class);
        $this->expectExceptionMessageIsOrContains('must be a Closure in sandbox mode');

        $this->createSandbox("{{ ['id']|map('system')|join }}")->render('test');
    }

    public static function getArrowFunctionData(): array
    {
        return [
            'map' => ['{{ [1, 2]|map(x => x * 2)|join(",") }}', '2,4'],
            'map named' => ['{{ [1, 2]|map(arrow: x => x * 2)|join(",") }}', '2,4'],
            'filter' => ['{{ [1, 2, 3]|filter(x => x > 1)|join(",") }}', '2,3'],
            'sort' => ['{{ [3, 1, 2]|sort((a, b) => a <=> b)|join(",") }}', '1,2,3'],
            'sort without arrow' => ['{{ [3, 1, 2]|sort|join(",") }}', '1,2,3'],
            'find' => ['{{ [1, 2, 3]|find(x => x > 1) }}', '2'],
            'reduce' => ['{{ [1, 2, 3]|reduce((c, x) => c + x, 0) }}', '6'],
            'has some' => ["{{ ([1, 2] has some (x => x > 1)) ? 'y' : 'n' }}", 'y'],
            'has every' => ["{{ ([1, 2] has every (x => x > 1)) ? 'y' : 'n' }}", 'n'],
        ];
    }

    #[DataProvider('getArrowFunctionData')]
    public function testArrowFunctionIsAllowedInSandbox(string $template, string $expected): void
    {
        self::assertSame($expected, $this->createSandbox($template)->render('test'));
    }

    public function testClosureIsAllowedOutsideOfSandbox(): void
    {
        self::assertSame('A', $this->createEnvironment("{{ ['a']|map(cb)|join }}")->render('test', ['cb' => static fn (string $value): string => strtoupper($value)]));
    }

    public function testNoCallableOrOperatorOfTheApplicationCallsForeignClosuresInSandbox(): void
    {
        // the sandbox environment is a copy of the application environment, with the same callables and operators
        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);

        $sandbox = $this->getTemplateSandbox();
        self::assertInstanceOf(ClosureGuardExtension::class, $sandbox->getExtension(ClosureGuardExtension::class));

        $calls = new \ArrayObject();
        $probe = static function () use ($calls): string {
            $calls->append(true);

            return 'x';
        };

        $templates = ["{{ probe('x') }}", "{{ probe.__invoke('x') }}"];
        foreach (array_keys($twig->getFilters()) as $name) {
            array_push($templates, "{{ probe|$name }}", "{{ probe|$name('x') }}", "{{ ['x']|$name(probe) }}", "{{ ['x']|$name('x', probe) }}");
        }
        foreach (array_keys($twig->getFunctions()) as $name) {
            array_push($templates, "{{ $name(probe) }}", "{{ $name(['x'], probe) }}");
        }
        foreach (array_keys($twig->getTests()) as $name) {
            array_push($templates, "{{ probe is $name }}", "{{ ['x'] is $name(probe) }}");
        }
        foreach ($twig->getExpressionParsers() as $parser) {
            if ($parser instanceof InfixExpressionParserInterface) {
                array_push($templates, "{{ ['x'] {$parser->getName()} probe }}", "{{ probe {$parser->getName()} ['x'] }}");
            }
        }

        set_error_handler(static fn (): bool => true);
        try {
            foreach ($templates as $template) {
                try {
                    $sandbox->createTemplate($template)->render(['probe' => $probe]);
                } catch (\Throwable) {
                }
            }
        } finally {
            restore_error_handler();
        }

        self::assertCount(0, $calls);
    }
}
