/* ==========================================
   HIMS Fleet - Dispatch Table

   Purpose:
   - Load Dispatch records from Laravel/MySQL
   - Display final planned route from RoutePlan
   - Display actual Dispatch schedule
   - Preserve existing filters / pagination / bulk tools
========================================== */

let dispatchLiveUpdateInterval = null;
let dispatchLiveUpdateRunning = false;

document.addEventListener("DOMContentLoaded", async () => {
    await loadDispatches();
    startDispatchLiveUpdates();
});

document.addEventListener("DOMContentLoaded", () => {
    const showArchived = document.getElementById("showArchivedDispatches");
    showArchived?.addEventListener("change", async () => {
        await loadDispatches();
    });
});

async function loadDispatches() {
    try {
        const showArchived =
            document.getElementById("showArchivedDispatches")?.checked === true;
        const url = showArchived ? "/dispatch?show_archived=1" : "/dispatch";
        const response = await fetch(url, {
            headers: {
                Accept: "application/json",
                "X-Requested-With": "XMLHttpRequest",
            },
            credentials: "same-origin",
            cache: "no-store",
        });
        let data = {};
        try {
            data = await response.json();
        } catch (error) {
            data = {};
        }
        if (!response.ok) {
            throw new Error(data.message || "Failed to load dispatches.");
        }
        const dispatches = Array.isArray(data.dispatches)
            ? data.dispatches
            : [];
        renderDispatchTable(dispatches);
        if (typeof updateDispatchStatistics === "function") {
            updateDispatchStatistics(dispatches);
        }
        if (typeof refreshDispatchPagination === "function") {
            refreshDispatchPagination();
        }
        updateDispatchBulkSelectionVisibility();
        return dispatches;
    } catch (error) {
        console.error("Error loading dispatches:", error);
        const tableBody = document.getElementById("dispatchTableBody");
        if (tableBody) {
            tableBody.innerHTML = `
                <tr>
                    <td colspan="11">
                        Unable to load dispatch records.
                    </td>
                </tr>
            `;
        }
        if (typeof showToast === "function") {
            showToast(
                error.message || "Unable to load dispatch records.",
                "error",
            );
        }
        return [];
    }
}

function startDispatchLiveUpdates() {
    if (dispatchLiveUpdateInterval) {
        return;
    }
    dispatchLiveUpdateInterval = window.setInterval(async () => {
        if (document.hidden) {
            return;
        }
        if (dispatchLiveUpdateRunning) {
            return;
        }
        dispatchLiveUpdateRunning = true;
        try {
            await loadDispatches();
        } catch (error) {
            console.error("Dispatch live update failed:", error);
        } finally {
            dispatchLiveUpdateRunning = false;
        }
    }, 10000);
}

/* ==========================================
   RELATIONSHIP HELPERS
========================================== */

function getDispatchRoutePlan(reservation) {
    return reservation?.route_plan || reservation?.routePlan || null;
}

function getDispatchPriorityClass(priority) {
    const normalizedPriority = String(priority || "").trim().toLowerCase();
    if (normalizedPriority === "emergency") return "status-chip--danger";
    if (normalizedPriority === "urgent") return "status-chip--warning";
    if (normalizedPriority === "routine") return "status-chip--info";
    return "status-chip--neutral";
}

function getDispatchTableVehicleLabel(vehicle) {
    if (!vehicle) {
        return "Unassigned";
    }

    const brandModel = [vehicle.brand, vehicle.model]
        .filter(Boolean)
        .map((value) => String(value).trim())
        .filter(Boolean)
        .join(" ")
        .trim();

    const vehicleType = String(
        vehicle.vehicle_type || vehicle.type || "",
    ).trim();

    if (brandModel && vehicleType) {
        return `${brandModel} - ${vehicleType}`;
    }

    if (brandModel) {
        return brandModel;
    }

    if (vehicleType) {
        return vehicleType;
    }

    return (
        vehicle.vehicle_name ||
        vehicle.name ||
        vehicle.plate_number ||
        "Unassigned"
    );
}

function getDispatchTableDriverLabel(driver) {
    if (!driver) {
        return "Unassigned";
    }

    const fullName = [driver.first_name, driver.last_name]
        .filter(Boolean)
        .map((value) => String(value).trim())
        .filter(Boolean)
        .join(" ")
        .trim();

    return fullName || driver.name || "Unassigned";
}

/* ==========================================
   STATUS CLASS
========================================== */

function getDispatchStatusClass(status) {
    const value = String(status || "")
        .trim()
        .toLowerCase()
        .replace(/[\s-]+/g, "");

    if (value === "pending") {
        return "pending";
    }

    if (value === "assigned") {
        return "scheduled";
    }

    if (value === "enroute") {
        return "trip";
    }

    if (value === "arrived") {
        return "trip";
    }

    if (value === "completed") {
        return "completed";
    }

    if (value === "cancelled") {
        return "cancelled";
    }

    return "out";
}

/* ==========================================
   SCHEDULE FORMATTER
========================================== */

function formatDispatchSchedule(date, time) {
    if (!date) {
        return "—";
    }
    const cleanDate = String(date).slice(0, 10);
    const cleanTime = String(time || "").slice(0, 5);
    const iso = cleanTime ? `${cleanDate}T${cleanTime}` : `${cleanDate}T00:00`;
    const parsed = new Date(iso);
    if (Number.isNaN(parsed.getTime())) {
        return "—";
    }
    const datePart = parsed.toLocaleDateString(undefined, {
        month: "short",
        day: "numeric",
        year: "numeric",
    });
    if (!cleanTime) {
        return datePart;
    }
    const timePart = parsed.toLocaleTimeString(undefined, {
        hour: "numeric",
        minute: "2-digit",
        hour12: true,
    });

    return `${datePart}, ${timePart}`;
}

function updateDispatchBulkSelectionVisibility() {
    const selectAll = document.getElementById("selectAllDispatches");
    const toolbar = document.getElementById("dispatchBulkToolbar");
    const showArchived =
        document.getElementById("showArchivedDispatches")?.checked === true;
    if (selectAll) {
        selectAll.hidden = showArchived;
        selectAll.checked = false;
        selectAll.indeterminate = false;
    }
    if (showArchived) {
        if (typeof clearDispatchSelection === "function") {
            clearDispatchSelection();
        }
        if (toolbar) {
            toolbar.classList.remove("show");
        }
    }
}

function escapeDispatchHtml(value) {
    return String(value == null ? "" : value)
        .replace(/&/g, "&amp;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;")
        .replace(/"/g, "&quot;")
        .replace(/'/g, "&#039;");
}

function renderDispatchTable(dispatches) {
    const tableBody = document.getElementById("dispatchTableBody");

    if (!tableBody) {
        return;
    }

    const role = window.FleetRBAC?.getRole?.() || window.FLEET_RBAC?.role || "";
    const canUpdate =
        window.FleetRBAC?.hasPermission?.("dispatch", "canUpdate") === true;
    const canCompletePreTrip = window.FLEET_RBAC?.dispatch?.canCompletePreTrip === true;
    const canCompletePostTrip = window.FLEET_RBAC?.dispatch?.canCompletePostTrip === true;
    const canArchive =
        window.FleetRBAC?.hasPermission?.("dispatch", "canArchive") === true;
    const canBulkArchive =
        window.FleetRBAC?.hasPermission?.("dispatch", "canBulkArchive") ===
        true;
    const canRestore =
        window.FleetRBAC?.hasPermission?.("dispatch", "canRestore") === true;
    const canReviewReassignment =
        window.FLEET_RBAC?.dispatch?.canReviewReassignment === true ||
        window.FleetRBAC?.hasPermission?.(
            "dispatch",
            "canReviewReassignment",
        ) === true;

    if (!Array.isArray(dispatches) || dispatches.length === 0) {
        tableBody.innerHTML = "";
        if (typeof applyDispatchFilters === "function") {
            applyDispatchFilters({
                resetPage: false,
            });
        }
        if (typeof refreshDispatchBulkState === "function") {
            refreshDispatchBulkState();
        }
        if (typeof initDispatchPagination === "function") {
            initDispatchPagination();
        }
        if (typeof refreshDispatchPagination === "function") {
            refreshDispatchPagination({
                reset: false,
            });
        } else if (typeof updateDispatchPagination === "function") {
            updateDispatchPagination();
        }
        return;
    }

    let html = "";

    dispatches.forEach((dispatch) => {
        const reservation = dispatch.reservation || {};
        const routePlan = getDispatchRoutePlan(reservation);
        const vehicle = reservation.vehicle || null;
        const driver = reservation.driver || null;
        const patientName = reservation.patient_name || "N/A";
        const requestType =
            reservation.request_type_label || reservation.request_type || "N/A";
        const reservationNumber = reservation.reservation_number || "N/A";
        const vehicleText = getDispatchTableVehicleLabel(vehicle);
        const driverText = getDispatchTableDriverLabel(driver);
        const pickup = routePlan?.origin || reservation.pickup_location || "";
        const destination =
            routePlan?.destination || reservation.destination || "";
        const scheduleDate = String(
            dispatch.dispatch_date || routePlan?.departure_date || "",
        ).slice(0, 10);
        const scheduleTime = String(
            dispatch.departure_time || routePlan?.departure_time || "",
        ).slice(0, 5);
        const priority =
            reservation.priority_label || reservation.priority || routePlan?.priority || "";
        const status = String(dispatch.trip_status || "Pending").trim();
        const openReassignment = Array.isArray(dispatch.reassignments)
            ? dispatch.reassignments.find(
                  (item) =>
                      String(item?.status || "")
                          .trim()
                          .toLowerCase() === "requested",
              )
            : null;
        const remarks = dispatch.remarks || "";
        const contact = reservation.contact_number || "";
        const statusClass = getDispatchStatusClass(status);
        const canEdit = canUpdate && !dispatch.archived_at;
        const isLifecycleLocked = ["Completed", "Cancelled"].includes(status);
        const isArchived = Boolean(dispatch.archived_at);
        //const canArchiveThisDispatch = canArchive && !isArchived;
        const safeDispatchNumber = escapeDispatchHtml(
            dispatch.dispatch_number || "N/A",
        );
        const safeReservationNumber = escapeDispatchHtml(reservationNumber);
        const safePatientName = escapeDispatchHtml(patientName);
        const safeRequestType = escapeDispatchHtml(requestType);
        const safeVehicleText = escapeDispatchHtml(vehicleText);
        const safeDriverText = escapeDispatchHtml(driverText);
        const safePickup = escapeDispatchHtml(pickup);
        const safeDestination = escapeDispatchHtml(destination);
        const safePriority = escapeDispatchHtml(priority || "—");
        const safeStatus = escapeDispatchHtml(status);
        const safeSchedule = escapeDispatchHtml(
            formatDispatchSchedule(scheduleDate, scheduleTime),
        );
        const capabilityAdvisory = reservation.dispatch_capability_advisory;
        const driverAdvisory = reservation.dispatch_driver_advisory;
        const capabilityWarning = capabilityAdvisory?.state === "warning";
        const driverWarning = driverAdvisory?.state === "warning";

        html += `
                <tr
                    data-id="${escapeDispatchHtml(dispatch.id)}"
                    data-dispatch-number="${safeDispatchNumber}"
                    data-reservation-number="${safeReservationNumber}"
                    data-patient="${safePatientName}"
                    data-request-type="${safeRequestType}"
                    data-pickup="${safePickup}"
                    data-destination="${safeDestination}"
                    data-schedule-date="${escapeDispatchHtml(scheduleDate)}"
                    data-schedule-time="${escapeDispatchHtml(scheduleTime)}"
                    data-priority="${safePriority}"
                    data-status="${safeStatus}"
                    data-contact="${escapeDispatchHtml(contact)}"
                    data-notes="${escapeDispatchHtml(remarks)}"
                    data-archived-at="${escapeDispatchHtml(
                        dispatch.archived_at || "",
                    )}"
                >
                    <!-- Checkbox -->
                    <td>
                        ${
                            canBulkArchive && !dispatch.archived_at
                                ? `
                                    <input
                                        type="checkbox"
                                        class="dispatch-checkbox"
                                        data-id="${escapeDispatchHtml(dispatch.id)}"
                                        aria-label="Select ${safeDispatchNumber}"
                                    >
                                `
                                : ""
                        }
                    </td>

                    <!-- Dispatch Number -->
                    <td>
                        <span class="dispatch-number">
                            ${safeDispatchNumber}
                        </span>
                    </td>

                    <!-- Reservation Number -->
                    <td>
                        <span class="dispatch-reservation-number">
                            ${safeReservationNumber}
                        </span>
                    </td>

                    <!-- Patient -->
                    <td>
                        <div class="dispatch-patient-info">

                            <div class="dispatch-patient-name">
                                ${safePatientName}
                            </div>

                            <div class="dispatch-request-type">
                                ${safeRequestType}
                            </div>

                        </div>
                    </td>

                    <!-- Vehicle -->
                    <td>
                        <div class="vehicle-info">

                            <span class="dispatch-vehicle">
                                ${safeVehicleText}
                            </span>
                            ${
                                capabilityWarning
                                    ? `<small class="text-danger">${escapeDispatchHtml(capabilityAdvisory.label)}</small>`
                                    : ""
                            }

                        </div>
                    </td>

                    <!-- Driver -->
                    <td>
                        <span class="dispatch-driver">
                            ${safeDriverText}
                        </span>
                        ${
                            driverWarning
                                ? `<small class="text-danger">${escapeDispatchHtml(driverAdvisory.label)}</small>`
                                : ""
                        }
                    </td>

                    <!-- Final Planned Route -->
                    <td>
                        <span class="dispatch-route">
                            ${
                                pickup && destination
                                    ? `${safePickup} → ${safeDestination}`
                                    : "—"
                            }
                        </span>
                    </td>

                    <!-- Dispatch Schedule -->
                    <td>
                        <span class="dispatch-schedule">
                            ${safeSchedule}
                        </span>
                    </td>

                    <!-- Priority -->
                    <td>
                        <span class="status-chip dispatch-priority ${getDispatchPriorityClass(priority)}">
                            ${safePriority}
                        </span>
                    </td>

                    <!-- Status -->
                    <td>
                        <span class="status-badge ${statusClass}">
                            ${safeStatus}
                        </span>
                    </td>

                    <!-- Actions -->
                    <td>
                        <div class="action-buttons">
                            ${dispatch.clinic1_milestones_url
                                ? '<a class="btn-outline btn-sm" href="' + escapeDispatchHtml(dispatch.clinic1_milestones_url) + '">Clinic 1 milestones</a>'
                                : ''}
                            <button
                                type="button"
                                class="action-btn view-dispatch"
                                data-id="${escapeDispatchHtml(dispatch.id)}"
                                aria-label="View ${safeDispatchNumber}"
                                title="View Dispatch"
                            >
                                <i class="ph ph-eye" aria-hidden="true"></i>
                            </button>
                            ${
                                dispatch.pre_trip_checklist
                                    ? `
                                        <button type="button" class="action-btn"
                                            data-checklist-action="view" data-checklist-type="pre"
                                            data-checklist-id="${escapeDispatchHtml(dispatch.pre_trip_checklist.id)}"
                                            title="View Pre-Trip Checklist" aria-label="View pre-trip checklist">
                                            <i class="ph ph-clipboard-text" aria-hidden="true"></i>
                                        </button>`
                                    : canCompletePreTrip && !dispatch.archived_at && ["Pending", "Assigned"].includes(status)
                                      ? `
                                        <button type="button" class="action-btn"
                                            data-checklist-action="create" data-checklist-type="pre"
                                            data-dispatch-id="${escapeDispatchHtml(dispatch.id)}"
                                            data-vehicle-type="${escapeDispatchHtml(vehicle?.vehicle_type || "")}"
                                            data-powertrain-type="${escapeDispatchHtml(vehicle?.powertrain_type || "")}"
                                            data-capabilities="${escapeDispatchHtml((vehicle?.capabilities || []).map((capability) => capability.slug).join("|"))}"
                                            title="Complete Pre-Trip Checklist" aria-label="Complete pre-trip checklist">
                                            <i class="ph ph-clipboard" aria-hidden="true"></i>
                                        </button>`
                                      : ""
                            }
                            ${
                                dispatch.post_trip_checklist
                                    ? `
                                        <button type="button" class="action-btn"
                                            data-checklist-action="view" data-checklist-type="post"
                                            data-checklist-id="${escapeDispatchHtml(dispatch.post_trip_checklist.id)}"
                                            title="View Post-Trip Checklist" aria-label="View post-trip checklist">
                                            <i class="ph ph-clipboard-text" aria-hidden="true"></i>
                                        </button>`
                                    : canCompletePostTrip && !dispatch.archived_at && status === "Completed"
                                      ? `
                                        <button type="button" class="action-btn"
                                            data-checklist-action="create" data-checklist-type="post"
                                            data-dispatch-id="${escapeDispatchHtml(dispatch.id)}"
                                            data-powertrain-type="${escapeDispatchHtml(vehicle?.powertrain_type || "")}"
                                            title="Complete Post-Trip Checklist" aria-label="Complete post-trip checklist">
                                            <i class="ph ph-check-square" aria-hidden="true"></i>
                                        </button>`
                                      : ""
                            }
                            ${
                                canEdit && role !== "driver"
                                    ? `
                                        <button
                                            type="button"
                                            class="action-btn edit-dispatch"
                                            data-id="${escapeDispatchHtml(dispatch.id)}"
                                            aria-label="Edit ${safeDispatchNumber}"
                                            title="${
                                                isLifecycleLocked
                                                    ? "Completed or Cancelled dispatches cannot be edited"
                                                    : "Edit Dispatch"
                                            }"
                                        >
                                            <i class="ph ph-pencil-simple" aria-hidden="true"></i>
                                        </button>
                                    `
                                    : ""
                            }
                            ${
                                role === "driver" &&
                                status === "Pending" &&
                                !openReassignment
                                    ? `
                                        <button
                                            type="button"
                                            class="action-btn accept-dispatch"
                                            data-id="${escapeDispatchHtml(dispatch.id)}"
                                            data-dispatch-number="${escapeDispatchHtml(dispatch.dispatch_number || "")}"
                                            aria-label="Accept ${safeDispatchNumber}"
                                            title="Accept Dispatch"
                                        >
                                            <i class="ph ph-check" aria-hidden="true"></i>
                                        </button>

                                        <button
                                            type="button"
                                            class="action-btn request-reassignment"
                                            data-id="${escapeDispatchHtml(dispatch.id)}"
                                            aria-label="Request reassignment for ${safeDispatchNumber}"
                                            title="Request Reassignment"
                                        >
                                            <i class="ph ph-arrows-left-right" aria-hidden="true"></i>
                                        </button>
                                    `
                                    : ""
                            }
                            ${
                                role === "driver" && !dispatch.clinic1_linked && status === "Assigned"
                                    ? `
                                        <button type="button" class="action-btn dispatch-start-trip"
                                            data-id="${escapeDispatchHtml(dispatch.id)}"
                                            aria-label="Start trip for ${safeDispatchNumber}" title="Start Trip">
                                            <i class="ph ph-play" aria-hidden="true"></i>
                                        </button>`
                                    : ""
                            }
                            ${
                                role === "driver" && !dispatch.clinic1_linked && status === "En Route"
                                    ? `
                                        <button type="button" class="action-btn dispatch-arrived"
                                            data-id="${escapeDispatchHtml(dispatch.id)}"
                                            aria-label="Mark ${safeDispatchNumber} arrived" title="Mark Arrived">
                                            <i class="ph ph-map-pin" aria-hidden="true"></i>
                                        </button>`
                                    : ""
                            }
                            ${
                                role === "driver" && !dispatch.clinic1_linked && status === "Arrived"
                                    ? `
                                        <button type="button" class="action-btn dispatch-complete"
                                            data-id="${escapeDispatchHtml(dispatch.id)}"
                                            aria-label="Complete ${safeDispatchNumber}" title="Complete Dispatch">
                                            <i class="ph ph-check-circle" aria-hidden="true"></i>
                                        </button>`
                                    : ""
                            }
                            ${
                                role === "dispatcher" && !dispatch.clinic1_linked &&
                                ["Pending", "Assigned", "En Route"].includes(status)
                                    ? `
                                        <button type="button" class="action-btn dispatch-cancel"
                                            data-id="${escapeDispatchHtml(dispatch.id)}"
                                            aria-label="Cancel ${safeDispatchNumber}" title="Cancel Dispatch">
                                            <i class="ph ph-x-circle" aria-hidden="true"></i>
                                        </button>`
                                    : ""
                            }
                            ${
                                canArchive && !isArchived
                                    ? `
                                        <button
                                            type="button"
                                            class="action-btn archive-dispatch"
                                            data-id="${escapeDispatchHtml(dispatch.id)}"
                                            aria-label="Archive ${safeDispatchNumber}"
                                            title="Archive Dispatch"
                                        >
                                            <i class="ph ph-archive" aria-hidden="true"></i>
                                        </button>
                                    `
                                    : ""
                            }
                            ${
                                canRestore && dispatch.archived_at
                                    ? `
                                        <button
                                            type="button"
                                            class="action-btn restore-dispatch"
                                            data-id="${escapeDispatchHtml(dispatch.id)}"
                                            aria-label="Restore ${safeDispatchNumber}"
                                            title="Restore Dispatch"
                                        >
                                            <i class="ph ph-arrow-counter-clockwise" aria-hidden="true"></i>
                                        </button>
                                    `
                                    : ""
                            }
                            ${
                                canReviewReassignment &&
                                openReassignment &&
                                status === "Pending"
                                    ? `
                                        <button
                                            type="button"
                                            class="action-btn btn-review-reassignment"
                                            data-id="${escapeDispatchHtml(openReassignment.id)}"
                                            data-dispatch-id="${escapeDispatchHtml(dispatch.id)}"
                                            aria-label="Review reassignment for ${safeDispatchNumber}"
                                            title="Review Reassignment Request"
                                        >
                                            <i class="ph ph-arrows-left-right" aria-hidden="true"></i>
                                        </button>
                                    `
                                    : ""
                            }
                            ${
                                role === "driver" &&
                                status === "Completed" &&
                                !dispatch.trip_log
                                    ? `
                                        <button
                                            type="button"
                                            class="action-btn submit-trip-log"
                                            data-dispatch="${escapeDispatchHtml(JSON.stringify(dispatch))}"
                                            aria-label="Submit Trip Log for ${safeDispatchNumber}"
                                            title="Submit Trip Log"
                                        >
                                            <i class="ph ph-notebook" aria-hidden="true"></i>
                                        </button>
                                    `
                                    : ""
                            }    
                            ${
                                ["dispatcher", "fleet_manager", "it_admin"].includes(role) &&
                                status === "Completed" &&
                                dispatch.trip_log
                                    ? `
                                        <button
                                            type="button"
                                            class="action-btn view-trip-log"
                                            data-id="${escapeDispatchHtml(dispatch.trip_log.id)}"
                                            aria-label="View Trip Log for ${safeDispatchNumber}"
                                            title="View Trip Log"
                                        >
                                            <i class="ph ph-notebook" aria-hidden="true"></i>
                                        </button>
                                    `
                                    : ""
                            }    
                        </div>
                    </td>

                </tr>
            `;
    });

    tableBody.innerHTML = html;

    if (typeof applyDispatchFilters === "function") {
        applyDispatchFilters({
            resetPage: false,
        });
    }
    if (typeof refreshDispatchBulkState === "function") {
        refreshDispatchBulkState();
    }
    if (typeof initDispatchPagination === "function") {
        initDispatchPagination();
    }

    updateDispatchBulkSelectionVisibility();
}
