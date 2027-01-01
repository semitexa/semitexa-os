<?php

declare(strict_types=1);

namespace Semitexa\Os\Domain\Exception;

/**
 * A yes to a question that waits for none: it has had one, or is not in the conversation any more. What came of the first
 * yes is there under its mark, or is being done still.
 */
final class QuestionAnsweredException extends \RuntimeException
{
    /** @param string|null $yes the page's mark of the first yes; null where the question is not there */
    public function __construct(public readonly ?string $yes)
    {
        parent::__construct($yes === null ? 'This question is not in the conversation any more.' : 'A yes to this question has come before.');
    }
}
