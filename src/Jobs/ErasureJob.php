<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\Jobs;

use Flarum\Gdpr\EraseUser;
use Flarum\Gdpr\Models\ErasureRequest;
use Illuminate\Contracts\Mail\Mailer;

class ErasureJob extends GdprJob
{
    public function __construct(private ErasureRequest $erasureRequest)
    {
    }

    public function handle(EraseUser $processor, Mailer $mailer): void
    {
        // A queued legacy job can outlive the request that originally created it.
        $request = $this->erasureRequest->fresh();
        if (!$request || ($request->status !== ErasureRequest::STATUS_MANUAL
            && ($request->status !== ErasureRequest::STATUS_PROCESSED || !$request->user_confirmed_at || $request->cancelled_at))) {
            return;
        }

        $user = $request->user;
        if (!$user || ($user->anonymized && $request->processed_mode === ErasureRequest::MODE_ANONYMIZATION)) {
            return;
        }

        $event = $processor->erase($request, $user);
        $processor->notify($request, $event, $mailer);
    }
}
