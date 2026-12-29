<?php

declare(strict_types=1);

namespace Prism\HumanPlus\Exceptions;

use Prism\Prism\Contracts\HasMessageForModel;

/** The tool is not trusted, or the surface does not offer it any more. Nothing was called. */
final class ToolNotOffered extends ToolRefused implements HasMessageForModel
{
    public static function named(string $tool): self
    {
        return new self(sprintf('Human+ tool [%s] is not trusted or was not offered.', $tool));
    }
}
