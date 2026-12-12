@extends('layouts.app')

@section('title', 'Fleet Dashboard | HIMS Fleet')

@section('content')

        <section class="page-wrapper dashboard-workspace">
          <div class="dashboard dashboard-page dashboard-v1">
            <!-- Executive header -->
            <header class="dashboard-header">
              <div class="dashboard-header-main">
                <p class="dashboard-kicker">Hospital Operations</p>
                <h1>Fleet Dashboard</h1>
                <p class="dashboard-lead">
                  Current overview of vehicle availability, active dispatches, and
                  maintenance across your hospital fleet.
                </p>
              </div>
              <div class="dashboard-header-aside">
                <p class="dashboard-date" id="dashboardDateLabel" hidden>
                  {{ now()->timezone(config('app.timezone'))->format('l, F j, Y') }}
                </p>
                <span class="dashboard-identity-label">Organization</span>
                <p class="dashboard-identity">{{ $dashboardOrganizationName ?? 'Hospital operations' }}</p>
                <p class="dashboard-identity-unit">{{ $dashboardFleetUnitName ?? 'Fleet & Transportation' }}</p>
              </div>
            </header>

            <!-- Overview banner -->
            <section class="dashboard-banner dashboard-overview-banner" aria-label="Hospital fleet overview">
              <div class="dashboard-welcome">
                <p class="dashboard-welcome-eyebrow">Today's operational snapshot</p>
                <h2>Smarter fleet decisions, better patient support.</h2>
                <p>Monitor readiness, coordinate transport, and keep hospital operations moving.</p>
              </div>
              <div class="dashboard-banner-item">
                <span class="dashboard-banner-label">Organization</span>
                <strong>{{ $dashboardOrganizationName ?? 'Not configured' }}</strong>
              </div>
              <div class="dashboard-banner-item">
                <span class="dashboard-banner-label">Unit</span>
                <strong>{{ $dashboardFleetUnitName ?? 'Fleet & Transportation' }}</strong>
              </div>
              <div class="dashboard-banner-item">
                <span class="dashboard-banner-label">Shift focus</span>
                <strong>Operations monitoring</strong>
              </div>
              <div class="dashboard-banner-item">
                <span class="dashboard-banner-label">Workspace</span>
                <strong class="dashboard-banner-status">Fleet overview</strong>
              </div>
            </section>

            <!-- Primary indicators -->
            <section class="dashboard-section" aria-labelledby="kpiSectionTitle">
              <div class="dashboard-section-header">
                <div>
                  <h2 id="kpiSectionTitle" class="dashboard-section-title">
                    Primary indicators
                  </h2>
                  <p class="dashboard-section-desc">
                    Current fleet capacity and workload at a glance.
                  </p>
                </div>
              </div>

              <div class="stats-grid dashboard-kpi-grid">
                @if($dashboardPermissions['canOpenVehicles'] ?? false)
                    <a
                        href="{{ route('fleet') }}"
                        class="stat-card dashboard-kpi dashboard-kpi-link"
                    >
                @else
                    <article class="stat-card dashboard-kpi">
                @endif
                    <div class="stat-icon success" aria-hidden="true">
                        <i class="ph-fill ph-ambulance"></i>
                    </div>
                    <div class="stat-content">
                        <span class="kpi-label">Ready Vehicles</span>
                        <h2 class="kpi-value" id="dashboardReadyVehicles">
                            {{ number_format($readyVehicles) }}
                        </h2>
                        <div class="kpi-meta">
                            <span class="kpi-trend kpi-trend--steady">Assignment ready</span>
                            <span class="kpi-support">Ready for assignment</span>
                        </div>
                    </div>
                @if($dashboardPermissions['canOpenVehicles'] ?? false)
                    </a>
                @else
                    </article>
                @endif

               @if($dashboardPermissions['canOpenDispatch'] ?? false)
                    <a
                        href="{{ route('dispatch') }}"
                        class="stat-card dashboard-kpi dashboard-kpi-link"
                    >
                @else
                    <article class="stat-card dashboard-kpi">
                @endif
                    <div class="stat-icon info" aria-hidden="true">
                        <i class="ph-fill ph-truck"></i>
                    </div>
                    <div class="stat-content">
                        <span class="kpi-label">Active Dispatches</span>
                        <h2 class="kpi-value" id="dashboardActiveDispatches">
                            {{ number_format($activeDispatches) }}
                        </h2>
                        <div class="kpi-meta">
                            <span class="kpi-trend kpi-trend--up">In progress</span>
                            <span class="kpi-support">Trips currently running</span>
                        </div>
                    </div>
                @if($dashboardPermissions['canOpenDispatch'] ?? false)
                    </a>
                @else
                    </article>
                @endif

                @if($dashboardPermissions['canOpenDrivers'] ?? false)
                    <a
                        href="{{ route('driver') }}"
                        class="stat-card dashboard-kpi dashboard-kpi-link"
                    >
                @else
                    <article class="stat-card dashboard-kpi">
                @endif
                    <div class="stat-icon info" aria-hidden="true">
                        <i class="ph-fill ph-user"></i>
                    </div>
                    <div class="stat-content">
                        <span class="kpi-label">Drivers On Duty</span>
                        <h2 class="kpi-value" id="dashboardDriversOnDuty">
                            {{ number_format($driversOnDuty) }}
                        </h2>
                        <div class="kpi-meta">
                            <span class="kpi-trend kpi-trend--steady">On shift</span>
                            <span class="kpi-support">Active driver pool</span>
                        </div>
                    </div>
                @if($dashboardPermissions['canOpenDrivers'] ?? false)
                    </a>
                @else
                    </article>
                @endif

                @if($dashboardPermissions['canSeeDriverVehicleRatio'] ?? false)
                    <article class="stat-card dashboard-kpi">
                        <div class="stat-icon info" aria-hidden="true">
                            <i class="ph-fill ph-users-three"></i>
                        </div>
                        <div class="stat-content">
                            <span class="kpi-label">Driver / Vehicle Ratio</span>
                            <h2 class="kpi-value" id="dashboardDriverVehicleRatio">
                                {{ $driversPerVehicle === null ? 'N/A' : number_format($driversPerVehicle, 2) . ' : 1' }}
                            </h2>
                            <div class="kpi-meta">
                                <span class="kpi-trend kpi-trend--steady">
                                    Active Drivers:
                                    <span id="dashboardActiveDrivers">{{ number_format($activeDrivers) }}</span>
                                </span>
                                <span class="kpi-support">
                                    Active Vehicles:
                                    <span id="dashboardActiveVehicles">{{ number_format($activeVehicles) }}</span>
                                </span>
                            </div>
                        </div>
                    </article>
                @endif

                @if($dashboardPermissions['canOpenVehicles'] ?? false)
                    <a
                        href="{{ route('fleet') }}"
                        class="stat-card dashboard-kpi dashboard-kpi-link"
                    >
                @else
                    <article class="stat-card dashboard-kpi">
                @endif
                    <div class="stat-icon warning" aria-hidden="true">
                        <i class="ph-fill ph-warning-circle"></i>
                    </div>
                    <div class="stat-content">
                        <span class="kpi-label">
                            Vehicles Needing Attention
                        </span>
                        <h2 class="kpi-value" id="dashboardVehiclesNeedingAttention">
                            {{ number_format($vehiclesNeedingAttention) }}
                        </h2>
                        <div class="kpi-meta">
                            <span class="kpi-trend {{ $vehiclesNeedingAttention > 0 ? 'kpi-trend--warning' : 'kpi-trend--steady' }}">
                                {{ $vehiclesNeedingAttention > 0 ? 'Review' : 'Clear' }}
                            </span>
                            <span class="kpi-support">
                                Maintenance, charging, cleaning, or unavailable
                            </span>
                        </div>
                    </div>
                @if($dashboardPermissions['canOpenVehicles'] ?? false)
                    </a>
                @else
                    </article>
                @endif

                @if($dashboardPermissions['canOpenDispatch'] ?? false)
                    <a
                        href="{{ route('dispatch') }}"
                        class="stat-card dashboard-kpi dashboard-kpi-link"
                    >
                @else
                    <article class="stat-card dashboard-kpi">
                @endif
                    <div class="stat-icon danger" aria-hidden="true">
                        <i class="ph-fill ph-siren"></i>
                    </div>
                    <div class="stat-content">
                        <span class="kpi-label">Emergency Requests</span>
                        <h2 class="kpi-value" id="dashboardEmergencyRequests">
                            {{ number_format($emergencyRequests) }}
                        </h2>
                        <div class="kpi-meta">
                            <span class="kpi-trend {{ $emergencyRequests > 0 ? 'kpi-trend--danger' : 'kpi-trend--steady' }}">
                                {{ $emergencyRequests > 0 ? 'Priority' : 'None pending' }}
                            </span>
                            <span class="kpi-support">Active emergency-priority requests</span>
                        </div>
                    </div>
                @if($dashboardPermissions['canOpenDispatch'] ?? false)
                    </a>
                @else
                    </article>
                @endif
              </div>
            </section>

            <!-- Operational analytics -->
            <section class="dashboard-section" aria-labelledby="opsSectionTitle">
              <div class="dashboard-section-header">
                <div>
                  <h2 id="opsSectionTitle" class="dashboard-section-title">
                    Operational analytics
                  </h2>
                  <p class="dashboard-section-desc">
                    Weekly activity trend and today’s dispatch queue.
                  </p>
                </div>
              </div>

              <div class="dashboard-grid dashboard-analytics-grid">
                <div class="card dashboard-chart analytics-card">
                  <div class="card-header">
                    <div>
                      <h3>Fleet Activity</h3>
                      <p class="card-subtitle">Trip volume for the current week</p>
                    </div>
                    <span class="dashboard-chart-period" title="Monday to Sunday of the current week. Use Fleet analytics below for other periods.">
                      This week
                    </span>
                  </div>
                  @php
                      $hasWeeklyActivity = $weeklyActivity->contains(fn ($activity) => $activity['total'] > 0);
                  @endphp
                  <div class="dashboard-chart-shell" data-empty="{{ $hasWeeklyActivity ? 'false' : 'true' }}">
                  <div class="dashboard-chart-axis" aria-hidden="true">
                    <span data-dashboard-axis="max">{{ $weeklyActivityMax }}</span>
                      <span data-dashboard-axis="mid" @if($weeklyActivityMax <= 1) hidden @endif>{{ $weeklyActivityMax / 2 }}</span>
                    <span>0</span>
                  </div>
                  <div
                      class="chart-placeholder"
                      id="dashboardWeeklyChart"
                      role="img"
                      aria-label="{{ $hasWeeklyActivity ? 'Weekly fleet dispatch activity' : 'No fleet activity recorded for this period.' }}"
                  >
                      @if($hasWeeklyActivity)
                      @foreach ($weeklyActivity as $activity)

                          @php
                              $height = $activity['total'] > 0
                                  ? max(
                                      8,
                                      round(
                                          (
                                              $activity['total'] /
                                              $weeklyActivityMax
                                          ) * 100
                                      )
                                  )
                                  : 0;
                          @endphp
                          <div
                              class="bar"
                              style="--bar-h: {{ $height }}%"
                              title="{{ $activity['day'] }}: {{ $activity['total'] }} dispatches"
                              data-label="{{ $activity['day'] }}: {{ $activity['total'] }} dispatches"
                              tabindex="0"
                              role="img"
                              aria-label="{{ $activity['day'] }}: {{ $activity['total'] }} dispatches"
                          ><span class="dashboard-bar-value" aria-hidden="true">{{ $activity['total'] > 0 ? $activity['total'] : '' }}</span></div>
                      @endforeach
                      @else
                          <div class="dashboard-chart-empty">
                            <i class="ph ph-chart-bar" aria-hidden="true"></i>
                            <p>No fleet activity recorded for this period.</p>
                          </div>
                      @endif
                  </div>
                  </div>

                  <div class="chart-legend" id="dashboardWeeklyLegend" aria-hidden="true">
                      @foreach ($weeklyActivity as $activity)
                          <span>
                              {{ $activity['day'] }}
                          </span>
                      @endforeach
                  </div>
                </div>

                @if($dashboardPermissions['canSeeDispatchQueue'] ?? false)
                <div class="card dispatch-card analytics-card">
                  <div class="card-header">
                    <div>
                      <h3>Today’s Dispatch Queue</h3>
                      <p class="card-subtitle">Priority trips awaiting completion</p>
                    </div>
                    <span class="badge-green" id="dashboardActiveDispatchBadge">
                        {{ $activeDispatches }} Active
                    </span>
                  </div>
                  <div class="dispatch-list" id="dashboardDispatchList">
                      @forelse ($dispatchQueue as $dispatch)
                          @php
                              $reservation = $dispatch->reservation;
                              $vehicle = $reservation?->vehicle;
                              $driver = $reservation?->driver;
                              $statusClass = match ($dispatch->trip_status) {
                                  'Assigned' => 'status-chip--success',
                                  'En Route' => 'status-chip--warning',
                                  'Arrived' => 'status-chip--success',
                                  default => 'status-chip--warning',
                              };
                              $dotClass = match ($dispatch->trip_status) {
                                  'Assigned' => 'green',
                                  'En Route' => 'yellow',
                                  'Arrived' => 'green',
                                  default => 'yellow',
                              };
                              $title =
                                  $reservation?->request_type_label
                                  ?: $dispatch->dispatch_number;
                              $priorityClass = match ($reservation?->priority) {
                                  'emergency', 'Emergency' => 'status-chip--danger',
                                  'urgent', 'High' => 'status-chip--warning',
                                  'routine', 'Normal' => 'status-chip--info',
                                  default => 'status-chip--info',
                              };
                              $vehicleName =
                                  $vehicle?->display_label
                                  ?? 'No vehicle';
                              $driverName = trim(
                                  ($driver?->first_name ?? '') .
                                  ' ' .
                                  ($driver?->last_name ?? '')
                              );
                          @endphp
                          <div
                              class="dispatch-item"
                              data-dispatch-id="{{ $dispatch->id }}"
                          >
                              <div
                                  class="dispatch-dot {{ $dotClass }}"
                                  aria-hidden="true"
                              ></div>
                              <div class="dispatch-body">
                                  <div class="dispatch-row">
                                      <strong>
                                          {{ $title }}
                                      </strong>
                                      <span class="status-chip {{ $priorityClass }}">
                                          {{ $reservation?->priority_label ?? 'Not Specified' }}
                                      </span>
                                      <span
                                          class="status-chip {{ $statusClass }}"
                                      >
                                          {{ $dispatch->trip_status }}
                                      </span>
                                  </div>
                                  <small>
                                      {{ $vehicleName }}

                                      @if ($driverName !== '')
                                          · {{ $driverName }}
                                      @endif
                                  </small>
                              </div>
                          </div>
                      @empty
                          <div class="dashboard-empty-state">
                              No active dispatches scheduled today.
                          </div>
                      @endforelse
                  </div>
                </div>
                @endif
              </div>
            </section>

            <!-- Fleet analytics (Phase 6): role-scoped, period-filtered, loaded from dashboard.analytics -->
            <section
                class="dashboard-section dash-an"
                id="dashboardAnalytics"
                data-endpoint="{{ route('dashboard.analytics') }}"
                data-state="idle"
                aria-busy="false"
                aria-labelledby="dashboardAnalyticsTitle"
            >
              <div class="dashboard-section-header dash-an-header">
                <div>
                  <h2 id="dashboardAnalyticsTitle" class="dashboard-section-title">
                    Fleet analytics
                  </h2>
                  <p class="dashboard-section-desc">
                    Current status and recorded activity for the records you are allowed to see.
                    Period figures use Asia/Manila calendar dates, start and end dates included.
                  </p>
                </div>
                <form class="dash-an-controls" id="dashboardAnalyticsForm" onsubmit="return false;">
                  <label class="dash-an-control">
                    <span>Period</span>
                    <select id="dashboardAnalyticsPeriod" name="preset" class="form-select form-select-sm">
                      <option value="7d">Last 7 days</option>
                      <option value="30d" selected>Last 30 days</option>
                      <option value="90d">Last 90 days</option>
                      <option value="month">Current month</option>
                      <option value="custom">Custom range</option>
                    </select>
                  </label>
                  <div class="dash-an-custom" id="dashboardAnalyticsCustom" hidden>
                    <label class="dash-an-control">
                      <span>Start date</span>
                      <input type="date" id="dashboardAnalyticsStart" name="start_date" class="form-control form-control-sm" max="{{ now()->toDateString() }}">
                    </label>
                    <label class="dash-an-control">
                      <span>End date</span>
                      <input type="date" id="dashboardAnalyticsEnd" name="end_date" class="form-control form-control-sm" max="{{ now()->toDateString() }}">
                    </label>
                    <button type="button" class="btn btn-sm btn-primary" id="dashboardAnalyticsApply">Apply</button>
                  </div>
                </form>
              </div>

              <div class="dash-an-meta">
                <span id="dashboardAnalyticsPeriodLabel"></span>
                <span id="dashboardAnalyticsUpdated"></span>
                <span id="dashboardAnalyticsStatus" class="dash-an-status" role="status" aria-live="polite"></span>
                <button type="button" class="btn btn-sm btn-outline-secondary" id="dashboardAnalyticsRetry" hidden>Retry</button>
              </div>
              <noscript><p class="dash-an-empty">Fleet analytics need JavaScript to load.</p></noscript>

              <div class="card dash-an-section" id="dashboardAnalyticsCurrent" data-section="A" hidden></div>
              <div class="card dash-an-section" id="dashboardAnalyticsTrends" data-section="B" hidden></div>
              <div class="card dash-an-section" id="dashboardAnalyticsMaintenance" data-section="C" hidden></div>
              <div class="card dash-an-section" id="dashboardAnalyticsFuel" data-section="D" hidden></div>
            </section>

            <!-- Safety and compliance overview -->
            <section class="dashboard-banner dashboard-alert-grid" aria-label="Operational checklist alerts">
              <div class="dashboard-banner-item dashboard-alert-item {{ $failedPreTripChecks > 0 ? 'dashboard-alert-item--danger' : 'dashboard-alert-item--neutral' }}">
                <span class="dashboard-banner-label">Failed pre-trip checks</span>
                <strong id="dashboardFailedPreTripChecks">{{ $failedPreTripChecks }}</strong>
              </div>
              <div class="dashboard-banner-item dashboard-alert-item {{ $activeSanitationRecords > 0 ? 'dashboard-alert-item--info' : 'dashboard-alert-item--neutral' }}">
                <span class="dashboard-banner-label">Active sanitation</span>
                <strong id="dashboardActiveSanitationRecords">{{ $activeSanitationRecords }}</strong>
              </div>
              <div class="dashboard-banner-item dashboard-alert-item {{ $maintenanceRequiredPostTripChecks > 0 ? 'dashboard-alert-item--warning' : 'dashboard-alert-item--neutral' }}">
                <span class="dashboard-banner-label">Maintenance follow-up</span>
                <strong id="dashboardMaintenancePostTripChecks">{{ $maintenanceRequiredPostTripChecks }}</strong>
              </div>
            </section>

            <section class="dashboard-banner dashboard-alert-grid dashboard-alert-grid--five" aria-label="Compliance and operational health alerts">
              <div class="dashboard-banner-item dashboard-alert-item {{ $expiredComplianceItems > 0 ? 'dashboard-alert-item--danger' : 'dashboard-alert-item--neutral' }}">
                <span class="dashboard-banner-label">Expired compliance</span>
                <strong id="dashboardExpiredCompliance">{{ $expiredComplianceItems }}</strong>
              </div>
              <div class="dashboard-banner-item dashboard-alert-item {{ $expiringWithinThirtyDays > 0 ? 'dashboard-alert-item--warning' : 'dashboard-alert-item--neutral' }}">
                <span class="dashboard-banner-label">Expiring within 30 days</span>
                <strong id="dashboardExpiringCompliance">{{ $expiringWithinThirtyDays }}</strong>
              </div>
              <div class="dashboard-banner-item dashboard-alert-item {{ $maintenanceDueOrOverdue > 0 ? 'dashboard-alert-item--danger' : 'dashboard-alert-item--neutral' }}">
                <span class="dashboard-banner-label">Maintenance due / overdue</span>
                <strong id="dashboardMaintenanceDue">{{ $maintenanceDueOrOverdue }}</strong>
              </div>
              <div class="dashboard-banner-item dashboard-alert-item {{ $batteryHealthReviewNeeded > 0 ? 'dashboard-alert-item--warning' : 'dashboard-alert-item--neutral' }}">
                <span class="dashboard-banner-label">Battery health review</span>
                <strong id="dashboardBatteryHealthReview">{{ $batteryHealthReviewNeeded }}</strong>
              </div>
              <div class="dashboard-banner-item dashboard-alert-item {{ $vehiclesWithOperationalWarnings > 0 ? 'dashboard-alert-item--warning' : 'dashboard-alert-item--neutral' }}">
                <span class="dashboard-banner-label">Operational warnings</span>
                <strong id="dashboardOperationalWarnings">{{ $vehiclesWithOperationalWarnings }}</strong>
              </div>
            </section>


            <!-- Fleet status -->
            <section class="dashboard-section" aria-labelledby="statusSectionTitle">
              <div class="dashboard-section-header">
                <div>
                  <h2 id="statusSectionTitle" class="dashboard-section-title">
                    Fleet status
                  </h2>
                  <p class="dashboard-section-desc">
                    Vehicle readiness and maintenance alerts.
                  </p>
                </div>
              </div>
              <div class="dashboard-grid dashboard-status-grid">
                @if($dashboardPermissions['canSeeFleetStatus'] ?? false)
                <div class="card analytics-card">
                  <div class="card-header">
                    <div>
                      <h3>Vehicle Status</h3>
                      <p class="card-subtitle">Selected units currently monitored</p>
                    </div>
                    @if($dashboardPermissions['canOpenVehicles'] ?? false)
                        <a
                            href="{{ route('fleet') }}"
                            class="btn-filter"
                        >
                            View All
                        </a>
                    @endif
                  </div>
                  <div class="table-responsive">
                    <table class="fleet-table" aria-label="Fleet vehicle status overview">
                      <thead>
                        <tr>
                          <th scope="col">Vehicle</th>
                          <th scope="col">Driver</th>
                          <th scope="col">Status</th>
                          <th scope="col">Fuel</th>
                          <th scope="col"><span class="visually-hidden">Actions</span></th>
                        </tr>
                      </thead>
                      <tbody id="dashboardVehicleTableBody">
                        @forelse ($vehicles as $vehicle)
                            @php
                                $statusClass = match ($vehicle->status) {
                                    'Available' => 'available',
                                    'On Trip' => 'trip',
                                    'Maintenance' => 'maintenance',
                                    default => 'inactive',
                                };
                                $assignedDriver =
                                    $vehicle->drivers->first();
                                $driverName =
                                    $assignedDriver
                                        ? trim(
                                            ($assignedDriver->first_name ?? '')
                                            . ' '
                                            . ($assignedDriver->last_name ?? '')
                                        )
                                        : 'Unassigned';
                                $vehicleLabel = trim(
                                    ($vehicle->brand ?? '')
                                    . ' '
                                    . ($vehicle->model ?? '')
                                );
                                if ($vehicleLabel === '') {
                                    $vehicleLabel =
                                        $vehicle->vehicle_type
                                        ?? 'Vehicle';
                                }
                                $fuelPercent = null;
                                if (
                                    $vehicle->tank_capacity !== null &&
                                    (float) $vehicle->tank_capacity > 0 &&
                                    $vehicle->current_fuel !== null
                                ) {
                                    $fuelPercent = min(
                                        100,
                                        max(
                                            0,
                                            round(
                                                (
                                                    (float) $vehicle->current_fuel
                                                    / (float) $vehicle->tank_capacity
                                                ) * 100
                                            )
                                        )
                                    );
                                }
                            @endphp
                            <tr>
                                <td>
                                    <strong>
                                        {{ $vehicleLabel }}
                                    </strong>
                                    @if ($vehicle->vehicle_type)
                                        <small class="d-block">
                                            {{ $vehicle->vehicle_type }}
                                        </small>
                                    @endif
                                </td>
                                <td>
                                    {{ $driverName }}
                                </td>
                                <td>
                                    <span class="status {{ $statusClass }}">
                                        {{ $vehicle->status }}
                                    </span>
                                </td>
                                <td>
                                    {{ $fuelPercent !== null
                                        ? $fuelPercent . '%'
                                        : '—' }}
                                </td>
                                <td>
                                    @if($dashboardPermissions['canOpenVehicles'] ?? false)
                                        <a
                                            href="{{ route('fleet') }}"
                                            class="table-btn"
                                        >
                                            View
                                        </a>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr class="helper-row" data-helper-row="true">
                                <td colspan="5">
                                    No vehicle records found.
                                </td>
                            </tr>
                        @endforelse
                      </tbody>
                    </table>
                  </div>
                </div>
                @endif

                @if($dashboardPermissions['canSeeMaintenance'] ?? false)
                <div class="card analytics-card">
                  <div class="card-header">
                    <div>
                      <h3>Maintenance Alerts</h3>
                      <p class="card-subtitle">Service items requiring attention</p>
                    </div>
                  </div>
                 <div class="maintenance-list" id="dashboardMaintenanceList" role="region" aria-label="Maintenance alerts" tabindex="0">
                      @forelse ($maintenanceAlerts as $maintenance)
                          @php
                              $maintenanceDate = $maintenance->maintenance_date;
                              $daysUntilMaintenance = $maintenanceDate
                                  ? today()->diffInDays(
                                      $maintenanceDate,
                                      false
                                  )
                                  : null;
                              $isCriticalPriority = in_array(
                                  $maintenance->priority,
                                  ['Emergency', 'High'],
                                  true
                              );
                              $isPastOrToday =
                                  $maintenanceDate &&
                                  $maintenanceDate->lte(today());
                              $isDueSoon =
                                  $maintenanceDate &&
                                  $daysUntilMaintenance > 0 &&
                                  $daysUntilMaintenance <= 3;
                              if (
                                  $maintenance->status === 'In Progress' &&
                                  $isCriticalPriority
                              ) {
                                  $severity = 'critical';
                                  $severityLabel = 'Critical';
                                  $chipClass = 'status-chip--danger';
                                  $icon = 'ph-warning-circle';
                              } elseif (
                                  $maintenance->status === 'Scheduled' &&
                                  $isPastOrToday
                              ) {
                                  $severity = 'critical';
                                  $severityLabel = 'Critical';
                                  $chipClass = 'status-chip--danger';
                                  $icon = 'ph-warning-circle';
                              } elseif (
                                  $maintenance->status === 'Scheduled' &&
                                  $isDueSoon
                              ) {
                                  $severity = 'warning';
                                  $severityLabel = 'Due soon';
                                  $chipClass = 'status-chip--warning';
                                  $icon = 'ph-wrench';
                              } elseif (
                                  $maintenance->status === 'In Progress'
                              ) {
                                  $severity = 'warning';
                                  $severityLabel = 'In Progress';
                                  $chipClass = 'status-chip--warning';
                                  $icon = 'ph-wrench';
                              } else {
                                  $severity = 'success';
                                  $severityLabel = 'Scheduled';
                                  $chipClass = 'status-chip--success';
                                  $icon = 'ph-calendar-check';
                              }

                              $vehicle = $maintenance->vehicle;

                              $vehicleName =
                                  $maintenance->vehicle?->display_label
                                  ?? 'Vehicle';
                          @endphp
                          <div
                              class="maintenance-item {{ $severity }}"
                              data-maintenance-id="{{ $maintenance->id }}"
                          >
                              <div
                                  class="maintenance-icon"
                                  aria-hidden="true"
                              >
                                  <i class="ph-fill {{ $icon }}"></i>
                              </div>
                              <div class="maintenance-body">
                                  <div class="maintenance-heading">
                                      <strong>
                                          {{ $maintenance->maintenance_type }}
                                      </strong>
                                      <span
                                          class="status-chip {{ $chipClass }}"
                                      >
                                          {{ $severityLabel }}
                                      </span>
                                  </div>
                                  <small>
                                      {{ $vehicleName }}
                                      @if ($maintenanceDate)
                                          <span class="maintenance-date">· {{ $maintenanceDate->format('M d, Y') }}</span>
                                      @endif
                                  </small>
                              </div>
                          </div>
                      @empty
                          <div class="dashboard-empty-state">
                              No active maintenance alerts.
                          </div>
                      @endforelse
                  </div>
                </div>
                @endif
              </div>
            </section>
            

            <!-- Activity -->
            <section class="dashboard-section" aria-labelledby="activitySectionTitle">
              <div class="dashboard-section-header">
                <div>
                  <h2 id="activitySectionTitle" class="dashboard-section-title">
                    Coverage &amp; activity
                  </h2>
                  <p class="dashboard-section-desc">
                    Dispatch coverage, reported GPS positions, and recent system activity.
                  </p>
                </div>
              </div>

              <div class="dashboard-grid">
                <div class="card analytics-card">
                  <div class="card-header">
                    <div>
                      <h3>Fleet Operations Map</h3>
                      <p class="card-subtitle">
                          Hospital fleet operations coverage
                      </p>
                    </div>
                    <button type="button" class="btn-filter">Dispatches</button>
                  </div>
                  <div
                      id="fleetOperationsMap"
                      class="dashboard-leaflet-map"
                      role="region"
                      aria-label="Fleet Operations Map"
                  ></div>

                  <p class="settings-note dashboard-map-note">
                     The map shows active dispatch locations and live vehicle positions
                     reported by assigned drivers.
                  </p>
                </div>

                <div class="card analytics-card">
                  <div class="card-header">
                    <div>
                      <h3>Recent Activity</h3>
                      <p class="card-subtitle">Latest operational events</p>
                    </div>
                  </div>
                  <div class="activity-list" id="dashboardActivityList">
                  @forelse ($recentActivity as $activity)
                      @php
                          $icon = match (true) {
                              str_contains(
                                  strtolower($activity->title),
                                  'maintenance'
                              ) => 'ph-warning-circle',
                              str_contains(
                                  strtolower($activity->title),
                                  'dispatch'
                              ) => 'ph-truck',
                              str_contains(
                                  strtolower($activity->title),
                                  'fuel'
                              ) => 'ph-gas-pump',
                              str_contains(
                                  strtolower($activity->title),
                                  'driver'
                              ) => 'ph-user',
                              default => 'ph-check-circle',
                          };
                      @endphp
                      <div
                          class="activity-item"
                          @if ($activity->link)
                              data-href="{{ $activity->link }}"
                          @endif
                      >
                          <div
                              class="activity-icon primary"
                              aria-hidden="true"
                          >
                              <i class="ph-fill {{ $icon }}"></i>
                          </div>
                          <div class="activity-body">
                              <strong>
                                  {{ $activity->title }}
                              </strong>
                              <small>
                                  {{ $activity->created_at?->diffForHumans() ?? 'Recently' }}
                              </small>
                          </div>
                      </div>
                  @empty
                      <div class="dashboard-empty-state">
                          No recent activity.
                      </div>
                  @endforelse
                  </div>
                </div>
              </div>
            </section>
          </div>
        </section>

    <script>
        window.FLEET_RBAC = window.FLEET_RBAC || {};
        window.FLEET_RBAC.role =
            @json(auth()->user()?->role);
        window.FLEET_RBAC.dashboard =
            @json($dashboardPermissions ?? []);
        window.DASHBOARD_MAP_DISPATCHES =
            @json($dashboardMapDispatches ?? []);
    </script>

    <script src="{{ asset('assets/js/helpers/rbac.js') }}"></script>   

    @push('scripts')
    
    <script src="{{ asset('assets/js/core/pending-action.js') }}"></script>
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha384-cxOPjt7s7Iz04uaHJceBmS+qpjv2JkIHNVcuOrM+YHwZOmJGBXI00mdUXEq65HTH" crossorigin="anonymous"></script>
    <script src="{{ asset('assets/js/dashboard/dashboard.js') }}"></script>
    <script src="{{ asset('assets/js/dashboard/dashboard-analytics.js') }}"></script>

    @endpush
    
@endsection
