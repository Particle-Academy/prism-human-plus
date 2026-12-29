<?php

declare(strict_types=1);

namespace Prism\HumanPlus\Exceptions;

use Prism\Prism\Contracts\HasMessageForModel;

/**
 * The surface refused the arguments of a tool call: JSON-RPC error -32602.
 *
 * The model can choose other arguments. Every other protocol error is a
 * HumanPlusException, which the model does not read. The message has to be
 * framed as outside text and limited in size before it comes here.
 */
final class ArgumentsRefused extends HumanPlusException implements HasMessageForModel {}
