<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InternalRouteEstimateAttestation extends Model
{
    public const MEASUREMENT_METHODS = [
        'on_site_measurement',
        'approved_facility_record',
    ];

    protected $table = 'internal_route_estimate_attestations';

    /*
    |--------------------------------------------------------------------------
    | Mass Assignment Protection
    |--------------------------------------------------------------------------
    |
    | Attestation records must only be written through the dedicated
    | authorized service using explicitly verified, server-owned values.
    |
    */
    protected $guarded = ['*'];

    protected $hidden = ['route_snapshot_hash', 'verification_notes'];

    protected function casts(): array
    {
        return [
            'route_plan_id' => 'integer',
            'reservation_id' => 'integer',
            'route_estimate_provenance_id' => 'integer',
            'estimate_revision' => 'integer',
            'same_campus_confirmed' => 'boolean',
            'attested_by_user_id' => 'integer',
            'attested_at_utc' => 'immutable_datetime',
        ];
    }

    public function routePlan(): BelongsTo
    {
        return $this->belongsTo(
            RoutePlan::class,
            'route_plan_id'
        );
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(
            Reservation::class,
            'reservation_id'
        );
    }

    public function provenance(): BelongsTo
    {
        return $this->belongsTo(
            RouteEstimateProvenance::class,
            'route_estimate_provenance_id'
        );
    }

    public function attestedBy(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'attested_by_user_id'
        );
    }
}
