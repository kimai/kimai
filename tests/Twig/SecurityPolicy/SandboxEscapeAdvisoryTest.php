<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Twig\SecurityPolicy;

use App\Entity\Team;
use App\Entity\User;
use App\Entity\UserPreference;
use App\Twig\SecurityPolicy\StrictPolicy;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;
use Twig\Extension\SandboxExtension;
use Twig\Sandbox\SecurityError;

/**
 * Regression tests for the sandbox escapes.
 */
#[CoversNothing]
class SandboxEscapeAdvisoryTest extends KernelTestCase
{
    public static function getAdvisoryTemplates(): array
    {
        return [
            // GHSA-mfgx-h78g-grxm: reflection chain via ReflectionParameter
            'mfgx reflection chain' => [
                "{% set rc = preferences.getTypeClass().getReflectionClass() %}
                {% set urc = (rc.getMethod('setUser').getParameters()|first).getClass() %}
                {% set core = urc.getInterfaces()['Stringable'].getExtension() %}
                {% set fn = core.getFunctions()['strcmp'].getClosure() %}
                {{ ['pwned']|map(fn)|join }}",
            ],
            // GHSA-mfgx-h78g-grxm: closure of set_error_handler() registers a template arrow, which runs after disableSandbox()
            'mfgx error handler' => [
                '{{ {(32767): (n, s) => 1}|map(seh)|join }}',
            ],
            // GHSA-mqhj-hvg4-7c9v: reflection chain via getParameters()[0]
            'mqhj reflection chain' => [
                "{% set u = preferences.getTypeClass().getReflectionClass().getMethod('setUser').getParameters()[0].getClass() %}
                {% set fn = u.getInterfaces()['Stringable'].getExtension().getFunctions()['strcmp'].getClosure() %}
                {{ ['pwned']|map(fn)|join }}",
            ],
            // GHSA-mqhj-hvg4-7c9v: UnicodeString::replaceMatches() calls an array callable
            'mqhj replaceMatches' => [
                "{{ 'x'|u.replaceMatches('/x/', [user, 'getPassword']) }}",
            ],
            // GHSA-6cx7-27vh-x6xh: reflection chain via Customer::getTeams()
            '6cx7 reflection chain' => [
                "{% set rc = teams.getTypeClass().getReflectionClass() %}
                {% set fn = rc.getInterfaces()['Stringable'].getExtension().getFunctions()['strcmp'].getClosure() %}
                {{ ['pwned']|map(fn)|join }}",
            ],
            // GHSA-6cx7-27vh-x6xh: ReflectionMethod::getClosure($object) calls a setter
            '6cx7 setter closure' => [
                "{{ ['pwned']|map(teams.getTypeClass().getReflectionClass().getMethod('setName').getClosure(team))|join }}",
            ],
        ];
    }

    #[DataProvider('getAdvisoryTemplates')]
    public function testAdvisoryPocIsBlocked(string $template): void
    {
        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);
        $twig->addExtension(new SandboxExtension(new StrictPolicy(), true));

        $em = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        $user = new User();
        $user->setPassword('secret-hash');
        $team = new Team('original');

        $context = [
            'user' => $user,
            'team' => $team,
            'preferences' => new PersistentCollection($em, $em->getClassMetadata(UserPreference::class), new ArrayCollection()),
            'teams' => new PersistentCollection($em, $em->getClassMetadata(Team::class), new ArrayCollection()),
            'seh' => set_error_handler(...),
        ];

        $before = $this->getErrorHandler();
        $output = null;
        $blocked = false;
        try {
            $output = $twig->createTemplate($template)->render($context);
        } catch (SecurityError) {
            $blocked = true;
        } finally {
            // the "mfgx error handler" PoC registers an arrow function as error handler if it is not blocked
            if ($this->getErrorHandler() !== $before) {
                restore_error_handler();
            }
        }

        self::assertSame('original', $team->getName());
        self::assertTrue($blocked, 'Template was rendered without security error: ' . $output);
    }

    private function getErrorHandler(): ?callable
    {
        $handler = set_error_handler(static fn (): bool => false);
        restore_error_handler();

        return $handler;
    }
}
