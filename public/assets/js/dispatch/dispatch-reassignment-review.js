(function () {
    "use strict";

    const modalElement = document.getElementById("reassignmentReviewModal");

    if (!modalElement) {
        return;
    }

    /*
    |--------------------------------------------------------------------------
    | Bootstrap Modal
    |--------------------------------------------------------------------------
    */
    if (typeof bootstrap === "undefined" || !bootstrap.Modal) {
        console.error("Bootstrap Modal is not available.");
        return;
    }

    const modal = bootstrap.Modal.getOrCreateInstance(modalElement);

    /*
    |--------------------------------------------------------------------------
    | Review Form Elements
    |--------------------------------------------------------------------------
    */
    const reassignmentIdInput = document.getElementById("reviewReassignmentId");
    const dispatchNumberInput = document.getElementById("reviewDispatchNumber");
    const reservationNumberInput = document.getElementById(
        "reviewReservationNumber",
    );
    const currentDriverInput = document.getElementById("reviewCurrentDriver");
    const vehicleInput = document.getElementById("reviewVehicle");
    const reasonInput = document.getElementById("reviewReason");
    const newDriverSelect = document.getElementById("reviewNewDriver");
    const approveButton = document.getElementById("btnApproveReassignment");
    const rejectButton = document.getElementById("btnRejectReassignment");
    /*
    |--------------------------------------------------------------------------
    | Action Confirmation Modal
    |--------------------------------------------------------------------------
    */
    const actionConfirmModal = document.getElementById(
        "dispatchActionConfirmModal",
    );
    const actionConfirmIcon = document.getElementById(
        "dispatchActionConfirmIcon",
    );
    const actionConfirmTitle = document.getElementById(
        "dispatchActionConfirmTitle",
    );
    const actionConfirmMessage = document.getElementById(
        "dispatchActionConfirmMessage",
    );
    const actionConfirmCancel = document.getElementById(
        "dispatchActionConfirmCancel",
    );
    const actionConfirmConfirm = document.getElementById(
        "dispatchActionConfirmConfirm",
    );
    let pendingConfirmationAction = null;

    /*
    |--------------------------------------------------------------------------
    | Available Pairs Loading
    |--------------------------------------------------------------------------
    */
    const reviewPairsLoading = document.getElementById("reviewPairsLoading");

    /*
    |--------------------------------------------------------------------------
    | State
    |--------------------------------------------------------------------------
    */
    let currentReassignment = null;
    let currentDispatch = null;

    /*
    |--------------------------------------------------------------------------
    | CSRF
    |--------------------------------------------------------------------------
    */
    function getCsrfToken() {
        return (
            document
                .querySelector('meta[name="csrf-token"]')
                ?.getAttribute("content") || ""
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Message
    |--------------------------------------------------------------------------
    */
    function showMessage(message, type = "success") {
        if (typeof window.showToast === "function") {
            window.showToast(message, type);

            return;
        }

        console.error(message);
    }

    /*
    |--------------------------------------------------------------------------
    | Loading State
    |--------------------------------------------------------------------------
    */
    function setLoading(button, loading, loadingText) {
        if (!button) {
            return;
        }

        if (loading) {
            button.dataset.originalHtml = button.innerHTML;

            button.disabled = true;

            button.innerHTML = `
                <span
                    class="spinner-border spinner-border-sm me-1"
                    role="status"
                    aria-hidden="true"
                ></span>
                ${escapeHtml(loadingText)}
            `;
        } else {
            button.disabled = false;

            if (button.dataset.originalHtml) {
                button.innerHTML = button.dataset.originalHtml;

                delete button.dataset.originalHtml;
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | HTML Escape
    |--------------------------------------------------------------------------
    */
    function escapeHtml(value) {
        return String(value ?? "")
            .replace(/&/g, "&amp;")
            .replace(/</g, "&lt;")
            .replace(/>/g, "&gt;")
            .replace(/"/g, "&quot;")
            .replace(/'/g, "&#039;");
    }

    /*
    |--------------------------------------------------------------------------
    | Driver Name
    |--------------------------------------------------------------------------
    */
    function getDriverName(driver) {
        if (!driver) {
            return "Unassigned";
        }

        const fullName = [driver.first_name, driver.last_name]
            .filter(Boolean)
            .map((value) => String(value).trim())
            .filter(Boolean)
            .join(" ")
            .trim();

        if (fullName) {
            return fullName;
        }

        if (driver.user?.name) {
            return driver.user.name;
        }

        if (driver.driver_name) {
            return driver.driver_name;
        }

        if (driver.name) {
            return driver.name;
        }

        return "Unknown Driver";
    }

    /*
    |--------------------------------------------------------------------------
    | Vehicle Name
    |--------------------------------------------------------------------------
    */
    function getVehicleName(vehicle) {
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

    /*
    |--------------------------------------------------------------------------
    | Normalize Dispatch Response
    |--------------------------------------------------------------------------
    */
    function normalizeDispatchResponse(payload) {
        return payload?.dispatch || payload?.data || payload || null;
    }

    /*
    |--------------------------------------------------------------------------
    | Normalize Driver ID
    |--------------------------------------------------------------------------
    */
    function getDriverId(driver) {
        return driver?.driver_id ?? driver?.id ?? null;
    }

    /*
    |--------------------------------------------------------------------------
    | Normalize Driver Name
    |--------------------------------------------------------------------------
    */
    function normalizeDriver(driver) {
        const driverId = getDriverId(driver);

        if (!driverId) {
            return null;
        }

        return {
            ...driver,

            driver_id: driverId,

            driver_name:
                driver?.driver_name || driver?.name || getDriverName(driver),
        };
    }

    /*
    |--------------------------------------------------------------------------
    | Reset Modal
    |--------------------------------------------------------------------------
    */
    function resetModal() {
        currentReassignment = null;
        currentDispatch = null;

        if (reassignmentIdInput) {
            reassignmentIdInput.value = "";
        }

        if (dispatchNumberInput) {
            dispatchNumberInput.value = "";
        }

        if (reservationNumberInput) {
            reservationNumberInput.value = "";
        }

        if (currentDriverInput) {
            currentDriverInput.value = "";
        }

        if (vehicleInput) {
            vehicleInput.value = "";
        }

        if (reasonInput) {
            reasonInput.value = "";
        }

        if (newDriverSelect) {
            newDriverSelect.innerHTML = `
                <option value="">
                    Loading available vehicle and driver combinations...
                </option>
            `;
        }

        if (approveButton) {
            approveButton.disabled = true;
        }

        if (rejectButton) {
            rejectButton.disabled = false;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | GET Dispatch
    |--------------------------------------------------------------------------
    */
    async function fetchDispatch(dispatchId) {
        const response = await fetch(
            `/dispatch/${encodeURIComponent(dispatchId)}`,
            {
                method: "GET",

                headers: {
                    Accept: "application/json",

                    "X-Requested-With": "XMLHttpRequest",
                },

                credentials: "same-origin",

                cache: "no-store",
            },
        );

        let payload = {};

        try {
            payload = await response.json();
        } catch (error) {
            payload = {};
        }

        if (!response.ok) {
            throw new Error(
                payload?.message || "Unable to load dispatch details.",
            );
        }

        const dispatch = normalizeDispatchResponse(payload);

        if (!dispatch) {
            throw new Error("Dispatch data was not returned by the server.");
        }

        return dispatch;
    }

    /*
    |--------------------------------------------------------------------------
    | GET Available Vehicle + Driver Pairs
    |--------------------------------------------------------------------------
    */
    async function fetchAvailableReassignmentPairs(reassignmentId) {
        const response = await fetch(
            `/dispatch/reassignments/${encodeURIComponent(
                reassignmentId,
            )}/available-pairs`,
            {
                method: "GET",

                headers: {
                    Accept: "application/json",
                    "X-Requested-With": "XMLHttpRequest",
                },

                credentials: "same-origin",
                cache: "no-store",
            },
        );

        let payload = {};

        try {
            payload = await response.json();
        } catch (error) {
            payload = {};
        }

        if (!response.ok) {
            throw new Error(
                payload?.message ||
                    "Unable to load available vehicle and driver combinations.",
            );
        }

        return {
            current_vehicle_id:
                payload?.current_vehicle_id || null,

            current_driver_id:
                payload?.current_driver_id || null,

            pairs: Array.isArray(payload?.pairs)
                ? payload.pairs
                : [],
        };
    }

    /*
    |--------------------------------------------------------------------------
    | Find Reassignment
    |--------------------------------------------------------------------------
    */
    function findReassignment(dispatch, reassignmentId) {
        const reassignments = Array.isArray(dispatch?.reassignments)
            ? dispatch.reassignments
            : [];

        return (
            reassignments.find(
                (item) => String(item?.id) === String(reassignmentId),
            ) || null
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Render Review Details
    |--------------------------------------------------------------------------
    */
    function renderReviewDetails(dispatch, reassignment) {
        const reservation = dispatch?.reservation || {};

        const currentDriver = reservation?.driver || null;

        const vehicle = reservation?.vehicle || null;

        if (reassignmentIdInput) {
            reassignmentIdInput.value = reassignment?.id || "";
        }

        if (dispatchNumberInput) {
            dispatchNumberInput.value = dispatch?.dispatch_number || "—";
        }

        if (reservationNumberInput) {
            reservationNumberInput.value =
                reservation?.reservation_number || "—";
        }

        if (currentDriverInput) {
            currentDriverInput.value = getDriverName(currentDriver);
        }

        if (vehicleInput) {
            vehicleInput.value = getVehicleName(vehicle);
        }

        if (reasonInput) {
            reasonInput.value = reassignment?.reason || "No reason provided.";
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Render Vehicle + Driver Options
    |--------------------------------------------------------------------------
    |
    | Only server-provided available pairs are listed. The dispatcher chooses
    | one, and the approval endpoint revalidates it before saving.
    |
    */
    function renderDriverOptions(availablePairs, currentDriverId) {
        if (!newDriverSelect) {
            return;
        }

        const pairMap = new Map();

        (Array.isArray(availablePairs) ? availablePairs : []).forEach((pair) => {
            const vehicleId = pair?.vehicle_id ?? null;
            const driverId = pair?.driver_id ?? null;

            if (!vehicleId || !driverId) {
                return;
            }

            if (currentDriverId && Number(driverId) === Number(currentDriverId)) {
                return;
            }

            const key = `${vehicleId}:${driverId}`;

            if (!pairMap.has(key)) {
                pairMap.set(key, {
                    vehicle_id: vehicleId,
                    vehicle_label: pair?.vehicle_label || "Unknown Vehicle",
                    driver_id: driverId,
                    driver_name: pair?.driver_name || "Unknown Driver",
                    // Fail closed: only a pair the server marked selectable can be chosen.
                    selectable: pair?.pair_selectable === true,
                    reason:
                        (Array.isArray(pair?.unavailable_reasons) &&
                            pair.unavailable_reasons[0]) ||
                        "Does not meet the dispatch requirements.",
                });
            }
        });

        const pairs = Array.from(pairMap.values());

        newDriverSelect.innerHTML = `
            <option value="">
                Select vehicle and driver
            </option>
        `;

        if (pairs.length === 0) {
            newDriverSelect.innerHTML = `
                <option value="">
                    No available vehicle and driver combination
                </option>
            `;

            if (approveButton) {
                approveButton.disabled = true;
            }

            return;
        }

        if (!pairs.some((pair) => pair.selectable)) {
            newDriverSelect.innerHTML = `
                <option value="">
                    No eligible vehicle and driver combination
                </option>
            `;
        }

        pairs.forEach((pair) => {
            const option = document.createElement("option");

            option.value = String(pair.driver_id);
            option.textContent = `${pair.vehicle_label} - ${pair.driver_name}`;

            if (pair.selectable) {
                option.dataset.vehicleId = String(pair.vehicle_id);
                option.dataset.driverId = String(pair.driver_id);
            } else {
                option.value = "";
                option.disabled = true;
                option.dataset.ineligible = "true";
                option.textContent += ` (Not eligible: ${pair.reason})`;
            }

            newDriverSelect.appendChild(option);
        });

        const selectedOption = newDriverSelect.selectedOptions?.[0];

        if (approveButton) {
            approveButton.disabled =
                !selectedOption?.dataset?.vehicleId ||
                !selectedOption?.dataset?.driverId;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Open Review
    |--------------------------------------------------------------------------
    */
    async function openReview(reassignmentId, dispatchId) {
        resetModal();

        modal.show();

        if (reviewPairsLoading) {
            reviewPairsLoading.hidden = false;
        }

        try {
            const [dispatch, availablePairsResponse] =
                await Promise.all([
                    fetchDispatch(dispatchId),
                    fetchAvailableReassignmentPairs(reassignmentId).catch(
                        (error) => {
                            console.warn(
                                "Available vehicle and driver pairs unavailable:",
                                error,
                            );

                            return {
                                current_vehicle_id: null,
                                current_driver_id: null,
                                pairs: [],
                                error: error?.message || null,
                            };
                        },
                    ),
                ]);

            /*
            |--------------------------------------------------------------------------
            | Validate Dispatch
            |--------------------------------------------------------------------------
            */
            if (!dispatch) {
                throw new Error("Dispatch details were not found.");
            }

            /*
            |--------------------------------------------------------------------------
            | Find Reassignment
            |--------------------------------------------------------------------------
            */
            const reassignment = findReassignment(dispatch, reassignmentId);

            if (!reassignment) {
                throw new Error("Reassignment request was not found.");
            }

            /*
            |--------------------------------------------------------------------------
            | Validate Request Status
            |--------------------------------------------------------------------------
            */
            if (String(reassignment.status) !== "Requested") {
                throw new Error(
                    "This reassignment request has already been reviewed.",
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Validate Dispatch Status
            |--------------------------------------------------------------------------
            */
            if (String(dispatch.trip_status) !== "Pending") {
                throw new Error(
                    "Reassignment review is only allowed while the dispatch is Pending.",
                );
            }

            currentDispatch = dispatch;

            currentReassignment = reassignment;

            /*
            |--------------------------------------------------------------------------
            | Render Request Details
            |--------------------------------------------------------------------------
            */
            renderReviewDetails(dispatch, reassignment);

            const currentDriverId =
                dispatch?.reservation?.driver_id ||
                dispatch?.reservation?.driver?.id ||
                null;

            /*
            |--------------------------------------------------------------------------
            | Render Driver Dropdown
            |--------------------------------------------------------------------------
            */
            renderDriverOptions(
                availablePairsResponse?.pairs || [],
                currentDriverId,
            );
        } catch (error) {
            console.error("Reassignment review load error:", error);

            showMessage(
                error?.message || "Unable to load reassignment request.",
                "error",
            );

            modal.hide();
        } finally {
            if (reviewPairsLoading) {
                reviewPairsLoading.hidden = true;
            }
        }
    }
    /*
    |--------------------------------------------------------------------------
    | Open Action Confirmation
    |--------------------------------------------------------------------------
    */
    function openActionConfirmation({
        type = "approve",
        title,
        message,
        confirmLabel,
    }) {
        if (
            !actionConfirmModal ||
            !actionConfirmIcon ||
            !actionConfirmTitle ||
            !actionConfirmMessage ||
            !actionConfirmConfirm
        ) {
            console.error(
                "Dispatch action confirmation modal elements were not found.",
            );
            return false;
        }
        pendingConfirmationAction = type;
        actionConfirmTitle.textContent =
            title || "Confirm Action";
        actionConfirmMessage.textContent =
            message ||
            "Are you sure you want to continue?";
        actionConfirmIcon.classList.remove(
            "dispatch-confirm-icon-approve",
            "dispatch-confirm-icon-reject",
        );
        if (type === "reject") {
            actionConfirmIcon.classList.add(
                "dispatch-confirm-icon-reject",
            );
            actionConfirmIcon.innerHTML =
                '<i class="ph-fill ph-warning-circle"></i>';
            actionConfirmConfirm.className =
                "btn-danger";
            actionConfirmConfirm.innerHTML = `
                <i class="ph ph-x-circle"></i>
                <span>
                    ${escapeHtml(confirmLabel || "Reject")}
                </span>
            `;
        } else {
            actionConfirmIcon.classList.add(
                "dispatch-confirm-icon-approve",
            );

            actionConfirmIcon.innerHTML =
                '<i class="ph-fill ph-warning-circle"></i>';

            actionConfirmConfirm.className =
                "btn-primary";

            actionConfirmConfirm.innerHTML = `
                <i class="ph ph-check-circle"></i>
                <span>
                    ${escapeHtml(confirmLabel || "Approve")}
                </span>
            `;
        }

        actionConfirmModal.classList.add("show");

        return true;
    }
    /*
    |--------------------------------------------------------------------------
    | Close Action Confirmation
    |--------------------------------------------------------------------------
    */
    function closeActionConfirmation() {
        if (!actionConfirmModal) {
            return;
        }
        actionConfirmModal.classList.remove("show");
        pendingConfirmationAction = null;
    }
    /*
    |--------------------------------------------------------------------------
    | Approve Reassignment
    |--------------------------------------------------------------------------
    */
    async function approveReassignment() {
        if (!currentReassignment) {
            showMessage(
                "No reassignment request is currently selected.",
                "error",
            );

            return;
        }
        const newDriverId = newDriverSelect?.value || "";
        if (!newDriverId) {
            showMessage("Please select a replacement driver.", "error");
            return;
        }
        const currentDriverId =
            currentDispatch?.reservation?.driver_id ||
            currentDispatch?.reservation?.driver?.id ||
            null;
        if (
            currentDriverId &&
            Number(newDriverId) === Number(currentDriverId)
        ) {
            showMessage(
                "The selected driver is already assigned to this dispatch.",
                "error",
            );

            return;
        }
        openActionConfirmation({
            type: "approve",
            title: "Approve Reassignment?",
            message:
                "Approve this reassignment and assign the selected vehicle and driver?",
            confirmLabel: "Approve",
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Submit Approve Reassignment
    |--------------------------------------------------------------------------
    */
    async function submitApproveReassignment() {
        if (!currentReassignment) {
            showMessage(
                "No reassignment request is currently selected.",
                "error",
            );

            return;
        }
        const selectedOption = newDriverSelect?.selectedOptions?.[0] || null;
        const newVehicleId = selectedOption?.dataset?.vehicleId || "";
        const newDriverId = selectedOption?.dataset?.driverId || "";
        if (!newVehicleId || !newDriverId) {
            showMessage(
                "Please select a replacement vehicle and driver combination.",
                "error",
            );
            return;
        }
        closeActionConfirmation();
        setLoading(
            approveButton,
            true,
            "Approving...",
        );
        try {
            const response = await fetch(
                `/dispatch/reassignments/${currentReassignment.id}/approve`,
                {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                        Accept: "application/json",
                        "X-Requested-With": "XMLHttpRequest",
                        "X-CSRF-TOKEN": getCsrfToken(),
                    },
                    credentials: "same-origin",
                    body: JSON.stringify({
                        new_vehicle_id: Number(newVehicleId),
                        new_driver_id: Number(newDriverId),
                    }),
                },
            );
            const payload =
                await response
                    .json()
                    .catch(() => ({}));
            if (!response.ok) {
                throw new Error(
                    payload?.message ||
                        "Unable to approve reassignment.",
                );
            }
            modal.hide();
            showMessage(
                payload?.message ||
                    "Reassignment request approved.",
                "success",
            );
            setTimeout(() => {
                window.location.reload();
            }, 700);
        } catch (error) {
            console.error(
                "Approve reassignment error:",
                error,
            );
            showMessage(
                error?.message ||
                    "Unable to approve reassignment.",
                "error",
            );
            setLoading(
                approveButton,
                false,
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Reject Reassignment
    |--------------------------------------------------------------------------
    */
    async function rejectReassignment() {
        if (!currentReassignment) {
            showMessage(
                "No reassignment request is currently selected.",
                "error",
            );

            return;
        }
        openActionConfirmation({
            type: "reject",
            title: "Reject Reassignment?",
            message:
                "Are you sure you want to reject this reassignment request?",
            confirmLabel: "Reject",
        });
    }
    /*
    |--------------------------------------------------------------------------
    | Submit Reject Reassignment
    |--------------------------------------------------------------------------
    */
    async function submitRejectReassignment() {
        if (!currentReassignment) {
            showMessage(
                "No reassignment request is currently selected.",
                "error",
            );
            return;
        }
        closeActionConfirmation();
        setLoading(
            rejectButton,
            true,
            "Rejecting...",
        );
        try {
            const response = await fetch(
                `/dispatch/reassignments/${currentReassignment.id}/reject`,
                {
                    method: "POST",
                    headers: {
                        Accept:
                            "application/json",
                        "X-Requested-With":
                            "XMLHttpRequest",
                        "X-CSRF-TOKEN":
                            getCsrfToken(),
                    },
                    credentials:
                        "same-origin",
                },
            );
            const payload =
                await response
                    .json()
                    .catch(() => ({}));
            if (!response.ok) {
                throw new Error(
                    payload?.message ||
                        "Unable to reject reassignment.",
                );
            }
            modal.hide();
            showMessage(
                payload?.message ||
                    "Reassignment request rejected.",
                "success",
            );
            setTimeout(() => {
                window.location.reload();
            }, 700);
        } catch (error) {
            console.error(
                "Reject reassignment error:",
                error,
            );
            showMessage(
                error?.message ||
                    "Unable to reject reassignment.",
                "error",
            );
            setLoading(
                rejectButton,
                false,
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Review Button
    |--------------------------------------------------------------------------
    */
    document.addEventListener("click", function (event) {
        const reviewButton = event.target.closest(".btn-review-reassignment");

        if (!reviewButton) {
            return;
        }
        const reassignmentId = reviewButton.dataset.id;
        const dispatchId = reviewButton.dataset.dispatchId;
        if (!reassignmentId || !dispatchId) {
            showMessage("Invalid reassignment request.", "error");
            return;
        }
        openReview(reassignmentId, dispatchId);
    });

    /*
    |--------------------------------------------------------------------------
    | Approve Button
    |--------------------------------------------------------------------------
    */
    if (approveButton) {
        approveButton.addEventListener("click", approveReassignment);
    }
    /*
    |--------------------------------------------------------------------------
    | Reject Button
    |--------------------------------------------------------------------------
    */
    if (rejectButton) {
        rejectButton.addEventListener("click", rejectReassignment);
    }
    /*
    |--------------------------------------------------------------------------
    | Driver Selection Change
    |--------------------------------------------------------------------------
    */
    if (newDriverSelect) {
        newDriverSelect.addEventListener("change", function () {
            const option = newDriverSelect.selectedOptions?.[0];
            const vehicleId = option?.dataset?.vehicleId || "";
            const driverId = option?.dataset?.driverId || "";
            if (approveButton) {
                approveButton.disabled = !vehicleId || !driverId;
            }
        });
    }
    /*
    |--------------------------------------------------------------------------
    | Confirmation Cancel
    |--------------------------------------------------------------------------
    */
    if (actionConfirmCancel) {
        actionConfirmCancel.addEventListener(
            "click",
            closeActionConfirmation,
        );
    }
    /*
    |--------------------------------------------------------------------------
    | Confirmation Confirm
    |--------------------------------------------------------------------------
    */
    if (actionConfirmConfirm) {
        actionConfirmConfirm.addEventListener(
            "click",
            async () => {
                if (
                    pendingConfirmationAction ===
                    "approve"
                ) {
                    await submitApproveReassignment();
                    return;
                }
                if (
                    pendingConfirmationAction ===
                    "reject"
                ) {
                    await submitRejectReassignment();
                }
            },
        );
    }
    if (actionConfirmModal) {
        actionConfirmModal.addEventListener("click", (event) => {
            if (event.target === actionConfirmModal) {
                closeActionConfirmation();
            }
        });
    }
    document.addEventListener("keydown", (event) => {
        if (
            event.key === "Escape" &&
            actionConfirmModal?.classList.contains("show")
        ) {
            closeActionConfirmation();
        }
    });
    /*
    |--------------------------------------------------------------------------
    | Modal Hidden
    |--------------------------------------------------------------------------
    */
    modalElement.addEventListener("hidden.bs.modal", function () {
        resetModal();
    });
})();
