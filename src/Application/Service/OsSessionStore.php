<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

use Semitexa\Core\Attribute\AsService;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Os\Domain\Enum\IntentDecision;
use Semitexa\Os\Domain\Model\IntentOutcome;
use Semitexa\Platform\Settings\Application\Service\SettingsStore;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;

/**
 * Durable, OS-owned session log — the substrate for the Awakening "State
 * Snapshot" (concept §2). A small ring buffer of recent meaningful actions
 * persisted in the DB-backed settings store (module 'os', key 'session', like
 * {@see SkinStore}/{@see OsPreferences}), one per account, so "continue where
 * you were" survives restarts AND stays coherent across Swoole workers. No semitexa-dev trace
 * dependency (that store is agent epic/task traces, not the OS session).
 */
#[AsService]
final class OsSessionStore
{
    private const MAX_EVENTS = 50;
    private const MODULE = 'os';
    private const KEY = 'session';

    #[InjectAsReadonly]
    protected SettingsStoreInterface $settings;

    /**
     * Record a terminal, meaningful outcome (a skill did its work or the assistant
     * answered). Best-effort — never let session logging break the loop.
     */
    public function record(IntentOutcome $outcome): void
    {
        if (!in_array($outcome->decision, [IntentDecision::Executed, IntentDecision::Answer, IntentDecision::OpenDialog], true)) {
            return;
        }
        // A skill that failed did nothing to come back to: kept here, it was the last thing the person had done
        // and a habit offered to them again (CodeRabbit, os#85). The chat says how it failed.
        if ($outcome->decision === IntentDecision::Executed && ($outcome->exitCode ?? 0) !== 0) {
            return;
        }

        $event = [
            'at' => gmdate('c'),
            'intent' => $outcome->intent,
            'decision' => $outcome->decision->value,
            'skill' => $outcome->skill,
            'pipeline' => array_values(array_map(
                static fn (array $s): string => (string) ($s['skill'] ?? ''),
                $outcome->pipeline,
            )),
            'exit_code' => $outcome->exitCode,
        ];

        try {
            $events = $this->own();
            $events[] = $event;
            if (count($events) > self::MAX_EVENTS) {
                $events = array_slice($events, -self::MAX_EVENTS);
            }
            $this->write($events);
        } catch (\Throwable) {
            // best-effort persistence
        }
    }

    /**
     * The State Snapshot the Awakening screen restores.
     *
     * @return array{count: int, last_at: ?string, last_intent: ?string, last_skill: ?string, recent: list<array{intent: string, skill: ?string, decision: string}>}
     */
    public function snapshot(): array
    {
        $events = $this->read();
        $count = count($events);
        $last = $count > 0 ? $events[$count - 1] : null;

        $lastSkill = null;
        for ($i = $count - 1; $i >= 0; $i--) {
            if (($events[$i]['decision'] ?? '') === 'executed') {
                $lastSkill = $events[$i]['skill'] ?? ($events[$i]['pipeline'][0] ?? null);
                break;
            }
        }

        $recent = array_map(
            static fn (array $e): array => [
                'intent' => (string) ($e['intent'] ?? ''),
                'skill' => $e['skill'] ?? null,
                'decision' => (string) ($e['decision'] ?? ''),
            ],
            array_slice($events, -5),
        );

        return [
            'count' => $count,
            'last_at' => $last['at'] ?? null,
            'last_intent' => $last['intent'] ?? null,
            'last_skill' => $lastSkill,
            'recent' => array_values($recent),
        ];
    }

    /**
     * The full recorded event log (oldest → newest), for consumers that need
     * more than the {@see self::snapshot()} summary — e.g. the
     * {@see SuggestionEngine} mining the user's own past intents.
     *
     * @return list<array<string, mixed>>
     */
    public function events(): array
    {
        return $this->read();
    }

    /**
     * This person's history: their own log once they have one. Until then a
     * site manager is shown the site's log from before it was per person,
     * read here under the current role and never copied into their own log
     * (an owner later made an editor no longer sees it; CodeRabbit, os#51).
     * Never the two merged: the snapshot says "your last visit" and the
     * suggestions "you asked this before", so a site entry beside the
     * person's own would be passed off as theirs (CodeRabbit, os#52).
     *
     * @return list<array<string, mixed>>
     */
    private function read(): array
    {
        $own = $this->own();
        if ($own !== [] || OsPersonalSetting::account() === null || !OsPersonalSetting::managesTheSite()) {
            return $own;
        }

        return self::decode($this->settings()->get(self::MODULE, self::KEY));
    }

    /**
     * Each person's own log: what they asked is not a colleague's to see or to
     * be suggested. With no account (the desktop) it is the site's log.
     *
     * @return list<array<string, mixed>>
     */
    private function own(): array
    {
        return self::decode(OsPersonalSetting::read($this->settings(), self::MODULE, self::KEY, sharedDefault: false));
    }

    /** @return list<array<string, mixed>> */
    private static function decode(mixed $raw): array
    {
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !is_array($data['events'] ?? null)) {
            return [];
        }

        $events = [];
        foreach ($data['events'] as $event) {
            if (is_array($event)) {
                /** @var array<string, mixed> $event */
                $events[] = $event;
            }
        }

        return $events;
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    private function write(array $events): void
    {
        OsPersonalSetting::write($this->settings(), self::MODULE, self::KEY, (string) json_encode(
            ['events' => $events],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ));
    }

    private function settings(): SettingsStoreInterface
    {
        if (!isset($this->settings)) {
            $this->settings = new SettingsStore();
        }

        return $this->settings;
    }
}
