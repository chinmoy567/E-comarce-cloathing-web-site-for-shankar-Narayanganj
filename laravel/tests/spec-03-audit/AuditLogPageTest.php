<?php

use App\Enums\ActorType;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Auth\PermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\StaffHelpers;

/* Spec 03 acceptance 17 (port of legacy auditLogs.api.test.ts): the audit page and its permission. */

uses(RefreshDatabase::class, StaffHelpers::class);

beforeEach(function () {
    $this->admin = User::factory()->admin()->create(['must_change_password' => false]);
    $this->manager = User::factory()->create(['created_by' => $this->admin->id, 'must_change_password' => false]);
});

it('lets the Admin read the log, with actor, action and entity', function () {
    AuditLog::query()->forceCreate(['entity_type' => 'widget', 'action' => 'widget_made', 'actor_user_id' => $this->admin->id, 'actor_type' => ActorType::USER]);

    $this->asStaff($this->admin)->get('/admin/audit-logs')->assertOk()
        ->assertSee('widget_made')->assertSee($this->admin->user_identifier);
});

it('refuses a Manager until audit.view is granted', function () {
    $this->asStaff($this->manager)->get('/admin/audit-logs')->assertForbidden();

    app(PermissionService::class)->grant($this->manager->id, 'audit.view', $this->admin->id);
    $this->forgetGuards();
    $this->asStaff($this->manager)->get('/admin/audit-logs')->assertOk();
});

it('filters by entity type', function () {
    foreach (['alpha', 'beta'] as $type) {
        AuditLog::query()->forceCreate(['entity_type' => $type, 'action' => "{$type}_action", 'actor_type' => ActorType::SYSTEM]);
    }

    $this->asStaff($this->admin)->get('/admin/audit-logs?entity_type=alpha')->assertOk()
        ->assertSee('alpha_action')->assertDontSee('beta_action');
});

it('rejects a page size over 100 and unknown filters', function () {
    $this->asStaff($this->admin)->get('/admin/audit-logs?pageSize=101')->assertSessionHasErrors('pageSize');
    $this->asStaff($this->admin)->get('/admin/audit-logs?bogus=1')->assertSessionHasErrors('bogus');
});

it('sends a signed-out visitor to the login page', function () {
    $this->get('/admin/audit-logs')->assertRedirect('/admin/login');
});

describe('admin sign-in page (browser test finding)', function () {
    it('binds the button to a name the form actually has, so Alpine raises no error', function () {
        $html = $this->get('/admin/login')->assertOk()->getContent();

        expect($html)->toContain('x-data="submitOnce"')
            ->and($html)->toContain('x-bind:disabled="busy"')
            ->and($html)->not->toContain('x-bind:disabled="blocked"');
    });
});
