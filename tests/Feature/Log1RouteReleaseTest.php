<?php

use App\Models\Reservation;
use App\Services\AuditLogService;
use App\Services\InternalRouteAttestationSchema;
use App\Support\Log1ReservationIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

function releaseReservation(string $number, ?int $shipmentId = null): Reservation
{
    return Reservation::create([
        'reservation_number' => $number,
        'request_type' => 'medical_supply_delivery',
        'status' => 'Approved',
        'priority' => 'urgent',
        'pickup_location' => 'Synthetic Warehouse',
        'destination' => 'Synthetic Address',
        'schedule_date' => '2026-12-06',
        'schedule_time' => '10:00:00',
        'shipment_id' => $shipmentId,
    ]);
}

function releaseLink(Reservation $reservation): void
{
    DB::table('log1_delivery_reservations')->insert([
        'source' => 'log1-staging',
        'delivery_id' => 'MR-SYNTHETIC-RELEASE',
        'reservation_id' => $reservation->id,
        'intent_digest' => str_repeat('a', 64),
    ]);
}

it('resumes attestation constraint installation when the table already exists', function () {
    Schema::table('internal_route_estimate_attestations', fn ($table) => $table->dropUnique('ir_att_route_rev_uq'));

    $schema = new InternalRouteAttestationSchema;
    expect($schema->installed(DB::connection()))->toBeFalse();

    $migration = require database_path('migrations/2026_12_01_124844_create_internal_route_estimate_attestations_table.php');
    $migration->up();
    $migration->up();

    expect(Schema::hasIndex('internal_route_estimate_attestations', ['route_plan_id', 'estimate_revision'], 'unique'))->toBeTrue()
        ->and(Schema::getForeignKeys('internal_route_estimate_attestations'))->toHaveCount(4)
        ->and($schema->installed(DB::connection()))->toBeTrue();
});

it('rejects incomplete and ambiguous historical bookings until they are reconciled', function () {
    $known = releaseReservation('SYN-KNOWN');
    AuditLogService::log('Reservation Management', 'Created', "Created LOG 1 reservation {$known->reservation_number}.", $known);
    $unknown = releaseReservation('SYN-UNKNOWN');
    releaseReservation('SYN-LEGACY', 1001);

    $this->artisan('log1:routes-preflight', ['--writers-drained' => true])
        ->expectsOutputToContain('missing_link')
        ->expectsOutputToContain('unclassified_supply')
        ->assertFailed();
    expect($known->refresh()->log1_delivery_identity)->toBeNull()
        ->and($unknown->refresh()->log1_delivery_identity)->toBeNull();
});

it('requires an explicit drain and only reconciles an identity from a persisted link', function () {
    $late = releaseReservation('SYN-LATE-WRITER');
    releaseLink($late);

    $this->artisan('log1:routes-preflight')->assertFailed();
    $this->artisan('log1:routes-preflight', ['--writers-drained' => true])
        ->expectsOutputToContain('missing_identity')->assertFailed();
    expect($late->refresh()->log1_delivery_identity)->toBeNull();

    $this->artisan('log1:routes-preflight', ['--writers-drained' => true, '--reconcile' => true])->assertSuccessful();
    expect($late->refresh()->log1_delivery_identity)->toBe(Log1ReservationIdentity::digest('log1-staging', 'MR-SYNTHETIC-RELEASE'));
    $this->artisan('log1:routes-preflight', ['--writers-drained' => true])->assertSuccessful();
});

it('reports mismatched identities and unclaimed links without rewriting them', function () {
    $linked = releaseReservation('SYN-MISMATCHED');
    releaseLink($linked);
    $original = str_repeat('b', 64);
    $linked->forceFill(['log1_delivery_identity' => $original])->save();
    DB::table('log1_delivery_reservations')->insert([
        'source' => 'log1-staging',
        'delivery_id' => 'MR-SYNTHETIC-UNCLAIMED',
        'reservation_id' => null,
        'intent_digest' => str_repeat('a', 64),
    ]);

    $this->artisan('log1:routes-preflight', ['--writers-drained' => true, '--reconcile' => true])
        ->expectsOutputToContain('mismatched_identity')
        ->expectsOutputToContain('unclaimed_link')
        ->assertFailed();
    expect($linked->refresh()->log1_delivery_identity)->toBe($original);
    $this->assertDatabaseCount('log1_delivery_reservations', 2);
});

it('rejects a preflight when booking is enabled or either migration is unrecorded', function () {
    config(['services.log1.delivery_booking_enabled' => true]);
    $this->artisan('log1:routes-preflight', ['--writers-drained' => true])
        ->expectsOutputToContain('Disable LOG1_DELIVERY_BOOKING_ENABLED')
        ->assertFailed();

    config(['services.log1.delivery_booking_enabled' => false]);
    DB::table('migrations')->where('migration', '2026_12_01_141130_add_log1_delivery_identity_to_reservations_table')->delete();
    $this->artisan('log1:routes-preflight', ['--writers-drained' => true])
        ->expectsOutputToContain('Both LOG 1 route migrations must be recorded')
        ->assertFailed();
});
