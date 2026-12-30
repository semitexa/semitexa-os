<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Assistant\Domain\Enum\AiArgumentPolicy;
use Semitexa\Assistant\Domain\Enum\AiConfirmationMode;
use Semitexa\Assistant\Domain\Enum\AiExecutionKind;
use Semitexa\Assistant\Domain\Enum\AiRiskLevel;
use Semitexa\Assistant\Domain\Model\SkillEntry;
use Semitexa\Core\Tool\AsApp;
use Semitexa\Os\Application\Service\OsSkillText;

/**
 * Every app in the launcher described itself in English, on a console the person
 * had set to Ukrainian.
 *
 * The text lives in a PHP attribute — evaluated once and read long before anyone
 * knows which locale is being served — so it cannot be translated where it is
 * written. It is not moved either: the English stays as the fallback and the
 * translation is looked up by a key derived from the skill's name.
 */
final class OsSkillTextTest extends TestCase
{
    private function skill(string $name, string $summary): SkillEntry
    {
        return new SkillEntry(
            name: $name,
            sourceCommand: null,
            summary: $summary,
            useWhen: '',
            avoidWhen: '',
            riskLevel: AiRiskLevel::Low,
            confirmation: AiConfirmationMode::Never,
            supportsDryRun: false,
            argumentPolicy: AiArgumentPolicy::None,
            inputs: [],
            channels: ['ui'],
            executionKind: AiExecutionKind::DirectCommand,
            skillClass: null,
            icon: null,
            entry: null,
        );
    }

    #[Test]
    public function a_skill_nobody_translated_reads_exactly_as_it_did(): void
    {
        // The whole bargain: adding this must change nothing for a skill with no
        // catalog entry, in any install, including one with no i18n at all.
        $this->assertSame(
            'Generate a PDF report.',
            OsSkillText::summary($this->skill('my-app:report', 'Generate a PDF report.')),
        );
    }

    #[Test]
    public function the_key_is_derived_so_an_author_has_nothing_to_keep_in_sync(): void
    {
        $key = (new \ReflectionMethod(OsSkillText::class, 'key'))->invoke(null, 'tic-tac-toe', 'summary');

        $this->assertSame('os.skills.tic-tac-toe.summary', $key);
    }

    #[Test]
    public function one_app_cannot_become_two_keys(): void
    {
        $key = new \ReflectionMethod(OsSkillText::class, 'key');

        // 'TicTacToe', 'tic-tac-toe' and 'tic tac toe' are one app, and a
        // launcher entry that translated under one spelling and not another
        // would look like a missing translation rather than a naming slip.
        foreach (['Tic Tac Toe', 'TicTacToe', 'tic_tac_toe', 'TIC-TAC-TOE'] as $spelling) {
            $this->assertSame(
                $key->invoke(null, 'tic-tac-toe', 'summary'),
                $key->invoke(null, $spelling, 'summary'),
                $spelling . ' resolves to a different key',
            );
        }

        // A single word keeps its shape — the boundary split must not chop a
        // name that never had one.
        $this->assertSame('os.skills.content.summary', $key->invoke(null, 'Content', 'summary'));
        $this->assertSame('os.skills.content-list.summary', $key->invoke(null, 'content_list', 'summary'));
    }

    #[Test]
    public function the_os_ships_a_translation_for_every_app_in_its_own_launcher(): void
    {
        // The reference case. If a new OS app arrives without a line here, its
        // tile is the one English sentence on a Ukrainian screen.
        $dir = __DIR__ . '/../../../src/Application/View/locales/';
        $en = json_decode((string) file_get_contents($dir . 'en.json'), true);
        $uk = json_decode((string) file_get_contents($dir . 'uk.json'), true);

        $keys = array_values(array_filter(array_keys($en), static fn(string $k): bool => str_starts_with($k, 'skills.')));
        $this->assertNotSame([], $keys, 'no skill text is translated at all');

        foreach ($keys as $key) {
            $this->assertArrayHasKey($key, $uk, $key . ' is English-only');
            $this->assertNotSame($en[$key], $uk[$key], $key . ' was copied, not translated');
        }
    }

    /** The packs were compared with each other only, and an app that neither named went unseen: Users described itself in English. */
    #[Test]
    public function every_app_of_this_package_has_its_title_and_summary_in_both_languages(): void
    {
        $source = dirname(__DIR__, 3) . '/src';
        $packs = [];
        foreach (['en', 'uk'] as $language) {
            $pack = json_decode((string) file_get_contents("{$source}/Application/View/locales/{$language}.json"), true, 4, JSON_THROW_ON_ERROR);
            self::assertIsArray($pack);
            $packs[$language] = $pack;
        }
        $key = new \ReflectionMethod(OsSkillText::class, 'key');
        $apps = 0;
        foreach (glob("{$source}/Application/Service/*.php") ?: [] as $file) {
            $class = 'Semitexa\\Os\\Application\\Service\\' . basename($file, '.php');
            $declared = class_exists($class) ? ((new \ReflectionClass($class))->getAttributes(AsApp::class)[0] ?? null) : null;
            if ($declared === null) {
                continue;
            }
            $app = $declared->newInstance();
            $apps++;
            foreach ($packs as $language => $pack) {
                foreach (['title', 'summary'] as $text) {
                    $named = $key->invoke(null, $app->name, $text);
                    self::assertIsString($named);
                    $said = $pack[substr($named, strlen('os.'))] ?? null;
                    self::assertIsString($said, "{$app->name} in {$language}: no {$text}");
                    self::assertNotSame('', trim($said), "{$app->name} in {$language}: an empty {$text}");
                }
            }
            self::assertSame($app->summary, $packs['en'][substr((string) $key->invoke(null, $app->name, 'summary'), strlen('os.'))], "{$app->name}: the English of the pack is the one declared");
        }
        self::assertGreaterThan(5, $apps, 'the apps are found');
    }

    /** A list of apps has a name and no skill in its hands; it reads the same words as the launcher. */
    #[Test]
    public function the_summary_by_name_is_the_one_of_the_skill(): void
    {
        self::assertSame(OsSkillText::summary($this->skill('my-app:report', 'Generate a PDF report.')), OsSkillText::summaryOf('my-app:report', 'Generate a PDF report.'));
    }
}
