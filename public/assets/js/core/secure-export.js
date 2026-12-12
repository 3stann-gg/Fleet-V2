(function () {
  "use strict";

  const exportTargets = {
    printVehicles: { context: "vehicles", format: "print" },
    exportPDF: { context: "vehicles", format: "pdf" },
    exportVehicles: { context: "vehicles", format: "excel" },
    printDrivers: { context: "drivers", format: "print" },
    exportDriverPDF: { context: "drivers", format: "pdf" },
    exportDrivers: { context: "drivers", format: "excel" },
    printDispatches: { context: "dispatch", format: "print" },
    exportDispatchPDF: { context: "dispatch", format: "pdf" },
    exportDispatches: { context: "dispatch", format: "excel" },
    printReservations: { context: "reservations", format: "print" },
    exportReservationPDF: { context: "reservations", format: "pdf" },
    exportReservations: { context: "reservations", format: "excel" },
    printMaintenance: { context: "maintenance", format: "print" },
    exportMaintenancePDF: { context: "maintenance", format: "pdf" },
    exportMaintenance: { context: "maintenance", format: "excel" },
    printFuel: { context: "fuel", format: "print" },
    exportFuelPDF: { context: "fuel", format: "pdf" },
    exportFuel: { context: "fuel", format: "excel" },
    printRoutes: { context: "route_planning", format: "print" },
    exportRoutesPDF: { context: "route_planning", format: "pdf" },
    exportRoutesExcel: { context: "route_planning", format: "excel" },
    printCostAnalysis: { context: "cost_analysis", format: "print" },
    exportCostAnalysisPDF: { context: "cost_analysis", format: "pdf" },
    exportCostAnalysisExcel: { context: "cost_analysis", format: "excel" },
    printReports: { context: "reports", format: "print" },
    exportReportsPDF: { context: "reports", format: "pdf" },
    exportReportsExcel: { context: "reports", format: "csv" },
  };

  // These pages hold patient or driver personal details, and the browser can only build
  // unprotected files, so their exports are refused here and by the server.
  const CONFIDENTIAL_EXPORT_MESSAGES = {
    reservations:
      "Reservation exports are unavailable because they contain patient names and contact numbers. No file was created. Use Reports & Analytics > Reservations for a password-protected report without patient details.",
    dispatch:
      "Dispatch exports are unavailable because they contain patient names and contact numbers. No file was created. Use Reports & Analytics > Trips for a password-protected report without patient details.",
    drivers:
      "Driver exports are unavailable because they contain employee IDs, licence numbers and contact details. No file was created. Use Reports & Analytics > Driver Performance for a password-protected report without these details.",
  };

  const modal = document.getElementById("secureExportModal");
  const form = document.getElementById("secureExportForm");
  const formatInput = document.getElementById("secureExportFormat");
  const currentPasswordInput = document.getElementById(
    "secureExportCurrentPassword",
  );
  const protectedInput = document.getElementById("secureExportProtectedFile");
  const passwordFields = document.getElementById("secureExportPasswordFields");
  const filePasswordInput = document.getElementById("secureExportFilePassword");
  const filePasswordConfirmationInput = document.getElementById(
    "secureExportFilePasswordConfirmation",
  );
  const currentPasswordError = document.getElementById(
    "secureExportCurrentPasswordError",
  );
  const formError = document.getElementById("secureExportError");
  const submitButton = document.getElementById("confirmSecureExport");
  const protectionHint = document.getElementById("secureExportProtectionHint");
  const bypassOnce = new WeakSet();

  let pendingButton = null;
  let pendingExport = null;
  let confirmedUntil = 0;
  let requestInFlight = false;

  function hasActiveConfirmation() {
    return Date.now() < confirmedUntil;
  }

  function exportErrorMessage(error) {
    if (error.status === 403) {
      return "You are not authorized to export this report.";
    }
    if (error.status === 429) {
      return "Too many failed password attempts. Please wait before trying again.";
    }
    if (!error.status) {
      return "Unable to reach the server. Check your connection and try again.";
    }

    return error.message || "Unable to authorize this export.";
  }

  const PROTECTED_PDF_REPORTS_ONLY =
    "Password-protected PDF is available from Reports & Analytics, where the server creates and encrypts the file. No file was created.";
  const PROTECTED_FORMAT_UNAVAILABLE =
    "Protected export is not available for this format on the current server configuration.";

  // Only Reports & Analytics PDFs can be protected: the server renders them and encrypts
  // them with AES-256. Other pages build PDFs in the browser, which cannot encrypt safely.
  function supportsProtectedFile(exportDefinition) {
    return (
      exportDefinition?.context === "reports" &&
      exportDefinition?.format === "pdf" &&
      typeof window.SECURE_EXPORT_PROTECTED_PDF_URL === "string"
    );
  }

  // jsPDF's built-in protection is RC4 40-bit and opens without the password, so the
  // browser never encrypts PDFs. Module exporters still call this and receive no options.
  window.consumeSecurePdfEncryption = function () {
    return {};
  };

  if (window.SECURE_EXPORT_ALLOWED !== true) {
    document.querySelectorAll(".export-dropdown").forEach((dropdown) => {
      dropdown.hidden = true;
    });
  }

  function showMessage(message, type) {
    if (typeof window.showToast === "function") {
      window.showToast(message, type);
    }
  }

  function clearPasswords() {
    if (currentPasswordInput) currentPasswordInput.value = "";
    if (filePasswordInput) filePasswordInput.value = "";
    if (filePasswordConfirmationInput) filePasswordConfirmationInput.value = "";
  }

  function clearErrors() {
    if (currentPasswordError) currentPasswordError.textContent = "";
    if (formError) formError.textContent = "";
  }

  function closeModal() {
    modal?.classList.remove("show");
    clearPasswords();
    clearErrors();
    pendingButton = null;
    pendingExport = null;
  }

  function openModal(button, exportDefinition, notice = "") {
    pendingButton = button;
    pendingExport = exportDefinition;
    clearPasswords();
    clearErrors();
    protectedInput.checked = false;
    protectedInput.disabled = !supportsProtectedFile(exportDefinition);
    passwordFields.hidden = true;
    formatInput.value = exportDefinition.format.toUpperCase();
    if (currentPasswordInput) {
      const recentlyConfirmed = hasActiveConfirmation();
      currentPasswordInput.required = !recentlyConfirmed;
      currentPasswordInput.placeholder = recentlyConfirmed
        ? "Confirmed recently. Leave blank to continue."
        : "";
    }
    if (notice && formError) {
      formError.textContent = notice;
    }
    if (protectionHint) {
      protectionHint.textContent = supportsProtectedFile(exportDefinition)
        ? "The server creates this PDF and encrypts it with AES-256. The file password is not stored and cannot be recovered."
        : exportDefinition.format === "pdf"
          ? "This page creates its PDF in the browser without a file password. Use Reports & Analytics for a password-protected PDF."
          : "Protected CSV/Excel requires encrypted ZIP support, which is unavailable on this server.";
    }
    modal?.classList.add("show");
    window.setTimeout(() => currentPasswordInput?.focus(), 0);
  }

  function valueOrNull(id) {
    const value = document.getElementById(id)?.value;
    return value && value !== "all" ? value : null;
  }

  function firstValue(ids) {
    for (const id of ids) {
      const value = valueOrNull(id);
      if (value !== null) return value;
    }

    return null;
  }

  function collectFilters() {
    const dateRange = firstValue(["reportDateRange", "costDateRange"]);

    return {
      date_range: dateRange,
      start_date:
        dateRange === "custom"
          ? firstValue(["reportStartDate", "costStartDate"])
          : null,
      end_date:
        dateRange === "custom"
          ? firstValue(["reportEndDate", "costEndDate"])
          : null,
      date: firstValue([
        "dispatchDateFilter", "reservationDateFilter", "maintenanceDateFilter",
        "fuelDateFilter", "routeDateFilter",
      ]),
      vehicle_id: firstValue([
        "reportVehicleFilter", "fuelVehicleFilter", "routeVehicleFilter",
        "costVehicleFilter", "chargingVehicleFilter",
      ]),
      vehicle_type: firstValue(["vehicleTypeFilter", "costVehicleTypeFilter"]),
      powertrain: firstValue(["costPowertrainFilter", "chargingPowertrainFilter"]),
      department: firstValue(["reportDepartmentFilter", "routeDepartmentFilter", "costDepartmentFilter"]),
      driver_id: firstValue(["reportDriverFilter", "routeDriverFilter"]),
      status: firstValue([
        "vehicleStatusFilter", "driverStatusFilter", "dispatchStatusFilter",
        "reservationStatusFilter", "maintenanceStatusFilter", "routeStatusFilter",
      ]),
      priority: firstValue(["dispatchPriorityFilter", "reservationPriorityFilter", "routePriorityFilter"]),
    };
  }

  function activeReportType() {
    if (typeof window.getActiveReportOutputModel !== "function") {
      return null;
    }

    return window.getActiveReportOutputModel()?.reportType || "overview";
  }

  async function requestAuthorization(exportDefinition, passwordData = {}) {
    const csrfToken = document
      .querySelector('meta[name="csrf-token"]')
      ?.getAttribute("content");
    const response = await fetch(window.SECURE_EXPORT_AUTHORIZE_URL, {
      method: "POST",
      credentials: "same-origin",
      headers: {
        "Content-Type": "application/json",
        Accept: "application/json",
        "X-CSRF-TOKEN": csrfToken,
      },
      body: JSON.stringify({
        context: exportDefinition.context,
        format: exportDefinition.format,
        report_type:
          exportDefinition.context === "reports" ? activeReportType() : null,
        filters: collectFilters(),
        protected_file: passwordData.protectedFile === true,
        current_password: passwordData.currentPassword || null,
        export_password: passwordData.exportPassword || null,
        export_password_confirmation:
          passwordData.exportPasswordConfirmation || null,
      }),
    });
    const payload = await response.json().catch(() => ({}));

    if (!response.ok) {
      const error = new Error(payload.message || "Unable to authorize this export.");
      error.status = response.status;
      error.validationErrors = payload.errors || {};
      throw error;
    }

    confirmedUntil = Date.now() + Number(payload.expires_in || 0) * 1000;
    return payload;
  }

  async function requestCsvDownload(exportDefinition, passwordData = {}) {
    const csrfToken = document
      .querySelector('meta[name="csrf-token"]')
      ?.getAttribute("content");
    const response = await fetch(window.SECURE_EXPORT_CSV_URL, {
      method: "POST",
      credentials: "same-origin",
      headers: {
        "Content-Type": "application/json",
        // JSON first, so a refusal comes back as a JSON error instead of a redirect to a page.
        Accept: "application/json, text/csv",
        "X-CSRF-TOKEN": csrfToken,
      },
      body: JSON.stringify({
        context: exportDefinition.context,
        format: exportDefinition.format,
        report_type: activeReportType(),
        filters: collectFilters(),
        protected_file: passwordData.protectedFile === true,
        current_password: passwordData.currentPassword || null,
        export_password: passwordData.exportPassword || null,
        export_password_confirmation:
          passwordData.exportPasswordConfirmation || null,
      }),
    });

    // Never save anything but the CSV itself (for example an HTML page) as the report file.
    if (!response.ok || !(response.headers.get("Content-Type") || "").startsWith("text/csv")) {
      const payload = await response.json().catch(() => ({}));
      const error = new Error(payload.message || "Unable to export this report.");
      error.status = response.status;
      error.validationErrors = payload.errors || {};
      throw error;
    }

    confirmedUntil =
      Date.now() +
      Number(response.headers.get("X-Export-Confirmation-Expires-In") || 0) * 1000;

    const blob = await response.blob();
    const disposition = response.headers.get("Content-Disposition") || "";
    const filenameMatch = disposition.match(/filename="?([^";]+)"?/i);
    const objectUrl = URL.createObjectURL(blob);
    const link = document.createElement("a");

    link.href = objectUrl;
    link.download = filenameMatch?.[1] || "fleet_report.csv";
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(objectUrl);
  }

  async function requestProtectedPdfDownload(exportDefinition, passwordData) {
    const csrfToken = document
      .querySelector('meta[name="csrf-token"]')
      ?.getAttribute("content");
    const response = await fetch(window.SECURE_EXPORT_PROTECTED_PDF_URL, {
      method: "POST",
      credentials: "same-origin",
      headers: {
        "Content-Type": "application/json",
        // JSON first, so a refusal comes back as a JSON error instead of a redirect to a page.
        Accept: "application/json, application/pdf",
        "X-CSRF-TOKEN": csrfToken,
      },
      body: JSON.stringify({
        context: exportDefinition.context,
        format: exportDefinition.format,
        report_type: activeReportType(),
        filters: collectFilters(),
        protected_file: true,
        current_password: passwordData.currentPassword || null,
        export_password: passwordData.exportPassword || null,
        export_password_confirmation:
          passwordData.exportPasswordConfirmation || null,
      }),
    });
    const contentType = response.headers.get("Content-Type") || "";

    if (!response.ok || !contentType.startsWith("application/pdf")) {
      const payload = await response.json().catch(() => ({}));
      const error = new Error(payload.message || "Unable to export this report.");
      error.status = response.status;
      error.validationErrors = payload.errors || {};
      throw error;
    }

    confirmedUntil =
      Date.now() +
      Number(response.headers.get("X-Export-Confirmation-Expires-In") || 0) * 1000;

    const blob = await response.blob();
    const disposition = response.headers.get("Content-Disposition") || "";
    const filenameMatch = disposition.match(/filename="?([^";]+)"?/i);
    const objectUrl = URL.createObjectURL(blob);
    const link = document.createElement("a");

    link.href = objectUrl;
    link.download = filenameMatch?.[1] || "fleet_report_protected.pdf";
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(objectUrl);
  }

  function continueExport(button) {
    bypassOnce.add(button);
    button.click();
  }

  document.addEventListener(
    "click",
    async (event) => {
      const button = event.target.closest("button[id]");
      const exportDefinition = button ? exportTargets[button.id] : null;

      if (!button || !exportDefinition) return;

      if (bypassOnce.has(button)) {
        bypassOnce.delete(button);
        return;
      }

      event.preventDefault();
      event.stopImmediatePropagation();

      const confidentialMessage = CONFIDENTIAL_EXPORT_MESSAGES[exportDefinition.context];
      if (confidentialMessage) {
        showMessage(confidentialMessage, "error");
        return;
      }

      if (requestInFlight) return;

      // PDF always shows the dialog so the optional file password is offered every time.
      if (!hasActiveConfirmation() || exportDefinition.format === "pdf") {
        openModal(button, exportDefinition);
        return;
      }

      requestInFlight = true;
      try {
        if (exportDefinition.context === "reports" && exportDefinition.format === "csv") {
          await requestCsvDownload(exportDefinition);
          showMessage("Report exported to CSV successfully.", "success");
        } else {
          await requestAuthorization(exportDefinition);
          continueExport(button);
        }
      } catch (error) {
        confirmedUntil = 0;

        if (error.status === 422 && error.validationErrors?.current_password) {
          openModal(
            button,
            exportDefinition,
            "Your export confirmation expired. Confirm your password again.",
          );
          return;
        }

        showMessage(exportErrorMessage(error), "error");
      } finally {
        requestInFlight = false;
      }
    },
    true,
  );

  protectedInput?.addEventListener("change", () => {
    passwordFields.hidden = !protectedInput.checked;
    filePasswordInput.required = protectedInput.checked;
    filePasswordConfirmationInput.required = protectedInput.checked;
    clearErrors();
  });

  form?.addEventListener("submit", async (event) => {
    event.preventDefault();

    if (!pendingButton || !pendingExport || submitButton.disabled || requestInFlight) return;

    clearErrors();

    // Fail closed: outside Reports & Analytics PDFs a protected file is never requested,
    // and the browser never falls back to its weak encryption.
    const protectedPdf = protectedInput.checked && supportsProtectedFile(pendingExport);

    if (protectedInput.checked && !protectedPdf) {
      if (formError) {
        formError.textContent =
          pendingExport.format === "pdf"
            ? PROTECTED_PDF_REPORTS_ONLY
            : PROTECTED_FORMAT_UNAVAILABLE;
      }
      clearPasswords();
      return;
    }

    submitButton.disabled = true;
    requestInFlight = true;

    try {
      const passwordData = {
        currentPassword: currentPasswordInput.value,
        protectedFile: protectedInput.checked,
        exportPassword: filePasswordInput.value,
        exportPasswordConfirmation: filePasswordConfirmationInput.value,
      };

      if (protectedPdf) {
        await requestProtectedPdfDownload(pendingExport, passwordData);
      } else if (pendingExport.context === "reports" && pendingExport.format === "csv") {
        await requestCsvDownload(pendingExport, passwordData);
      } else {
        await requestAuthorization(pendingExport, passwordData);
      }

      const button = pendingButton;
      const wasServerCsv =
        pendingExport.context === "reports" && pendingExport.format === "csv";
      closeModal();
      if (protectedPdf) {
        showMessage("Password-protected PDF downloaded.", "success");
      } else if (wasServerCsv) {
        showMessage("Report exported to CSV successfully.", "success");
      } else {
        continueExport(button);
      }
    } catch (error) {
      const passwordMessage = error.validationErrors?.current_password?.[0];
      const otherMessage =
        error.validationErrors?.export_password?.[0] ||
        error.validationErrors?.protected_file?.[0] ||
        exportErrorMessage(error);

      if (currentPasswordError) {
        currentPasswordError.textContent = passwordMessage || "";
      }
      if (formError) {
        formError.textContent = passwordMessage ? "" : otherMessage;
      }
      clearPasswords();
      currentPasswordInput?.focus();
    } finally {
      submitButton.disabled = false;
      requestInFlight = false;
    }
  });

  document.getElementById("closeSecureExportModal")?.addEventListener("click", closeModal);
  document.getElementById("cancelSecureExport")?.addEventListener("click", closeModal);
  modal?.addEventListener("click", (event) => {
    if (event.target === modal) closeModal();
  });
  document.addEventListener("keydown", (event) => {
    if (event.key === "Escape" && modal?.classList.contains("show")) closeModal();
  });
})();
