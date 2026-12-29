<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Handler;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Api\Application\Db\MySQL\Repository\MachineCredentialRepository;
use Semitexa\Api\Application\Service\Credential\MachineCredentialIssuer;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Core\Tenant\DefaultTenantContext;
use Semitexa\Core\Tenant\DefaultTenantContextStore;
use Semitexa\Core\Tenant\Layer\OrganizationValue;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Core\Tool\AppCatalog;
use Semitexa\Locale\Context\LocaleContextStore;
use Semitexa\Orm\Domain\Model\ConnectionConfig;
use Semitexa\Orm\Exception\StaleAggregateException;
use Semitexa\Orm\OrmManager;
use Semitexa\Os\Application\Handler\PayloadHandler\ActStartHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\UsersAppHandler;
use Semitexa\Os\Application\Payload\Request\ActStartPayload;
use Semitexa\Os\Application\Payload\Request\UsersAppPayload;
use Semitexa\Os\Application\Payload\Request\UsersFeed;
use Semitexa\Os\Application\Resource\Response\UsersAppResource;
use Semitexa\Os\Application\Service\OsAdminSession;
use Semitexa\Os\Application\Service\OsAuthPolicy;
use Semitexa\Os\Application\Service\OsConsoleAccess;
use Semitexa\Os\Application\Service\OsPersonalTokens;
use Semitexa\Os\Application\Service\OsPreferences;
use Semitexa\Os\Application\Service\OsSiteAddress;
use Semitexa\Os\Application\Service\OsWindowTwigExtension;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Os\Application\Service\UsersExtensions;
use Semitexa\Os\Application\Ui\Form\UserAgentRevokeAction;
use Semitexa\Os\Application\Ui\Form\UserExtensionAction;
use Semitexa\Os\Application\Ui\Form\UserResetLinkAction;
use Semitexa\Os\Application\Ui\Form\UserSaveAction;
use Semitexa\Os\Domain\Contract\Users\UserCardActionInterface;
use Semitexa\Os\Domain\Contract\Users\UserCardSectionInterface;
use Semitexa\Os\Domain\Contract\Users\UsersColumnInterface;
use Semitexa\Platform\Settings\Application\Service\SettingsReadCache;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\Settings\Domain\Model\Setting;
use Semitexa\Platform\User\Application\Db\MySQL\Model\PlatformUserResourceModel;
use Semitexa\Platform\User\Application\Service\AccountEmail;
use Semitexa\Platform\User\Application\Service\ActingAsUser;
use Semitexa\Platform\User\Application\Service\DisabledAccount;
use Semitexa\Platform\User\Application\Service\CurrentAppAccess;
use Semitexa\Platform\User\Application\Service\PasswordResetService;
use Semitexa\Platform\User\Application\Service\SecurityJournal;
use Semitexa\Platform\User\Application\Service\SignInRegistry;
use Semitexa\Platform\User\Application\Service\UnconfiguredPasswordResetMailer;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Contract\PasswordResetMailerInterface;
use Semitexa\Platform\User\Domain\Contract\PlatformUserRepositoryInterface;
use Semitexa\Platform\User\Domain\Enum\AccountRefusal;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Enum\UserStatus;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\PlatformUi\Domain\Model\Event\UiFormSubmitActionContext;
use Semitexa\PlatformUi\Domain\Model\Event\UiFormSubmitActionResult;
use Semitexa\PlatformUi\Domain\Model\Event\UiFormSubmitResult;
use Semitexa\PlatformUi\Domain\Model\Field\Field;
use Semitexa\PlatformUi\Domain\Model\Field\UiField;
use Semitexa\Ssr\Application\Service\I18n\Translator;
use Semitexa\Testing\Traits\BuildsContainerManagedObjects;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * The Users window in the language of the console: the list and a card, the columns of the feed, the
 * answers of a card's buttons, and what a module puts there, in the language the request speaks.
 */
final class UsersLanguageTest extends TestCase
{
    use BuildsContainerManagedObjects;

    private const string VIEW = __DIR__ . '/../../../src/Application/View';
    private const string OWNER = '01900000-0000-7000-8000-000000000001';
    private const string SECOND = '01900000-0000-7000-8000-000000000003';
    private const string ANNA = '01900000-0000-7000-8000-000000000002';

    /** @var array<string, mixed> the translator is one for the process: what others registered goes back */
    private array $translatorBefore = [];

    /** @var array{string, string[], bool} */
    private array $localesBefore = ['', [], false];

    private ?AuthenticatableInterface $userBefore = null;

    private mixed $extensionsBefore = null;
    private mixed $catalogBefore = null;

    private string $site = '';

    /** @var array{bool, ?Setting, bool} of the site's language: whether it had been read, its row, whether the whole module had */
    private array $readBefore = [false, null, false];

    private OrmManager $orm;

    private ActingAsUser $acts;

    private OsPersonalTokens $tokens;

    /** @var array<string, PlatformUser> */
    private array $users = [];

    protected function setUp(): void
    {
        $this->translatorBefore = (new \ReflectionClass(Translator::class))->getStaticProperties();
        $this->localesBefore = [LocaleContextStore::getLocale(), LocaleContextStore::getSupportedLocales(), LocaleContextStore::isUrlPrefixEnabled()];
        $this->userBefore = AuthContextStore::getUser();
        $this->extensionsBefore = (new \ReflectionProperty(UsersExtensions::class, 'factories'))->getValue();
        $this->catalogBefore = (new \ReflectionProperty(CurrentAppAccess::class, 'catalog'))->getValue();
        $this->site = TenantContextAccess::tenantIdOrDefault(new DefaultTenantContextStore()->tryGet());
        $read = new SettingsReadCache();
        $this->readBefore = [$read->knows($this->site, 'os', 'locale', null), $read->read($this->site, 'os', 'locale', null), $read->isWarm($this->site, 'os', null)];
        AuthContextStore::setUser(null);
        UsersExtensions::reset();
        LocaleContextStore::setSupportedLocales(['en', 'uk']);
        LocaleContextStore::setLocale('en');
        Translator::setPackageLocaleDirs([]);
        Translator::reset();
        foreach (['en', 'uk'] as $language) {
            Translator::getCatalog()->addMessages($language, 'os', self::pack($language));
        }

        $this->orm = new OrmManager(config: new ConnectionConfig(driver: 'sqlite', sqliteMemory: true));
        foreach ([
            'CREATE TABLE platform_user_act (id CHAR(32) PRIMARY KEY, secret_hash CHAR(64) NOT NULL UNIQUE, actor_id VARCHAR(36) NOT NULL, actor_sign_in CHAR(64) NOT NULL,
                actor_credential_version INT NOT NULL, target_id VARCHAR(36) NOT NULL, tenant_id VARCHAR(64) NOT NULL, reason VARCHAR(500) NOT NULL, started_at DATETIME NOT NULL,
                ends_at DATETIME NOT NULL, accepted_at DATETIME NULL, ended_at DATETIME NULL, ended_reason VARCHAR(32) NULL)',
            'CREATE TABLE platform_user_act_event (id VARCHAR(36) PRIMARY KEY, act_id CHAR(32) NOT NULL, action VARCHAR(255) NOT NULL, occurred_at DATETIME NOT NULL, seq BIGINT NOT NULL)',
            'CREATE TABLE api_machine_credentials (id BLOB PRIMARY KEY, client_name VARCHAR(255) NOT NULL, secret_hash TEXT NOT NULL, scopes_json TEXT NOT NULL,
                tenant_id VARCHAR(64) NULL, created_at DATETIME NOT NULL, last_used_at DATETIME NULL, request_count INT NOT NULL DEFAULT 0, rotated_at DATETIME NULL,
                revoked_at DATETIME NULL, expires_at DATETIME NULL, owner_user_id VARCHAR(64) NULL, first_used_at DATETIME NULL)',
        ] as $sql) {
            $this->orm->getAdapter()->execute($sql);
        }
        foreach ([
            [self::OWNER, 'boss@cloud.test', 'Boss', '', UserRole::Owner],
            [self::SECOND, 'eva@cloud.test', '', '', UserRole::Owner],
            [self::ANNA, 'anna@clinic.test', 'Anna <i>', 'clinic', UserRole::Editor],
        ] as [$id, $email, $name, $site, $role]) {
            $this->users[$id] = new PlatformUser(
                id: $id, email: $email, passwordHash: 'x', displayName: $name, tenantId: $site, role: $role,
                lastLoginAt: $id === self::ANNA ? new \DateTimeImmutable('2026-12-24T08:13:00Z') : null, createdAt: new \DateTimeImmutable('2026-11-02T10:00:00Z'),
            );
        }
        $users = $this->repository();
        $this->acts = $this->createWithDependencies(ActingAsUser::class, ['orm' => $this->orm, 'users' => $users]);
        $store = $this->createWithDependencies(MachineCredentialRepository::class, ['orm' => $this->orm]);
        $issuer = $this->createWithDependencies(MachineCredentialIssuer::class, ['credentials' => $store]);
        $this->tokens = $this->createWithDependencies(OsPersonalTokens::class, ['issuer' => $issuer, 'store' => $store, 'acts' => $this->acts, 'endpointInstalled' => true]);
    }

    protected function tearDown(): void
    {
        $this->orm->shutdown();
        $read = new SettingsReadCache();
        foreach ([null, ...array_keys($this->users)] as $account) {
            $read->forget($this->site, 'os', 'locale', $account);
        }
        [$known, $row, $whole] = $this->readBefore;
        if ($known) {
            $read->remember($this->site, 'os', 'locale', null, $row);
        }
        if ($whole) {
            $read->rememberModule($this->site, 'os', null, []);
        }
        (new \ReflectionProperty(UsersExtensions::class, 'factories'))->setValue(null, $this->extensionsBefore);
        CurrentAppAccess::useCatalog($this->catalogBefore instanceof AppCatalog ? $this->catalogBefore : null);
        AuthContextStore::setUser($this->userBefore);
        Translator::reset();
        foreach ($this->translatorBefore as $property => $value) {
            (new \ReflectionProperty(Translator::class, $property))->setValue(null, $value);
        }
        [$locale, $supported, $prefixed] = $this->localesBefore;
        LocaleContextStore::setLocale($locale);
        LocaleContextStore::setSupportedLocales($supported);
        LocaleContextStore::setUrlPrefixEnabled($prefixed);
    }

    /** @return iterable<string, array{?string, string, list<string>}> who looks; whose card, none for the list; every text of the page */
    public static function pages(): iterable
    {
        $list = ['Користувачі', 'Усі, хто може тут увійти. Відкрийте картку, щоб змінити ім’я, роль чи статус.'];
        yield 'the list' => [self::OWNER, '', ['Користувачі', ...$list, 'Відкрити', 'Користувачів немає.']];
        yield 'someone who is not among them' => [self::OWNER, 'no<b>body', ['Користувачі', ...$list, 'Серед акаунтів, якими ви керуєте, користувача', 'no<b>body', 'немає.', 'Відкрити', 'Користувачів немає.']];
        yield 'an install with no sign-in' => [null, '', ['Користувачі', ...$list, 'Вхід тут вимкнено: керуйте акаунтами командами', 'bin/semitexa user:list', 'та', 'user:add', '.']];

        $facts = static fn (string $role, string $site, string $last): array => [
            'Роль', $role, 'Статус', 'Активний', 'Сайт', $site, 'Створено', '{created}', 'Останній вхід', $last, 'ID',
        ];
        $form = static fn (string $name, string $said): array => [
            'Акаунт', 'Зберегти', "Змінити акаунт: {$name}", ...($said === '' ? [] : [$said]),
            'Ім’я',
            'Ел. пошта', 'З цією адресою користувач входить. Посилання для зміни пароля, надіслані на стару адресу, перестануть діяти.',
            'Роль', 'Власник', 'Адміністратор', 'Редактор', 'Учасник',
            'Статус', 'З вимкненим акаунтом не можна увійти. Його сеанси завершуються, а токени доступу й підключені агенти відкликаються назавжди.', 'Активний', 'Вимкнений',
            'Дії', 'Надіслати посилання для зміни пароля',
        ];
        yield 'one\'s own card' => [self::OWNER, self::OWNER, [
            'Boss', 'Boss', 'boss@cloud.test', ...$facts('Власник', 'усі сайти (власник)', 'ще не було'), self::OWNER,
            ...$form('Boss', 'Вашу пошту, роль і статус змінює інший адміністратор.'), 'Надіслати посилання для зміни пароля на boss@cloud.test',
        ]];
        yield 'a card with all there is on it' => [self::OWNER, self::ANNA, [
            'Anna <i>', 'Anna <i>', 'anna@clinic.test', ...$facts('Редактор', 'clinic', '{signed-in}'), self::ANNA,
            'План говорить uk', 'Безкоштовний (uk)', 'Розділ', 'Зараз недоступно.',
            ...$form('Anna <i>', ''), 'Надіслати посилання для зміни пароля на anna@clinic.test',
            'Увійти як цей користувач',
            'Робочий стіл працюватиме від імені цього користувача, з його правами, доки ви не повернетеся. Серед своїх подій безпеки користувач побачить, що ввійшов власник, а все, що ви зміните, буде записано тут.',
            'Причина', 'Що ви збираєтеся зробити', 'На скільки', '15 хвилин', '1 година', '4 години', '8 годин', 'Увійти як цей користувач',
            'Агенти, що працюють від імені цього користувача',
            'Claude <i>', 'Ви, до {far}, ще не використано', 'Відкликати', 'Відкликати токен агента Claude <i>',
            'Codex', 'eva@cloud.test, завершено {ended}, востаннє використано {used}', 'Що він запитував, спершу останнє', '2026-12-24 09:30:00', 'POST /mcp tools/call cms_page_update',
            'Входи від імені цього користувача',
            'Видалений акаунт, {now} (зараз): Fix <i>', '09:14:00', 'POST /os/notes/save',
            'eva@cloud.test, {over}: Look', 'Змін не запитували.',
            'Скинути план…', 'План буде скинуто', 'Скинути план', 'Скинути план',
        ]];
        yield 'a card of another owner, who has no name and whom nobody signs in as' => [self::OWNER, self::SECOND, [
            'eva@cloud.test', 'eva@cloud.test', 'eva@cloud.test', ...$facts('Власник', 'усі сайти (власник)', 'ще не було'), self::SECOND,
            ...$form('eva@cloud.test', ''), 'Надіслати посилання для зміни пароля на eva@cloud.test',
        ]];
    }

    /** @param list<string> $expected */
    #[Test]
    #[DataProvider('pages')]
    public function every_text_of_a_page_is_in_the_language_of_the_console(?string $visitor, string $ref, array $expected): void
    {
        if ($ref === self::ANNA) {
            UsersExtensions::add(new SpeakingPlan());
            UsersExtensions::add(new UnnamedSection());
            $this->history();
        }
        $this->consoleSpeaks('uk', $visitor);
        $words = new OsWords('uk');
        $at = static fn (string $time): \DateTimeImmutable => new \DateTimeImmutable($time . 'Z');
        $times = [
            '{created}' => $words->when($at('2026-11-02 10:00:00')), '{signed-in}' => $words->when($at('2026-12-24 08:13:00')),
            '{far}' => $words->when($at('2999-01-01 00:00:00')), '{ended}' => $words->when($at('2026-12-24 10:00:00')), '{used}' => $words->when($at('2026-12-24 09:30:00')),
            '{now}' => $words->span($at('2026-12-24 09:13:00'), $at('2999-01-01 00:00:00')), '{over}' => $words->span($at('2026-12-23 09:13:00'), $at('2026-12-23 09:20:00')),
        ];

        $page = self::rendered($this->page($ref));

        self::assertSame(array_map(static fn (string $text): string => strtr($text, $times), $expected), self::texts($page));
        self::assertSame('uk', \Dom\HTMLDocument::createFromString($page, LIBXML_NOERROR)->documentElement?->getAttribute('lang'), 'its components read it there');
    }

    /**
     * tk-os-tokens-ended-by-a-reset-are-counted-and-listed: its act goes on, and it lets nobody in since the reset. A token
     * revoked by itself, as `api:credential:revoke` does, is the same.
     */
    #[Test]
    public function an_agent_whose_token_works_no_more_is_said_to_have_ended_then(): void
    {
        $this->consoleSpeaks('en', self::OWNER);
        $this->agent('before the reset', self::OWNER, '2026-12-20 08:13:00', '2999-01-01 00:00:00');
        $this->agent('revoked', self::OWNER, '2026-12-24 12:00:00', '2999-01-01 00:00:00');
        $this->orm->getAdapter()->execute("UPDATE api_machine_credentials SET revoked_at = '2026-12-25 07:00:00' WHERE client_name = 'revoked'");
        $this->agent('ended before', self::OWNER, '2026-12-10 08:13:00', '2026-12-11 08:13:00');
        $this->agent('after it', self::OWNER, '2026-12-24 12:00:00', '2999-01-01 00:00:00');
        $anna = $this->users[self::ANNA];
        $this->users[self::ANNA] = new PlatformUser(
            id: self::ANNA, email: $anna->getEmail(), passwordHash: 'y', displayName: $anna->getDisplayName(), tenantId: $anna->getTenantId(), role: $anna->getRole(),
            tokensCountFrom: new \DateTimeImmutable('2026-12-24T10:00:00Z'),
        );
        $words = new OsWords('en');
        $at = static fn (string $time): string => $words->when(new \DateTimeImmutable($time . 'Z'));

        $texts = self::texts(self::rendered($this->page(self::ANNA)));
        $said = [];
        foreach (['before the reset', 'revoked', 'ended before', 'after it'] as $name) {
            $said[$name] = $texts[(int) array_search($name, $texts, true) + 1] ?? '';
        }
        self::assertSame([
            'before the reset' => 'You, ended ' . $at('2026-12-24 10:00:00') . ', never used',
            'revoked' => 'You, ended ' . $at('2026-12-25 07:00:00') . ', never used',
            'ended before' => 'You, ended ' . $at('2026-12-11 08:13:00') . ', never used',
            'after it' => 'You, until ' . $at('2999-01-01 00:00:00') . ', never used',
        ], $said);
        self::assertSame(['Revoke the token of after it'], array_values(array_filter($texts, static fn (string $text): bool => str_starts_with($text, 'Revoke '))));
    }

    /** What a card's script says itself, and why an owner may not sign in as somebody. */
    #[Test]
    public function what_stands_instead_of_signing_in_as_the_user_is_in_the_language_too(): void
    {
        $this->consoleSpeaks('uk', self::OWNER);
        $script = \Dom\HTMLDocument::createFromString(self::rendered($this->page(self::ANNA)), LIBXML_NOERROR)->querySelector('#app-words')?->textContent;
        self::assertSame('Не вдалося увійти як цей користувач. Спробуйте ще раз.', ((array) json_decode((string) $script, true))['not-signed-in'] ?? null);

        $this->users[self::ANNA] = $this->users[self::ANNA]->withStatus(UserStatus::Disabled);
        $texts = self::texts(self::rendered($this->page(self::ANNA)));
        self::assertContains('Цей користувач не може увійти: його акаунт не активний.', $texts);
        self::assertNotContains('Причина', $texts);

        $this->orm->getAdapter()->execute('DROP TABLE platform_user_act');
        $texts = self::texts(self::rendered($this->page(self::ANNA)));
        self::assertSame(['Увійти як цей користувач', 'Зараз недоступно.'], \array_slice($texts, -2));
    }

    /** A person's name, a reason and an agent's name are what somebody typed; how a site words a text is too. */
    #[Test]
    public function what_somebody_wrote_puts_nothing_into_the_page_but_itself(): void
    {
        $marks = '</title></script></textarea><b title="x">\' {{ title }}';
        $typed = 'typed ' . $marks . ' {{name}} {{who}}';
        $this->consoleSpeaks('en', self::OWNER);
        $this->history();
        [$list, $card] = [self::rendered($this->page('nobody')), self::rendered($this->page(self::ANNA))];

        Translator::getCatalog()->addMessages('en', 'os', array_map(static fn (string $text): string => $text . $marks, self::pack('en')));
        $this->users[self::ANNA] = $this->users[self::ANNA]->withDisplayName($typed);
        foreach (['platform_user_act SET reason', 'api_machine_credentials SET client_name'] as $place) {
            $this->orm->getAdapter()->execute("UPDATE {$place} = :typed", ['typed' => $typed]);
        }
        $reworded = self::rendered($this->page(self::ANNA));

        self::assertSame(self::elements($list), self::elements(self::rendered($this->page('no' . $typed))));
        self::assertSame(self::elements($card), self::elements($reworded));
        self::assertSame($typed, \Dom\HTMLDocument::createFromString($reworded, LIBXML_NOERROR)->title);
        foreach (["Edit {$typed}{$marks}", "Revoke the token of {$typed}{$marks}"] as $text) {
            self::assertContains($text, self::texts($reworded), 'a name that reads like a place to fill is a name');
        }
    }

    /** SEMITEXA_OS_LOCALE is the operator's: the site itself may not speak it, and /pl/… would lead nowhere. */
    #[Test]
    public function the_page_speaks_a_language_its_addresses_do_not_name(): void
    {
        LocaleContextStore::setSupportedLocales(['en']);
        LocaleContextStore::setUrlPrefixEnabled(true);
        new SettingsReadCache()->rememberModule($this->site, 'os', null, []);
        $env = getenv('SEMITEXA_OS_LOCALE');
        putenv('SEMITEXA_OS_LOCALE=uk');
        try {
            $this->page('');
        } finally {
            putenv($env === false ? 'SEMITEXA_OS_LOCALE' : "SEMITEXA_OS_LOCALE={$env}");
        }

        self::assertSame(['uk', false], [LocaleContextStore::getLocale(), LocaleContextStore::isUrlPrefixEnabled()]);
    }

    /** The grid asks its feed what it is made of; that request names no language of its own. */
    #[Test]
    public function the_columns_and_what_a_module_adds_to_them_are_in_the_language(): void
    {
        $column = new SpeakingPlan();
        UsersExtensions::add($column);
        $this->consoleSpeaks('uk');
        $feed = new UsersFeed();

        $said = [];
        foreach ($feed->fields() as $field) {
            $said[$field->name] = [$field->label, ...array_column($field->options, 'label')];
        }
        self::assertSame([
            'id' => ['ID'],
            'email' => ['Ел. пошта'],
            'displayName' => ['Ім’я'],
            'role' => ['Роль', 'Власник', 'Адміністратор', 'Редактор', 'Учасник'],
            'status' => ['Статус', 'Активний', 'Вимкнений', 'Непідтверджений'],
            'tenantId' => ['Сайт'],
            'lastLoginAt' => ['Останній вхід'],
            'createdAt' => ['Створено'],
            'plan' => ['План (uk)'],
        ], $said);
        self::assertSame('en', LocaleContextStore::getLocale(), 'the request goes on in its own');

        $anna = new PlatformUserResourceModel(id: self::ANNA, email: 'anna@clinic.test', passwordHash: 'x', displayName: '', tenantId: 'clinic', role: 'editor', status: 'active', createdAt: new \DateTimeImmutable('2026-12-01'), updatedAt: null, lastLoginAt: null, failedAttempts: 0, lockedUntil: null);
        self::assertSame([['plan' => 'Безкоштовний (uk)']], $feed->completeRows([$anna], [[]]));
        self::assertSame('en', LocaleContextStore::getLocale());
    }

    /** @return iterable<string, array{string, ?string, array<string, scalar|null>, array<string, string>, bool, string, array<string, string>}> the button; who presses; what is sent; the card's props; the answer */
    public static function answers(): iterable
    {
        $values = ['displayName' => 'Anna <i>', 'email' => 'anna@clinic.test', 'role' => 'editor', 'status' => 'active'];
        $closed = 'Вашому акаунту «Користувачі» недоступні.';
        $save = UserSaveAction::class;
        yield 'saved' => [$save, self::OWNER, ['displayName' => 'Anna K.'] + $values, [], true, 'Збережено.', []];
        yield 'nothing to save' => [$save, self::OWNER, $values, [], true, 'Змінювати нічого.', []];
        yield 'an email changed meanwhile' => [$save, self::OWNER, ['email' => 'a@b.test'] + $values, ['shownEmail' => 'old@clinic.test'], false, 'Не збережено: відколи відкрито цю картку, ел. пошту змінили. Відкрийте картку знову й повторіть.', []];
        yield 'a role changed meanwhile' => [$save, self::OWNER, ['role' => 'admin'] + $values, ['shownRole' => 'member'], false, 'Не збережено: відколи відкрито цю картку, роль або статус змінили. Відкрийте картку знову й повторіть.', []];
        yield 'a role that cannot be given' => [$save, self::OWNER, ['role' => 'owner'] + $values, [], false, 'Не збережено.', ['role' => 'Власник не належить жодному сайту: створіть його командою bin/semitexa user:add --role=owner.']];
        yield 'one\'s own email' => [$save, self::OWNER, ['displayName' => 'Boss', 'email' => 'a@b.test', 'role' => 'owner', 'status' => 'active'], ['userId' => self::OWNER, 'shownEmail' => 'boss@cloud.test'], false, 'Не збережено.', ['email' => 'Вашу ел. пошту змінює інший адміністратор або команда bin/semitexa user:email.']];
        yield 'an email that is none' => [$save, self::OWNER, ['email' => 'nowhere'] + $values, [], false, 'Не збережено.', ['email' => 'Це не адреса ел. пошти.']];
        yield 'a row written meanwhile' => [$save, self::OWNER, ['displayName' => 'stale'] + $values, [], false, 'Цього користувача тим часом змінили: відкрийте картку знову й повторіть.', []];
        yield 'an account that keeps what it had' => [$save, self::OWNER, ['displayName' => 'Off', 'email' => 'off@clinic.test', 'role' => 'member', 'status' => 'active'], ['userId' => 'off', 'shownEmail' => 'off@clinic.test', 'shownRole' => 'member', 'shownStatus' => 'disabled'], false, 'Не збережено: не все, що акаунт мав раніше, вдалося скасувати, тож увійти з ним поки не можна. Повторіть спробу; причина в журналі сервера.', []];
        yield 'nobody there to save' => [$save, self::OWNER, $values, ['userId' => 'nobody'], false, 'Такого користувача немає.', []];
        yield 'the window is closed to them' => [$save, null, $values, [], false, $closed, []];

        $reset = UserResetLinkAction::class;
        yield 'a link asked for' => [$reset, self::OWNER, [], [], true, 'Посилання замовлено. Лист не піде, якщо акаунт вичерпав свій ліміт посилань або пошта не працює; про збій пошти скаже журнал сервера.', []];
        yield 'a link nobody can send' => [$reset, self::OWNER, [], ['userId' => self::SECOND], false, 'Листи для зміни пароля не налаштовано: задайте PLATFORM_USER_RESET_URL.', []];
        yield 'a link nobody could use' => [$reset, self::OWNER, [], ['userId' => 'off'], false, 'Акаунту, з яким не можна увійти, посилання не надсилають: спершу зробіть його активним.', []];
        yield 'a link to nobody' => [$reset, self::OWNER, [], ['userId' => 'nobody'], false, 'Такого користувача немає.', []];
        yield 'a link, the window closed' => [$reset, null, [], [], false, $closed, []];

        $revoke = UserAgentRevokeAction::class;
        yield 'an agent sent away' => [$revoke, self::OWNER, [], ['tokenId' => '{token}'], true, 'Відкликано.', []];
        yield 'an agent that is not there' => [$revoke, self::OWNER, [], ['tokenId' => 'none'], false, 'Такого агента немає.', []];
        yield 'an agent an admin sends away' => [$revoke, 'admin', [], ['tokenId' => '{token}'], false, 'Відкликати агента може лише власник.', []];

        $action = UserExtensionAction::class;
        yield 'a module\'s button' => [$action, self::OWNER, [], ['userAction' => 'plan.reset'], true, 'План скинуто (uk)', []];
        yield 'a module\'s button that fails' => [$action, self::OWNER, [], ['userAction' => 'plan.reset', 'userId' => self::SECOND], false, 'Дія не вдалася; причина в журналі сервера.', []];
        yield 'a module\'s button not for them' => [$action, 'admin', [], ['userAction' => 'plan.reset'], false, 'Для цього користувача ця дія вам недоступна.', []];
        yield 'a module that is gone' => [$action, self::OWNER, [], ['userAction' => 'gone'], false, 'Цієї дії тут уже немає: відкрийте картку знову.', []];
        yield 'a module\'s button for nobody' => [$action, self::OWNER, [], ['userAction' => 'plan.reset', 'userId' => 'nobody'], false, 'Такого користувача немає.', []];
        yield 'a module\'s button, the window closed' => [$action, null, [], ['userAction' => 'plan.reset'], false, $closed, []];
    }

    /**
     * @param class-string<UserSaveAction|UserResetLinkAction|UserAgentRevokeAction|UserExtensionAction> $button
     * @param array<string, scalar|null> $values
     * @param array<string, string> $props
     * @param array<string, string> $errors
     */
    #[Test]
    #[DataProvider('answers')]
    public function a_button_of_a_card_answers_in_the_language(string $button, ?string $visitor, array $values, array $props, bool $accepted, string $message, array $errors): void
    {
        $this->users['off'] = new PlatformUser(id: 'off', email: 'off@clinic.test', passwordHash: 'x', displayName: 'Off', tenantId: 'clinic', role: UserRole::Member, status: UserStatus::Disabled);
        $this->users['admin'] = new PlatformUser(id: 'admin', email: 'admin@clinic.test', passwordHash: 'x', displayName: 'Ada', tenantId: 'clinic', role: UserRole::Admin);
        UsersExtensions::add(new SpeakingPlan());
        $this->consoleSpeaks('uk', $visitor);
        $props = array_map(fn (string $value): string => $value === '{token}' ? $this->agent('Claude', self::OWNER, '2026-12-24 08:13:00', '2999-01-01 00:00:00') : $value, $props);

        $answer = $this->button($button, mailer: ($props['userId'] ?? '') !== self::SECOND)->handle(new UiFormSubmitActionContext(
            formInstanceId: 'f', actionName: 'a', dispatchId: 'd', values: $values, fields: [], submitResult: UiFormSubmitResult::nothingToValidate(),
            props: $props + ['userId' => self::ANNA, 'shownEmail' => 'anna@clinic.test', 'shownRole' => 'editor', 'shownStatus' => 'active'],
        ));

        self::assertSame([$accepted, $message, $errors], [$answer->accepted, $answer->message, $answer->fieldErrors]);
        self::assertSame('en', LocaleContextStore::getLocale(), 'the request goes on in its own');
    }

    /** platform-user has the English: a sentence of its own that is changed or added is changed or added here. */
    #[Test]
    public function every_reason_of_platform_user_has_its_sentence_in_each_language(): void
    {
        $params = ['max' => 480, 'days' => '7, 30, 90'];
        $said = [];
        foreach (AccountRefusal::cases() as $why) {
            self::assertSame($why->message($params), new OsWords('en')->why($why, $params), $why->value);
            $said[$why->value] = new OsWords('uk')->why($why, $params);
            self::assertNotSame('', trim($said[$why->value]), $why->value);
        }

        self::assertGreaterThan(20, \count($said));
        self::assertSame([], array_values(preg_grep('~[A-Za-z{}]~', (array) preg_replace('~bin/semitexa( user:(add --role=owner|email))?~', '', $said)) ?: []));
        self::assertSame('Причина довша за 480 символів.', $said['long_reason']);
        self::assertSame('Оберіть, скільки днів: 7, 30, 90.', $said['days_not_offered']);
    }

    /** platform-user may be the newer of the two. */
    #[Test]
    public function a_reason_the_packs_do_not_have_yet_is_said_in_its_english(): void
    {
        $shipped = new \ReflectionProperty(OsWords::class, 'shipped');
        $before = $shipped->getValue();
        $shipped->setValue(null, []);
        Translator::reset();
        try {
            self::assertSame('The reason is longer than 5 characters.', new OsWords('uk')->why(AccountRefusal::LongReason, ['max' => 5]));
        } finally {
            $shipped->setValue(null, $before);
        }
    }

    #[Test]
    public function what_stops_signing_in_as_a_user_is_said_in_the_language(): void
    {
        $this->consoleSpeaks('uk');
        $env = [];
        foreach (['TENANT_CLINIC_DOMAIN', 'TENANT_CLOUD_DOMAIN', 'APP_URL'] as $name) {
            $env[$name] = getenv($name);
            putenv($name);
        }
        try {
            self::assertSame('Спершу увійдіть у консоль.', $this->startActing(self::ANNA, signedIn: false));
            self::assertSame('Такого користувача немає.', $this->startActing('nobody'));
            self::assertSame('Від імені власника не входить ніхто.', $this->startActing(self::SECOND));
            self::assertSame('Адреса сайту clinic тут невідома: задайте його TENANT_…_DOMAIN або відкрийте «Користувачі» на тому сайті.', $this->startActing(self::ANNA));
            putenv('TENANT_CLINIC_DOMAIN=clinic.test');
            self::assertSame('Повернутися не вийде: адреса цієї консолі невідома. Задайте APP_URL.', $this->startActing(self::ANNA));
            self::assertSame('Повернутися не вийде: адреса цієї консолі невідома. Задайте її TENANT_…_DOMAIN.', $this->startActing(self::ANNA, from: 'cloud'));
            putenv('APP_URL=https://cloud.test');
            self::assertSame('Причина довша за 500 символів.', $this->startActing(self::ANNA, reason: str_repeat('я', 501)));
        } finally {
            foreach ($env as $name => $value) {
                putenv($value === false ? $name : "{$name}={$value}");
            }
        }
    }

    #[Test]
    public function an_agent_that_gets_no_token_is_told_why_in_the_language(): void
    {
        $this->consoleSpeaks('uk');
        $this->act(self::OWNER, 'Fix', '2026-12-24 08:13:00', '2999-01-01 00:00:00');
        [$act] = $this->acts->acts(self::ANNA);

        $this->expectExceptionMessage('Назвіть агента, не більше ніж 100 символів.');
        $this->tokens->issue($this->users[self::ANNA], '', $act, 7);
    }

    /** @param string|null $visitor who is signed in, and whose console it is; null: nobody, and the site's */
    private function consoleSpeaks(string $language, ?string $visitor = null): void
    {
        AuthContextStore::setUser($visitor === null ? null : new UserPrincipal($this->users[$visitor]));
        new SettingsReadCache()->rememberModule($this->site, 'os', $visitor, [new Setting('1', null, $visitor, 'os', 'locale', json_encode($language, JSON_THROW_ON_ERROR))]);
    }

    /** Two owners' sign-ins as Anna and two owners' agents: one of each goes on, one is over. */
    private function history(): void
    {
        $now = $this->act('01900000-0000-7000-8000-00000000dead', 'Fix <i>', '2026-12-24 09:13:00', '2999-01-01 00:00:00');
        $this->did($now, 'POST /os/notes/save', '2026-12-24 09:14:00');
        $this->act(self::SECOND, 'Look', '2026-12-23 09:13:00', '2026-12-23 10:13:00', '2026-12-23 09:20:00');
        $this->agent('Claude <i>', self::OWNER, '2026-12-24 08:13:00', '2999-01-01 00:00:00');
        $this->agent('Codex', self::SECOND, '2026-12-20 08:13:00', '2026-12-27 08:13:00', '2026-12-24 10:00:00', used: '2026-12-24 09:30:00');
    }

    /** @return string the act's id */
    private function act(string $owner, string $reason, string $from, string $until, ?string $ended = null, bool $agent = false): string
    {
        $id = bin2hex(random_bytes(16));
        $this->orm->getAdapter()->execute(
            'INSERT INTO platform_user_act VALUES (:id, :id, :owner, :signin, 0, :target, :site, :reason, :from, :until, :from, :ended, :why)',
            ['id' => $id, 'owner' => $owner, 'signin' => $agent ? '' : 'handle', 'target' => self::ANNA, 'site' => 'clinic', 'reason' => $reason, 'from' => $from, 'until' => $until, 'ended' => $ended, 'why' => $ended === null ? null : 'left'],
        );

        return $id;
    }

    private function did(string $act, string $action, string $at): void
    {
        $this->orm->getAdapter()->execute('INSERT INTO platform_user_act_event VALUES (:id, :act, :action, :at, 1)', ['id' => bin2hex(random_bytes(8)), 'act' => $act, 'action' => $action, 'at' => $at]);
    }

    /** @return string its token's id */
    private function agent(string $name, string $owner, string $from, string $until, ?string $ended = null, ?string $used = null): string
    {
        $act = $this->act($owner, $name, $from, $until, $ended, agent: true);
        $token = $this->createWithDependencies(MachineCredentialIssuer::class, ['credentials' => $this->createWithDependencies(MachineCredentialRepository::class, ['orm' => $this->orm])])
            ->issueForAct($act, self::ANNA, 'clinic', $name, new \DateTimeImmutable('2999-01-01 00:00:00Z'))->credential;
        $this->orm->getAdapter()->execute('UPDATE api_machine_credentials SET created_at = :from, last_used_at = :used WHERE client_name = :name', ['from' => $from, 'used' => $used, 'name' => $name]);
        if ($used !== null) {
            $this->did($act, 'POST /mcp tools/call cms_page_update', $used);
        }

        return $token->getId();
    }

    private function page(string $ref): UsersAppResource
    {
        $payload = new UsersAppPayload();
        $payload->setRef($ref);

        return $this->createWithDependencies(UsersAppHandler::class, ['users' => $this->repository(), 'acts' => $this->acts, 'tokens' => $this->tokens])->handle($payload, new UsersAppResource());
    }

    /** @param class-string<UserSaveAction|UserResetLinkAction|UserAgentRevokeAction|UserExtensionAction> $class */
    private function button(string $class, bool $mailer): UserSaveAction|UserResetLinkAction|UserAgentRevokeAction|UserExtensionAction
    {
        $policy = new OsAuthPolicy();
        (new \ReflectionProperty($policy, 'authFlag'))->setValue($policy, '1');
        $services = ['users' => $this->repository(), 'access' => $this->createWithDependencies(OsConsoleAccess::class, ['policy' => $policy])];
        $resets = $this->createWithDependencies(PasswordResetService::class, ['users' => $services['users'], 'mailer' => $mailer ? $this->createStub(PasswordResetMailerInterface::class) : new UnconfiguredPasswordResetMailer()]);

        return match ($class) {
            UserSaveAction::class => $this->createWithDependencies($class, $services + ['disabled' => $this->accountThatKeepsWhatItHad(), 'emails' => new AccountEmail(), 'orm' => $this->orm]),
            UserResetLinkAction::class => $this->createWithDependencies($class, $services + ['resets' => $resets]),
            UserAgentRevokeAction::class => $this->createWithDependencies($class, $services + ['tokens' => $this->tokens]),
            default => $this->createWithDependencies($class, $services),
        };
    }

    private function accountThatKeepsWhatItHad(): DisabledAccount
    {
        $events = $this->createStub(EventDispatcherInterface::class);
        $events->method('dispatch')->willThrowException(new \RuntimeException('a token could not be revoked'));

        return $this->createWithDependencies(DisabledAccount::class, ['signIns' => $this->createStub(SignInRegistry::class), 'acting' => $this->acts, 'journal' => $this->createStub(SecurityJournal::class), 'events' => $events]);
    }

    /** @param string $from the site whose console it is */
    private function startActing(string $user, bool $signedIn = true, string $from = '', string $reason = 'Fix'): string
    {
        $held = [];
        $session = $this->createStub(SessionInterface::class);
        $session->method('getPayload')->willReturnCallback(static function (string $class) use (&$held): object { return $held[$class] ??= new $class(); });
        $session->method('setPayload')->willReturnCallback(static function (object $payload) use (&$held): void { $held[$payload::class] = $payload; });
        $context = new DefaultTenantContext();
        $context->setLayers(new OrganizationValue($from));
        $tenants = $this->createStub(TenantContextStoreInterface::class);
        $tenants->method('tryGet')->willReturn($context);
        $admins = $this->createWithDependencies(OsAdminSession::class, ['users' => $this->repository(), 'preferences' => $this->createWithDependencies(OsPreferences::class, ['settings' => $this->createStub(SettingsStoreInterface::class)])]);
        if ($signedIn) {
            $admins->signIn($session, $this->users[self::OWNER], 'Firefox on Linux');
        }
        $payload = new ActStartPayload();
        $payload->setUserId($user);
        $payload->setReason($reason);
        $answer = $this->createWithDependencies(ActStartHandler::class, [
            'session' => $session, 'admins' => $admins, 'users' => $this->repository(), 'acts' => $this->acts, 'sites' => $this->createWithDependencies(OsSiteAddress::class, ['tenants' => $tenants]),
        ])->handle($payload, new ResourceResponse());
        self::assertSame(422, $answer->getStatusCode());

        /** @var array{error: string} $said */
        $said = json_decode((string) $answer->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return $said['error'];
    }

    private function repository(): PlatformUserRepositoryInterface
    {
        $users = $this->createStub(PlatformUserRepositoryInterface::class);
        $users->method('findById')->willReturnCallback(fn (string $id): ?PlatformUser => $this->users[$id] ?? null);
        $users->method('update')->willReturnCallback(static function (PlatformUser $user): void {
            if ($user->getDisplayName() === 'stale') {
                throw new StaleAggregateException('changed meanwhile');
            }
        });

        return $users;
    }

    /** The page as a browser gets it, its components apart. */
    private static function rendered(UsersAppResource $page): string
    {
        $loader = new FilesystemLoader();
        $loader->addPath(self::VIEW . '/templates', 'project-layouts-Os');
        $twig = new Environment($loader, ['strict_variables' => true, 'cache' => false]);
        foreach (['ui_page_sse_session_meta', 'semantic_head', 'asset_head', 'asset_body', 'asset_require', 'inject_scripts', 'theme_skin_css', 'asset'] as $function) {
            $twig->addFunction(new TwigFunction($function, static fn (): string => ''));
        }
        $twig->addFunction(new TwigFunction('theme_info', static fn (): array => []));
        $twig->addFunction(new TwigFunction('locale', LocaleContextStore::getLocale(...)));
        $twig->addFunction(new TwigFunction('os_window', new OsWindowTwigExtension()->window(...)));
        $twig->addFunction(new TwigFunction('ui_form_fields', static fn (string $action): array => $action === UserSaveAction::NAME ? new UserSaveAction()->fields() : []));
        $twig->addFunction(new TwigFunction('ui_field_props', static fn (UiField $field): array => ['label' => $field->label, 'help' => $field->help, 'options' => $field->options]));
        $twig->addFunction(new TwigFunction('component', self::component(...), ['is_safe' => ['html']]));

        return $twig->render('@project-layouts-Os/users-app.html.twig', $page->getRenderContext());
    }

    /**
     * A component is what it was told to say, in the order of its props.
     *
     * @param array{title?: ?string, submitText?: ?string, ariaLabel?: ?string, statusInitialMessage?: ?string, label?: ?string, help?: ?string, placeholder?: ?string,
     *     options?: list<array{label: string}>, rowActions?: list<array{label: string}>, emptyMessage?: ?string} $props
     * @param array{content?: string} $slots
     */
    private static function component(string $name, array $props, array $slots = []): string
    {
        $said = [];
        foreach (['title', 'submitText', 'ariaLabel', 'statusInitialMessage', 'label', 'help', 'placeholder'] as $prop) {
            $said[] = $props[$prop] ?? '';
        }
        array_push($said, ...array_column([...($props['options'] ?? []), ...($props['rowActions'] ?? [])], 'label'));
        $said[] = $props['emptyMessage'] ?? '';

        return "<section data-component=\"{$name}\"><p>" . implode('</p><p>', array_map(OsWords::escaped(...), array_filter($said))) . '</p>' . ($slots['content'] ?? '') . '</section>';
    }

    /** @return list<string> what a person sees on it, or hears of it */
    private static function texts(string $page): array
    {
        $document = \Dom\HTMLDocument::createFromString($page, LIBXML_NOERROR);
        $seen = [];
        foreach (new \Dom\XPath($document)->query('//text()[not(ancestor::*[local-name()="script" or local-name()="style"])] | //@placeholder | //@aria-label') as $node) {
            $seen[] = trim((string) preg_replace('/\s+/', ' ', (string) $node->nodeValue));
        }

        return array_values(array_filter($seen, static fn (string $text): bool => $text !== ''));
    }

    /** @return list<string> */
    private static function elements(string $page): array
    {
        return array_map(static fn (\Dom\Element $element): string => $element->localName, array_values(iterator_to_array(\Dom\HTMLDocument::createFromString($page, LIBXML_NOERROR)->querySelectorAll('*'))));
    }

    /** @return array<string, string> */
    private static function pack(string $language): array
    {
        /** @var array<string, string> $pack */
        $pack = json_decode((string) file_get_contents(self::VIEW . "/locales/{$language}.json"), true, 8, JSON_THROW_ON_ERROR);

        return $pack;
    }
}

/** A module that says what language it was asked in, as one with a catalogue of its own would. */
final class SpeakingPlan implements UsersColumnInterface, UserCardSectionInterface, UserCardActionInterface
{
    public function column(): UiField { return Field::text('plan')->label('План (' . LocaleContextStore::getLocale() . ')'); }
    public function values(array $userIds): array { return array_fill_keys($userIds, 'Безкоштовний (' . LocaleContextStore::getLocale() . ')'); }
    public function title(): string { return 'План говорить ' . LocaleContextStore::getLocale(); }
    public function render(PlatformUser $user, UserPrincipal $visitor): ?string { return $user->isOwner() ? null : '<p>Безкоштовний (' . LocaleContextStore::getLocale() . ')</p>'; }
    public function name(): string { return 'plan.reset'; }
    public function label(): string { return 'Скинути план'; }
    public function confirm(): string { return 'План буде скинуто'; }
    public function offers(PlatformUser $user, UserPrincipal $visitor): bool { return $visitor->isOwner(); }
    public function run(PlatformUser $user, UserPrincipal $visitor): UiFormSubmitActionResult { return $user->isOwner() ? throw new \RuntimeException('down') : UiFormSubmitActionResult::accepted('План скинуто (' . LocaleContextStore::getLocale() . ')'); }
}

/** It fails, and cannot say its name either. */
final class UnnamedSection implements UserCardSectionInterface
{
    public function title(): string { throw new \RuntimeException('no name'); }
    public function render(PlatformUser $user, UserPrincipal $visitor): ?string { throw new \RuntimeException('down'); }
}
