<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Twig\Runtime;

use App\Entity\User;
use App\Repository\BookmarkRepository;
use App\Twig\Runtime\DatatableExtensions;
use App\Utils\ProfileManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[CoversClass(DatatableExtensions::class)]
class DatatableExtensionsTest extends TestCase
{
    protected function getSut(?string $profile = null): DatatableExtensions
    {
        $repository = $this->createMock(BookmarkRepository::class);

        $session = new Session(new MockArraySessionStorage());

        $request = new Request();
        $request->setSession($session);

        $pm = new ProfileManager();
        if ($profile !== null) {
            $pm->setProfile($session, $profile);
        }

        return new DatatableExtensions($repository, $pm, new RequestStack([$request]));
    }

    public function testGetFunctions(): void
    {
        $functions = ['initializeDatatable', 'getDatatableColumnClass'];
        $sut = $this->getSut();
        foreach ($functions as $function) {
            self::assertTrue(method_exists($sut, $function), 'Failed finding method: ' . $function);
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
        $sut = $this->getSut($profile);
        $user = new User();
        $columns = [
            'date' => ['class' => 'alwaysVisible w-min'],
            'actions' => ['class' => 'actions'],
        ];

        foreach (['absence_requested', 'absence_approved', 'absence_rejected'] as $tableName) {
            $sut->initializeDatatable($user, $tableName, $columns);

            self::assertEquals('alwaysVisible w-min col_date', $sut->getDatatableColumnClass($tableName, 'date'), $tableName);
            self::assertEquals('actions col_actions', $sut->getDatatableColumnClass($tableName, 'actions'), $tableName);
            self::assertEquals('', $sut->getDatatableColumnClass($tableName, 'unknown'), $tableName);
        }
    }
}
