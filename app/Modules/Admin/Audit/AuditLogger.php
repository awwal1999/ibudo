<?php

namespace App\Modules\Admin\Audit;

use App\Modules\Admin\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;

final class AuditLogger
{
    public const IMPERSONATOR_SESSION_KEY = 'impersonator_id';

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function record(
        string $action,
        ?Model $subject = null,
        array $before = [],
        array $after = [],
        ?int $landlordId = null,
    ): AuditLog {
        $impersonator = session()->get(self::IMPERSONATOR_SESSION_KEY);

        return AuditLog::create([
            'actor_user_id' => auth()->id(),
            'impersonator_user_id' => is_numeric($impersonator) ? (int) $impersonator : null,
            'landlord_id' => $landlordId,
            'action' => $action,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'before' => $before === [] ? null : $before,
            'after' => $after === [] ? null : $after,
            'ip' => request()->ip(),
        ]);
    }
}
