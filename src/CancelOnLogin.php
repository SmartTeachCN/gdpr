<?php

namespace Flarum\Gdpr;

use Carbon\Carbon;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Http\AccessToken;
use Flarum\User\Event\LoggedIn;
use Flarum\User\User;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\ConnectionInterface;

final class CancelOnLogin
{
    public function __construct(private ConnectionInterface $db, private Repository $cache)
    {
    }

    public function handle(LoggedIn $event): void
    {
        $this->cancel($event->token);
    }

    public function cancel(AccessToken $token): void
    {
        $loginAt = Carbon::now('UTC');
        $cancelled = $this->db->transaction(function () use ($token, $loginAt) {
            // Same lock order as submission and the scheduler. Never cancel a newer
            // application with a login token that submission has already revoked.
            $user = User::query()->lockForUpdate()->find($token->user_id);
            if (!$user || $user->anonymized) {
                $token->delete();

                return false;
            }
            if (!$user->accessTokens()->whereKey($token->id)->exists()) {
                return false;
            }

            return ErasureRequest::coolingOff()
                ->where('user_id', $user->id)
                ->where('created_at', '>', $loginAt->copy()->subHours(ErasureRequest::COOLING_HOURS))
                ->update(['status' => ErasureRequest::STATUS_CANCELLED, 'cancelled_at' => $loginAt]);
        });

        if ($cancelled) {
            // OAuth establishes a fresh session from the remember cookie on the next request.
            $this->cache->put(self::noticeKey($token->token), true, 600);
        }
    }

    public static function noticeKey(string $token): string
    {
        return 'gdpr.cancelled.'.hash('sha256', $token);
    }
}
