<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Twig;

use App\Entity\User;
use App\Repository\BookmarkRepository;
use App\Twig\DatatableExtensions;
use App\Utils\ProfileManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Twig\TwigFunction;

#[CoversClass(DatatableExtensions::class)]
class DatatableExtensionsTest extends TestCase
{
    protected function getSut(string $locale): DatatableExtensions
    {
        $repository = $this->createMock(BookmarkRepository::class);

        return new DatatableExtensions($repository, new ProfileManager());
    }

    public function testGetFunctions(): void
    {
        $functions = ['initialize_datatable', 'datatable_column_class'];
        $sut = $this->getSut('de');
        $twigFunctions = $sut->getFunctions();
        self::assertCount(\count($functions), $twigFunctions);
        $i = 0;
        foreach ($twigFunctions as $function) {
            self::assertInstanceOf(TwigFunction::class, $function);
            self::assertEquals($functions[$i++], $function->getName());
        }
    }

    public static function getProfiles(): iterable
    {
        yield 'desktop' => [ProfileManager::PROFILE_DESKTOP];
        yield 'mobile' => [ProfileManager::PROFILE_MOBILE];
    }

    #[DataProvider('getProfiles')]
    public function testMultipleDatatablesOnOnePage(string $profile): void
    {
        $session = new Session(new MockArraySessionStorage());
        (new ProfileManager())->setProfile($session, $profile);

        $sut = $this->getSut('de');
        $user = new User();
        $columns = [
            'date' => ['class' => 'alwaysVisible w-min'],
            'actions' => ['class' => 'actions'],
        ];

        foreach (['absence_requested', 'absence_approved', 'absence_rejected'] as $tableName) {
            $sut->initializeDatatable($user, $session, $tableName, $columns);

            self::assertEquals('alwaysVisible w-min col_date', $sut->getDatatableColumnClass($tableName, 'date'), $tableName);
            self::assertEquals('actions col_actions', $sut->getDatatableColumnClass($tableName, 'actions'), $tableName);
            self::assertEquals('', $sut->getDatatableColumnClass($tableName, 'unknown'), $tableName);
        }
    }
}
