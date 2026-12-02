export type GatewayView = { method: string; available: boolean; status: string | null; payment_id: string | null; expires_at: string | null; qr: string | null; error: string | null; collection?: { bank?: string; holder?: string } };
export type GatewayStatus = { paid: boolean; gateway: GatewayView };
export const gatewayConnectionError = 'No pudimos comprobar el pago en este momento';
export const gatewayRetryMessage = 'No pudimos actualizar el estado. Volveremos a comprobarlo';
const interval = 5000;
const timeout = 16000; // The backend already bounds the provider call at 12 seconds.
const terminal = (g: GatewayView) => ['PAID', 'EXPIRED', 'CANCELLED'].includes(g.status ?? '');

// One serial loop for the existing COM status endpoint, shared by both checkouts.
// Provider cadence, global API budget and durable recovery remain on the server.
export function watchGatewayStatus({ endpoint, initial, onResult, onChecking, onError }: {
    endpoint: string; initial: GatewayView;
    onResult: (data: GatewayStatus) => void;
    onChecking: (checking: boolean) => void;
    onError: (message: string) => void;
}) {
    let current = initial, paid = initial.status === 'PAID', stopped = false, pending = false;
    let lastStarted = 0, revalidate = false;
    let timer: ReturnType<typeof setTimeout> | undefined;
    let cancel: (() => void) | undefined;
    const active = () => !stopped && !document.hidden && current.method === 'cobrafacil' && !paid && !terminal(current);
    function schedule(delay = interval) {
        clearTimeout(timer);
        if (active()) timer = setTimeout(() => void check(), delay);
    }
    async function check(immediate = false) {
        if (!active() || pending) return;
        const remaining = interval - (Date.now() - lastStarted);
        if (!immediate && remaining > 0) { schedule(remaining); return; }
        clearTimeout(timer);
        pending = true; lastStarted = Date.now(); onChecking(true);
        const controller = new AbortController();
        let deadline: ReturnType<typeof setTimeout> | undefined;
        try {
            const expired = new Promise<never>((_, reject) => {
                cancel = () => { controller.abort(); reject(new Error('Status check interrupted')); };
                deadline = setTimeout(cancel, timeout);
            });
            const request = async () => {
                const response = await fetch(endpoint, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store', signal: controller.signal });
                if (!response.ok) throw new Error('Status unavailable');
                const data = await response.json() as GatewayStatus;
                if (typeof data.paid !== 'boolean' || !data.gateway || typeof data.gateway.method !== 'string'
                    || ![null, 'PENDING', 'PAID', 'EXPIRED', 'CANCELLED', 'creating', 'uncertain', 'failed'].includes(data.gateway.status)) throw new Error('Invalid status response');
                return data;
            };
            const data = await Promise.race([request(), expired]);
            if (!stopped) {
                current = data.gateway; paid = data.paid;
                onError(current.error ? gatewayConnectionError : '');
                onResult(data);
            }
        } catch {
            if (!stopped && !document.hidden) onError(gatewayConnectionError);
        } finally {
            clearTimeout(deadline); cancel = undefined; pending = false;
            if (!stopped) {
                onChecking(false);
                if (revalidate && active()) { revalidate = false; void check(true); }
                else { revalidate = false; schedule(); }
            }
        }
    }
    const pause = () => { clearTimeout(timer); cancel?.(); };
    const resume = (event?: PageTransitionEvent) => {
        if ((!event || event.persisted) && active()) {
            if (pending) revalidate = true;
            else void check(true);
        }
    };
    const visibility = () => { if (document.hidden) pause(); else resume(); };
    document.addEventListener('visibilitychange', visibility);
    window.addEventListener('pagehide', pause);
    window.addEventListener('pageshow', resume);
    schedule();
    return {
        check,
        stop() {
            stopped = true; pause();
            document.removeEventListener('visibilitychange', visibility);
            window.removeEventListener('pagehide', pause);
            window.removeEventListener('pageshow', resume);
        },
    };
}
