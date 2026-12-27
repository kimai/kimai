<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Twig\SecurityPolicy;

use App\Twig\SecurityPolicy\ClosureGuardExtension;
use App\Twig\SecurityPolicy\StrictPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;
use Twig\Error\Error;
use Twig\ExpressionParser\InfixExpressionParserInterface;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\Sandbox\SecurityError;
use Twig\Sandbox\SecurityPolicy;

#[CoversClass(ClosureGuardExtension::class)]
class ClosureGuardExtensionTest extends KernelTestCase
{
    private function createEnvironment(string $template, bool $sandboxed): Environment
    {
        $twig = new Environment(new ArrayLoader(['test' => $template]));
        $twig->addExtension(new SandboxExtension(new SecurityPolicy(['set'], ['map', 'filter', 'sort', 'find', 'reduce', 'join', 'first', 'escape']), $sandboxed));
        $twig->addExtension(new ClosureGuardExtension());

        return $twig;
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

        $this->createEnvironment($template, true)->render('test', ['cb' => strtoupper(...)]);
    }

    public function testStringCallableIsRejectedInSandbox(): void
    {
        $this->expectException(Error::class);
        $this->expectExceptionMessage('must be a Closure in sandbox mode');

        $this->createEnvironment("{{ ['id']|map('system')|join }}", true)->render('test');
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
        self::assertSame($expected, $this->createEnvironment($template, true)->render('test'));
    }

    public function testClosureIsAllowedOutsideOfSandbox(): void
    {
        self::assertSame('A', $this->createEnvironment("{{ ['a']|map(cb)|join }}", false)->render('test', ['cb' => static fn (string $value): string => strtoupper($value)]));
    }

    public function testNoCallableOrOperatorOfTheApplicationCallsForeignClosuresInSandbox(): void
    {
        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);
        self::assertTrue($twig->hasExtension(ClosureGuardExtension::class));
        $twig->addExtension(new SandboxExtension(new StrictPolicy(), true));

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
                    $twig->createTemplate($template)->render(['probe' => $probe]);
                } catch (\Throwable) {
                }
            }
        } finally {
            restore_error_handler();
        }

        self::assertCount(0, $calls);
    }
}
