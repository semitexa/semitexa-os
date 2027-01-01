<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Handler\PayloadHandler;

use Semitexa\Os\Application\Service\OsAssistant;
use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Session\SessionInterface;
use Semitexa\Os\Application\Payload\Request\ApproveSkillPayload;
use Semitexa\Os\Application\Service\OsSkillScope;
use Semitexa\Os\Application\Service\OsWords;
use Semitexa\Os\Application\Service\SkillLoopRunner;
use Semitexa\Os\Domain\Exception\QuestionAnsweredException;

/**
 * Executes a user-approved skill and returns the {@see \Semitexa\Os\Domain\Model\IntentOutcome}
 * as JSON.
 */
#[AsPayloadHandler(payload: ApproveSkillPayload::class, resource: ResourceResponse::class)]
final class ApproveSkillHandler implements TypedHandlerInterface
{
    #[InjectAsMutable]
    protected SessionInterface $session;

    #[InjectAsReadonly]
    protected SkillLoopRunner $runner;

    #[InjectAsReadonly]
    protected OsSkillScope $scopes;

    public function handle(ApproveSkillPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        OsAssistant::refuseWhenOff('/os/skill');

        $scope = $this->scopes->forSession(isset($this->session) ? $this->session : null);

        if ($scope === null) {
            // The route is gated, so this means the session lapsed between the
            // page load and the click. Running nothing is the only safe reading.
            return $resource
                ->setContent((string) json_encode([
                    'decision' => 'error',
                    'error' => OsWords::ofConsole()->say('os.refused.sign-in-again'),
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
                ->setStatusCode(401)
                ->setHeader('Content-Type', 'application/json');
        }

        try {
            $outcome = $this->runner->approveAndExecute(
                $payload->getIntent(),
                $payload->getSkill(),
                $payload->getArguments(),
                $scope,
                $payload->getRef(),
                $payload->getQuestion(),
            );
        } catch (QuestionAnsweredException $e) {
            // The page finds in the conversation what came of the first yes, by its mark.
            return $resource
                ->setContent((string) json_encode([
                    'decision' => 'error',
                    'error' => OsWords::ofConsole()->say($e->yes === null ? 'os.replies.step.gone' : 'os.replies.step.answered'),
                    'yes' => $e->yes,
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
                ->setStatusCode(409)
                ->setHeader('Content-Type', 'application/json');
        }

        return $resource
            ->setContent((string) json_encode($outcome->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
            ->setHeader('Content-Type', 'application/json');
    }
}
