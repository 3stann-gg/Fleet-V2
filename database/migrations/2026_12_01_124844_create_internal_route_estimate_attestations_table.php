<?php

use App\Services\InternalRouteAttestationSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $constraints = new InternalRouteAttestationSchema;
        if (! Schema::hasTable(InternalRouteAttestationSchema::TABLE)) {
            $usesInnoDB = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
            Schema::create(InternalRouteAttestationSchema::TABLE, function (Blueprint $table) use ($constraints, $usesInnoDB): void {
                if ($usesInnoDB) {
                    $table->engine('InnoDB');
                }
                $table->id();
                $table->foreignId('route_plan_id');
                $table->foreignId('reservation_id');
                $table->foreignId('route_estimate_provenance_id');
                $table->unsignedBigInteger('estimate_revision');
                $table->char('route_snapshot_hash', 64);
                $table->string('measurement_method', 40);
                $table->text('verification_notes');
                $table->boolean('same_campus_confirmed');
                $table->foreignId('attested_by_user_id')->nullable();
                $table->dateTime('attested_at_utc', 6);
                $table->timestamps(6);
                $constraints->addConstraints($table);
            });
        }

        $constraints->repair(DB::connection());
    }

    public function down(): void
    {
        if (Schema::hasTable(InternalRouteAttestationSchema::TABLE)) {
            throw new RuntimeException('Cannot remove retained internal route attestations.');
        }
    }
};
