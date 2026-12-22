<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\PlatformUi\Domain\Contract\CalendarEventRepositoryInterface;
use Semitexa\Core\Tool\AsTool;
use Semitexa\Core\Tool\PartOfApp;
use Semitexa\Core\Tool\ToolConfirmation;
use Semitexa\Core\Tool\ToolInterface;
use Semitexa\Core\Tool\ToolCall;
use Semitexa\Core\Tool\ToolResult;

/**
 * Gives the OS planner calendar awareness: reads events from the platform
 * calendar store for a requested window and returns a concise text summary, so
 * intents like "what's on my schedule tomorrow?" or "am I free Friday?"
 * resolve. Read-only; the Calendar UI-skill is for opening/editing.
 */
#[PartOfApp(CalendarSkill::class)]
#[AsTool(
    name: 'calendar-lookup',
    summary: "Report what's on the user's calendar for a day or range.",
    useWhen: 'The user asks what is on their schedule/calendar, whether they are free, or about upcoming events (e.g. "what\'s on my schedule tomorrow?", "am I free Friday?", "what\'s coming up?"). Put the day/range in the `when` argument (e.g. "today", "tomorrow", "this week", "2026-07-15").',
    avoidWhen: 'The user wants to open the calendar UI or add an event — use the Calendar skill for that.',
    destructive: false,
    confirmation: ToolConfirmation::Never,
    exposeArguments: ['when'],
    argumentHints: [
        'when' => 'Day or range: "today", "tomorrow", "this week", or "YYYY-MM-DD".',
    ],
    surfaces: ['web'],
)]
final class CalendarQuerySkill implements ToolInterface
{
    /**
     * The container's, which reads the site the request is for: built with
     * `new`, it had no tenant context and every site's events went to the
     * default site's calendar.
     */
    #[InjectAsReadonly]
    protected CalendarEventRepositoryInterface $events;

    public function call(array $arguments, ToolCall $call): ToolResult
    {
        return ToolResult::text($this->invoke($arguments));
    }

    /** @param array<string, mixed> $arguments */
    public function invoke(array $arguments): string
    {
        $when = strtolower(trim((string) ($arguments['when'] ?? '')));

        // Events are stored as UTC instants; the user thinks in local wall-clock,
        // so resolve the window in the OS timezone and display times in it too.
        $tz = (new OsPreferences())->timezone();
        [$from, $to, $label] = $this->resolveWindow($when, $tz);

        $utc = new \DateTimeZone('UTC');
        $events = $this->events->findInRange($from->setTimezone($utc), $to->setTimezone($utc), OsCalendarOwner::current());

        if ($events === []) {
            return 'Nothing on your calendar ' . $label . '.';
        }

        $lines = [];
        foreach ($events as $e) {
            $start = $e->getStartsAt()->setTimezone($tz);
            $time = $e->isAllDay() ? 'all day' : $start->format('H:i');
            $location = $e->getLocation();
            $where = $location !== null && $location !== '' ? ' (' . $location . ')' : '';
            $lines[] = '• ' . $start->format('D M j') . ', ' . $time . ' — ' . $e->getTitle() . $where;
        }

        $count = count($events);

        return 'You have ' . $count . ' event' . ($count === 1 ? '' : 's') . ' ' . $label . ":\n" . implode("\n", $lines);
    }

    /**
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable, 2: string}
     */
    private function resolveWindow(string $when, \DateTimeZone $tz): array
    {
        $startOfToday = new \DateTimeImmutable('today 00:00:00', $tz);
        $endOf = static fn (\DateTimeImmutable $d): \DateTimeImmutable => $d->setTime(23, 59, 59);

        if ($when === '' || $when === 'today') {
            return [$startOfToday, $endOf($startOfToday), 'today'];
        }
        if ($when === 'tomorrow') {
            $d = $startOfToday->modify('+1 day');

            return [$d, $endOf($d), 'tomorrow'];
        }
        if ($when === 'this week' || $when === 'week' || $when === 'upcoming' || $when === 'next 7 days') {
            return [$startOfToday, $endOf($startOfToday->modify('+6 days')), 'in the next 7 days'];
        }

        // A concrete day the planner passed ("2026-07-15", "friday", "next monday").
        try {
            $d = (new \DateTimeImmutable($when, $tz))->setTime(0, 0);

            return [$d, $endOf($d), 'on ' . $d->format('D M j')];
        } catch (\Throwable) {
            return [$startOfToday, $endOf($startOfToday->modify('+6 days')), 'in the next 7 days'];
        }
    }
}
