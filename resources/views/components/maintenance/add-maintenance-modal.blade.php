<div
  id="addMaintenanceModal"
  class="modal-overlay"
  role="dialog"
  aria-modal="true"
  aria-labelledby="addMaintenanceModalTitle"
  aria-describedby="addMaintenanceModalDescription"
>
  <div class="custom-modal">
    <div class="modal-header">
      <div>
        <h2 id="addMaintenanceModalTitle">Request Maintenance</h2>
        <p id="addMaintenanceModalDescription">
          Create a maintenance record for a hospital fleet vehicle.
        </p>
      </div>

      <button
        type="button"
        class="modal-close"
        id="closeAddMaintenanceModal"
        aria-label="Close add maintenance modal"
      >
        <i class="ph ph-x" aria-hidden="true"></i>
      </button>
    </div>

    <form id="maintenanceForm" class="operational-modal-form">
      <div class="modal-body">
        <div class="form-grid">

          <div class="form-section-heading">
            <h3>Vehicle &amp; Service</h3>
            <p>Identify the fleet vehicle and requested maintenance work.</p>
          </div>

          <!-- Maintenance Number -->
          <div class="form-group">
            <label for="maintenanceNumber">
              Maintenance Number *
            </label>

            <input
              type="text"
              id="maintenanceNumber"
              required
              readonly
            />
          </div>

          <!-- Vehicle -->
          <div class="form-group">
            <label for="maintenanceVehicle">
              Vehicle *
            </label>

            <select
              id="maintenanceVehicle"
              required
            >
              <option value="">
                Select Vehicle
              </option>
            </select>
          </div>

          <!-- Maintenance Plan Link -->
          <div class="form-group">
            <label for="maintenancePlanLink">
              Maintenance Plan
            </label>

            <select id="maintenancePlanLink">
              <option value="">Not linked to a plan</option>
            </select>
          </div>

          <!-- Request Type -->
          <div class="form-group">
            <label for="maintenanceRequestType">
              Request Type *
            </label>

            <select
              id="maintenanceRequestType"
              required
            >
              <option value="">
                Select Request Type
              </option>
              <option value="Normal">
                Normal Maintenance
              </option>
              <option value="Emergency">
                Emergency Maintenance
              </option>
            </select>
          </div>

          <!-- Service Type -->
          <div class="form-group">
            <label for="maintenanceServiceType">
              Service Type *
            </label>

            <select
              id="maintenanceServiceType"
              required
            >
              <option value="">
                Select Service Type
              </option>
            </select>
          </div>

          <!-- Technician / Workshop -->
          <div class="form-group">
            <label for="maintenanceTechnician">
              Technician / Workshop *
            </label>

            <select
              id="maintenanceTechnician"
              required
              aria-describedby="maintenanceCatalogNotice"
            >
              <option value="">
                Select Technician / Workshop
              </option>
            </select>
            <p class="form-hint" id="maintenanceCatalogNotice" role="status" hidden>
              No technician or workshop is configured yet, so a work order cannot be created.
              Ask the Fleet Manager to add one in Settings &rarr; Maintenance &rarr; Technicians / Workshops.
            </p>
          </div>

          <div class="form-section-heading">
            <h3>Current Maintenance Schedule &amp; Completion</h3>
            <p>Set the date for this maintenance record and record completion when applicable.</p>
          </div>

          <!-- Scheduled Date -->
          <div class="form-group">
            <label for="maintenanceScheduledDate">
              Current Maintenance Date *
            </label>

            <input
              type="date"
              id="maintenanceScheduledDate"
              required
            />
          </div>

          <!-- Completion Date -->
          <div class="form-group">
            <label for="maintenanceCompletionDate">
              Completion Date
            </label>

            <input
              type="date"
              id="maintenanceCompletionDate"
            />
          </div>

          <div class="form-group">
            <label for="maintenanceNextSchedule">
              Next Service Due
            </label>

            <input
              type="date"
              id="maintenanceNextSchedule"
            />
            <small class="form-hint">Optional. When supplied, this date must follow the current maintenance date and completion date, when recorded.</small>
          </div>

          <div
            id="maintenanceRecurrenceSection"
            class="form-group"
            hidden
          >
            <label for="maintenanceRecurrenceEnabled">
              <input
                type="checkbox"
                id="maintenanceRecurrenceEnabled"
              />
              Enable Recurring Maintenance
            </label>
            <small class="form-hint">Configuration only. Automatic next-service calculation from the actual completion date will be added in the next phase.</small>
          </div>

          <div
            id="maintenanceRecurrenceOptions"
            class="form-group"
            hidden
          >
            <label for="maintenanceRecurrenceFrequency">
              Recurrence Frequency *
            </label>
            <select id="maintenanceRecurrenceFrequency">
              <option value="">Select Frequency</option>
              <option value="weekly">Weekly</option>
              <option value="monthly">Monthly</option>
            </select>
            <small
              id="maintenanceRecurrenceInterval"
              class="form-hint"
            >Select a frequency.</small>
          </div>

          <div
            id="maintenancePreserveMonthEndGroup"
            class="form-group"
            hidden
          >
            <label for="maintenancePreserveMonthEnd">
              <input
                type="checkbox"
                id="maintenancePreserveMonthEnd"
              />
              Preserve Month End
            </label>
            <small class="form-hint">The future calculated service date will use the final day of the target month.</small>
          </div>

          <div class="form-section-heading">
            <h3>Cost, Priority &amp; Status</h3>
            <p>Record the approved cost and current maintenance state.</p>
          </div>

          <!-- Cost -->
          <div class="form-group">
            <label for="maintenanceCost">
              Cost
              <span
                id="maintenanceCostRequiredMark"
              >*</span>
            </label>

            <input
              type="number"
              id="maintenanceCost"
              min="0"
              step="0.01"
              placeholder="0.00"
              readonly
            />
          </div>

          <!-- Priority -->
          <div class="form-group">
            <label for="maintenancePriority">
              Priority *
            </label>

            <select
              id="maintenancePriority"
              required
            >
              <option value="">
                Select Priority
              </option>
              <option value="Emergency">
                Emergency
              </option>
              <option value="High">
                High
              </option>
              <option value="Normal">
                Normal
              </option>
              <option value="Low">
                Low
              </option>
            </select>
          </div>

          <!-- Status -->
          <div class="form-group">
            <label for="maintenanceStatus">
              Status *
            </label>

            <input
              type="text"
              id="maintenanceStatus"
              value="Scheduled"
              readonly
              required
            />
          </div>

          <div class="form-section-heading">
            <h3>Odometer &amp; Service Details</h3>
            <p>Capture mileage and the work, parts, and notes associated with this record.</p>
          </div>

          <!-- Odometer -->
          <div class="form-group">
            <label for="maintenanceOdometer">
              Odometer Reading
            </label>

            <input
              type="number"
              id="maintenanceOdometer"
              min="0"
              placeholder="Enter kilometer reading"
            />
          </div>

          <!-- Description -->
          <div class="form-group full-width">
            <label for="maintenanceDescription">
              Description *
            </label>

            <textarea
              id="maintenanceDescription"
              rows="4"
              placeholder="Describe the required service or repair"
              required
            ></textarea>
          </div>

          <!-- Parts Used -->
          <div class="form-group full-width">
            <label for="maintenancePartsUsed">
              Parts Used
            </label>

            <textarea
              id="maintenancePartsUsed"
              rows="3"
              placeholder="List parts used, if any"
            ></textarea>
          </div>

          <!-- Notes -->
          <div class="form-group full-width">
            <label for="maintenanceNotes">
              Notes
            </label>

            <textarea
              id="maintenanceNotes"
              rows="3"
              placeholder="Add additional notes"
            ></textarea>
          </div>

        </div>
      </div>

      <div class="modal-footer">
          <button
            type="button"
            class="btn-outline"
            id="cancelAddMaintenance"
          >
            Cancel
          </button>

          <button
            type="submit"
            class="btn-primary"
            id="saveMaintenanceBtn"
          >
            Save Maintenance
          </button>
      </div>
    </form>
  </div>
</div>
