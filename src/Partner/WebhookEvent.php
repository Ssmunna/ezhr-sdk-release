<?php

namespace EzHr\Laravel\Partner;

/** One verified event from EZ HR. `id` is the dedupe key: an event can arrive more than once. */
final class WebhookEvent
{
    /**
     * @param  array<string, mixed>  $data
     * @param  ?array{id?: string, externalId?: string}  $tenant
     */
    public function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $createdAt,
        public readonly ?array $tenant,
        public readonly array $data,
    ) {}

    /** The partner's own id of the tenant the event is about, when there is one. */
    public function tenantExternalId(): ?string
    {
        return $this->tenant['externalId'] ?? null;
    }

    /** The partner's own user id, on a `notification.created` event. */
    public function userExternalId(): ?string
    {
        $v = $this->data['userExternalId'] ?? null;

        return is_string($v) && $v !== '' ? $v : null;
    }
}
