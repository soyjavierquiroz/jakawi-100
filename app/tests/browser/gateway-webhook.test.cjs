// Real local Laravel/DB/queue endpoints. QA bootstrap forbids provider mutations.
const { chromium } = require(process.env.JAKAWI_BROWSER_MODULE);
const assert = require('node:assert/strict'), fs = require('node:fs');
const base = process.env.JAKAWI_QA_BASE || 'http://127.0.0.1:18829', phase = process.env.JAKAWI_BROWSER_PHASE || 'candidate';
const out = process.env.JAKAWI_BROWSER_OUTPUT;
(async () => {
    const browser = await chromium.launch({ executablePath: process.env.JAKAWI_CHROMIUM, headless: true,
        args: ['--no-sandbox', '--disable-dev-shm-usage', '--renderer-process-limit=1'] });
    const checkpoint = `${out}/${phase}-e2e.partial.json`;
    const results = process.env.JAKAWI_E2E_RESUME && fs.existsSync(checkpoint) ? JSON.parse(fs.readFileSync(checkpoint)) : [], errors = [];
    try {
        for (const width of [390, 1440]) for (const scenario of ['owner', 'beneficiary', 'recovery', 'return']) {
            if (results.some(v => v.width === width && v.scenario === scenario)) continue;
            const context = await browser.newContext({ viewport: { width, height: width === 390 ? 844 : 1000 }, serviceWorkers: 'block' });
            if (phase === 'live') await context.route('**/build/**', async route => {
                const response = await route.fetch({ url: 'https://jakawi.com' + new URL(route.request().url()).pathname });
                assert.equal(response.status(), 200); await route.fulfill({ response });
            });
            const page = await context.newPage(); page.on('pageerror', e => errors.push(e.message));
            const fixtureResponse = await context.request.get(base + '/_qa/fixture/' + (scenario === 'beneficiary' ? 'beneficiary' : 'owner'));
            assert.equal(fixtureResponse.status(), 200); const fixture = await fixtureResponse.json();
            let requests = 0, active = 0, maxActive = 0, firstPaid = null, inertia = 0, fullNavigations = 0;
            const starts = [], statusBodies = [];
            page.on('request', request => {
                if (request.url().endsWith(fixture.path + '/pago')) { requests++; active++; maxActive = Math.max(maxActive, active); starts.push(Date.now()); }
                if (request.url().endsWith(fixture.path) && request.headers()['x-inertia']) inertia++;
                if (request.isNavigationRequest() && request.resourceType() === 'document') fullNavigations++;
            });
            page.on('requestfinished', request => { if (request.url().endsWith(fixture.path + '/pago')) active--; });
            page.on('requestfailed', request => { if (request.url().endsWith(fixture.path + '/pago')) active--; });
            page.on('response', async response => {
                if (response.url().endsWith(fixture.path + '/pago')) {
                    assert.equal(response.status(), 200); assert(response.headers()['cache-control'].includes('no-store'));
                    const data = await response.json().catch(() => null); if (!data) return;
                    statusBodies.push(data.paid); if (data.paid && !firstPaid) firstPaid = Date.now();
                }
            });
            await page.goto(base + fixture.path, { waitUntil: 'domcontentloaded' });
            await page.getByRole('heading', { name: 'Esperando tu pago', exact: true }).waitFor();
            await page.getByText('Detectaremos automáticamente la confirmación de tu banco.', { exact: true }).waitFor();
            const qr = page.getByRole('img', { name: /QR exclusivo de esta orden/ }); assert(await qr.isVisible());
            // Let the first poll run naturally; the test never clicks Verificar ahora.
            await page.waitForResponse(r => r.url().endsWith(fixture.path + '/pago'), { timeout: 10000 });
            await page.waitForTimeout(100); assert(statusBodies.includes(false));
            if (scenario === 'return') await page.evaluate(() => { Object.defineProperty(document, 'hidden', { configurable: true, value: true }); document.dispatchEvent(new Event('visibilitychange')); });
            const emitted = Date.now(); let payload;
            if (scenario === 'recovery') {
                assert.equal((await context.request.get(base + '/_qa/recovery/' + fixture.id)).status(), 200);
            } else {
                payload = await (await context.request.get(base + '/_qa/payload/' + fixture.id)).json();
                // First delivery is the only delivery until the UI has updated.
                const response = await context.request.post(base + '/payments/cobrafacil/webhook', {
                    data: payload.raw, headers: { 'Content-Type': 'application/json', 'X-Gateway-Signature': payload.signature },
                }); assert.equal(response.status(), 200);
            }
            let resumed = null;
            if (scenario === 'return') {
                // Wait for the real worker while the tab is hidden, then return.
                for (let i = 0; i < 40; i++) {
                    const metrics = await (await context.request.get(base + '/_qa/metrics/' + fixture.id)).json();
                    if (metrics.order_status === 'confirmed') break; await page.waitForTimeout(100);
                }
                const count = requests; await page.waitForTimeout(200); assert.equal(requests, count);
                resumed = Date.now();
                await page.evaluate(() => { Object.defineProperty(document, 'hidden', { configurable: true, value: false }); document.dispatchEvent(new Event('visibilitychange')); });
            }
            await page.getByRole('heading', { name: '¡Tu aplicación está lista!', exact: true }).waitFor({ timeout: 14000 });
            await page.getByRole('heading', { name: '¡Pago confirmado!', exact: true }).waitFor();
            const displayed = Date.now();
            assert.equal(await qr.count(), 0);
            const cta = scenario === 'beneficiary' ? 'IR A MI JAKAWI' : 'ABRIR MI APLICACIÓN';
            assert(await page.getByRole('link', { name: cta, exact: true }).isVisible());
            let metrics = await (await context.request.get(base + '/_qa/metrics/' + fixture.id)).json();
            assert.equal(metrics.order_status, 'confirmed'); assert.equal(metrics.grant_count, 1); assert.equal(metrics.payment_count, 1); assert(metrics.grant_ready);
            const finishes = metrics.worker_trace.filter(v => v.phase === 'finish'); assert(finishes.length);
            const processed = finishes[0].at * 1000;
            assert(displayed - processed < 8000, 'Processed payment must update the screen within 8 seconds');
            assert(displayed - emitted < 13000, 'No delayed first dispatch');
            const resumedRequest = resumed ? starts.find(t => t >= resumed) : null;
            if (resumed) assert(resumedRequest - resumed < 250, 'Return to tab must immediately start a status request');
            const stoppedAt = requests; await page.waitForTimeout(5500); assert.equal(requests, stoppedAt); assert.equal(maxActive, 1);
            assert.equal(inertia, 1); assert.equal(fullNavigations, 1, 'No full page refresh needed');
            if (payload) {
                for (let i = 0; i < 2; i++) assert.equal((await context.request.post(base + '/payments/cobrafacil/webhook', {
                    data: payload.raw, headers: { 'Content-Type': 'application/json', 'X-Gateway-Signature': payload.signature },
                })).status(), 200);
                metrics = await (await context.request.get(base + '/_qa/metrics/' + fixture.id)).json();
                assert.equal(metrics.events.length, 1); assert.equal(metrics.grant_count, 1); assert.equal(metrics.payment_count, 1);
            } else assert.equal(metrics.events[0].source, 'status');
            if (scenario !== 'recovery') assert.equal(metrics.provider_reads, 0, 'Webhook state must be local, without provider calls');
            assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
            await page.screenshot({ path: `${out}/${phase}-${scenario}-${width}.png` });
            results.push({ width, scenario, result: 'PASS', webhook_to_processed_ms: scenario === 'recovery' ? null : Math.round(processed - emitted),
                processed_to_screen_ms: Math.round(displayed - processed), total_ms: displayed - emitted,
                return_to_screen_ms: resumed ? displayed - resumed : null, return_to_request_ms: resumed ? resumedRequest - resumed : null, first_paid_response_ms: firstPaid - emitted,
                requests, max_concurrent: maxActive, payment_count: metrics.payment_count, grant_count: metrics.grant_count,
                provider_reads: metrics.provider_reads, user_clicks: 0, full_page_refreshes: 0 });
            fs.writeFileSync(checkpoint, JSON.stringify(results, null, 2));
            console.log(`${phase} ${width} ${scenario}: ${displayed - emitted} ms total; ${Math.round(displayed - processed)} ms after processing PASS`);
            await context.close();
        }
        assert.deepEqual(errors, []);
        fs.writeFileSync(`${out}/${phase}-e2e.json`, JSON.stringify({ result: 'PASS', phase,
            scope: 'Real isolated Laravel HTTP, PostgreSQL database queue and worker; fake provider only, no bank orders/payments', results }, null, 2));
    } finally { await browser.close(); }
})().catch(e => { console.error(e.stack); process.exit(1); });
