<?php

use App\Http\Controllers\Api\IntegrationTransportStatusController;
use App\Http\Middleware\AuthenticateLog1IntegrationKey;
use Illuminate\Support\Facades\Route;

Route::get('v1/integrations/shipments/{shipmentId}/transport-status', IntegrationTransportStatusController::class)
    ->middleware(AuthenticateLog1IntegrationKey::class.':transport:read')
    ->name('integrations.log1.transport-status');

Route::get('v1/integrations/deliveries/{deliveryId}/transport-status', [IntegrationTransportStatusController::class, 'delivery'])
    ->middleware(AuthenticateLog1IntegrationKey::class.':transport:read')
    ->name('integrations.log1.delivery-transport-status');

Route::get('v1/integrations/supplier-pickups/{asn}/transport-status', [IntegrationTransportStatusController::class, 'supplierPickup'])
    ->middleware(AuthenticateLog1IntegrationKey::class.':supplier-pickups:read,log2')
    ->name('integrations.log2.supplier-pickup-transport-status');
