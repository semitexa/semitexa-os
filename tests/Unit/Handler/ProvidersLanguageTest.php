<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Handler;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Llm\Application\Service\LlmRoutes;
use Semitexa\Llm\Domain\Enum\LlmStanding;
use Semitexa\Llm\Domain\Model\LlmProviderType;
use Semitexa\Os\Application\Resource\Response\ProvidersAppResource;
use Semitexa\Os\Application\Service\ModelConnectionsView;
use Semitexa\Os\Application\Service\OsWindowTwigExtension;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Os\Domain\Enum\ModelConnectionRefusal;
use Semitexa\Ssr\Application\Service\I18n\Translator;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/** The AI providers window in the language of the console: what the page says, what its script says, and every reason a change is refused for. */
final class ProvidersLanguageTest extends TestCase
{
    private const string OS = __DIR__ . '/../../../src/Application/';

    /** @var array<string, mixed> the translator is one for the process: what others registered goes back */
    private array $translatorBefore = [];

    protected function setUp(): void
    {
        $this->translatorBefore = (new \ReflectionClass(Translator::class))->getStaticProperties();
        Translator::setPackageLocaleDirs([]);
        Translator::reset();
        foreach (['en', 'uk'] as $language) {
            Translator::getCatalog()->addMessages($language, 'os', self::pack($language));
        }
    }

    protected function tearDown(): void
    {
        Translator::reset();
        foreach ($this->translatorBefore as $property => $value) {
            (new \ReflectionProperty(Translator::class, $property))->setValue(null, $value);
        }
    }

    #[Test]
    public function every_text_of_the_page_is_in_the_language_of_the_console(): void
    {
        self::assertSame([
            'Провайдери ШІ', 'Провайдери ШІ',
            'Асистент і все інше тут, що звертається до моделей ШІ, працює через підключення, яке використовується. Решта зберігається на потім.',
            'Поки нічого не підключено. Доти працюють моделі з налаштувань сервера, якщо їх там вказано.',
            'Додати підключення',
            'Провайдер', 'Назва', 'Адреса', 'Ключ API', 'Моделі',
            'Знайти модель', 'Знайти модель', 'Такої моделі в списку немає.', 'Запитати про моделі',
            'Моделі для окремих задач', 'Перевірити й зберегти', 'Скасувати',
        ], self::texts(self::rendered($this->window('uk'))));
        self::assertSame(
            ['Провайдери ШІ', 'Бачити й змінювати ці підключення може лише власник сервера.'],
            self::texts(self::rendered($this->window('uk', refused: true))),
        );
    }

    /** Its script asks for its texts by name: one the packs do not have would be shown as a file's name for it. */
    #[Test]
    public function the_script_is_given_every_text_it_says(): void
    {
        $script = self::script();
        self::assertGreaterThan(20, preg_match_all("/\\bsay\\('([a-z-]+)'(?=[,)])/", $script, $asked));

        foreach (['en', 'uk'] as $language) {
            $given = json_decode((string) self::document(self::rendered($this->window($language)))->querySelector('#app-words')?->textContent, true, 4, JSON_THROW_ON_ERROR);
            self::assertIsArray($given);
            self::assertSame([], array_values(array_diff($asked[1], array_keys($given))), $language);
        }
    }

    /** It finds the parts of the page by their ids. What it has read out stands beside the list and the form: one of them is always hidden. */
    #[Test]
    public function the_script_finds_every_part_of_the_page_it_asks_for(): void
    {
        $page = self::document(self::rendered($this->window('en')));
        self::assertGreaterThan(15, preg_match_all("/\\bby\\('([A-Za-z-]+)'\\)/", self::script(), $asked));

        self::assertSame([], array_values(array_filter(array_unique($asked[1]), static fn (string $id): bool => $page->getElementById($id) === null)));
        self::assertSame(['status', null], [$page->getElementById('spoken')?->getAttribute('role'), $page->querySelector('.part #spoken')]);
    }

    private static function script(): string
    {
        $scripts = '';
        foreach (['app', 'models'] as $name) {
            $script = file_get_contents(self::OS . "Static/js/providers-$name.js");
            self::assertIsString($script);
            $scripts .= $script;
        }

        return $scripts;
    }

    #[Test]
    public function every_answer_to_a_change_has_its_sentence_in_each_language(): void
    {
        $params = ['max' => 60, 'model' => 'gemini-2.5-flash', 'name' => 'Мій ключ', 'names' => 'GEMINI_API_KEY'];
        $answers = [
            ...array_map(static fn (string $did): string => 'did.' . $did, ['added', 'changed', 'key_changed', 'used', 'removed', 'checked', 'checked-without-key']),
            ...array_map(static fn (ModelConnectionRefusal $why): string => 'refused.' . $why->value, ModelConnectionRefusal::cases()),
            ...array_map(static fn (string $standing): string => 'settings.' . $standing, ['missing', 'partly', ...array_column(LlmStanding::cases(), 'value')]),
        ];
        $said = ['en' => [], 'uk' => []];
        foreach ($answers as $answer) {
            foreach (['en', 'uk'] as $language) {
                $said[$language][$answer] = (new OsWords($language))->say('os.providers.' . $answer, $params, english: '');
            }
        }

        foreach ($said as $language => $sentences) {
            self::assertCount(\count($answers), array_unique(array_filter($sentences)), $language);
            self::assertSame([], array_values(preg_grep('/[{}]/', $sentences) ?: []), $language);
        }
        self::assertSame([], array_values(preg_grep('~[A-Za-z]~', (array) preg_replace('~gemini-2\.5-flash|GEMINI_API_KEY|https?://|ai\.example\.com/v1|API~', '', $said['uk'])) ?: []), 'nothing is left in English');
        self::assertSame(['Провайдер не приймає цей ключ.', '«Мій ключ» підключено.'], [$said['uk']['refused.key-refused'], $said['uk']['did.added']]);
    }

    /** A package says in English what it asks a model for; the packs here know the tasks of the console and of the packages beside it. */
    #[Test]
    public function a_task_is_named_in_the_language_of_the_console_and_one_no_pack_knows_as_its_package_names_it(): void
    {
        $routes = new LlmRoutes();
        (new \ReflectionProperty($routes, 'titles'))->setValue($routes, ['workspace' => 'w', 'chat' => 'c', 'seo' => 's', 'letters' => 'Answers to letters']);
        $view = new ModelConnectionsView();
        (new \ReflectionProperty($view, 'routes'))->setValue($view, $routes);

        $settings = ['LLM_ROUTE_SEO' => 'gemini:gemini-2.5-flash-lite', 'LLM_ROUTE_CHAT' => ' ', 'LLM_ROUTE_WORKSPACE' => '', 'LLM_ROUTE_LETTERS' => ''];
        $before = array_map(static fn (string $name): string|false => getenv($name), array_combine(array_keys($settings), array_keys($settings)));
        try {
            foreach ($settings as $name => $value) {
                putenv("{$name}={$value}");
            }
            $tasks = $view->tasks(new OsWords('uk'));
        } finally {
            foreach ($before as $name => $value) {
                putenv($value === false ? $name : "{$name}={$value}");
            }
        }

        self::assertSame([
            ['route' => 'letters', 'title' => 'Answers to letters', 'setting' => '', 'decided' => false],
            ['route' => 'workspace', 'title' => 'Перенесення сказаного до робочого простору', 'setting' => '', 'decided' => false],
            ['route' => 'seo', 'title' => 'Тексти для пошукових систем', 'setting' => 'LLM_ROUTE_SEO', 'decided' => false],
            ['route' => 'chat', 'title' => 'Чат', 'setting' => '', 'decided' => false],
        ], $tasks);
    }

    /** A connection's name is what somebody typed, and a site words the texts as it likes. */
    #[Test]
    public function what_somebody_wrote_puts_nothing_into_the_page_but_itself(): void
    {
        $marks = '</title></script></textarea><b title="x">\' {{ title }} __BODY__';
        $page = self::rendered($this->window('en'));

        Translator::getCatalog()->addMessages('en', 'os', array_map(static fn (string $text): string => $text . $marks, self::pack('en')));
        $reworded = self::rendered($this->window('en', name: 'typed ' . $marks));

        self::assertSame(self::elements($page), self::elements($reworded));
        self::assertSame('AI providers' . $marks, self::document($reworded)->title);
        /** @var array{connections?: list<array{name?: string}>} $data */
        $data = json_decode((string) self::document($reworded)->querySelector('#providers-data')?->textContent, true, 8, JSON_THROW_ON_ERROR);
        self::assertSame('typed ' . $marks, $data['connections'][0]['name'] ?? null);
        /** @var array<string, string> $words */
        $words = json_decode((string) self::document($reworded)->querySelector('#app-words')?->textContent, true, 4, JSON_THROW_ON_ERROR);
        self::assertSame(self::pack('en')['providers.script.check'] . $marks, $words['check'] ?? null);
    }

    private function window(string $language, bool $refused = false, string $name = 'Main'): ProvidersAppResource
    {
        $connection = [
            'id' => 'c1', 'revision' => 0, 'name' => $name, 'provider' => 'gemini', 'title' => 'Google Gemini', 'address' => '', 'models' => ['one'],
            'routes' => [], 'inUse' => true, 'hasKey' => true, 'key' => 'The key was set today.', 'broken' => false,
        ];

        return (new ProvidersAppResource())->asWindow(new OsWords($language), $refused ? null : [$connection], [], [new LlmProviderType('gemini', 'Google Gemini', 'https://ai.example.com', 'one', true)], [['route' => 'chat', 'title' => 'The chat', 'setting' => '', 'decided' => false]]);
    }

    private static function rendered(ProvidersAppResource $page): string
    {
        $loader = new FilesystemLoader();
        $loader->addPath(self::OS . 'View/templates', 'project-layouts-Os');
        $twig = new Environment($loader, ['strict_variables' => true, 'cache' => false]);
        foreach (['ui_page_sse_session_meta', 'semantic_head', 'asset_head', 'asset_body', 'asset_require', 'inject_scripts', 'theme_skin_css', 'asset', 'locale'] as $function) {
            $twig->addFunction(new TwigFunction($function, static fn (): string => ''));
        }
        $twig->addFunction(new TwigFunction('theme_info', static fn (): array => []));
        $twig->addFunction(new TwigFunction('os_window', (new OsWindowTwigExtension())->window(...)));

        return $twig->render('@project-layouts-Os/providers-app.html.twig', $page->getRenderContext());
    }

    private static function document(string $page): \Dom\HTMLDocument
    {
        return \Dom\HTMLDocument::createFromString($page, LIBXML_NOERROR);
    }

    /** @return list<string> what a person sees on it, or hears of it */
    private static function texts(string $page): array
    {
        $seen = [];
        foreach (new \Dom\XPath(self::document($page))->query('//text()[not(ancestor::*[local-name()="script" or local-name()="style"])] | //@placeholder | //@aria-label') as $node) {
            $seen[] = trim((string) preg_replace('/\s+/', ' ', (string) $node->nodeValue));
        }

        return array_values(array_filter($seen, static fn (string $text): bool => $text !== ''));
    }

    /** @return list<string> */
    private static function elements(string $page): array
    {
        return array_map(static fn (\Dom\Element $element): string => $element->localName, array_values(iterator_to_array(self::document($page)->querySelectorAll('*'))));
    }

    /** @return array<string, string> */
    private static function pack(string $language): array
    {
        /** @var array<string, string> $pack */
        $pack = json_decode((string) file_get_contents(self::OS . "View/locales/{$language}.json"), true, 8, JSON_THROW_ON_ERROR);

        return $pack;
    }
}
