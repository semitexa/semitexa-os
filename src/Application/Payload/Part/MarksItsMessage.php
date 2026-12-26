<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Part;

/**
 * The mark a page gave the chat message a request is about. The conversation keeps it beside the words and beside
 * what came of them ({@see \Semitexa\Os\Application\Service\SkillLoopRunner}), so a page whose request brought no
 * answer finds the answer there. Anything of another shape marks nothing.
 */
trait MarksItsMessage
{
    private string $ref = '';

    public function getRef(): string
    {
        return $this->ref;
    }

    public function setRef(string $ref): void
    {
        $this->ref = preg_match('/^[a-z0-9-]{1,64}$/D', $ref) === 1 ? $ref : '';
    }
}
