<?php

use App\Models\Dispatch;
use App\Models\Driver;
use App\Models\Reservation;
use App\Models\TripLog;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    Notification::fake();
    config(['filesystems.uploaded_photos' => 'database', 'filesystems.private_trip_proofs' => 'local']);
});

function photoFixture(string $name = 'photo.png'): array
{
    $file = UploadedFile::fake()->image($name, 40, 40);

    return [$file, file_get_contents($file->getRealPath())];
}

function photoTestDriver(array $attributes = []): Driver
{
    return Driver::query()->create(array_merge([
        'first_name' => 'Photo',
        'last_name' => fake()->unique()->lastName(),
        'license_number' => fake()->unique()->bothify('PH-LIC-####'),
        'license_class' => 'Professional',
        'license_expiry' => now()->addYear()->toDateString(),
        'contact_number' => '09170000000',
        'status' => 'Available',
    ], $attributes));
}

/** @return array{driverUser: User, dispatch: Dispatch} */
function photoTestCompletedDispatch(): array
{
    $vehicle = Vehicle::query()->create([
        'plate_number' => fake()->unique()->bothify('PH-####'),
        'vehicle_type' => 'Service Vehicle',
        'vehicle_condition' => 'brand_new',
        'acquisition_date' => '2026-09-01',
        'department' => 'Logistics',
        'brand' => 'Photo',
        'model' => 'Proof',
        'capacity' => 4,
        'powertrain_type' => 'diesel',
        'fuel_type' => 'Diesel',
        'tank_capacity' => 100,
        'current_fuel' => 10,
        'current_odometer' => 1000,
        'status' => 'Available',
        'readiness_status' => 'ready',
    ]);
    $driverUser = User::factory()->create(['role' => 'driver']);
    $driver = photoTestDriver(['user_id' => $driverUser->id]);
    $reservation = Reservation::query()->create([
        'reservation_number' => fake()->unique()->bothify('PH-RSV-####'),
        'patient_name' => 'Photo Patient',
        'request_type' => 'Patient Transport',
        'department' => 'Radiology',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'pickup_location' => 'Ward A',
        'destination' => 'Clinic',
        'schedule_date' => now()->toDateString(),
        'schedule_time' => '07:00:00',
        'priority' => 'Normal',
        'status' => 'Completed',
    ]);
    $dispatch = Dispatch::query()->create([
        'dispatch_number' => fake()->unique()->bothify('PH-DSP-####'),
        'reservation_id' => $reservation->id,
        'dispatch_date' => now()->toDateString(),
        'departure_time' => '07:00:00',
        'trip_status' => 'Completed',
        'completed_at' => now()->subHour(),
    ]);

    return ['driverUser' => $driverUser, 'dispatch' => $dispatch];
}

it('stores a new driver photo in the database and serves it only to users allowed to see the driver', function () {
    [$photo, $bytes] = photoFixture('driver.png');
    $manager = User::factory()->create(['role' => 'fleet_manager']);

    $this->actingAs($manager)->post(route('drivers.store'), [
        'first_name' => 'Dana',
        'last_name' => 'Photo',
        'license_number' => 'PH-LIC-NEW1',
        'license_class' => 'Professional',
        'license_expiry' => now()->addYear()->toDateString(),
        'contact_number' => '09170000001',
        'email' => 'dana.photo@example.test',
        'status' => 'Available',
        'photo' => $photo,
    ], ['Accept' => 'application/json'])->assertCreated();

    $driver = Driver::query()->where('license_number', 'PH-LIC-NEW1')->firstOrFail();
    $photoUrl = route('drivers.photo', $driver);

    expect($driver->photo)->toStartWith('db:drivers/')
        ->and(DB::table('private_trip_proofs')->where('path', $driver->photo)->exists())->toBeTrue()
        ->and(Storage::disk('public')->allFiles())->toBe([]);

    $this->getJson(route('drivers'))->assertOk()->assertJsonPath('0.photo_url', $photoUrl);

    $response = $this->get($photoUrl)->assertOk()->assertHeader('Content-Type', 'image/png');
    expect($response->streamedContent())->toBe($bytes)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');

    $this->actingAs(User::factory()->create(['role' => 'dispatcher']))->get($photoUrl)->assertOk();
    $this->actingAs(User::factory()->create(['role' => 'it_admin']))->get($photoUrl)->assertOk();
    $this->actingAs($driver->user)->get($photoUrl)->assertOk();

    $otherDriverUser = User::factory()->create(['role' => 'driver']);
    photoTestDriver(['user_id' => $otherDriverUser->id]);
    $this->actingAs($otherDriverUser)->get($photoUrl)->assertForbidden();
    $this->actingAs(User::factory()->create(['role' => 'maintenance']))->get($photoUrl)->assertForbidden();
    $this->actingAs(User::factory()->create(['role' => 'department_head', 'department' => 'Radiology']))->get($photoUrl)->assertForbidden();

    auth()->logout();
    $this->get($photoUrl)->assertRedirect(route('login'));
});

it('replaces a driver photo and removes the superseded stored image', function () {
    [$first] = photoFixture('first.png');
    [$second, $secondBytes] = photoFixture('second.jpg');
    $manager = User::factory()->create(['role' => 'fleet_manager']);
    $driver = photoTestDriver();
    $payload = fn (UploadedFile $photo): array => [
        '_method' => 'PUT',
        'first_name' => $driver->first_name,
        'last_name' => $driver->last_name,
        'license_number' => $driver->license_number,
        'license_class' => $driver->license_class,
        'license_expiry' => now()->addYear()->toDateString(),
        'contact_number' => $driver->contact_number,
        'email' => 'replace.photo@example.test',
        'status' => 'Available',
        'photo' => $photo,
    ];

    $this->actingAs($manager)->post(route('drivers.update', $driver), $payload($first), ['Accept' => 'application/json'])->assertSuccessful();
    $firstReference = $driver->fresh()->photo;

    $this->post(route('drivers.update', $driver), $payload($second), ['Accept' => 'application/json'])->assertSuccessful();
    $secondReference = $driver->fresh()->photo;

    expect($firstReference)->toStartWith('db:drivers/')
        ->and($secondReference)->toStartWith('db:drivers/')->not->toBe($firstReference)
        ->and(DB::table('private_trip_proofs')->where('path', $firstReference)->exists())->toBeFalse()
        ->and($this->get(route('drivers.photo', $driver))->assertOk()->streamedContent())->toBe($secondBytes);
});

it('stores a profile photo in the database and serves it only to its owner', function () {
    [$photo, $bytes] = photoFixture('avatar.png');
    $owner = User::factory()->create(['role' => 'dispatcher', 'first_name' => 'Avery', 'last_name' => 'Owner']);

    $this->actingAs($owner)->patch(route('profile.update'), [
        'first_name' => 'Avery',
        'last_name' => 'Owner',
        'name' => 'Avery Owner',
        'profile_photo' => $photo,
    ])->assertSessionHasNoErrors()->assertRedirect(route('profile.edit'));

    $reference = $owner->fresh()->profile_photo;
    expect($reference)->toStartWith('db:profile-photos/')
        ->and(Storage::disk('public')->allFiles())->toBe([]);

    $this->get(route('profile.edit'))->assertOk()->assertSee(route('profile.photo'), false);
    expect($this->get(route('profile.photo'))->assertOk()->streamedContent())->toBe($bytes);

    foreach (['it_admin', 'fleet_manager', 'driver'] as $role) {
        $this->actingAs(User::factory()->create(['role' => $role]))->get(route('profile.photo'))->assertNotFound();
    }

    $this->actingAs($owner)->patch(route('profile.update'), [
        'first_name' => 'Avery',
        'last_name' => 'Owner',
        'name' => 'Avery Owner',
        'remove_profile_photo' => '1',
    ])->assertSessionHasNoErrors();

    expect($owner->fresh()->profile_photo)->toBeNull()
        ->and(DB::table('private_trip_proofs')->where('path', $reference)->exists())->toBeFalse();
    $this->get(route('profile.photo'))->assertNotFound();

    auth()->logout();
    $this->get(route('profile.photo'))->assertRedirect(route('login'));
});

it('stores ordinary trip-log proofs in the database and serves them under dispatch authorization', function () {
    ['driverUser' => $driverUser, 'dispatch' => $dispatch] = photoTestCompletedDispatch();
    [$logbook, $logbookBytes] = photoFixture('logbook.png');
    [$arrival] = photoFixture('arrival.png');

    $this->actingAs($driverUser)->post(route('trip-logs.store', $dispatch), [
        'start_odometer' => 1000,
        'end_odometer' => 1040,
        'distance' => 40,
        'fuel_used' => 2,
        'logbook_photo' => $logbook,
        'arrival_proof_photo' => $arrival,
    ], ['Accept' => 'application/json'])->assertCreated();

    $tripLog = TripLog::query()->where('dispatch_id', $dispatch->id)->firstOrFail();
    $proofUrl = route('trip-logs.proof', [$tripLog, 'logbook']);

    expect($tripLog->logbook_photo)->toStartWith('db:trip-logs/logbook/')
        ->and($tripLog->arrival_proof_photo)->toStartWith('db:trip-logs/arrival/')
        ->and($tripLog->delivery_proof_photo)->toBeNull()
        ->and(Storage::disk('public')->allFiles())->toBe([]);

    expect($this->get($proofUrl)->assertOk()->assertHeader('Content-Type', 'image/png')->streamedContent())->toBe($logbookBytes);
    $this->get(route('trip-logs.proof', [$tripLog, 'delivery']))->assertNotFound();

    $dispatcher = User::factory()->create(['role' => 'dispatcher']);
    $this->actingAs($dispatcher)->getJson(route('trip-logs.show', $tripLog))->assertOk()
        ->assertJsonPath('trip_log.proof_urls.logbook_photo', $proofUrl)
        ->assertJsonPath('trip_log.proof_urls.arrival_proof_photo', route('trip-logs.proof', [$tripLog, 'arrival']));
    $this->get($proofUrl)->assertOk();
    $this->actingAs(User::factory()->create(['role' => 'department_head', 'department' => 'Radiology']))->get($proofUrl)->assertOk();

    $otherDriverUser = User::factory()->create(['role' => 'driver']);
    photoTestDriver(['user_id' => $otherDriverUser->id]);
    $this->actingAs($otherDriverUser)->get($proofUrl)->assertForbidden();
    $this->actingAs(User::factory()->create(['role' => 'department_head', 'department' => 'Cardiology']))->get($proofUrl)->assertForbidden();
    $this->actingAs(User::factory()->create(['role' => 'maintenance']))->get($proofUrl)->assertForbidden();
});

it('keeps public-disk storage working for local development and serves it through the same authorized routes', function () {
    config(['filesystems.uploaded_photos' => 'public']);
    [$photo, $bytes] = photoFixture('local.png');
    $owner = User::factory()->create(['role' => 'dispatcher', 'first_name' => 'Local', 'last_name' => 'Dev']);

    $this->actingAs($owner)->patch(route('profile.update'), [
        'first_name' => 'Local',
        'last_name' => 'Dev',
        'name' => 'Local Dev',
        'profile_photo' => $photo,
    ])->assertSessionHasNoErrors();

    $path = $owner->fresh()->profile_photo;
    expect($path)->toStartWith('profile-photos/')
        ->and(Storage::disk('public')->exists($path))->toBeTrue()
        ->and(DB::table('private_trip_proofs')->count())->toBe(0)
        ->and($this->get(route('profile.photo'))->assertOk()->streamedContent())->toBe($bytes);

    $driverPhoto = UploadedFile::fake()->image('driver.png')->store('drivers', 'public');
    $driver = photoTestDriver(['photo' => $driverPhoto]);
    $this->actingAs(User::factory()->create(['role' => 'fleet_manager']))->get(route('drivers.photo', $driver))->assertOk();
    $this->actingAs(User::factory()->create(['role' => 'maintenance']))->get(route('drivers.photo', $driver))->assertForbidden();
});

it('returns not found for missing or unrecognised stored photo paths', function () {
    $manager = User::factory()->create(['role' => 'fleet_manager']);

    $this->actingAs($manager)->get(route('drivers.photo', photoTestDriver()))->assertNotFound();
    $this->get(route('drivers.photo', photoTestDriver(['photo' => '../.env'])))->assertNotFound();
    $this->get(route('drivers.photo', photoTestDriver(['photo' => 'db:drivers/missing.png'])))->assertNotFound();
    $this->get(route('drivers.photo', photoTestDriver(['photo' => 'drivers/legacy-missing.jpg'])))->assertNotFound();
});
