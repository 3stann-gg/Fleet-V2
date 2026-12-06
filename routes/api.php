<?php

use App\Http\Controllers\Api\IntegrationTransportStatusController;
use App\Http\Controllers\Clinical1\DispatchRequestController;
use App\Http\Middleware\AuthenticateLog1IntegrationKey;
use App\Http\Middleware\Clinical1\AuthenticateInboundRequest;
use App\Services\FinanceExpenseEvidenceDelivery;
use Illuminate\Support\Facades\Route;

Route::get('v1/integrations/finance/evidence/{opaqueId}', [FinanceExpenseEvidenceDelivery::class, 'download'])
    ->whereUuid('opaqueId')->name('integrations.finance.evidence');

Route::get('v1/integrations/shipments/{shipmentId}/transport-status', IntegrationTransportStatusController::class)
    ->middleware(AuthenticateLog1IntegrationKey::class.':transport:read')
    ->name('integrations.log1.transport-status');

Route::get('v1/integrations/deliveries/{deliveryId}/transport-status', [IntegrationTransportStatusController::class, 'delivery'])
    ->middleware(AuthenticateLog1IntegrationKey::class.':transport:read')
    ->name('integrations.log1.delivery-transport-status');

Route::get('v1/integrations/supplier-pickups/{asn}/transport-status', [IntegrationTransportStatusController::class, 'supplierPickup'])
    ->middleware(AuthenticateLog1IntegrationKey::class.':supplier-pickups:read,log2')
    ->name('integrations.log2.supplier-pickup-transport-status');

Route::prefix('v1/integrations/clinical1/dispatch-requests')
    ->middleware(AuthenticateInboundRequest::class)
    ->name('integrations.clinical1.')
    ->group(function () {
        Route::post('/', [DispatchRequestController::class, 'store'])->name('store');
        Route::post('/{externalId}/cancel', [DispatchRequestController::class, 'cancel'])
            ->whereUuid('externalId')
            ->name('cancel');
    });
