
async function getEditReservationSettings() {
    if (typeof window.getReservationModuleSettings === "function") {
        return await window.getReservationModuleSettings();
    }

    try {
        const response = await fetch("/settings/data", {
            headers: {
                Accept: "application/json",
            },
            credentials: "same-origin",
        });

        if (!response.ok) {
            throw new Error();
        }
        const data = await response.json();
        const settings = data?.settings?.reservations || {};
        return {
            allowSameDay: settings.allowSameDay !== false,
            maxAdvanceDays: Math.max(
                1,
                Math.min(365, Number(settings.maxAdvanceDays ?? 30)),
            ),
        };
    } catch {
        return {
            allowSameDay: true,
            maxAdvanceDays: 30,
        };
    }
}

function applyEditReservationPatientRequirement() {
    const patientInput = document.getElementById("editReservationPatient");
    const patientLabel = document.getElementById("editReservationPatientLabel");
    if (!patientInput || !patientLabel) {
        return;
    }
    const requestType = document.getElementById("editReservationType")?.value;
    const clinic1 = patientInput.form?.dataset.clinical1ReferenceBased === "true";
    patientInput.readOnly = clinic1;
    const required = !clinic1 && [
        "emergency_response",
        "patient_transfer",
        "laboratory_specimen_transport",
        "Patient Transport",
        "Emergency Transfer",
        "Medical Appointment",
        "Laboratory Transport",
    ].includes(requestType);
    patientLabel.textContent = required ? "Patient Name *" : "Patient Name";
}

function applyEditReservationLogisticsVisibility() {
    const section = document.getElementById("editReservationLogisticsSection");

    if (!section) {
        return;
    }
    const requestType = document.getElementById("editReservationType")?.value;
    section.hidden = !["medical_supply_delivery", "Supply Delivery"].includes(
        requestType,
    );
}

function applyEditReservationDateSettings(settings) {
    const dateInput = document.getElementById("editReservationDate");
    if (!dateInput) {
        return;
    }
    const today = new Date();
    const minimumDate = new Date(today);
    if (!settings.allowSameDay) {
        minimumDate.setDate(minimumDate.getDate() + 1);
    }
    const maximumDate = new Date(today);
    maximumDate.setDate(maximumDate.getDate() + settings.maxAdvanceDays);
    dateInput.min = reservationFormatDate(minimumDate);
    dateInput.max = reservationFormatDate(maximumDate);
}

function applyEditReservationEmergencyBehavior(settings) {
    const form = document.getElementById("editReservationForm");
    const dateInput = document.getElementById("editReservationDate");
    const timeInput = document.getElementById("editReservationTime");
    const prioritySelect = document.getElementById("editReservationPriority");
    const statusSelect = document.getElementById("editReservationStatus");
    const dateHint = document.getElementById("editReservationDateHint");
    const timeHint = document.getElementById("editReservationTimeHint");
    const priorityHint = document.getElementById("editReservationPriorityHint");
    const emergency = isEmergencyReservationRequestType(
        document.getElementById("editReservationType")?.value,
    );
    const wasEmergency = form?.dataset.emergencyActive === "true";

    if (emergency) {
        const applicationDateTime = getReservationApplicationDateTime();
        if (dateInput) {
            dateInput.min = applicationDateTime.date;
            dateInput.value = applicationDateTime.date;
            dateInput.disabled = true;
        }
        if (timeInput) {
            timeInput.value = applicationDateTime.time;
            timeInput.disabled = true;
        }
        if (prioritySelect) {
            prioritySelect.value = "emergency";
            prioritySelect.disabled = true;
        }
        if (statusSelect) {
            statusSelect.value = "Approved";
            statusSelect.disabled = true;
        }
        if (form) {
            form.dataset.emergencyActive = "true";
        }
    } else {
        applyEditReservationDateSettings(settings);
        if (dateInput) {
            dateInput.disabled = false;
        }
        if (timeInput) {
            timeInput.disabled = false;
        }
        if (prioritySelect) {
            prioritySelect.disabled = false;
        }
        if (wasEmergency) {
            if (dateInput) dateInput.value = "";
            if (timeInput) timeInput.value = "";
            if (prioritySelect) prioritySelect.value = "";
        }
        if (form) {
            delete form.dataset.emergencyActive;
    form.dataset.clinical1ReferenceBased = getRowData(row, "clinical1ReferenceBased");
        }
        applyReservationEditRbac();
    }

    if (dateHint) {
        dateHint.textContent = emergency
            ? "Emergency date is system-managed."
            : "Select a date allowed by Reservation Settings.";
    }
    if (timeHint) {
        timeHint.textContent = emergency
            ? "Emergency time is system-managed."
            : "Enter the scheduled pickup time.";
    }
    if (priorityHint) {
        priorityHint.textContent = emergency
            ? "Emergency priority is system-managed."
            : "Choose a valid priority for this request type.";
    }
}

//  RBAC
function getReservationEditRole() {
    return window.FleetRBAC?.getRole?.() || "";
}
function canEditReservations() {
    const role = getReservationEditRole();
    return (
        window.FleetRBAC?.hasPermission?.("reservations", "canUpdate") ===
            true &&
        (role === "dispatcher" || role === "department_head")
    );
}
function setReservationEditFieldAccess(id, visible) {
    const field = document.getElementById(id);
    if (!field) return;
    const wrapper = field.closest(".form-group");
    if (wrapper) {
        wrapper.hidden = !visible;
    }
    field.disabled = !visible;
}
function applyReservationEditRbac() {
    const role = getReservationEditRole();
    if (["fleet_manager", "it_admin"].includes(role)) {
        [
            "editReservationNumber",
            "editReservationVehicle",
            "editReservationDriver",
            "editReservationStatus",
        ].forEach((id) => setReservationEditFieldAccess(id, true));
        return;
    }
    /*
    |--------------------------------------------------------------------------
    | Fleet Manager
    |--------------------------------------------------------------------------
    | Fleet Manager can edit reservation approval status.
    */
    function applyReservationEditRbac() {
        const role = getReservationEditRole();
        /*
         * Dispatcher
         * Can edit reservation information and operational
         * assignment, but cannot modify approval status.
         */
        if (role === "dispatcher") {
            setReservationEditFieldAccess("editReservationNumber", document.getElementById("editReservationForm")?.dataset.supplierPickup !== "true");
            setReservationEditFieldAccess("editReservationVehicle", true);
            setReservationEditFieldAccess("editReservationDriver", true);
            setReservationEditFieldAccess("editReservationStatus", false);
            return;
        }
        /*
         * Department Head
         * Can edit reservation details only.
         * Operational assignment and status remain locked.
         */
        if (role === "department_head") {
            [
                "editReservationNumber",
                "editReservationVehicle",
                "editReservationDriver",
                "editReservationStatus",
            ].forEach((id) => {
                setReservationEditFieldAccess(id, false);
            });

            return;
        }
        /*
         * Any other role has no editable reservation fields.
         */
        [
            "editReservationNumber",
            "editReservationVehicle",
            "editReservationDriver",
            "editReservationStatus",
        ].forEach((id) => {
            setReservationEditFieldAccess(id, false);
        });
    }
    /*
    |--------------------------------------------------------------------------
    | Dispatcher
    |--------------------------------------------------------------------------
    | Dispatcher can edit reservation information but cannot
    | modify the reservation approval status.
    */
    if (role === "dispatcher") {
        setReservationEditFieldAccess("editReservationNumber", true);
        setReservationEditFieldAccess("editReservationVehicle", true);
        setReservationEditFieldAccess("editReservationDriver", true);
        setReservationEditFieldAccess("editReservationStatus", false);
        return;
    }
    /*
    |--------------------------------------------------------------------------
    | Department Head
    |--------------------------------------------------------------------------
    | Department Head cannot modify operational fields/status.
    */
    if (role === "department_head") {
        [
            "editReservationNumber",
            "editReservationVehicle",
            "editReservationDriver",
            "editReservationStatus",
        ].forEach((id) => {
            setReservationEditFieldAccess(id, false);
        });
    }
}

let editReservationEligibleVehicles = [];
let editReservationEligibilityTimer = null;

function updateEditReservationDriver(vehicleId, driverSelect, selectedDriverId = null) {
    driverSelect.innerHTML = "";

    if (!vehicleId) {
        driverSelect.innerHTML = '<option value="">Select Vehicle First</option>';
        driverSelect.disabled = true;
        return;
    }

    const selectedVehicle = editReservationEligibleVehicles.find(
        (vehicle) => String(vehicle.id) === String(vehicleId),
    );

    if (!selectedVehicle?.drivers?.length) {
        const option = document.createElement("option");
        option.value = "";
        option.textContent =
            selectedVehicle?.reservation_eligibility_message ||
            "No eligible driver";
        driverSelect.appendChild(option);
        driverSelect.disabled = true;
        return;
    }

    driverSelect.appendChild(new Option("Select Driver", ""));
    selectedVehicle.drivers.forEach((driver) => {
        const suffix = driver.reservation_existing_assignment
            && !driver.reservation_eligible
            ? " (existing assignment)"
            : "";
        driverSelect.appendChild(
            new Option(
                `${driver.first_name} ${driver.last_name}${suffix}`,
                driver.id,
            ),
        );
    });
    driverSelect.disabled = false;
    driverSelect.value = selectedDriverId ? String(selectedDriverId) : "";
}

async function loadEditReservationOptions(
    selectedVehicleId = null,
    selectedDriverId = null,
) {
    const vehicleSelect = document.getElementById("editReservationVehicle");
    const driverSelect = document.getElementById("editReservationDriver");
    const modal = document.getElementById("editReservationModal");
    const date = document.getElementById("editReservationDate")?.value;
    const time = document.getElementById("editReservationTime")?.value;

    if (!vehicleSelect || !driverSelect) return;
    if (!date || !time) return;
    vehicleSelect.innerHTML =
        '<option value="">Loading vehicles...</option>';
    driverSelect.innerHTML =
        '<option value="">Select Driver</option>';
    try {
        const params = new URLSearchParams({
            schedule_date: date,
            schedule_time: time.slice(0, 5),
        });
        (
            window.ReservationCapabilityFields?.selected(
                "editReservationRequiredCapabilities",
            ) || []
        ).forEach((id) => params.append("required_capabilities[]", id));
        if (modal?.currentRow?.dataset.id) {
            params.set("reservation_id", modal.currentRow.dataset.id);
        }
        const response = await fetch(`/reservation/eligible-assignments?${params}`, {
            headers: {
                Accept: "application/json",
            },
        });
        if (!response.ok) {
            throw new Error("Failed to load vehicles.");
        }
        const data = await response.json();
        editReservationEligibleVehicles = data.vehicles || [];
        vehicleSelect.innerHTML =
            '<option value="">Select Vehicle</option>';
        editReservationEligibleVehicles.forEach((vehicle) => {
            const option = document.createElement("option");
            option.value = vehicle.id;
            const energy = [];
            if (vehicle.fuel_level_percent != null) {
                energy.push(`Fuel ${vehicle.fuel_level_percent}%`);
            }
            if (vehicle.battery_level_percent != null) {
                energy.push(`Battery ${vehicle.battery_level_percent}%`);
            }
            if (vehicle.estimated_range_km != null) {
                energy.push(`Range ${vehicle.estimated_range_km} km`);
            }
            option.textContent = [
                `${vehicle.brand} ${vehicle.model} - ${vehicle.vehicle_type}`,
                vehicle.powertrain_label,
                `Readiness: ${vehicle.readiness_label || "Not Specified"}`,
                ...energy,
            ]
                .filter(Boolean)
                .join(" | ");
            vehicleSelect.appendChild(option);
        });
        if (vehicleSelect.dataset.eligibilityInitialized !== "true") {
            vehicleSelect.dataset.eligibilityInitialized = "true";
            vehicleSelect.addEventListener("change", () => {
                updateEditReservationDriver(vehicleSelect.value, driverSelect);
            });
        }
        if (selectedVehicleId) {
            vehicleSelect.value = String(selectedVehicleId);
            updateEditReservationDriver(
                selectedVehicleId,
                driverSelect,
                selectedDriverId,
            );
            if (selectedDriverId && !driverSelect.value) {
                window.showToast?.(
                    "The previously selected driver is no longer eligible for this schedule.",
                    "warning",
                );
            }
        }

    } catch (error) {
        vehicleSelect.innerHTML =
            '<option value="">Failed to load vehicles</option>';
        driverSelect.innerHTML =
            '<option value="">Failed to load driver</option>';
    }
}

async function initEditReservationModal() {
  if (!canEditReservations()) {
      return;
  }

  const modal = document.getElementById("editReservationModal");
  if (!modal || modal.dataset.editReservationModalInitialized === "true") {
    return;
  }

  const reservationSettings = await getEditReservationSettings();

  applyEditReservationDateSettings(reservationSettings);

  setupFacilityAutocomplete(
      "editReservationPickup",
      "editReservationPickupSuggestions",
      "editPickup",
  );
  setupFacilityAutocomplete(
      "editReservationDestination",
      "editReservationDestinationSuggestions",
      "editDestination",
  );

  modal.dataset.editReservationModalInitialized = "true";
  const getRowText = (row, selector) => {
    const el = row.querySelector(selector);
    return el ? el.textContent.trim() : "";
  };
  const getRowData = (row, key) => {
    return row.dataset[key] || "";
  };

  populateEditReservationForm = (row) => {
    const form = document.getElementById("editReservationForm");
    if (!form) return;
    delete form.dataset.emergencyActive;

    const setValue = (id, value) => {
      const field = form.querySelector("#" + id);
      if (field) {
        field.value = value;
      }
    };
    setValue("editReservationNumber", getRowText(row, ".reservation-number"));
    setValue("editReservationPatient", getRowText(row, ".patient-name"));
    const supplierPickup = getRowData(row, "requestType") === "supplier_pickup";
    const supplierOption = form.querySelector('#editReservationType option[value="supplier_pickup"]');
    if (supplierOption) supplierOption.disabled = supplierOption.hidden = !supplierPickup;
    const type = form.querySelector("#editReservationType");
    if (type) type.disabled = supplierPickup || form.dataset.clinical1ReferenceBased === "true";
    setValue("editReservationType", getRowData(row, "requestType"));
    void window.ReservationCapabilityFields?.render(
        "editReservationRequiredCapabilities",
        (getRowData(row, "requiredCapabilities") || "")
            .split(",")
            .filter(Boolean),
    );
    const shipmentId = getRowData(row, "shipmentId");

    applyEditReservationPatientRequirement();
    applyEditReservationLogisticsVisibility();

    const shipmentField = document.getElementById("editReservationShipment");

    if (shipmentField) {
        shipmentField.value = shipmentId
            ? `Shipment #${shipmentId}`
            : "Waiting for Logistics integration";

        shipmentField.readOnly = true;
        shipmentField.disabled = true;
    }

    const pickupInput = document.getElementById("editReservationPickup");
    const destinationInput = document.getElementById(
        "editReservationDestination",
    );

    if (pickupInput) {
        pickupInput.value = getRowText(row, ".reservation-pickup");
        const pickupHospitalId = getRowData(row, "pickupHospitalId");
        if (pickupHospitalId) {
            pickupInput.dataset.facilityId = pickupHospitalId;
        } else {
            delete pickupInput.dataset.facilityId;
            delete pickupInput.dataset.latitude;
            delete pickupInput.dataset.longitude;
        }
    }
    if (destinationInput) {
        destinationInput.value = getRowText(row, ".reservation-destination");
        const destinationHospitalId = getRowData(row, "destinationHospitalId");
        if (destinationHospitalId) {
            destinationInput.dataset.facilityId = destinationHospitalId;
        } else {
            delete destinationInput.dataset.facilityId;
            delete destinationInput.dataset.latitude;
            delete destinationInput.dataset.longitude;
        }
    }
    setValue("editReservationDate", getRowData(row, "scheduleDate"));
    setValue("editReservationTime", getRowData(row, "scheduleTime"));
    setValue("editReservationPriority", getRowData(row, "priority"));
    if (["fleet_manager", "it_admin"].includes(getReservationEditRole())) {
        const currentStatus = getRowText(row, ".status-badge");
        setValue("editReservationStatus", currentStatus);
    }
    setValue("editReservationContact", getRowData(row, "contactNumber"));
    setValue("editReservationNotes", getRowData(row, "notes"));
    applyEditReservationEmergencyBehavior(reservationSettings);
    if (supplierPickup) {
        for (const id of ["editReservationNumber", "editReservationPickup", "editReservationDestination", "editReservationDate", "editReservationTime", "editReservationContact", "editReservationNotes"]) {
            form.querySelector(`#${id}`)?.setAttribute("readonly", "");
        }
        const priority = form.querySelector("#editReservationPriority");
        if (priority) priority.disabled = true;
    } else if (form.dataset.supplierPickup === "true") {
        for (const id of ["editReservationNumber", "editReservationPickup", "editReservationDestination", "editReservationDate", "editReservationTime", "editReservationContact", "editReservationNotes"]) {
            form.querySelector(`#${id}`)?.removeAttribute("readonly");
        }
        const priority = form.querySelector("#editReservationPriority");
        if (priority) priority.disabled = false;
        applyEditReservationEmergencyBehavior(reservationSettings);
    }
    form.dataset.supplierPickup = String(supplierPickup);
    if (getReservationEditRole() !== "department_head") {
        void loadEditReservationOptions(
            getRowData(row, "vehicleId"),
            getRowData(row, "driverId"),
        );
    }
  };

  openEditReservationModal = (row) => {
    modal.currentRow = row;
    populateEditReservationForm(row);
    applyReservationEditRbac();
    modal.classList.add("show");
    document.body.style.overflow = "hidden";
  };

  const closeEditReservationModal = () => {
    modal.classList.remove("show");
    document.body.style.overflow = "";
    modal.currentRow = null;
  };
  document.body.addEventListener("click", (event) => {
      const button = event.target.closest(".action-btn.edit-reservation");
      if (!button) {
          return;
      }
      const row = button.closest("tr");
      if (!row) {
          return;
      }
      if (!canEditReservations()) {
          window.showToast(
              "You do not have permission to edit this reservation.",
              "error",
          );
          return;
      }
      const role = getReservationEditRole();
      const status = row.dataset.status?.trim() || "";
      /*
       * Department Head:
       * Only Pending reservations can actually be opened.
       * The Edit button remains visible for non-Pending rows
       * so the user receives a clear status message.
       */
      if (role === "department_head" && status !== "Pending") {
          window.showToast(
              "Department Head can only edit Pending reservations.",
              "error",
          );
          return;
      }
      openEditReservationModal(row);
  });
  document
    .getElementById("closeEditReservationModal")
    ?.addEventListener("click", closeEditReservationModal);
  document
    .getElementById("cancelEditReservation")
    ?.addEventListener("click", closeEditReservationModal);
  modal.addEventListener("click", (event) => {
    if (event.target === modal) {
      closeEditReservationModal();
    }
  });
  document.addEventListener("keydown", (event) => {
    if (event.key === "Escape" && modal.classList.contains("show")) {
      closeEditReservationModal();
    }
  });

  const form = document.getElementById("editReservationForm");
  const editReservationType = document.getElementById("editReservationType");
  ["editReservationDate", "editReservationTime"].forEach((id) => {
      const field = document.getElementById(id);
      if (!field || field.dataset.eligibilityInitialized === "true") return;
      field.dataset.eligibilityInitialized = "true";
      field.addEventListener("change", () => {
          clearTimeout(editReservationEligibilityTimer);
          editReservationEligibilityTimer = setTimeout(() => {
              const vehicleSelect = document.getElementById(
                  "editReservationVehicle",
              );
              const driverSelect = document.getElementById(
                  "editReservationDriver",
              );
              void loadEditReservationOptions(
                  vehicleSelect?.value || null,
                  driverSelect?.value || null,
              );
          }, 250);
      });
  });
  const editCapabilityFields = document.getElementById(
      "editReservationRequiredCapabilities",
  );
  if (
      editCapabilityFields &&
      editCapabilityFields.dataset.eligibilityInitialized !== "true"
  ) {
      editCapabilityFields.dataset.eligibilityInitialized = "true";
      editCapabilityFields.addEventListener("change", () => {
          const vehicleSelect = document.getElementById(
              "editReservationVehicle",
          );
          const driverSelect = document.getElementById(
              "editReservationDriver",
          );
          void loadEditReservationOptions(
              vehicleSelect?.value || null,
              driverSelect?.value || null,
          );
      });
  }
  if (
      editReservationType &&
      editReservationType.dataset.behaviorInitialized !== "true"
  ) {
      editReservationType.dataset.behaviorInitialized = "true";
      editReservationType.addEventListener("change", async () => {
          applyEditReservationPatientRequirement();
          applyEditReservationLogisticsVisibility();
          applyEditReservationEmergencyBehavior(reservationSettings);
          const vehicleSelect = document.getElementById(
              "editReservationVehicle",
          );
          const driverSelect = document.getElementById(
              "editReservationDriver",
          );
          await loadEditReservationOptions(
              vehicleSelect?.value || null,
              driverSelect?.value || null,
          );
      });
  }
  if (form && !form.dataset.editReservationFormInitialized) {
    form.dataset.editReservationFormInitialized = "true";

    form.addEventListener("submit", async (event) => {
      event.preventDefault();

      if (!modal.currentRow) return;

      clearAllReservationErrors(form);

      const reservationNumber = document.getElementById("editReservationNumber");
      const reservationPatient = document.getElementById("editReservationPatient");
      const reservationType = document.getElementById("editReservationType");
      const reservationVehicle = document.getElementById("editReservationVehicle");
      const reservationDriver = document.getElementById("editReservationDriver");
      const reservationPickup = document.getElementById("editReservationPickup");
      const reservationDestination = document.getElementById("editReservationDestination");
      const reservationDate = document.getElementById("editReservationDate");
      const reservationTime = document.getElementById("editReservationTime");
      const reservationPriority = document.getElementById("editReservationPriority");
      const reservationContact = document.getElementById("editReservationContact");

      let firstInvalid = null;
      let isValid = true;

      const role = getReservationEditRole();
      const isOperationalEditor = role === "dispatcher";
      if (
          isOperationalEditor &&
          (!reservationNumber ||
              !reservationNumber.value.trim() ||
              reservationNumber.value.trim().length < 5)
      ) {
          showReservationFieldError(
              reservationNumber,
              "Reservation Number must be at least 5 characters.",
          );
          if (!firstInvalid) {
              firstInvalid = reservationNumber;
          }
          isValid = false;
      }

      const requiresPatientName = reservationPatient?.form?.dataset.clinical1ReferenceBased !== "true" && [
          "emergency_response",
          "patient_transfer",
          "laboratory_specimen_transport",
          "Patient Transport",
          "Emergency Transfer",
          "Medical Appointment",
          "Laboratory Transport",
      ].includes(reservationType?.value);
      if (
          requiresPatientName &&
          (!reservationPatient || !reservationPatient.value.trim())
      ) {
          showReservationFieldError(
              reservationPatient,
              "Patient Name is required.",
          );
          if (!firstInvalid) {
              firstInvalid = reservationPatient;
          }
          isValid = false;
      }

      if (!reservationType || !reservationType.value) {
        showReservationFieldError(reservationType, "Request Type is required.");
        if (!firstInvalid) firstInvalid = reservationType;
        isValid = false;
      }
      /*
      if (
          isOperationalEditor &&
          (!reservationVehicle || !reservationVehicle.value)
      ) {
          showReservationFieldError(reservationVehicle, "Vehicle is required.");
          if (!firstInvalid) firstInvalid = reservationVehicle;
          isValid = false;
      }

      if (
          isOperationalEditor &&
          (!reservationDriver || !reservationDriver.value)
      ) {
          showReservationFieldError(reservationDriver, "Driver is required.");
          if (!firstInvalid) firstInvalid = reservationDriver;
          isValid = false;
      }
      */
      if (!reservationPickup || !reservationPickup.value.trim()) {
        showReservationFieldError(
          reservationPickup,
          "Pickup Location is required.",
        );
        if (!firstInvalid) firstInvalid = reservationPickup;
        isValid = false;
      }

      if (!reservationDestination || !reservationDestination.value.trim()) {
        showReservationFieldError(
          reservationDestination,
          "Destination is required.",
        );
        if (!firstInvalid) firstInvalid = reservationDestination;
        isValid = false;
      }

      if (!reservationDate || !reservationDate.value) {
        showReservationFieldError(reservationDate, "Schedule Date is required.");
        if (!firstInvalid) firstInvalid = reservationDate;
        isValid = false;
      } else {
        if (
            reservationDate.value &&
            reservationDate.min &&
            reservationDate.value < reservationDate.min
        ) {
            showReservationFieldError(
                reservationDate,
                reservationSettings.allowSameDay
                    ? "Schedule Date cannot be in the past."
                    : "Same-day reservations are disabled. Please select a future date.",
            );
            if (!firstInvalid) {
                firstInvalid = reservationDate;
            }
            isValid = false;
        }
        if (
            reservationDate.value &&
            reservationDate.max &&
            reservationDate.value > reservationDate.max
        ) {
            showReservationFieldError(
                reservationDate,
                `Reservation cannot be scheduled more than ${reservationSettings.maxAdvanceDays} days in advance.`,
            );
            if (!firstInvalid) {
                firstInvalid = reservationDate;
            }
            isValid = false;
        }
      }

      if (!reservationTime || !reservationTime.value) {
        showReservationFieldError(reservationTime, "Schedule Time is required.");
        if (!firstInvalid) firstInvalid = reservationTime;
        isValid = false;
      }

      if (!reservationPriority || !reservationPriority.value) {
        showReservationFieldError(reservationPriority, "Priority is required.");
        if (!firstInvalid) firstInvalid = reservationPriority;
        isValid = false;
      }

      if (
        reservationContact &&
        reservationContact.value.trim() &&
        !/^[0-9+\-() ]+$/.test(reservationContact.value.trim())
      ) {
        showReservationFieldError(
          reservationContact,
          "Contact Number can only contain numbers, +, -, spaces, and parentheses.",
        );
        if (!firstInvalid) firstInvalid = reservationContact;
        isValid = false;
      }

      if (!isValid) {
        if (firstInvalid) firstInvalid.focus();
        return;
      }

      const row = modal.currentRow;
      const reservationId = row.dataset.id;

      let formData = {
          patient_name: reservationPatient.value.trim(),
          request_type: reservationType.value,
          pickup_location: reservationPickup.value.trim(),
          pickup_hospital_id: reservationPickup.dataset.facilityId || null,
          destination: reservationDestination.value.trim(),
          destination_hospital_id:
              reservationDestination.dataset.facilityId || null,
          schedule_date: reservationDate.value,
          schedule_time: reservationTime.value,
          priority: reservationPriority.value,
          required_capabilities:
              window.ReservationCapabilityFields?.selected(
                  "editReservationRequiredCapabilities",
              ) || [],
          contact_number: reservationContact?.value.trim() || "",
          notes:
              document.getElementById("editReservationNotes")?.value.trim() ||
              "",
      };
      if (["fleet_manager", "it_admin"].includes(role)) {
          formData = {
              reservation_number: reservationNumber.value.trim(),
              ...formData,
              vehicle_id: reservationVehicle.value || null,
              driver_id: reservationDriver.value || null,
          };
      }
      if (role === "dispatcher") {
          formData = {
              reservation_number: reservationNumber.value.trim(),
              ...formData,
              vehicle_id: reservationVehicle.value || null,
              driver_id: reservationDriver.value || null,
          };
      }

      try {
          const response = await fetch(`/reservation/${reservationId}`, {
              method: "PUT",

              headers: {
                  "Content-Type": "application/json",
                  "Accept": "application/json",
                  "X-CSRF-TOKEN":
                      document.querySelector(
                          'meta[name="csrf-token"]'
                      ).content,
              },

              body: JSON.stringify(formData),
          });

          const data = await response.json();

          if (response.status === 422) {
              const errors = data.errors;

              const firstError = errors
                  ? Object.values(errors).flat()[0]
                  : null;

              window.showToast(
                  firstError ||
                      data.message ||
                      "Please check the reservation information.",
                  "error"
              );

              return;
          }

          if (!response.ok) {
              throw new Error(
                  data.message || "Failed to update reservation."
              );
          }

          if (data.success) {
              await loadReservations();

              closeEditReservationModal();

              window.showToast(
                  data.message || "Reservation updated successfully.",
                  "success"
              );
          }

      } catch (error) {
          window.showToast(
              error.message || "Failed to update reservation.",
              "error"
          );
      }

      //closeEditReservationModal();

      //if (typeof showToast === "function") {
      //  showToast("Reservation updated successfully.", "success");
      //}
    });
  }
}

document.addEventListener("DOMContentLoaded", async () => {
    await initEditReservationModal();
});
