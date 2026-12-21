<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\Console;

use Carbon\Carbon;
use Flarum\Gdpr\EraseUser;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\User\User;
use Illuminate\Console\Command;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;
use Throwable;

class ProcessEraseRequests extends Command
{
    protected $signature = 'gdpr:process-erase-requests';
    protected $description = 'Anonymize accounts whose 168-hour cooling period has expired.';

    public function handle(ConnectionInterface $db, EraseUser $processor, Mailer $mailer, LoggerInterface $log): int
    {
        $cutoff = Carbon::now('UTC')->subHours(ErasureRequest::COOLING_HOURS);
        $due = ErasureRequest::coolingOff()->where('created_at', '<=', $cutoff);
        $failed = false;

        foreach ((clone $due)->select(['id', 'user_id'])->lazyById(100) as $candidate) {
            try {
                $result = $db->transaction(function () use ($candidate, $due, $processor) {
                    // Scanning is not a claim: a concurrent login, resubmission or
                    // another worker may have changed this row since the scan.
                    $user = User::query()->lockForUpdate()->find($candidate->user_id);
                    $request = (clone $due)->where('user_id', $candidate->user_id)->lockForUpdate()->find($candidate->id);
                    if (!$user || !$request) {
                        return null;
                    }

                    $request->processed_mode = ErasureRequest::MODE_ANONYMIZATION;
                    $request->status = ErasureRequest::STATUS_PROCESSED;
                    $request->processed_at = Carbon::now('UTC');
                    $request->reason = null;
                    $request->save();

                    return [$request, $processor->erase($request, $user)];
                });
            } catch (Throwable $e) {
                $failed = true;
                $log->error('GDPR erasure rolled back; will retry.', ['id' => $candidate->id, 'error' => get_class($e)]);
                continue;
            }

            if ($result) {
                // Never roll back completed erasure or repeat it for a mail failure.
                try {
                    $processor->notify($result[0], $result[1], $mailer);
                } catch (Throwable $e) {
                    $log->error('GDPR completion email failed.', ['id' => $candidate->id, 'error' => get_class($e)]);
                }
            }
        }

        return $failed ? 1 : 0;
    }
}
