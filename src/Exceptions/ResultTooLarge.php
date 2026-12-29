<?php

declare(strict_types=1);

namespace Prism\HumanPlus\Exceptions;

use Prism\Prism\Contracts\HasMessageForModel;

/** The surface answered the call with more text than the limit allows. The text is not shown. */
final class ResultTooLarge extends ToolRefused implements HasMessageForModel
{
    public static function afterTheCall(): self
    {
        return new self(
            'Human+ tool result exceeds the declared byte budget. The call has already run, and what it changed stays changed. '
            .'If the tool only reads, ask it for less. Otherwise do not repeat the call.'
        );
    }
}
