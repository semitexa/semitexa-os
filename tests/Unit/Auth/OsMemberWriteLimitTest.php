<?php

declare(strict_types=1);

namespace Semitexa\Os\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Lifecycle\CarriedContext;
use Semitexa\Core\Queue\QueuedOrigin;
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
use Semitexa\Core\Attribute\AsPipelineListener;
use Semitexa\PlatformUi\Application\Component\Builtin\CollaborativeFormComponent;
use Semitexa\PlatformUi\Application\Component\Builtin\FormComponent;
use Semitexa\PlatformUi\Application\Component\Builtin\GridComponent;
use Semitexa\PlatformUi\Application\Service\Component\UiComponentMetadataFactory;
use Semitexa\PlatformUi\Application\Service\Component\UiComponentRegistry;
use Semitexa\Platform\User\Auth\UserPrincipal;
use Semitexa\Ssr\Application\Payload\Request\HugEventPayload;
use Semitexa\Ssr\Application\Service\UiEvent\SignedContext;
use Semitexa\Ssr\Application\Service\Server\Lifecycle\BindRequestToComponentRendererListener;
use Semitexa\Ssr\Application\Service\UiEvent\SignedContextBinding;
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

    /**
     * A form in an app window submits through the UI event endpoint: a
     * member's signed form submits count against the same minute. Only the
     * signed claims decide, never what the client calls the event.
     */
    #[Test]
    public function a_member_s_signed_form_submits_are_counted_and_nothing_else_on_the_ui_endpoint(): void
    {
        $this->withSignedUi(function (): void {
            $limit = $this->limit(2);
            $submit = SignedContext::sign(['c' => 'platform.form', 'i' => 'add-book', 'p' => 'form', 'e' => 'submit']);
            $sort = SignedContext::sign(['c' => 'platform.grid', 'i' => 'books', 'p' => 'form', 'e' => 'submit']);
            $click = SignedContext::sign(['c' => 'platform.form', 'i' => 'add-book', 'p' => 'form', 'e' => 'change']);
            $keystroke = SignedContext::sign(['c' => 'platform.collab-form', 'i' => 'doc', 'p' => 'field', 'e' => 'edit']);

            // Not writes: a grid's filter under a submit's name, a form's other
            // event, a collaborative draft keystroke, a forged blob, a body with
            // no context; staff are free.
            foreach ([[$sort, 'submit'], [$click, 'submit'], [$keystroke, 'submit'], ['sc1.forged.blob', 'submit'], [null, 'submit']] as [$blob, $said]) {
                $limit->handle($this->hug(UserRole::Member, $blob, $said));
                $limit->handle($this->hug(UserRole::Member, $blob, $said));
            }
            $limit->handle($this->hug(UserRole::Admin, $submit, 'submit'));
            $limit->handle($this->hug(UserRole::Admin, $submit, 'submit'));
            $limit->handle($this->hug(UserRole::Admin, $submit, 'submit'));

            // A signed submit counts whatever the client calls it.
            $limit->handle($this->hug(UserRole::Member, $submit, 'click'));
            $limit->handle($this->hug(UserRole::Member, $submit, 'submit'));
            try {
                $limit->handle($this->hug(UserRole::Member, $submit, 'click'));
                self::fail('the third signed form submit in a minute went through');
            } catch (RateLimitException $e) {
                self::assertSame(429, $e->getStatusCode()->value);
            }
        });
    }

    /** A collaborative form's save and a grid's row or bulk action are writes too (Fable). */
    #[Test]
    public function a_collaborative_save_and_a_grid_action_are_counted(): void
    {
        $this->withSignedUi(function (): void {
            $limit = $this->limit(2);
            $limit->handle($this->hug(UserRole::Member, SignedContext::sign(['c' => 'platform.collab-form', 'i' => 'doc', 'p' => 'form', 'e' => 'save']), 'save'));
            $limit->handle($this->hug(UserRole::Member, SignedContext::sign(['c' => 'platform.grid', 'i' => 'books', 'p' => 'action', 'e' => 'invoke']), 'click'));
            $this->expectException(RateLimitException::class);
            $limit->handle($this->hug(UserRole::Member, SignedContext::sign(['c' => 'platform.grid', 'i' => 'books', 'p' => 'action', 'e' => 'invoke']), 'click'));
        });
    }

    /** A context the page minted verifies only after the request's binding is set (Fable). */
    #[Test]
    public function the_limit_runs_after_the_signed_context_is_bound(): void
    {
        $priority = static fn (\ReflectionClass $class): int => $class->getAttributes(AsPipelineListener::class)[0]->newInstance()->priority;

        self::assertGreaterThan(
            $priority(new \ReflectionClass(BindRequestToComponentRendererListener::class)),
            $priority(new \ReflectionClass(OsMemberWriteLimit::class)),
        );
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

    private function context(UserRole $role, string $method, string $id = 'm1', ?object $payload = null, ?Request $request = null): RequestPipelineContext
    {
        $user = new PlatformUser(id: $id, email: $id . '@example.test', passwordHash: 'x', tenantId: $role === UserRole::Owner ? '' : 'museum', role: $role);
        $context = (new \ReflectionClass(RequestPipelineContext::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(RequestPipelineContext::class, 'requestDto'))->setValue($context, $payload ?? new DialogClosePayload());
        (new \ReflectionProperty(RequestPipelineContext::class, 'request'))->setValue($context, $request ?? new Request($method, '/os/dialog/close', [], [], [], ['remote_addr' => '203.0.113.7'], []));
        (new \ReflectionProperty(RequestPipelineContext::class, 'authResult'))->setValue($context, new AuthResult(true, new UserPrincipal($user)));

        return $context;
    }

    /** A UI event request to the endpoint, its body carrying $blob as the signed context. */
    private function hug(UserRole $role, ?string $blob, string $semanticEvent): RequestPipelineContext
    {
        $body = ['eventId' => 'e1', 'semanticEvent' => $semanticEvent] + ($blob === null ? [] : ['signedContext' => $blob]);

        return $this->context($role, 'POST', 'm1', (new \ReflectionClass(HugEventPayload::class))->newInstanceWithoutConstructor(), new Request(
            'POST',
            '/__semitexa_hug',
            ['Content-Type' => 'application/json'],
            [],
            [],
            ['remote_addr' => '203.0.113.7'],
            [],
            (string) json_encode($body),
        ));
    }

    /** Signs with a test secret, a bound request and a registry holding the forms and the grid, all put back after. */
    private function withSignedUi(\Closure $test): void
    {
        $secret = getenv('APP_SECRET');
        $binding = SignedContextBinding::snapshot();
        $catalog = new \ReflectionProperty(UiComponentRegistry::class, 'catalog');
        $previous = $catalog->getValue();
        // bind() also registers a carried key and a queued-origin exporter in
        // process-wide registries: restored too (CodeRabbit, os#54).
        $carried = new \ReflectionProperty(CarriedContext::class, 'keys');
        $exporters = new \ReflectionProperty(QueuedOrigin::class, 'exporters');
        $carriedBefore = $carried->getValue();
        $exportersBefore = $exporters->getValue();
        putenv('APP_SECRET=os-write-limit-test-secret');
        // Bound as a real request is: the page's contexts carry its session and tenant.
        SignedContextBinding::bind('session-m1', 'museum');
        $catalog->setValue(null, null);
        UiComponentRegistry::register((new UiComponentMetadataFactory())->fromClass(FormComponent::class));
        UiComponentRegistry::register((new UiComponentMetadataFactory())->fromClass(GridComponent::class));
        UiComponentRegistry::register((new UiComponentMetadataFactory())->fromClass(CollaborativeFormComponent::class));
        try {
            $test();
        } finally {
            $catalog->setValue(null, $previous);
            $carried->setValue(null, $carriedBefore);
            $exporters->setValue(null, $exportersBefore);
            SignedContextBinding::restore($binding);
            putenv($secret === false ? 'APP_SECRET' : 'APP_SECRET=' . $secret);
        }
    }
}
