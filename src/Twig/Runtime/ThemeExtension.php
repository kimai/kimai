<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Twig\Runtime;

use App\Configuration\SystemConfiguration;
use App\Constants;
use App\Entity\User;
use App\Event\PageActionsEvent;
use App\Event\ThemeEvent;
use App\Utils\Color;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use Twig\Extension\RuntimeExtensionInterface;

final class ThemeExtension implements RuntimeExtensionInterface
{
    public function __construct(
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly TranslatorInterface $translator,
        private readonly SystemConfiguration $configuration,
        private readonly Security $security
    )
    {
    }

    /**
     * TODO 3.0 return string, remove Environment
     * @param array<string, mixed> $payload
     */
    public function trigger(Environment $environment, string $eventName, array $payload = []): ThemeEvent
    {
        /** @var User $user */
        $user = $this->security->getUser();
        $themeEvent = new ThemeEvent($user, $payload);
        $this->eventDispatcher->dispatch($themeEvent, $eventName);

        return $themeEvent;
    }

    /**
     * @param class-string $eventName
     */
    public function themeEvent(string $eventName): string
    {
        if (!class_exists($eventName)) {
            throw new \Exception('Unknown Theme Event triggered');
        }

        $themeEvent = new $eventName();
        if (!$themeEvent instanceof \Stringable) {
            throw new \Exception('Theme Event needs to be Stringable');
        }

        $this->eventDispatcher->dispatch($themeEvent);

        return (string) $themeEvent;
    }

    public function actions(User $user, string $action, string $view, array $payload = []): ThemeEvent
    {
        $themeEvent = new PageActionsEvent($user, $payload, $action, $view);
        $this->eventDispatcher->dispatch($themeEvent, $themeEvent->getEventName());

        return $themeEvent;
    }

    /**
     * @return array<string>
     */
    public function getJavascriptTranslations(): array
    {
        $translations = [
            'confirm' => ['confirm', 'messages'],
            'cancel' => ['cancel', 'messages'],
            'close' => ['action.close', 'messages'],
            'timesheet.start.success' => ['timesheet.start.success', 'flashmessages'],
            'timesheet.start.error' => ['timesheet.start.error', 'flashmessages'],
            'timesheet.stop.success' => ['timesheet.stop.success', 'flashmessages'],
            'timesheet.stop.error' => ['timesheet.stop.error', 'flashmessages'],
            'action.update.success' => ['action.update.success', 'flashmessages'],
            'action.update.error' => ['action.update.error', 'flashmessages'],
            'action.delete.success' => ['action.delete.success', 'flashmessages'],
            'action.delete.error' => ['action.delete.error', 'flashmessages'],
            'confirm.delete' => ['confirm.delete', 'messages'],
            'delete' => ['delete', 'messages'],
            'login.required' => ['login_required', 'messages'],
            'modal.dirty' => ['modal.dirty', 'messages'],
            'select.search.notfound' => ['search.no_results', 'messages'],
            'select.search.create' => ['select.add_new', 'messages'],
        ];

        return array_map(function ($translation) {
            return $this->translator->trans($translation[0], [], $translation[1]);
        }, $translations);
    }

    public function getProgressbarClass(float $percent, ?bool $reverseColors = false): string
    {
        $colors = ['xl' => 'bg-red', 'l' => 'bg-warning', 'm' => 'bg-green', 's' => 'bg-green', 'e' => ''];
        if (true === $reverseColors) {
            $colors = ['s' => 'bg-red', 'm' => 'bg-warning', 'l' => 'bg-green', 'xl' => 'bg-green', 'e' => ''];
        }

        if ($percent > 90) {
            $class = $colors['xl'];
        } elseif ($percent > 70) {
            $class = $colors['l'];
        } elseif ($percent > 50) {
            $class = $colors['m'];
        } elseif ($percent > 30) {
            $class = $colors['s'];
        } else {
            $class = $colors['e'];
        }

        return $class;
    }

    public function generateTitle(): string
    {
        return Constants::SOFTWARE;
    }

    public function colorize(?string $color, ?string $identifier = null): string
    {
        if ($color !== null) {
            return $color;
        }

        return (new Color())->getRandom($identifier);
    }

    /**
     * @return list<\DateTimeImmutable>
     */
    public function getTimePresets(string $timezone): array
    {
        $intervalMinutes = $this->configuration->getTimesheetIncrementMinutes();

        if ($intervalMinutes < 5) {
            return [];
        }

        $maxMinutes = 24 * 60 - $intervalMinutes;

        $date = new \DateTimeImmutable('now', new \DateTimeZone($timezone));
        $date = $date->setTime(0, 0, 0);

        $presets = [$date];

        for ($minutes = $intervalMinutes; $minutes <= $maxMinutes; $minutes += $intervalMinutes) {
            $date = $date->modify('+' . $intervalMinutes . ' minutes');
            if ($date === false) {
                break;
            }

            $presets[] = $date;
        }

        return $presets;
    }
}
