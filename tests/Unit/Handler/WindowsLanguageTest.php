<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Handler;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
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
use Semitexa\Os\Application\Handler\PayloadHandler\TerminalAppHandler;
use Semitexa\Os\Application\Payload\Request\CalendarAppPayload;
use Semitexa\Os\Application\Payload\Request\NotesAppPayload;
use Semitexa\Os\Application\Payload\Request\NotesSavePayload;
use Semitexa\Os\Application\Payload\Request\PromptsAppPayload;
use Semitexa\Os\Application\Payload\Request\PromptsHistoryPayload;
use Semitexa\Os\Application\Payload\Request\PromptsSavePayload;
use Semitexa\Os\Application\Payload\Request\TerminalAppPayload;
use Semitexa\Os\Application\Payload\Request\TerminalRunPayload;
use Semitexa\Os\Application\Service\NotesStore;
use Semitexa\Os\Application\Service\OsAuthPolicy;
use Semitexa\Os\Application\Service\OsSkillScope;
use Semitexa\Platform\Settings\Application\Service\SettingsReadCache;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\Settings\Domain\Model\Setting;
use Semitexa\Prompt\Application\Service\PromptOverrideStore;
use Semitexa\Ssr\Application\Service\I18n\Translator;
use Semitexa\Testing\Traits\BuildsContainerManagedObjects;

/** Notes, Terminal, Prompts and Calendar in the language of the console; what their scripts do with it is in windows-language.spec.ts. */
final class WindowsLanguageTest extends TestCase
{
    use BuildsContainerManagedObjects;

    private const string SRC = __DIR__ . '/../../../src/Application/';

    /** Reads like the places the pages are filled at, in what a person wrote and in how a site words a text. */
    private const string MARKS = '</title></script></textarea><b title="x">\' __LANG__ __TITLE__ __APP_HEAD__ __SCRIPT_WORDS__ __NOTES_DATA__ __PROMPTS_DATA__ __CALENDAR_WORDS__ %SKILLS% {{placeholder}} {{catalog}}';

    /** @var array<string, mixed> the translator is one for the process: what others registered goes back */
    private array $translatorBefore = [];

    /** @var array{string, string[]} */
    private array $localesBefore = ['', []];

    private ?AuthenticatableInterface $userBefore = null;

    private string $site = '';

    /** @var array{bool, ?Setting, bool} of the site's language: whether it had been read, its row, whether the whole module had */
    private array $readBefore = [false, null, false];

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

        self::assertSame([], array_values(preg_grep('/[A-Za-z]/', (array) str_replace('Enter', '', self::texts($page))) ?: []), 'nothing is left in English');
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
        if ($window !== 'calendar') {
            self::assertSame(self::pack('en')['window.signed-out'] . self::MARKS, self::block($reworded, '#app-words')['signed-out'] ?? null);
        }
    }

    #[Test]
    public function a_window_s_script_is_given_its_texts_and_those_of_any_window(): void
    {
        $this->consoleSpeaks('uk');

        self::assertSame([
            'saved' => 'збережено',
            'not-saved' => 'не збережено ({{status}})',
            'offline' => 'не збережено: немає зв’язку',
            'signed-out' => 'Ваш сеанс завершено: перезавантажте сторінку та увійдіть.',
            'no-answer' => 'Сайт не відповів. Спробуйте ще раз.',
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
        $saved = $this->createWithDependencies(NotesSaveHandler::class, ['notes' => $this->notes(null)])->handle($note, new ResourceResponse());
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

    private function page(string $window, ?string $note = null): string
    {
        $response = match ($window) {
            'notes' => $this->createWithDependencies(NotesAppHandler::class, ['notes' => $this->notes($note)])->handle(new NotesAppPayload(), new ResourceResponse()),
            'terminal' => $this->createWithDependencies(TerminalAppHandler::class, ['skillScope' => $this->nobody()])->handle(new TerminalAppPayload(), new ResourceResponse()),
            'prompts' => $this->createWithDependencies(PromptsAppHandler::class, ['overrides' => $this->overrides()])->handle(new PromptsAppPayload(), new ResourceResponse()),
            default => new CalendarAppHandler()->handle(new CalendarAppPayload(), new ResourceResponse()),
        };

        return (string) $response->getContent();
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
