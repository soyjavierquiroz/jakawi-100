// Focused checkout checks using compiled assets and intercepted QA orders only.
// Supply the existing Playwright module, Chromium executable and a public Inertia HTML shell.
const { chromium } = require(process.env.JAKAWI_BROWSER_MODULE || 'playwright');
const fs = require('node:fs'), path = require('node:path'), assert = require('node:assert/strict');
const phase = process.env.JAKAWI_BROWSER_PHASE || 'candidate';
const root = process.env.JAKAWI_PUBLIC_ROOT || path.resolve(__dirname, '../../public');
const shell = fs.readFileSync(process.env.JAKAWI_BROWSER_SHELL, 'utf8');
const original = JSON.parse(shell.match(/<script[^>]*data-page="app"[^>]*>(.*?)<\/script>/s)[1]);
const manifest = JSON.parse(fs.readFileSync(root + '/build/manifest.json'));
const orderPath = '/mi-jakawi/productos-digitales/pedidos/12345678-1234-4234-8234-123456789012';
let qr;
function data(state = 'PENDING', manual = false) {
    const d = structuredClone(original); d.url = orderPath; d.component = 'digital/order';
    Object.assign(d.props, { errors: {}, flash: {}, communityBubble: null, giftAction: null, auth: { user: null }, canReplace: false,
        guest: null, beneficiary: null, trackingUrl: 'https://jakawi.com' + orderPath, canCollect: true,
        order: { reference: orderPath.split('/').pop(), short_reference: 'JK-000099', product_name: 'Brigadeiros gourmet', product_slug: 'qa-only', cover_url: null,
            public_price: '49.00', amount: '49.00', currency: 'BOB', status: state === 'PAID' ? 'confirmed' : 'pending', expires_at: null,
            member_at_purchase: false, collection: { bank: 'Banco Económico', holder: 'QA', account: 'QA' }, payments: [], delivery_type: 'hosted_app',
            access: state === 'PAID' ? { id: 77, status: 'active', delivery_status: 'ready' } : null, access_ready: state === 'PAID' },
        validation: { status: state === 'PAID' ? 'approved' : null, message: null, reconciliation: null },
        gateway: { method: manual ? 'manual' : 'cobrafacil', available: true, status: state, payment_id: 'QA_ONLY',
            expires_at: new Date(Date.now() + 1800000).toISOString(), qr: state === 'PENDING' ? qr : null, error: null, collection: { bank: 'Banco Económico', holder: 'QA' } },
    }); return d;
}
function html(d) {
    let s = shell.replace(/(<script[^>]*data-page="app"[^>]*>).*?(<\/script>)/s, (_, a, b) => a + JSON.stringify(d).replace(/</g, '\\u003c') + b);
    s = s.replace(/<link[^>]*href="[^"]*\/build\/[^"]*"[^>]*>/g, '').replace(/<script[^>]*type="module"[^>]*src="[^"]*\/build\/[^"]*"[^>]*><\/script>/g, '');
    return s.replace('</head>', `<link rel="stylesheet" href="/build/${manifest['resources/css/app.css'].file}"><script type="module" src="/build/${manifest['resources/js/app.tsx'].file}"></script></head>`);
}
(async () => {
    qr = await require('qrcode').toDataURL('JAKAWI QA ONLY - NO PAYABLE', { width: 340 });
    const browser = await chromium.launch({ executablePath: process.env.JAKAWI_CHROMIUM, headless: true, args: ['--no-sandbox', '--disable-dev-shm-usage', '--renderer-process-limit=1'] });
    const results = [], errors = [];
    async function run(width, scenario) {
        const context = await browser.newContext({ viewport: { width, height: width < 768 ? 844 : 900 }, isMobile: width < 768, hasTouch: width < 768, serviceWorkers: 'block' });
        const p = await context.newPage(); p.on('pageerror', e => errors.push(e.message));
        let state = data(), next = 'PENDING', requests = 0, active = 0, maxActive = 0, reloads = 0, posts = 0;
        const waiting = [], starts = [];
        const respond = async (r, value) => { active--; await r.fulfill({ contentType: 'application/json', body: JSON.stringify({ paid: value === 'PAID', gateway: data(value === 'MANUAL' ? 'PENDING' : value, value === 'MANUAL').props.gateway }) }).catch(() => {}); };
        await p.route('**/*', async r => {
            const q = r.request(), u = new URL(q.url());
            if (u.pathname === orderPath + '/pago' && q.method() === 'GET') {
                requests++; active++; maxActive = Math.max(active, maxActive); starts.push(await p.evaluate(() => Date.now()));
                if (next === 'HANG') { waiting.push(r); return; }
                if (next === 'ERROR') { active--; return r.fulfill({ status: 503, body: '{}' }); }
                if (next === 'PAID') state = data('PAID');
                if (next === 'MANUAL') state = data('PENDING', true);
                return respond(r, next);
            }
            if (q.method() === 'POST') {
                assert.equal(u.pathname, orderPath + '/pago'); assert.equal(JSON.parse(q.postData()).action, 'generate'); posts++;
                state = data(); state.props.gateway.payment_id = 'QA_REGENERATED'; next = 'PENDING';
                return r.fulfill({ headers: { 'X-Inertia': 'true' }, contentType: 'application/json', body: JSON.stringify(state) });
            }
            if (u.pathname === orderPath) {
                if (q.headers()['x-inertia']) { reloads++; return r.fulfill({ headers: { 'X-Inertia': 'true' }, contentType: 'application/json', body: JSON.stringify(state) }); }
                return r.fulfill({ contentType: 'text/html', body: html(state) });
            }
            if (u.pathname === orderPath + '/qr') return r.fulfill({ contentType: 'image/png', body: Buffer.from(qr.split(',')[1], 'base64') });
            if (u.pathname.startsWith('/build/') && phase === 'live') return r.continue();
            const f = path.join(root, u.pathname); if (fs.existsSync(f) && fs.statSync(f).isFile()) return r.fulfill({ path: f });
            return r.abort();
        });
        await p.clock.install({ time: 0 }); await p.clock.pauseAt(60000);
        await p.goto('https://jakawi.com' + orderPath, { waitUntil: 'domcontentloaded' });
        await p.getByRole('heading', { name: '¡Tu orden está lista!', exact: true }).waitFor();
        const tick = async ms => { await p.clock.runFor(ms); await p.waitForTimeout(100); };
        const verify = () => p.getByRole('button', { name: 'Verificar ahora', exact: true });
        if (phase === 'before') {
            next = 'HANG'; await p.getByRole('button', { name: 'YA PAGUÉ', exact: true }).click(); await tick(17000);
            assert(await p.getByRole('button', { name: 'CONSULTANDO…', exact: true }).isDisabled()); assert(maxActive >= 2);
            results.push({ width, scenario: 'original_bug', stuck_after_17_seconds: true, simultaneous_requests: maxActive });
        } else {
            assert.equal(await p.getByRole('button', { name: 'YA PAGUÉ', exact: true }).count(), 0);
            assert(await p.getByRole('heading', { name: 'Esperando tu pago', exact: true }).isVisible());
            assert(await p.getByText('Detectaremos automáticamente la confirmación de tu banco.', { exact: true }).isVisible());
            if (scenario === 'pending') {
                await verify().click(); await verify().waitFor(); assert.equal(requests, 1); assert(await verify().isEnabled());
                assert(await p.getByRole('img', { name: /QR exclusivo de esta orden/ }).isVisible());
                await p.reload({ waitUntil: 'domcontentloaded' }); await verify().waitFor();
                assert.equal(await p.getByRole('img', { name: /QR exclusivo de esta orden/ }).getAttribute('src'), qr);
                assert((await p.getByRole('img', { name: /QR exclusivo de esta orden/ }).boundingBox()).width >= 200);
                const count = requests; await tick(5000); assert.equal(requests, count + 1); await tick(5000); assert.equal(requests, count + 2);
                assert.equal(await p.getByRole('link', { name: 'ABRIR MI APLICACIÓN', exact: true }).count(), 0);
            } else if (scenario === 'timeout') {
                next = 'HANG'; await verify().click(); await tick(10000); assert.equal(requests, 1);
                await tick(6001); await verify().waitFor(); assert(await verify().isEnabled());
                assert(await p.getByText('No pudimos comprobar el pago en este momento', { exact: true }).isVisible());
                assert(await p.getByText('No pudimos actualizar el estado. Volveremos a comprobarlo', { exact: true }).isVisible());
                assert(await p.getByRole('img', { name: /QR exclusivo de esta orden/ }).isVisible());
                for (const r of waiting.splice(0)) { active--; await r.abort().catch(() => {}); }
                next = 'PENDING'; await tick(5000); await verify().waitFor(); assert.equal(await p.getByRole('alert').count(), 0);
            } else if (scenario === 'error') {
                next = 'ERROR'; await verify().click(); await verify().waitFor(); assert(await verify().isEnabled());
                assert(await p.getByRole('alert').isVisible()); next = 'PENDING'; await tick(5000); assert.equal(await p.getByRole('alert').count(), 0);
            } else if (scenario === 'paid') {
                next = 'PAID'; await tick(5000); await p.getByRole('link', { name: 'ABRIR MI APLICACIÓN', exact: true }).waitFor();
                assert(await p.getByRole('heading', { name: '¡Pago confirmado!', exact: true }).isVisible());
                const count = requests; await tick(30000); assert.equal(requests, count); assert.equal(reloads, 1);
                await p.reload({ waitUntil: 'domcontentloaded' }); await p.getByRole('link', { name: 'ABRIR MI APLICACIÓN', exact: true }).waitFor();
            } else if (['EXPIRED', 'CANCELLED'].includes(scenario)) {
                next = scenario; await tick(5000);
                await p.getByRole('heading', { name: scenario === 'EXPIRED' ? 'El QR venció' : 'Este cobro fue cancelado', exact: true }).waitFor();
                const count = requests; await tick(20000); assert.equal(requests, count);
                await p.getByRole('button', { name: scenario === 'EXPIRED' ? 'GENERAR NUEVO QR' : 'GENERAR QR DE MI ORDEN', exact: true }).click();
                await verify().waitFor(); assert.equal(posts, 1); assert.equal(state.props.order.reference, orderPath.split('/').pop());
            } else if (scenario === 'unmount') {
                next = 'MANUAL'; await tick(5000);
                await p.locator('input[type=file]').waitFor({ state: 'attached' });
                const count = requests; await tick(20000); assert.equal(requests, count);
                assert.equal(posts, 0);
            } else if (scenario === 'visibility') {
                await p.evaluate(() => { Object.defineProperty(document, 'hidden', { configurable: true, value: true }); document.dispatchEvent(new Event('visibilitychange')); });
                await tick(20000); assert.equal(requests, 0);
                await p.evaluate(() => { Object.defineProperty(document, 'hidden', { configurable: true, value: false }); document.dispatchEvent(new Event('visibilitychange')); });
                await verify().waitFor(); assert.equal(requests, 1); const count = requests;
                // Leaving the checkout unmounts its component and clears polling.
                await p.goto('about:blank'); await tick(20000); assert.equal(requests, count);
            }
            assert(maxActive <= 1, 'Concurrent status requests');
            for (let i = 1; i < starts.length; i++) if (scenario !== 'pending') assert(starts[i] - starts[i - 1] >= 5000, 'Status request interval');
            if (p.url() !== 'about:blank') {
                assert(await p.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'Horizontal overflow');
                if (process.env.JAKAWI_BROWSER_OUTPUT) await p.screenshot({ path: path.join(process.env.JAKAWI_BROWSER_OUTPUT, `${phase}-${scenario}-${width}.png`) });
            }
            results.push({ width, scenario, result: 'PASS', requests, max_concurrent: maxActive, posts, reloads });
        }
        for (const r of waiting) await r.abort().catch(() => {});
        await context.close();
    }
    try {
        for (const width of phase === 'before' ? [390] : [390, 1440]) {
            for (const scenario of phase === 'before' ? ['original_bug'] : ['pending', 'timeout', 'error', 'paid', 'EXPIRED', 'CANCELLED', 'visibility', 'unmount']) {
                await run(width, scenario); console.log(`${phase} ${width} ${scenario} PASS`);
            }
        }
        assert.deepEqual(errors, []);
        const result = { result: 'PASS', phase, scope: 'Compiled checkout with intercepted QA states; no real orders, charges or rights', results };
        if (process.env.JAKAWI_BROWSER_OUTPUT) fs.writeFileSync(path.join(process.env.JAKAWI_BROWSER_OUTPUT, `${phase}-browser.json`), JSON.stringify(result, null, 2));
    } finally { await browser.close(); }
})().catch(e => { console.error(e.stack); process.exit(1); });
