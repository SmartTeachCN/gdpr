<?php

use Carbon\Carbon;
use Illuminate\Database\Schema\Builder;

return [
    'up' => function (Builder $schema) {
        $db = $schema->getConnection();
        $db->transaction(function () use ($db) {
            $db->table('gdpr_erasure')
                ->where('status', 'awaiting_user_confirmation')
                ->whereNull('processed_at')
                ->update(['status' => 'cancelled', 'cancelled_at' => Carbon::now('UTC')]);

            // Previously confirmed requests stay in the manual queue only.
            $db->table('gdpr_erasure')->whereNotNull('verification_token')->update(['verification_token' => null]);
        });
    },
    'down' => function (Builder $schema) {
        // Never reactivate retired links or leave an invisible pending request on rollback.
        $schema->getConnection()->table('gdpr_erasure')
            ->where('status', 'cooling_off')
            ->update(['status' => 'cancelled', 'cancelled_at' => Carbon::now('UTC')]);
    },
];
