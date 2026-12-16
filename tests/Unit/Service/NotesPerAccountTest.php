<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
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

    protected function setUp(): void
    {
        $this->userBefore = AuthContextStore::getUser();
        $this->resultBefore = AuthContextStore::getResult();
        $this->notes = new NotesStore();
        (new \ReflectionProperty($this->notes, 'settings'))->setValue($this->notes, self::settings());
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

    #[Test]
    public function a_note_longer_than_the_cap_is_refused_and_the_saved_one_is_kept(): void
    {
        $this->signIn('anna');
        $this->save('kept');

        $resource = $this->saveHandler()->handle(self::payload(str_repeat('x', NotesStore::MAX_BYTES + 1)), new ResourceResponse());

        self::assertSame(422, $resource->getStatusCode());
        self::assertFalse(self::body($resource)['ok']);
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

    /**
     * A page numbers its saves: the window closing sends the last edit with
     * keepalive while an earlier save may still be on its way, and whichever
     * lands last must not be the older text.
     */
    #[Test]
    public function an_older_save_from_the_same_page_never_overwrites_a_newer_one(): void
    {
        $this->signIn('anna');

        self::assertTrue($this->notes->write('B, typed last', 'page-1', 2));
        self::assertFalse($this->notes->write('A, sent first, landed last', 'page-1', 1), 'dropped');
        self::assertFalse($this->notes->write('the same number again', 'page-1', 2), 'dropped');
        self::assertSame('B, typed last', $this->notes->read());

        self::assertTrue($this->notes->write('from another tab', 'page-2', 1), 'another page is newer by arrival');
        self::assertSame('from another tab', $this->notes->read());
        self::assertTrue($this->notes->write('no page at all'), 'a save with no page always lands');
        self::assertSame('no page at all', $this->notes->read());
    }

    #[Test]
    public function a_dropped_save_answers_ok_and_says_it_was_stale(): void
    {
        $this->signIn('anna');
        $this->notes->write('newer', 'page-1', 5);

        $payload = self::payload('older');
        $payload->setPage('page-1');
        $payload->setSeq(4);
        $body = self::body($this->saveHandler()->handle($payload, new ResourceResponse()));

        self::assertTrue($body['ok']);
        self::assertTrue($body['stale'] ?? null);
        self::assertSame('newer', $this->notes->read());
    }

    /** The ordering compares with the person's own note, not with the site's they fall back to. */
    #[Test]
    public function a_manager_s_first_save_is_not_held_back_by_the_site_s_note(): void
    {
        AuthContextStore::clear();
        $this->notes->write('desktop', 'page-1', 9);

        $this->signIn('olena', UserRole::Owner);
        self::assertTrue($this->notes->write('olena\'s first', 'page-1', 1));
        self::assertSame('olena\'s first', $this->notes->read());
    }

    #[Test]
    public function a_page_id_or_number_out_of_shape_is_refused(): void
    {
        $payload = self::payload('x');
        $payload->setPage('<script>');
        self::assertArrayHasKey('page', $payload->validate());

        $payload = self::payload('x');
        $payload->setSeq(-1);
        self::assertArrayHasKey('seq', $payload->validate());
    }

    /** A request with no text must not wipe the note; "" is how it is cleared. */
    #[Test]
    public function a_save_that_names_no_text_is_refused(): void
    {
        self::assertArrayHasKey('text', (new NotesSavePayload())->validate());
        self::assertSame([], self::payload('')->validate());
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

        // The theme sync, the data block and the app: the note adds no tag.
        self::assertSame(3, substr_count($page, '<script'));
        self::assertSame(3, substr_count($page, '</script>'));
        self::assertSame('</script><script>alert(1)</script>', $this->pageData()['text']);
    }

    private function save(string $text): void
    {
        $resource = $this->saveHandler()->handle(self::payload($text), new ResourceResponse());
        self::assertTrue(self::body($resource)['ok'], 'saved');
    }

    private function saveHandler(): NotesSaveHandler
    {
        $handler = new NotesSaveHandler();
        (new \ReflectionProperty($handler, 'notes'))->setValue($handler, $this->notes);

        return $handler;
    }

    private function page(): string
    {
        $handler = new NotesAppHandler();
        (new \ReflectionProperty($handler, 'notes'))->setValue($handler, $this->notes);

        return $handler->handle(new NotesAppPayload(), new ResourceResponse())->getContent();
    }

    /** @return array{text: string, adoptDeviceNote: bool} */
    private function pageData(): array
    {
        self::assertSame(1, preg_match('~<script type="application/json" id="notes-data"[^>]*>(.*?)</script>~s', $this->page(), $m));
        /** @var array{text: string, adoptDeviceNote: bool} $data */
        $data = json_decode($m[1], true, flags: JSON_THROW_ON_ERROR);

        return $data;
    }

    /** @return array{ok: bool, stale?: bool, error?: string} */
    private static function body(ResourceResponse $resource): array
    {
        /** @var array{ok: bool, stale?: bool, error?: string} $body */
        $body = json_decode($resource->getContent(), true, flags: JSON_THROW_ON_ERROR);

        return $body;
    }

    private static function payload(string $text): NotesSavePayload
    {
        $payload = new NotesSavePayload();
        $payload->setText($text);

        return $payload;
    }

    private function signIn(string $id, UserRole $role = UserRole::Editor): void
    {
        AuthContextStore::setUser(new UserPrincipal(new PlatformUser(id: $id, email: $id . '@example.test', passwordHash: 'x', tenantId: $role === UserRole::Owner ? '' : 'museum', role: $role)));
    }

    private static function settings(): SettingsStoreInterface
    {
        return new class implements SettingsStoreInterface {
            /** @var array<string, mixed> */
            private array $data = [];

            public function get(string $moduleKey, string $key): mixed
            {
                return $this->data["{$moduleKey}/{$key}"] ?? null;
            }

            public function getForUser(string $moduleKey, string $key, string $userId): mixed
            {
                return $this->data["{$moduleKey}/{$key}@{$userId}"] ?? null;
            }

            public function set(string $moduleKey, string $key, mixed $value): void
            {
                $this->data["{$moduleKey}/{$key}"] = $value;
            }

            public function setForUser(string $moduleKey, string $key, mixed $value, string $userId): void
            {
                $this->data["{$moduleKey}/{$key}@{$userId}"] = $value;
            }

            public function claim(string $moduleKey, string $key, mixed $expected, mixed $next): bool
            {
                return false;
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
