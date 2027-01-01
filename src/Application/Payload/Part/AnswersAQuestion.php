<?php

declare(strict_types=1);

namespace Semitexa\Os\Application\Payload\Part;

/**
 * The mark of the message, or of the yes, whose answer was the question that this is a yes to: {@see MarksItsMessage}
 * of then. By it the question has one yes and no second
 * ({@see \Semitexa\Os\Application\Service\ConversationStore::answer()}).
 */
trait AnswersAQuestion
{
    private string $question = '';

    public function getQuestion(): string
    {
        return $this->question;
    }

    public function setQuestion(string $question): void
    {
        $this->question = preg_match('/^[a-z0-9-]{1,64}$/D', $question) === 1 ? $question : '';
    }
}
