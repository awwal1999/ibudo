<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Modules\Admin\Audit\AuditLogger;
use App\Modules\Portfolio\Models\Landlord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class AuditLoggerTest extends TestCase
{
    use RefreshDatabase;

    public function test_records_actor_subject_and_changes(): void
    {
        $actor = User::factory()->create();
        $subject = User::factory()->create();
        $landlord = Landlord::factory()->create();
        $this->actingAs($actor);

        $log = app(AuditLogger::class)->record(
            'user.renamed',
            $subject,
            before: ['name' => 'Old'],
            after: ['name' => 'New'],
            landlordId: $landlord->id,
        );

        $this->assertSame($actor->id, $log->actor_user_id);
        $this->assertNull($log->impersonator_user_id);
        $this->assertSame('user.renamed', $log->action);
        $this->assertSame($subject->getMorphClass(), $log->subject_type);
        $this->assertSame($subject->id, $log->subject_id);
        $this->assertSame(['name' => 'Old'], $log->before);
        $this->assertSame(['name' => 'New'], $log->after);
        $this->assertSame($landlord->id, $log->landlord_id);
        $this->assertSame('127.0.0.1', $log->ip);
    }

    public function test_records_impersonator_from_session(): void
    {
        $staff = User::factory()->create();
        $user = User::factory()->create();
        $this->actingAs($user);
        session([AuditLogger::IMPERSONATOR_SESSION_KEY => $staff->id]);

        $log = app(AuditLogger::class)->record('something.changed');

        $this->assertSame($staff->id, $log->impersonator_user_id);
    }

    public function test_audit_logs_cannot_be_updated(): void
    {
        $log = app(AuditLogger::class)->record('system.event');

        $this->expectException(LogicException::class);

        $log->update(['action' => 'tampered']);
    }

    public function test_audit_logs_cannot_be_deleted(): void
    {
        $log = app(AuditLogger::class)->record('system.event');

        $this->expectException(LogicException::class);

        $log->delete();
    }
}
