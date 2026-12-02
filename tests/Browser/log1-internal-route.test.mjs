import assert from "node:assert/strict";
import { createHash, randomBytes } from "node:crypto";
import { execFile, spawn } from "node:child_process";
import { mkdir, mkdtemp, readFile, realpath, rm, writeFile } from "node:fs/promises";
import http from "node:http";
import path from "node:path";
import { setTimeout as sleep } from "node:timers/promises";
import { fileURLToPath } from "node:url";
import { promisify } from "node:util";
import { test } from "node:test";

const project = fileURLToPath(new URL("../../", import.meta.url));
const fixtureFile = fileURLToPath(new URL("log1-route-fixture.php", import.meta.url));
const chrome = process.env.FLEET_TEST_CHROME || (process.platform === "win32"
    ? "C:/Program Files/Google/Chrome/Application/chrome.exe" : "google-chrome");
const rehearseMaria = process.env.FLEET_LOG1_MARIADB_REHEARSAL === "1";
const supplierLifecycle = process.env.FLEET_LOG2_BROWSER === "1";
const runFile = promisify(execFile);

async function waitFor(check, label, timeout = 16000) {
    const deadline = Date.now() + timeout;
    while (Date.now() < deadline) {
        try {
            const result = await check();
            if (result) return result;
        } catch {}
        await sleep(100);
    }
    throw new Error("Timed out waiting for " + label);
}

async function listen(server) {
    await new Promise((resolve, reject) => {
        server.once("error", reject);
        server.listen(0, "127.0.0.1", resolve);
    });
    return server.address().port;
}

async function freePort() {
    const server = http.createServer();
    const port = await listen(server);
    await new Promise(resolve => server.close(resolve));
    return port;
}

class DevTools {
    async connect(port) {
        const info = await waitFor(async () => (await fetch("http://127.0.0.1:" + port + "/json/version")).json(), "Chrome");
        this.version = info.Browser;
        this.socket = new WebSocket(info.webSocketDebuggerUrl);
        this.messages = new Map();
        this.pages = new Map();
        this.sequence = 0;
        await new Promise((resolve, reject) => {
            this.socket.addEventListener("open", resolve, { once: true });
            this.socket.addEventListener("error", reject, { once: true });
        });
        this.socket.addEventListener("message", ({ data }) => {
            const event = JSON.parse(data);
            if (event.id) {
                this.messages.get(event.id)?.(event);
            } else {
                this.pages.get(event.sessionId)?.record(event);
            }
        });
    }

    async send(method, params = {}, sessionId) {
        const id = ++this.sequence;
        try {
            return await new Promise((resolve, reject) => {
                const timer = setTimeout(() => reject(new Error("DevTools timeout for " + method)),
                    method === "Page.navigate" ? 45000 : 20000);
                this.messages.set(id, result => {
                    clearTimeout(timer);
                    if (result.error) reject(new Error(result.error.message));
                    else resolve(result.result);
                });
                this.socket.send(JSON.stringify({ id, method, params, sessionId }));
            });
        } finally {
            this.messages.delete(id);
        }
    }

    async newPage(origin) {
        const { browserContextId } = await this.send("Target.createBrowserContext");
        const { targetId } = await this.send("Target.createTarget", { url: "about:blank", browserContextId });
        const { sessionId } = await this.send("Target.attachToTarget", { targetId, flatten: true });
        const page = new Page((method, params) => this.send(method, params, sessionId), origin);
        this.pages.set(sessionId, page);
        await page.send("Network.enable");
        await page.send("Page.enable");
        await page.send("Emulation.setDeviceMetricsOverride", { width: 1440, height: 1050, deviceScaleFactor: 1, mobile: false });
        return page;
    }
}

class Page {
    constructor(send, origin) {
        this.send = send;
        this.origin = origin;
        this.requests = [];
        this.sequence = new Map();
    }

    record({ method, params }) {
        if (method === "Network.requestWillBeSent") {
            const prior = this.sequence.get(params.requestId);
            if (prior && params.redirectResponse) prior.status = params.redirectResponse.status;
            const url = new URL(params.request.url);
            const request = { method: params.request.method, url, status: null };
            this.requests.push(request);
            this.sequence.set(params.requestId, request);
        } else if (method === "Network.responseReceived") {
            const request = this.sequence.get(params.requestId);
            if (request) request.status = params.response.status;
        }
    }

    async evaluate(expression) {
        const response = await this.send("Runtime.evaluate", { expression, returnByValue: true, awaitPromise: true });
        if (response.exceptionDetails) throw new Error(response.exceptionDetails.exception?.description ?? response.exceptionDetails.text);
        return response.result.value;
    }

    wait(expression, label) {
        return waitFor(() => this.evaluate(expression), label);
    }

    async navigate(url) {
        await this.send("Page.navigate", { url: this.origin + url });
        await this.wait("location.pathname === " + JSON.stringify(url) + ' && document.readyState === "complete"', url);
    }

    async click(selector, allowDisabled = false) {
        const target = JSON.stringify(selector);
        const point = await this.wait(
            "(async()=>{const e=document.querySelector(" + target + "); if(!e || (" + !allowDisabled +
            ' && e.disabled))return null; e.scrollIntoView({block:"center",inline:"center",behavior:"instant"}); ' +
            "await new Promise(r=>requestAnimationFrame(r)); const q=e.getBoundingClientRect(); const x=q.x+q.width/2,y=q.y+q.height/2; " +
            "const hit=document.elementFromPoint(x,y); return q.width&&q.height&&((" + allowDisabled +
            " && e.disabled)||hit&&(hit===e||e.contains(hit)))?{x,y}:null;})()", selector,
        );
        for (const type of ["mousePressed", "mouseReleased"]) {
            await this.send("Input.dispatchMouseEvent", { type, ...point, button: "left", clickCount: 1 });
        }
    }

    async fill(selector, value) {
        const selected = await this.evaluate("(()=>{const e=document.querySelector(" + JSON.stringify(selector) +
            "); e.value=" + JSON.stringify(String(value)) + '; e.dispatchEvent(new Event("input",{bubbles:true})); ' +
            'e.dispatchEvent(new Event("change",{bubbles:true})); return e.value;})()');
        assert.equal(selected, String(value));
    }

    dispatch(reservation) {
        return this.evaluate('(async()=>{const csrf=document.querySelector("meta[name=csrf-token]").content; ' +
            'return (await fetch("/dispatch",{ method:"POST",headers:{"Accept":"application/json",' +
            '"Content-Type":"application/json","X-CSRF-TOKEN":csrf,"X-Requested-With":"XMLHttpRequest"},' +
            "body:JSON.stringify({reservation_id:" + Number(reservation) + "})})).status;})()");
    }
}

async function login(page, account, mailLog) {
    await page.navigate("/login");
    const before = (await readFile(mailLog, "utf8").catch(() => "")).length;
    await page.fill("input[name=email]", account.email);
    await page.fill("input[name=password]", account.password);
    await page.click("#loginSubmitBtn");
    await page.wait('location.pathname==="/two-factor" && document.querySelector("#twoFactorCode")', "two-factor form");
    const code = await waitFor(async () => {
        const text = (await readFile(mailLog, "utf8")).slice(before);
        const heading = text.lastIndexOf("Two-Factor Authentication Code");
        return heading >= 0 && text.slice(heading).match(/(?:^|[\r\n])\s*(\d{6})\s*(?:$|[\r\n])/m)?.[1];
    }, "synthetic two-factor mail");
    await page.fill("#twoFactorCode", code);
    await page.click("#twoFactorSubmitBtn");
    await page.wait('location.pathname==="/dashboard" && document.readyState==="complete"', "Dispatcher dashboard");
}

function assertNoLocationRequests(requests, origin) {
    const external = requests.filter(({ url }) => url.origin !== origin && (
        /nominatim|osrm|tomtom|geocod/i.test(url.hostname + url.pathname) ||
        /synthetic.(?:campus|ward)/i.test(decodeURIComponent(url.href).replace(/\+/g, " "))
    ));
    assert.equal(external.length, 0, "The internal route attempted external geocoding or provider routing.");
    assert.equal(requests.filter(({ url }) => url.pathname === "/route-planning/traffic-route").length, 0);
}

test(`Chrome completes a ${supplierLifecycle ? "LOG 2 supplier pickup" : "patient-free LOG 1 delivery"} and shows its private proof`, { timeout: 400000 }, async () => {
    const parent = await realpath(path.join(project, "storage/framework/testing"));
    const scratch = await mkdtemp(path.join(parent, "log1-browser-"));
    let chromeProcess;
    const phpProcesses = [];
    let databaseContainer;
    let databaseNetwork;
    const devtools = new DevTools();
    const backend = await freePort();
    const contender = rehearseMaria ? await freePort() : null;
    const debugPort = await freePort();
    let routeListUnavailable = false;
    let racePath;
    const races = [];
    const proxy = http.createServer(async (request, response) => {
        if (routeListUnavailable && request.method === "GET" && request.url === "/route-planning?show_archived=1") {
            response.writeHead(503, { "Content-Type": "application/json" }).end('{"message":"Synthetic route list outage"}');
            return;
        }
        const options = {
            hostname: "127.0.0.1", port: backend, path: request.url, method: request.method,
            headers: { ...request.headers, connection: "close" }, agent: false,
        };
        if (rehearseMaria && request.method === "POST" && request.url === racePath) {
            racePath = null;
            try {
                const chunks = [];
                for await (const chunk of request) chunks.push(chunk);
                const body = Buffer.concat(chunks);
                const raceId = randomBytes(8).toString("hex");
                const replies = await Promise.all([["a", backend], ["b", contender]].map(([side, port]) => new Promise((resolve, reject) => {
                    const outgoing = http.request({ ...options, port, headers: { ...options.headers, "x-fleet-test-race": raceId + "-" + side } }, async reply => {
                        try {
                            const data = [];
                            for await (const chunk of reply) data.push(chunk);
                            resolve({ status: reply.statusCode, headers: reply.headers, data: Buffer.concat(data) });
                        } catch (error) {
                            reject(error);
                        }
                    });
                    outgoing.on("error", reject);
                    outgoing.end(body);
                })));
                const pids = await Promise.all(["a", "b"].map(side => readFile(path.join(scratch, `race-${raceId}-${side}`), "utf8")));
                assert.notEqual(pids[0], pids[1]);
                races.push({ path: request.url, statuses: replies.map(reply => reply.status).sort() });
                const winner = replies.find(reply => reply.status >= 200 && reply.status < 300) ?? replies[0];
                response.writeHead(winner.status, winner.headers).end(winner.data);
            } catch {
                response.writeHead(502).end("Synthetic race did not complete on two workers");
            }
            return;
        }
        const forward = http.request(options, reply => {
            response.writeHead(reply.statusCode, reply.headers);
            reply.pipe(response);
        });
        forward.on("error", () => {
            if (!response.headersSent) response.writeHead(502);
            response.end();
        });
        request.pipe(forward);
    });
    const origin = "http://127.0.0.1:" + await listen(proxy);
    const offline = http.createServer((_request, response) => response.writeHead(403).end());
    offline.on("connect", (_request, socket) => socket.destroy());
    const offlinePort = await listen(offline);
    try {
        await Promise.all(["bootstrap", "environment", "app-storage/logs", "app-storage/framework/views",
            "app-storage/framework/sessions", "app-storage/framework/cache/data"].map(dir => mkdir(path.join(scratch, dir), { recursive: true })));
        const accounts = Object.fromEntries(["dispatcher", "fleet_manager", "driver", ...(rehearseMaria ? ["other_driver"] : [])].map(role => [
            role, { email: role + "@fleet-browser.example.invalid", password: "Uat-" + randomBytes(20).toString("hex") },
        ]));
        await writeFile(path.join(scratch, "fleet.sqlite"), "");
        const key = "base64:" + randomBytes(32).toString("base64");
        let maria;
        if (rehearseMaria) {
            const id = randomBytes(8).toString("hex");
            const database = `fleet_log1_rehearsal_${id}`;
            const password = randomBytes(24).toString("hex");
            const marker = randomBytes(24).toString("hex");
            const env = { ...process.env, MARIADB_DATABASE: database, MARIADB_USER: "fleet_rehearsal",
                MARIADB_PASSWORD: password, MARIADB_ROOT_PASSWORD: randomBytes(24).toString("hex") };
            const network = `fleet-log1-network-${id}`;
            await runFile("docker", ["network", "create", network]);
            databaseNetwork = network;
            const container = `fleet-log1-maria-${id}`;
            try {
                await runFile("docker", ["run", "--detach", "--pull", "never", "--name", container, "--network", network,
                    "--publish", "127.0.0.1::3306", "--tmpfs", "/var/lib/mysql", "--env", "MARIADB_DATABASE", "--env", "MARIADB_USER",
                    "--env", "MARIADB_PASSWORD", "--env", "MARIADB_ROOT_PASSWORD", "mariadb:11.8.8", "--skip-log-bin"], { env });
                databaseContainer = container;
            } catch {
                const idResult = await runFile("docker", ["ps", "-aq", "--filter", `name=^/${container}$`]);
                if (idResult.stdout.trim()) databaseContainer = container;
                throw new Error("Could not start exact MariaDB 11.8.8 image");
            }
            await waitFor(async () => (await runFile("docker", ["exec", container, "sh", "-c",
                'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mariadb -N --protocol=TCP -h 127.0.0.1 -u root -e "SELECT VERSION()"'])).stdout.trim().startsWith("11.8.8-MariaDB"), "MariaDB 11.8.8", 65000);
            await runFile("docker", ["exec", container, "sh", "-c",
                'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mariadb -u root "$MARIADB_DATABASE" -e "$1"', "sh",
                `CREATE TABLE rehearsal_guard (marker CHAR(48) NOT NULL); INSERT INTO rehearsal_guard VALUES ('${marker}');`]);
            const published = (await runFile("docker", ["port", container, "3306/tcp"])).stdout.trim();
            assert.match(published, /^127\.0\.0\.1:\d+$/);
            maria = { database, password, marker, port: Number(published.split(":").at(-1)) };
        }
        await writeFile(path.join(scratch, "settings.json"), JSON.stringify({ origin, accounts, key, maria, supplier: supplierLifecycle }));
        const environment = { ...process.env, FLEET_BROWSER_TEST_ROOT: scratch };
        const php = async action => JSON.parse((await promisify(execFile)("php", [fixtureFile, action], { cwd: project, env: environment })).stdout);
        const routes = await php("seed");
        if (rehearseMaria) console.log(`${routes.DATABASE_VERSION} InnoDB | Historical dispatch and null timestamps preserved | Incompatible DDL rejected | Partial DDL retried`);
        const credential = createHash("sha256").update(key).digest("hex");
        const api = (id, keyId = "browser-rehearsal", kind = "deliveries") => fetch(`${origin}/api/v1/integrations/${kind}/${id}/transport-status`, {
            headers: keyId ? { "X-API-Key": keyId + "." + credential } : {},
        });
        for (const port of [backend, contender].filter(Boolean)) {
            phpProcesses.push(spawn("php", ["-S", "127.0.0.1:" + port, "-t", path.join(project, "public"), fixtureFile], {
                cwd: project, env: environment, stdio: "ignore", windowsHide: true,
            }));
        }
        await waitFor(async () => (await fetch(origin + "/login", { signal: AbortSignal.timeout(2000) })).ok, "isolated PHP server");
        chromeProcess = spawn(chrome, [
            "--headless=new", "--disable-background-networking", "--disable-component-update", "--no-first-run", "--disable-default-apps",
            "--disable-gpu", "--disable-quic", "--remote-debugging-port=" + debugPort, "--remote-debugging-address=127.0.0.1",
            "--user-data-dir=" + path.join(scratch, "chrome"),
            "--proxy-server=http://127.0.0.1:" + offlinePort,
            "--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1, EXCLUDE localhost", "about:blank",
        ], { stdio: "ignore", windowsHide: true });
        chromeProcess.on("error", error => process.stderr.write("Chrome start failed: " + error.message + "\n"));
        await devtools.connect(debugPort);
        const dispatcher = await devtools.newPage(origin);
        const mailLog = path.join(scratch, "app-storage/logs/laravel.log");
        await login(dispatcher, accounts.dispatcher, mailLog);
        const mutate = (page, url, body, method = "POST") => page.evaluate(`(async()=>{
            const headers={Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content};
            const r=await fetch(${JSON.stringify(url)},{method:${JSON.stringify(method)},headers,body:${JSON.stringify(JSON.stringify(body))}});
            return {status:r.status,data:await r.json().catch(()=>({}))};
        })()`);
        const verifyStatusMatrix = async manager => {
            const matrix = await php("status-matrix");
            for (const [index, page] of [dispatcher, manager].entries()) {
                for (const [status, id] of Object.entries(matrix)) {
                    if (index === 0) {
                        await page.navigate("/reservation");
                        await page.fill("#reservationSearch", `SYN-STATUS-${status}`);
                        await page.click(`tr[data-id="${id}"] .view-reservation`);
                    } else {
                        await page.send("Page.navigate", { url: `${origin}/reservation?view_reservation=${id}` });
                    }
                    await page.wait(`(() => {
                        const modal = document.querySelector('#viewReservationModal.show');
                        const badge = modal?.querySelector('[data-reservation-detail-status]');
                        return modal?.currentReservation?.id === ${id} && badge?.textContent.trim() === ${JSON.stringify(status)} && badge.checkVisibility();
                    })()`, `${status} badge via ${index === 0 ? "list" : "direct link"}`);
                }
            }
            console.log("All six reservation status badges visible for Dispatcher and Fleet Manager");
        };
        if (supplierLifecycle) {
            const asn = "ASN-Browser-01";
            const list = "/reservation/supplier-pickups";
            const detail = `${list}/${asn}`;
            const status = async () => {
                const response = await api(asn, "browser-rehearsal", "supplier-pickups");
                assert.equal(response.status, 200);
                return (await response.json()).data;
            };
            const waitPost = (page, mark, pathname) => waitFor(() => page.requests.slice(mark).find(record =>
                record.method === "POST" && record.url.pathname === pathname && record.status), pathname);
            await dispatcher.navigate(list);
            await dispatcher.click(`a[href="${detail}"]`);
            await dispatcher.wait(`location.pathname === ${JSON.stringify(detail)} && document.querySelector('[name="schedule_date"]')`, "reviewed supplier booking form");
            await dispatcher.fill('[name="schedule_date"]', routes.SUPPLIER.schedule);
            await dispatcher.fill('[name="schedule_time"]', "08:35");
            await dispatcher.fill('[name="priority"]', "urgent");
            if (rehearseMaria) racePath = `${detail}/reservation`;
            const booking = dispatcher.requests.length;
            await dispatcher.click('form[action$="/reservation"] button[type="submit"]');
            assert.equal((await waitPost(dispatcher, booking, `${detail}/reservation`)).status, 303);
            const reservationId = await dispatcher.wait('new URL(location.href).searchParams.get("view_reservation")', "booked reservation");
            assert.equal((await status()).transport_status, "pending_approval");
            const assignment = await mutate(dispatcher, `/reservation/${reservationId}`, {
                reservation_number: (await status()).reservation_number, request_type: "supplier_pickup", priority: "urgent",
                pickup_location: "1 Synthetic Road", destination: "2 Synthetic Road", schedule_date: routes.SUPPLIER.schedule,
                schedule_time: "08:35", vehicle_id: routes.SUPPLIER.vehicle, driver_id: routes.SUPPLIER.driver,
            }, "PUT");
            assert.equal(assignment.status, 200, JSON.stringify(assignment.data));
            assert.equal((await mutate(dispatcher, `/reservation/${reservationId}/approve`, {})).status, 200);
            const createRoute = await mutate(dispatcher, "/route-planning", { reservation_id: Number(reservationId), department: "Logistics" });
            assert.equal(createRoute.status, 201, JSON.stringify(createRoute.data));
            const route = createRoute.data.routePlan;
            const transitionRoute = async (next, revision) => {
                const result = await mutate(dispatcher, `/route-planning/${route.id}/transition`, {
                    expected_estimate_revision: revision, status: next, origin: "1 Synthetic Road", destination: "2 Synthetic Road",
                    department: "Logistics", estimated_distance: 3, estimated_time: 15,
                });
                assert.equal(result.status, 200, JSON.stringify(result.data));
                return result.data.routePlan.estimate_revision;
            };
            await transitionRoute("Planned", route.estimate_revision);
            await dispatcher.navigate("/route-planning");
            await dispatcher.click(`tr[data-route-id="${route.id}"] .edit-route`);
            await dispatcher.wait('document.querySelector("#routeFormModal.show") && !document.querySelector("#supplierRouteCoordinates").hidden', "supplier coordinate editor");
            await dispatcher.evaluate(`(() => {
                initRouteLeafletMap = async () => ({});
                drawRouteOnLeaflet = () => {};
                window.syntheticGeocodeCalls = 0;
                const nativeFetch = window.fetch.bind(window);
                window.fetch = (url, options) => {
                    if (String(url).startsWith('https://nominatim.openstreetmap.org/')) {
                        window.syntheticGeocodeCalls++;
                        return Promise.resolve(new Response('[]', {headers:{'Content-Type':'application/json'}}));
                    }
                    return nativeFetch(url, options);
                };
            })()`);
            await dispatcher.click("#optimizeRouteBtn");
            await dispatcher.wait('document.body.textContent.includes("Confirm the pickup and destination coordinates")', "actionable unresolved location error");
            const geocodes = await dispatcher.evaluate("window.syntheticGeocodeCalls");
            for (const [field, value] of Object.entries({origin_latitude: 14.123, origin_longitude: 121.123, destination_latitude: 14.124, destination_longitude: 121.124})) {
                await dispatcher.fill(`[data-coordinate="${field}"]`, value);
            }
            const pinMark = dispatcher.requests.length;
            await dispatcher.click("#confirmSupplierRouteCoordinates");
            assert.equal((await waitPost(dispatcher, pinMark, `/route-planning/${route.id}/supplier-coordinates`)).status, 200);
            await dispatcher.wait('document.querySelector("#supplierRouteCoordinateFeedback").textContent.includes("Coordinates saved")', "persisted coordinates feedback");
            const routingMark = dispatcher.requests.length;
            await dispatcher.click("#optimizeRouteBtn");
            assert.equal((await waitPost(dispatcher, routingMark, "/route-planning/traffic-route")).status, 200);
            await dispatcher.wait('!document.querySelector("#applyRouteOptimizationBtn").disabled', "optimization using confirmed coordinates");
            assert.equal(await dispatcher.evaluate("window.syntheticGeocodeCalls"), geocodes);
            await dispatcher.click("#applyRouteOptimizationBtn");
            await dispatcher.fill("#routeStatus", "Ready For Dispatch");
            const ready = dispatcher.requests.length;
            await dispatcher.click("#saveRouteBtn");
            assert.equal((await waitPost(dispatcher, ready, `/route-planning/${route.id}/transition`)).status, 200);
            await dispatcher.navigate("/dispatch");
            await dispatcher.click("#createDispatchBtn");
            await dispatcher.wait(`Array.from(document.querySelector('#dispatchReservation').options).some(o=>o.value===${JSON.stringify(reservationId)})`, "supplier dispatch option");
            await dispatcher.fill("#dispatchReservation", reservationId);
            await dispatcher.wait('document.querySelector("#dispatchDriver")?.value && !document.querySelector("#dispatchForm [type=submit]").disabled', "supplier dispatch form ready");
            const dispatchWrite = dispatcher.requests.length;
            if (rehearseMaria) racePath = "/dispatch";
            await dispatcher.click("#dispatchForm [type=submit]");
            assert.equal((await waitPost(dispatcher, dispatchWrite, "/dispatch")).status, 201);

            const driver = await devtools.newPage(origin);
            await login(driver, accounts.driver, mailLog);
            await driver.navigate("/dispatch");
            const dispatchId = await driver.wait('document.querySelector(".accept-dispatch")?.dataset.id', "driver supplier dispatch");
            const lifecycle = async (selector, action, expected) => {
                const mark = driver.requests.length;
                await driver.click(selector);
                if (rehearseMaria && expected === 200) racePath = `/dispatch/${dispatchId}/${action}`;
                await driver.click(action === "accept" ? "#confirmAcceptDispatch" : "#confirmFleetConfirmation");
                assert.equal((await waitPost(driver, mark, `/dispatch/${dispatchId}/${action}`)).status, expected);
            };
            await lifecycle(".accept-dispatch", "accept", 200);
            await lifecycle(".dispatch-start-trip", "transition", 422);
            await driver.click('[data-checklist-action="create"][data-checklist-type="pre"]');
            await driver.fill("#preTripResult", "passed");
            await driver.evaluate('document.querySelectorAll("[data-pre-check]:enabled").forEach(field=>field.checked=true)');
            const check = driver.requests.length;
            if (rehearseMaria) racePath = "/dispatch/pre-trip-checklists";
            await driver.click("#saveDispatchChecklist");
            assert.equal((await waitPost(driver, check, "/dispatch/pre-trip-checklists")).status, 201);
            await lifecycle(".dispatch-start-trip", "transition", 200);
            await lifecycle(".dispatch-arrived", "transition", 200);
            await lifecycle(".dispatch-complete", "transition", 200);
            assert.equal((await status()).pickup_proof_status, "pending");
            await driver.click(".submit-trip-log");
            await driver.wait('document.querySelector("#tripLogDeliveryPhotoGroup label").textContent === "Pickup Proof" && document.querySelector("#tripLogDeliveryPhoto").required', "required pickup evidence");
            await driver.fill("#tripLogStartOdometer", 100);
            await driver.fill("#tripLogEndOdometer", 103);
            await driver.fill("#tripLogDistance", 3);
            await driver.fill("#tripLogFuelUsed", 0.2);
            await driver.evaluate(`(()=>{
                const png=Uint8Array.from(atob("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aVT0AAAAASUVORK5CYII="), c=>c.charCodeAt(0));
                for (const id of ["tripLogLogbookPhoto","tripLogArrivalPhoto","tripLogDeliveryPhoto"]) {
                    const transfer=new DataTransfer(); transfer.items.add(new File([png],id+".png",{type:"image/png"}));
                    const field=document.getElementById(id); field.files=transfer.files; field.dispatchEvent(new Event("change",{bubbles:true}));
                }
            })()`);
            const proof = driver.requests.length;
            if (rehearseMaria) racePath = `/trip-logs/${dispatchId}`;
            await driver.click("#submitTripLog");
            assert.equal((await waitPost(driver, proof, `/trip-logs/${dispatchId}`)).status, 201);
            const completed = await status();
            assert.equal(completed.asn_number, asn);
            assert.equal(completed.delivery_id, "SYN-Provider-001");
            assert.equal(completed.transport_status, "completed");
            assert.equal(completed.pickup_proof_status, "recorded");
            for (const key of ["started_at", "arrived_at", "completed_at", "proof_recorded_at"]) assert.ok(Number.isFinite(Date.parse(completed[key])));
            await dispatcher.navigate("/dispatch");
            await dispatcher.click(".view-trip-log");
            await dispatcher.wait('document.querySelector(\'img[src$="/proof/delivery"]\')', "supplier proof image");
            await dispatcher.evaluate('document.querySelector(\'img[src$="/proof/delivery"]\').scrollIntoView()');
            await dispatcher.wait('document.querySelector(\'img[src$="/proof/delivery"]\')?.naturalWidth > 0', "visible supplier proof");
            if (rehearseMaria) {
                const other = await devtools.newPage(origin);
                await login(other, accounts.other_driver, mailLog);
                const proofPath = await dispatcher.evaluate('new URL(document.querySelector(\'img[src$="/proof/delivery"]\').src).pathname');
                assert.equal(await other.evaluate(`fetch(${JSON.stringify(proofPath)}, {headers:{Accept:'application/json'}}).then(r=>r.status)`), 403);
                assert.equal((await mutate(other, `/dispatch/${dispatchId}/transition`, { trip_status: "En Route" })).status, 403);
            }
            assert.deepEqual(await php("verify-supplier"), { asn, delivery: "SYN-Provider-001", status: "Completed", checklists: 1, logs: 1, privateFiles: 3, publicFiles: 0 });
            if (rehearseMaria) assert.deepEqual(races.map(race => race.statuses), [[303, 303], [201, 422], [200, 422], [201, 409], [200, 422], [200, 422], [200, 422], [201, 422]]);
            console.log("LOG 2 reviewed ASN booked once, assigned, approved, routed, dispatched and completed with private pickup proof | Status projection verified" + (rehearseMaria ? " | Eight two-process races passed" : ""));
            const manager = await devtools.newPage(origin);
            await login(manager, accounts.fleet_manager, mailLog);
            await verifyStatusMatrix(manager);
            return;
        }
        const deliveryPath = "/reservation/log1-deliveries/SYN-BROWSER-OPTIMIZE";
        await dispatcher.navigate(deliveryPath);
        await dispatcher.fill('[name="schedule_date"]', routes.LOG1.schedule);
        await dispatcher.fill('[name="schedule_time"]', "09:15");
        if (rehearseMaria) racePath = `${deliveryPath}/reservation`;
        const bookingMark = dispatcher.requests.length;
        await dispatcher.click('form[action$="/reservation"] button[type="submit"]');
        const bookingStatus = await waitFor(() => dispatcher.requests.slice(bookingMark).find(record => record.method === "POST" && record.url.pathname === `${deliveryPath}/reservation` && record.status), "LOG1 booking response");
        assert.equal(bookingStatus.status, 303);
        const bookingId = Number(await dispatcher.wait('new URL(location.href).searchParams.get("view_reservation")', "booked LOG1 reservation"));
        const booked = await dispatcher.evaluate(`fetch('/reservation/${bookingId}', {headers:{Accept:'application/json'}}).then(response=>response.json())`);
        const reservationNumber = booked.reservation.reservation_number;
        const assigned = await mutate(dispatcher, `/reservation/${bookingId}`, { reservation_number: reservationNumber, request_type: "medical_supply_delivery",
            pickup_location: "Synthetic Campus Warehouse", destination: "Synthetic Campus", priority: "urgent",
            schedule_date: routes.LOG1.schedule, schedule_time: "09:15", vehicle_id: routes.LOG1.vehicle, driver_id: routes.LOG1.driver }, "PUT");
        assert.equal(assigned.status, 200, JSON.stringify(assigned.data));
        assert.equal((await mutate(dispatcher, `/reservation/${bookingId}/approve`, {})).status, 200);
        const createdRoute = await mutate(dispatcher, "/route-planning", { reservation_id: bookingId, route_number: "SYN-BROWSER-OPTIMIZE", department: "Logistics" });
        assert.equal(createdRoute.status, 201, JSON.stringify(createdRoute.data));
        routes.OPTIMIZE = { reservation: bookingId, route: createdRoute.data.routePlan.id };
        const observedRoute = await dispatcher.evaluate(`fetch('/route-planning/${routes.OPTIMIZE.route}', {headers:{Accept:'application/json'}}).then(response=>response.json())`);
        const planned = await mutate(dispatcher, `/route-planning/${routes.OPTIMIZE.route}/transition`, { status: "Planned", department: "Logistics",
            origin: "Synthetic Campus Warehouse", destination: "Synthetic Ward Receiving Point",
            expected_estimate_revision: observedRoute.routePlan.estimate_revision });
        assert.equal(planned.status, 200, JSON.stringify(planned.data));
        await dispatcher.navigate("/reservation");
        assert.equal(await dispatcher.evaluate('document.querySelectorAll("#viewReservationStatusSummary").length'), 1);
        await dispatcher.evaluate(`(() => {
            const duplicate = document.createElement("span");
            duplicate.id = "viewReservationStatusSummary";
            duplicate.hidden = true;
            document.body.prepend(duplicate);
        })()`);
        await dispatcher.click(`tr[data-id="${routes.RESERVATION_STATUS}"] .view-reservation`);
        await dispatcher.wait('document.querySelector("#viewReservationModal.show")', "Reservation Details");
        const readStatusBadge = `(() => {
            const modal = document.querySelector("#viewReservationModal");
            const badge = modal.querySelector("#viewReservationStatusSummary");
            const text = document.createRange();
            text.selectNodeContents(badge);
            const rect = text.getBoundingClientRect();
            const style = getComputedStyle(badge);
            const foreground = document.elementFromPoint(rect.x + rect.width / 2, rect.y + rect.height / 2);
            return { label: badge.textContent.trim(), apiStatus: modal.currentReservation?.status,
                visible: badge.checkVisibility({opacityProperty: true, visibilityProperty: true}) &&
                    rect.width > 0 && rect.height > 0 && badge.contains(foreground) &&
                    style.color !== "rgba(0, 0, 0, 0)" && style.color !== style.backgroundColor,
                count: document.querySelectorAll("#viewReservationStatusSummary").length };
        })()`;
        const expectedBadge = { label: "Pending", apiStatus: "Pending", visible: true, count: 2 };
        assert.deepEqual(await dispatcher.evaluate(readStatusBadge), expectedBadge);
        assert.equal(await dispatcher.evaluate('document.getElementById("viewReservationStatusSummary").textContent'), "");
        assert.ok(dispatcher.requests.some(request => request.method === "GET" &&
            request.url.pathname === "/reservation/" + routes.RESERVATION_STATUS && request.status === 200));
        await dispatcher.evaluate(`(async () => {
            const selector = "#viewReservationModal #viewReservationStatusSummary";
            const badge = document.querySelector(selector);
            await loadReservations();
            if (document.querySelector(selector) !== badge) {
                throw new Error("The list refresh replaced the open status badge");
            }
        })()`);
        assert.deepEqual(await dispatcher.evaluate(readStatusBadge), expectedBadge);
        console.log("Reservation Details | API HTTP 200 Pending | Visible modal badge despite a competing ID, before and after list refresh");
        await dispatcher.navigate("/route-planning");
        const row = 'tr[data-route-id="' + routes.OPTIMIZE.route + '"]';
        const start = dispatcher.requests.length;
        await dispatcher.click(row + " .view-route");
        await dispatcher.wait('document.querySelector("#viewRouteModal.show")', "read-only internal route preview");
        await dispatcher.click("#closeViewRouteBtn");
        await dispatcher.click(row + " .edit-route");
        await dispatcher.wait('document.querySelector("#routeFormModal.show")', "internal route editor");
        assert.equal(await dispatcher.evaluate('document.querySelector("#optimizeRouteBtn").disabled'), true);
        assert.match(await dispatcher.evaluate('document.querySelector("#routeFormWorkflowMessage").textContent'), /Manual Estimate Attestation/);
        await dispatcher.click("#optimizeRouteBtn", true);
        const denial = await dispatcher.evaluate('(async()=>{try{await optimizeRouteWithOsrm(collectRouteFormData({forCalculation:true}));}catch(error){return error.message;}})()');
        assert.match(denial, /public geocoding is unavailable/i);
        assertNoLocationRequests(dispatcher.requests.slice(start), origin);
        routeListUnavailable = true;
        await dispatcher.fill("#routeNotes", "Synthetic review during a route-list outage");
        await dispatcher.click("#saveRouteBtn");
        const update = await waitFor(() => dispatcher.requests.slice(start).find(record => record.url.pathname ===
            "/route-planning/" + routes.OPTIMIZE.route && record.method === "PUT" && record.status !== null), "route update response");
        assert.equal(update.status, 200);
        await waitFor(() => dispatcher.requests.slice(start).find(record => record.url.pathname === "/route-planning"
            && record.url.searchParams.has("show_archived") && record.status === 503), "failed route-list refresh");
        const routeId = JSON.stringify(routes.OPTIMIZE.route);
        await dispatcher.wait(`!isLoadingRouteData && getRouteRecordById(${routeId})?.notes === "Synthetic review during a route-list outage"`, "cached route update");
        assert.equal(await dispatcher.evaluate(`getRouteRecordById(${routeId}).internalRouteOnly`), true);
        assert.equal(await dispatcher.evaluate('document.querySelector("#routeMapState").textContent'), "Internal Hospital Route");
        assertNoLocationRequests(dispatcher.requests.slice(start), origin);
        routeListUnavailable = false;
        console.log(devtools.version + " | Internal Optimize disabled and an internal route save survived a failed list refresh with zero public location requests");

        await dispatcher.click(row + " .edit-route");
        await dispatcher.wait('document.querySelector("#routeFormModal.show") && !document.querySelector("#internalRouteEstimate").hidden',
            "attestation form on a Planned route");
        const revision = await dispatcher.evaluate("routeObservedEstimateRevision");
        await dispatcher.fill("#internalRouteDistance", "1e-1");
        await dispatcher.fill("#internalRouteMinutes", "7");
        await dispatcher.fill("#internalRouteMethod", "on_site_measurement");
        await dispatcher.fill("#internalRouteNotes", "Synthetic measured distance along the internal corridor.");
        await dispatcher.click("#internalRouteSameCampus");
        const routeWrites = dispatcher.requests.length;
        await dispatcher.click("#saveRouteBtn");
        await dispatcher.wait('document.querySelector("#internalRouteEstimateFeedback").textContent.includes("Use Save and attest estimate")',
            "measurement save guidance");
        assert.equal(await dispatcher.evaluate('document.querySelector("#internalRouteDistance").value'), "1e-1");
        assert.equal(dispatcher.requests.slice(routeWrites).filter(request => request.method !== "GET" &&
            request.url.pathname.startsWith("/route-planning/")).length, 0);

        await dispatcher.click("#saveInternalRouteEstimate");
        const attested = await waitFor(() => dispatcher.requests.slice(routeWrites).find(request => request.method === "POST" &&
            request.url.pathname === "/route-planning/" + routes.OPTIMIZE.route + "/internal-estimate" && request.status !== null), "attestation response");
        assert.equal(attested.status, 200);
        await dispatcher.wait('document.querySelector("#internalRouteEstimateFeedback").textContent.includes("saved and attested")',
            "attestation success feedback");
        assert.equal(await dispatcher.evaluate("routeObservedEstimateRevision"), revision + 1);
        assertNoLocationRequests(dispatcher.requests.slice(routeWrites), origin);
        console.log("Save and attest estimate HTTP 200 | Planned route kept its status and advanced its estimate revision");

        await dispatcher.fill("#routeStatus", "Ready For Dispatch");
        const readinessWrites = dispatcher.requests.length;
        await dispatcher.click("#saveRouteBtn");
        const ready = await waitFor(() => dispatcher.requests.slice(readinessWrites).find(record =>
            record.method === "POST" && record.url.pathname === `/route-planning/${routes.OPTIMIZE.route}/transition` && record.status), "Ready transition");
        assert.equal(ready.status, 200);
        await dispatcher.navigate("/dispatch");
        assert.equal(await dispatcher.dispatch(routes.INVALID.reservation), 422);
        await dispatcher.click("#createDispatchBtn");
        await dispatcher.wait('document.querySelector("#dispatchNumber")?.value.startsWith("DSP-") && ' +
            'Array.from(document.querySelector("#dispatchReservation").options).some(o=>o.value===' +
            JSON.stringify(String(routes.OPTIMIZE.reservation)) + ")", "available Ready LOG 1 reservation");
        await dispatcher.fill("#dispatchReservation", routes.OPTIMIZE.reservation);
        await dispatcher.wait('document.querySelector("#dispatchDriver")?.value && !document.querySelector("#dispatchForm [type=submit]").disabled', "assigned driver and Save Dispatch");
        assert.deepEqual(await dispatcher.evaluate('({empty:document.querySelector("#dispatchPatient").value==="",readonly:document.querySelector("#dispatchPatient").readOnly})'),
            { empty: true, readonly: true });
        const writes = dispatcher.requests.length;
        if (rehearseMaria) racePath = "/dispatch";
        await dispatcher.click("#dispatchForm [type=submit]");
        const posted = await waitFor(() => dispatcher.requests.slice(writes).find(record => record.url.pathname === "/dispatch" && record.method === "POST" && record.status !== null), "Save Dispatch response");
        assert.equal(posted.status, 201);
        await dispatcher.wait('document.querySelector("#dispatchTableBody").textContent.includes("Pending")', "Pending dispatch row");
        const manager = await devtools.newPage(origin);
        await login(manager, accounts.fleet_manager, mailLog);
        assert.equal(await manager.dispatch(routes.OPTIMIZE.reservation), 403);
        assert.deepEqual(await php("verify"), {
            dispatches: [{ reservation_id: routes.OPTIMIZE.reservation, trip_status: "Pending" }],
            patientName: null,
            measurement: { status: "Ready For Dispatch", distance: "0.10", minutes: 7, revision: revision + 1,
                provenanceLinked: true, attestations: 1, audits: 1 },
        });
        console.log("Save Dispatch HTTP 201 | Invalid current evidence HTTP 422 | Unauthorized HTTP 403 | Exactly one Pending row and no patient name");

        const driver = await devtools.newPage(origin);
        await login(driver, accounts.driver, mailLog);
        await driver.navigate("/dispatch");
        const dispatchId = await driver.wait('document.querySelector(".accept-dispatch")?.dataset.id', "assigned driver's Pending dispatch");
        const other = rehearseMaria ? await devtools.newPage(origin) : null;
        if (other) {
            await login(other, accounts.other_driver, mailLog);
            assert.equal(await other.evaluate(`(async()=> (await fetch('/dispatch/${dispatchId}/accept', {method:'POST', headers:{
                Accept:'application/json', 'X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content
            }})).status)()`), 403);
        }
        const lifecycle = async (selector, action, status) => {
            const before = driver.requests.length;
            await driver.click(selector);
            if (rehearseMaria && status === 200) racePath = `/dispatch/${dispatchId}/${action}`;
            await driver.click(action === "accept" ? "#confirmAcceptDispatch" : "#confirmFleetConfirmation");
            const result = await waitFor(() => driver.requests.slice(before).find(record =>
                record.method === "POST" && record.url.pathname === `/dispatch/${dispatchId}/${action}` && record.status), selector);
            assert.equal(result.status, status);
        };
        await lifecycle(".accept-dispatch", "accept", 200);
        await lifecycle(".dispatch-start-trip", "transition", 422);
        await driver.click('[data-checklist-action="create"][data-checklist-type="pre"]');
        await driver.fill("#preTripResult", "passed");
        await driver.evaluate('document.querySelectorAll("[data-pre-check]:enabled").forEach(field=>field.checked=true)');
        const beforeChecklist = driver.requests.length;
        if (rehearseMaria) racePath = "/dispatch/pre-trip-checklists";
        await driver.click("#saveDispatchChecklist");
        const checklist = await waitFor(() => driver.requests.slice(beforeChecklist).find(record =>
            record.method === "POST" && record.url.pathname === "/dispatch/pre-trip-checklists" && record.status), "pre-trip submission");
        assert.equal(checklist.status, 201);
        if (rehearseMaria) {
            assert.equal(await php("stale-attestation"), revision + 2);
            await lifecycle(".dispatch-start-trip", "transition", 422);
            assert.equal(await php("restore-attestation"), revision + 1);
        }
        await lifecycle(".dispatch-start-trip", "transition", 200);
        if (other) {
            assert.equal(await other.evaluate(`(async()=> (await fetch('/dispatch/${dispatchId}/transition', {method:'POST', headers:{
                Accept:'application/json', 'Content-Type':'application/json', 'X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content
            }, body:JSON.stringify({trip_status:'Arrived'})})).status)()`), 403);
        }
        await lifecycle(".dispatch-arrived", "transition", 200);
        await lifecycle(".dispatch-complete", "transition", 200);
        if (rehearseMaria) {
            assert.equal((await api("SYN-BROWSER-OPTIMIZE", null)).status, 401);
            assert.equal((await api("SYN-BROWSER-OPTIMIZE", "browser-unscoped")).status, 403);
            assert.equal((await api("syn-browser-optimize")).status, 404);
            const legacy = await api("284", "browser-rehearsal", "shipments");
            assert.equal(legacy.status, 200);
            const { data } = await legacy.json();
            assert.equal(data.shipment_id, "284");
            assert.equal(data.transport_status, "completed");
            assert.equal(data.delivery_proof_status, "pending");
            assert.equal("patient_name" in data || "started_at" in data, false);
            const completed = await api("SYN-BROWSER-OPTIMIZE");
            assert.equal(completed.status, 200);
            const current = (await completed.json()).data;
            assert.equal(current.delivery_proof_status, "pending");
            assert.equal(current.proof_recorded_at, null);
            assert.match(current.dispatch_number, /^DSP-/);
            assert.equal(current.reservation_number, reservationNumber);
            assert.equal(current.trip_status, "Completed");
            for (const field of ["started_at", "arrived_at", "completed_at"]) assert.ok(Number.isFinite(Date.parse(current[field])));
        }
        await driver.click(".submit-trip-log");
        assert.equal(await driver.evaluate('!document.querySelector("#tripLogDeliveryPhotoGroup").hidden && document.querySelector("#tripLogDeliveryPhoto").required'), true);
        await driver.fill("#tripLogStartOdometer", 100);
        await driver.fill("#tripLogEndOdometer", 101);
        await driver.fill("#tripLogDistance", 1);
        await driver.fill("#tripLogFuelUsed", 0.1);
        await driver.evaluate(`(()=>{
            const png=Uint8Array.from(atob("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aVT0AAAAASUVORK5CYII="), char => char.charCodeAt(0));
            for (const id of ["tripLogLogbookPhoto","tripLogArrivalPhoto","tripLogDeliveryPhoto"]) {
                const field=document.getElementById(id);
                const transfer=new DataTransfer();
                transfer.items.add(new File([png],id+".png",{type:"image/png"}));
                field.files=transfer.files;
                field.dispatchEvent(new Event("change",{bubbles:true}));
            }
        })()`);
        assert.equal(await driver.evaluate('document.querySelector("#tripLogForm").checkValidity()'), true);
        const beforeProof = driver.requests.length;
        if (rehearseMaria) racePath = `/trip-logs/${dispatchId}`;
        await driver.evaluate('document.querySelector("#tripLogForm").requestSubmit(document.querySelector("#submitTripLog"))');
        const proof = await waitFor(() => driver.requests.slice(beforeProof).find(record =>
            record.method === "POST" && record.url.pathname === `/trip-logs/${dispatchId}` && record.status), "trip log with delivery proof", 35000);
        assert.equal(proof.status, 201);
        await dispatcher.navigate("/dispatch");
        await dispatcher.click(".view-trip-log");
        await dispatcher.wait('document.querySelector(\'img[src$="/proof/delivery"]\')', "authorized proof image");
        await dispatcher.evaluate('document.querySelector(\'img[src$="/proof/delivery"]\').scrollIntoView()');
        await dispatcher.wait('Array.from(document.images).some(img=>img.src.includes("/trip-logs/") && img.src.endsWith("/proof/delivery") && img.complete && img.naturalWidth > 0 && img.getClientRects().length)', "visible protected delivery proof");
        if (rehearseMaria) {
            const proofPath = await dispatcher.evaluate('new URL(document.querySelector(\'img[src$="/proof/delivery"]\').src).pathname');
            assert.equal(await other.evaluate(`(async()=> (await fetch(${JSON.stringify(proofPath)}, {headers:{Accept:'application/json'}})).status)()`), 403);
            const recorded = await api("SYN-BROWSER-OPTIMIZE");
            assert.equal(recorded.status, 200);
            const { data } = await recorded.json();
            assert.deepEqual(Object.keys(data).sort(), ["delivery_id", "reservation_number", "dispatch_number", "transport_status",
                "reservation_status", "trip_status", "started_at", "arrived_at", "completed_at", "is_archived", "requested_pickup_at",
                "delivery_proof_status", "proof_recorded_at", "as_of"].sort());
            assert.equal(data.delivery_id, "SYN-BROWSER-OPTIMIZE");
            assert.equal(data.delivery_proof_status, "recorded");
            assert.ok(Number.isFinite(Date.parse(data.proof_recorded_at)));
            assert.deepEqual(races.map(race => race.statuses), [[303, 303], [201, 422], [200, 422], [201, 409], [200, 422], [200, 422], [200, 422], [201, 422]]);
            assert.deepEqual(await php("verify-race"), { status: "Completed", chronological: true, checklists: 1, logs: 1, privateFiles: 3, publicFiles: 0 });
            console.log("Eight two-process races passed | Cross-session writes/private proof denied | Both status API contracts passed | Ledger retry preserved new trip timestamps");
        }
        console.log("Driver accepted, pre-trip gate rejected start without checklist, then completed trip and viewed private delivery proof");
        await verifyStatusMatrix(manager);
    } finally {
        devtools.socket?.close();
        proxy.closeAllConnections();
        proxy.close();
        offline.closeAllConnections();
        offline.close();
        chromeProcess?.kill();
        for (const phpProcess of phpProcesses) phpProcess.kill();
        if (databaseContainer) await runFile("docker", ["rm", "--force", "--volumes", databaseContainer]);
        if (databaseNetwork) await runFile("docker", ["network", "rm", databaseNetwork]);
        await rm(scratch, { recursive: true, force: true, maxRetries: 10, retryDelay: 250 });
    }
});
