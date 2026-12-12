@extends('layouts.app')

@section('title', 'Route Planning | HIMS Fleet')

@section('content')

        <section class="page-wrapper fleet-module-workspace" data-fleet-module="route-planning" data-fleet-phase="2">
          <div class="vehicle-page route-planning-page" id="routePlanningPage" data-planned-departure-enabled="{{ config('services.tomtom.planned_departure_enabled', false) === true ? 'true' : 'false' }}">
            <div class="page-header">
              <div>
                <h1>Route Planning</h1>
                <p>
                  Plan optimized transportation routes before dispatching
                  vehicles.
                </p>
              </div>
              @if($routePermissions['canCreate'] ?? false)
                  <button
                      type="button"
                      class="btn-primary"
                      id="newRouteBtn"
                  >
                      <i class="ph ph-plus" aria-hidden="true"></i>
                      Request Route
                  </button>
              @endif
            </div>

            <div class="stats-grid">
              <div class="stat-card">
                <div class="stat-icon"><i class="ph-fill ph-map-trifold" aria-hidden="true"></i></div>
                <div class="stat-content">
                  <h3 id="routeStatTotal">0</h3>
                  <p>Total Planned Routes</p>
                </div>
              </div>
              <div class="stat-card">
                <div class="stat-icon success"><i class="ph-fill ph-check-circle" aria-hidden="true"></i></div>
                <div class="stat-content">
                  <h3 id="routeStatReady">0</h3>
                  <p>Ready For Dispatch</p>
                </div>
              </div>
              <div class="stat-card">
                <div class="stat-icon warning"><i class="ph-fill ph-warning" aria-hidden="true"></i></div>
                <div class="stat-content">
                  <h3 id="routeStatHighPriority">0</h3>
                  <p>High Priority Routes</p>
                </div>
              </div>
              <div class="stat-card">
                <div class="stat-icon"><i class="ph-fill ph-path" aria-hidden="true"></i></div>
                <div class="stat-content">
                  <h3 id="routeStatAvgDistance">0.0 km</h3>
                  <p>Average Estimated Distance</p>
                </div>
              </div>
              <div class="stat-card">
                <div class="stat-icon"><i class="ph-fill ph-clock" aria-hidden="true"></i></div>
                <div class="stat-content">
                  <h3 id="routeStatAvgTime">0 min</h3>
                  <p>Average Estimated Time</p>
                </div>
              </div>
              <div class="stat-card">
                <div class="stat-icon"><i class="ph-fill ph-car" aria-hidden="true"></i></div>
                <div class="stat-content">
                  <h3 id="routeStatVehicles">0</h3>
                  <p>Assigned Vehicles</p>
                </div>
              </div>
            </div>

            <nav class="route-section-nav" aria-label="Route Planning sections">
              <button type="button" class="route-section-link is-active" data-route-section="routePlanningSection" aria-current="location">
                <i class="ph ph-list-checks" aria-hidden="true"></i>
                <span>Planning</span>
              </button>
              <button type="button" class="route-section-link" data-route-section="routeMapSection">
                <i class="ph ph-map-trifold" aria-hidden="true"></i>
                <span>Map</span>
              </button>
              <button type="button" class="route-section-link" data-route-section="routeOptimizationSection">
                <i class="ph ph-path" aria-hidden="true"></i>
                <span>Optimization</span>
              </button>
              <button type="button" class="route-section-link" data-route-section="routeHistorySection">
                <i class="ph ph-clock-counter-clockwise" aria-hidden="true"></i>
                <span>Route History</span>
              </button>
            </nav>

            <section id="routePlanningSection" class="card route-workflow-card" aria-labelledby="routeWorkflowHeading" tabindex="-1">
              <div class="route-workflow-header">
                <div>
                  <p class="route-workflow-eyebrow">Current workflow</p>
                  <h2 id="routeWorkflowHeading">Plan a route for dispatch</h2>
                  <p id="routeWorkflowIdentity">Select a route from history or request a new route.</p>
                </div>
                <span id="routeEmergencyIndicator" class="route-emergency-indicator" hidden>
                  <i class="ph-fill ph-warning-circle" aria-hidden="true"></i>
                  Emergency
                </span>
              </div>

              <div class="route-state-summary" aria-label="Selected route state">
                <div><span>Priority</span><strong id="routeWorkflowPriority">Not selected</strong></div>
                <div><span>Status</span><strong id="routeWorkflowStatus">Planning</strong></div>
                <div><span>Optimization</span><strong id="routeWorkflowOptimization">Not generated</strong></div>
              </div>

              <ol class="route-workflow-steps" id="routeWorkflowSteps" aria-label="Route workflow progress">
                <li class="route-workflow-step is-active" data-workflow-step="0" aria-current="step">
                  <span class="route-workflow-step-number">1</span>
                  <span><strong>Plan</strong><small>Route details</small></span>
                </li>
                <li class="route-workflow-step" data-workflow-step="1">
                  <span class="route-workflow-step-number">2</span>
                  <span><strong>Optimize</strong><small>Generate route</small></span>
                </li>
                <li class="route-workflow-step" data-workflow-step="2">
                  <span class="route-workflow-step-number">3</span>
                  <span><strong>Review</strong><small>Apply and save</small></span>
                </li>
                <li class="route-workflow-step" data-workflow-step="3">
                  <span class="route-workflow-step-number">4</span>
                  <span><strong>Ready for Dispatch</strong><small>Server confirmed</small></span>
                </li>
              </ol>
            </section>

            <section class="route-control-panel" aria-labelledby="routeFiltersHeading">
              <div class="route-control-heading">
                <div>
                  <h2 id="routeFiltersHeading">Route History Filters</h2>
                  <p>Narrow planned routes by assignment, priority, status, or departure date.</p>
                </div>
              </div>
            <div class="toolbar">
              <div class="toolbar-left">
                <div class="search-box">
                  <i class="ph ph-magnifying-glass" aria-hidden="true"></i>
                  <input
                    type="text"
                    id="routeSearch"
                    placeholder="Search route no., origin, destination, vehicle, driver…"
                    aria-label="Search routes"
                  />
                </div>
                <select class="filter-select" id="routePriorityFilter" aria-label="Filter by priority">
                  <option value="all">All Priorities</option>
                  <option value="scheduled">Scheduled</option>
                  <option value="routine">Routine</option>
                  <option value="urgent">Urgent</option>
                  <option value="emergency">Emergency</option>
                </select>
                <select class="filter-select" id="routeStatusFilter" aria-label="Filter by status">
                  <option value="all">All Statuses</option>
                  <option value="Draft">Draft</option>
                  <option value="Planned">Planned</option>
                  <option value="Ready For Dispatch">Ready For Dispatch</option>
                  <option value="Completed">Completed</option>
                  <option value="Archived">Archived</option>
                </select>
                <select class="filter-select" id="routeVehicleFilter" aria-label="Filter by vehicle">
                  <option value="all">All Vehicles</option>
                </select>
                <select class="filter-select" id="routeDriverFilter" aria-label="Filter by driver">
                  <option value="all">All Drivers</option>
                </select>
                <select class="filter-select" id="routeDepartmentFilter" aria-label="Filter by department">
                  <option value="all">All Departments</option>
                  <option value="Emergency">Emergency</option>
                  <option value="Outpatient">Outpatient</option>
                  <option value="Laboratory">Laboratory</option>
                  <option value="Facilities">Facilities</option>
                  <option value="Admin">Admin</option>
                  <option value="Logistics">Logistics</option>
                </select>
                <input type="date" class="filter-select" id="routeDateFilter" aria-label="Filter by departure date" />
                <label class="route-archived-toggle">
                  <input type="checkbox" id="routeShowArchived" />
                  Show Archived
                </label>
              </div>
              <div class="toolbar-right">
                <button type="button" class="btn-outline" id="refreshRoutes">
                  <i class="ph ph-arrows-clockwise" aria-hidden="true"></i>
                  Refresh
                </button>
              </div>
            </div>
            </section>

            @if($routePermissions['canCreate'] ?? false)
                <div
                    class="route-templates-bar"
                    aria-label="Route templates"
                >
                    <select
                        class="filter-select"
                        id="routeTemplateSelect"
                        aria-label="Route templates"
                    >
                        <option value="">
                            Route templates…
                        </option>
                    </select>
                    <button
                        type="button"
                        class="btn-outline"
                        id="applyRouteTemplate"
                        disabled
                    >
                        Apply Template
                    </button>
                    <button
                        type="button"
                        class="btn-outline"
                        id="saveRouteTemplate"
                    >
                        Save as Template
                    </button>
                    <button
                        type="button"
                        class="btn-outline"
                        id="renameRouteTemplate"
                        disabled
                    >
                        Rename
                    </button>
                    <button
                        type="button"
                        class="btn-outline"
                        id="deleteRouteTemplate"
                        disabled
                    >
                        Delete
                    </button>
                </div>
            @endif

            <div class="route-planning-layout">
              <div id="routeMapSection" class="card route-map-card" data-map-view="overview" tabindex="-1">
                  <div class="card-header route-map-header">
                    <div>
                        <h3>Route Map Preview</h3>
                        <p
                            class="card-subtitle"
                            id="routeMapState"
                        >
                            Hospital &amp; Fleet Overview
                        </p>
                    </div>

                    <div class="route-map-header-actions">
                        <button
                            type="button"
                            class="btn-outline"
                            id="openFullRouteMapBtn"
                            title="Open Full Map"
                        >
                            <i class="ph ph-arrows-out" aria-hidden="true"></i>
                            Full Map
                        </button>
                    </div>
                </div>
                  <div class="route-map-card-body">
                  <div
                      id="routeLeafletMap"
                      class="route-leaflet-map"
                      role="region"
                      aria-label="Route planning map preview"
                  ></div>
                  <div class="route-map-legend route-map-legend--overview" role="group" aria-label="Overview map markers">
                    <span><i class="route-map-legend-dot is-facility" aria-hidden="true"></i>Facility</span>
                    <span><i class="route-map-legend-dot is-vehicle" aria-hidden="true"></i>Vehicle location</span>
                    <span>Numbers count facilities at the same location.</span>
                  </div>
                  <div class="route-map-legend route-map-legend--selected" role="group" aria-label="Selected route map markers">
                    <span><i class="route-map-legend-dot is-origin" aria-hidden="true"></i>Origin</span>
                    <span><i class="route-map-legend-dot is-stop" aria-hidden="true"></i>Stop</span>
                    <span><i class="route-map-legend-dot is-destination" aria-hidden="true"></i>Destination</span>
                    <span><i class="route-map-legend-line" aria-hidden="true"></i>Route path</span>
                  </div>
                  <div class="route-map-meta">
                      <div>
                          Distance
                          <strong id="mapDistanceLabel">—</strong>
                      </div>
                      <div>
                          ETA
                          <strong id="mapEtaLabel">—</strong>
                      </div>
                      <div>
                          Status
                          <strong id="mapStatusLabel">—</strong>
                      </div>
                      <div>
                          Strategy
                          <strong id="mapStrategyLabel">—</strong>
                      </div>
                  </div>
                  <p class="route-map-note">
                      Route calculations use traffic-aware TomTom routing with
                      OpenStreetMap map visualization and OSRM fallback.
                  </p>
                  </div>
              </div>

              <div id="routeOptimizationSection" class="card route-opt-card" tabindex="-1">
                <div class="card-header">
                  <div>
                    <h3>Optimization Summary</h3>
                    <p class="card-subtitle">
                        Estimates and assessment for the selected route.
                    </p>
                  </div>
                  <span class="route-optimization-state" id="routeOptimizationStateLabel">Not generated</span>
                </div>
                <div class="route-opt-card-body">
                <ul class="route-opt-list">
                  <li><span>Estimated Distance</span><strong id="optSummaryDistance">—</strong></li>
                  <li><span>Estimated Travel Time</span><strong id="optSummaryTime">—</strong></li>
                  <li><span>Optimization Strategy</span><strong id="optSummaryStrategy">—</strong></li>
                  <li><span>Recommended Vehicle</span><strong id="optSummaryVehicle">—</strong></li>
                  <li><span>Recommended Driver</span><strong id="optSummaryDriver">—</strong></li>
                  <li><span>Route Assessment Score</span><strong id="optSummaryScore">—</strong></li>
                </ul>
                <p class="route-score-note">Application-defined score out of 100 based on traffic and routing availability, with waypoint metadata considered where available. It is not a percentage saved, AI confidence, or a guarantee of the best route.</p>
                </div>
              </div>
            </div>

            <!-- ==========================================
                Full Route Map / Driver Map
            ========================================== -->
            <div
                id="fullRouteMapOverlay"
                class="full-route-map-overlay"
                hidden
                aria-hidden="true"
            >
                <div class="full-route-map-container">
                    <!-- Full Map Header -->
                    <header class="full-route-map-header">
                        <div class="full-route-map-header-left">
                            <button
                                type="button"
                                class="full-map-back-btn"
                                id="backFromFullRouteMapBtn"
                                aria-label="Back to route planning"
                            >
                                <i class="ph ph-arrow-left" aria-hidden="true"></i>
                                <span>Back</span>
                            </button>

                            <div class="full-route-map-title">
                                <h2 id="fullRouteMapTitle">Route Map</h2>
                                <p id="fullRouteMapSubtitle">
                                    Live route tracking
                                </p>
                            </div>
                        </div>
                    </header>

                    <!-- Full Map -->
                    <main class="full-route-map-content">
                        <!-- Navigation Map -->
                        <div
                            id="fullRouteLeafletMap"
                            class="full-route-leaflet-map"
                            role="region"
                            aria-label="Full route navigation map"
                        ></div>
                        <!-- ==========================================
                            NEXT NAVIGATION INSTRUCTION
                        =========================================== -->
                        <section
                            class="full-map-navigation-card"
                            aria-label="Next navigation instruction"
                        >
                            <div class="full-map-navigation-icon">
                                <i
                                    class="ph ph-arrow-up-right"
                                    id="fullMapNextInstructionIcon"
                                    aria-hidden="true"
                                ></i>
                            </div>
                            <div class="full-map-navigation-content">
                                <span class="full-map-navigation-label">
                                    NEXT
                                </span>
                                <strong
                                    id="fullMapNextInstruction"
                                    class="full-map-next-instruction"
                                >
                                    Continue on route
                                </strong>
                                <span
                                    id="fullMapNextInstructionStreet"
                                    class="full-map-next-street"
                                ></span>
                            </div>
                            <strong
                                id="fullMapNextInstructionDistance"
                                class="full-map-next-distance"
                            >
                                —
                            </strong>
                        </section>
                        <!-- ==========================================
                            NAVIGATION MODE LABEL
                        =========================================== -->
                        <div
                            class="full-map-navigation-mode"
                            aria-live="polite"
                        >
                            <i class="ph-fill ph-navigation" aria-hidden="true"></i>
                            <span id="fullMapNavigationModeLabel">
                                Driver Navigation
                            </span>
                        </div>
                        <!-- ==========================================
                            RECENTER BUTTON
                        =========================================== -->
                        <button
                            type="button"
                            class="full-map-recenter-btn"
                            id="fullMapRecenterBtn"
                            aria-label="Recenter on vehicle"
                            title="Recenter on vehicle"
                        >
                            <i
                                class="ph ph-crosshair"
                                aria-hidden="true"
                            ></i>
                        </button>
                        <!-- ==========================================
                            BOTTOM NAVIGATION INFORMATION
                        =========================================== -->
                        <section
                            class="full-route-navigation-bottom"
                            aria-label="Route navigation information"
                        >   
                            <div id="fullMapGpsIndicator" class="full-map-gps-indicator is-no-signal">
                                <i id="fullMapGpsIndicatorIcon" class="ph ph-crosshair-slash" aria-hidden="true"></i>

                                <div class="full-map-gps-indicator-content">
                                    <span id="fullMapGpsIndicatorLabel">GPS</span>
                                    <span id="fullMapGpsIndicatorDetail">Waiting for location</span>
                                </div>
                            </div>
                            <div class="full-route-navigation-stats">
                                <div class="full-route-navigation-stat">
                                    <span>Remaining</span>
                                    <strong id="fullMapDistanceLabel">
                                        —
                                    </strong>
                                </div>
                                <div class="full-route-navigation-divider"></div>
                                <div class="full-route-navigation-stat">
                                    <span>ETA</span>
                                    <strong id="fullMapEtaLabel">
                                        —
                                    </strong>
                                </div>
                                <div class="full-route-navigation-divider"></div>
                                <div class="full-route-navigation-stat">
                                    <span>Status</span>
                                    <strong id="fullMapStatusLabel">
                                        —
                                    </strong>
                                </div>
                            </div>
                            <!-- Driver Controls -->
                            <div
                                class="full-route-driver-controls"
                                id="fullRouteDriverControls"
                                hidden
                            >
                                <button
                                    type="button"
                                    class="driver-route-status-btn"
                                    id="fullRouteStatusBtn"
                                    data-status="En Route"
                                >
                                    <i
                                        class="ph ph-navigation-arrow"
                                        aria-hidden="true"
                                    ></i>

                                    <span id="fullRouteStatusBtnText">
                                        En Route
                                    </span>
                                </button>
                                <button
                                    type="button"
                                    class="driver-return-hospital-btn"
                                    id="returnToHospitalBtn"
                                >
                                    <i
                                        class="ph ph-hospital"
                                        aria-hidden="true"
                                    ></i>
                                    <span>
                                        Return to Hospital
                                    </span>
                                </button>
                            </div>
                        </section>
                    </main>

                </div>
            </div>

            <div id="routeHistorySection" class="card route-history-card" tabindex="-1">
              <div class="card-header">
                <div>
                  <h3>Route History</h3>
                  <p class="card-subtitle">
                    Planned transportation routes ready for dispatch handoff.
                  </p>
                </div>
                <div class="card-actions">
                  <div class="export-dropdown">
                    <button
                      type="button"
                      class="btn-outline export-menu-toggle"
                      id="routeExportMenuToggle"
                      aria-haspopup="menu"
                      aria-expanded="false"
                      aria-controls="routeExportMenu"
                    >
                      <i class="ph ph-export" aria-hidden="true"></i>
                      Export
                      <i class="ph ph-caret-down export-menu-chevron" aria-hidden="true"></i>
                    </button>
                    <div
                      class="export-menu"
                      id="routeExportMenu"
                      role="menu"
                      hidden
                      aria-label="Export routes"
                    >
                      <button type="button" class="export-menu-item" role="menuitem" id="printRoutes">
                        <i class="ph ph-printer" aria-hidden="true"></i>
                        Print
                      </button>
                      <button type="button" class="export-menu-item" role="menuitem" id="exportRoutesPDF">
                        <i class="ph ph-file-pdf" aria-hidden="true"></i>
                        Export PDF
                      </button>
                      <button type="button" class="export-menu-item" role="menuitem" id="exportRoutesExcel">
                        <i class="ph ph-file-xls" aria-hidden="true"></i>
                        Export Excel
                      </button>
                    </div>
                  </div>
                </div>
              </div>

              <div id="routeEmptyState" class="route-empty-state" hidden>
                <i class="ph ph-map-trifold route-empty-state-icon" aria-hidden="true"></i>
                <h3>No routes planned yet.</h3>
                <p>Create your first transportation route.</p>
              </div>

              <div class="table-responsive" id="routeTableWrap">
                <table class="fleet-table" id="routeTable" aria-label="Planned route history">
                  <thead>
                    <tr>
                      <th class="sortable" data-sort="routeNumber">Route / Reservation</th>
                      <th>Origin</th>
                      <th>Destination</th>
                      <th class="sortable" data-sort="vehicle">Vehicle</th>
                      <th class="sortable" data-sort="driver">Driver</th>
                      <th class="sortable" data-sort="priority">Priority</th>
                      <th class="sortable numeric-cell" data-sort="estimatedDistance">Distance</th>
                      <th class="numeric-cell">Estimated Time</th>
                      <th class="sortable" data-sort="status">Status</th>
                      <th class="sortable" data-sort="departureDate">Departure</th>
                      <th>Created</th>
                      <th>Actions</th>
                    </tr>
                  </thead>
                  <tbody id="routeTableBody"></tbody>
                </table>
              </div>
            </div>

            <div class="table-footer">
              <div id="routePaginationInfo">
                Showing <strong>0–0</strong> of <strong>0</strong> routes
              </div>
              <div class="pagination" id="routePagination">
                <button type="button" aria-label="Previous page">
                  <i class="ph ph-caret-left" aria-hidden="true"></i>
                </button>

                <button type="button" aria-label="Next page">
                  <i class="ph ph-caret-right" aria-hidden="true"></i>
                </button>
              </div>
            </div>
          </div>
        </section>


    @if(
        ($routePermissions['canCreate'] ?? false) ||
        ($routePermissions['canUpdate'] ?? false)
    )
        <!-- New / Edit Route Modal -->
      <div id="routeFormModal" class="modal-overlay" role="dialog" aria-modal="true" aria-labelledby="routeFormModalTitle" aria-describedby="routeFormModalDescription">
        <div class="custom-modal">
          <div class="modal-header">
            <div>
              <h2 id="routeFormModalTitle">Request Route</h2>
              <p id="routeFormModalDescription">Plan a transportation route before dispatch.</p>
            </div>
            <button type="button" class="modal-close" id="closeRouteFormModal" aria-label="Close route form">
              <i class="ph ph-x" aria-hidden="true"></i>
            </button>
          </div>
          <form id="internalRouteEstimateForm"></form>
          <form id="routeForm" class="operational-modal-form">
            <div class="modal-body">
              <div class="route-modal-workflow" aria-label="Route form workflow">
                <div class="route-modal-workflow-header">
                  <span id="routeFormWorkflowMessage">Complete the route plan, then optimize it.</span>
                  <span id="routeFormEmergencyIndicator" class="route-emergency-indicator" hidden>
                    <i class="ph-fill ph-warning-circle" aria-hidden="true"></i>
                    Emergency
                  </span>
                </div>
                <ol class="route-workflow-steps route-workflow-steps--compact" id="routeFormWorkflowSteps">
                  <li class="route-workflow-step is-active" data-workflow-step="0" aria-current="step"><span class="route-workflow-step-number">1</span><strong>Plan</strong></li>
                  <li class="route-workflow-step" data-workflow-step="1"><span class="route-workflow-step-number">2</span><strong>Optimize</strong></li>
                  <li class="route-workflow-step" data-workflow-step="2"><span class="route-workflow-step-number">3</span><strong>Review</strong></li>
                  <li class="route-workflow-step" data-workflow-step="3"><span class="route-workflow-step-number">4</span><strong>Ready</strong></li>
                </ol>
              </div>
              <div class="form-grid">
                <div class="form-section-heading">
                  <h3>Route Information</h3>
                  <p>Reservation reference and operational priority.</p>
                </div>
                <div class="form-group">
                  <label for="routeNumber">Route Number</label>
                  <input type="text" id="routeNumber" readonly />
                </div>
                <div class="form-group">
                    <label for="routeReservation">Reservation Number *</label>
                    <select id="routeReservation" required>
                        <option value="">Select approved reservation</option>
                    </select>
                </div>
                <div class="form-group">
                  <label for="routePriority">Reservation Priority</label>
                  <div class="route-priority-readout">
                    <i class="ph-fill ph-flag" aria-hidden="true"></i>
                    <input type="text" id="routePriority" readonly aria-describedby="routePriorityHelp" />
                  </div>
                  <small id="routePriorityHelp" class="route-field-help">Inherited from the approved reservation and cannot be edited here.</small>
                </div>
                <div class="form-section-heading">
                  <h3>Origin, Destination &amp; Stops</h3>
                  <p>Define the planned journey and any intermediate stops.</p>
                </div>
                <div class="form-group">
                  <label for="routeOrigin">Origin *</label>
                  <input type="text" id="routeOrigin" placeholder="Pickup location" required />
                </div>
                <div class="form-group">
                  <label for="routeDestination">Destination *</label>
                  <input type="text" id="routeDestination" placeholder="Drop-off location" required />
                </div>
                <fieldset id="supplierRouteCoordinates" class="form-group full-width" hidden>
                  <legend>Confirm supplier route coordinates</legend>
                  <p>Verify both points on a map, then enter decimal latitude and longitude. Confirming clears the previous optimization.</p>
                  <div class="d-flex flex-wrap gap-2">
                    <label>Pickup latitude <input type="number" min="-90" max="90" step="any" data-coordinate="origin_latitude" /></label>
                    <label>Pickup longitude <input type="number" min="-180" max="180" step="any" data-coordinate="origin_longitude" /></label>
                    <label>Destination latitude <input type="number" min="-90" max="90" step="any" data-coordinate="destination_latitude" /></label>
                    <label>Destination longitude <input type="number" min="-180" max="180" step="any" data-coordinate="destination_longitude" /></label>
                  </div>
                  <button type="button" class="btn-outline" id="confirmSupplierRouteCoordinates">Confirm coordinates</button>
                  <p id="supplierRouteCoordinateFeedback" role="status"></p>
                </fieldset>
                <div class="form-group full-width">
                  <label>Stops</label>
                  <div id="routeStopsList"></div>
                  <button type="button" class="btn-outline" id="addRouteStopBtn">
                    <i class="ph ph-plus" aria-hidden="true"></i>
                    Add Stop
                  </button>
                </div>
                <div class="form-section-heading">
                  <h3>Vehicle &amp; Driver</h3>
                  <p>Review the resources assigned through the approved reservation.</p>
                </div>
                <div class="form-group">
                  <label for="routeVehicle">Vehicle *</label>
                  <select id="routeVehicle" disabled>
                      <option value="">Select reservation first</option>
                  </select>
                </div>
                <div class="form-group">
                  <label for="routeDriver">Driver *</label>
                  <select id="routeDriver" disabled>
                      <option value="">Select reservation first</option>
                  </select>
                </div>
                <div class="form-group">
                  <label for="routeDepartment">Department *</label>
                  <select id="routeDepartment" required></select>
                </div>
                <div class="form-section-heading">
                  <h3>Schedule &amp; Status</h3>
                  <p>Confirm route readiness and the planned departure.</p>
                </div>
                <div class="form-group">
                  <label for="routeStatus">Status *</label>
                  <select id="routeStatus" required>
                    <option value="Draft">Draft</option>
                    <option value="Planned">Planned</option>
                    <option value="Ready For Dispatch">Ready For Dispatch</option>
                  </select>
                  <small class="route-field-help">Planning workflow transitions are available here. Archive remains a separate action.</small>
                </div>
                <div class="form-group">
                  <label for="routeDepartureDate">Departure Date *</label>
                  <input type="date" id="routeDepartureDate" required readonly />
                </div>
                <div class="form-group">
                  <label for="routeDepartureTime">Departure Time *</label>
                  <input type="time" id="routeDepartureTime" required readonly />
                </div>
                <div class="form-section-heading">
                  <h3>Distance &amp; Estimated Time</h3>
                  <p>Saved routing or measured estimates.</p>
                </div>
                <div id="internalRouteContext" class="form-group full-width" aria-live="polite" hidden></div>
                @can('create', \App\Models\RoutePlan::class)
                  <fieldset id="internalRouteEstimate" class="form-group full-width" hidden>
                    <legend>Attest internal route estimate</legend>
                    <p>Save route edits first. Use <strong>Save and attest estimate</strong> to submit the measured distance and time from an on-site measurement or approved facility record.</p>
                    <div class="form-group">
                      <label for="internalRouteDistance">Measured distance (km)</label>
                      <input form="internalRouteEstimateForm" type="number" id="internalRouteDistance" min="0.01" max="100" step="0.01" required>
                    </div>
                    <div class="form-group">
                      <label for="internalRouteMinutes">Estimated travel time (minutes)</label>
                      <input form="internalRouteEstimateForm" type="number" id="internalRouteMinutes" min="1" max="1440" step="1" required>
                    </div>
                    <div class="form-group">
                      <label for="internalRouteMethod">Measurement source</label>
                      <select form="internalRouteEstimateForm" id="internalRouteMethod" required>
                        <option value="">Select a source</option>
                        <option value="on_site_measurement">On-site measurement</option>
                        <option value="approved_facility_record">Approved facility record</option>
                      </select>
                    </div>
                    <div class="form-group">
                      <label for="internalRouteNotes">Measurement notes (20–2,000 characters)</label>
                      <textarea form="internalRouteEstimateForm" id="internalRouteNotes" minlength="20" maxlength="2000" rows="3" required></textarea>
                    </div>
                    <div class="form-group">
                      <label for="internalRouteSameCampus">
                        <input form="internalRouteEstimateForm" type="checkbox" id="internalRouteSameCampus" required>
                        I confirm the pickup, receiving point, and any stops are on the same hospital campus.
                      </label>
                    </div>
                    <p id="internalRouteEstimateFeedback" role="status"></p>
                    <button form="internalRouteEstimateForm" type="submit" id="saveInternalRouteEstimate" class="btn-outline">Save and attest estimate</button>
                  </fieldset>
                @endcan
                <div class="form-group">
                  <label for="routeEstimatedDistance">Estimated Distance</label>
                  <input type="text" id="routeEstimatedDistance" readonly placeholder="Run optimization" />
                </div>
                <div class="form-group">
                  <label for="routeEstimatedTime">Estimated Travel Time</label>
                  <input type="text" id="routeEstimatedTime" readonly placeholder="Run optimization" />
                </div>
                <div class="form-group">
                  <label for="routeOptStrategy" id="routeStrategyLabel">Optimization Strategy</label>
                  <input type="text" id="routeOptStrategy" readonly />
                  <p id="routeStrategyPresentation" aria-labelledby="routeStrategyLabel" hidden></p>
                </div>
                <div class="form-group">
                  <label for="routeOptScore">Route Assessment Score</label>
                  <input type="text" id="routeOptScore" aria-describedby="routeAssessmentExplanation" readonly />
                  <p id="routeAssessmentExplanation">Application-defined score out of 100 based on traffic and routing availability, with waypoint metadata considered where available. It is not a percentage saved, AI confidence, or a guarantee of the best route.</p>
                </div>
                <div class="form-section-heading">
                  <h3>Additional Information</h3>
                </div>
                <div class="form-group full-width">
                  <label for="routePurpose">Purpose</label>
                  <input type="text" id="routePurpose" placeholder="Trip purpose" />
                </div>
                <div class="form-group full-width">
                  <label for="routeNotes">Notes</label>
                  <textarea id="routeNotes" rows="3" placeholder="Optional notes"></textarea>
                </div>
              </div>
              <div class="form-group route-optimization-mode" id="routeOptimizationModeControl" hidden>
                <label for="routeOptimizationMode">Optimization mode</label>
                <select id="routeOptimizationMode" aria-describedby="routeOptimizationModeHelp">
                  <option value="legacy" selected>Standard Optimization</option>
                  @if(config('services.tomtom.planned_departure_enabled', false) === true)
                    <option value="planned">AI-9 Planned Optimization</option>
                  @endif
                </select>
                <p id="routeOptimizationModeHelp" aria-live="polite">Calculate, review, then apply the stop order.</p>
              </div>
              <div class="route-comparison-option">
                <label for="routeComparisonEnabled">
                  <input type="checkbox" id="routeComparisonEnabled" aria-describedby="routeComparisonHelp" />
                  Compare original and candidate route estimates
                </label>
                <p id="routeComparisonHelp">Off by default. Requests one additional TomTom calculation using the same routing assumptions. Estimated differences only. Actual travel outcomes may vary.</p>
              </div>
              <div class="route-result-panels">
                <div id="routeOptimizeSummary" class="route-optimize-summary" hidden></div>
                <section id="routeDepartureContext" class="route-departure-context" aria-live="polite" hidden></section>
                <section id="routeComparisonSummary" class="route-comparison-summary" aria-live="polite" aria-labelledby="routeComparisonTitle" hidden></section>
              </div>
            </div>
            <div class="modal-footer">
                <div class="route-modal-secondary-actions">
                  <button type="button" class="btn-outline" id="cancelRouteForm">Cancel</button>
                  <button type="button" class="btn-outline" id="saveRouteTemplateFromForm">Save as Template</button>
                </div>
                <div class="route-modal-workflow-actions" aria-label="Route workflow actions">
                  <button type="button" class="btn-outline" id="optimizeRouteBtn">
                      <i class="ph ph-path" aria-hidden="true"></i>
                      Run Optimize
                  </button>
                  <button type="button" class="btn-outline" id="applyRouteOptimizationBtn" disabled>
                      <i class="ph ph-check" aria-hidden="true"></i>
                      Apply Optimization
                  </button>
                  <button type="submit" class="btn-primary" id="saveRouteBtn">Save Route</button>
                </div>
            </div>
          </form>
        </div>
      </div>
    @endif

      <!-- View Route Modal -->
      <div id="viewRouteModal" class="modal-overlay" role="dialog" aria-modal="true" aria-labelledby="viewRouteModalTitle" aria-describedby="viewRouteModalDescription">
        <div class="custom-modal">
          <div class="modal-header">
            <div>
              <h2 id="viewRouteModalTitle">Route Details</h2>
              <p id="viewRouteModalDescription">Read-only planned route information.</p>
            </div>
            <button type="button" class="modal-close" id="closeViewRouteModal" aria-label="Close route details">
              <i class="ph ph-x" aria-hidden="true"></i>
            </button>
          </div>
          <div class="modal-body">
            <div class="view-route-grid">
              <div class="detail-section-heading"><h3>Route Information</h3></div>
              <div><label>Route Number</label><p id="viewRouteNumber"></p></div>
              <div><label>Reservation Number</label><p id="viewRouteReservationNumber"></p></div>
              <div><label>Status</label><p id="viewRouteStatus"></p></div>
              <div><label>Priority</label><p id="viewRoutePriority"></p></div>
              <div><label>Departure</label><p id="viewRouteDeparture"></p></div>
              <div class="route-detail-full"><label>Calculation departure assumptions</label><p id="viewRouteCalculationContext">Calculation departure assumptions were not recorded for this saved route.</p></div>
              <div class="detail-section-heading"><h3>Origin &amp; Destination</h3></div>
              <div><label>Origin</label><p id="viewRouteOrigin"></p></div>
              <div><label>Destination</label><p id="viewRouteDestination"></p></div>
              <div><label>Stops</label><p id="viewRouteStops"></p></div>
              <div class="detail-section-heading"><h3>Vehicle &amp; Driver</h3></div>
              <div><label>Department</label><p id="viewRouteDepartment"></p></div>
              <div><label>Vehicle</label><p id="viewRouteVehicle"></p></div>
              <div><label>Driver</label><p id="viewRouteDriver"></p></div>
              <div class="detail-section-heading"><h3>Distance &amp; Estimated Time</h3></div>
              <div><label>Distance</label><p id="viewRouteDistance"></p></div>
              <div><label>Travel Time</label><p id="viewRouteTime"></p></div>
              <div><label>Strategy</label><p id="viewRouteStrategy"></p></div>
              <div><label>Route Assessment Score</label><p id="viewRouteScore"></p></div>
              <p class="route-detail-full">Application-defined score out of 100 based on traffic and routing availability, with waypoint metadata considered where available. It is not a percentage saved, AI confidence, or a guarantee of the best route.</p>
              <div class="detail-section-heading"><h3>Additional Information</h3></div>
              <div><label>Purpose</label><p id="viewRoutePurpose"></p></div>
              <div><label>Created</label><p id="viewRouteCreated"></p></div>
              <div><label>Updated</label><p id="viewRouteUpdated"></p></div>
              <div class="route-detail-full"><label>Notes</label><p id="viewRouteNotes"></p></div>
              <div class="route-detail-full">
                <label>Status History / Timeline</label>
                <ul class="route-timeline" id="viewRouteTimeline"></ul>
              </div>
            </div>
          </div>
          <div class="modal-footer">
              <button
                  type="button"
                  class="btn-outline"
                  id="closeViewRouteBtn"
              >
                  Close
              </button>
              @if($routePermissions['canDuplicate'] ?? false)
                  <button
                      type="button"
                      class="btn-outline"
                      id="duplicateRouteFromViewBtn"
                  >
                      <i class="ph ph-copy" aria-hidden="true"></i>
                      Duplicate
                  </button>
              @endif
              @if($routePermissions['canArchive'] ?? false)
                  <button
                      type="button"
                      class="btn-outline"
                      id="archiveRouteFromViewBtn"
                  >
                      <i class="ph ph-archive" aria-hidden="true"></i>
                      Archive
                  </button>
              @endif
              @if($routePermissions['canRestore'] ?? false)
                  <button
                      type="button"
                      class="btn-outline"
                      id="restoreRouteFromViewBtn"
                      hidden
                  >
                      <i class="ph ph-arrow-counter-clockwise" aria-hidden="true"></i>
                      Restore
                  </button>
              @endif
              @if($routePermissions['canUpdate'] ?? false)
                  <button
                      type="button"
                      class="btn-primary"
                      id="editRouteFromViewBtn"
                  >
                      <i class="ph ph-pencil-simple" aria-hidden="true"></i>
                      Edit Route
                  </button>
              @endif
          </div>
        </div>
      </div>

      <div
        id="routeDriverStatusConfirmModal"
        class="modal-overlay"
        role="dialog"
        aria-modal="true"
        aria-labelledby="routeDriverStatusConfirmTitle"
        aria-describedby="routeDriverStatusConfirmDescription"
      >
        <div class="custom-modal delete-modal">
          <div class="delete-icon">
            <i class="ph-fill ph-warning-circle" aria-hidden="true"></i>
          </div>
          <h2 id="routeDriverStatusConfirmTitle">
            Update Dispatch Status
          </h2>
          <p id="routeDriverStatusConfirmDescription">
            Are you sure you want to change this dispatch to
            <strong id="routeDriverStatusConfirmStatus">
              En Route
            </strong>?
          </p>
          <p
            class="delete-note"
            id="routeDriverStatusConfirmMessage"
          >
            The dispatch status will be updated in the system.
          </p>
          <div class="modal-footer">
            <button
              type="button"
              class="btn-outline"
              id="cancelRouteDriverStatusConfirm"
            >
              Cancel
            </button>
            <button
              type="button"
              class="btn-primary"
              id="confirmRouteDriverStatus"
            >
              <i class="ph ph-check" aria-hidden="true"></i>
              <span id="confirmRouteDriverStatusText">
                Set En Route
              </span>
            </button>
          </div>
        </div>
      </div>

    <script>
        window.FLEET_RBAC = window.FLEET_RBAC || {};
        window.FLEET_RBAC.role =
            @json(auth()->user()?->role);
        window.FLEET_RBAC.route_planning =
            @json($routePermissions ?? []);
    </script>

    <script src="{{ asset('assets/js/helpers/rbac.js') }}"></script>

    <script src="https://cdn.sheetjs.com/xlsx-0.20.3/package/dist/xlsx.full.min.js" integrity="sha384-EnyY0/GSHQGSxSgMwaIPzSESbqoOLSexfnSMN2AP+39Ckmn92stwABZynq1JyzdT" crossorigin="anonymous"></script>
    <script src="https://cdn.jsdelivr.net/npm/jspdf@4.2.1/dist/jspdf.umd.min.js" integrity="sha384-qovJwSBbRDPP5cEjCp8S0UP66wrvnjaa60XMOGzTNanrThcrGfXfnZkvgY8N1KT3" crossorigin="anonymous"></script>
    <script src="https://cdn.jsdelivr.net/npm/jspdf-autotable@5.0.9/dist/jspdf.plugin.autotable.min.js" integrity="sha384-A77YsHWitrPuAj8E0AuB033EXzymUxIajnWKPzrrzqFoYYSCEpFennDUjMG2R1L3" crossorigin="anonymous"></script>

    @push('scripts')

    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha384-cxOPjt7s7Iz04uaHJceBmS+qpjv2JkIHNVcuOrM+YHwZOmJGBXI00mdUXEq65HTH" crossorigin="anonymous"></script>
    <script src="{{ asset('assets/js/components/dropdown.js') }}"></script>
    <script src="{{ asset('assets/js/route-planning/route-store.js') }}?v={{ hash_file('sha256', public_path('assets/js/route-planning/route-store.js')) }}"></script>
    <script src="{{ asset('assets/js/route-planning/route-pipeline.js') }}?v={{ hash_file('sha256', public_path('assets/js/route-planning/route-pipeline.js')) }}"></script>
    <script src="{{ asset('assets/js/route-planning/route-full-map.js') }}"></script>
    <script src="{{ asset('assets/js/route-planning/route-modal.js') }}?v={{ hash_file('sha256', public_path('assets/js/route-planning/route-modal.js')) }}"></script>
    <script src="{{ asset('assets/js/route-planning/route-templates.js') }}"></script>
    <script src="{{ asset('assets/js/route-planning/route-export.js') }}"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.7/dist/js/bootstrap.bundle.min.js" integrity="sha384-ndDqU0Gzau9qJ1lfW4pNLlhNTkCfHzAVBReH9diLvGRem5+R9g2FzA8ZGN954O5Q" crossorigin="anonymous"></script>

    @endpush

@endsection
