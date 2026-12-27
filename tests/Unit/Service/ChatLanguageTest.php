<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Locale\Context\LocaleContextStore;
use Semitexa\Os\Application\Handler\PayloadHandler\WeaveAttachHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\WeaveGraphHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\WeaveNodeSaveHandler;
use Semitexa\Os\Application\Payload\Request\WeaveAttachPayload;
use Semitexa\Os\Application\Payload\Request\WeaveGraphPayload;
use Semitexa\Os\Application\Payload\Request\WeaveNodeSavePayload;
use Semitexa\Os\Application\Service\AddInputLayoutSkill;
use Semitexa\Os\Application\Service\CalendarCreateSkill;
use Semitexa\Os\Application\Service\CalendarQuerySkill;
use Semitexa\Os\Application\Service\InputLayoutStore;
use Semitexa\Os\Application\Service\OsGraph;
use Semitexa\Os\Application\Service\OsPreferences;
use Semitexa\Os\Application\Service\OsSessionStore;
use Semitexa\Os\Application\Service\OsStatusSkill;
use Semitexa\Os\Application\Service\OsUpdatesSkill;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Os\Application\Service\RemoveInputLayoutSkill;
use Semitexa\Os\Application\Service\RenameAssistantSkill;
use Semitexa\Os\Application\Service\SetChillAppSkill;
use Semitexa\Os\Application\Service\SetLayoutHotkeySkill;
use Semitexa\Os\Application\Service\SetUserNameSkill;
use Semitexa\Os\Application\Service\SuggestionEngine;
use Semitexa\Os\Application\Service\WeaveAttachSkill;
use Semitexa\Os\Application\Service\WeaveRememberSkill;
use Semitexa\Os\Tests\Fixtures\HasAnOsChat;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\PlatformUi\Domain\Contract\CalendarEventRepositoryInterface;
use Semitexa\PlatformUi\Domain\Model\CalendarEvent;
use Semitexa\Ssr\Application\Service\I18n\Translator;
use Semitexa\Weave\Domain\Contract\GraphStoreInterface;
use Semitexa\Weave\Domain\Enum\NodeKind;
use Semitexa\Weave\Domain\Model\Edge;
use Semitexa\Weave\Domain\Model\Node;

/** The chat is the first screen of a console, and spoke half of another language: its suggestions and its skills' answers. */
final class ChatLanguageTest extends TestCase
{
    use HasAnOsChat;

    /** @var array<string, mixed> the translator is one for the process: what others registered goes back */
    private array $translatorBefore = [];

    /** @var array{string, string, array<string>} */
    private array $localesBefore = ['', '', []];

    /** @var \ArrayObject<string, mixed> what the settings hold */
    private \ArrayObject $kept;

    protected function setUp(): void
    {
        $this->translatorBefore = (new \ReflectionClass(Translator::class))->getStaticProperties();
        $this->localesBefore = [LocaleContextStore::getLocale(), LocaleContextStore::getFallbackLocale(), LocaleContextStore::getSupportedLocales()];
        Translator::setPackageLocaleDirs([]);
        Translator::reset();
        foreach (['en', 'uk'] as $language) {
            $pack = json_decode((string) file_get_contents(dirname(__DIR__, 3) . "/src/Application/View/locales/{$language}.json"), true, 8, JSON_THROW_ON_ERROR);
            self::assertIsArray($pack);
            /** @var array<string, string> $pack */
            Translator::getCatalog()->addMessages($language, 'os', $pack);
        }
        LocaleContextStore::setFallbackLocale('en');
        LocaleContextStore::setSupportedLocales(['en', 'uk']);
        LocaleContextStore::setLocale('uk');
        $this->kept = new \ArrayObject();
    }

    protected function tearDown(): void
    {
        Translator::reset();
        foreach ($this->translatorBefore as $property => $value) {
            (new \ReflectionProperty(Translator::class, $property))->setValue(null, $value);
        }
        LocaleContextStore::setLocale($this->localesBefore[0]);
        LocaleContextStore::setFallbackLocale($this->localesBefore[1]);
        LocaleContextStore::setSupportedLocales($this->localesBefore[2]);
    }

    /** At every hour of a working day and of a weekend: a pressed one is sent as the person's words. */
    #[Test]
    public function every_suggestion_asks_the_same_in_both_languages(): void
    {
        $pack = [];
        foreach (['en', 'uk'] as $language) {
            $texts = json_decode((string) file_get_contents(dirname(__DIR__, 3) . "/src/Application/View/locales/{$language}.json"), true, 8, JSON_THROW_ON_ERROR);
            self::assertIsArray($texts);
            $pack[$language] = array_filter($texts, static fn (string $key): bool => str_starts_with($key, 'suggestions.'), ARRAY_FILTER_USE_KEY);
        }
        $said = ['en' => [], 'uk' => []];
        foreach ([[], [['intent' => '42', 'skill' => null]]] as $before) { // with one thing asked before, all that fits the hour is shown
            $this->askedBefore($before);
            foreach (range(0, 47) as $hour) {
                foreach (['en', 'uk'] as $language) {
                    LocaleContextStore::setLocale($language);
                    $list = $this->engine()->suggest($hour % 24, $hour > 23, 6);
                    self::assertGreaterThanOrEqual(3, count($list), "{$hour} {$language}");
                    foreach ($list as $one) {
                        if ($one['source'] === 'history') {
                            continue;
                        }
                        $said[$language][] = [
                            array_search($one['text'], array_filter($pack[$language], static fn (string $key): bool => str_starts_with($key, 'suggestions.ask.'), ARRAY_FILTER_USE_KEY), true),
                            array_search($one['hint'], array_filter($pack[$language], static fn (string $key): bool => str_starts_with($key, 'suggestions.why.'), ARRAY_FILTER_USE_KEY), true),
                        ];
                    }
                }
            }
        }

        self::assertSame($said['en'], $said['uk'], 'the same ones, whatever the language');
        self::assertSame([], array_filter(array_merge(...$said['uk']), static fn (mixed $key): bool => $key === false), 'and each has its text in the pack');
        $asked = array_values(array_unique(array_column($said['uk'], 0)));
        self::assertEqualsCanonicalizing(array_values(array_filter(array_keys($pack['uk']), static fn (string $key): bool => str_starts_with($key, 'suggestions.ask.'))), $asked, 'no text that nothing says');
        self::assertSame([], preg_grep('/[a-z]/i', array_map(static fn (mixed $text): string => is_string($text) ? str_replace('{{app}}', '', $text) : 'no text', $pack['uk'])));
    }

    #[Test]
    public function what_a_person_asked_before_comes_back_as_it_was_said(): void
    {
        $this->askedBefore([
            ['intent' => 'open my notes', 'skill' => 'Notes'],
            ['intent' => 'open my notes', 'skill' => 'Notes'],
            ['intent' => 'Що нового?', 'skill' => null],
        ]);

        self::assertSame([
            ['text' => 'open my notes', 'hint' => 'ви часто відкриваєте: Нотатки', 'source' => 'history'],
            ['text' => 'Що нового?', 'hint' => 'ви вже просили про це', 'source' => 'history'],
        ], array_slice($this->engine()->suggest(9, false), 0, 2));
    }

    /**
     * @param class-string $skill
     * @param array<string, mixed> $arguments
     */
    #[Test]
    #[DataProvider('answers')]
    public function a_skill_answers_in_the_language_of_the_console(string $skill, array $arguments, string $answer): void
    {
        $reflection = new \ReflectionClass($skill);
        $built = $reflection->newInstance();
        foreach (['store' => InputLayoutStore::class, 'prefs' => OsPreferences::class] as $property => $service) {
            if ($reflection->hasProperty($property)) {
                $kept = new $service();
                (new \ReflectionProperty($kept, 'settings'))->setValue($kept, $this->settings());
                $reflection->getProperty($property)->setValue($built, $kept);
            }
        }

        self::assertTrue(method_exists($built, 'invoke'));
        self::assertSame($answer, $built->invoke($arguments));
    }

    /** @return iterable<string, array{class-string, array<string, mixed>, string}> */
    public static function answers(): iterable
    {
        yield 'a name' => [SetUserNameSkill::class, ['name' => 'Olena'], 'Приємно познайомитися! Звертатимуся так: Olena.'];
        yield 'a name of the assistant' => [RenameAssistantSkill::class, ['name' => 'Jarvis'], 'Готово, тепер мене звуть Jarvis.'];
        yield 'a name not given' => [SetUserNameSkill::class, [], 'Як до вас звертатися?'];
        yield 'a name of the assistant not given' => [RenameAssistantSkill::class, [], 'Нове ім’я не розпізнано. Як мене називати?'];
        yield 'which button' => [SetChillAppSkill::class, ['activity' => 'сон'], 'Що змінити: музику, відео чи гру?'];
        yield 'an app nobody has' => [SetChillAppSkill::class, ['activity' => 'music', 'app' => 'zzz'], 'Застосунку «zzz» тут немає. Натисніть кнопку й скажіть, що вам до вподоби: закріпиться те, що ви виберете.'];
        yield 'an app of the console' => [SetChillAppSkill::class, ['activity' => 'гра', 'app' => 'calendar'], 'Готово, кнопка «гра» тепер відкриває: Календар.'];
        yield 'an app forgotten' => [SetChillAppSkill::class, ['activity' => 'video', 'app' => ''], 'Готово, кнопка «відео» більше не має закріпленого застосунку. Натисніть її або просто попросіть, і будуть варіанти; закріпиться те, що ви виберете.'];
        yield 'which layout' => [AddInputLayoutSkill::class, [], 'Яку розкладку додати? Є такі: English (en), Українська (uk), Deutsch (de), Français (fr), Español (es), Polski (pl).'];
        yield 'a layout nobody has' => [AddInputLayoutSkill::class, ['language' => 'Klingon'], 'Розкладки «Klingon» ще немає. Є такі: English (en), Українська (uk), Deutsch (de), Français (fr), Español (es), Polski (pl).'];
        yield 'a layout added' => [AddInputLayoutSkill::class, ['language' => 'німецька'], 'Готово, розкладку «Deutsch» додано. Перемикайте її клавішами Alt+Shift або вгорі на панелі.'];
        yield 'a layout that is there' => [AddInputLayoutSkill::class, ['language' => 'english'], 'Розкладку «English» вже ввімкнено. Перемикайте її клавішами Alt+Shift або вгорі на панелі.'];
        yield 'which layout to remove' => [RemoveInputLayoutSkill::class, [], 'Яку розкладку прибрати? Зараз увімкнено: English.'];
        yield 'a layout that is not on' => [RemoveInputLayoutSkill::class, ['language' => 'german'], 'Цю розкладку не ввімкнено. Зараз увімкнено: English.'];
        yield 'the layout to fall back to' => [RemoveInputLayoutSkill::class, ['language' => 'english'], 'Розкладка «English» лишається: на неї клавіатура повертається завжди.'];
        yield 'which keys' => [SetLayoutHotkeySkill::class, [], 'Якою комбінацією клавіш перемикати? Наприклад, Alt+Shift, Ctrl+Space, Win+Space або CapsLock разом із Ctrl, Alt чи Shift.'];
        yield 'no keys' => [SetLayoutHotkeySkill::class, ['combo' => 'as you like'], '«as you like» не схоже на комбінацію клавіш. Потрібні Ctrl, Alt, Shift чи Win і, за бажання, Space, ` або CapsLock: наприклад, Ctrl+Space чи Alt+Shift.'];
        yield 'keys' => [SetLayoutHotkeySkill::class, ['combo' => 'ctrl пробіл'], 'Готово, розкладки тепер перемикаються так: Ctrl+Space.'];
        yield 'which folder' => [WeaveAttachSkill::class, [], 'Яку теку приєднати?'];
        yield 'a folder' => [WeaveAttachSkill::class, ['folder' => 'Photos'], 'Шукаю теку «Photos» серед ваших файлів…'];
        yield 'an event with no name' => [CalendarCreateSkill::class, [], 'Як назвати подію?'];
        yield 'an event with no time' => [CalendarCreateSkill::class, ['title' => 'Demo'], 'Коли поставити «Demo»? Наприклад, «завтра о 15:00» або «у п’ятницю о 10:00».'];
    }

    #[Test]
    public function a_layout_is_removed_in_the_language_of_the_console(): void
    {
        $store = $this->createWithDependencies(InputLayoutStore::class, ['settings' => $this->settings()]);
        $store->add('de');
        $skill = new RemoveInputLayoutSkill();
        (new \ReflectionProperty($skill, 'store'))->setValue($skill, $store);

        self::assertSame('Готово, розкладку «Deutsch» прибрано.', $skill->invoke(['language' => 'german']));
    }

    /** What is quoted stays as it was written: a title, a place. */
    #[Test]
    public function the_calendar_speaks_the_language_of_the_console(): void
    {
        $day = new \DateTimeImmutable('2026-12-26', $this->preferences()->timezone());
        $utc = new \DateTimeZone('UTC');
        $event = static fn (string $title, \DateTimeImmutable $at, bool $allDay = false, ?string $place = null): CalendarEvent => new CalendarEvent(
            id: $title, tenantId: null, userId: null, title: $title, startsAt: $at->setTimezone($utc), endsAt: $at->setTimezone($utc), allDay: $allDay, location: $place, notes: null, color: 'blue', createdAt: $at, updatedAt: $at,
        );
        $one = [$event('Demo day', $day->setTime(10, 30), place: 'Room 5')];
        $two = [...$one, $event('Holiday', $day, allDay: true)];

        self::assertSame('На сьогодні в календарі нічого немає.', $this->calendar([])->invoke([]));
        self::assertSame('На завтра в календарі нічого немає.', $this->calendar([])->invoke(['when' => 'tomorrow']));
        self::assertSame('На найближчі 7 днів в календарі нічого немає.', $this->calendar([])->invoke(['when' => 'this week']));
        self::assertSame("На 26 грудня в календарі 1 подія:\n• сб, 26 груд., 10:30 — Demo day (Room 5)", $this->calendar($one)->invoke(['when' => '2026-12-26']));
        self::assertSame("На 26 грудня в календарі подій: 2.\n• сб, 26 груд., 10:30 — Demo day (Room 5)\n• сб, 26 груд., увесь день — Holiday", $this->calendar($two)->invoke(['when' => '2026-12-26']));

        $create = new CalendarCreateSkill();
        (new \ReflectionProperty($create, 'prefs'))->setValue($create, $this->preferences());
        (new \ReflectionProperty($create, 'events'))->setValue($create, $this->createStub(CalendarEventRepositoryInterface::class));
        self::assertSame('Додано до календаря: «Demo day», сб, 26 груд., 23:30.', $create->invoke(['title' => 'Demo day', 'when' => '2026-12-26 23:30']));

        LocaleContextStore::setLocale('en');
        self::assertSame("You have 1 event on 26 December:\n• Sat, 26 Dec, 10:30 — Demo day (Room 5)", $this->calendar($one)->invoke(['when' => '2026-12-26']));
        self::assertSame('Added "Demo day" to your calendar for Sat, 26 Dec.', $create->invoke(['title' => 'Demo day', 'when' => '2026-12-26', 'all_day' => 'yes']));
    }

    #[Test]
    public function what_runs_here_is_told_in_the_language_of_the_console(): void
    {
        self::assertMatchesRegularExpression('/^Semitexa OS працює\.\nНавичок для вас: 0, з них на цьому екрані: 0\.\nЧас на сервері: \d+ [а-яіїєґ]+\.? 20\d\d( р\.)?, \d\d:\d\d UTC\.$/uD', new OsStatusSkill()->invoke([]));

        $run = ['id' => 'r1', 'started_at' => '2026-12-24T08:13:00.000000Z', 'kind' => 'auto-deploy', 'actor' => null, 'outcome' => 'failed', 'failed_stage' => 'migrate', 'deltas' => 1, 'patches' => 0, 'duration_ms' => 1200];
        self::assertSame([
            'Засіб оновлення: semitexa/update 2026.12.24.0813.',
            'Встановлено з кількох випусків: 2026.12.17, 2026.12.24 (пакетів: 31).',
            'Останній запуск: ' . OsWords::ofConsole()->when(new \DateTimeImmutable('2026-12-24T08:13:00Z')) . ' — не вдалося, етап migrate (автооновлення).',
            '', 'Нещодавні зміни:', '  semitexa/core  2026.12.17.0101 → 2026.12.24.0813',
            '', 'Що нового:', '  semitexa/core 2026.12.24.0813', '    Faster start.',
            '', 'Докладніше: скажіть «відкрий оновлення», і відкриється вікно.',
        ], explode("\n", OsUpdatesSkill::text([
            'updater_version' => '2026.12.24.0813', 'packages' => 31, 'release_dates' => ['2026.12.17', '2026.12.24'], 'last_run' => $run, 'runs' => [$run],
            'changes' => [['at' => $run['started_at'], 'package' => 'semitexa/core', 'from' => '2026.12.17.0101', 'to' => '2026.12.24.0813', 'outcome' => 'failed']],
            'notes' => [['package' => 'semitexa/core', 'version' => '2026.12.24.0813', 'date' => null, 'body' => 'Faster start.']],
        ])));
    }

    /** The graph keeps "You" for somebody who gave no name; what they called themselves, or a thing, is never translated. */
    #[Test]
    public function the_graph_calls_a_person_without_a_name_by_the_word_of_the_console(): void
    {
        $labels = function (string $name, string $focus = ''): array {
            $self = new Node('n-self', NodeKind::Person, $name, ['is_self' => true]);
            $other = new Node('n-other', NodeKind::Person, 'You');
            $handler = $this->createWithDependencies(WeaveGraphHandler::class, ['graph' => $this->graph([$self, $other]), 'osGraph' => $this->world([$self, $other])]);
            $payload = new WeaveGraphPayload();
            $payload->setFocus($focus);
            $told = json_decode((string) $handler->handle($payload, new ResourceResponse())->getContent(), true, 16, JSON_THROW_ON_ERROR);
            self::assertIsArray($told);

            return [array_column(is_array($told['nodes']) ? $told['nodes'] : [], 'label', 'id'), is_array($told['focus']) ? $told['focus']['label'] : null];
        };

        self::assertSame([['n-self' => 'Ви', 'n-other' => 'You'], null], $labels('You'));
        self::assertSame([['n-self' => 'Ви', 'n-other' => 'You'], 'Ви'], $labels('You', 'n-self'));
        self::assertSame([['n-self' => 'Yulia', 'n-other' => 'You'], 'Yulia'], $labels('Yulia', 'n-self'));
        LocaleContextStore::setLocale('en');
        self::assertSame([['n-self' => 'You', 'n-other' => 'You'], null], $labels('You'));
    }

    /** The form of a person's own node is sent whole, their name with it: the word for no name is still no name. */
    #[Test]
    public function the_word_for_a_person_without_a_name_does_not_become_their_name(): void
    {
        $save = function (string $id, string $title): array {
            $this->kept->exchangeArray([]);
            $handler = $this->createWithDependencies(WeaveNodeSaveHandler::class, [
                'graph' => $this->graph([new Node('n-self', NodeKind::Person, 'You', ['is_self' => true]), new Node('n-other', NodeKind::Topic, 'Garden')]),
                'prefs' => $this->preferences(),
            ]);
            $payload = new WeaveNodeSavePayload();
            $payload->setId($id);
            $payload->setTitle($title);
            $payload->setPropsJson('{"role": "Gardener"}');
            $told = json_decode((string) $handler->handle($payload, new ResourceResponse())->getContent(), true, 16, JSON_THROW_ON_ERROR);

            return [is_array($told) && is_array($told['node']) ? $told['node']['title'] : null, $this->kept['os/user_name'] ?? null];
        };

        self::assertSame(['You', null], $save('n-self', 'Ви'));
        self::assertSame(['You', null], $save('n-self', 'You'));
        self::assertSame(['You', null], $save('n-self', ''));
        self::assertSame(['Yulia', 'Yulia'], $save('n-self', 'Yulia'));
        self::assertSame(['Ви', null], $save('n-other', 'Ви'), 'another node may be called that');
    }

    #[Test]
    public function what_is_remembered_and_recalled_is_told_in_the_language_of_the_console(): void
    {
        $world = $this->world([new Node('n-self', NodeKind::Person, 'You', ['is_self' => true]), new Node('n-anna', NodeKind::Person, 'Anna')], [new Edge('e1', 'n-anna', 'n-self', 'teaches')]);
        $remember = new WeaveRememberSkill();
        (new \ReflectionProperty($remember, 'graph'))->setValue($remember, $world);

        self::assertSame('Додано до вашого світу: «Tennis», пов’язано з вами. Щоб побачити, відкрийте «Робочий простір».', $remember->invoke(['what' => 'Tennis']));
        self::assertSame('Додано до вашого світу: «Tennis», пов’язано з «Anna». Щоб побачити, відкрийте «Робочий простір».', $remember->invoke(['what' => 'Tennis', 'connect_to' => 'Anna']));
        self::assertSame("Ось що є про «Anna»:\n• Anna (людина) — Anna teaches ви", $world->recall('Anna'));
        LocaleContextStore::setLocale('en');
        self::assertSame("Here's what I have about \"Anna\":\n• Anna (person) — Anna teaches you", $world->recall('Anna'));
    }

    #[Test]
    public function a_folder_put_into_the_graph_is_told_in_the_language_of_the_console(): void
    {
        $this->osChat();
        $self = new Node('n-self', NodeKind::Person, 'You', ['is_self' => true]);
        $project = new Node('n-project', NodeKind::Project, 'Semitexa');
        $handler = $this->createWithDependencies(WeaveAttachHandler::class, ['graph' => $this->world([$self, $project]), 'conversation' => $this->conversation]);
        foreach (['' => 'n-self', 'Semitexa' => 'n-project'] as $under => $found) {
            $payload = new WeaveAttachPayload();
            $payload->setPath('/home/ada/Photos');
            $payload->setConnectTo($under);
            $payload->setNarrate('1');
            $told = json_decode((string) $handler->handle($payload, new ResourceResponse())->getContent(), true, 16, JSON_THROW_ON_ERROR);
            self::assertSame($found, is_array($told) && is_array($told['parent']) ? $told['parent']['id'] : null);
            usleep(1100);
        }

        self::assertSame([
            'assistant: Приєднано до вашого світу: «Photos». Щоб побачити, відкрийте «Робочий простір».',
            'assistant: Приєднано до вашого світу: «Photos», до вузла «Semitexa». Щоб побачити, відкрийте «Робочий простір».',
        ], $this->said());
    }

    /**
     * @param list<Node> $nodes
     * @param list<Edge> $edges
     */
    private function graph(array $nodes, array $edges = []): GraphStoreInterface
    {
        $graph = $this->createStub(GraphStoreInterface::class);
        $graph->method('graph')->willReturn(['nodes' => $nodes, 'edges' => []]);
        $graph->method('subgraph')->willReturn(['nodes' => $nodes, 'edges' => []]);
        $graph->method('neighborhood')->willReturn(['node' => $nodes[0], 'neighbors' => $nodes, 'edges' => $edges]);
        $graph->method('updateNode')->willReturnCallback(static fn (string $id, ?string $title): Node => new Node($id, NodeKind::Person, $title ?? 'You', ['is_self' => $id === 'n-self']));
        $graph->method('nodesByKind')->willReturnCallback(static fn (NodeKind $kind): array => array_values(array_filter($nodes, static fn (Node $node): bool => $node->getKind() === $kind)));
        $graph->method('node')->willReturnCallback(static fn (string $id): ?Node => array_column(array_map(static fn (Node $node): array => [$node->getId(), $node], $nodes), 1, 0)[$id] ?? null);
        $graph->method('search')->willReturnCallback(static fn (string $term): array => array_values(array_filter($nodes, static fn (Node $node): bool => $node->getTitle() === $term)));
        $graph->method('upsertNode')->willReturnCallback(static fn (NodeKind $kind, string $title): Node => new Node('n-new', $kind, $title));
        $graph->method('addEdge')->willReturn(new Edge('e1', 'n-new', 'n-self', 'related_to'));

        return $graph;
    }

    /**
     * @param list<Node> $nodes
     * @param list<Edge> $edges
     */
    private function world(array $nodes, array $edges = []): OsGraph
    {
        return $this->createWithDependencies(OsGraph::class, ['graph' => $this->graph($nodes, $edges), 'settings' => $this->settings()]);
    }

    private function engine(): SuggestionEngine
    {
        return $this->createWithDependencies(SuggestionEngine::class, ['session' => $this->createWithDependencies(OsSessionStore::class, ['settings' => $this->settings()])]);
    }

    /** @param list<array{intent: string, skill: ?string}> $events */
    private function askedBefore(array $events): void
    {
        $this->kept['os/session'] = json_encode(['events' => $events], JSON_THROW_ON_ERROR);
    }

    private function preferences(): OsPreferences
    {
        $preferences = new OsPreferences();
        (new \ReflectionProperty($preferences, 'settings'))->setValue($preferences, $this->settings());

        return $preferences;
    }

    /** @param list<CalendarEvent> $events */
    private function calendar(array $events): CalendarQuerySkill
    {
        $store = $this->createStub(CalendarEventRepositoryInterface::class);
        $store->method('findInRange')->willReturn($events);
        $skill = new CalendarQuerySkill();
        (new \ReflectionProperty($skill, 'prefs'))->setValue($skill, $this->preferences());
        (new \ReflectionProperty($skill, 'events'))->setValue($skill, $store);

        return $skill;
    }

    private function settings(): SettingsStoreInterface
    {
        $settings = $this->createStub(SettingsStoreInterface::class);
        $settings->method('get')->willReturnCallback(fn (string $module, string $key): mixed => $this->kept["{$module}/{$key}"] ?? null);
        $settings->method('set')->willReturnCallback(function (string $module, string $key, mixed $value): void {
            $this->kept["{$module}/{$key}"] = $value;
        });

        return $settings;
    }
}
