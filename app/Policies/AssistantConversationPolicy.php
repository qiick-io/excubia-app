<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\PermissionEnum;
use App\Models\User;
use App\Services\EffectivePermissionResolverService;
use App\Services\SettingsRepositoryService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Enums\ActorKindEnum;
use Qiick\Access\Laravel\AccessContext;
use Qiick\AiConversations\Contracts\ConversationPolicyContract;
use Qiick\AiConversations\Data\ConversationActorData;
use Qiick\AiConversations\Services\ConversationAccessService;

/** Resolves the assistant's active web member using Excubia's AI permission and principal. */
final readonly class AssistantConversationPolicy implements ConversationPolicyContract
{
    public function __construct(
        private TeamContextContract $teams,
        private EffectivePermissionResolverService $permissions,
        private ConversationAccessService $access,
    ) {}

    public function actor(): ?ConversationActorData
    {
        $verified = AccessContext::current();
        $organisationId = $this->teams->currentId();
        $member = $verified?->user;

        if ($verified?->kind !== ActorKindEnum::WebSession || ! $member instanceof User || ! is_string($organisationId)
            || ! app(SettingsRepositoryService::class)->isAiEnabled() || ! $this->permissions->hasPermission($member, PermissionEnum::CanUseAi->value)) {
            return null;
        }

        $hasActiveMembership = $member->principal()->useWritePdo()
            ->where('organisation_id', $organisationId)
            ->whereNull('deactivated_at')
            ->whereHas('user', fn (Builder $users) => $users->where('is_active', true))
            ->exists();

        return $hasActiveMembership ? ConversationActorData::forParticipant($member, $organisationId) : null;
    }

    public function lockActor(ConversationActorData $actor): void
    {
        $member = User::query()->whereKey($actor->participantId)->where('is_active', true)->lockForUpdate()->first();

        if ($member === null || $this->actor() != $actor) {
            throw new AuthorizationException('The assistant conversation is unavailable.');
        }
    }

    public function authorizeTurn(User $user, ?string $sdkConversationId): string
    {
        $actor = $this->access->authorizeActor();

        if (! $actor->matches($user->getMorphClass(), $user->id)
            || ($sdkConversationId !== null && (! ConversationAccessService::isConversationId($sdkConversationId)
                || ! $this->access->visibleTo($user)->whereKey($sdkConversationId)->exists()))) {
            throw new AuthorizationException('The assistant conversation is unavailable.');
        }

        return $actor->organisationId;
    }
}
