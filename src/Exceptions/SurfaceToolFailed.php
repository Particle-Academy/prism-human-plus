<?php

declare(strict_types=1);

namespace Prism\HumanPlus\Exceptions;

use Prism\Prism\Contracts\HasMessageForModel;

/**
 * A tool of the surface ran and answered with an error of its own.
 *
 * The message is the text of that answer. It has to be framed as outside text
 * and limited in size before it comes here.
 */
final class SurfaceToolFailed extends HumanPlusException implements HasMessageForModel {}
