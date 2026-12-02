import { watchGatewayStatus, type GatewayView } from './lib/gateway-status';
import { metaBrowserTracker, type MetaBrowserContext } from './lib/meta-browser-tracker';
const data = document.getElementById('membership-meta-context');
if (data?.textContent) {
    const context = JSON.parse(data.textContent) as MetaBrowserContext;
    metaBrowserTracker.configure(context);
    context.events.forEach(event => metaBrowserTracker.emit(event));
}

const gatewayData = document.getElementById('gateway-status-context');
if (gatewayData?.textContent) {
    const { gateway, endpoint } = JSON.parse(gatewayData.textContent) as { gateway: GatewayView; endpoint: string };
    const button = document.getElementById('gateway-check') as HTMLButtonElement;
    const title = document.getElementById('gateway-title')!;
    const pending = document.getElementById('gateway-pending')!;
    const error = document.getElementById('gateway-error')!;
    const status = watchGatewayStatus({ endpoint, initial: gateway,
        onChecking: checking => { button.disabled = checking; button.textContent = checking ? 'Verificando…' : 'Verificar ahora'; },
        onError: message => { error.hidden = !message; },
        onResult: data => {
            if (data.paid || data.gateway.status === 'PAID') { title.textContent = '¡Pago confirmado!'; location.reload(); return; }
            if (data.gateway.method !== 'cobrafacil') { location.reload(); return; }
            const ended = ['EXPIRED', 'CANCELLED'].includes(data.gateway.status ?? '');
            title.textContent = data.gateway.status === 'PENDING' ? 'Esperando tu pago' : data.gateway.status === 'EXPIRED' ? 'El QR venció' : data.gateway.status === 'CANCELLED' ? 'Este cobro fue cancelado' : data.gateway.status === 'failed' ? 'No pudimos generar tu QR. Reintenta.' : 'Estamos preparando tu QR';
            pending.hidden = data.gateway.status !== 'PENDING'; button.hidden = ended;
            if (ended) {
                document.querySelectorAll<HTMLElement>('.payment-qr, .payment-download').forEach(el => { el.hidden = true; });
                document.getElementById('gateway-recovery')!.hidden = false;
                if (data.gateway.status === 'EXPIRED') document.querySelector('#gateway-recovery button')!.textContent = 'GENERAR NUEVO QR';
            } else if (data.gateway.qr !== gateway.qr) location.reload();
            if (data.gateway.status === 'failed') document.getElementById('gateway-recovery')!.hidden = false;
        },
    });
    button.addEventListener('click', () => void status.check());
    // The shared watcher pauses on pagehide and resumes when restored from browser history.
}
