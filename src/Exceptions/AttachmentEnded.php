<?php

declare(strict_types=1);

namespace Prism\HumanPlus\Exceptions;

use Prism\HumanPlus\Enums\AttachmentState;
use Prism\Prism\Contracts\HasMessageForModel;

/** The attachment is over: detached, unauthorized, or its surface is gone. Nothing was called. */
final class AttachmentEnded extends HumanPlusException implements HasMessageForModel
{
    public static function in(AttachmentState $state): self
    {
        return new self(sprintf('Human+ attachment is [%s]; create a new attachment to join another surface lifecycle.', $state->value));
    }
}
