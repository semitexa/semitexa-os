<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\AttributeDiscovery;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Discovery\RouteRegistry;
use Semitexa\Core\ModuleRegistry;
use Semitexa\Os\Domain\Contract\OsMemberSurfaceInterface;
use Semitexa\Os\Domain\Contract\OsSurfacePayloadInterface;

/**
 * Whose state every console surface shows (tk-osbase-isolation-suite).
 *
 * Several accounts share one console, so each surface either keeps what a
 * person did as that person's own, or shows something shared on purpose: what
 * an admin sets for the whole site, the install's own tools, the site's
 * content. Leaving it unsaid is how a per-site store leaks one person's text to
 * the next (the Notes app kept one note per browser until os#56). So every
 * route whose payload is a console surface has a row here:
 *
 *  - OWN: each account sees only its own; the row names the test that signs
 *    in two accounts and proves it.
 *  - SHARED: one state for the site (or the install), on purpose; the row
 *    says why. A member never opens one: members are strangers.
 *  - STATELESS: the server keeps nothing for it.
 *
 * A route added without a row fails, and so does a row left behind by a route
 * that is gone. Rows of sibling packages that are not installed are skipped.
 */
final class OsAccountIsolationCoverageTest extends TestCase
{
    private const OWN = 'own';
    private const SHARED = 'shared';
    private const STATELESS = 'stateless';

    private const CONVERSATION = 'Semitexa\\Os\\Tests\\Unit\\Service\\ConversationPerAccountTest::each_account_reads_and_clears_only_its_own_conversation';
    private const SESSION_LOG = 'Semitexa\\Os\\Tests\\Unit\\Service\\OsPrivateSessionTest::what_one_person_asked_the_other_is_not_shown';
    private const PREFERENCES = 'Semitexa\\Os\\Tests\\Unit\\Service\\OsPrivatePreferencesTest::what_one_person_sets_the_other_does_not_see';
    private const WINDOWS = 'Semitexa\\Os\\Tests\\Unit\\Auth\\OsMemberAudienceTest::a_member_s_open_windows_are_their_own';
    private const PROCESSES = 'Semitexa\\Os\\Tests\\Unit\\Service\\ProcessPerAccountTest::an_editor_and_a_member_see_their_own_processes_and_a_manager_sees_all';
    private const TOKENS = 'Semitexa\\Os\\Tests\\Unit\\Handler\\SettingsTokensTest::a_token_is_revoked_by_its_owner_only';
    private const SESSIONS = 'Semitexa\\Os\\Tests\\Unit\\Handler\\SettingsSessionsTest::another_account_s_session_cannot_be_ended_by_its_id';
    private const WAYS = 'Semitexa\\Os\\Tests\\Unit\\Auth\\OsExternalSignInTest::a_way_is_taken_away_by_its_owner_and_the_only_one_stays';
    private const NOTES = 'Semitexa\\Os\\Tests\\Unit\\Service\\NotesPerAccountTest::each_account_reads_only_the_note_it_saved';
    /** The site's own map beside it is read by its staff and changed there by nobody. */
    private const MEMORY = 'Semitexa\\Os\\Tests\\Unit\\Service\\MemoryPerAccountTest::what_one_person_told_the_assistant_another_does_not_read_anywhere';

    /**
     * @var array<string, array{0: self::OWN|self::SHARED|self::STATELESS, 1: string}>
     */
    private const STATE = [
        // The conversation and what the assistant does from it: the person's own.
        'Semitexa\\Os\\Application\\Payload\\Request\\WeaveGraphPayload' => [self::OWN, self::MEMORY],
        'Semitexa\\Os\\Application\\Payload\\Request\\WeaveProjectsPayload' => [self::OWN, self::MEMORY],
        'Semitexa\\Os\\Application\\Payload\\Request\\WeaveNodeAddPayload' => [self::OWN, self::MEMORY],
        'Semitexa\\Os\\Application\\Payload\\Request\\WeaveNodeRemovePayload' => [self::OWN, self::MEMORY],
        'Semitexa\\Os\\Application\\Payload\\Request\\WeaveNodeSavePayload' => [self::OWN, self::MEMORY],
        'Semitexa\\Os\\Application\\Payload\\Request\\WeaveAttachPayload' => [self::OWN, self::MEMORY],
        'Semitexa\\Os\\Application\\Payload\\Request\\ConversationPayload' => [self::OWN, self::CONVERSATION],
        'Semitexa\\Os\\Application\\Payload\\Request\\SessionEndPayload' => [self::OWN, self::SESSIONS],
        'Semitexa\\Os\\Application\\Payload\\Request\\TokenIssuePayload' => [self::OWN, self::TOKENS],
        'Semitexa\\Os\\Application\\Payload\\Request\\TokenRevokePayload' => [self::OWN, self::TOKENS],
        'Semitexa\\Os\\Application\\Payload\\Request\\ExternalSignInEndPayload' => [self::OWN, self::WAYS],
        // Starts an owner's act and answers its one-time link; who may is OsActingTest's.
        'Semitexa\\Os\\Application\\Payload\\Request\\ActStartPayload' => [self::STATELESS, 'Shows nothing kept: it starts an act and answers the link to it.'],
        'Semitexa\\Os\\Application\\Payload\\Request\\AgentAnswerPayload' => [self::OWN, 'Semitexa\\Os\\Tests\\Unit\\Auth\\OsAgentConnectionTest::the_code_is_for_the_person_who_said_yes'],
        'Semitexa\\Os\\Application\\Payload\\Request\\AgentEndPayload' => [self::OWN, 'Semitexa\\Os\\Tests\\Unit\\Handler\\SettingsConnectedAppsTest::a_connection_is_seen_and_ended_by_its_own_account_only'],
        'Semitexa\\Os\\Application\\Payload\\Request\\ConversationClearPayload' => [self::OWN, self::CONVERSATION],
        'Semitexa\\Os\\Application\\Payload\\Request\\ProactivePayload' => [self::OWN, self::CONVERSATION],
        'Semitexa\\Os\\Application\\Payload\\Request\\IntentPayload' => [self::OWN, self::CONVERSATION],
        'Semitexa\\Os\\Application\\Payload\\Request\\ApproveSkillPayload' => [self::OWN, self::CONVERSATION],
        'Semitexa\\Os\\Application\\Payload\\Request\\ApprovePipelinePayload' => [self::OWN, self::CONVERSATION],
        // The session log, and the suggestions ranked from it.
        'Semitexa\\Os\\Application\\Payload\\Request\\SnapshotPayload' => [self::OWN, self::SESSION_LOG],
        'Semitexa\\Os\\Application\\Payload\\Request\\SuggestionsPayload' => [self::OWN, self::SESSION_LOG],
        // Preferences, the skin and the Settings window (the assistant's name stays the site's).
        'Semitexa\\Os\\Application\\Payload\\Request\\PreferencesPayload' => [self::OWN, self::PREFERENCES],
        'Semitexa\\Os\\Application\\Payload\\Request\\PreferencesUpdatePayload' => [self::OWN, self::PREFERENCES],
        // Whether strangers may sign up is the site's decision, made by its staff.
        'Semitexa\\Os\\Application\\Payload\\Request\\RegistrationUpdatePayload' => [self::SHARED, 'whether the site takes new accounts is the site\'s, set by its owner or admin'],
        'Semitexa\\Os\\Application\\Payload\\Request\\ProductNameUpdatePayload' => [self::SHARED, 'the product a site runs is the site\'s, named by its owner or admin'],
        'Semitexa\\Os\\Application\\Payload\\Request\\HomeAppUpdatePayload' => [self::SHARED, 'where the site lands its people is the site\'s, chosen by its owner or admin'],
        'Semitexa\\Os\\Application\\Payload\\Request\\SiteSkinUpdatePayload' => [self::SHARED, 'the site\'s look is the site\'s, shared by its owner or admin'],
        'Semitexa\\Os\\Application\\Payload\\Request\\SettingsAppPayload' => [self::OWN, self::PREFERENCES],
        'Semitexa\\Os\\Application\\Payload\\Request\\SkinPayload' => [self::OWN, 'Semitexa\\Os\\Tests\\Unit\\Branding\\OsSiteSkinTest::a_member_with_no_skin_wears_the_sites_and_their_own_wins'],
        // Open windows.
        'Semitexa\\Os\\Application\\Payload\\Request\\DialogsListPayload' => [self::OWN, self::WINDOWS],
        'Semitexa\\Os\\Application\\Payload\\Request\\OpenDialogPayload' => [self::OWN, self::WINDOWS],
        'Semitexa\\Os\\Application\\Payload\\Request\\DialogStatePayload' => [self::OWN, self::WINDOWS],
        'Semitexa\\Os\\Application\\Payload\\Request\\DialogClosePayload' => [self::OWN, self::WINDOWS],
        // Processes: each role sees the ones it started; managers see all.
        'Semitexa\\Os\\Application\\Payload\\Request\\ProcessListPayload' => [self::OWN, self::PROCESSES],
        'Semitexa\\Os\\Application\\Payload\\Request\\ProcessFeedPayload' => [self::OWN, self::PROCESSES],
        'Semitexa\\Os\\Application\\Payload\\Request\\ProcessReportPayload' => [self::OWN, 'Semitexa\\Os\\Tests\\Unit\\Service\\ProcessPerAccountTest::an_id_reaches_only_the_reporters_own_process'],
        // Notes, the calendar, the person's own password.
        'Semitexa\\Os\\Application\\Payload\\Request\\NotesAppPayload' => [self::OWN, self::NOTES],
        'Semitexa\\Os\\Application\\Payload\\Request\\NotesSavePayload' => [self::OWN, self::NOTES],
        'Semitexa\\Os\\Application\\Payload\\Request\\CalendarAppPayload' => [self::OWN, 'Semitexa\\Os\\Tests\\Integration\\ClaimDesktopCalendarTest::anywhere_else_nothing_changes'],
        'Semitexa\\Os\\Application\\Payload\\Request\\PasswordChangePayload' => [self::OWN, 'Semitexa\\Os\\Tests\\Unit\\Auth\\PasswordChangeTest::the_right_current_password_sets_a_new_one'],

        // The install's own tools: one for the install, opened by its owner only.
        'Semitexa\\Os\\Application\\Payload\\Request\\TerminalAppPayload' => [self::SHARED, 'the install\'s console skills, run by its owner (an operator surface)'],
        'Semitexa\\Os\\Application\\Payload\\Request\\TerminalRunPayload' => [self::SHARED, 'as the terminal'],
        'Semitexa\\Os\\Application\\Payload\\Request\\QueuesAppPayload' => [self::SHARED, 'the install\'s queues (an operator surface)'],
        'Semitexa\\Os\\Application\\Payload\\Request\\UpdatesAppPayload' => [self::SHARED, 'the install\'s versions and update runs (an operator surface)'],
        'Semitexa\\Os\\Application\\Payload\\Request\\ProvidersAppPayload' => [self::SHARED, 'the platform\'s connections to model providers, without their keys (an operator surface)'],
        'Semitexa\\Os\\Application\\Payload\\Request\\ProviderConnectionSavePayload' => [self::SHARED, 'as the connections to model providers'],
        'Semitexa\\Os\\Application\\Payload\\Request\\ProviderConnectionActPayload' => [self::SHARED, 'as the connections to model providers'],
        'Semitexa\\Os\\Application\\Payload\\Request\\ProviderModelsPayload' => [self::SHARED, 'as the connections to model providers'],
        // What the site's admins set for everyone.
        'Semitexa\\Os\\Application\\Payload\\Request\\PromptsAppPayload' => [self::SHARED, 'the assistant\'s prompts are the site\'s, edited by its staff'],
        'Semitexa\\Os\\Application\\Payload\\Request\\PromptsHistoryPayload' => [self::SHARED, 'as the prompts'],
        'Semitexa\\Os\\Application\\Payload\\Request\\PromptsSavePayload' => [self::SHARED, 'as the prompts'],
        // The accounts themselves: who sees which is platform-user's rule (UserAdministration).
        'Semitexa\\Os\\Application\\Payload\\Request\\UsersAppPayload' => [self::SHARED, 'the site\'s accounts, administered by its owner or admin; another site\'s card answers 404 to an admin'],
        'Semitexa\\Os\\Application\\Payload\\Request\\UsersFeed' => [self::SHARED, 'as the accounts'],
        // The site's content and tools its staff share.
        'Semitexa\\Cms\\Application\\Payload\\Request\\ContentEditorPayload' => [self::SHARED, 'the site\'s published content, edited by its staff'],
        'Semitexa\\Cms\\Application\\Payload\\Request\\ContentCreatePayload' => [self::SHARED, 'as the content editor'],
        'Semitexa\\Cms\\Application\\Payload\\Request\\ContentSavePayload' => [self::SHARED, 'as the content editor'],
        'Semitexa\\Cms\\Application\\Payload\\Request\\ContentDeletePayload' => [self::SHARED, 'as the content editor'],
        'Semitexa\\Cms\\Application\\Payload\\Request\\ContentImageUploadPayload' => [self::SHARED, 'as the content editor'],
        'Semitexa\\Tasks\\Application\\Payload\\Request\\TasksAppPayload' => [self::SHARED, 'the staff\'s shared task list; a person\'s own tasks are idea-tasks-per-account'],
        'Semitexa\\Tasks\\Application\\Payload\\Request\\TasksListPayload' => [self::SHARED, 'as the task list'],
        'Semitexa\\Tasks\\Application\\Payload\\Request\\TasksMutatePayload' => [self::SHARED, 'as the task list'],
        'Semitexa\\Files\\Application\\Payload\\Request\\FilesAppPayload' => [self::SHARED, 'the install\'s files, for its staff'],
        'Semitexa\\OsApps\\Application\\Payload\\Request\\AppsPayload' => [self::SHARED, 'which apps the site has and who may use them, set by its owner or admin'],
        'Semitexa\\WebApps\\Application\\Payload\\Request\\WebAppsListPayload' => [self::SHARED, 'the site\'s web apps, added by its admins'],
        'Semitexa\\WebApps\\Application\\Payload\\Request\\WebAppOpenPayload' => [self::SHARED, 'as the web apps'],
        'Semitexa\\WebApps\\Application\\Payload\\Request\\WebAppRemovePayload' => [self::SHARED, 'as the web apps'],
        'Semitexa\\WebApps\\Application\\Payload\\Request\\WebAppLaunchPayload' => [self::SHARED, 'as the web apps'],
        // Nothing kept on the server.
        'Semitexa\\Music\\Application\\Payload\\Request\\MusicAppPayload' => [self::STATELESS, 'the player keeps its state in the page'],
        'Semitexa\\TicTacToe\\Application\\Payload\\Request\\TicTacToeAppPayload' => [self::STATELESS, 'the board lives in the page'],
        'Semitexa\\TicTacToe\\Application\\Payload\\Request\\TicTacToeMovePayload' => [self::STATELESS, 'a move is answered from the board the page sends'],
    ];

    /**
     * The settings the OS keeps for the whole site, written straight to the
     * store: everything else goes through OsPersonalSetting, which writes the
     * signed-in account's own value. File => the keys it writes, and why they
     * are the site's.
     *
     * @var array<string, string>
     */
    private const SHARED_SETTINGS = [
        'Application/Service/OsPreferences.php' => 'assistant_name: the assistant is the site\'s and has one name (every other preference is in OsPreferences::PERSONAL)',
        'Application/Service/Weaver.php' => 'weave.cursor: how far the weaver has read the turn log, one log for the site',
        'Application/Service/OsGraph.php' => 'graph.claimed_by: whose the memory of the time before accounts had their own has become; graph.self_node_id, the centre node of a graph, is each account\'s own and the site\'s where nobody is signed in',
        'Application/Service/OsRegistration.php' => 'registration.open: whether the site takes new accounts, set by its owner or admin',
        'Application/Service/OsProductName.php' => 'product.name: the product the site runs, named by its owner or admin',
        'Application/Service/OsHomeApp.php' => 'home.app: the app the site opens on arrival, chosen by its owner or admin',
        'Application/Service/SkinStore.php' => 'site_skin: the look of everyone who has not picked a skin, shared by the site\'s owner or admin (each person\'s own skin goes through OsPersonalSetting)',
        'Application/Service/OsPersonalSetting.php' => 'the site\'s value itself, written only when nobody is signed in (a desktop install)',
    ];

    /** @var array<class-string, string> payload class => its route, for the messages */
    private array $surfaces = [];

    protected function setUp(): void
    {
        $discovery = new AttributeDiscovery(new ClassDiscovery(), new ModuleRegistry(), new RouteRegistry());
        $discovery->initialize();

        foreach ($discovery->getRoutes() as $route) {
            $class = is_string($route['class'] ?? null) ? $route['class'] : '';
            // A project's own pages (App\…) are its own to answer for.
            if (str_starts_with($class, 'Semitexa\\') && class_exists($class) && is_subclass_of($class, OsSurfacePayloadInterface::class)) {
                $this->surfaces[$class] = (is_string($route['path'] ?? null) ? $route['path'] : '?');
            }
        }
    }

    #[Test]
    public function every_console_surface_says_whose_state_it_shows(): void
    {
        self::assertNotEmpty($this->surfaces, 'discovery found the console\'s routes');
        $unsaid = [];
        foreach ($this->surfaces as $class => $path) {
            if (!array_key_exists($class, self::STATE)) {
                $unsaid[] = "{$path}  [{$class}]";
            }
        }
        sort($unsaid);

        self::assertSame([], $unsaid, "Say whose state these show, in STATE: own (with the two-account test), shared (with why), or stateless:\n  - " . implode("\n  - ", $unsaid));
    }

    #[Test]
    public function no_row_is_left_from_a_route_that_is_gone(): void
    {
        $stale = [];
        foreach (array_keys(self::STATE) as $class) {
            if (array_key_exists($class, $this->surfaces)) {
                continue;
            }
            // A row of a sibling package that is not installed waits for it;
            // any other row without a route is left from a route that is gone.
            if (self::packageInstalled($class)) {
                $stale[] = $class;
            }
        }

        self::assertSame([], $stale, "These rows name no console route any more:\n  - " . implode("\n  - ", $stale));
    }

    #[Test]
    public function every_own_surface_names_a_test_that_exists(): void
    {
        $missing = [];
        foreach (self::STATE as $class => [$kind, $proof]) {
            if ($kind !== self::OWN) {
                continue;
            }
            [$testClass, $method] = array_pad(explode('::', $proof, 2), 2, '');
            // Test classes are not on the app's autoloader (PHPUnit loads them
            // by file), so the proof is looked up in this package's tests/.
            $prefix = 'Semitexa\\Os\\Tests\\';
            $file = dirname(__DIR__) . '/' . str_replace('\\', '/', substr($testClass, strlen($prefix))) . '.php';
            $source = str_starts_with($testClass, $prefix) && is_file($file) ? (string) file_get_contents($file) : '';
            if ($method === '' || preg_match('/#\[Test\]\s+public function ' . preg_quote($method, '/') . '\(/', $source) !== 1) {
                $missing[] = "{$class} => {$proof}";
            }
        }

        self::assertSame([], $missing, "An own surface names the test that proves it; these name none that exists:\n  - " . implode("\n  - ", $missing));
    }

    /** Members are strangers: a surface they open shows nothing but their own. */
    #[Test]
    public function every_surface_a_member_opens_is_their_own(): void
    {
        $shared = [];
        $members = 0;
        foreach (array_keys($this->surfaces) as $class) {
            if (!is_subclass_of($class, OsMemberSurfaceInterface::class)) {
                continue;
            }
            $members++;
            if ((self::STATE[$class][0] ?? null) !== self::OWN) {
                $shared[] = $class;
            }
        }

        self::assertGreaterThan(0, $members, 'discovery found the surfaces members open');

        self::assertSame([], $shared, "A member opens these, but they are not their own:\n  - " . implode("\n  - ", $shared));
    }

    /**
     * No other shared store: a write straight to the settings store, outside
     * the files above, is a value one person sets for everyone.
     */
    #[Test]
    public function only_the_listed_files_write_a_setting_for_the_whole_site(): void
    {
        $src = dirname(__DIR__, 2) . '/src';
        $writers = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $code = file_get_contents($file->getPathname());
            self::assertIsString($code, 'could not read ' . $file->getPathname());
            // A file that holds a settings store and calls ->set( on anything:
            // read as tokens, so spacing, line breaks or a local variable
            // holding the store do not hide the write.
            if (preg_match('/\bSettingsStore(?:Interface)?\b/', $code) === 1 && self::callsSet($code)) {
                $writers[] = substr($file->getPathname(), strlen($src) + 1);
            }
        }
        self::assertNotEmpty($writers, 'the scan read the sources');
        sort($writers);
        $listed = array_keys(self::SHARED_SETTINGS);
        sort($listed);

        self::assertSame($listed, $writers, 'A setting written for the whole site is listed in SHARED_SETTINGS with why; a person\'s own goes through OsPersonalSetting::write.');
    }

    /** OsPreferences keeps one key for the site, the assistant's name; the rest are a person's own. */
    #[Test]
    public function the_one_preference_kept_for_the_site_is_the_assistant_s_name(): void
    {
        $prefs = new \ReflectionClass(\Semitexa\Os\Application\Service\OsPreferences::class);
        $keys = [];
        foreach ($prefs->getReflectionConstants() as $constant) {
            if (str_starts_with($constant->getName(), 'KEY_') && is_string($constant->getValue())) {
                $keys[] = $constant->getValue();
            }
        }
        $personal = $prefs->getConstant('PERSONAL');
        self::assertIsArray($personal);

        self::assertSame(['assistant_name'], array_values(array_diff($keys, $personal)));
    }

    /** Whether the code calls a method named set (`->set(`, whatever the spacing). */
    private static function callsSet(string $code): bool
    {
        $tokens = array_values(array_filter(
            token_get_all($code),
            static fn (array|string $t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));
        foreach ($tokens as $i => $token) {
            if (is_array($token) && in_array($token[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)
                && is_array($tokens[$i + 1] ?? null) && $tokens[$i + 1][0] === T_STRING && strtolower($tokens[$i + 1][1]) === 'set'
                && ($tokens[$i + 2] ?? null) === '(') {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the package a row's class belongs to is installed: this
     * package always is; a sibling (Semitexa\<Name>\...) is semitexa/<name>.
     */
    private static function packageInstalled(string $class): bool
    {
        if (str_starts_with($class, 'Semitexa\\Os\\')) {
            return true;
        }
        $segment = explode('\\', $class)[1] ?? '';

        return $segment !== '' && \Composer\InstalledVersions::isInstalled('semitexa/' . strtolower($segment));
    }
}
