<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Form\EventListener;

use App\Entity\Team;
use App\Entity\User;
use App\Form\EventListener\PreserveHiddenTeamsListener;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormInterface;

/**
 * @internal
 */
#[CoversClass(PreserveHiddenTeamsListener::class)]
class PreserveHiddenTeamsListenerTest extends TestCase
{
    private function createTeam(string $name, ?User $teamlead = null): Team
    {
        $team = new Team($name);

        if (null !== $teamlead) {
            $team->addTeamlead($teamlead);
        }

        return $team;
    }

    private function createEvent(mixed $data): FormEvent
    {
        return new FormEvent($this->createMock(FormInterface::class), $data);
    }

    public function testHiddenTeamIsKeptWhenSaving(): void
    {
        $editor = new User();
        $visible = $this->createTeam('Web Delivery', $editor);
        $hidden = $this->createTeam('Field Research');

        $listener = new PreserveHiddenTeamsListener($editor);
        $listener->collectHiddenTeams($this->createEvent(new ArrayCollection([$visible, $hidden])));

        $submitted = new ArrayCollection([$visible]);
        $listener->restoreHiddenTeams($this->createEvent($submitted));

        self::assertTrue($submitted->contains($visible));
        self::assertTrue($submitted->contains($hidden));
    }

    public function testVisibleTeamCanStillBeRemoved(): void
    {
        $editor = new User();
        $visible = $this->createTeam('Web Delivery', $editor);
        $hidden = $this->createTeam('Field Research');

        $listener = new PreserveHiddenTeamsListener($editor);
        $listener->collectHiddenTeams($this->createEvent(new ArrayCollection([$visible, $hidden])));

        $submitted = new ArrayCollection();
        $listener->restoreHiddenTeams($this->createEvent($submitted));

        self::assertFalse($submitted->contains($visible));
        self::assertTrue($submitted->contains($hidden));
    }

    public function testMemberTeamIsVisibleWhenOnlyMembershipsAreRequested(): void
    {
        $editor = new User();
        $memberTeam = $this->createTeam('Web Delivery');
        $editor->addTeam($memberTeam);

        $listener = new PreserveHiddenTeamsListener($editor, false);
        $listener->collectHiddenTeams($this->createEvent(new ArrayCollection([$memberTeam])));

        $submitted = new ArrayCollection();
        $listener->restoreHiddenTeams($this->createEvent($submitted));

        self::assertFalse($submitted->contains($memberTeam));
    }

    public function testMemberTeamIsHiddenWhenOnlyTeamleadsAreRequested(): void
    {
        $editor = new User();
        $memberTeam = $this->createTeam('Web Delivery');
        $editor->addTeam($memberTeam);

        $listener = new PreserveHiddenTeamsListener($editor);
        $listener->collectHiddenTeams($this->createEvent(new ArrayCollection([$memberTeam])));

        $submitted = new ArrayCollection();
        $listener->restoreHiddenTeams($this->createEvent($submitted));

        self::assertTrue($submitted->contains($memberTeam));
    }

    public function testHiddenTeamIsKeptForArrayData(): void
    {
        $editor = new User();
        $visible = $this->createTeam('Web Delivery', $editor);
        $hidden = $this->createTeam('Field Research');

        $listener = new PreserveHiddenTeamsListener($editor);
        $listener->collectHiddenTeams($this->createEvent([$visible, $hidden]));

        $event = $this->createEvent([$visible]);
        $listener->restoreHiddenTeams($event);

        $teams = $event->getData();
        self::assertIsArray($teams);
        self::assertContains($visible, $teams);
        self::assertContains($hidden, $teams);
    }
}
