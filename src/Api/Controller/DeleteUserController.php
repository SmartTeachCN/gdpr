<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\Api\Controller;

use Carbon\Carbon;
use Flarum\Api\Controller\AbstractDeleteController;
use Flarum\Foundation\ValidationException;
use Flarum\Gdpr\Jobs\ErasureJob;
use Flarum\Gdpr\Jobs\GdprJob;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Http\RequestUtil;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\UserRepository;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Arr;
use Psr\Http\Message\ServerRequestInterface;

class DeleteUserController extends AbstractDeleteController
{
    public function __construct(
        protected UserRepository $users,
        protected SettingsRepositoryInterface $settings,
        protected Queue $queue,
        private ConnectionInterface $db
    ) {
    }

    public function delete(ServerRequestInterface $request): void
    {
        $actor = RequestUtil::getActor($request);
        $user = $this->users->findOrFail(Arr::get($request->getQueryParams(), 'id'), $actor);
        $mode = Arr::get($request->getQueryParams(), 'mode', $this->settings->get('flarum-gdpr.default-erasure'));

        if (!in_array($mode, [ErasureRequest::MODE_ANONYMIZATION, ErasureRequest::MODE_DELETION])) {
            throw new ValidationException(['mode' => "Invalid erasure mode: {$mode}"]);
        }

        $actor->assertCan('delete', $user);

        $erasureRequest = $this->db->transaction(function () use ($user, $actor, $mode) {
            $user->newQuery()->lockForUpdate()->findOrFail($user->id);
            $erasure = ErasureRequest::query()->where('user_id', $user->id)->lockForUpdate()->first();
            if ($erasure && $erasure->status === ErasureRequest::STATUS_COOLING_OFF) {
                throw new ValidationException(['user' => 'The erasure cooling period is still pending.']);
            }

            $erasure ??= new ErasureRequest();
            $erasure->user_id = $user->id;
            $erasure->status = ErasureRequest::STATUS_MANUAL;
            $erasure->created_at = Carbon::now();
            $erasure->processed_mode = $mode;
            $erasure->processed_at = Carbon::now();
            $erasure->processed_by = $actor->id;
            $erasure->save();

            return $erasure;
        });

        $this->queue->push(
            job: new ErasureJob($erasureRequest),
            queue: GdprJob::$onQueue
        );
    }
}
