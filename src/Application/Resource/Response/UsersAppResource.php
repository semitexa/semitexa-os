<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Resource\Response;

use Semitexa\Core\Attribute\AsResource;
use Semitexa\Core\Contract\ResourceInterface;
use Semitexa\Os\Application\Handler\PayloadHandler\UsersAppHandler;
use Semitexa\Os\Application\Service\OsAppHead;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Ssr\Application\Service\Http\Response\HtmlResponse;

/**
 * The Users window: the grid of users, or one user's card. What the window itself says is `words`,
 * the os.users.* of the language packs.
 *
 * @phpstan-import-type Acts from UsersAppHandler
 */
#[AsResource(handle: 'os-users-app', template: '@project-layouts-Os/users-app.html.twig')]
final class UsersAppResource extends HtmlResponse implements ResourceInterface
{
    public function asList(OsWords $words, bool $signedIn): static
    {
        return $this->with('card', null)->with('signedIn', $signedIn)
            ->with('words', $words->under('os.users.'))
            ->with('title', $words->say('os.skills.users.title'))
            ->with('signInIsOff', $words->html('os.users.no-sign-in', [], ['list' => '<code>bin/semitexa user:list</code>', 'add' => '<code>user:add</code>']));
    }

    /** The list, saying the user a card was asked for is not one this person holds. */
    public function asMissing(OsWords $words, string $ref): static
    {
        return $this->asList($words, true)->with('missing', $words->html('os.users.missing', [], ['id' => '<code>' . OsWords::escaped($ref) . '</code>']));
    }

    /**
     * @param array<string, mixed> $card the user as the card shows them
     * @param array{displayName: string, email: string, role: string, status: string} $values the form's values
     * @param list<array{title: string, html: ?string, failed: bool}> $sections the modules' sections
     * @param list<array{name: string, label: string, confirm: ?string}> $actions the modules' buttons
     */
    public function asCard(OsWords $words, array $card, array $values, bool $canEdit, array $sections = [], array $actions = []): static
    {
        $name = $values['displayName']; // the email of someone who gave no name (PlatformUser::getDisplayName())

        return $this->with('card', $card)->with('values', $values)->with('canEdit', $canEdit)->with('signedIn', true)
            ->with('words', $words->under('os.users.', ['name' => $name, 'email' => $values['email']]))
            ->with('title', $name)
            ->with('scriptWords', OsAppHead::words($words, 'os.users.script.'))
            ->with('sections', $sections)->with('actions', $actions);
    }

    /** @param Acts|null $acts signing in as this user and the times it happened, for an owner; null for anyone else */
    public function withActs(?array $acts): static
    {
        return $this->with('acts', $acts);
    }
}
