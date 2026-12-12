@php
    use App\Models\Vehicle;
    use App\Models\VehicleMaintenancePlan;
    $canManagePlanning = $maintenancePermissions['canUpdate'] ?? false;
@endphp
<div
  id="maintenancePlanningModal"
  class="modal-overlay"
  role="dialog"
  aria-modal="true"
  aria-labelledby="maintenancePlanningModalTitle"
  aria-describedby="maintenancePlanningModalDescription"
>
  <div class="custom-modal planning-modal">
    <div class="modal-header">
      <div>
        <h2 id="maintenancePlanningModalTitle">Maintenance Planning</h2>
        <p id="maintenancePlanningModalDescription">
          Acquisition-aware preventive maintenance. Intervals come only from recorded manufacturer documentation
          or an authorized assessment; missing information is shown as unconfirmed, never assumed.
        </p>
      </div>
      <button type="button" class="modal-close" id="closeMaintenancePlanningModal" aria-label="Close maintenance planning">
        <i class="ph ph-x" aria-hidden="true"></i>
      </button>
    </div>

    <div class="modal-body">
      <div class="form-group">
        <label for="planningVehicle">Vehicle</label>
        <select id="planningVehicle">
          <option value="">Select vehicle</option>
        </select>
      </div>

      <p id="planningMessage" class="planning-message" role="status" aria-live="polite"></p>
      <div id="planningSummary"></div>

      @if($canManagePlanning)
        <form id="planningIntakeForm" class="planning-form" hidden novalidate>
          <h3>Acquisition and intake</h3>
          <div class="form-grid">
            <div class="form-group">
              <label for="planningAcquisitionOdometer">Actual acquisition odometer (km)</label>
              <input type="number" id="planningAcquisitionOdometer" min="0" step="0.01" placeholder="Not recorded">
            </div>
          </div>
          <div id="planningSecondHandFields" hidden>
            <div class="form-grid">
              <div class="form-group">
                <label for="planningHistoryStatus">Previous maintenance history</label>
                <select id="planningHistoryStatus">
                  <option value="">Not assessed</option>
                  @foreach(Vehicle::MAINTENANCE_HISTORY_STATUSES as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                  @endforeach
                </select>
              </div>
            </div>
            <div id="planningLastServiceGroup" class="form-grid">
              <div class="form-group">
                <label for="planningLastServiceDate">Last verified service date</label>
                <input type="date" id="planningLastServiceDate">
              </div>
              <div class="form-group">
                <label for="planningLastServiceOdometer">Last verified service odometer (km)</label>
                <input type="number" id="planningLastServiceOdometer" min="0" step="0.01">
              </div>
            </div>
            <div class="form-group">
              <label for="planningKnownIssues">Known existing issues</label>
              <textarea id="planningKnownIssues" rows="2" maxlength="2000"></textarea>
            </div>
          </div>
          <div class="form-group">
            <label for="planningIntakeReason">Reason (required when correcting a recorded value)</label>
            <input type="text" id="planningIntakeReason" maxlength="500">
          </div>
          <div class="modal-footer">
            <button type="submit" class="btn-primary" id="planningIntakeSubmit">Save intake details</button>
          </div>
        </form>

        <form id="planningPlanForm" class="planning-form" hidden novalidate>
          <h3>Maintenance plan</h3>
          <div class="form-grid">
            <div class="form-group">
              <label for="planningPlanType">Plan type</label>
              <select id="planningPlanType">
                @foreach(VehicleMaintenancePlan::TYPE_LABELS as $value => $label)
                  <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
              </select>
            </div>
            <div class="form-group">
              <label for="planningTimeValue">Time interval</label>
              <input type="number" id="planningTimeValue" min="1" max="104" step="1" placeholder="Optional">
            </div>
            <div class="form-group">
              <label for="planningTimeUnit">Time unit</label>
              <select id="planningTimeUnit">
                <option value="">—</option>
                <option value="weeks">Weeks</option>
                <option value="months">Months</option>
              </select>
            </div>
            <div class="form-group" id="planningMonthEndGroup" hidden>
              <label for="planningMonthEnd">
                <input type="checkbox" id="planningMonthEnd"> Keep month-end due dates
              </label>
            </div>
            <div class="form-group">
              <label for="planningMileage">Mileage interval (km)</label>
              <input type="number" id="planningMileage" min="1" max="200000" step="1" placeholder="Optional">
            </div>
            <div class="form-group">
              <label for="planningBasisSource">Interval source</label>
              <select id="planningBasisSource">
                <option value="">Select source</option>
                @foreach(VehicleMaintenancePlan::BASIS_SOURCES as $value => $label)
                  <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
              </select>
            </div>
            <div class="form-group">
              <label for="planningBasisReference">Source reference</label>
              <input type="text" id="planningBasisReference" maxlength="255" placeholder="e.g. owner's manual section, assessment number">
            </div>
          </div>
          <div id="planningAnchorGroup" class="form-grid">
            <div class="form-group">
              <label for="planningAnchorDate">Last verified service date (anchor)</label>
              <input type="date" id="planningAnchorDate">
            </div>
            <div class="form-group">
              <label for="planningAnchorOdometer">Last verified service odometer (km)</label>
              <input type="number" id="planningAnchorOdometer" min="0" step="0.01">
            </div>
          </div>
          <div class="form-group" id="planningPlanReasonGroup" hidden>
            <label for="planningPlanReason">Reason for change</label>
            <input type="text" id="planningPlanReason" maxlength="500">
          </div>
          <p class="planning-note">
            First-service plans are anchored on the recorded acquisition date and odometer. A due date is shown only when
            its anchor is recorded; a plan is due when either the calendar or the mileage threshold is reached first.
          </p>
          <div class="modal-footer">
            <button type="submit" class="btn-primary" id="planningPlanSubmit">Save plan</button>
          </div>
        </form>
      @endif
    </div>
  </div>
</div>
