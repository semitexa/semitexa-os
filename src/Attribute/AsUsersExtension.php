<?php

declare(strict_types=1);

namespace Semitexa\Os\Attribute;

use Attribute;
use Semitexa\Core\Attribute\Capability;

/**
 * Marks a module's addition to the Users app. The class implements one or
 * more of UsersColumnInterface (a column of the grid), UserCardSectionInterface
 * (a section of a user's card) and UserCardActionInterface (a button on the
 * card); it is resolved per request, so its injections are the visitor's.
 * Lower order comes first. It is asked for its texts while the request speaks
 * the language of the visitor's console, so what it translates is in that.
 *
 *     #[AsService]
 *     #[AsUsersExtension(order: 10)]
 *     final class PlanOfUser implements UsersColumnInterface, UserCardSectionInterface { … }
 *
 * Everything universal about users stays in semitexa/os and platform-user; a
 * product adds only what is its own, without forking the app.
 */
#[Attribute(Attribute::TARGET_CLASS)]
#[Capability(
    id: 'os.users-extension',
    summary: 'A module adds its own column to the OS Users grid, a section to the user card, or an action button there, without touching semitexa/os.',
    useWhen: 'A product keeps data about its users (a plan, a subscription, their projects) that its operators need to see and act on next to the account.',
    avoidWhen: 'The data is universal to every Semitexa install: it belongs in platform-user and the Users app itself.',
    replaces: [
        'a second admin screen that lists the same users with the product\'s columns',
        'a fork of the Users app',
    ],
    seeAlso: 'os.app',
    usage: <<<'USAGE'
        #[AsService]
        #[AsUsersExtension(order: 10)]
        final class PlanOfUser implements UsersColumnInterface, UserCardSectionInterface, UserCardActionInterface
        {
            public function column(): UiField { return Field::text('plan')->label('Plan'); }
            public function values(array $userIds): array { /* one query: id => plan */ }
            public function title(): string { return 'Billing'; }
            public function render(PlatformUser $user, UserPrincipal $visitor): ?string { /* HTML, escaped, or null */ }
            public function name(): string { return 'billing.refund'; }
            public function label(): string { return 'Refund the last payment'; }
            public function confirm(): ?string { return 'Refund it?'; }
            public function offers(PlatformUser $user, UserPrincipal $visitor): bool { return $visitor->isOwner(); }
            public function run(PlatformUser $user, UserPrincipal $visitor): UiFormSubmitActionResult { … }
        }
        USAGE,
)]
final class AsUsersExtension
{
    public function __construct(
        public readonly int $order = 100,
    ) {}
}
