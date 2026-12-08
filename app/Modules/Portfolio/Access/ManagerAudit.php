<?php

namespace App\Modules\Portfolio\Access;

use App\Models\User;
use App\Modules\Admin\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Model;

/**
 * Audits writes a manager makes on a landlord's behalf. The owner's own writes are not recorded here.
 */
final class ManagerAudit
{
    public function __construct(
        private readonly CurrentLandlord $current,
        private readonly LandlordAccess $access,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function record(User $actor, string $action, Model $subject, array $before = [], array $after = []): void
    {
        $landlordId = $this->current->get()->id;

        if ($this->access->isOwner($actor, $landlordId)) {
            return;
        }

        $this->audit->record($action, $subject, $before, $after, $landlordId);
    }
}
