<div
    class="modal fade"
    id="reassignmentReviewModal"
    tabindex="-1"
    aria-labelledby="reassignmentReviewModalTitle"
    aria-hidden="true"
>
    <div
        class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable"
    >
        <div class="modal-content">

            <!-- =========================================================
                 HEADER
                 ========================================================= -->
            <div class="modal-header">
                <div>
                    <h2
                        class="modal-title"
                        id="reassignmentReviewModalTitle"
                    >
                        Review Reassignment Request
                    </h2>

                    <p>
                        Review the driver's reassignment request and select
                        an available replacement vehicle and driver.
                    </p>
                </div>

                <button
                    type="button"
                    class="modal-close"
                    data-bs-dismiss="modal"
                    aria-label="Close modal"
                >
            <i class="ph ph-x" aria-hidden="true"></i>
                </button>
            </div>


            <!-- =========================================================
                 BODY
                 ========================================================= -->
            <div class="modal-body">

                <input
                    type="hidden"
                    id="reviewReassignmentId"
                />

                <div class="form-grid">

                    <!-- =====================================================
                         DISPATCH NUMBER
                         ===================================================== -->
                    <div class="form-group">
                        <label for="reviewDispatchNumber">
                            Dispatch Number
                        </label>

                        <input
                            type="text"
                            id="reviewDispatchNumber"
                            readonly
                        />
                    </div>


                    <!-- =====================================================
                         RESERVATION
                         ===================================================== -->
                    <div class="form-group">
                        <label for="reviewReservationNumber">
                            Reservation
                        </label>

                        <input
                            type="text"
                            id="reviewReservationNumber"
                            readonly
                        />
                    </div>


                    <!-- =====================================================
                         CURRENT DRIVER
                         ===================================================== -->
                    <div class="form-group">
                        <label for="reviewCurrentDriver">
                            Current Driver
                        </label>

                        <input
                            type="text"
                            id="reviewCurrentDriver"
                            readonly
                        />
                    </div>


                    <!-- =====================================================
                         CURRENT VEHICLE
                         ===================================================== -->
                    <div class="form-group">
                        <label for="reviewVehicle">
                            Vehicle
                        </label>

                        <input
                            type="text"
                            id="reviewVehicle"
                            readonly
                        />
                    </div>


                    <!-- =====================================================
                         REASSIGNMENT REASON
                         ===================================================== -->
                    <div class="form-group full-width">
                        <label for="reviewReason">
                            Reassignment Reason
                        </label>

                        <textarea
                            id="reviewReason"
                            rows="4"
                            readonly
                        ></textarea>
                    </div>


                    <!-- =====================================================
                         REPLACEMENT VEHICLE + DRIVER
                         ===================================================== -->
                    <div class="form-group full-width">
                        <label for="reviewNewDriver">
                            Replacement Vehicle &amp; Driver
                        </label>

                        <select
                            id="reviewNewDriver"
                        >
                            <option value="">
                                Loading available vehicle and driver combinations...
                            </option>
                        </select>

                        <small class="field-hint">
                            Select an available vehicle and driver combination.
                        </small>
                    </div>


                    <!-- =====================================================
                         AVAILABLE PAIRS LOADING
                         ===================================================== -->
                    <div class="form-group full-width">
                        <div
                            id="reviewPairsLoading"
                            class="dispatch-ai-loading"
                            hidden
                            aria-live="polite"
                        >
                            <i class="ph ph-spinner"></i>

                            Loading available vehicle and driver combinations...
                        </div>
                    </div>

                </div>

            </div>


            <!-- =========================================================
                 FOOTER
                 ========================================================= -->
            <div class="modal-footer">

                <button
                    type="button"
                    class="btn-outline"
                    data-bs-dismiss="modal"
                >
                    Close
                </button>

                <button
                    type="button"
                    class="btn-danger"
                    id="btnRejectReassignment"
                >
                    <i class="ph ph-x-circle"></i>
                    Reject
                </button>

                <button
                    type="button"
                    class="btn-primary"
                    id="btnApproveReassignment"
                    disabled
                >
                    <i class="ph ph-check-circle"></i>
                    Approve
                </button>

            </div>

        </div>
    </div>
</div>


<!-- ========================================================= -->
<!-- REASSIGNMENT ACTION CONFIRMATION MODAL -->
<!-- ========================================================= -->

<!-- ========================================================= -->
<!-- REASSIGNMENT ACTION CONFIRMATION MODAL -->
<!-- Same visual pattern as Delete Modal -->
<!-- ========================================================= -->

<div
    id="dispatchActionConfirmModal"
    class="modal-overlay"
    role="dialog"
    aria-modal="true"
    aria-labelledby="dispatchActionConfirmTitle"
    aria-describedby="dispatchActionConfirmMessage"
>
    <div class="custom-modal delete-modal dispatch-confirm-modal">
        <div
            id="dispatchActionConfirmIcon"
            class="delete-icon dispatch-confirm-icon-approve"
            aria-hidden="true"
        >
            <i class="ph-fill ph-warning-circle"></i>
        </div>

        <h2 id="dispatchActionConfirmTitle">
            Approve Reassignment?
        </h2>

        <p id="dispatchActionConfirmMessage">
            Approve this reassignment and assign the selected vehicle
            and driver?
        </p>

        <p
            id="dispatchActionConfirmNote"
            class="delete-note"
        >
            Please review the selected vehicle and driver before continuing.
        </p>

        <div class="modal-footer">

            <button
                type="button"
                class="btn-outline"
                id="dispatchActionConfirmCancel"
            >
                Cancel
            </button>

            <button
                type="button"
                class="btn-primary"
                id="dispatchActionConfirmConfirm"
            >
                <i class="ph ph-check-circle"></i>
                <span>Approve</span>
            </button>

        </div>
    </div>
</div>
