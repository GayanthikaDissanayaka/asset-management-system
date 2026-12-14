<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AuthAudit
{
    public static function record(
        string $event,
        ?User $actor,
        Request $request,
        array $details = []
    ): void {
        DB::transaction(function () use ($event, $actor, $request, $details) {
            $values = [
                'table_name' => 'auth_events',
                'record_id' => $actor?->user_id ?? 'UNKNOWN',
                'action' => 'UPDATE',
                'changed_by' => $actor?->user_id,
                'changed_at' => now(),
                'new_values' => json_encode(
                    ['event' => $event] + $details,
                    JSON_THROW_ON_ERROR
                ),
            ];

            if (Schema::hasColumn('audit_log', 'ip_address')) {
                $values['ip_address'] = $request->ip();
            }
            if (Schema::hasColumn('audit_log', 'note')) {
                $values['note'] = $event;
            }

            DB::table('audit_log')->insert($values);
        });
    }
}
