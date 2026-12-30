<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Pipeline\RequestPipelineContext;
use Semitexa\Os\Application\Service\OsAuthPolicy;
use Semitexa\Os\Domain\Contract\OsStaffSurfaceInterface;
use Semitexa\Os\Pipeline\OsAdminGate;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Testing\Traits\BuildsContainerManagedObjects;

/**
 * tk-os-window-opened-as-a-page-is-shown-by-back: a browser keeps a page it was not told to forget. After a sign-out its Back
 * showed the users, the files or the updates to whoever sat down next.
 */
final class WhatTheConsoleShowsIsNotKeptTest extends TestCase
{
    use BuildsContainerManagedObjects;

    #[Test]
    public function a_surface_of_the_console_answers_with_no_store_and_a_page_of_the_site_as_it_did(): void
    {
        self::assertSame(['Cache-Control' => 'no-store'], $this->headers(new class implements OsStaffSurfaceInterface {}));
        self::assertSame([], $this->headers(new class {}), 'a page of the site, whoever is signed in');
    }

    /** @return array<string, mixed> what the gate has said of the answer before a handler sees it */
    private function headers(object $payload): array
    {
        $answer = new ResourceResponse();
        $context = (new \ReflectionClass(RequestPipelineContext::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($context, 'requestDto'))->setValue($context, $payload);
        $context->resourceDto = $answer;
        $context->authResult = AuthResult::success(new UserPrincipal(new PlatformUser(id: 'olga', email: 'olga@console.test', passwordHash: 'x', displayName: 'Olga', role: UserRole::Owner, tenantId: '')));

        $this->createWithDependencies(OsAdminGate::class, ['policy' => $this->createWithDependencies(OsAuthPolicy::class, ['authFlag' => '1'])])->handle($context);

        return $answer->getHeaders();
    }
}
