<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Resource\Response;

use Semitexa\Core\Attribute\AsResource;
use Semitexa\Core\Contract\ResourceInterface;
use Semitexa\Ssr\Application\Service\Http\Response\HtmlResponse;

/** The Users window: the grid of users, or one user's card. */
#[AsResource(handle: 'os-users-app', template: '@project-layouts-Os/users-app.html.twig')]
final class UsersAppResource extends HtmlResponse implements ResourceInterface
{
    public function asList(bool $signedIn): static
    {
        return $this->with('card', null)->with('signedIn', $signedIn);
    }

    /** The list, saying the user a card was asked for is not one this person holds. */
    public function asMissing(string $ref): static
    {
        return $this->asList(true)->with('missing', $ref);
    }

    /**
     * @param array<string, mixed> $card the user as the card shows them
     * @param array<string, scalar|null> $values the form's values
     * @param list<array{title: string, html: ?string, failed: bool}> $sections the modules' sections
     * @param list<array{name: string, label: string, confirm: ?string}> $actions the modules' buttons
     */
    public function asCard(array $card, array $values, bool $canEdit, array $sections = [], array $actions = []): static
    {
        return $this->with('card', $card)->with('values', $values)->with('canEdit', $canEdit)->with('signedIn', true)
            ->with('sections', $sections)->with('actions', $actions);
    }

    /** @param array<string, mixed>|null $acts signing in as this user and the times it happened, for an owner; null for anyone else */
    public function withActs(?array $acts): static
    {
        return $this->with('acts', $acts);
    }
}
