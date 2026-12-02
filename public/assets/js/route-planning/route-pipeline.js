/* ==========================================
   HIMS Fleet - Route Planning Table Pipeline

   Purpose:
   - Render Route Plans loaded from Laravel/MySQL
   - Frontend filtering, sorting and pagination
   - Dynamic Vehicle/Driver filters
   - Route Planning statistics
   - Map/optimization summary display
========================================== */

const ROUTE_TABLE_COLUMN_COUNT = 12;
const ROUTE_ROWS_PER_PAGE = 5;

let isRefreshingRoutes = false;
let isLoadingRouteData = false;

let routeLiveUpdateInterval = null;
let routeLiveUpdateRunning = false;

/* ==========================================
   LEAFLET / ROUTING STATE
========================================== */
let routeLeafletMap = null;
let routeLeafletRouteLayer = null;
let routeLeafletMarkerLayer = null;
let routeLeafletVehicleMarkerLayer = null;
let routeLeafletVehicleMarker = null;
let routeLastTrackedVehicle = null;
let routeLeafletMapInitialized = false;
let routeTrackingInterval = null;
let routeTrackingRunning = false;
let routeRoutingRequestToken = 0;
let routeNextOriginalOrder = 0;
const ROUTE_GEOCODE_CACHE_KEY = "himsFleetRoutePlanningGeocodeCache";

let routeLastGeocodeRequestAt = 0;

let routeSortState = {
    field: null,
    direction: null,
};

let routePaginationState = {
    page: 1,
    pageSize: ROUTE_ROWS_PER_PAGE,
};

function formatRouteDistance(km) {
    if (km === null || km === undefined || km === "") {
        return "—";
    }

    const n = Number(km);

    if (!Number.isFinite(n)) {
        return "—";
    }

    return (
        n.toLocaleString(undefined, {
            minimumFractionDigits: 1,
            maximumFractionDigits: 1,
        }) + " km"
    );
}

function priorityRank(priority) {
    const map = {
        scheduled: 1,
        routine: 2,
        urgent: 3,
        emergency: 4,
    };

    return map[normalizeRoutePriority(priority)] || 0;
}

function statusBadgeClass(status) {
    const value = String(status || "").toLowerCase();

    if (value.includes("ready") || value.includes("completed")) {
        return "completed";
    }
    if (value.includes("planned")) {
        return "trip";
    }
    if (value.includes("draft")) {
        return "scheduled";
    }
    if (value.includes("archiv")) {
        return "archived";
    }

    return "cancelled";
}

function escapeRouteHtml(value) {
    return String(value == null ? "" : value)
        .replace(/&/g, "&amp;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;")
        .replace(/"/g, "&quot;");
}

function formatRouteDeparture(date, time) {
    if (!date) {
        return "—";
    }
    const d = new Date(date + "T00:00:00");
    const dateLabel = Number.isNaN(d.getTime())
        ? date
        : d.toLocaleDateString(undefined, {
              year: "numeric",
              month: "short",
              day: "numeric",
          });
    return time ? dateLabel + " " + time : dateLabel;
}

function formatRouteCreated(iso) {
    if (!iso) {
        return "—";
    }
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) {
        return "—";
    }
    return d.toLocaleDateString(undefined, {
        year: "numeric",
        month: "short",
        day: "numeric",
    });
}

function formatRouteDateTime(iso) {
    if (!iso) {
        return "—";
    }
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) {
        return "—";
    }
    return date.toLocaleString(undefined, {
        year: "numeric",
        month: "short",
        day: "numeric",
        hour: "numeric",
        minute: "2-digit",
    });
}

function startRoutePlanningLiveUpdates() {
    if (routeLiveUpdateInterval) {
        return;
    }
    routeLiveUpdateInterval = window.setInterval(async () => {
        if (document.hidden) {
            return;
        }
        if (
            routeLiveUpdateRunning ||
            isLoadingRouteData ||
            isRefreshingRoutes
        ) {
            return;
        }
        routeLiveUpdateRunning = true;
        try {
            await reloadRoutePlanningData({
                resetPage: false,
                refreshMap: false,
                reason: "live-update",
            });
        } catch (error) {
            console.error("Route Planning live update failed:", error);
        } finally {
            routeLiveUpdateRunning = false;
        }
    }, 10000);
}
/**
 * Rebuild assignment filters
 * from actual Reservation relationships
 * currently loaded from Laravel.
 */
function rebuildRouteResourceFilters(records) {
    const list = Array.isArray(records) ? records : [];
    const vehicleSelect = document.getElementById("routeVehicleFilter");
    const driverSelect = document.getElementById("routeDriverFilter");
    const departmentSelect = document.getElementById(
        "routeDepartmentFilter",
    );
    const currentVehicle = vehicleSelect?.value || "all";
    const currentDriver = driverSelect?.value || "all";
    const currentDepartment = departmentSelect?.value || "all";
    const vehicles = [
        ...new Set(
            list
                .map((record) => String(record.vehicle || "").trim())
                .filter(Boolean),
        ),
    ].sort((a, b) =>
        a.localeCompare(b, undefined, {
            numeric: true,
        }),
    );
    const drivers = [
        ...new Set(
            list
                .map((record) => String(record.driver || "").trim())
                .filter(Boolean),
        ),
    ].sort((a, b) =>
        a.localeCompare(b, undefined, {
            numeric: true,
        }),
    );
    const departments = [
        ...new Set(
            list
                .map((record) => String(record.department || "").trim())
                .filter(Boolean),
        ),
    ].sort((a, b) => a.localeCompare(b));

    if (vehicleSelect) {
        vehicleSelect.innerHTML = '<option value="all">All Vehicles</option>';
        vehicles.forEach((vehicle) => {
            const option = document.createElement("option");
            option.value = vehicle;
            option.textContent = vehicle;
            vehicleSelect.appendChild(option);
        });
        if (
            [...vehicleSelect.options].some(
                (option) => option.value === currentVehicle,
            )
        ) {
            vehicleSelect.value = currentVehicle;
        } else {
            vehicleSelect.value = "all";
        }
    }

    if (driverSelect) {
        driverSelect.innerHTML = '<option value="all">All Drivers</option>';
        drivers.forEach((driver) => {
            const option = document.createElement("option");
            option.value = driver;
            option.textContent = driver;
            driverSelect.appendChild(option);
        });
        if (
            [...driverSelect.options].some(
                (option) => option.value === currentDriver,
            )
        ) {
            driverSelect.value = currentDriver;
        } else {
            driverSelect.value = "all";
        }
    }

    if (departmentSelect) {
        departmentSelect.innerHTML =
            '<option value="all">All Departments</option>';
        departments.forEach((department) => {
            const option = document.createElement("option");
            option.value = department;
            option.textContent = department;
            departmentSelect.appendChild(option);
        });
        if (
            [...departmentSelect.options].some(
                (option) => option.value === currentDepartment,
            )
        ) {
            departmentSelect.value = currentDepartment;
        } else {
            departmentSelect.value = "all";
        }
    }
}

function setRouteStatisticText(id, value) {
    const element = document.getElementById(id);

    if (element) {
        element.textContent = value;
    }
}

/**
 * Use backend-calculated statistics.
 */
function applyRouteStatistics(stats) {
    if (!stats) {
        return;
    }

    setRouteStatisticText("routeStatTotal", String(stats.total ?? 0));
    setRouteStatisticText("routeStatReady", String(stats.ready ?? 0));
    setRouteStatisticText(
        "routeStatHighPriority",
        String(stats.high_priority ?? 0),
    );
    setRouteStatisticText(
        "routeStatAvgDistance",
        formatRouteDistance(stats.average_distance ?? null),
    );

    const averageTime = Number(stats.average_time || 0);

    let timeLabel = "—";

    if (Number.isFinite(averageTime) && averageTime > 0) {
        timeLabel = formatRouteMinutes(averageTime);
    }

    setRouteStatisticText("routeStatAvgTime", timeLabel);
    setRouteStatisticText(
        "routeStatVehicles",
        String(stats.assigned_vehicles ?? 0),
    );
}

/**
 * Fallback statistics calculation.
 *
 * Used if the stats endpoint temporarily
 * fails while RoutePlan list still loaded.
 */
function updateRouteStatistics(records) {
    const list = Array.isArray(records)
        ? records.filter((record) => record.status !== "Archived")
        : getAllRouteRecords({
              includeArchived: false,
          });

    const total = list.length;
    const ready = list.filter(
        (record) => record.status === "Ready For Dispatch",
    ).length;

    const high = list.filter(
        (record) => ["urgent", "emergency"].includes(record.priority),
    ).length;

    const distanceValues = list
        .map((record) => record.estimatedDistance)
        .filter(
            (value) =>
                value !== null &&
                value !== undefined &&
                value !== "" &&
                Number.isFinite(Number(value)),
        )
        .map(Number);

    const timeValues = list
        .map((record) => record.estimatedTravelTimeMinutes)
        .filter(
            (value) =>
                value !== null &&
                value !== undefined &&
                value !== "" &&
                Number.isFinite(Number(value)),
        )
        .map(Number);

    const averageDistance =
        distanceValues.length > 0
            ? distanceValues.reduce((sum, value) => sum + value, 0) /
              distanceValues.length
            : null;
    const averageTime =
        timeValues.length > 0
            ? timeValues.reduce((sum, value) => sum + value, 0) /
              timeValues.length
            : null;
    const vehicles = new Set(
        list.map((record) => record.vehicle).filter(Boolean),
    );

    setRouteStatisticText("routeStatTotal", String(total));
    setRouteStatisticText("routeStatReady", String(ready));
    setRouteStatisticText("routeStatHighPriority", String(high));
    setRouteStatisticText(
        "routeStatAvgDistance",
        averageDistance === null ? "—" : formatRouteDistance(averageDistance),
    );

    setRouteStatisticText(
        "routeStatAvgTime",
        averageTime === null
            ? "—"
            : formatRouteMinutes(Math.round(averageTime)),
    );

    setRouteStatisticText("routeStatVehicles", String(vehicles.size));
}

/**
 * Refresh stats from Laravel.
 */
async function refreshRouteStatistics() {
    try {
        const stats = await fetchRoutePlanningStats();

        applyRouteStatistics(stats);

        return stats;
    } catch (error) {
        console.warn(
            "Unable to load Route Planning statistics from API:",
            error,
        );

        updateRouteStatistics(
            getAllRouteRecords({
                includeArchived: false,
            }),
        );

        return null;
    }
}

function getRouteFilterValues() {
    return {
        search: (document.getElementById("routeSearch")?.value || "")
            .trim()
            .toLowerCase(),
        priority:
            document.getElementById("routePriorityFilter")?.value || "all",
        status: document.getElementById("routeStatusFilter")?.value || "all",
        vehicle: document.getElementById("routeVehicleFilter")?.value || "all",
        driver: document.getElementById("routeDriverFilter")?.value || "all",
        department:
            document.getElementById("routeDepartmentFilter")?.value || "all",
        date: document.getElementById("routeDateFilter")?.value || "",
        showArchived:
            document.getElementById("routeShowArchived")?.checked === true,
    };
}

/**
 * Processed records for
 * Print / PDF / Excel.
 */
function getProcessedRouteRecords() {
    const filters = getRouteFilterValues();

    const all = getAllRouteRecords({
        includeArchived: true,
    });

    let matched = all.filter((record) => routeMatchesFilters(record, filters));

    matched = sortRouteRecords(
        matched.map((record) => {
            const live = routePlanningRecords.find(
                (candidate) => String(candidate.id) === String(record.id),
            );

            return {
                ...record,

                _order: live?._order ?? 0,
            };
        }),
    );

    return matched;
}

function getRouteFilterSummaryLines() {
    const filters = getRouteFilterValues();
    const parts = [];

    if (filters.priority !== "all") {
        parts.push("Priority: " + filters.priority);
    }
    if (filters.status !== "all") {
        parts.push("Status: " + filters.status);
    }
    if (filters.vehicle !== "all") {
        parts.push("Vehicle: " + filters.vehicle);
    }
    if (filters.driver !== "all") {
        parts.push("Driver: " + filters.driver);
    }
    if (filters.department !== "all") {
        parts.push("Department: " + filters.department);
    }
    if (filters.date) {
        parts.push("Departure Date: " + filters.date);
    }
    if (filters.search) {
        parts.push("Search: " + filters.search);
    }
    if (filters.showArchived) {
        parts.push("Including Archived");
    }

    return parts;
}

function routeMatchesFilters(record, filters) {
    if (!filters.showArchived && record.status === "Archived") {
        return false;
    }
    if (filters.priority !== "all" && record.priority !== filters.priority) {
        return false;
    }
    if (filters.status !== "all" && record.status !== filters.status) {
        return false;
    }
    if (filters.vehicle !== "all" && record.vehicle !== filters.vehicle) {
        return false;
    }
    if (filters.driver !== "all" && record.driver !== filters.driver) {
        return false;
    }
    if (
        filters.department !== "all" &&
        record.department !== filters.department
    ) {
        return false;
    }
    if (filters.date && record.departureDate !== filters.date) {
        return false;
    }

    if (filters.search) {
        const haystack = [
            record.routeNumber,
            record.reservationNumber,
            record.patientName,
            record.requestType,
            record.origin,
            record.destination,
            record.vehicle,
            record.driver,
            record.priority,
            record.priorityLabel,
            record.department,
            record.status,
            record.purpose,
            record.notes,
            ...(record.stops || []),
        ]
            .join(" ")
            .toLowerCase();

        if (!haystack.includes(filters.search)) {
            return false;
        }
    }

    return true;
}

function sortRouteRecords(list) {
    const field = routeSortState.field;
    const direction = routeSortState.direction === "desc" ? -1 : 1;
    /*
  |--------------------------------------------------------------------------
  | No Active Sort
  |--------------------------------------------------------------------------
  */
    if (!field || !routeSortState.direction) {
        return list
            .slice()
            .sort((a, b) => Number(a._order || 0) - Number(b._order || 0));
    }

    return list.slice().sort((a, b) => {
        let av = a[field];
        let bv = b[field];

        /*
        |--------------------------------------------------------------------------
        | Priority Sort
        |--------------------------------------------------------------------------
        */
        if (field === "priority") {
            av = priorityRank(a.priority);
            bv = priorityRank(b.priority);
        } else if (field === "estimatedDistance") {
            /*
        |--------------------------------------------------------------------------
        | Distance Sort
        |--------------------------------------------------------------------------
        */
            av = a.estimatedDistance == null ? -1 : Number(a.estimatedDistance);
            bv = b.estimatedDistance == null ? -1 : Number(b.estimatedDistance);
        } else if (field === "departureDate") {
            /*
        |--------------------------------------------------------------------------
        | Departure Date/Time Sort
        |--------------------------------------------------------------------------
        */
            av = Date.parse(
                (a.departureDate || "") + "T" + (a.departureTime || "00:00"),
            );
            bv = Date.parse(
                (b.departureDate || "") + "T" + (b.departureTime || "00:00"),
            );
            if (Number.isNaN(av)) {
                av = 0;
            }
            if (Number.isNaN(bv)) {
                bv = 0;
            }
        } else {
            /*
        |--------------------------------------------------------------------------
        | Text Sort
        |--------------------------------------------------------------------------
        */
            av = String(av || "").toLowerCase();
            bv = String(bv || "").toLowerCase();
            return (
                av.localeCompare(bv, undefined, {
                    numeric: true,
                }) * direction
            );
        }

        if (av === bv) {
            return 0;
        }

        return av < bv ? -direction : direction;
    });
}

function updateRouteEmptyState(show) {
    const empty = document.getElementById("routeEmptyState");
    const tableWrap = document.getElementById("routeTableWrap");

    if (empty) {
        empty.hidden = !show;
    }

    if (tableWrap) {
        tableWrap.hidden = show;
    }
}

/* ==========================================
   TABLE ROW
========================================== */
function buildRouteTableRow(record) {
    const tr = document.createElement("tr");

    tr.dataset.routeId = record.id;

    /*
  |--------------------------------------------------------------------------
  | Delete Button
  |--------------------------------------------------------------------------
  | Backend allows delete only for
  | Draft / Planned Route Plans.
  |--------------------------------------------------------------------------
  | Edit Button
  |--------------------------------------------------------------------------
  | Completed/Archived operational records
  | should not normally be edited.
  */
    const hasUpdatePermission =
        window.FleetRBAC?.hasPermission?.("route_planning", "canUpdate") ===
        true;
    const hasDeletePermission =
        window.FleetRBAC?.hasPermission?.("route_planning", "canDelete") ===
        true;
    /*
    |--------------------------------------------------------------------------
    | Lifecycle + RBAC
    |--------------------------------------------------------------------------
    */
    const canEdit =
        hasUpdatePermission &&
        !["Completed", "Archived"].includes(record.status);

    const canDelete =
        hasDeletePermission && ["Draft", "Planned"].includes(record.status);

    tr.innerHTML = `
    <td>
      <span class="route-history-reference">
        <span class="route-number">
        ${escapeRouteHtml(record.routeNumber)}
        </span>
        <small>${escapeRouteHtml(record.reservationNumber || "No reservation reference")}</small>
      </span>
    </td>

    <td>
      <span class="route-origin">
        ${escapeRouteHtml(record.origin)}
      </span>
    </td>

    <td>
      <span class="route-destination">
        ${escapeRouteHtml(record.destination)}
      </span>
    </td>

    <td>
      <span class="route-vehicle">
        ${escapeRouteHtml(record.vehicle || "—")}
      </span>
    </td>

    <td>
      <span class="route-driver">
        ${escapeRouteHtml(record.driver || "—")}
      </span>
    </td>

    <td>
      <span class="route-priority route-priority--${escapeRouteHtml(record.priority || "routine")}">
        ${escapeRouteHtml(record.priorityLabel || getRoutePriorityLabel(record.priority))}
      </span>
    </td>

    <td class="numeric-cell">
      <span class="route-distance">
        ${escapeRouteHtml(formatRouteDistance(record.estimatedDistance))}
      </span>
    </td>

    <td class="numeric-cell">
      <span class="route-time">
        ${escapeRouteHtml(record.estimatedTravelTime || "—")}
      </span>
    </td>

    <td>
      <span class="status-badge ${statusBadgeClass(record.status)}">
        ${escapeRouteHtml(record.status)}
      </span>
    </td>

    <td>
      <span class="route-departure">
        ${escapeRouteHtml(
            formatRouteDeparture(record.departureDate, record.departureTime),
        )}
      </span>
    </td>

    <td>
      <span class="route-created">
        ${escapeRouteHtml(formatRouteCreated(record.createdAt))}
      </span>
    </td>

    <td>
        <div class="action-buttons">
            <button
            type="button"
            class="action-btn view-route"
            aria-label="View ${escapeRouteHtml(record.routeNumber)}"
            title="View Route"
            >
            <i class="ph ph-eye" aria-hidden="true"></i>
            </button>

            ${
                hasUpdatePermission
                    ? `
                        <button
                        type="button"
                        class="action-btn edit-route"
                        aria-label="Edit ${escapeRouteHtml(record.routeNumber)}"
                        title="${
                            canEdit
                                ? "Edit Route"
                                : "This route can no longer be edited"
                        }"
                        ${canEdit ? "" : "disabled"}
                        >
                        <i class="ph ph-pencil-simple" aria-hidden="true"></i>
                        </button>
                    `
                    : ""
            }

            ${
                hasDeletePermission
                    ? `
                        <button
                        type="button"
                        class="action-btn delete-route"
                        aria-label="Delete ${escapeRouteHtml(record.routeNumber)}"
                        title="${
                            canDelete
                                ? "Delete Route"
                                : "Only Draft or Planned routes can be deleted"
                        }"
                        ${canDelete ? "" : "disabled"}
                        >
                        <i class="ph ph-trash" aria-hidden="true"></i>
                        </button>
                    `
                    : ""
            }
        </div>
    </td>
  `;

    return tr;
}

function renderRoutePagination(total) {
    const info = document.getElementById("routePaginationInfo");
    const pagination = document.getElementById("routePagination");
    if (!info || !pagination) {
        return;
    }
    const pageSize = routePaginationState.pageSize;
    const totalPages = Math.ceil(total / pageSize) || 0;
    if (totalPages === 0) {
        routePaginationState.page = 1;
    } else {
        routePaginationState.page = Math.min(
            Math.max(routePaginationState.page, 1),
            totalPages,
        );
    }
    const page = routePaginationState.page;
    const start = total === 0 ? 0 : (page - 1) * pageSize + 1;
    const end = Math.min(page * pageSize, total);
    /*
    |--------------------------------------------------------------------------
    | Pagination Info
    |--------------------------------------------------------------------------
    */
    const range = document.createElement("strong");
    const totalElement = document.createElement("strong");
    range.textContent = `${start}–${end}`;
    totalElement.textContent = String(total);
    info.replaceChildren(
        document.createTextNode("Showing "),
        range,
        document.createTextNode(" of "),
        totalElement,
        document.createTextNode(" routes"),
    );
    /*
    |--------------------------------------------------------------------------
    | Pagination Buttons
    |--------------------------------------------------------------------------
    */
    const fragment = document.createDocumentFragment();
    const createButton = ({
        label = "",
        ariaLabel,
        iconClass = null,
        disabled = false,
        active = false,
        action,
        pageNumber = null,
    }) => {
        const button = document.createElement("button");
        button.type = "button";
        button.setAttribute("aria-label", ariaLabel);
        button.disabled = disabled;

        if (action) {
            button.dataset.routePage = action;
        }
        if (pageNumber !== null && pageNumber !== undefined) {
            button.dataset.pageNumber = String(pageNumber);
        }
        if (active) {
            button.classList.add("active");
            button.setAttribute("aria-current", "page");
        }

        if (iconClass) {
            const icon = document.createElement("i");
            icon.className = iconClass;
            icon.setAttribute("aria-hidden", "true");
            button.appendChild(icon);
        } else {
            button.textContent = label;
        }
        return button;
    };

    fragment.appendChild(
        createButton({
            ariaLabel: "Previous page",
            iconClass: "ph ph-caret-left",
            disabled: page <= 1 || totalPages === 0,
            action: "prev",
        }),
    );

    window.FleetPagination.getVisiblePages(
        page,
        Math.max(1, totalPages),
    ).forEach((p) => {
        fragment.appendChild(
            createButton({
                label: String(p),
                ariaLabel: `Page ${p}`,
                active: totalPages > 0 && p === page,
                action: "page",
                pageNumber: p,
                disabled: totalPages === 0,
            }),
        );
    });

    fragment.appendChild(
        createButton({
            ariaLabel: "Next page",
            iconClass: "ph ph-caret-right",
            disabled: totalPages === 0 || page >= totalPages,
            action: "next",
        }),
    );

    pagination.replaceChildren(fragment);
}

/* ==========================================
   LEAFLET + NOMINATIM + OSRM
========================================== */
function routeSleep(ms) {
    return new Promise((resolve) => {
        window.setTimeout(resolve, ms);
    });
}

function readRouteGeocodeCache() {
    try {
        return JSON.parse(
            sessionStorage.getItem(ROUTE_GEOCODE_CACHE_KEY) || "{}",
        );
    } catch {
        return {};
    }
}

function writeRouteGeocodeCache(cache) {
    try {
        sessionStorage.setItem(ROUTE_GEOCODE_CACHE_KEY, JSON.stringify(cache));
    } catch {
        // Ignore storage failure.
    }
}

/**
 * Public Nominatim should not be requested rapidly.
 * Cached addresses do not trigger another network request.
 */
async function waitForRouteGeocoderSlot() {
    const minimumGap = 1100;
    const elapsed = Date.now() - routeLastGeocodeRequestAt;
    if (elapsed < minimumGap) {
        await routeSleep(minimumGap - elapsed);
    }
    routeLastGeocodeRequestAt = Date.now();
}

function normalizePhilippineRouteAddress(address) {
    return String(address || "").trim()
        .replace(/\bQ\s*\.?\s*C\b\.?/gi, "Quezon City")
        .replace(/\bBrgy\b\.?/gi, "Barangay")
        .replace(/(?:\s*,?\s*\bPhilippines)+[\s,.]*$/i, "")
        .split(",").map(part => part.trim().replace(/\s+/g, " ")).filter(Boolean).join(", ");
}

async function geocodeRouteLocation(address, supplierPickup = false) {
    const normalized = supplierPickup ? normalizePhilippineRouteAddress(address) : String(address || "").trim();
    if (!normalized) {
        return null;
    }
    const cache = readRouteGeocodeCache();
    const cacheKey = (supplierPickup ? "supplier:" : "") + normalized.toLowerCase();
    if (cache[cacheKey]) {
        return cache[cacheKey];
    }
    /*
    |--------------------------------------------------------------------------
    | Geocoding Query Candidates
    |--------------------------------------------------------------------------
    |
    | The saved RoutePlan value remains NAME ONLY.
    |
    | We only use temporary fallback search terms when the exact
    | hospital name is not indexed by the geocoder.
    |
    */
    const queryCandidates = [normalized];
    const normalizedLower = normalized.toLowerCase();
    /*
    |--------------------------------------------------------------------------
    | Dr. Jose N. Rodriguez Memorial Hospital and Sanitarium
    |--------------------------------------------------------------------------
    |
    | Some geocoders may index the shorter hospital name or its
    | commonly used Tala Hospital name instead of the full current name.
    |
    */
    if (
        !supplierPickup && (normalizedLower ===
            "dr. jose n. rodriguez memorial hospital and sanitarium" ||
        normalizedLower.includes(
            "dr. jose n. rodriguez memorial hospital and sanitarium",
        ))
    ) {
        queryCandidates.push(
            "Dr. Jose N. Rodriguez Memorial Hospital",
            "Tala Hospital",
            "Tala Hospital, Caloocan City",
        );
    }
    /*
    |--------------------------------------------------------------------------
    | Remove duplicate search candidates
    |--------------------------------------------------------------------------
    */
    const uniqueQueries = [
        ...new Set(
            queryCandidates
                .map((query) => String(query || "").trim())
                .filter(Boolean),
        ),
    ];
    let lastError = null;
    for (const searchValue of uniqueQueries) {
        try {
            const searchCacheKey = (supplierPickup ? "supplier:" : "") + searchValue.toLowerCase();
            if (cache[searchCacheKey]) {
                const cachedResult = cache[searchCacheKey];
                /*
                |------------------------------------------------------------------
                | Also cache the original saved name.
                |------------------------------------------------------------------
                */
                cache[cacheKey] = cachedResult;
                writeRouteGeocodeCache(cache);
                return cachedResult;
            }
            await waitForRouteGeocoderSlot();
            const query = encodeURIComponent(/\bPhilippines[\s,.]*$/i.test(searchValue) ? searchValue : `${searchValue}, Philippines`);
            const response = await fetch(
                `https://nominatim.openstreetmap.org/search?format=jsonv2&limit=${supplierPickup ? 5 : 1}&countrycodes=ph&q=${query}`,
                {
                    method: "GET",
                    headers: {
                        Accept: "application/json",
                    },
                },
            );
            if (!response.ok) {
                throw new Error("Unable to search the route location.");
            }
            let results = await response.json();
            if (supplierPickup && Array.isArray(results)) {
                const tokens = value => normalizePhilippineRouteAddress(value).toLowerCase().match(/[\p{L}\p{N}]+/gu) || [];
                const required = tokens(searchValue).filter(token => token !== "barangay");
                results = results.filter(candidate => {
                    const names = new Set(tokens(candidate.display_name));
                    const category = candidate.category || candidate.class;
                    return typeof category === "string" && !["boundary", "place"].includes(category) && required.length > 0
                        && required.every(token => names.has(token));
                });
                if (results.length !== 1) results = [];
            }
            if (!Array.isArray(results) || results.length === 0) {
                lastError = new Error(`Location not found: ${searchValue}`);
                continue;
            }
            const result = {
                lat: Number(results[0].lat),
                lng: Number(results[0].lon),
                displayName: results[0].display_name || normalized,
            };
            if ([results[0].lat, results[0].lon].some(value => value == null || String(value).trim() === "")
                || !Number.isFinite(result.lat) || !Number.isFinite(result.lng) || Math.abs(result.lat) > 90 || Math.abs(result.lng) > 180) {
                lastError = new Error(
                    `Invalid coordinates returned for: ${searchValue}`,
                );
                continue;
            }
            /*
            |--------------------------------------------------------------------------
            | Cache both:
            | 1. The actual query that succeeded
            | 2. The original saved hospital name
            |--------------------------------------------------------------------------
            */
            cache[searchCacheKey] = result;
            cache[cacheKey] = result;
            writeRouteGeocodeCache(cache);
            return result;
        } catch (error) {
            lastError = error;
            continue;
        }
    }
    if (supplierPickup) throw new Error(`Could not verify the supplier route location: ${normalized}. Confirm the pickup and destination coordinates in Edit Route. For an unresolved intermediate stop, verify its address or remove it if it is not needed.`);
    throw new Error(lastError?.message || `Location not found: ${normalized}`);
}

async function initRouteLeafletMap() {
    if (routeLeafletMapInitialized && routeLeafletMap) {
        return routeLeafletMap;
    }
    const mapElement = document.getElementById("routeLeafletMap");
    if (!mapElement) {
        return null;
    }
    if (typeof L === "undefined") {
        console.warn("Leaflet is not available.");
        return null;
    }
    /*
    |--------------------------------------------------------------------------
    | Tala Hospital / DJNRMHS
    |--------------------------------------------------------------------------
    */
    const hospitalLocation = [14.7707, 121.0659];
    routeLeafletMap = L.map(mapElement, {
        zoomControl: true,
        scrollWheelZoom: false,
    }).setView(hospitalLocation, 13);
    L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", {
        maxZoom: 19,
        attribution:
            '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
    }).addTo(routeLeafletMap);
    routeLeafletRouteLayer = L.layerGroup().addTo(routeLeafletMap);
    routeLeafletMarkerLayer = L.layerGroup().addTo(routeLeafletMap);
    routeLeafletVehicleMarkerLayer = L.layerGroup().addTo(routeLeafletMap);
    routeLeafletMapInitialized = true;
    if (typeof ResizeObserver === "function") {
        const map = routeLeafletMap;
        const observer = new ResizeObserver(() => {
            if (mapElement.clientWidth && mapElement.clientHeight) {
                map.invalidateSize({ debounceMoveend: true });
            }
        });
        observer.observe(mapElement);
        map.once("unload", () => observer.disconnect());
    }
    window.setTimeout(() => {
        routeLeafletMap?.invalidateSize();
    }, 150);
    return routeLeafletMap;
}

function clearRouteLeafletMap() {
    if (routeLeafletRouteLayer) {
        routeLeafletRouteLayer.clearLayers();
    }
    if (routeLeafletMarkerLayer) {
        routeLeafletMarkerLayer.clearLayers();
    }
    if (routeLeafletVehicleMarkerLayer) {
        routeLeafletVehicleMarkerLayer.clearLayers();
    }
    routeLeafletVehicleMarker = null;
    routeLastTrackedVehicle = null;
    routeLeafletOverviewVehicleMarkers = [];
}

function createRouteMarkerIcon(type, label = "") {
    let markerClass = "route-map-marker";
    let content = "";

    if (type === "hospital" || type === "facility") {
        markerClass += " route-map-marker-hospital";
        content = `
            <i
                class="ph ph-hospital"
                aria-hidden="true"
            ></i>
        `;
    } else if (type === "origin") {
        markerClass += " route-map-marker-origin";
        content = `
            <i
                class="ph ph-hospital"
                aria-hidden="true"
            ></i>
        `;
    } else if (type === "destination") {
        markerClass += " route-map-marker-destination";
        content = `
            <i
                class="ph ph-map-pin"
                aria-hidden="true"
            ></i>
        `;
    } else {
        markerClass += " route-map-marker-stop";
        content = escapeRouteHtml(label);
    }
    return L.divIcon({
        className: "hims-route-marker-icon",
        html: `
            <div class="${markerClass}">
                ${content}
            </div>
        `,
        iconSize: [36, 36],
        iconAnchor: [18, 18],
        popupAnchor: [0, -22],
    });
}

function createLiveVehicleIcon(heading = 0) {
    const safeHeading = Number.isFinite(Number(heading)) ? Number(heading) : 0;

    return L.divIcon({
        className: "hims-live-vehicle-icon",
        html: `
            <div
                class="route-live-vehicle-marker"
                style="transform: rotate(${safeHeading}deg);"
                aria-label="Live vehicle position"
            >
                <i class="ph-fill ph-navigation"></i>
            </div>
        `,
        iconSize: [42, 42],
        iconAnchor: [21, 21],
        popupAnchor: [0, -22],
    });
}

function renderRouteVehicleMarker(markerLayer, currentMarker, trackedVehicle) {
    if (!markerLayer) {
        return currentMarker || null;
    }
    if (
        !trackedVehicle ||
        !trackedVehicle.has_location ||
        !trackedVehicle.location
    ) {
        if (currentMarker) {
            currentMarker.remove();
        }
        return null;
    }
    const location = trackedVehicle.location;
    const latitude = Number(location.latitude);
    const longitude = Number(location.longitude);
    if (!Number.isFinite(latitude) || !Number.isFinite(longitude)) {
        if (currentMarker) {
            currentMarker.remove();
        }
        return null;
    }
    const ageSeconds = Number(location.age_seconds);
    if (Number.isFinite(ageSeconds) && ageSeconds > 120) {
        if (currentMarker) {
            currentMarker.remove();
        }

        return null;
    }
    const heading = Number(location.heading);
    const driverName = String(location.driver || "").trim() || "Unassigned";
    const speed =
        location.speed !== null && location.speed !== undefined
            ? `${Number(location.speed).toFixed(1)} km/h`
            : "—";
    const popupHtml = `
        <strong>
            ${escapeRouteHtml(trackedVehicle.vehicle_label || "Vehicle")}
        </strong>
        <br>
        <strong>Plate:</strong>
        ${escapeRouteHtml(trackedVehicle.plate_number || "—")}
        <br>
        <strong>Driver:</strong>
        ${escapeRouteHtml(driverName)}
        <br>
        <strong>Status:</strong>
        ${escapeRouteHtml(trackedVehicle.vehicle_status || "—")}
        <br>
        <strong>Speed:</strong>
        ${escapeRouteHtml(speed)}
        <br>
        <strong>GPS Age:</strong>
        ${
            Number.isFinite(ageSeconds)
                ? `${Math.max(0, Math.floor(ageSeconds))}s ago`
                : "Unknown"
        }
    `;
    const icon = createLiveVehicleIcon(Number.isFinite(heading) ? heading : 0);
    if (!currentMarker) {
        return L.marker([latitude, longitude], {
            icon,
            zIndexOffset: 1000,
        })
            .addTo(markerLayer)
            .bindPopup(popupHtml);
    }
    currentMarker.setLatLng([latitude, longitude]);
    currentMarker.setIcon(icon);
    currentMarker.setPopupContent(popupHtml);
    return currentMarker;
}

async function loadRoutePlanningVehicleLocation(record) {
    if (!record?.vehicleId) {
        routeLastTrackedVehicle = null;
        if (routeLeafletVehicleMarker) {
            routeLeafletVehicleMarker.remove();
            routeLeafletVehicleMarker = null;
        }
        window.updateFullRouteMapVehicleLocation?.(null, record);
        return;
    }
    if (!routeLeafletVehicleMarkerLayer) {
        return;
    }
    try {
        const response = await fetch("/tracking/vehicles", {
            method: "GET",
            headers: {
                Accept: "application/json",
                "X-Requested-With": "XMLHttpRequest",
            },
            credentials: "same-origin",
            cache: "no-store",
        });
        const data = await response.json();
        if (!response.ok) {
            throw new Error(
                data.message || "Unable to load live vehicle location.",
            );
        }
        const vehicles = Array.isArray(data.vehicles) ? data.vehicles : [];
        const trackedVehicle =
            vehicles.find(
                (vehicle) =>
                    String(vehicle.vehicle_id) === String(record.vehicleId),
            ) || null;
        routeLastTrackedVehicle = trackedVehicle;
        routeLeafletVehicleMarker = renderRouteVehicleMarker(
            routeLeafletVehicleMarkerLayer,
            routeLeafletVehicleMarker,
            trackedVehicle,
        );
        window.updateFullRouteMapVehicleLocation?.(trackedVehicle, record);
    } catch (error) {
        console.error("Route Planning vehicle tracking failed:", error);
    }
}

function initRouteFleetGpsListener() {
    if (document.documentElement.dataset.routeGpsListener === "true") {
        return;
    }

    document.documentElement.dataset.routeGpsListener = "true";

    window.addEventListener("fleet:gps-location-updated", (event) => {
        const detail = event.detail || {};
        const vehicleId = detail.vehicleId;
        const location = detail.location;

        const currentRecord = getCurrentRoutePlanningMapRecord();

        if (
            !currentRecord ||
            !currentRecord.vehicleId ||
            !vehicleId ||
            String(currentRecord.vehicleId) !== String(vehicleId)
        ) {
            return;
        }

        if (
            !location ||
            !Number.isFinite(Number(location.latitude)) ||
            !Number.isFinite(Number(location.longitude))
        ) {
            return;
        }

        /*
         * Keep existing vehicle metadata when available.
         * Only update the live GPS data.
         */
        const existingVehicle = routeLastTrackedVehicle || {};

        routeLastTrackedVehicle = {
            ...existingVehicle,

            vehicle_id: vehicleId,

            vehicle_label:
                existingVehicle.vehicle_label ||
                currentRecord.vehicle ||
                "Vehicle",

            plate_number: existingVehicle.plate_number || "—",

            vehicle_status: existingVehicle.vehicle_status || "On Trip",

            has_location: true,

            location: {
                ...(existingVehicle.location || {}),

                latitude: Number(location.latitude),

                longitude: Number(location.longitude),

                speed: location.speed ?? null,

                heading: location.heading ?? null,

                accuracy: location.accuracy ?? null,

                age_seconds: 0,

                recorded_at: new Date().toISOString(),
            },
        };

        /*
         * Update Route Planning vehicle marker
         * immediately from the phone GPS.
         */
        if (routeLeafletVehicleMarkerLayer) {
            routeLeafletVehicleMarker = renderRouteVehicleMarker(
                routeLeafletVehicleMarkerLayer,
                routeLeafletVehicleMarker,
                routeLastTrackedVehicle,
            );
        }

        /*
         * Forward the exact same live vehicle state
         * to the Full Route Map.
         */
        if (typeof window.updateFullRouteMapVehicleLocation === "function") {
            window.updateFullRouteMapVehicleLocation(
                routeLastTrackedVehicle,
                currentRecord,
            );
        }
    });
}

function addRouteMarkerToLayer(
    markerLayer,
    type,
    coordinate,
    label,
    popupHtml = "",
) {
    if (!markerLayer) return null;
    if (!hasValidRouteCoordinate(coordinate)) return null;

    const marker = L.marker(coordinate, {
        icon: createRouteMarkerIcon(type, label),
    });

    if (popupHtml) {
        marker.bindPopup(popupHtml);
    }

    marker.addTo(markerLayer);

    return marker;
}

function hasValidRouteCoordinate(coordinateOrLat, longitude = null) {
    let latitude = coordinateOrLat;
    let lng = longitude;

    if (Array.isArray(coordinateOrLat)) {
        latitude = coordinateOrLat[0];
        lng = coordinateOrLat[1];
    } else if (coordinateOrLat && typeof coordinateOrLat === "object") {
        latitude = coordinateOrLat.lat;
        lng = coordinateOrLat.lng;
    }

    if (
        latitude === null ||
        latitude === undefined ||
        latitude === "" ||
        lng === null ||
        lng === undefined ||
        lng === ""
    ) {
        return false;
    }

    const numericLatitude = Number(latitude);
    const numericLongitude = Number(lng);

    return (
        Number.isFinite(numericLatitude) &&
        Number.isFinite(numericLongitude) &&
        numericLatitude >= -90 &&
        numericLatitude <= 90 &&
        numericLongitude >= -180 &&
        numericLongitude <= 180
    );
}

function makeRouteCoordinate(lat, lng, displayName = "") {
    if (!hasValidRouteCoordinate(lat, lng)) {
        return null;
    }
    return {
        lat: Number(lat),
        lng: Number(lng),
        displayName: String(displayName || "").trim(),
    };
}
/**
 * Render all active hospitals/facilities on
 * the default Route Planning map.
 */
function renderRoutePlanningHospitalOverview(facilities) {
    if (!routeLeafletMap || !routeLeafletMarkerLayer) {
        return;
    }
    routeLeafletMarkerLayer.clearLayers();
    const locations = new Map();
    const list = Array.isArray(facilities)
        ? facilities
        : [];
    for (const facility of list) {
        if (!hasValidRouteCoordinate(facility?.latitude, facility?.longitude)) {
            continue;
        }
        const coordinate = [Number(facility.latitude), Number(facility.longitude)];
        const key = coordinate.join(",");
        if (!locations.has(key)) {
            locations.set(key, { coordinate, facilities: [] });
        }
        locations.get(key).facilities.push(facility);
    }

    const bounds = [];
    for (const { coordinate, facilities: grouped } of locations.values()) {
        const count = grouped.length;
        const title = count === 1 ? grouped[0].name || "Facility" : `${count} facilities at this location`;
        const size = count === 1 ? 16 : 24;
        const icon = L.divIcon({
            className: "route-overview-pin",
            html: count === 1 ? "" : String(count),
            iconSize: [size, size],
            iconAnchor: [size / 2, size / 2],
            popupAnchor: [0, -size / 2],
        });
        const details = grouped.map((facility) => {
            const address = [facility.address, facility.city, facility.province].filter(Boolean).join(", ");
            return `<strong>${escapeRouteHtml(facility.name || "Facility")}</strong>
                ${address ? `<br>${escapeRouteHtml(address)}` : ""}
                ${facility.type ? `<br>${escapeRouteHtml(facility.type)}` : ""}`;
        });
        L.marker(coordinate, { icon, title, riseOnHover: true })
            .bindPopup(count === 1 ? details[0] : `<strong>${title}</strong>
                <ul class="route-overview-popup">${details.map((detail) => `<li>${detail}</li>`).join("")}</ul>`)
            .addTo(routeLeafletMarkerLayer);
        bounds.push(coordinate);
    }
    if (bounds.length > 0) {
        routeLeafletMap.fitBounds(bounds, {
            padding: [40, 40],
            maxZoom: 13,
        });
    }
}
/**
 * Render all currently available vehicle GPS
 * positions on the default overview map.
 *
 * Only vehicles with valid and recent GPS
 * locations are displayed.
 */
function renderRoutePlanningOverviewVehicles(vehicles) {
    if (!routeLeafletMap || !routeLeafletVehicleMarkerLayer) {
        return;
    }
    routeLeafletVehicleMarkerLayer.clearLayers();
    routeLeafletOverviewVehicleMarkers = [];
    const list = Array.isArray(vehicles)
        ? vehicles
        : [];
    list.forEach((vehicle) => {
        if (
            !vehicle ||
            vehicle.has_location !== true ||
            !vehicle.location
        ) {
            return;
        }
        const latitude = Number(vehicle.location.latitude);
        const longitude = Number(vehicle.location.longitude);
        if (
            !Number.isFinite(latitude) ||
            !Number.isFinite(longitude)
        ) {
            return;
        }
        const ageSeconds = Number(
            vehicle.location.age_seconds,
        );
        if (
            Number.isFinite(ageSeconds) &&
            ageSeconds > 120
        ) {
            return;
        }
        const marker = renderRouteVehicleMarker(
            routeLeafletVehicleMarkerLayer,
            null,
            vehicle,
        );
        if (marker) {
            routeLeafletOverviewVehicleMarkers.push(
                marker,
            );
        }
    });
}
/**
 * Load and render the default Hospital & Fleet
 * Overview state.
 */
async function renderRoutePlanningOverview() {
    const viewToken = routeMapViewToken;
    await initRouteLeafletMap();
    if (!routeLeafletMap) {
        return;
    }
    if (
        typeof window.fetchRoutePlanningMapOverview !==
        "function"
    ) {
        return;
    }
    let facilities = [];
    try {
        facilities =
            window.getRoutePlanningMapFacilities?.() || [];

        if (facilities.length === 0) {
            facilities =
                await window.fetchRoutePlanningMapOverview();
        }
    } catch (error) {
        console.error(
            "Unable to load Route Planning map facilities:",
            error,
        );
    }
    if (viewToken !== routeMapViewToken) {
        return;
    }
    routeLeafletRouteLayer?.clearLayers();
    routeLeafletMarkerLayer?.clearLayers();
    routeLeafletVehicleMarkerLayer?.clearLayers();
    routeLeafletVehicleMarker = null;
    routeLeafletOverviewVehicleMarkers = [];
    renderRoutePlanningHospitalOverview(
        facilities,
    );
    try {
        const response = await fetch(
            "/tracking/vehicles",
            {
                method: "GET",
                headers: {
                    Accept: "application/json",
                    "X-Requested-With":
                        "XMLHttpRequest",
                },
                credentials: "same-origin",
                cache: "no-store",
            },
        );

        if (response.ok) {
            const data = await response.json();
            if (viewToken === routeMapViewToken) {
                renderRoutePlanningOverviewVehicles(
                    Array.isArray(data.vehicles)
                        ? data.vehicles
                        : [],
                );
            }
        }
    } catch (error) {
        console.warn(
            "Unable to load overview vehicle locations:",
            error,
        );
    }
    window.setTimeout(() => {
        routeLeafletMap?.invalidateSize();
    }, 100);
}
/**
 * Convert route addresses into coordinates.
 *
 * Order:
 * Origin → Stop 1 → Stop 2 → ... → Destination
 */
function trustedInternalRoutePoints(record) {
    if (record?.internalRouteOnly !== true) return null;
    const context = record.internalRoute;
    const points = context?.provider_coordinates;
    if (context?.origin !== record.origin || context?.destination !== record.destination
        || record.stops?.length || !Array.isArray(points) || points.length !== 2
        || points.some(point => !Number.isFinite(point?.latitude) || Math.abs(point.latitude) > 90
            || !Number.isFinite(point?.longitude) || Math.abs(point.longitude) > 180)) {
        return null;
    }
    return points;
}

function mayUsePublicRouteProviders(record) {
    return record?.internalRouteOnly === false && !record.internalRoute;
}

async function geocodeRouteRecord(record, options = {}) {
    if (!record || !record.origin || !record.destination) {
        throw new Error("Origin and destination are required.");
    }
    if (!mayUsePublicRouteProviders(record)) {
        const points = trustedInternalRoutePoints(record);
        if (!points) {
            throw new Error("Approved facility coordinates or route privacy classification are unavailable.");
        }
        return {
            origin: { lat: points[0].latitude, lng: points[0].longitude, displayName: record.origin },
            stops: [],
            destination: { lat: points[1].latitude, lng: points[1].longitude, displayName: record.destination },
        };
    }
    const savedCoordinate = (latitude, longitude, displayName) => {
        const values = [latitude, longitude];
        if (values.some((value) =>
            !["number", "string"].includes(typeof value) || String(value).trim() === ""
        )) {
            return null;
        }
        const lat = Number(latitude);
        const lng = Number(longitude);
        return Number.isFinite(lat) && Number.isFinite(lng) &&
            Math.abs(lat) <= 90 && Math.abs(lng) <= 180
            ? { lat, lng, displayName }
            : null;
    };
    const supplier = record.supplierPickup === true;
    const useSaved = supplier ? record.supplierCoordinatesConfirmed === true : options.usePersistedCoordinates === true;
    const origin = (useSaved && savedCoordinate(
        record.originLatitude, record.originLongitude, record.origin,
    )) || await geocodeRouteLocation(record.origin, supplier);
    const stops = Array.isArray(record.stops)
        ? record.stops.map((stop) => String(stop || "").trim()).filter(Boolean)
        : [];
    const stopCoordinates = [];
    for (let index = 0; index < stops.length; index++) {
        const location = stops[index];
        const saved = options.usePersistedCoordinates === true ? record.stopCoordinates?.[index] : null;
        const matches = saved && String(saved.location || "").trim() === location;
        const coordinate = (matches && savedCoordinate(
            saved.latitude, saved.longitude, location,
        )) || await geocodeRouteLocation(location, supplier);
        stopCoordinates.push({
            ...(matches && saved.id != null ? { id: saved.id } : {}),
            location,
            coordinate,
        });
    }
    const destination = (useSaved && savedCoordinate(
        record.destinationLatitude, record.destinationLongitude, record.destination,
    )) || await geocodeRouteLocation(record.destination, supplier);
    return {
        origin,
        stops: stopCoordinates,
        destination,
    };
}

async function requestOsrmOptimizedTrip(routeCoordinates) {
    const coordinates = [
        routeCoordinates.origin,
        ...routeCoordinates.stops.map((stop) => stop.coordinate),
        routeCoordinates.destination,
    ];
    const coordinateString = coordinates
        .map((point) => `${point.lng},${point.lat}`)
        .join(";");
    const url =
        `https://router.project-osrm.org/trip/v1/driving/${coordinateString}` +
        "?source=first" +
        "&destination=last" +
        "&roundtrip=false" +
        "&overview=full" +
        "&geometries=geojson" +
        "&steps=false";
    const response = await fetch(url, {
        headers: {
            Accept: "application/json",
        },
    });
    if (!response.ok) {
        throw new Error(
            `OSRM Trip request failed with status ${response.status}.`,
        );
    }
    const data = await response.json();
    if (
        data?.code !== "Ok" ||
        !Array.isArray(data.trips) ||
        data.trips.length === 0
    ) {
        throw new Error(
            data?.message || "No optimized driving route was found.",
        );
    }
    return {
        trip: data.trips[0],
        waypoints: Array.isArray(data.waypoints) ? data.waypoints : [],
    };
}

function getOptimizedRouteStops(originalStops, waypoints) {
    if (
        !Array.isArray(originalStops) ||
        originalStops.length === 0 ||
        !Array.isArray(waypoints)
    ) {
        return originalStops || [];
    }
    const entries = [];
    for (
        let originalIndex = 0;
        originalIndex < originalStops.length;
        originalIndex++
    ) {
        const waypoint = waypoints[originalIndex + 1];
        if (!waypoint) {
            continue;
        }

        entries.push({
            location: originalStops[originalIndex],
            originalStopIndex: originalIndex,
            optimizedPosition: Number(waypoint.waypoint_index),
        });
    }
    entries.sort((a, b) => a.optimizedPosition - b.optimizedPosition);
    return entries;
}

/**
 * Request a traffic-aware route from Laravel/TomTom.
 *
 * Coordinates are already geocoded by
 * geocodeRouteRecord().
 */
async function requestTomTomRoute(routeCoordinates, record) {
    const calculationMode = record?.calculationMode || "legacy";
    if (!["legacy", "planned"].includes(calculationMode)) {
        throw routeSemanticError("ROUTE_DEPARTURE_MODE_UNSUPPORTED", "This departure calculation mode is not supported.");
    }
    if (calculationMode === "planned" && !isPlannedRoutePreviewEnabled()) {
        throw routeSemanticError("ROUTE_PLANNED_MODE_DISABLED", "Planned departure previews are not enabled.");
    }
    const coordinates = [
        routeCoordinates.origin,
        ...routeCoordinates.stops.map((stop) => stop.coordinate),
        routeCoordinates.destination,
    ];
    const payload = {
        coordinates: coordinates.map((point) => ({
            latitude: point.lat,
            longitude: point.lng,
        })),
    };
    if (record?.includeComparison === true) {
        payload.include_comparison = true;
    }
    if (record?.reservationId) {
        payload.reservation_id = Number(record.reservationId);
    }
    /*
    |--------------------------------------------------------------------------
    | Use the RoutePlan scheduled departure time
    |--------------------------------------------------------------------------
    |
    | TomTom supports departAt for time-aware routing.
    |
    */
    if (calculationMode === "planned") {
        payload.departure_mode = "planned";
        if (record?.routeId && Number.isSafeInteger(record.expectedEstimateRevision)) {
            payload.route_id = Number(record.routeId);
            payload.expected_estimate_revision = record.expectedEstimateRevision;
            payload.intended_operation = record.intendedOperation;
            payload.target_status = record.targetStatus;
            payload.stop_labels = routeCoordinates.stops.map(stop => stop.location);
        }
    } else if (record?.departureDate && record?.departureTime) {
        payload.depart_at = `${record.departureDate}T${record.departureTime}:00`;
    }
    const response = await routeApiRequest(`${ROUTE_API_BASE}/traffic-route`, {
        method: "POST",
        body: JSON.stringify(payload),
    });
    let departureContext = null;
    if (calculationMode === "planned") {
        departureContext = normalizeRouteDepartureContext(response.departure_context);
        if (!response.success || typeof response.save_eligible !== "boolean" || !departureContext ||
            response.calculation?.provider !== "TomTom" ||
            response.calculation?.routing_context?.depart_at !== departureContext.depart_at) {
            throw routeSemanticError("ROUTE_DEPARTURE_CONTEXT_INVALID", "The server departure context could not be verified. Calculate the route again.");
        }
        if (response.save_eligible === true && (response.apply_eligible !== true ||
            typeof response.optimization_proof !== "string" || !response.optimization_proof || response.optimization_proof.length > 10000 ||
            !record?.routeId || !Number.isSafeInteger(response.expected_estimate_revision) || response.expected_estimate_revision < 0 ||
            response.expected_estimate_revision !== record.expectedEstimateRevision ||
            response.intended_operation !== record.intendedOperation || response.target_status !== record.targetStatus)) {
            throw routeSemanticError("ROUTE_DEPARTURE_CONTEXT_INVALID", "The server planned Save eligibility is incomplete or stale. Calculate the route again.");
        }
    } else if (response.departure_context || response.calculation || response.save_eligible === false) {
        throw routeSemanticError("ROUTE_DEPARTURE_CONTEXT_INVALID", "The calculation mode does not match this request. No route changes were applied.");
    }
    const data = calculationMode === "planned" ? response.calculation : response;
    if (calculationMode === "planned" && (!Array.isArray(data.points) || data.points.some(point =>
        typeof point?.latitude !== "number" || !Number.isFinite(point.latitude) || Math.abs(point.latitude) > 90 ||
        typeof point?.longitude !== "number" || !Number.isFinite(point.longitude) || Math.abs(point.longitude) > 180))) {
        throw routeSemanticError("ROUTE_DEPARTURE_CONTEXT_INVALID", "The planned preview geometry is invalid. No form changes were applied.");
    }
    if (
        !response.success ||
        !Array.isArray(data.points) ||
        data.points.length < 2
    ) {
        throw new Error(
            data.message || "TomTom did not return usable route geometry.",
        );
    }
    /*
    |--------------------------------------------------------------------------
    | Convert TomTom points into Leaflet coordinates
    |--------------------------------------------------------------------------
    */
    const latLngs = data.points
        .map((point) => [Number(point.latitude), Number(point.longitude)])
        .filter(([lat, lng]) => Number.isFinite(lat) && Number.isFinite(lng));
    if (latLngs.length < 2) {
        throw new Error("TomTom returned invalid route geometry.");
    }
    /*
    |--------------------------------------------------------------------------
    | Create Leaflet-compatible GeoJSON
    |--------------------------------------------------------------------------
    */
    const geometry = {
        type: "LineString",
        coordinates: data.points
            .map((point) => [Number(point.longitude), Number(point.latitude)])
            .filter(
                ([lng, lat]) => Number.isFinite(lng) && Number.isFinite(lat),
            ),
    };
    return {
        calculationMode,
        departureContext,
        saveEligible: calculationMode !== "planned" || response.save_eligible === true,
        applyEligible: calculationMode === "planned" ? response.apply_eligible === true : true,
        expectedEstimateRevision: calculationMode === "planned" ? response.expected_estimate_revision : null,
        intendedOperation: response.intended_operation || null,
        targetStatus: response.target_status || null,
        plannedStopOrder: calculationMode === "planned" ? orderRouteWaypoints(routeCoordinates.stops.map((_, index) => index), data.optimized_waypoints) : null,
        routingMetrics: calculationMode === "planned" ? {
            distanceMeters: normalizeRouteMetric(data.distance_meters),
            travelTimeSeconds: normalizeRouteMetric(data.travel_time_seconds),
            trafficDelaySeconds: normalizeRouteMetric(data.traffic_delay_seconds),
        } : null,
        provider: data.provider || "TomTom",
        comparison: data.comparison || null,
        distanceKm: calculationMode === "planned" ? normalizeRouteMetric(data.distance_km) :
            data.distance_km !== null && data.distance_km !== undefined
                ? Number(data.distance_km)
                : null,
        durationMinutes:
            data.travel_time_minutes !== null &&
            data.travel_time_minutes !== undefined
                ? (calculationMode === "planned" ? normalizeRouteMetric(data.travel_time_minutes) : Math.ceil(Number(data.travel_time_minutes)))
                : null,
        trafficDelayMinutes: calculationMode === "planned"
            ? (normalizeRouteMetric(data.traffic_delay_seconds) === null ? null : normalizeRouteMetric(data.traffic_delay_seconds) / 60)
            :
            data.traffic_delay_minutes !== null &&
            data.traffic_delay_minutes !== undefined
                ? Number(data.traffic_delay_minutes)
                : 0,
        noTrafficTravelTimeSeconds: data.no_traffic_travel_time_seconds,
        historicTrafficTravelTimeSeconds:
            data.historic_traffic_travel_time_seconds,
        liveTrafficTravelTimeSeconds: data.live_traffic_travel_time_seconds,
        trafficLengthMeters: data.traffic_length_meters,
        optimizationProof: calculationMode === "planned" ? response.optimization_proof || null : data.optimization_proof || null,
        optimizedWaypoints: Object.prototype.hasOwnProperty.call(data, "optimized_waypoints")
            ? data.optimized_waypoints
            : [],
        /*
        |--------------------------------------------------------------------------
        | Turn-by-Turn Navigation Instructions
        |--------------------------------------------------------------------------
        |
        | Passed from Laravel/TomTom so Full Map can determine:
        | - next maneuver
        | - maneuver location
        | - route offset
        | - message
        | - road/street
        | - turn angle
        |--------------------------------------------------------------------------
        */
        instructions: Array.isArray(data.instructions) ? data.instructions : [],
        points: latLngs,
        geometry,
        raw: calculationMode === "planned" ? null : data,
    };
}

/**
 * Request an actual driving route from OSRM.
 *
 * IMPORTANT:
 * OSRM coordinate format:
 * longitude,latitude
 */
async function requestOsrmRoute(routeCoordinates) {
    const coordinates = [
        routeCoordinates.origin,
        ...routeCoordinates.stops.map((stop) => stop.coordinate),
        routeCoordinates.destination,
    ];
    const coordinateString = coordinates
        .map((point) => `${point.lng},${point.lat}`)
        .join(";");
    const url =
        `https://router.project-osrm.org/route/v1/driving/${coordinateString}` +
        "?overview=full&geometries=geojson&steps=false";

    const response = await fetch(url, {
        headers: {
            Accept: "application/json",
        },
    });
    if (!response.ok) {
        throw new Error("Unable to calculate the driving route.");
    }
    const data = await response.json();
    if (
        data?.code !== "Ok" ||
        !Array.isArray(data.routes) ||
        data.routes.length === 0
    ) {
        throw new Error(
            "No driving route was found between the selected locations.",
        );
    }
    return data.routes[0];
}

function normalizeRouteMetric(value) {
    if (
        (typeof value !== "number" && typeof value !== "string") ||
        (typeof value === "string" && value.trim() === "")
    ) {
        return null;
    }
    const metric = Number(value);
    return Number.isFinite(metric) && metric >= 0 ? metric : null;
}

async function calculateTrafficRouteFromCoordinates(
    routeCoordinates,
    record = {},
) {
    if (!routeCoordinates?.origin || !routeCoordinates?.destination) {
        throw new Error(
            "Valid origin and destination coordinates are required.",
        );
    }
    try {
        const trafficRoute = await requestTomTomRoute(routeCoordinates, record);

        return {
            ...trafficRoute,
            routeCoordinates,
            originalRouteCoordinates: routeCoordinates,
            fallback: false,
        };
    } catch (tomTomError) {
        if (isRouteSemanticError(tomTomError) || record?.calculationMode === "planned") throw tomTomError;
        console.warn(
            "[Route Pipeline] TomTom return route failed. Using OSRM fallback.",
            tomTomError,
        );
        const osrmRoute = await requestOsrmRoute(routeCoordinates);
        const distanceMeters = normalizeRouteMetric(
            Object.prototype.hasOwnProperty.call(osrmRoute, "distance")
                ? osrmRoute.distance
                : osrmRoute.distanceMeters,
        );
        const durationSeconds = normalizeRouteMetric(
            Object.prototype.hasOwnProperty.call(osrmRoute, "duration")
                ? osrmRoute.duration
                : osrmRoute.durationSeconds,
        );
        return {
            provider: "OSRM",
            calculationMode: "legacy",
            departureContext: null,
            distanceKm: distanceMeters === null ? null : distanceMeters / 1000,
            durationMinutes: durationSeconds === null ? null : durationSeconds / 60,
            trafficDelayMinutes: 0,
            optimizedWaypoints: [],
            instructions: [],
            points: osrmRoute.points || [],
            geometry: osrmRoute.geometry || null,
            route: osrmRoute,
            routeCoordinates,
            originalRouteCoordinates: routeCoordinates,
            fallback: true,
        };
    }
}
/**
 * Draw an OSRM GeoJSON route onto Leaflet.
 */
function drawRouteOnMapTarget({
    map,
    routeLayer,
    markerLayer,
    route,
    routeCoordinates,
    record,
}) {
    if (!map || !routeLayer || !markerLayer || !route?.geometry) {
        return null;
    }
    routeLayer.clearLayers();
    markerLayer.clearLayers();
    const geoJsonRoute = L.geoJSON(route.geometry, {
        style: {
            weight: 6,
            opacity: 0.85,
        },
    }).addTo(routeLayer);
    addRouteMarkerToLayer(
        markerLayer,
        "origin",
        [routeCoordinates.origin.lat, routeCoordinates.origin.lng],
        "Origin",
        `
            <strong>Origin</strong><br>
            ${escapeRouteHtml(record.origin || "—")}
        `,
    );
    routeCoordinates.stops.forEach((stop, index) => {
        const stopNumber = index + 1;
        addRouteMarkerToLayer(
            markerLayer,
            "stop",
            [stop.coordinate.lat, stop.coordinate.lng],
            String(stopNumber),
            `
            <strong>Stop ${stopNumber}</strong><br>
            ${escapeRouteHtml(stop.location || "—")}
        `,
        );
    });
    addRouteMarkerToLayer(
        markerLayer,
        "destination",
        [routeCoordinates.destination.lat, routeCoordinates.destination.lng],
        "Destination",
        `
            <strong>Destination</strong><br>
            ${escapeRouteHtml(record.destination || "—")}
        `,
    );
    const bounds = geoJsonRoute.getBounds();
    if (bounds?.isValid?.()) {
        map.fitBounds(bounds, {
            padding: [40, 40],
        });
    }
    return geoJsonRoute;
}
/**
 * Main routing function.
 *
 * This is reusable by:
 * - Route map preview
 * - Optimize Route button
 *
 * options.draw = false
 * can calculate a route without drawing it.
 */
async function calculateRouteWithOsrm(record, options = {}) {
    if (!mayUsePublicRouteProviders(record)) return null;
    const map = await initRouteLeafletMap();
    if (options.draw !== false && !map) {
        return null;
    }
    if (!record || !record.origin || !record.destination) {
        return null;
    }
    const requestToken = ++routeRoutingRequestToken;
    try {
        const routeCoordinates = await geocodeRouteRecord(record, options);
        if (requestToken !== routeRoutingRequestToken) {
            return null;
        }
        const route = await requestOsrmRoute(routeCoordinates);
        if (requestToken !== routeRoutingRequestToken) {
            return null;
        }
        /*
        |--------------------------------------------------------------------------
        | OSRM result
        |--------------------------------------------------------------------------
        */
        const distanceMeters = Number(route.distance || 0);
        const durationSeconds = Number(route.duration || 0);
        const distanceKm = distanceMeters > 0 ? distanceMeters / 1000 : null;
        const durationMinutes =
            durationSeconds > 0 ? Math.ceil(durationSeconds / 60) : null;
        if (options.draw !== false) {
            drawRouteOnLeaflet(route, routeCoordinates, record);
        }
        return {
            provider: "OSRM",
            distanceKm:
                distanceKm !== null ? Number(distanceKm.toFixed(2)) : null,
            durationMinutes,
            instructions: [],
            geometry: route.geometry,
            route,
            routeCoordinates,
        };
    } catch (error) {
        /*
        |--------------------------------------------------------------------------
        | Silent preview failures should not create red console noise.
        |--------------------------------------------------------------------------
        */
        if (options.silent !== true) {
            console.error("Route calculation failed:", error);
        }
        if (options.silent !== true && typeof showToast === "function") {
            showToast(
                error.message || "Unable to calculate the route.",
                "error",
            );
        }
        throw error;
    }
}

function orderRouteWaypoints(stops, waypoints = []) {
    if (!Array.isArray(stops) || !Array.isArray(waypoints)) {
        throw new Error("TomTom returned an invalid waypoint permutation.");
    }
    if (stops.length < 2 && waypoints.length === 0) {
        return stops.slice();
    }
    if (waypoints.length !== stops.length) {
        throw new Error("TomTom returned an invalid waypoint permutation.");
    }
    const providedIndexes = new Set();
    const optimizedIndexes = new Set();
    const orderedStops = new Array(stops.length);
    for (const waypoint of waypoints) {
        const providedIndex = waypoint?.providedIndex;
        const optimizedIndex = waypoint?.optimizedIndex;
        if (
            !Number.isInteger(providedIndex) || !Number.isInteger(optimizedIndex) ||
            providedIndex < 0 || providedIndex >= stops.length ||
            optimizedIndex < 0 || optimizedIndex >= stops.length ||
            providedIndexes.has(providedIndex) || optimizedIndexes.has(optimizedIndex)
        ) {
            throw new Error("TomTom returned an invalid waypoint permutation.");
        }
        providedIndexes.add(providedIndex);
        optimizedIndexes.add(optimizedIndex);
        orderedStops[optimizedIndex] = stops[providedIndex];
    }
    return orderedStops;
}

/**
 * Traffic-aware routing with OSRM fallback.
 *
 * Primary:
 * TomTom
 *
 * Fallback:
 * Existing OSRM
 */
async function calculateRouteWithTraffic(record, options = {}) {
    if (!mayUsePublicRouteProviders(record) &&
        (record?.calculationMode !== "planned" || !trustedInternalRoutePoints(record))) {
        throw new Error("Use planned routing with approved facility coordinates. Public geocoding is unavailable for this route.");
    }
    const cooldown = typeof getRouteTrafficRateLimitError === "function"
        ? getRouteTrafficRateLimitError(record?.includeComparison === true) : null;
    if (cooldown) throw cooldown;
    const map = await initRouteLeafletMap();
    if (options.draw !== false && !map) {
        return null;
    }
    if (!record || !record.origin || !record.destination) {
        return null;
    }
    const requestToken = ++routeRoutingRequestToken;
    const isCurrent = () => requestToken === routeRoutingRequestToken &&
        (typeof options.isCurrent !== "function" || options.isCurrent());
    try {
        /*
        |--------------------------------------------------------------------------
        | Geocode route locations
        |--------------------------------------------------------------------------
        */
        const routeCoordinates = await geocodeRouteRecord(record);
        if (!isCurrent()) {
            return null;
        }
        /*
        |--------------------------------------------------------------------------
        | Primary: TomTom Traffic-Aware Routing
        |--------------------------------------------------------------------------
        */
        try {
            const trafficRoute = await requestTomTomRoute(
                routeCoordinates,
                record,
            );
            if (!isCurrent()) {
                return null;
            }
            /*
            |--------------------------------------------------------------------------
            | Rebuild optimized stop coordinates
            |--------------------------------------------------------------------------
            |
            | TomTom optimizedWaypoints contains the relationship:
            |
            | providedIndex → original stop
            | optimizedIndex → new stop position
            |
            */
            const optimizedRouteCoordinates = {
                origin: routeCoordinates.origin,
                stops: orderRouteWaypoints(routeCoordinates.stops, trafficRoute.optimizedWaypoints),
                destination: routeCoordinates.destination,
            };
            /*
            |--------------------------------------------------------------------------
            | Draw optimized TomTom route
            |--------------------------------------------------------------------------
            */
            if (options.draw !== false) {
                drawRouteOnLeaflet(
                    {
                        geometry: trafficRoute.geometry,
                    },
                    optimizedRouteCoordinates,
                    record,
                );
            }
            return {
                ...trafficRoute,
                routeCoordinates: optimizedRouteCoordinates,
                originalRouteCoordinates: routeCoordinates,
                fallback: false,
                liveTrafficTravelTimeSeconds:
                    trafficRoute.liveTrafficTravelTimeSeconds,
                noTrafficTravelTimeSeconds:
                    trafficRoute.noTrafficTravelTimeSeconds,
            };
        } catch (tomTomError) {
            if (isRouteSemanticError(tomTomError) || record?.calculationMode === "planned") throw tomTomError;
            console.warn(
                "TomTom routing failed. Falling back to OSRM:",
                tomTomError?.message || tomTomError,
            );
        }
        /*
        |--------------------------------------------------------------------------
        | Fallback: Existing OSRM
        |--------------------------------------------------------------------------
        */
        const osrmRoute = await requestOsrmRoute(routeCoordinates);
        if (!isCurrent()) {
            return null;
        }
        const distanceMeters = normalizeRouteMetric(Object.prototype.hasOwnProperty.call(osrmRoute, "distance") ? osrmRoute.distance : osrmRoute.distanceMeters);
        const durationSeconds = normalizeRouteMetric(Object.prototype.hasOwnProperty.call(osrmRoute, "duration") ? osrmRoute.duration : osrmRoute.durationSeconds);
        const distanceKm = distanceMeters === null ? null : distanceMeters / 1000;
        const durationMinutes = durationSeconds === null ? null : Math.ceil(durationSeconds / 60);
        if (options.draw !== false) {
            drawRouteOnLeaflet(osrmRoute, routeCoordinates, record);
        }
        return {
            provider: "OSRM",
            calculationMode: "legacy",
            departureContext: null,
            distanceKm:
                distanceKm !== null ? Number(distanceKm.toFixed(2)) : null,
            durationMinutes,
            trafficDelayMinutes: 0,
            liveTrafficTravelTimeSeconds: null,
            noTrafficTravelTimeSeconds: null,
            optimizedWaypoints: [],
            route: osrmRoute,
            routeCoordinates,
            originalRouteCoordinates: routeCoordinates,
            fallback: true,
        };
    } catch (error) {
        if (options.silent !== true) {
            console.error("Traffic-aware route calculation failed:", error);
        }

        throw error;
    }
}

function drawRouteOnLeaflet(route, routeCoordinates, record) {
    if (!routeLeafletMap) {
        return;
    }

    if (!routeLeafletRouteLayer) {
        routeLeafletRouteLayer = L.layerGroup().addTo(routeLeafletMap);
    }

    drawRouteOnMapTarget({
        map: routeLeafletMap,
        routeLayer: routeLeafletRouteLayer,
        markerLayer: routeLeafletMarkerLayer,
        route,
        routeCoordinates,
        record,
    });

    window.setTimeout(() => {
        routeLeafletMap?.invalidateSize();
    }, 100);
}

/* ==========================================
   MAP PANEL
========================================== */
let currentRoutePlanningMapRecord = null;
let currentRoutePlanningMapRoute = null;
let routeMapViewToken = 0;
let routeLeafletOverviewVehicleMarkers = [];

function getCurrentRoutePlanningMapRecord() {
    return currentRoutePlanningMapRecord;
}
function getCurrentRoutePlanningMapRoute() {
    return currentRoutePlanningMapRoute;
}

async function updateRouteMapPanel(record) {
    const viewToken = ++routeMapViewToken;
    if (record && !currentRoutePlanningMapRecord) {
        routeLeafletMarkerLayer?.clearLayers();
        routeLeafletVehicleMarkerLayer?.clearLayers();
        routeLeafletOverviewVehicleMarkers = [];
    }
    currentRoutePlanningMapRecord = record || null;
    currentRoutePlanningMapRoute = null;
    window.updateRouteWorkflowPresentation?.(record || null);

    const stateElement = document.getElementById("routeMapState");
    const mapCard = document.getElementById("routeMapSection");
    if (mapCard) {
        mapCard.dataset.mapView = record ? "selected" : "overview";
    }

    if (stateElement) {
        stateElement.textContent = record
            ? `Selected Route · ${record.routeNumber || "Route"}`
            : "Hospital & Fleet Overview";
    }

    const distanceEl = document.getElementById("mapDistanceLabel");
    const etaEl = document.getElementById("mapEtaLabel");
    const statusEl = document.getElementById("mapStatusLabel");
    const strategyEl = document.getElementById("mapStrategyLabel");
    /*
    |--------------------------------------------------------------------------
    | No selected RoutePlan
    |--------------------------------------------------------------------------
    */
   if (!record) {
       clearRouteLeafletMap();
       if (distanceEl) {
           distanceEl.textContent = "—";
       }
       if (etaEl) {
           etaEl.textContent = "—";
       }
       if (statusEl) {
           statusEl.textContent = "—";
       }
       if (strategyEl) {
           strategyEl.textContent = "—";
       }
       await renderRoutePlanningOverview();
       return;
   }

    /*
    |--------------------------------------------------------------------------
    | Stored database values
    |--------------------------------------------------------------------------
    */
    if (distanceEl) {
        distanceEl.textContent = formatRouteDistance(record.estimatedDistance);
    }
    if (etaEl) {
        etaEl.textContent = record.estimatedTravelTime || "—";
    }
    if (statusEl) {
        statusEl.textContent = record.status || "—";
    }
    if (strategyEl) {
        strategyEl.textContent = record.optimizationStrategy
            ? formatRouteStrategyLabel(record.optimizationStrategy) +
              (record.optimizationScore != null
                  ? " · Assessment: " + record.optimizationScore + "/100"
                  : "")
            : "—";
    }
    if (!mayUsePublicRouteProviders(record)) {
        clearRouteLeafletMap();
        if (stateElement) {
            stateElement.textContent = record.internalRouteOnly || record.internalRoute
                ? "Internal Hospital Route" : "Route privacy classification unavailable";
        }
        return;
    }
    /*
    |--------------------------------------------------------------------------
    | Draw actual road route using Leaflet + OSRM
    |--------------------------------------------------------------------------
    */
    try {
        const routeResult = await calculateRouteWithOsrm(record, {
            draw: true,
            silent: true,
            usePersistedCoordinates: true,
        });
        if (viewToken !== routeMapViewToken) {
            return;
        }
        currentRoutePlanningMapRoute = routeResult || null;
    } catch (error) {
        console.error("Unable to calculate Route Planning map route:", error);
    }

    void loadRoutePlanningVehicleLocation(record);
}

function startRouteVehicleTracking() {
    if (routeTrackingInterval) {
        return;
    }
    routeTrackingInterval = window.setInterval(async () => {
        if (document.hidden) {
            return;
        }
        if (routeTrackingRunning) {
            return;
        }
        routeTrackingRunning = true;
        try {
            const currentRecord = getCurrentRoutePlanningMapRecord?.();
            if (currentRecord) {
                await loadRoutePlanningVehicleLocation(currentRecord);
            }
        } catch (error) {
            console.error("Route vehicle live update failed:", error);
        } finally {
            routeTrackingRunning = false;
        }
    }, 10000);
}

function updateOptimizationSummaryPanel(record) {
    const set = (id, value) => {
        const element = document.getElementById(id);

        if (element) {
            element.textContent = value;
        }
    };

    if (!record) {
        set("optSummaryDistance", "—");
        set("optSummaryTime", "—");
        set("optSummaryStrategy", "—");
        set("optSummaryVehicle", "—");
        set("optSummaryDriver", "—");
        set("optSummaryScore", "—");
        return;
    }

    set("optSummaryDistance", formatRouteDistance(record.estimatedDistance));
    set("optSummaryTime", record.estimatedTravelTime || "—");
    set("optSummaryStrategy", formatRouteStrategyLabel(record.optimizationStrategy) || "—");
    set("optSummaryVehicle", record.vehicle || "—");
    set("optSummaryDriver", record.driver || "—");
    set(
        "optSummaryScore",
        record.optimizationScore != null
            ? String(record.optimizationScore)
            : "—",
    );
}
/*
function getSelectedRoutePlanningRecord(records) {
    const selectedRecord = getCurrentRoutePlanningMapRecord?.();
    if (!selectedRecord?.id) {
        return null;
    }
    const list = Array.isArray(records) ? records : [];
    return (
        list.find(
            (record) => String(record.id) === String(selectedRecord.id),
        ) || null
    );
}
*/
/**
 * Pure UI refresh.
 *
 * This function DOES NOT call the API.
 * It renders whatever is currently stored
 * in routePlanningRecords.
 */
function refreshRoutePlanningTable(options = {}) {
    if (isRefreshingRoutes) {
        return [];
    }

    isRefreshingRoutes = true;

    try {
        if (options.resetPage === true) {
            routePaginationState.page = 1;
        }

        /*
    |--------------------------------------------------------------------------
    | Stable frontend order
    |--------------------------------------------------------------------------
    */
        routePlanningRecords.forEach((record) => {
            if (record._order === null || record._order === undefined) {
                record._order = routeNextOriginalOrder++;
            }
        });

        const filters = getRouteFilterValues();
        const all = getAllRouteRecords({
            includeArchived: true,
        });

        let matched = all.filter((record) =>
            routeMatchesFilters(record, filters),
        );

        matched = sortRouteRecords(matched);

        const tbody = document.getElementById("routeTableBody");

        if (!tbody) {
            return matched;
        }

        /*
        |--------------------------------------------------------------------------
        | No actual database Route Plans
        |--------------------------------------------------------------------------
        */

        if (all.length === 0) {
            updateRouteEmptyState(true);
            tbody.replaceChildren();
            renderRoutePagination(0);
            void updateRouteMapPanel(null);
            updateOptimizationSummaryPanel(null);

            return [];
        }
        updateRouteEmptyState(false);

        /*
        |--------------------------------------------------------------------------
        | Pagination
        |--------------------------------------------------------------------------
        */

        const pageSize = routePaginationState.pageSize;
        const total = matched.length;
        const totalPages = Math.ceil(total / pageSize) || 0;

        if (totalPages > 0) {
            routePaginationState.page = Math.min(
                Math.max(routePaginationState.page, 1),
                totalPages,
            );
        } else {
            routePaginationState.page = 1;
        }
        const start = (routePaginationState.page - 1) * pageSize;
        const pageRows = matched.slice(start, start + pageSize);
        const fragment = document.createDocumentFragment();

        /*
    |--------------------------------------------------------------------------
    | Filters returned zero results
    |--------------------------------------------------------------------------
    */

        if (pageRows.length === 0) {
            const tr = document.createElement("tr");
            tr.className = "route-no-results";
            tr.dataset.helperRow = "true";
            tr.innerHTML =
                '<td colspan="' +
                ROUTE_TABLE_COLUMN_COUNT +
                '">No routes found.</td>';
            fragment.appendChild(tr);
        } else {
            pageRows.forEach((record) =>
                fragment.appendChild(buildRouteTableRow(record)),
            );
        }

        tbody.replaceChildren(fragment);
        renderRoutePagination(total);

        /*
        |--------------------------------------------------------------------------
        | Side panels
        |--------------------------------------------------------------------------
        */
        const focusId = options.focusId;
        let panelRecord = null;
        if (focusId) {
            const focusedRecord = matched.find(
                (record) => String(record.id) === String(focusId),
            );
            if (focusedRecord) {
                setSelectedRoutePlanningRecord(focusedRecord.id);
                panelRecord = focusedRecord;
            }
        }
        if (!panelRecord) {
            panelRecord = getSelectedRoutePlanningRecord();
        }
        window.updateRouteWorkflowPresentation?.(panelRecord || null);
        if (options.refreshMap !== false) {
            void updateRouteMapPanel(panelRecord);
        }
        if (panelRecord) {
            updateOptimizationSummaryPanel(panelRecord);
        } else {
            updateOptimizationSummaryPanel(null);
        }

        return matched;
    } catch (error) {
        console.error("refreshRoutePlanningTable failed:", error);

        return [];
    } finally {
        queueMicrotask(() => {
            isRefreshingRoutes = false;
        });
    }
}

/* ==========================================
   API DATA REFRESH
========================================== */
/**
 * Reload Route Plans from Laravel/MySQL,
 * rebuild resource filters, refresh stats,
 * and redraw the table.
 */
async function reloadRoutePlanningData(options = {}) {
    if (isLoadingRouteData) {
        return [];
    }

    isLoadingRouteData = true;

    try {
        await loadRoutePlansFromApi();
        routeNextOriginalOrder = routePlanningRecords.length;
        rebuildRouteResourceFilters(routePlanningRecords);

        /*
    |--------------------------------------------------------------------------
    | Stats endpoint failure should not prevent
    | the Route Planning table from rendering.
    |--------------------------------------------------------------------------
    */

        await refreshRouteStatistics();
        return refreshRoutePlanningTable({
            resetPage: options.resetPage === true,
            focusId: options.focusId,
            refreshMap: options.refreshMap !== false,
            reason: options.reason || "api-refresh",
        });
    } catch (error) {
        console.error("Unable to load Route Planning data:", error);

        if (typeof showToast === "function") {
            showToast(
                error.message || "Unable to load Route Planning data.",
                "error",
            );
        }

        /*
    |--------------------------------------------------------------------------
    | Render existing browser cache if available.
    |--------------------------------------------------------------------------
    */

        return refreshRoutePlanningTable({
            resetPage: options.resetPage === true,

            reason: "api-error",
        });
    } finally {
        isLoadingRouteData = false;
    }
}

function resetRoutePlanningFilters() {
    const search = document.getElementById("routeSearch");
    const priority = document.getElementById("routePriorityFilter");
    const status = document.getElementById("routeStatusFilter");
    const vehicle = document.getElementById("routeVehicleFilter");
    const driver = document.getElementById("routeDriverFilter");
    const department = document.getElementById("routeDepartmentFilter");
    const date = document.getElementById("routeDateFilter");
    const archived = document.getElementById("routeShowArchived");

    if (search) {
        search.value = "";
    }
    if (priority) {
        priority.value = "all";
    }
    if (status) {
        status.value = "all";
    }
    if (vehicle) {
        vehicle.value = "all";
    }
    if (driver) {
        driver.value = "all";
    }
    if (department) {
        department.value = "all";
    }
    if (date) {
        date.value = "";
    }
    if (archived) {
        archived.checked = false;
    }

    routeSortState.field = null;
    routeSortState.direction = null;
    routePaginationState.page = 1;
}

function initRoutePlanningPipeline() {
    const tableBody = document.getElementById("routeTableBody");

    if (!tableBody || tableBody.dataset.routePipelineInit === "true") {
        return;
    }

    tableBody.dataset.routePipelineInit = "true";

    initRouteFleetGpsListener();

    const onFilter = () => {
        refreshRoutePlanningTable({
            resetPage: true,
            reason: "filter",
        });
    };

    document.getElementById("routeSearch")?.addEventListener("input", onFilter);

    [
        "routePriorityFilter",
        "routeStatusFilter",
        "routeVehicleFilter",
        "routeDriverFilter",
        "routeDepartmentFilter",
        "routeDateFilter",
    ].forEach((id) => {
        document.getElementById(id)?.addEventListener("change", onFilter);
    });

    document
        .getElementById("routeShowArchived")
        ?.addEventListener("change", onFilter);

    /*
  |--------------------------------------------------------------------------
  | Refresh Button
  |--------------------------------------------------------------------------
  | This now performs a real Laravel/MySQL reload.
  */

    document
        .getElementById("refreshRoutes")
        ?.addEventListener("click", async () => {
            resetRoutePlanningFilters();

            await reloadRoutePlanningData({
                resetPage: true,
                reason: "manual-refresh",
            });

            if (typeof showToast === "function") {
                showToast("Route planning refreshed.", "success");
            }
        });

    /*
  |--------------------------------------------------------------------------
  | Pagination
  |--------------------------------------------------------------------------
  */

    document
        .getElementById("routePagination")
        ?.addEventListener("click", (event) => {
            const button = event.target.closest("button[data-route-page]");

            if (!button || button.disabled) {
                return;
            }

            const action = button.dataset.routePage;

            if (action === "prev") {
                routePaginationState.page = Math.max(
                    1,
                    routePaginationState.page - 1,
                );
            } else if (action === "next") {
                routePaginationState.page += 1;
            } else if (action === "page") {
                const page = Number(button.dataset.pageNumber);

                if (page) {
                    routePaginationState.page = page;
                }
            }

            refreshRoutePlanningTable({
                resetPage: false,
                reason: "page",
            });
        });

    /*
  |--------------------------------------------------------------------------
  | Table Sorting
  |--------------------------------------------------------------------------
  */

    document
        .querySelectorAll("#routeTable thead th.sortable[data-sort]")
        .forEach((heading) => {
            heading.style.cursor = "pointer";
            heading.addEventListener("click", () => {
                const field = heading.dataset.sort;

                if (!field) {
                    return;
                }

                if (routeSortState.field === field) {
                    if (routeSortState.direction === "asc") {
                        routeSortState.direction = "desc";
                    } else if (routeSortState.direction === "desc") {
                        routeSortState.field = null;

                        routeSortState.direction = null;
                    } else {
                        routeSortState.direction = "asc";
                    }
                } else {
                    routeSortState.field = field;

                    routeSortState.direction = "asc";
                }

                refreshRoutePlanningTable({
                    resetPage: false,
                    reason: "sort",
                });
            });
        });
}

window.getCurrentRoutePlanningMapRecord = getCurrentRoutePlanningMapRecord;
window.getCurrentRoutePlanningMapRoute = getCurrentRoutePlanningMapRoute;
window.getLastRoutePlanningTrackedVehicle = function () {
    return routeLastTrackedVehicle;
};
window.addRouteMarkerToLayer = addRouteMarkerToLayer;
window.createRouteMarkerIcon = createRouteMarkerIcon;
window.drawRouteOnMapTarget = drawRouteOnMapTarget;
window.renderRouteVehicleMarker = renderRouteVehicleMarker;
window.calculateTrafficRouteFromCoordinates =
    calculateTrafficRouteFromCoordinates;
