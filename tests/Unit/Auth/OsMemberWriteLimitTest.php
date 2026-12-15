<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Auth\AuthResult;
use Semitexa\Core\Exception\RateLimitException;
use Semitexa\Core\Pipeline\RequestPipelineContext;
use Semitexa\Core\RateLimit\InMemoryRateLimitStore;
use Semitexa\Core\RateLimit\RateLimiter;
use Semitexa\Core\RateLimit\RateLimitStorage;
use Semitexa\Core\Request;
use Semitexa\Os\Application\Payload\Request\DialogClosePayload;
use Semitexa\Os\Application\Payload\Request\OsLoginPayload;
use Semitexa\Os\Application\Service\OsAuthPolicy;
use Semitexa\Os\Pipeline\OsMemberWriteLimit;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Platform\User\Domain\Enum\UserRole;
use Semitexa\Platform\User\Domain\Model\PlatformUser;
use Semitexa\Testing\Traits\BuildsContainerManagedObjects;

/** A member's writes to the console are limited per account; reads, staff and other routes are not. */
final class OsMemberWriteLimitTest extends TestCase
{
    use BuildsContainerManagedObjects;

    #[Test]
    public function a_member_over_the_rate_is_refused_with_429_before_the_handler(): void
    {
        $limit = $this->limit(3);
        for ($i = 0; $i < 3; $i++) {
            $limit->handle($this->context(UserRole::Member, 'POST'));
        }
        try {
            $limit->handle($this->context(UserRole::Member, 'POST'));
            self::fail('the fourth write in a minute went through');
        } catch (RateLimitException $e) {
            self::assertSame(429, $e->getStatusCode()->value);
        }

        // Counted per account: another member has their own minute.
        $limit->handle($this->context(UserRole::Member, 'POST', 'm2'));
    }

    #[Test]
    public function reads_staff_a_re_run_and_routes_outside_the_console_are_not_counted(): void
    {
        $limit = $this->limit(1);
        foreach (['GET', 'HEAD', 'OPTIONS'] as $method) {
            $limit->handle($this->context(UserRole::Member, $method));
            $limit->handle($this->context(UserRole::Member, $method));
        }
        foreach ([UserRole::Admin, UserRole::Editor, UserRole::Owner] as $role) {
            $limit->handle($this->context($role, 'POST'));
            $limit->handle($this->context($role, 'POST'));
        }
        $rerun = $this->context(UserRole::Member, 'POST');
        $rerun->reRun = true;
        $limit->handle($rerun);
        $limit->handle($rerun);
        $limit->handle($this->context(UserRole::Member, 'POST', 'm1', new OsLoginPayload()));
        $limit->handle($this->context(UserRole::Member, 'POST', 'm1', new OsLoginPayload()));

        // The member's one write of the minute is still theirs to make.
        $limit->handle($this->context(UserRole::Member, 'POST'));
        $this->expectException(RateLimitException::class);
        $limit->handle($this->context(UserRole::Member, 'POST'));
    }

    #[Test]
    public function zero_turns_the_limit_off(): void
    {
        $limit = $this->limit(0);
        for ($i = 0; $i < 100; $i++) {
            $limit->handle($this->context(UserRole::Member, 'POST'));
        }
        self::assertSame(0, $this->policy(0)->memberWritesPerMinute());
        self::assertSame(60, $this->createWithDependencies(OsAuthPolicy::class, ['authFlag' => '1'])->memberWritesPerMinute(), 'the default');
    }

    private function limit(int $perMinute): OsMemberWriteLimit
    {
        $storage = new RateLimitStorage();
        $storage->use(new InMemoryRateLimitStore());
        $limiter = new RateLimiter();
        (new \ReflectionProperty($limiter, 'storage'))->setValue($limiter, $storage);
        (new \ReflectionProperty($limiter, 'request'))->setValue($limiter, new Request('POST', '/os/dialog/close', [], [], [], ['remote_addr' => '203.0.113.7'], []));

        $listener = new OsMemberWriteLimit();
        (new \ReflectionProperty($listener, 'policy'))->setValue($listener, $this->policy($perMinute));
        (new \ReflectionProperty($listener, 'limiter'))->setValue($listener, $limiter);

        return $listener;
    }

    private function policy(int $perMinute): OsAuthPolicy
    {
        return $this->createWithDependencies(OsAuthPolicy::class, ['authFlag' => '1', 'memberWritesPerMinute' => $perMinute]);
    }

    private function context(UserRole $role, string $method, string $id = 'm1', ?object $payload = null): RequestPipelineContext
    {
        $user = new PlatformUser(id: $id, email: $id . '@example.test', passwordHash: 'x', tenantId: $role === UserRole::Owner ? '' : 'museum', role: $role);
        $context = (new \ReflectionClass(RequestPipelineContext::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(RequestPipelineContext::class, 'requestDto'))->setValue($context, $payload ?? new DialogClosePayload());
        (new \ReflectionProperty(RequestPipelineContext::class, 'request'))->setValue($context, new Request($method, '/os/dialog/close', [], [], [], ['remote_addr' => '203.0.113.7'], []));
        (new \ReflectionProperty(RequestPipelineContext::class, 'authResult'))->setValue($context, new AuthResult(true, new UserPrincipal($user)));

        return $context;
    }
}
