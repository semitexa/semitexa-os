<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Handler;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Container\ContainerFactory;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Queue\DeadLetter;
use Semitexa\Core\Queue\QueueInspection;
use Semitexa\Core\Queue\QueueInspectorInterface;
use Semitexa\Core\Queue\QueueStatsReport;
use Semitexa\Core\Queue\QueueStatsStoreInterface;
use Semitexa\Core\Queue\QueueTransportFactoryInterface;
use Semitexa\Core\Queue\QueueTransportInterface;
use Semitexa\Core\Queue\QueueTransportRegistry;
use Semitexa\Core\Tenant\DefaultTenantContextStore;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Locale\Context\LocaleContextStore;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\OrmManager;
use Semitexa\Os\Application\Handler\PayloadHandler\CalendarAppHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\NotesAppHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\NotesSaveHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\PromptsAppHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\PromptsSaveHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\QueuesAppHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\TerminalAppHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\UpdatesAppHandler;
use Semitexa\Os\Application\Payload\Request\CalendarAppPayload;
use Semitexa\Os\Application\Payload\Request\NotesAppPayload;
use Semitexa\Os\Application\Payload\Request\NotesSavePayload;
use Semitexa\Os\Application\Payload\Request\PromptsAppPayload;
use Semitexa\Os\Application\Payload\Request\PromptsHistoryPayload;
use Semitexa\Os\Application\Payload\Request\PromptsSavePayload;
use Semitexa\Os\Application\Payload\Request\QueuesAppPayload;
use Semitexa\Os\Application\Payload\Request\TerminalAppPayload;
use Semitexa\Os\Application\Payload\Request\TerminalRunPayload;
use Semitexa\Os\Application\Payload\Request\UpdatesAppPayload;
use Semitexa\Os\Application\Service\NotesStore;
use Semitexa\Os\Application\Service\OsAuthPolicy;
use Semitexa\Os\Application\Service\OsSkillScope;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Os\Application\Service\UpdatesReport;
use Semitexa\Platform\Settings\Application\Service\SettingsReadCache;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\Settings\Domain\Model\Setting;
use Semitexa\Prompt\Application\Service\PromptOverrideStore;
use Semitexa\Ssr\Application\Service\I18n\Translator;
use Semitexa\Testing\Traits\BuildsContainerManagedObjects;

/**
 * The windows in the language of the console (Settings has a test of its own); what their scripts do with it is in windows-language.spec.ts.
 *
 * @phpstan-import-type Report from UpdatesReport
 */
final class WindowsLanguageTest extends TestCase
{
    use BuildsContainerManagedObjects;

    private const string SRC = __DIR__ . '/../../../src/Application/';

    /** Reads like the places the pages are filled at, in what a person wrote and in how a site words a text. */
    private const string MARKS = '</title></script></textarea><b title="x">\' __BODY__ %ROWS% %RUNS% {{queue}} {{lead}} __LANG__ __TITLE__ __APP_HEAD__ __SCRIPT_WORDS__ __NOTES_DATA__ __PROMPTS_DATA__ __CALENDAR_WORDS__ %SKILLS% {{placeholder}} {{catalog}}';

    private const string TRANSPORT = 'windows-test';

    /** @var array<string, mixed> the translator is one for the process: what others registered goes back */
    private array $translatorBefore = [];

    /** @var array{string, string[]} */
    private array $localesBefore = ['', []];

    private ?AuthenticatableInterface $userBefore = null;

    private string $site = '';

    /** @var array{bool, ?Setting, bool} of the site's language: whether it had been read, its row, whether the whole module had */
    private array $readBefore = [false, null, false];

    /** Before a window looks for classes by itself (Prompts does): the queues come from the container, which has to be the first to scan them. */
    public static function setUpBeforeClass(): void
    {
        ContainerFactory::get();
    }

    protected function setUp(): void
    {
        $this->translatorBefore = (new \ReflectionClass(Translator::class))->getStaticProperties();
        $this->localesBefore = [LocaleContextStore::getLocale(), LocaleContextStore::getSupportedLocales()];
        $this->userBefore = AuthContextStore::getUser();
        $this->site = TenantContextAccess::tenantIdOrDefault(new DefaultTenantContextStore()->tryGet());
        $read = new SettingsReadCache();
        $this->readBefore = [$read->knows($this->site, 'os', 'locale', null), $read->read($this->site, 'os', 'locale', null), $read->isWarm($this->site, 'os', null)];
        AuthContextStore::setUser(null);
        LocaleContextStore::setSupportedLocales(['en', 'uk']);
        Translator::setPackageLocaleDirs([]);
        Translator::reset();
        foreach (['en', 'uk'] as $language) {
            Translator::getCatalog()->addMessages($language, 'os', self::pack($language));
        }
    }

    protected function tearDown(): void
    {
        $read = new SettingsReadCache();
        $read->forget($this->site, 'os', 'locale', null);
        [$known, $row, $whole] = $this->readBefore;
        if ($known) {
            $read->remember($this->site, 'os', 'locale', null, $row);
        }
        if ($whole) {
            $read->rememberModule($this->site, 'os', null, []);
        }
        AuthContextStore::setUser($this->userBefore);
        Translator::reset();
        foreach ($this->translatorBefore as $property => $value) {
            (new \ReflectionProperty(Translator::class, $property))->setValue(null, $value);
        }
        LocaleContextStore::setLocale($this->localesBefore[0]);
        LocaleContextStore::setSupportedLocales($this->localesBefore[1]);
    }

    /** @return iterable<string, array{string, array{string, string}, array{string, string}}> its name; the title and a text in each language */
    public static function windows(): iterable
    {
        yield 'Notes' => ['notes', ['Notes', 'Only you see this note'], ['Нотатки', 'Цю нотатку бачите лише ви']];
        yield 'Terminal' => ['terminal', ['Terminal', 'console skills:'], ['Термінал', 'консольні навички:']];
        yield 'Prompts' => ['prompts', ['Prompts', 'Prompt catalog'], ['Промпти', 'Каталог промптів']];
        yield 'Calendar' => ['calendar', ['Calendar', 'Calendar'], ['Календар', 'Календар']]; // its texts are the component's, below
        yield 'Updates' => ['updates', ['Updates', 'What’s new'], ['Оновлення', 'Що нового']];
        yield 'Queues' => ['queues', ['Queues', 'Dead-lettered'], ['Черги', 'Невиконані завдання']];
    }

    /**
     * @param array{string, string} $english
     * @param array{string, string} $ukrainian
     */
    #[Test]
    #[DataProvider('windows')]
    public function a_window_is_in_the_language_of_the_console(string $window, array $english, array $ukrainian): void
    {
        foreach (['en' => $english, 'uk' => $ukrainian] as $language => [$title, $text]) {
            $this->consoleSpeaks($language);
            $page = $this->page($window);
            $document = \Dom\HTMLDocument::createFromString($page, LIBXML_NOERROR);

            self::assertSame($language, $document->documentElement?->getAttribute('lang'));
            self::assertSame($title, $document->title);
            self::assertContains($text, self::texts($page));
        }

        if (!\in_array($window, ['updates', 'queues'], true)) { // they show names of things: what each says word for word is below
            self::assertSame([], array_values(preg_grep('/[A-Za-z]/', (array) str_replace('Enter', '', self::texts($page))) ?: []), 'nothing is left in English');
        }
    }

    /** A site words the texts as it likes, and a note says what it says: neither becomes a part of the page. */
    #[Test]
    #[DataProvider('windows')]
    public function what_somebody_wrote_puts_nothing_into_the_page_but_itself(string $window): void
    {
        $this->consoleSpeaks('en');
        $page = $this->page($window);

        Translator::getCatalog()->addMessages('en', 'os', array_map(static fn (string $text): string => $text . self::MARKS, self::pack('en')));
        Translator::getCatalog()->addMessages('en', 'platform-ui', ['calendar.today' => 'Today' . self::MARKS]);
        $reworded = $this->page($window, 'my note ' . self::MARKS);

        self::assertStringEndsWith(self::MARKS, \Dom\HTMLDocument::createFromString($reworded, LIBXML_NOERROR)->title);
        self::assertSame(self::elements($page), self::elements($reworded));
        if ($window === 'notes') {
            self::assertSame('my note ' . self::MARKS, self::block($reworded, '#notes-data')['text'] ?? null);
        }
        if (\in_array($window, ['notes', 'terminal', 'prompts'], true)) { // the others have no script of their own that says something
            $itsOwn = $window === 'notes' ? 'notes.script.signed-out' : 'window.signed-out'; // a text there is not saved yet
            self::assertSame(self::pack('en')[$itsOwn] . self::MARKS, self::block($reworded, '#app-words')['signed-out'] ?? null);
        }
        if (\in_array($window, ['updates', 'queues'], true)) {
            $written = 'my note ' . self::MARKS;
            self::assertContains($window === 'updates' ? $written : mb_substr($written, 0, 200) . '…', self::texts($reworded), 'it is there, and as it was written');
        }
    }

    #[Test]
    public function a_window_s_script_is_given_its_texts_and_those_of_any_window(): void
    {
        $this->consoleSpeaks('uk');

        self::assertSame([
            'saved' => 'збережено',
            'under' => 'Тим часом нотатку змінено деінде: набране вами тепер у кінці.',
            'not-saved' => 'не збережено ({{status}})',
            'offline' => 'не збережено: немає зв’язку',
            'signed-out' => 'Не збережено: ваш сеанс завершено. Скопіюйте текст, перезавантажте сторінку та увійдіть.',
            'no-answer' => 'Сайт не відповів. Спробуйте ще раз.',
            'asked-too-often' => 'Забагато запитів за короткий час. Спробуйте пізніше.',
        ], self::block($this->page('notes'), '#app-words'));
    }

    /** It is platform-ui's: a word that package adds is there with no change here, and one it has not is left to the component. */
    #[Test]
    public function the_calendar_says_the_words_of_its_component(): void
    {
        $words = fn (): ?string => \Dom\HTMLDocument::createFromString($this->page('calendar'), LIBXML_NOERROR)->querySelector('[data-ui-calendar]')?->getAttribute('data-ui-calendar-words');
        $this->consoleSpeaks('uk');
        self::assertSame('{}', $words());

        Translator::getCatalog()->addMessages('en', 'platform-ui', ['calendar.today' => 'Today', 'calendar.empty' => 'Nothing planned.', 'grid.empty' => 'No rows']);
        Translator::getCatalog()->addMessages('uk', 'platform-ui', ['calendar.today' => 'Сьогодні "зараз"']);
        self::assertSame(['today' => 'Сьогодні "зараз"', 'empty' => 'Nothing planned.'], json_decode((string) $words(), true));
    }

    /** Every outcome, one nobody has named, and the notes of a release, which stay as their package wrote them. */
    #[Test]
    public function the_updates_window_leaves_only_names_as_they_are(): void
    {
        $words = new OsWords('uk');
        $at = static fn (int $day): \DateTimeImmutable => new \DateTimeImmutable("2026-12-{$day}T08:13:00Z");
        $day = static fn (int $day): string => $words->when($at($day));
        $page = UpdatesAppHandler::page(self::updated('Faster start.'), $words);

        self::assertSame([
            'Оновлення', 'Оновлення', 'Що змінилося в цій системі: нотатки до випусків та історія оновлень.',
            'Засіб оновлення', '2026.12.24.0813 <i>', 'Встановлений випуск', 'різні: 2026.12.17, 2026.12.24', 'Пакетів: 31',
            'Останнє оновлення', "{$day(25)} — триває (оновлення)",
            'Що нового', 'semitexa/core <i>', '2026.12.24.0813', '2026-12-24', 'Faster start.',
            'Зміни версій', 'Коли', 'Пакет', 'Зміна',
            $words->day($at(24)), 'semitexa/core <i>', '2026.12.17.1551 → 2026.12.24.0813',
            'semitexa/orm', '— → 2026.12.17.1551',
            'Історія оновлень', 'Початок', 'Тип', 'Результат', 'Змінено пакетів', 'Тривалість',
            $day(25), 'оновлення', 'триває', '0', '—',
            $day(24), 'оновлення', 'успішно', '2', '1200 мс',
            $day(23), 'автооновлення', 'не вдалося, етап migrate <i>', '0', '1200 мс',
            $day(22), 'автооновлення', 'без змін', '0', '1200 мс',
            $day(21), 'оновлення', 'перервано', '0', '1200 мс',
            'at dawn <i>', 'rollback <i>', 'postponed <i>', '0', '1200 мс',
        ], self::texts($page));
        $document = \Dom\HTMLDocument::createFromString($page, LIBXML_NOERROR);
        self::assertSame('en', $document->querySelector('pre')?->getAttribute('lang'), 'a reader aloud is told');
        $colours = array_map(static fn (\Dom\Element $pill): string => $pill->className, iterator_to_array($document->querySelectorAll('.pill')));
        self::assertSame(['pill running', 'pill success', 'pill failed', 'pill noop', 'pill aborted', 'pill postponed <i>'], $colours, 'by what the journal says, whatever the language');
        self::assertSame(['wide', 'wide'], self::aroundTables($page));
    }

    /** @return iterable<string, array{Report, list<string>}> what there is; what the window says about it */
    public static function noUpdates(): iterable
    {
        yield 'nothing installed from a release, nobody has updated' => [
            ['updater_version' => null, 'packages' => 0, 'release_dates' => [], 'last_run' => null, 'runs' => [], 'changes' => [], 'notes' => []],
            [
                'Засіб оновлення', 'середовище розробки', 'Встановлений випуск', 'немає даних', 'Пакетів: 0', 'Останнє оновлення', 'записів немає',
                'Що нового', 'Нотаток до випусків ще немає: вони з’являться після першого оновлення, яке змінить версії пакетів.',
                'Історія оновлень', 'Початок', 'Тип', 'Результат', 'Змінено пакетів', 'Тривалість', 'Записів про оновлення ще немає.',
            ],
        ];
        yield 'everything from one release' => [
            ['updater_version' => '2026.12.24.0813', 'packages' => 31, 'release_dates' => ['2026.12.24'], 'last_run' => null, 'runs' => [], 'changes' => [], 'notes' => []],
            [
                'Засіб оновлення', '2026.12.24.0813', 'Встановлений випуск', '2026.12.24', 'Пакетів: 31', 'Останнє оновлення', 'записів немає',
                'Що нового', 'Нотаток до випусків ще немає: вони з’являться після першого оновлення, яке змінить версії пакетів.',
                'Історія оновлень', 'Початок', 'Тип', 'Результат', 'Змінено пакетів', 'Тривалість', 'Записів про оновлення ще немає.',
            ],
        ];
    }

    /**
     * @param Report $report
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('noUpdates')]
    public function where_nothing_was_updated_the_window_says_so(array $report, array $expected): void
    {
        self::assertSame($expected, \array_slice(self::texts(UpdatesAppHandler::page($report, new OsWords('uk'))), 3));
    }

    /** The one above is given its report: this one reads what this project has. */
    #[Test]
    public function the_updates_window_of_this_project_is_in_the_language_of_the_console(): void
    {
        $this->consoleSpeaks('uk');
        $response = new UpdatesAppHandler()->handle(new UpdatesAppPayload(), new ResourceResponse());

        self::assertSame(['Оновлення', 'Оновлення', 'Що змінилося в цій системі: нотатки до випусків та історія оновлень.', 'Засіб оновлення'], \array_slice(self::texts((string) $response->getContent()), 0, 4));
    }

    #[Test]
    public function the_queues_window_leaves_only_names_as_they_are(): void
    {
        $this->consoleSpeaks('uk');
        $failed = new OsWords('uk')->when(new \DateTimeImmutable('2026-12-24T08:13:00Z'));
        $page = $this->page('queues');

        self::assertSame([
            'Черги', 'Фонові завдання за останні 15 хв і те, що зараз чекає або не виконалося.',
            'Період', 'останні 15 хв', 'Лічильники', 'the test\'s store',
            'Черга', 'Виконано', 'Повторено', 'Не виконано', '/хв', 'Очікування: середнє · p95', 'Виконання: середнє · p95', 'Чекають', 'Найдавніше',
            '40', '2', '1', '2.87', '12 мс · 50 мс', '40000 мс · >30 с', '3', '42 с',
            'Невиконані завдання', 'Коли', 'Завдання', 'Спроб', 'Помилка',
            $failed, 'App\\Job\\Import', '5', 'boom',
            'Повторити завдання або прибрати його можна командою', 'bin/semitexa queue:retry', '.',
        ], self::sayingOfQueues($page));
        $queues = self::column($page, 0, 1);
        self::assertNotSame([], $queues, 'the project has a queue');
        self::assertSame($queues, array_map(static fn (string $queue): string => self::TRANSPORT . '/' . $queue, self::column($page, 1, 2)), 'each has its dead letter, under its name');
        self::assertSame(['Коли', 'Черга', 'Завдання', 'Спроб', 'Помилка'], array_map(static fn (\Dom\Element $head): string => (string) $head->textContent, iterator_to_array(self::table($page, 1)->querySelectorAll('th'))));
        self::assertSame(['wide', 'wide'], self::aroundTables($page));
    }

    /** @return iterable<string, array{string, list<string>}> what is missing; what the window says about it, from its second card on */
    public static function queuesThatCannotBeShown(): iterable
    {
        $heads = ['Черга', 'Виконано', 'Повторено', 'Не виконано', '/хв', 'Очікування: середнє · p95', 'Виконання: середнє · p95', 'Чекають', 'Найдавніше'];
        yield 'the broker is down' => ['transport', ['Лічильники', 'the test\'s store', ...$heads, 'не вдалося прочитати: broker down ' . str_repeat('x', 188) . '…', '40', '2', '1', '2.87', '12 мс · 50 мс', '40000 мс · >30 с', '?', 'Невиконані завдання', 'Не прочитано: ….']];
        yield 'the counters are' => ['store', ['Лічильники', 'the test\'s store', 'не вдалося прочитати: store down', ...$heads, '?', '— · —', '3', '42 с', 'Невиконані завдання', 'Невиконаних завдань немає.']];
        yield 'nobody counts' => ['counting', ['Лічильники', 'не ведуться (QUEUE_STATS_STORE=off)', ...$heads, '0', '— · —', '3', '42 с', 'Невиконані завдання', 'Невиконаних завдань немає.']];
    }

    /** @param list<string> $expected */
    #[Test]
    #[DataProvider('queuesThatCannotBeShown')]
    public function what_could_not_be_read_is_said_in_the_language_of_the_console(string $missing, array $expected): void
    {
        $this->consoleSpeaks('uk');

        self::assertSame($expected, \array_slice(self::sayingOfQueues($this->page('queues', missing: $missing)), 4));
    }

    #[Test]
    public function without_a_queue_the_window_says_why(): void
    {
        $this->consoleSpeaks('uk');

        self::assertContains('Черги не налаштовано (з EVENTS_ASYNC=0 завдання виконуються в самому запиті).', self::texts($this->page('queues', missing: 'queues')));
    }

    #[Test]
    public function the_queues_are_refused_in_the_language_of_the_console(): void
    {
        $this->consoleSpeaks('uk');
        $refused = $this->createWithDependencies(QueuesAppHandler::class, ['scope' => $this->nobody()])->handle(new QueuesAppPayload(), new ResourceResponse());

        self::assertSame([403, ['Черги', 'Черги', 'Фонові завдання за останні 15 хв і те, що зараз чекає або не виконалося.', 'Черги може відкрити лише власник усієї системи: у них завдання всіх сайтів.']], [$refused->getStatusCode(), self::texts((string) $refused->getContent())]);
    }

    /** An override of a prompt that is gone stays in the list, and says so. */
    #[Test]
    public function an_override_outside_the_catalog_says_so_in_the_language_of_the_console(): void
    {
        $this->consoleSpeaks('uk');
        /** @var list<array<string, mixed>> $prompts */
        $prompts = self::block($this->page('prompts'), '#prompts-data')['prompts'] ?? [];
        $gone = array_values(array_filter($prompts, static fn (array $prompt): bool => $prompt['id'] === 'gone.prompt'));

        self::assertSame([['id' => 'gone.prompt', 'channel' => '(поза каталогом)', 'description' => 'Перевизначення промпта, якого в каталозі вже немає.', 'variables' => [], 'base' => null, 'override' => 'Kept.']], $gone);
    }

    #[Test]
    public function what_an_endpoint_refuses_it_says_in_the_language_of_the_console(): void
    {
        $this->consoleSpeaks('uk');

        $note = new NotesSavePayload();
        self::assertSame(['text' => ['Потрібен текст нотатки; щоб очистити її, надішліть "".']], $note->validate());
        $note->setText(str_repeat('н', NotesStore::MAX_BYTES));
        $notes = $this->notes(null);
        $saves = $this->createWithDependencies(NotesSaveHandler::class, ['notes' => $notes]);
        $ofAnother = $saves->handle($note, new ResourceResponse());
        self::assertSame([409, ['ok' => false, 'error' => 'Не збережено: це вікно відкрито для іншого акаунта. Скопіюйте текст і відкрийте «Нотатки» знову.']], [$ofAnother->getStatusCode(), json_decode((string) $ofAnother->getContent(), true)]);
        $note->setAccount($notes->mark());
        $saved = $saves->handle($note, new ResourceResponse());
        self::assertSame([422, ['ok' => false, 'error' => 'Нотатка вміщує щонайбільше 64 КіБ.']], [$saved->getStatusCode(), json_decode((string) $saved->getContent(), true)]);

        self::assertSame(['skill' => ['Вкажіть назву навички.']], new TerminalRunPayload()->validate());
        self::assertSame(['id' => ['Вкажіть, який саме промпт.']], new PromptsHistoryPayload()->validate());

        $prompt = new PromptsSavePayload();
        self::assertSame(['id' => ['Вкажіть, який саме промпт.'], 'system' => ['Текст не може бути порожнім. Щоб прибрати перевизначення, поверніть текст із каталогу.']], $prompt->validate());
        $prompt->setId('gone.prompt');
        $prompt->setAction('destroy');
        self::assertSame(['action' => ['Дія має бути однією з: save, reset, restore.']], $prompt->validate());
        self::assertSame([422, 'Дія має бути однією з: save, reset, restore.'], $this->savePrompt($prompt));
        $prompt->setAction('restore');
        self::assertSame(['version' => ['Вкажіть номер версії, яку треба відновити.']], $prompt->validate());
        $prompt->setVersion('9');
        self::assertSame([404, 'Такої версії немає.'], $this->savePrompt($prompt));
    }

    private function consoleSpeaks(string $language): void
    {
        new SettingsReadCache()->rememberModule($this->site, 'os', null, [new Setting('1', null, null, 'os', 'locale', json_encode($language, JSON_THROW_ON_ERROR))]);
    }

    /** @param string|null $wrote what somebody wrote and the window shows: a note, a release's notes, the error of a job */
    private function page(string $window, ?string $wrote = null, ?string $missing = null): string
    {
        $response = match ($window) {
            'notes' => $this->createWithDependencies(NotesAppHandler::class, ['notes' => $this->notes($wrote)])->handle(new NotesAppPayload(), new ResourceResponse()),
            'terminal' => $this->createWithDependencies(TerminalAppHandler::class, ['skillScope' => $this->nobody()])->handle(new TerminalAppPayload(), new ResourceResponse()),
            'prompts' => $this->createWithDependencies(PromptsAppHandler::class, ['overrides' => $this->overrides()])->handle(new PromptsAppPayload(), new ResourceResponse()),
            'updates' => new ResourceResponse()->setContent(UpdatesAppHandler::page(self::updated($wrote ?? 'Faster start.'), OsWords::ofConsole())),
            'queues' => $this->withAQueue($wrote ?? 'boom', $missing, fn (): ResourceResponse => $this->createWithDependencies(QueuesAppHandler::class, ['scope' => new OsSkillScope(), 'inspection' => ContainerFactory::get()->get(QueueInspection::class)])->handle(new QueuesAppPayload(), new ResourceResponse())),
            default => new CalendarAppHandler()->handle(new CalendarAppPayload(), new ResourceResponse()),
        };

        return (string) $response->getContent();
    }

    /**
     * One update a day, the newest still running, the oldest at a time that cannot be read and as nobody has named it.
     *
     * @return Report
     */
    private static function updated(string $notes): array
    {
        $run = static fn (string $at, string $kind, string $outcome, ?string $stage = null, int $deltas = 0): array => [
            'id' => $at, 'started_at' => $at, 'kind' => $kind, 'actor' => null, 'outcome' => $outcome, 'failed_stage' => $stage,
            'deltas' => $deltas, 'patches' => 0, 'duration_ms' => $outcome === 'running' ? null : 1200,
        ];
        $change = static fn (string $at, string $package, ?string $from, string $to): array => ['at' => $at, 'package' => $package, 'from' => $from, 'to' => $to, 'outcome' => 'success'];
        $runs = [
            $run('2026-12-25T08:13:00.000000Z', 'update', 'running'),
            $run('2026-12-24T08:13:00.000000Z', 'update', 'success', deltas: 2),
            $run('2026-12-23T08:13:00.000000Z', 'auto-deploy', 'failed', 'migrate <i>'),
            $run('2026-12-22T08:13:00.000000Z', 'auto-deploy', 'noop'),
            $run('2026-12-21T08:13:00.000000Z', 'update', 'aborted'),
            $run('at dawn <i>', 'rollback <i>', 'postponed <i>'),
        ];

        return [
            'updater_version' => '2026.12.24.0813 <i>', 'packages' => 31, 'release_dates' => ['2026.12.17', '2026.12.24'],
            'last_run' => $runs[0], 'runs' => $runs,
            'changes' => [
                $change('2026-12-24T08:13:01.200000Z', 'semitexa/core <i>', '2026.12.17.1551', '2026.12.24.0813'),
                $change('', 'semitexa/orm', null, '2026.12.17.1551'), // when it was is not known: not now
            ],
            'notes' => [['package' => 'semitexa/core <i>', 'version' => '2026.12.24.0813', 'date' => '2026-12-24', 'body' => $notes]],
        ];
    }

    /**
     * Every queue of the project on a transport of the test: three jobs wait, one was given up.
     *
     * @param string|null $missing what cannot be read ("transport", "store") or is not there ("counting", "queues")
     * @param \Closure(): ResourceResponse $work
     */
    private function withAQueue(string $error, ?string $missing, \Closure $work): ResourceResponse
    {
        $transport = new class ($error, $missing) implements QueueTransportInterface, QueueInspectorInterface {
            public function __construct(private readonly string $error, private readonly ?string $missing) {}

            public function publish(string $queueName, string $payload): void {}

            public function consume(string $queueName, callable $callback): void {}

            public function depth(string $queue): int
            {
                return $this->missing === 'transport' ? throw new \RuntimeException('broker down ' . str_repeat('x', 300)) : 3;
            }

            public function oldestAgeSeconds(string $queue): int
            {
                return 42;
            }

            public function deadLetters(string $queue, int $limit = 20): array
            {
                return $this->missing !== null ? [] : [new DeadLetter('1', $queue, 'App\\Job\\Import', 5, $this->error, new \DateTimeImmutable('2026-12-24T10:13:00+02:00'), '', true)];
            }

            public function retryDeadLetter(string $queue, string $id): bool
            {
                return false;
            }

            public function forgetDeadLetter(string $queue, string $id): bool
            {
                return false;
            }
        };
        $factory = self::createStub(QueueTransportFactoryInterface::class);
        $factory->method('create')->willReturn($transport);
        $store = self::createStub(QueueStatsStoreInterface::class);
        $store->method('describe')->willReturn('the test\'s store');
        $store->method('sum')->willReturnCallback(static fn (): array => $missing === 'store' ? throw new \RuntimeException('store down') : [
            'processed' => 40, 'retried' => 2, 'dead_lettered' => 1,
            'wait_count' => 40, 'wait_ms_sum' => 480, 'wait_le_10' => 30, 'wait_le_50' => 10,
            'run_count' => 40, 'run_ms_sum' => 1_600_000, 'run_le_inf' => 40,
        ]);
        $env = getenv('EVENTS_TRANSPORT');
        $statics = [QueueTransportRegistry::class => [], QueueStatsReport::class => []];
        foreach ($statics as $class => $_) {
            $statics[$class] = new \ReflectionClass($class)->getStaticProperties();
        }
        putenv('EVENTS_TRANSPORT=' . ($missing === 'queues' ? 'in-memory' : self::TRANSPORT)); // no worker reads the one in memory
        QueueTransportRegistry::register(self::TRANSPORT, $factory);
        new \ReflectionProperty(QueueStatsReport::class, 'store')->setValue(null, $missing === 'counting' ? null : $store);
        new \ReflectionProperty(QueueStatsReport::class, 'storeResolved')->setValue(null, true);
        try {
            return $work();
        } finally {
            putenv($env === false ? 'EVENTS_TRANSPORT' : "EVENTS_TRANSPORT={$env}");
            foreach ($statics as $class => $held) {
                foreach ($held as $property => $value) {
                    new \ReflectionProperty($class, $property)->setValue(null, $value);
                }
            }
        }
    }

    /** @return list<string> what the window says, each once: every queue of the project has a row with the same values, and its name is left out */
    private static function sayingOfQueues(string $page): array
    {
        $names = [];
        foreach (\Dom\HTMLDocument::createFromString($page, LIBXML_NOERROR)->querySelectorAll('tr > td:first-child') as $cell) {
            $name = trim((string) $cell->firstChild?->nodeValue);
            if (str_starts_with($name, self::TRANSPORT . '/')) {
                $names[] = $name;
            }
        }
        self::assertNotSame([], $names, 'the project has a queue');
        $texts = array_map(static fn (string $text): string => str_replace(implode(', ', $names), '…', $text), self::texts($page));

        return array_values(array_unique(array_diff($texts, [...$names, ...str_replace(self::TRANSPORT . '/', '', $names)])));
    }

    private static function table(string $page, int $table): \Dom\Element
    {
        return \Dom\HTMLDocument::createFromString($page, LIBXML_NOERROR)->querySelectorAll('table')->item($table) ?? throw new \LogicException("There is no table {$table}.");
    }

    /** @return list<string> the cells of one column, the first is 1 */
    private static function column(string $page, int $table, int $column): array
    {
        return array_map(static fn (\Dom\Element $cell): string => (string) $cell->textContent, array_values(iterator_to_array(self::table($page, $table)->querySelectorAll("td:nth-child({$column})"))));
    }

    /** @return list<string> what each table is in: where it is wider than a phone, that moves and the page does not */
    private static function aroundTables(string $page): array
    {
        return array_map(static fn (\Dom\Element $table): string => (string) $table->parentElement?->className, array_values(iterator_to_array(\Dom\HTMLDocument::createFromString($page, LIBXML_NOERROR)->querySelectorAll('table'))));
    }

    private function notes(?string $note): NotesStore
    {
        $settings = self::createStub(SettingsStoreInterface::class);
        $settings->method('get')->willReturn($note);

        return $this->createWithDependencies(NotesStore::class, ['settings' => $settings]);
    }

    /** Sign-in is asked for and nobody has: the Terminal has no skill to list. */
    private function nobody(): OsSkillScope
    {
        $policy = new OsAuthPolicy();
        (new \ReflectionProperty($policy, 'authFlag'))->setValue($policy, '1');

        return $this->createWithDependencies(OsSkillScope::class, ['policy' => $policy]);
    }

    /** One override is kept, of a prompt no package declares. */
    private function overrides(): PromptOverrideStore
    {
        $orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        $orm->getAdapter()->execute('CREATE TABLE prompt_override (id TEXT PRIMARY KEY, tenant_id TEXT, prompt_id TEXT NOT NULL, system TEXT NOT NULL, base_hash TEXT, updated_at TEXT NOT NULL)');
        $orm->getAdapter()->execute('CREATE TABLE prompt_override_history (id TEXT PRIMARY KEY, tenant_id TEXT, prompt_id TEXT NOT NULL, version INTEGER NOT NULL, system TEXT NOT NULL, author TEXT NOT NULL, reason TEXT NOT NULL, created_at TEXT NOT NULL)');
        $store = new PromptOverrideStore()->withOrmManager($orm);
        $store->set('gone.prompt', 'Kept.');

        return $store;
    }

    /** @return array{int, mixed} */
    private function savePrompt(PromptsSavePayload $payload): array
    {
        $response = $this->createWithDependencies(PromptsSaveHandler::class, ['overrides' => $this->overrides()])->handle($payload, new ResourceResponse());
        $body = json_decode((string) $response->getContent(), true);

        return [$response->getStatusCode(), \is_array($body) ? $body['error'] ?? null : null];
    }

    /** @return array<string, string> */
    private static function pack(string $language): array
    {
        /** @var array<string, string> $pack */
        $pack = json_decode((string) file_get_contents(self::SRC . "View/locales/{$language}.json"), true);

        return $pack;
    }

    /** @return array<string, mixed> what a data block of the page holds */
    private static function block(string $page, string $selector): array
    {
        $held = json_decode((string) \Dom\HTMLDocument::createFromString($page, LIBXML_NOERROR)->querySelector($selector)?->textContent, true);
        self::assertIsArray($held, "{$selector} is on the page and can be read");

        /** @var array<string, mixed> $held */
        return $held;
    }

    /** @return list<string> what a person sees on the page before its script runs */
    private static function texts(string $page): array
    {
        $texts = [];
        foreach (new \Dom\XPath(\Dom\HTMLDocument::createFromString($page, LIBXML_NOERROR))->query('//text()[not(ancestor::*[local-name()="script" or local-name()="style"])] | //@placeholder | //@title | //@aria-label') as $node) {
            $texts[] = trim((string) $node->nodeValue);
        }

        return array_values(array_filter($texts, static fn (string $text): bool => $text !== ''));
    }

    /** @return list<string> every element of the page in its order, with its id and the names of its attributes */
    private static function elements(string $page): array
    {
        $elements = [];
        foreach (\Dom\HTMLDocument::createFromString($page, LIBXML_NOERROR)->querySelectorAll('*') as $element) {
            $elements[] = $element->localName . '#' . $element->getAttribute('id') . ' ' . implode(' ', $element->getAttributeNames());
        }

        return $elements;
    }
}
