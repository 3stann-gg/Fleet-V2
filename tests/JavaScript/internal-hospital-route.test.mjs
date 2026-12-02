import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { test } from "node:test";
import vm from "node:vm";

const source = readFileSync(new URL("../../public/assets/js/route-planning/route-pipeline.js", import.meta.url), "utf8");
const modal = readFileSync(new URL("../../public/assets/js/route-planning/route-modal.js", import.meta.url), "utf8");
const store = readFileSync(new URL("../../public/assets/js/route-planning/route-store.js", import.meta.url), "utf8");

function loadPipeline() {
    const state = {
        internalRoute: true,
        internalRouteOnly: true,
        origin: "Synthetic Campus Warehouse",
        destination: "Synthetic Receiving Ward",
        stops: ["Synthetic Service Corridor"],
    };
    const requests = [];
    const context = vm.createContext({
        state,
        console: { error() {} },
        window: { addEventListener() {} },
        document: { addEventListener() {}, getElementById: () => null },
        fetch: async url => {
            requests.push(url);
            throw new Error("Network requests are forbidden in the route privacy test.");
        },
    });
    vm.runInContext(source, context);
    vm.runInContext(modal, context);
    return { context, requests };
}

test("supplier normalization expands Philippine abbreviations and avoids a second country suffix", async () => {
    const { context } = loadPipeline();
    assert.equal(vm.runInContext('normalizePhilippineRouteAddress("  San Beda Libis, Brgy. Bahay Toro Q.C., Philippines, Philippines ")', context),
        "San Beda Libis, Barangay Bahay Toro Quezon City");
    vm.runInContext(`waitForRouteGeocoderSlot = async () => {};
        fetch = async url => {
            searched = url;
            return {ok:true,json:async()=>[{class:"place",lat:"1",lon:"2",display_name:"Synthetic Avenue, Quezon City, Philippines"}]};
        };`, context);
    await assert.rejects(vm.runInContext('geocodeRouteLocation("Synthetic Avenue, Q.C., Philippines", true)', context), /confirm the pickup and destination coordinates/i);
    assert.match(decodeURIComponent(context.searched), /q=Synthetic Avenue, Quezon City, Philippines$/);
});

test("confirmed supplier endpoints are passed to traffic routing without address lookup", async () => {
    const { context, requests } = loadPipeline();
    vm.runInContext(`state = { origin:"Synthetic Pickup", destination:"Synthetic Receiving", internalRouteOnly:false,
        supplierPickup:true, supplierCoordinatesConfirmed:true, originLatitude:10, originLongitude:120,
        destinationLatitude:11, destinationLongitude:121, stops:[] };`, context);
    const points = await vm.runInContext("geocodeRouteRecord(state)", context);
    assert.equal(points.origin.lat, 10);
    assert.equal(points.destination.lng, 121);
    assert.deepEqual(requests, []);
});

test("internal route optimization never falls back to public geocoding", async () => {
    const { context, requests } = loadPipeline();
    const geocoded = [];
    context.geocoded = geocoded;
    vm.runInContext('geocodeRouteLocation = async name => { geocoded.push(name); throw new Error("Public geocoding attempted"); };', context);

    await assert.rejects(vm.runInContext("geocodeRouteRecord(state)", context), /approved facility/i);
    assert.deepEqual(geocoded, []);
    assert.deepEqual(requests, []);
});

test("the Optimize form adapter preserves internal context and never geocodes an internal route without a trusted mapping", async () => {
    const { context, requests } = loadPipeline();
    vm.runInContext("initRouteLeafletMap = async () => ({}); getRouteTrafficRateLimitError = () => null;", context);

    await assert.rejects(vm.runInContext("optimizeRouteWithOsrm(state)", context), /public geocoding is unavailable/i);
    await assert.rejects(vm.runInContext('optimizeRouteWithOsrm({ ...state, calculationMode: "planned" })', context), /approved facility/i);
    assert.deepEqual(requests, []);
});

test("planned optimization passes approved coordinates and proof context without geocoding", async () => {
    const { context, requests } = loadPipeline();
    const approved = [{ latitude: 10, longitude: 20 }, { latitude: 11, longitude: 21 }];
    Object.assign(context, { approved, providerCalls: [] });
    vm.runInContext(`
        initRouteLeafletMap = async () => ({});
        getRouteTrafficRateLimitError = () => null;
        isRouteSemanticError = () => false;
        requestTomTomRoute = async (coordinates, record) => {
            providerCalls.push({ coordinates, record });
            throw new Error("Synthetic planned provider rejection");
        };
        state.stops = [];
        state.internalRoute = { origin: state.origin, destination: state.destination, provider_coordinates: approved };
        state.calculationMode = "planned";
        state.routeId = 42;
        state.expectedEstimateRevision = 3;
    `, context);

    await assert.rejects(vm.runInContext("optimizeRouteWithOsrm(state)", context), /synthetic planned provider rejection/i);
    assert.equal(context.providerCalls.length, 1);
    const [{ coordinates, record }] = context.providerCalls;
    assert.equal(record.internalRoute, context.state.internalRoute);
    assert.equal(record.routeId, 42);
    assert.equal(record.expectedEstimateRevision, 3);
    assert.equal(coordinates.origin.lat, approved[0].latitude);
    assert.equal(coordinates.destination.lng, approved[1].longitude);
    assert.deepEqual(requests, []);
});

test("viewing an internal route does not trigger public route previews", async () => {
    const { context, requests } = loadPipeline();
    vm.runInContext('calculateRouteWithOsrm = async () => { await fetch("public-route-preview"); }; loadRoutePlanningVehicleLocation = async () => {};', context);

    await vm.runInContext("updateRouteMapPanel(state)", context);
    assert.deepEqual(requests, []);
});

test("a route mutation without an authoritative privacy marker cannot trigger public routing from the cache", async () => {
    const { context, requests } = loadPipeline();
    vm.runInContext(store, context);
    vm.runInContext(`
        loadRoutePlanningVehicleLocation = async () => {};
        const raw = { id: 1, origin: state.origin, destination: state.destination };
        upsertRouteRecord(normalizeRouteApiRecord({ ...raw, internal_route_only: true }));
        upsertRouteRecord(normalizeRouteApiRecord(raw));
        const route = getRouteRecordById(1);
        geocodeRouteLocation = async name => { await fetch(name); };
    `, context);
    assert.equal(vm.runInContext("route.internalRouteOnly", context), null);
    await vm.runInContext("updateRouteMapPanel(route)", context);
    assert.equal(await vm.runInContext("calculateRouteWithOsrm(route)", context), null);
    await assert.rejects(vm.runInContext("geocodeRouteRecord(route)", context), /privacy classification/i);
    assert.deepEqual(requests, []);
    assert.equal(vm.runInContext("mayUsePublicRouteProviders(normalizeRouteApiRecord({ ...raw, internal_route_only: false }))", context), true);
});

test("switching an unsaved internal route to an ordinary reservation clears internal stops", () => {
    const { context } = loadPipeline();
    const remainingStops = [...context.state.stops];
    context.remainingStops = remainingStops;
    vm.runInContext(`
        renderRouteStops = stops => remainingStops.splice(0, remainingStops.length, ...stops);
        applyReservationResourceDisplay = () => {};
        resetRouteOptimization = () => {};
        updateRouteFormWorkflowUi = () => {};
        applyInternalRouteContext(null, true);
        applyReservationToRouteForm({ internal_route_only: false });
    `, context);
    assert.deepEqual(remainingStops, []);
});

test("attestation reports status-specific errors and preserves the entered measurement", async () => {
    const { context } = loadPipeline();
    const fields = {
        saveInternalRouteEstimate: { disabled: false },
        internalRouteEstimateFeedback: { textContent: "" },
        internalRouteDistance: { value: "1e-1", valueAsNumber: 0.1, validity: { valid: true } },
        internalRouteMinutes: { value: "7", valueAsNumber: 7, validity: { valid: true } },
        internalRouteMethod: { value: "on_site_measurement" },
        internalRouteNotes: { value: "Synthetic measurement for the internal corridor." },
        internalRouteSameCampus: { checked: true },
    };
    context.document.getElementById = id => fields[id];
    vm.runInContext(`
        routeEditingId = "4";
        routeObservedEstimateRevision = 0;
        routeInternalContext = { attestation_available: true, review_snapshot: "synthetic-review" };
        function canUpdateRoute() { return true; }
    `, context);
    const cases = [
        [403, {}, /authorized Dispatcher/i],
        [409, {}, /reopen.*review/i],
        [422, { estimated_distance: ["Enter a valid measured distance."] }, /valid measured distance/i],
        [500, {}, /could not confirm.*reopen/i],
    ];
    for (const [status, errors, expected] of cases) {
        context.attestInternalRouteEstimateApi = async (id, payload) => {
            assert.equal(id, "4");
            assert.equal(payload.estimated_distance, "0.10");
            assert.equal(payload.estimated_time, 7);
            throw Object.assign(new Error("Synthetic generic response"), { status, errors });
        };
        await vm.runInContext("saveInternalRouteEstimate()", context);
        assert.match(fields.internalRouteEstimateFeedback.textContent, expected);
        assert.equal(fields.internalRouteDistance.value, "1e-1");
        assert.equal(fields.saveInternalRouteEstimate.disabled, false);
    }
});

test("an unconfirmed attestation response does not replace the cached route", async () => {
    const { context } = loadPipeline();
    vm.runInContext(store, context);
    vm.runInContext(`
        upsertRouteRecord(normalizeRouteApiRecord({ id: 4, estimate_revision: 0, internal_route_only: true }));
        routeApiRequest = async () => ({ routePlan: { id: 4, estimate_revision: 1 } });
    `, context);
    await assert.rejects(vm.runInContext('attestInternalRouteEstimateApi("4", {})', context), /confirm.*attestation/i);
    assert.equal(vm.runInContext("getRouteRecordById(4).estimateRevision", context), 0);
});
