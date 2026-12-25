<?php

declare(strict_types=1);

namespace Prism\HumanPlus\Contracts;

use Closure;
use Prism\HumanPlus\Data\SurfaceAttachment;

interface AttachmentStore
{
    public function get(string $id): ?SurfaceAttachment;

    public function put(SurfaceAttachment $attachment, ?int $expectedGeneration = null): void;

    /**
     * Runs the callback while no other worker holds this attachment. The lock
     * has to last until the callback ends: with a transport's `timeoutSeconds`
     * above 0, allow at least 8 times that value plus 15 seconds. With 0 no
     * lock is long enough.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function lock(string $id, Closure $callback): mixed;
}
