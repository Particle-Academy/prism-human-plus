<?php

declare(strict_types=1);

namespace Prism\HumanPlus\Exceptions;

use SensitiveParameter;

/**
 * The surface answered the handshake with an MCP revision this client does not speak.
 *
 * The surface wrote that value and a model may read the message, so the message
 * shows it only when it is a date, as every MCP revision is. The application
 * reads the value itself from `$offered`.
 */
final class UnsupportedMcpRevision extends HumanPlusException
{
    /** @param string|null $offered what the surface answered, or null when it named no revision */
    public function __construct(#[SensitiveParameter] public readonly ?string $offered)
    {
        parent::__construct(sprintf('Fancy surface negotiated unsupported MCP revision [%s].', match (true) {
            $offered === null => 'missing',
            preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $offered) === 1 => $offered,
            default => 'a value that is not a protocol revision',
        }));
    }
}
