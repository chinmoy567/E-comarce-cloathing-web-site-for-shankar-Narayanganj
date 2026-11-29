<?php

use App\Enums\ActorType;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/*
| Spec 02 acceptance 11 and test 9: the audit log is append-only (port of
| legacy spec-03-audit/audit.repository.test.ts). The guarantee is the ABSENCE
| of a mutation path, so the first tests inspect the class by reflection: if
| someone adds an update or delete method, this fails before it ships.
*/

uses(RefreshDatabase::class);

const ENTITY_ID = '11111111-1111-4111-8111-111111111111';

describe('AuditLogger surface (acceptance 11)', function () {
    it('exposes only append and read methods', function () {
        $methods = collect((new ReflectionClass(AuditLogger::class))->getMethods(ReflectionMethod::IS_PUBLIC))
            ->map->getName()->sort()->values()->all();

        expect($methods)->toBe(['append', 'forEntity']);
    });

    it('has no public method whose name suggests mutation', function () {
        $mutating = collect((new ReflectionClass(AuditLogger::class))->getMethods(ReflectionMethod::IS_PUBLIC))
            ->map->getName()
            ->filter(fn (string $name) => preg_match('/update|delete|remove|purge|destroy|truncate|edit|modify/i', $name));

        expect($mutating->all())->toBe([]);
    });
});

describe('AuditLog model refuses changes (acceptance 11)', function () {
    beforeEach(function () {
        $this->log = app(AuditLogger::class)->append([
            'entity_type' => 'order', 'entity_id' => ENTITY_ID, 'action' => 'status_change',
            'new_value' => ['status' => 'CONFIRMED'], 'actor_type' => ActorType::SYSTEM,
        ]);
    });

    it('throws on update and leaves the row unchanged', function () {
        // Two layers: mass assignment is refused, and even unguarded, the updating hook refuses.
        expect(fn () => AuditLog::first()->update(['reason' => 'rewritten']))->toThrow(MassAssignmentException::class)
            ->and(fn () => AuditLog::unguarded(fn () => AuditLog::first()->update(['reason' => 'rewritten'])))->toThrow(LogicException::class, 'append-only')
            ->and(DB::table('audit_logs')->where('id', $this->log->id)->value('reason'))->toBeNull();
    });

    it('throws on save of a modified existing row', function () {
        $log = AuditLog::first();
        $log->forceFill(['action' => 'tampered']);

        expect(fn () => $log->save())->toThrow(LogicException::class)
            ->and(DB::table('audit_logs')->value('action'))->toBe('status_change');
    });

    it('throws on delete and keeps the row', function () {
        expect(fn () => AuditLog::first()->delete())->toThrow(LogicException::class)
            ->and(DB::table('audit_logs')->count())->toBe(1);
    });

    it('is not mass assignable', function () {
        expect((new AuditLog)->isFillable('action'))->toBeFalse();
    });
});

describe('append round-trip (test 9, §5.21.11)', function () {
    it('round-trips previous/new value, actor, reason and request id', function () {
        $actor = User::factory()->admin()->create();

        $entry = app(AuditLogger::class)->append([
            'entity_type' => 'order',
            'entity_id' => ENTITY_ID,
            'action' => 'status_change',
            'previous_value' => ['status' => 'PENDING'],
            'new_value' => ['status' => 'CONFIRMED'],
            'reason' => 'Payment verified',
            'actor_user_id' => $actor->id,
            'actor_type' => 'USER',
            'request_id' => 'req-123',
        ])->fresh();

        expect($entry->only(['entity_type', 'entity_id', 'action', 'previous_value', 'new_value', 'reason', 'actor_user_id', 'request_id']))
            ->toBe([
                'entity_type' => 'order',
                'entity_id' => ENTITY_ID,
                'action' => 'status_change',
                'previous_value' => ['status' => 'PENDING'],
                'new_value' => ['status' => 'CONFIRMED'],
                'reason' => 'Payment verified',
                'actor_user_id' => $actor->id,
                'request_id' => 'req-123',
            ])
            ->and($entry->actor_type)->toBe(ActorType::USER)
            ->and($entry->actor->is($actor))->toBeTrue()
            ->and($entry->created_at)->toBeInstanceOf(DateTimeImmutable::class);
    });

    it('accepts a system-level event with no entity id or values', function () {
        $entry = app(AuditLogger::class)->append([
            'entity_type' => 'system', 'action' => 'admin_seeded', 'actor_type' => ActorType::SYSTEM,
        ])->fresh();

        expect($entry->entity_id)->toBeNull()
            ->and($entry->previous_value)->toBeNull()
            ->and($entry->new_value)->toBeNull()
            ->and($entry->actor_user_id)->toBeNull();
    });

    it('takes the current request id when the caller gives none', function () {
        request()->attributes->set('request_id', 'req-from-middleware');

        $entry = app(AuditLogger::class)->append(['entity_type' => 'system', 'action' => 'x', 'actor_type' => 'SYSTEM']);

        expect($entry->request_id)->toBe('req-from-middleware');
    });

    it('rejects an unknown field or actor type', function () {
        expect(fn () => app(AuditLogger::class)->append(['entity_type' => 'x', 'action' => 'y', 'actor_type' => 'SYSTEM', 'id' => 'forged']))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => app(AuditLogger::class)->append(['entity_type' => 'x', 'action' => 'y', 'actor_type' => 'ROBOT']))
            ->toThrow(ValueError::class)
            ->and(DB::table('audit_logs')->count())->toBe(0);
    });
});

describe('forEntity', function () {
    beforeEach(function () {
        $id = '22222222-2222-4222-8222-222222222222';
        foreach (['CONFIRMED', 'SHIPPED', 'DELIVERED'] as $status) {
            app(AuditLogger::class)->append([
                'entity_type' => 'order', 'entity_id' => $id, 'action' => 'status_change',
                'new_value' => ['status' => $status], 'actor_type' => 'SYSTEM',
            ]);
        }
        app(AuditLogger::class)->append([
            'entity_type' => 'order', 'entity_id' => ENTITY_ID, 'action' => 'status_change', 'actor_type' => 'SYSTEM',
        ]);
    });

    it('lists one entity history newest first', function () {
        $page = app(AuditLogger::class)->forEntity('order', '22222222-2222-4222-8222-222222222222');

        expect($page->total())->toBe(3)
            ->and(collect($page->items())->map(fn ($e) => $e->new_value['status'])->all())->toBe(['DELIVERED', 'SHIPPED', 'CONFIRMED']);
    });

    it('paginates without losing the total', function () {
        $page = app(AuditLogger::class)->forEntity('order', '22222222-2222-4222-8222-222222222222', pageSize: 2);

        expect($page->items())->toHaveCount(2)->and($page->total())->toBe(3);
    });
});

describe('securityEvents scope (spec 04 view replacement)', function () {
    it('selects exactly the security actions', function () {
        foreach (['auth_failure', 'rate_limit_rejected', 'csrf_failure', 'permission_denied', 'status_change'] as $action) {
            app(AuditLogger::class)->append(['entity_type' => 'system', 'action' => $action, 'actor_type' => 'SYSTEM']);
        }

        expect(AuditLog::query()->securityEvents()->pluck('action')->sort()->values()->all())
            ->toBe(['auth_failure', 'csrf_failure', 'permission_denied', 'rate_limit_rejected']);
    });
});
