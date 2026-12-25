<?php

declare(strict_types=1);

namespace Prism\HumanPlus\Stores;

use Closure;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Encryption\Encrypter;
use InvalidArgumentException;
use Prism\HumanPlus\Contracts\AttachmentStore;
use Prism\HumanPlus\Data\Participant;
use Prism\HumanPlus\Data\SurfaceAttachment;
use Prism\HumanPlus\Data\SurfaceInvitation;
use Prism\HumanPlus\Data\SurfaceRevision;
use Prism\HumanPlus\Enums\AttachmentState;
use Prism\HumanPlus\Enums\ChangeFeed;
use Prism\HumanPlus\Enums\ConflictDetection;
use Prism\HumanPlus\Exceptions\HumanPlusException;
use Prism\HumanPlus\Support\LockWindow;

final readonly class LaravelAttachmentStore implements AttachmentStore
{
    /**
     * @param  int  $lockSeconds  How long an attachment stays locked at most, also after a killed worker. It has to
     *                            outlast the longest call: 8 times the transport's `timeoutSeconds`, plus 15.
     */
    public function __construct(
        private CacheFactory $cache,
        private Encrypter $encrypter,
        private ?string $store = null,
        private string $prefix = 'prism-human-plus:',
        private int $ttlSeconds = 86400,
        private int $lockSeconds = 255,
    ) {
        if ($lockSeconds < 45) {
            throw new InvalidArgumentException('The Human+ attachment lock must last at least 45 seconds.');
        }
    }

    public function get(string $id): ?SurfaceAttachment
    {
        $encrypted = $this->cache->store($this->store)->get($this->prefix.$id);
        if (! is_string($encrypted)) {
            return null;
        }
        $json = $this->encrypter->decrypt($encrypted, unserialize: false);
        if (! is_string($json)) {
            throw new HumanPlusException('Stored Human+ attachment is malformed.');
        }
        $value = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($value)) {
            throw new HumanPlusException('Stored Human+ attachment is malformed.');
        }
        try {
            $invitation = new SurfaceInvitation((string) $value['relay'], (string) $value['session'], (string) $value['token'], (string) $value['surface'], (string) $value['application'], (bool) ($value['allow_insecure_loopback'] ?? false));
        } catch (InvalidArgumentException $invalid) {
            // An earlier version could store what this one refuses. The row stays as it is.
            throw new HumanPlusException('The stored Human+ attachment cannot be used: '.$invalid->getMessage().' Attach the surface again.');
        }
        $participant = new Participant((string) $value['participant_id'], (string) $value['participant_name'], (string) $value['participant_color']);

        // A revision only survives a round trip if it is stored, and it HAS to
        // survive one: the agent that reads and the agent that writes are often
        // different queue workers, so an in-memory marker would leave every
        // write unpinned in precisely the deployment this protects.
        $revision = is_array($value['revision'] ?? null) && is_string($value['revision']['token'] ?? null)
            ? SurfaceRevision::observed($value['revision']['token'], (string) ($value['revision']['observed_from'] ?? 'unknown'))
            : null;

        return new SurfaceAttachment(
            (string) $value['id'], (string) $value['owner'], $invitation, $participant, (string) $value['client'],
            (int) $value['generation'], AttachmentState::from((string) $value['state']),
            $revision,
            // Absent for a row written before this existed, and NotObserved is
            // the correct reading of that: not "this surface has none", but
            // "nobody has looked yet" — which is what a fresh attachment says.
            ConflictDetection::tryFrom((string) ($value['conflict_detection'] ?? '')) ?? ConflictDetection::NotObserved,
            // Same reading for the same reason: absent means nobody has looked,
            // never "this surface has no feed".
            ChangeFeed::tryFrom((string) ($value['change_feed'] ?? '')) ?? ChangeFeed::NotObserved,
        );
    }

    public function put(SurfaceAttachment $attachment, ?int $expectedGeneration = null): void
    {
        if ($expectedGeneration !== null && $this->get($attachment->id)?->generation !== $expectedGeneration) {
            throw new HumanPlusException('Human+ attachment changed while this worker was acting.');
        }
        // Another worker can have stored something newer by now. What this one saw late it does not write;
        // only a detach still counts, because the relay has been told and the caller is told that it is done.
        if (LockWindow::hasEnded($attachment->id) && $attachment->state !== AttachmentState::Detached) {
            return;
        }
        $value = [
            'id' => $attachment->id, 'owner' => $attachment->owner, 'relay' => $attachment->invitation->relayBaseUrl,
            'session' => $attachment->invitation->sessionId, 'token' => $attachment->invitation->token,
            'allow_insecure_loopback' => $attachment->invitation->allowInsecureLoopback,
            'surface' => $attachment->invitation->surfaceId, 'application' => $attachment->invitation->application,
            'participant_id' => $attachment->participant->id, 'participant_name' => $attachment->participant->name,
            'participant_color' => $attachment->participant->color, 'client' => $attachment->clientId,
            'generation' => $attachment->generation, 'state' => $attachment->state->value,
            'revision' => $attachment->revision?->toArray(),
            'conflict_detection' => $attachment->conflictDetection->value,
            'change_feed' => $attachment->changeFeed->value,
        ];
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $this->cache->store($this->store)->put($this->prefix.$attachment->id, $this->encrypter->encrypt($json, serialize: false), $this->ttlSeconds);
    }

    public function lock(string $id, Closure $callback): mixed
    {
        $repository = $this->cache->store($this->store);
        if (! $repository->getStore() instanceof LockProvider) {
            throw new HumanPlusException('Configured Human+ attachment cache does not support atomic locks.');
        }

        return $repository->getStore()->lock($this->prefix.'lock:'.$id, $this->lockSeconds)->block(5, fn (): mixed => LockWindow::during($id, $this->lockSeconds, $callback));
    }
}
