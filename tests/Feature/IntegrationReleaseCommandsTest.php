<?php

use App\Models\Dispatch;
use App\Models\Reservation;
use App\Models\TripLog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

it('generates a module-scoped key and stores only the matching digest in the entry', function (string $module, string $scope) {
    expect(Artisan::call('fleet:integration-key', ['module' => $module, 'key-id' => 'Synthetic-key', '--days' => 2]))->toBe(0);
    $output = Artisan::output();
    expect(preg_match('/Synthetic-key\.([A-Za-z0-9_-]{43})/', $output, $matches))->toBe(1);
    $lines = explode("\n", trim($output));
    $entry = json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR)['Synthetic-key'];
    expect($entry['digest'])->toBe(hash('sha256', $matches[1]))->and($entry['scopes'])->toBe([$scope])
        ->and($entry['revoked'])->toBeFalse()->and($entry['expires_at'])->toBeGreaterThan(now()->addDay()->timestamp);
})->with([['log1', 'transport:read'], ['log2', 'supplier-pickups:read']]);

it('validates retained proof without writes and copies it without removing legacy files', function () {
    Storage::fake('local');
    $reservation = Reservation::create(['reservation_number' => 'SYN-PROOFS', 'request_type' => 'supplier_pickup', 'status' => 'Completed',
        'pickup_location' => 'Synthetic Pickup', 'destination' => 'Synthetic Destination', 'priority' => 'routine',
        'schedule_date' => now()->toDateString(), 'schedule_time' => '09:00:00']);
    $dispatch = Dispatch::create(['dispatch_number' => 'SYN-PROOFS', 'reservation_id' => $reservation->id,
        'dispatch_date' => now()->toDateString(), 'departure_time' => '09:00:00', 'trip_status' => 'Completed']);
    $path = 'log2-trip-logs/delivery/synthetic.png';
    $log = TripLog::create(['dispatch_id' => $dispatch->id, 'start_odometer' => 1, 'end_odometer' => 2,
        'distance' => 1, 'fuel_used' => 1, 'delivery_proof_photo' => $path, 'submitted_at' => now()]);
    $this->artisan('fleet:import-private-trip-proofs', ['--apply' => true])->assertFailed();
    $this->assertDatabaseCount('private_trip_proofs', 0);
    expect($log->fresh()->delivery_proof_photo)->toBe($path);
    $bytes = UploadedFile::fake()->image('synthetic.png')->get();
    Storage::disk('local')->put($path, $bytes);
    $this->artisan('fleet:import-private-trip-proofs')->assertSuccessful();
    $this->assertDatabaseCount('private_trip_proofs', 0);
    $this->artisan('fleet:import-private-trip-proofs', ['--apply' => true])->assertSuccessful();
    $this->artisan('fleet:import-private-trip-proofs', ['--apply' => true])->assertSuccessful();
    $this->assertDatabaseCount('private_trip_proofs', 1)->assertDatabaseHas('private_trip_proofs', ['path' => 'db:'.$path, 'contents' => base64_encode($bytes)]);
    expect($log->fresh()->delivery_proof_photo)->toBe('db:'.$path);
    Storage::disk('local')->assertExists($path);
});
