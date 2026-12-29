<?php

declare(strict_types=1);

namespace Prism\HumanPlus\Exceptions;

use Prism\Prism\Contracts\HasMessageForModel;

/**
 * The surface is gone for good.
 *
 * The model reads the message. A relay transport of your own that throws this
 * writes the message itself, and never puts the text of another error in it.
 */
final class SurfaceUnavailable extends HumanPlusException implements HasMessageForModel {}
