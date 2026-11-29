<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Spec 12 / spec 23 §4.4: a status column can only change inside
 * OrderStateMachine. These BEFORE UPDATE triggers reject any UPDATE that
 * changes order_status / payment_status (orders) or shipment_status
 * (shipments) unless the connection set @frabrilike_transition_ctx = 1, which
 * the state machine does inside its transaction and clears in a finally block
 * (a MySQL user variable lives for the whole connection, not the transaction).
 *
 * Numbered after the courier tables because shipments must exist. The orders
 * trigger checks only the two status columns orders has (spec 12's sample SQL
 * also names shipment_status, which lives on shipments, not orders).
 *
 * Hosting fallback (H-3, owner decision 2026-11-29): a shared host may refuse
 * CREATE TRIGGER (no SUPER while binary logging is on). The migration then logs
 * a critical warning and continues; the application-level guard from spec 12
 * (model updating hooks + architecture test, Step 15) is the only protection.
 */
return new class extends Migration
{
    /** MySQL errors that mean "this account may not create triggers". */
    private const REFUSED = [1419, 1227, 1142];

    public function up(): void
    {
        $this->createGuard('orders_status_write_guard', 'orders',
            'NOT (NEW.order_status <=> OLD.order_status) OR NOT (NEW.payment_status <=> OLD.payment_status)');
        $this->createGuard('shipments_status_write_guard', 'shipments',
            'NOT (NEW.shipment_status <=> OLD.shipment_status)');
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS shipments_status_write_guard');
        DB::unprepared('DROP TRIGGER IF EXISTS orders_status_write_guard');
    }

    private function createGuard(string $name, string $table, string $statusChanged): void
    {
        try {
            DB::unprepared("CREATE TRIGGER {$name} BEFORE UPDATE ON {$table} FOR EACH ROW
                BEGIN
                    IF ({$statusChanged}) AND COALESCE(@frabrilike_transition_ctx, 0) <> 1 THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'status columns may only be written by the transition service';
                    END IF;
                END");
        } catch (QueryException $e) {
            if (! in_array($e->errorInfo[1] ?? null, self::REFUSED, true)) {
                throw $e;
            }

            Log::critical("Status-write guard trigger {$name} was NOT created: the database user may not create triggers (spec 23 H-3). Only the application-level guard protects {$table} status columns.", [
                'mysql_error' => $e->errorInfo[1],
            ]);
        }
    }
};
