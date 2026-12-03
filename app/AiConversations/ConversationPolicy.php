<?php

declare(strict_types=1);

namespace App\AiConversations;

use App\Enums\PermissionEnum;
use App\Models\User;
use App\Services\EffectivePermissionResolverService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Laravel\Ai\Models\Conversation;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Enums\ActorKindEnum;
use Qiick\Access\Laravel\AccessContext;

/** Applies the same live owner and organisation perimeter to assistant lists and individual chats. */
final class ConversationPolicy
{
    public function __construct(
        private readonly TeamContextContract $teams,
        private readonly EffectivePermissionResolverService $permissions,
    ) {}

    public function member(): ?User
    {
        $actor = AccessContext::current();

        return $actor?->kind === ActorKindEnum::WebSession && $actor->user instanceof User ? $actor->user : null;
    }

    public function organisation(User $user): ?string
    {
        $organisationId = $this->teams->currentId();

        if (! is_string($organisationId) || ! $this->member()?->is($user)
            || ! config('excubia.ai_enabled') || ! $this->permissions->hasPermission($user, PermissionEnum::CanUseAi->value)) {
            return null;
        }

        $hasActiveMembership = $user->principal()->useWritePdo()
            ->where('organisation_id', $organisationId)
            ->whereNull('deactivated_at')
            ->whereHas('user', fn (Builder $users) => $users->where('is_active', true))
            ->exists();

        return $hasActiveMembership ? $organisationId : null;
    }

    /** @return Builder<Conversation> */
    public function visibleTo(User $user): Builder
    {
        $organisationId = $this->organisation($user);
        $conversations = self::ownedBy(Conversation::participantType($user), Conversation::participantKey($user));

        if ($organisationId === null) {
            return $conversations->whereRaw('1 = 0');
        }

        $conversationKey = $conversations->getModel()->getQualifiedKeyName();

        return $conversations->whereExists(ConversationContext::query()->where('organisation_id', $organisationId)
            ->whereColumn('conversation_id', $conversationKey));
    }

    public function view(User $user, string $conversationId): bool
    {
        return self::isConversationId($conversationId)
            && $this->visibleTo($user)->whereKey($conversationId)->exists();
    }

    /** The SDK generates canonical UUIDs. Reject aliases across case-insensitive databases and turn locks. */
    public static function isConversationId(string $conversationId): bool
    {
        return strlen($conversationId) === 36 && strtolower($conversationId) === $conversationId && Str::isUuid($conversationId);
    }

    public function authorizeTurn(User $user, ?string $conversationId): string
    {
        $organisationId = $this->organisation($user);

        if ($organisationId === null || ($conversationId !== null && ! $this->view($user, $conversationId))) {
            throw new AuthorizationException('The assistant conversation is unavailable.');
        }

        return $organisationId;
    }

    /** @return Builder<Conversation> */
    public static function ownedBy(string $participantType, string|int $participantId): Builder
    {
        return Conversation::query()->useWritePdo()
            ->where('participant_type', $participantType)->where('participant_id', $participantId);
    }
}
