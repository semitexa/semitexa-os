<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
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
        self::assertSame(self::kept('anna\'s plans'), $this->answer($this->payload('anna\'s plans', $annas)));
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

            self::assertSame(self::another($note), $this->answer($this->payload('the old one', adopt: true)));
            self::assertSame($note, $this->notes->read());
        }

        // Saved between the look and the write.
        $this->signIn('ivan', UserRole::Admin);
        $this->meanwhile = fn () => $this->notes->write('in the same moment');
        self::assertSame(self::another('in the same moment'), $this->answer($this->payload('the old one', adopt: true)));
        self::assertSame('in the same moment', $this->notes->read());

        $this->signIn('petro', UserRole::Admin);
        self::assertSame(self::kept('the old one'), $this->answer($this->payload('the old one', adopt: true)));
        self::assertSame('the old one', $this->notes->read());

        // Nor to anybody it is not offered to, whatever their page asks for.
        $this->signIn('anna');
        self::assertSame(self::another(''), $this->answer($this->payload('the old one', adopt: true)));
        self::assertNull($this->notes->read());
    }

    /**
     * CodeRabbit on os#91: the page sends what was typed after the old text while it does not know yet
     * what became of that one: the word about it got lost, or the window closes before it comes.
     */
    #[Test]
    public function what_became_of_the_old_note_goes_over_no_note_but_its_own_page_s(): void
    {
        $this->signIn('olena', UserRole::Owner);
        $adopts = fn (string $text, int $turn): array => $this->answer($this->payload($text, adopt: true, page: 'desk', turn: $turn));
        self::assertSame(self::kept('the old one'), $adopts('the old one', 1));
        self::assertSame(self::kept('the old one, edited'), $adopts('the old one, edited', 3));
        self::assertSame('the old one, edited', $this->notes->read());
        self::assertSame(self::kept('the old one, ed'), $adopts('the old one, ed', 2), 'overtaken by the later one of its page');
        self::assertSame('the old one, edited', $this->notes->read());

        $this->answer($this->payload('on the phone', page: 'phone', turn: 1));
        self::assertSame(self::another('on the phone'), $adopts('the old one, edited again', 4));
        self::assertSame('on the phone', $this->notes->read());

        // A page whose id has a digest of digits alone, which PHP keeps as a number: it knows its own note too.
        $page = 'page 1';
        for ($i = 2; preg_match('/^[1-9]\d{15}/', hash('sha256', $page)) !== 1; $i++) {
            $page = "page {$i}";
        }
        $this->nobodyHasANote();
        self::assertNull($this->notes->adopt('the old one', $page, 1));
        self::assertNull($this->notes->adopt('the old one, edited', $page, 2));
        self::assertSame('the old one, edited', $this->notes->read());

        // Kept by an older version, which numbers no saves.
        $this->nobodyHasANote();
        $this->settings->setForUser('os', 'notes', 'before the update', 'olena');
        self::assertSame(self::another('before the update'), $adopts('the old one', 1));
        self::assertSame('before the update', $this->notes->read());

        // Kept already by a save that has not come to writing the note itself yet.
        $this->signIn('ivan', UserRole::Admin);
        $this->settings->setForUser('os', 'notes_last_save', ['text' => 'on the phone', 'turns' => ['0123456789abcdef' => 1]], 'ivan');
        self::assertSame(self::another('on the phone'), $adopts('the old one', 1));
        self::assertNull($this->notes->read());
    }

    /**
     * A window left open at the desk, and the note written on the phone meanwhile: the desk's next save went
     * over it whole. A page says which note it changed and what it wrote there, and that goes under the newer one.
     */
    #[Test]
    public function what_was_typed_on_an_older_page_goes_under_the_newer_note(): void
    {
        $this->signIn('anna');
        $this->save("plans\nmilk");
        $atTheDesk = $this->pageData()['version'];
        $save = fn (string $text, int $turn, string $over, ?string $typed = null, string $page = 'desk', int $heard = 0): array => $this->answer($this->payload($text, page: $page, turn: $turn, over: $over, typed: $typed, heard: $heard));
        $under = static fn (string $note, string $typed): array => [200, ['ok' => true, 'under' => $note, 'version' => NotesStore::version("{$note}\n\n{$typed}")]];

        // With no other device it is as it was, also when the page has not heard yet what became of its last save.
        self::assertSame(self::kept("plans\nmilk\nbread"), $save("plans\nmilk\nbread", 1, $atTheDesk, 'bread'));
        self::assertSame(self::kept("plans\nmilk\nbread, salt"), $save("plans\nmilk\nbread, salt", 2, $atTheDesk, 'bread, salt'));
        self::assertSame("plans\nmilk\nbread, salt", $this->notes->read());
        $atTheDesk = $this->pageData()['version'];

        $onThePhone = "plans\nmilk\nbread, salt\nподзвонити мамі";
        self::assertSame(self::kept($onThePhone), $save($onThePhone, 1, $atTheDesk, 'подзвонити мамі', 'phone'));
        self::assertSame($under($onThePhone, 'tea'), $save("plans\nmilk\nbread, salt\ntea", 3, $atTheDesk, 'tea', heard: 2));
        self::assertSame("{$onThePhone}\n\ntea", $this->notes->read());

        // The word about that has not come to the page: its next ones go in the place of that one, not under it.
        foreach ([4 => 'tea, sugar', 5 => 'tea, honey'] as $turn => $typed) {
            self::assertSame($under($onThePhone, $typed), $save("plans\nmilk\nbread, salt\n{$typed}", $turn, $atTheDesk, $typed, heard: 2));
            self::assertSame("{$onThePhone}\n\n{$typed}", $this->notes->read());
        }

        // It has: from here on that is the note this page changes, and any line of it.
        $both = "{$onThePhone}\n\ntea, honey";
        self::assertSame(self::kept('tea, honey'), $save('tea, honey', 6, NotesStore::version($both), '', heard: 5));
        self::assertSame('tea, honey', $this->notes->read());

        // Without a word of what was typed it is all of it.
        self::assertSame($under('tea, honey', "plans\nmilk"), $save("plans\nmilk", 1, $atTheDesk, page: 'tablet'));
        self::assertSame("tea, honey\n\nplans\nmilk", $this->notes->read());

        // A page of the version before does not say what it changed, and is taken at its word.
        $this->save('from a window open since before the update');
        self::assertSame('from a window open since before the update', $this->notes->read());
    }

    /** What went under another note may be, word for word, the note the page was opened with: it is what the page has heard that counts. */
    #[Test]
    public function a_page_that_has_heard_of_the_other_note_changes_any_line_of_it(): void
    {
        $this->signIn('anna');
        $this->save("head\n\nkeep");
        $atTheDesk = $this->pageData()['version'];
        $this->save('head');
        $save = fn (string $text, int $turn, string $typed, int $heard): array => $this->answer($this->payload($text, page: 'desk', turn: $turn, over: $atTheDesk, typed: $typed, heard: $heard));

        self::assertSame([200, ['ok' => true, 'under' => 'head', 'version' => $atTheDesk]], $save("head\n\nkeep\nkeep", 1, 'keep', 0));
        self::assertSame("head\n\nkeep", $this->notes->read());

        self::assertSame(self::kept("new head\n\nkeep"), $save("new head\n\nkeep", 2, 'new head', 1));
        self::assertSame("new head\n\nkeep", $this->notes->read());
    }

    /** A line like it may stand elsewhere in the newer note, and is another one. */
    #[Test]
    public function what_an_older_page_typed_is_there_whatever_the_newer_note_says_and_nothing_typed_changes_nothing(): void
    {
        $this->signIn('anna');
        $newer = "Monday\nmilk\nTuesday";
        $this->save($newer);
        $save = fn (string $text, int $turn, string $typed): array => $this->answer($this->payload($text, page: 'desk', turn: $turn, over: 'another', typed: $typed));
        $under = static fn (string $note, string $both): array => [200, ['ok' => true, 'under' => $note, 'version' => NotesStore::version($both)]];

        self::assertSame($under($newer, $newer), $save('Tuesday', 1, ''));
        self::assertSame($newer, $this->notes->read());
        self::assertSame($under($newer, "{$newer}\n\nmilk"), $save("Monday\nTuesday\nmilk", 2, 'milk'));
        self::assertSame("{$newer}\n\nmilk", $this->notes->read());

        // One that was emptied on the phone is a newer note too, and nothing goes above what was typed.
        $this->save('');
        self::assertSame($under('', 'tea'), $save("Monday\ntea", 3, 'tea'));
        self::assertSame('tea', $this->notes->read());
    }

    /** @return iterable<string, array{list<mixed>|null, string}> */
    public static function linesSaid(): iterable
    {
        yield 'nothing said: all of it' => [null, "plans\n\nmilk\nтея\n  end "];
        yield 'none' => [[], ''];
        yield 'one run' => [[2, 4], "milk\nтея"];
        yield 'two of them' => [[0, 1, 3, 4], "plans\nтея"];
        yield 'an empty line between' => [[0, 3], "plans\n\nmilk"];
        yield 'empty lines around' => [[1, 3, 5, 7], 'milk'];
        yield 'before the first is the first' => [[-7, 1], 'plans'];
        yield 'after the last is the last' => [[4, 99], '  end '];
        yield 'up to the end' => [[3], "тея\n  end "];
        yield 'the wrong way round, and after the end' => [[4, 2, 99, 100], ''];
        yield 'each line once' => [[0, 3, 2, 4, 0, 5], "plans\n\nmilk\nтея\n  end "];
        yield 'numbers alone' => [['2', 2, null, 3], 'milk'];
    }

    /** @param list<mixed>|null $lines */
    #[Test]
    #[DataProvider('linesSaid')]
    public function a_page_names_the_lines_it_wrote(?array $lines, string $typed): void
    {
        $payload = $this->payload("plans\n\nmilk\nтея\n  end \n\n");
        if ($lines !== null) {
            $payload->setLines($lines);
        }

        self::assertSame($typed, $payload->getTyped());
    }

    /** Whoever manages the site reads the desktop's note until they have their own, and a page may be opened before there is any. */
    #[Test]
    public function a_page_knows_the_note_it_shows_whoever_s_it_is_and_that_there_is_none(): void
    {
        $this->signIn('anna');
        self::assertSame(['', ''], [$this->pageData()['text'], $none = $this->pageData()['version']]);
        $this->save('on the phone');
        self::assertSame([200, ['ok' => true, 'under' => 'on the phone', 'version' => NotesStore::version("on the phone\n\nat the desk")]], $this->answer($this->payload('at the desk', page: 'desk', turn: 1, over: $none)));
        $this->save('');
        self::assertSame(NotesStore::version(''), $this->pageData()['version']);
        self::assertNotSame($none, NotesStore::version(''), 'one that was cleared is not one that never was');

        AuthContextStore::clear();
        $this->save('desktop note');
        $this->signIn('olena', UserRole::Owner);
        $version = $this->pageData()['version'];
        self::assertSame(self::kept('olena\'s own'), $this->answer($this->payload('olena\'s own', page: 'desk', turn: 1, over: $version)));
        self::assertSame('olena\'s own', $this->notes->read());

        // Kept by an older version, which numbers no saves.
        $this->signIn('ivan', UserRole::Admin);
        $this->settings->setForUser('os', 'notes', 'before the update', 'ivan');
        self::assertSame([200, ['ok' => true, 'under' => 'before the update', 'version' => NotesStore::version("before the update\n\nafter it")]], $this->answer($this->payload('after it', page: 'desk', turn: 1, over: $version)));
        self::assertSame("before the update\n\nafter it", $this->notes->read());
    }

    /** The words of a window that has closed are nowhere else, and it hears of no refusal. */
    #[Test]
    public function two_notes_are_both_kept_however_long_they_are_together_and_no_third_goes_under_them(): void
    {
        $this->signIn('anna');
        [$newer, $typed] = [str_repeat('x', NotesStore::MAX_BYTES), str_repeat('y', NotesStore::MAX_BYTES)];
        $this->save($newer);

        self::assertSame(200, $this->answer($this->payload($typed, page: 'desk', turn: 1, over: 'another'))[0]);
        self::assertSame("{$newer}\n\n{$typed}", $both = $this->notes->read());

        $refused = [422, ['ok' => false, 'error' => 'Not saved: the note was changed elsewhere meanwhile, and the two together are longer than 64 KiB. Copy your text, then load this page again.']];
        self::assertSame($refused, $this->answer($this->payload('milk', page: 'tablet', turn: 1, over: 'another')));
        // Nor does the page that has not heard of it bring more than one may be, though the two are longer.
        self::assertSame($refused, $this->answer($this->payload("{$typed}!", page: 'desk', turn: 2, over: 'another')));
        self::assertSame($both, $this->notes->read());
        // Whoever sees them shortens them, a letter at a time if they like: as one note they are too long, and it does not grow.
        self::assertSame(422, $this->answer($this->payload("{$both}!", page: 'desk', turn: 2, over: NotesStore::version($both), heard: 1))[0]);
        self::assertSame($both, $this->notes->read());
        foreach ([substr_replace($both, 'z', -1), substr($both, 1), 'short'] as $turn => $now) {
            self::assertSame(self::kept($now), $this->answer($this->payload($now, page: 'desk', turn: 3 + $turn, over: NotesStore::version($both), typed: '', heard: 2 + $turn)));
            self::assertSame($both = $now, $this->notes->read());
        }
    }

    /** Two pages with the same note, both changed: whichever comes first, and wherever between its steps the other one does. */
    #[Test]
    public function however_the_steps_fall_what_two_pages_typed_is_both_in_the_note(): void
    {
        $this->signIn('anna');
        $orders = [];
        $tried = $this->inEveryOrder(
            fn () => $this->notes->write('plans'),
            fn (): ?string => $this->notes->write("plans\nmilk", 'desk', 1, NotesStore::version('plans'), 'milk'),
            fn (): ?string => $this->notes->write("plans\ntea", 'phone', 1, NotesStore::version('plans'), 'tea'),
            function (array $answers, string $steps) use (&$orders): void {
                $note = $this->notes->read();
                self::assertSame($note === "plans\nmilk\n\ntea" ? [null, "plans\nmilk"] : ["plans\ntea", null], $answers, $steps);
                self::assertContains($note, ["plans\nmilk\n\ntea", "plans\ntea\n\nmilk"], $steps);
                $orders[$note] = true;
            },
        );
        self::assertGreaterThan(500, $tried);
        self::assertCount(2, $orders);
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
        self::assertSame(self::kept('the last wo'), $save('the last wo', 'desk', 9), 'nothing for the page to say or to send again');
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
        foreach (range(1, 68) as $page) {
            $this->notes->write("from page {$page}", "page {$page}", 5);
        }
        $this->notes->write('a late one', 'page 5', 4);
        self::assertSame('from page 68', $this->notes->read(), 'the 64th from the last');
        $this->notes->write('from page 5 again', 'page 5', 6);
        $this->notes->write('a late one', 'page 6', 4);
        self::assertSame('from page 5 again', $this->notes->read(), 'a page that saves again takes no other\'s place');

        $kept = $this->settings->getForUser('os', 'notes_last_save', 'anna');
        self::assertIsArray($kept);
        self::assertSame([6, ...array_fill(0, 63, 5)], array_values($kept['turns']));
        self::assertSame(array_fill(0, 64, 16), array_map(static fn (int|string $page): int => strlen((string) $page), array_keys($kept['turns'])), 'however long a page\'s name for itself is');
    }

    /** Both are written at once, and each waits for the database between its steps: every order of them is tried. */
    #[Test]
    #[TestWith(['desk', 'the last words'])]
    #[TestWith(['phone', null])]
    public function however_the_steps_of_two_saves_fall_the_one_sent_later_stays(string $page, ?string $stays): void
    {
        $this->signIn('anna');
        $tried = $this->inEveryOrder(
            fn () => $this->notes->write('before'),
            fn () => $this->notes->write('the last wo', 'desk', 1),
            fn () => $this->notes->write('the last words', $page, 2),
            function (array $answers, string $steps) use ($stays): void {
                $last = $this->settings->getForUser('os', 'notes_last_save', 'anna');
                self::assertIsArray($last);
                self::assertContains($last['text'], ['the last wo', 'the last words']); // of two pages' either may be the last
                self::assertSame($stays ?? $last['text'], $this->notes->read(), $steps);
            },
        );
        self::assertGreaterThan(500, $tried);
    }

    /** The old text and what became of it, both on their way at once, with a note of another page between them or without. */
    #[Test]
    public function however_the_steps_fall_the_old_note_stays_over_no_other_page_s(): void
    {
        $this->signIn('olena', UserRole::Owner);
        $old = fn (): ?string => $this->notes->adopt('the old one', 'desk', 1);
        $nothing = static fn () => null;

        $tried = $this->inEveryOrder($nothing, $old, fn (): ?string => $this->notes->adopt('the old one, edited', 'desk', 2), function (array $answers, string $steps): void {
            self::assertSame([null, null], $answers, $steps);
            self::assertSame('the old one, edited', $this->notes->read(), $steps);
        });
        self::assertGreaterThan(500, $tried);

        $refused = 0;
        $this->inEveryOrder($nothing, $old, fn () => $this->notes->write('on the phone', 'phone', 1), function (array $answers, string $steps) use (&$refused): void {
            self::assertContains($answers[0], [null, 'on the phone'], $steps);
            $refused += $answers[0] === null ? 0 : 1;
            self::assertSame('on the phone', $this->notes->read(), $steps);
        });
        self::assertGreaterThan(100, $refused);

        // Two windows opened at once have the same old text: one of them keeps it, and the other hears of it.
        $this->inEveryOrder($nothing, $old, fn (): ?string => $this->notes->adopt('the old one, edited', 'another window', 1), function (array $answers, string $steps): void {
            $note = $this->notes->read();
            self::assertContains($note, ['the old one', 'the old one, edited'], $steps);
            self::assertSame($note === 'the old one' ? [null, 'the old one'] : ['the old one, edited', null], $answers, $steps);
        });
    }

    /**
     * Two requests at once, once for every order their steps can fall in, each time from the start.
     *
     * @param \Closure(array{mixed, mixed} $answers, string $steps): void $after
     */
    private function inEveryOrder(\Closure $before, \Closure $one, \Closure $other, \Closure $after): int
    {
        $orders = [[]];
        $tried = 0;
        while (($order = array_pop($orders)) !== null) {
            $this->nobodyHasANote();
            $before();
            $saves = [new \Fiber($one), new \Fiber($other)];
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
            $after([$saves[0]->getReturn(), $saves[1]->getReturn()], 'steps: ' . implode(' ', $went));
            $tried++;
        }

        return $tried;
    }

    /** Wherever between the steps that follow the account goes. */
    #[Test]
    public function a_save_taken_before_its_account_goes_leaves_nothing_behind(): void
    {
        $this->signIn('anna');
        for ($steps = 0, $ended = false; !$ended; $steps++) {
            $this->nobodyHasANote();
            $save = new \Fiber(fn () => $this->notes->write('anna\'s plans', 'desk', 1));
            $save->start();
            while ($this->settings->getForUser('os', 'notes_last_save', 'anna') === null) {
                $save->resume();
            }
            for ($step = 0; $step < $steps && !$save->isTerminated(); $step++) {
                $save->resume();
            }
            $ended = $save->isTerminated();
            $this->settings->removeForUser('os', 'notes', 'anna');
            $this->settings->removeForUser('os', 'notes_last_save', 'anna');
            while (!$save->isTerminated()) {
                $save->resume();
            }
            self::assertNull($this->settings->getForUser('os', 'notes', 'anna'), "after step {$steps}");
            self::assertNull($this->settings->getForUser('os', 'notes_last_save', 'anna'), "after step {$steps}");
        }
        self::assertSame(4, $steps, 'before and after each of the three steps that follow');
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

        // The theme sync, the note, the script's words with what reads them, the app, and what asks before a page
        // with unsaved words closes: the note adds no tag.
        self::assertSame(6, substr_count($page, '<script'));
        self::assertSame(6, substr_count($page, '</script>'));
        self::assertSame('</script><script>alert(1)</script>', $this->pageData()['text']);
    }

    /** A page made just now, and the text saved from it. */
    private function save(string $text): void
    {
        self::assertSame(self::kept($text), $this->answer($this->payload($text)));
    }

    /** @return array{int, array<string, mixed>} what a page hears when its text is the note now */
    private static function kept(string $text): array
    {
        return [200, ['ok' => true, 'version' => NotesStore::version($text)]];
    }

    /** @return array{int, array<string, mixed>} and one with the browser's old text, when there is a note by now */
    private static function another(string $note): array
    {
        return [409, ['ok' => false, 'text' => $note, 'version' => NotesStore::version($note)]];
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

    /** @return array{text: string, version: string, account: string, adoptDeviceNote: bool} */
    private function pageData(): array
    {
        self::assertSame(1, preg_match('~<script type="application/json" id="notes-data"[^>]*>(.*?)</script>~s', $this->page(), $m));
        /** @var array{text: string, version: string, account: string, adoptDeviceNote: bool} $data */
        $data = json_decode($m[1], true, flags: JSON_THROW_ON_ERROR);

        return $data;
    }

    private function payload(string $text, ?string $account = null, bool $adopt = false, string $page = '', int $turn = 0, ?string $over = null, ?string $typed = null, int $heard = 0): NotesSavePayload
    {
        $payload = new NotesSavePayload();
        $payload->setText($text);
        $payload->setAccount($account ?? $this->pageData()['account']);
        $payload->setAdopt($adopt);
        $payload->setPage($page);
        $payload->setTurn($turn);
        $payload->setHeard($heard);
        if ($over !== null) {
            $payload->setOver($over);
        }
        if ($typed !== null) {
            // The page names the lines, by their numbers.
            $from = substr_count(explode("\n{$typed}\n", "\n{$text}\n")[0], "\n");
            $payload->setLines($typed === '' ? [] : [$from, $from + 1 + substr_count($typed, "\n")]);
            self::assertSame($typed, $payload->getTyped());
        }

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

            /** Without waiting: neither of two saves at once writes the site's. */
            public function get(string $moduleKey, string $key): mixed
            {
                return $this->data["{$moduleKey}/{$key}@"] ?? null;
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
