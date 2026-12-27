<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Service;

/**
 * A run of the updater in the words of the console: the Updates window and the chat tell it alike.
 *
 * @phpstan-import-type Run from UpdatesReport
 */
final class UpdateRunWords
{
    /** @param Run $run */
    public static function outcome(array $run, OsWords $words): string
    {
        $outcome = $words->say('os.updates.outcomes.' . $run['outcome'], english: $run['outcome']);

        return $run['failed_stage'] === null ? $outcome : $words->say('os.updates.at-stage', ['outcome' => $outcome, 'stage' => $run['failed_stage']]);
    }

    /** @param Run $run */
    public static function kind(array $run, OsWords $words): string
    {
        return $words->say('os.updates.kinds.' . $run['kind'], english: $run['kind']);
    }

    /**
     * The journal writes "2026-12-24T08:13:00.000000Z". What cannot be read as a moment is shown as it is written.
     *
     * @param \Closure(\DateTimeImmutable): string $say
     */
    public static function moment(string $at, \Closure $say): string
    {
        $moment = $at === '' ? false : date_create_immutable($at);

        return $moment === false ? $at : $say($moment);
    }
}
