<?php

declare(strict_types=1);

namespace Semitexa\Os\Domain\Exception;

/**
 * A yes that no question waits for: it has had one, is not in the conversation any more, or asked for something else. What
 * came of the first yes is there under its mark, or is being done still.
 */
final class QuestionAnsweredException extends \RuntimeException
{
    /** @param string|null $yes the page's mark of the first yes; null where nothing asks for this one */
    public function __construct(public readonly ?string $yes)
    {
        parent::__construct($yes === null ? 'Nothing in the conversation asks for this yes.' : 'A yes to this question has come before.');
    }
}
