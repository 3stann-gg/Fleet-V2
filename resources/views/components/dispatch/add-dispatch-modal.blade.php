<div
  id="addDispatchModal"
  class="modal-overlay"
  role="dialog"
  aria-modal="true"
  aria-labelledby="addDispatchModalTitle"
  aria-describedby="addDispatchModalDescription"
>
  <div class="custom-modal">
    <div class="modal-header">
      <div>
        <h2 id="addDispatchModalTitle">Request Dispatch</h2>
        <p id="addDispatchModalDescription">Create a hospital transport dispatch request.</p>
      </div>

      <button
        type="button"
        class="modal-close"
        id="closeAddDispatchModal"
        aria-label="Close modal"
      >
        <i class="ph ph-x" aria-hidden="true"></i>
      </button>
    </div>

    <form id="dispatchForm" class="operational-modal-form">
      <div class="modal-body">
        <div class="form-grid">
          <div class="form-section-heading">
            <h3>Dispatch Request</h3>
            <p>Select the approved reservation and review its transport details.</p>
          </div>

          <!-- Dispatch Number -->
          <div class="form-group">
            <label for="dispatchNumber">Dispatch Number</label>
            <input
              type="text"
              id="dispatchNumber"
              name="dispatchNumber"
              readonly
            />
          </div>

          <!-- Reservation -->
          <div class="form-group">
            <label for="dispatchReservation">Reservation</label>

            <select
              id="dispatchReservation"
              name="dispatchReservation"
              required
            >
              <option value="">Select reservation</option>
            </select>
          </div>

          <!-- Patient -->
          <div class="form-group">
            <label for="dispatchPatient">Patient Name</label>
            <input
              type="text"
              id="dispatchPatient"
              name="dispatchPatient"
              readonly
            />
          </div>

          <!-- Request Type -->
          <div class="form-group">
            <label for="dispatchRequestType">Request Type</label>
            <input
              type="text"
              id="dispatchRequestType"
              name="dispatchRequestType"
              readonly
            />
          </div>

          <div class="form-section-heading">
            <h3>Vehicle &amp; Driver Assignment</h3>
            <p>Review the assigned resources before creating the dispatch.</p>
          </div>

          <!-- Vehicle -->
          <div class="form-group">
            <label for="dispatchVehicle">Vehicle</label>
            <input
              type="text"
              id="dispatchVehicle"
              name="dispatchVehicle"
              readonly
              placeholder="Automatically assigned from reservation"
            />
          </div>

          <!-- Driver -->
          <div class="form-group">
            <label for="dispatchDriver">Driver</label>
            <input
              type="text"
              id="dispatchDriver"
              name="dispatchDriver"
              readonly
              placeholder="Automatically assigned from reservation"
            />
          </div>

          @if (config('services.dispatch_recommendations.enabled', false) === true
              && auth()->user()?->can('create', \App\Models\Dispatch::class)
              && auth()->user()?->can('viewCandidateComparison', \App\Models\Dispatch::class))
          <div class="form-section-heading">
            <h3>Dispatch Recommendation</h3>
            <p>Rule-based recommendation that ranks only vehicle and driver pairs that pass every mandatory dispatch check. You make the final selection.</p>
          </div>

          <div class="form-group full-width">
            <div
                id="dispatchRecommendation"
                class="dispatch-ai-recommendation dispatch-recommendation"
                aria-live="polite"
            >
                <div class="dispatch-ai-recommendation-header">
                    <div>
                        <strong>Dispatch Recommendation</strong>
                        <small>Rule-based recommendation. The suitability score is a sum of documented points, not a probability or a prediction.</small>
                    </div>
                    <span id="dispatchRecommendationScore" class="status-badge scheduled">—</span>
                </div>

                <div class="dispatch-ai-actions">
                    <button type="button" class="btn-outline" id="dispatchRecommendationGenerate">
                        <i class="ph ph-list-numbers"></i> Generate
                    </button>
                    <button type="button" class="btn-outline" id="dispatchRecommendationRefresh" hidden>
                        <i class="ph ph-arrow-clockwise"></i> Refresh
                    </button>
                    <button type="button" class="btn-primary" id="dispatchRecommendationSelect" disabled>
                        <i class="ph ph-check"></i> Select Recommended Candidate
                    </button>
                    <button type="button" class="btn-outline" id="dispatchRecommendationManual">
                        <i class="ph ph-hand-pointing"></i> Manual Selection
                    </button>
                </div>

                <div id="dispatchRecommendationLoading" class="dispatch-ai-loading" hidden>
                    <i class="ph ph-spinner"></i>
                    Ranking eligible vehicle and driver pairs...
                </div>

                <div id="dispatchRecommendationMessage" class="dispatch-ai-message"></div>

                <div id="dispatchRecommendationResult" hidden>
                    <div class="dispatch-ai-assignment-grid">
                        <div>
                            <label>Recommended Vehicle</label>
                            <strong id="dispatchRecommendationVehicle">—</strong>
                        </div>
                        <div>
                            <label>Recommended Driver</label>
                            <strong id="dispatchRecommendationDriver">—</strong>
                        </div>
                        <div>
                            <label>Eligible Pairs</label>
                            <strong id="dispatchRecommendationEligible">—</strong>
                        </div>
                        <div>
                            <label>Generated</label>
                            <strong id="dispatchRecommendationGeneratedAt">—</strong>
                        </div>
                    </div>

                    <div class="dispatch-ai-score-breakdown">
                        <div class="dispatch-ai-score-breakdown-header">
                            <div>
                                <strong>Suitability score breakdown</strong>
                                <small>Unavailable factors earn no points.</small>
                            </div>
                            <span id="dispatchRecommendationTotal">—</span>
                        </div>
                        <div id="dispatchRecommendationFactors" class="dispatch-ai-score-breakdown-list"></div>
                    </div>

                    <div class="dispatch-ai-reasons">
                        <label>Advisories and missing data</label>
                        <ul id="dispatchRecommendationAdvisories"></ul>
                    </div>

                    <div class="dispatch-ai-reasons">
                        <label>Other eligible pairs</label>
                        <ul id="dispatchRecommendationAlternatives"></ul>
                    </div>

                    <small id="dispatchRecommendationNotice" class="dispatch-recommendation-notice"></small>
                </div>
            </div>
          </div>
          @endif

          <div class="form-section-heading">
            <h3>Candidate Comparison</h3>
            <p>Compare current readiness, compatibility, qualification, and capability advisories.</p>
          </div>

          <div class="form-group full-width">
            <x-dispatch.candidate-vehicle-comparison prefix="dispatch" />
          </div>

          <div class="form-section-heading">
            <h3>Schedule &amp; Route</h3>
            <p>Confirm the route, schedule, and priority from the reservation.</p>
          </div>

          <!-- Pickup -->
          <div class="form-group">
            <label for="dispatchPickup">Pickup Location</label>
            <input
              type="text"
              id="dispatchPickup"
              name="dispatchPickup"
              readonly
            />
          </div>

          <!-- Destination -->
          <div class="form-group">
            <label for="dispatchDestination">Destination</label>
            <input
              type="text"
              id="dispatchDestination"
              name="dispatchDestination"
              readonly
            />
          </div>

          <!-- Schedule Date -->
          <div class="form-group">
            <label for="dispatchDate">Schedule Date</label>
            <input
              type="date"
              id="dispatchDate"
              name="dispatchDate"
              readonly
            />
          </div>

          <!-- Schedule Time -->
          <div class="form-group">
            <label for="dispatchTime">Schedule Time</label>
            <input
              type="time"
              id="dispatchTime"
              name="dispatchTime"
              readonly
            />
          </div>

          <!-- Priority -->
          <div class="form-group">
            <label for="dispatchPriority">Priority</label>
            <input
              type="text"
              id="dispatchPriority"
              name="dispatchPriority"
              readonly
            />
          </div>

          <div class="form-section-heading">
            <h3>Operational Advisories</h3>
            <p>Review readiness, energy, capability, and driver qualification information.</p>
          </div>

          <div class="form-group">
            <label for="dispatchReadiness">Operational Readiness</label>
            <input type="text" id="dispatchReadiness" readonly />
          </div>

          <div class="form-group">
            <label for="dispatchPowertrain">Powertrain</label>
            <input type="text" id="dispatchPowertrain" readonly />
          </div>

          <div class="form-group">
            <label for="dispatchFuelLevel">Fuel Level</label>
            <input type="text" id="dispatchFuelLevel" readonly />
          </div>

          <div class="form-group">
            <label for="dispatchBatteryLevel">Latest Recorded Battery Level</label>
            <input type="text" id="dispatchBatteryLevel" readonly />
          </div>

          <div class="form-group">
            <label for="dispatchEstimatedRange">Estimated Range</label>
            <input type="text" id="dispatchEstimatedRange" readonly />
          </div>

          <div class="form-group">
            <label for="dispatchPlannedDistance">Planned Distance</label>
            <input type="text" id="dispatchPlannedDistance" readonly />
          </div>

          <div class="form-group full-width">
            <label for="dispatchEnergyAdvisory">Energy Advisory</label>
            <input type="text" id="dispatchEnergyAdvisory" readonly />
          </div>

          <div class="form-group full-width">
            <label for="dispatchCapabilityAdvisory">Capability Advisory</label>
            <input type="text" id="dispatchCapabilityAdvisory" readonly />
          </div>

          <div class="form-group full-width">
            <label for="dispatchDriverAdvisory">Driver Qualification</label>
            <input type="text" id="dispatchDriverAdvisory" readonly />
          </div>

          <div class="form-section-heading">
            <h3>Status &amp; Additional Information</h3>
            <p>Review the initial status, contact, and dispatch notes.</p>
          </div>

          <!-- Status -->
          <div class="form-group">
              <label for="dispatchStatus">Status</label>
              <input
                  type="text"
                  id="dispatchStatus"
                  name="dispatchStatus"
                  value="Pending"
                  readonly
                  disabled
              />
          </div>

          <!-- Contact -->
          <div class="form-group">
            <label for="dispatchContact">Contact Number</label>
            <input
              type="tel"
              id="dispatchContact"
              name="dispatchContact"
              readonly
            />
          </div>

          <!-- Notes -->
          <div class="form-group full-width">
            <label for="dispatchNotes">Notes</label>
            <textarea
              id="dispatchNotes"
              name="dispatchNotes"
              rows="3"
              readonly
            ></textarea>
          </div>
        </div>
      </div>

      <!-- Footer -->
      <div class="modal-footer">
          <button
            type="button"
            class="btn-outline"
            id="cancelAddDispatch"
          >
            Cancel
          </button>

          <button
            type="submit"
            class="btn-primary"
            id="saveDispatch"
          >
            Save Dispatch
          </button>

      </div>
    </form>
  </div>
</div>
