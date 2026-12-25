<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Auth\AuthenticatableInterface;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Os\Application\Handler\PayloadHandler\NotesAppHandler;
use Semitexa\Os\Application\Handler\PayloadHandler\NotesSaveHandler;
use Semitexa\Os\Application\Payload\Request\NotesAppPayload;
use Semitexa\Os\Application\Payload\Request\NotesSavePayload;
use Semitexa\Os\Application\Service\NotesStore;
use Semitexa\Platform\Settings\Domain\Contract\PersonalSettingClaimsInterface;
use Semitexa\Platform\Settings\Domain\Contract\SettingsStoreInterface;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;

/**
 * A note is the person's own (tk-osbase-isolation-suite). It used to sit in
 * the browser under one key, so the next account to sign in on the device
 * read it.
 */
final class NotesPerAccountTest extends TestCase
{
    private ?AuthenticatableInterface $userBefore = null;

    private ?AuthResult $resultBefore = null;

    private NotesStore $notes;

    private SettingsStoreInterface&PersonalSettingClaimsInterface $settings;

    /** What somebody else does between a look at the note and the write that follows it. */
    private ?\Closure $meanwhile = null;

    protected function setUp(): void
    {
        $this->userBefore = AuthContextStore::getUser();
        $this->resultBefore = AuthContextStore::getResult();
        $this->nobodyHasANote();
    }

    private function nobodyHasANote(): void
    {
        $this->notes = new NotesStore();
        $this->settings = $this->settings();
        (new \ReflectionProperty($this->notes, 'settings'))->setValue($this->notes, $this->settings);
        (new \ReflectionProperty($this->notes, 'claims'))->setValue($this->notes, $this->settings);
    }

    protected function tearDown(): void
    {
        AuthContextStore::clear();
        if ($this->userBefore !== null) {
            AuthContextStore::setUser($this->userBefore);
        }
        if ($this->resultBefore !== null) {
            AuthContextStore::setResult($this->resultBefore);
        }
    }

    #[Test]
    public function each_account_reads_only_the_note_it_saved(): void
    {
        $this->signIn('anna');
        $this->save('anna\'s plans');

        $this->signIn('bohdan');
        self::assertNull($this->notes->read(), 'bohdan never saved one');
        self::assertSame('', $this->pageData()['text'], 'his page carries a note block, and it is empty');
        self::assertStringNotContainsString('anna', $this->page());
        $this->save('bohdan\'s list');

        $this->signIn('anna');
        self::assertSame('anna\'s plans', $this->notes->read());
        self::assertStringContainsString('anna\'s plans', $this->page());
    }

    /** An open page saves with the cookies the browser has by then (CodeRabbit on os#56). */
    #[Test]
    public function a_page_made_for_one_account_writes_into_no_other(): void
    {
        $this->signIn('anna');
        $annas = $this->pageData()['account'];
        $this->signIn('bohdan');
        $bohdans = $this->pageData()['account'];
        AuthContextStore::clear();
        $desktops = $this->pageData()['account'];
        $this->save('the desktop\'s');
        self::assertCount(3, array_unique([$annas, $bohdans, $desktops]));

        // Somebody else has signed in in another tab; '' is a page from before they said whose they are.
        $this->signIn('bohdan');
        $this->save('bohdan\'s list');
        foreach ([$annas, $desktops, ''] as $account) {
            self::assertSame([409, ['ok' => false, 'error' => 'Not saved: this window was opened for another account. Copy the text and open Notes again.']], $this->answer($this->payload('anna\'s plans', $account)));
        }
        self::assertSame('bohdan\'s list', $this->notes->read());

        // And out again.
        AuthContextStore::clear();
        self::assertSame(409, $this->answer($this->payload('bohdan\'s list', $bohdans))[0]);
        self::assertSame('the desktop\'s', $this->notes->read());

        // With its own account back, the same page saves.
        $this->signIn('anna');
        self::assertSame([200, ['ok' => true]], $this->answer($this->payload('anna\'s plans', $annas)));
        self::assertSame('anna\'s plans', $this->notes->read());
    }

    #[Test]
    public function a_page_does_not_say_which_account_it_was_made_for(): void
    {
        $this->signIn('01a2ac34-3455-753c-b8ec-00c32d2e97c2');

        $mark = $this->pageData()['account'];
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}\z/', $mark);
        $page = $this->page();
        self::assertStringContainsString($mark, $page);
        self::assertStringNotContainsString('01a2ac34', $page);
    }

    #[Test]
    public function an_owner_s_note_is_not_the_site_s_default_for_anyone_else(): void
    {
        $this->signIn('olena', UserRole::Owner);
        $this->save('owner only');

        foreach ([UserRole::Admin, UserRole::Editor, UserRole::Member] as $role) {
            $this->signIn('someone-' . $role->value, $role);
            self::assertNull($this->notes->read(), $role->value . ' sees no note of the owner\'s');
        }
    }

    #[Test]
    public function with_nobody_signed_in_the_desktop_keeps_one_note(): void
    {
        AuthContextStore::clear();
        $this->save('desktop note');

        self::assertSame('desktop note', $this->notes->read());
        $this->signIn('anna');
        self::assertNull($this->notes->read(), 'an editor does not inherit the desktop\'s note');
        $this->signIn('member', UserRole::Member);
        self::assertNull($this->notes->read(), 'nor does a member');
    }

    /** Turning sign-in on does not lose the desktop's note: whoever the console served then still reads it. */
    #[Test]
    public function the_owner_keeps_the_desktop_s_note_once_sign_in_is_on(): void
    {
        AuthContextStore::clear();
        $this->save('desktop note');

        $this->signIn('olena', UserRole::Owner);
        self::assertSame('desktop note', $this->notes->read());
        self::assertFalse($this->notes->mayAdoptDeviceNote(), 'the desktop note is theirs; no browser text is taken over it');

        $this->save('olena\'s own');
        AuthContextStore::clear();
        self::assertSame('desktop note', $this->notes->read(), 'the owner\'s own note never lands in the site\'s');
    }

    /** The text an older version left in the browser belongs to whoever the console served then. */
    #[Test]
    public function only_a_manager_with_no_note_of_their_own_takes_the_device_s_old_note(): void
    {
        $this->signIn('olena', UserRole::Owner);
        self::assertTrue($this->notes->mayAdoptDeviceNote());
        self::assertTrue($this->pageData()['adoptDeviceNote']);
        $this->save('mine now');
        self::assertFalse($this->notes->mayAdoptDeviceNote(), 'not once they have a note');

        $this->signIn('ivan', UserRole::Admin);
        self::assertTrue($this->notes->mayAdoptDeviceNote());

        foreach ([UserRole::Editor, UserRole::Member] as $role) {
            $this->signIn('someone-' . $role->value, $role);
            self::assertFalse($this->notes->mayAdoptDeviceNote(), $role->value . ' never takes it');
            self::assertFalse($this->pageData()['adoptDeviceNote']);
        }

        AuthContextStore::clear();
        self::assertTrue($this->notes->mayAdoptDeviceNote(), 'the desktop takes its own browser\'s note');
    }

    /** The page was told it may take it when it was made; what counts is whether there is a note when it comes. */
    #[Test]
    public function the_device_s_old_note_never_goes_over_a_note(): void
    {
        foreach (['written on the phone meanwhile', ''] as $note) { // one that was cleared is a note too
            $this->signIn('olena-' . strlen($note), UserRole::Owner);
            self::assertTrue($this->pageData()['adoptDeviceNote']);
            $this->save($note);

            self::assertSame([409, ['ok' => false, 'text' => $note]], $this->answer($this->payload('the old one', adopt: true)));
            self::assertSame($note, $this->notes->read());
        }

        // Saved between the look and the write.
        $this->signIn('ivan', UserRole::Admin);
        $this->meanwhile = fn () => $this->notes->write('in the same moment');
        self::assertSame([409, ['ok' => false, 'text' => 'in the same moment']], $this->answer($this->payload('the old one', adopt: true)));
        self::assertSame('in the same moment', $this->notes->read());

        $this->signIn('petro', UserRole::Admin);
        self::assertSame([200, ['ok' => true]], $this->answer($this->payload('the old one', adopt: true)));
        self::assertSame('the old one', $this->notes->read());

        // Nor to anybody it is not offered to, whatever their page asks for.
        $this->signIn('anna');
        self::assertSame([409, ['ok' => false, 'text' => '']], $this->answer($this->payload('the old one', adopt: true)));
        self::assertNull($this->notes->read());
    }

    #[Test]
    public function a_note_longer_than_the_cap_is_refused_and_the_saved_one_is_kept(): void
    {
        $tooLong = str_repeat('x', NotesStore::MAX_BYTES + 1);
        $refused = [422, ['ok' => false, 'error' => 'A note holds at most 64 KiB.']];

        $this->signIn('olena', UserRole::Owner);
        self::assertSame($refused, $this->answer($this->payload($tooLong, adopt: true)));
        self::assertNull($this->notes->read());

        $this->signIn('anna');
        $this->save('kept');
        self::assertSame($refused, $this->answer($this->payload($tooLong)));
        self::assertSame('kept', $this->notes->read());
    }

    #[Test]
    public function a_note_at_the_cap_multibyte_or_empty_is_kept_as_written(): void
    {
        $this->signIn('anna');

        $this->save(str_repeat('x', NotesStore::MAX_BYTES));
        self::assertSame(NotesStore::MAX_BYTES, strlen((string) $this->notes->read()));

        $this->save('нотатка 📝');
        self::assertSame('нотатка 📝', $this->notes->read());
        self::assertSame('нотатка 📝', $this->pageData()['text']);

        $this->save('');
        self::assertSame('', $this->notes->read(), 'cleared, and not null: the note was written empty');
    }

    /** The last words of a closing window go beside a save on its way, and may come before it. */
    #[Test]
    public function of_one_page_s_saves_the_one_sent_later_stays(): void
    {
        $this->signIn('anna');
        $save = fn (string $text, string $page, int $turn): array => $this->answer($this->payload($text, page: $page, turn: $turn));
        $save('the last words', 'desk', 12);
        self::assertSame([200, ['ok' => true]], $save('the last wo', 'desk', 9), 'nothing for the page to say or to send again');
        self::assertSame('the last words', $this->notes->read());
        $save('typed back', 'desk', 13);
        self::assertSame('typed back', $this->notes->read());
        $save('sent again by the browser', 'desk', 13);
        self::assertSame('sent again by the browser', $this->notes->read());

        // Another page numbers its own, and a page of an older version none.
        $save('on the phone', 'phone', 1);
        self::assertSame('on the phone', $this->notes->read());
        $save('the last wor', 'desk', 12);
        self::assertSame('on the phone', $this->notes->read(), 'late, and over what another page saved meanwhile');
        $save('at the desk again', 'desk', 14);
        self::assertSame('at the desk again', $this->notes->read());
        $this->save('from a window open since before');
        self::assertSame('from a window open since before', $this->notes->read());
        $save('', 'desk', 15);
        self::assertSame('', $this->notes->read());

        // The number is one person's as well: the next one's page may have the same.
        $this->signIn('bohdan');
        $save('bohdan\'s list', 'desk', 1);
        self::assertSame('bohdan\'s list', $this->notes->read());

        // And the desktop's, with nobody signed in.
        AuthContextStore::clear();
        $save('the desktop\'s', 'desk', 2);
        $save('the desk', 'desk', 1);
        self::assertSame('the desktop\'s', $this->notes->read());

        // Whoever manages the site reads the desktop's note until they have their own; its saves are not theirs.
        $this->signIn('olena', UserRole::Owner);
        $save('olena\'s own', 'desk', 1);
        self::assertSame('olena\'s own', $this->notes->read());
    }

    /** Every open page has its own number, and nobody has hundreds of them open. */
    #[Test]
    public function the_numbers_of_the_pages_that_saved_last_are_kept(): void
    {
        $this->signIn('anna');
        foreach (range(1, 12) as $page) {
            $this->notes->write("from page {$page}", "page {$page}", 5);
        }
        $this->notes->write('a late one', 'page 5', 4);
        self::assertSame('from page 12', $this->notes->read(), 'the eighth from the last');
        $this->notes->write('from page 5 again', 'page 5', 6);
        $this->notes->write('a late one', 'page 6', 4);
        self::assertSame('from page 5 again', $this->notes->read(), 'a page that saves again takes no other\'s place');

        $kept = $this->settings->getForUser('os', 'notes_last_save', 'anna');
        self::assertIsArray($kept);
        self::assertSame([6, 5, 5, 5, 5, 5, 5, 5], array_values($kept['turns']));
        self::assertSame(array_fill(0, 8, 16), array_map(static fn (int|string $page): int => strlen((string) $page), array_keys($kept['turns'])), 'however long a page\'s name for itself is');
    }

    /** Both are written at once, and each waits for the database between its steps: every order of them is tried. */
    #[Test]
    #[TestWith(['desk', 'the last words'])]
    #[TestWith(['phone', null])]
    public function however_the_steps_of_two_saves_fall_the_one_sent_later_stays(string $page, ?string $stays): void
    {
        $this->signIn('anna');
        $orders = [[]];
        $tried = 0;
        while (($order = array_pop($orders)) !== null) {
            $this->nobodyHasANote();
            $this->notes->write('before');
            $saves = [
                new \Fiber(fn () => $this->notes->write('the last wo', 'desk', 1)),
                new \Fiber(fn () => $this->notes->write('the last words', $page, 2)),
            ];
            $went = [];
            while (($open = array_keys(array_filter($saves, static fn (\Fiber $save): bool => !$save->isTerminated()))) !== []) {
                $next = $order[count($went)] ?? null;
                if ($next === null) {
                    $next = $open[0];
                    if (isset($open[1])) {
                        $orders[] = [...$went, $open[1]];
                    }
                }
                $went[] = $next;
                $saves[$next]->isStarted() ? $saves[$next]->resume() : $saves[$next]->start();
            }
            $last = $this->settings->getForUser('os', 'notes_last_save', 'anna');
            self::assertIsArray($last);
            self::assertContains($last['text'], ['the last wo', 'the last words']); // of two pages' either may be the last
            self::assertSame($stays ?? $last['text'], $this->notes->read(), 'steps: ' . implode(' ', $went));
            $tried++;
        }
        self::assertGreaterThan(500, $tried);
    }

    #[Test]
    public function a_save_whose_account_goes_meanwhile_leaves_nothing_behind(): void
    {
        $this->signIn('anna');
        $save = new \Fiber(fn () => $this->notes->write('anna\'s plans', 'desk', 1));
        $save->start();
        while ($this->settings->getForUser('os', 'notes_last_save', 'anna') === null) {
            $save->resume();
        }
        $this->settings->removeForUser('os', 'notes_last_save', 'anna');
        while (!$save->isTerminated()) {
            $save->resume();
        }
        self::assertNull($this->notes->read());
    }

    #[Test]
    public function a_save_that_never_gets_its_turn_ends(): void
    {
        $this->signIn('anna');
        $refuses = $this->createStub(PersonalSettingClaimsInterface::class);
        $refuses->method('claimForUser')->willReturn(false);
        (new \ReflectionProperty($this->notes, 'claims'))->setValue($this->notes, $refuses);

        $this->expectExceptionMessage('The note was not kept');
        $this->notes->write('anna\'s plans', 'desk', 1);
    }

    /** A request with no text must not wipe the note; "" is how it is cleared. */
    #[Test]
    public function a_save_that_names_no_text_is_refused(): void
    {
        self::assertArrayHasKey('text', (new NotesSavePayload())->validate());
        self::assertSame([], $this->payload('')->validate());
    }

    #[Test]
    public function the_page_carrying_the_note_is_never_cached(): void
    {
        $this->signIn('anna');
        $handler = new NotesAppHandler();
        (new \ReflectionProperty($handler, 'notes'))->setValue($handler, $this->notes);

        self::assertSame('no-store', $handler->handle(new NotesAppPayload(), new ResourceResponse())->getHeaders()['Cache-Control'] ?? null);
    }

    #[Test]
    public function a_note_cannot_end_the_data_block_it_is_handed_over_in(): void
    {
        $this->signIn('anna');
        $this->save('</script><script>alert(1)</script>');

        $page = $this->page();

        // The theme sync, the note, the script's words with what reads them, and the app: the note adds no tag.
        self::assertSame(5, substr_count($page, '<script'));
        self::assertSame(5, substr_count($page, '</script>'));
        self::assertSame('</script><script>alert(1)</script>', $this->pageData()['text']);
    }

    /** A page made just now, and the text saved from it. */
    private function save(string $text): void
    {
        self::assertSame([200, ['ok' => true]], $this->answer($this->payload($text)));
    }

    /** @return array{int, array<string, mixed>} */
    private function answer(NotesSavePayload $payload): array
    {
        $handler = new NotesSaveHandler();
        (new \ReflectionProperty($handler, 'notes'))->setValue($handler, $this->notes);
        $resource = $handler->handle($payload, new ResourceResponse());
        /** @var array<string, mixed> $body */
        $body = json_decode($resource->getContent(), true, flags: JSON_THROW_ON_ERROR);

        return [$resource->getStatusCode(), $body];
    }

    private function page(): string
    {
        $handler = new NotesAppHandler();
        (new \ReflectionProperty($handler, 'notes'))->setValue($handler, $this->notes);

        return $handler->handle(new NotesAppPayload(), new ResourceResponse())->getContent();
    }

    /** @return array{text: string, account: string, adoptDeviceNote: bool} */
    private function pageData(): array
    {
        self::assertSame(1, preg_match('~<script type="application/json" id="notes-data"[^>]*>(.*?)</script>~s', $this->page(), $m));
        /** @var array{text: string, account: string, adoptDeviceNote: bool} $data */
        $data = json_decode($m[1], true, flags: JSON_THROW_ON_ERROR);

        return $data;
    }

    private function payload(string $text, ?string $account = null, bool $adopt = false, string $page = '', int $turn = 0): NotesSavePayload
    {
        $payload = new NotesSavePayload();
        $payload->setText($text);
        $payload->setAccount($account ?? $this->pageData()['account']);
        $payload->setAdopt($adopt);
        $payload->setPage($page);
        $payload->setTurn($turn);

        return $payload;
    }

    private function signIn(string $id, UserRole $role = UserRole::Editor): void
    {
        AuthContextStore::setUser(new UserPrincipal(new PlatformUser(id: $id, email: $id . '@example.test', passwordHash: 'x', tenantId: $role === UserRole::Owner ? '' : 'museum', role: $role)));
    }

    private function settings(): SettingsStoreInterface&PersonalSettingClaimsInterface
    {
        $meanwhile = function (): void {
            $happens = $this->meanwhile;
            $this->meanwhile = null;
            if ($happens !== null) {
                $happens();
            }
        };

        return new class($meanwhile) implements SettingsStoreInterface, PersonalSettingClaimsInterface {
            /** @var array<string, mixed> */
            private array $data = [];

            public function __construct(private readonly \Closure $meanwhile)
            {
            }

            /** Another save may be written while this one waits for the database. */
            private function waits(): void
            {
                if (\Fiber::getCurrent() !== null) {
                    \Fiber::suspend();
                }
            }

            public function get(string $moduleKey, string $key): mixed
            {
                return $this->getForUser($moduleKey, $key, '');
            }

            public function getForUser(string $moduleKey, string $key, string $userId): mixed
            {
                $this->waits();

                return $this->data["{$moduleKey}/{$key}@{$userId}"] ?? null;
            }

            public function set(string $moduleKey, string $key, mixed $value): void
            {
                $this->setForUser($moduleKey, $key, $value, '');
            }

            public function setForUser(string $moduleKey, string $key, mixed $value, string $userId): void
            {
                $this->waits();
                $this->data["{$moduleKey}/{$key}@{$userId}"] = $value;
            }

            public function claim(string $moduleKey, string $key, mixed $expected, mixed $next): bool
            {
                return $this->claimForUser($moduleKey, $key, $expected, $next, '');
            }

            public function claimForUser(string $moduleKey, string $key, mixed $expected, mixed $next, string $userId): bool
            {
                ($this->meanwhile)();
                $this->waits();
                if (($this->data["{$moduleKey}/{$key}@{$userId}"] ?? null) !== $expected) {
                    return false;
                }
                $this->data["{$moduleKey}/{$key}@{$userId}"] = $next;

                return true;
            }

            /** @return array<string, mixed> */
            public function getAll(string $moduleKey): array
            {
                return [];
            }

            /** @return array<string, mixed> */
            public function getAllForUser(string $moduleKey, string $userId): array
            {
                return [];
            }

            public function remove(string $moduleKey, string $key): void
            {
            }

            public function removeForUser(string $moduleKey, string $key, string $userId): void
            {
                unset($this->data["{$moduleKey}/{$key}@{$userId}"]);
            }

            public function has(string $moduleKey, string $key): bool
            {
                return false;
            }

            public function hasForUser(string $moduleKey, string $key, string $userId): bool
            {
                return false;
            }
        };
    }
}
