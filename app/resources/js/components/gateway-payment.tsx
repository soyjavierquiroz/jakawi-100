import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { Clock3, Download, ShieldCheck } from 'lucide-react';
import { digitalPurchaseClass } from './digital-purchase-style';

export type GatewayView = { method: string; available: boolean; status: string | null; payment_id: string | null; expires_at: string | null; qr: string | null; error: string | null; collection?: { bank?: string; holder?: string } };

export function GatewayPayment({ gateway: g, endpoint, product, amount }: { gateway: GatewayView; endpoint: string; product: string; amount: string }) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [message, setMessage] = useState('');
    const [clock, setClock] = useState(Date.now());
    const expired = g.status === 'EXPIRED' || (g.status === 'PENDING' && !!g.expires_at && new Date(g.expires_at).getTime() <= clock);
    const generating = g.status === 'uncertain' || g.status === 'creating';
    const failed = g.status === 'failed' || (!!g.error && !g.qr && g.status !== 'EXPIRED') || (!expired && !generating && !g.qr && g.status === 'PENDING');
    useEffect(() => {
        if (g.method !== 'cobrafacil') return;
        let stopped = false;
        const timer = window.setInterval(async () => {
            setClock(Date.now());
            if (document.hidden) return;
            try {
                const response = await fetch(endpoint, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' });
                if (!response.ok) return;
                const data = await response.json();
                if (!stopped && (data.paid || JSON.stringify(data.gateway) !== JSON.stringify(g))) router.reload({ only: ['order','gateway','validation','guest','beneficiary','canCollect'] });
            } catch { /* The durable server recovery continues while the browser is offline. */ }
        }, 6000);
        return () => { stopped = true; window.clearInterval(timer); };
    }, [endpoint, g]);
    const act = (action: string) => {
        if (busy) return;
        setBusy(true);
        setError('');
        router.post(endpoint, { action }, { preserveScroll: true, onError: errors => setError(Object.values(errors).join(' ')), onFinish: () => setBusy(false) });
    };
    async function checkPayment() {
        if (busy) return;
        setBusy(true); setError(''); setMessage('');
        try {
            // Reuse the same read-only check as automatic polling. Only the server confirms payment.
            const response = await fetch(endpoint, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' });
            if (!response.ok) throw new Error('No pudimos consultar el pago. Inténtalo nuevamente.');
            const data = await response.json();
            if (data.paid || JSON.stringify(data.gateway) !== JSON.stringify(g)) router.reload({ only: ['order', 'gateway', 'validation', 'guest', 'beneficiary', 'canCollect'] });
            else setMessage('Aún esperamos la confirmación del banco. Actualizaremos tu orden automáticamente.');
        } catch { setError('No pudimos consultar el pago. Inténtalo nuevamente.'); }
        finally { setBusy(false); }
    }
    if (g.method !== 'cobrafacil') return g.available ? <button disabled={busy} onClick={() => act('cobrafacil')} className="mt-5 min-h-12 font-bold text-brand underline">PAGAR CON COBRAFÁCIL</button> : null;
    return <section className="mt-4" aria-label="Pago con QR" aria-live="polite">
        <div className="grid items-start gap-5 md:grid-cols-[minmax(0,1fr)_minmax(0,0.9fr)] md:gap-8">
            <div>
                <div className="flex flex-wrap items-center justify-between gap-2"><h2 className="text-base font-bold">Paga con este QR</h2>{g.qr && g.status === 'PENDING' && !expired && <p className="text-xs font-semibold text-brand">Esperando tu pago</p>}</div>
                {g.qr && g.status === 'PENDING' && !expired ? <>
                    <div className="mx-auto mt-2 w-fit max-w-full rounded-2xl border border-border bg-white p-2 shadow-sm"><img src={g.qr} alt={`QR exclusivo de esta orden · ${amount}`} width="340" height="340" className="mx-auto h-auto w-full max-w-[200px] min-[360px]:max-w-[248px] sm:max-w-[280px]" /></div>
                    <div className="mt-3 grid grid-cols-2 gap-2">
                        <button type="button" disabled={busy} onClick={() => void checkPayment()} className={digitalPurchaseClass + ' sm:w-full sm:min-w-0'}>{busy ? 'CONSULTANDO…' : 'YA PAGUÉ'}</button>
                        <a download="jakawi-orden.png" href={g.qr} className="inline-flex min-h-14 items-center justify-center gap-2 rounded-2xl border border-border bg-surface px-3 text-sm font-bold shadow-sm transition-colors hover:bg-surface-muted focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-brand"><Download size={18} aria-hidden="true" />GUARDAR QR</a>
                    </div>
                    {message && <p role="status" className="mt-3 text-sm leading-relaxed text-muted-foreground">{message}</p>}
                </> : <div className="mt-2 rounded-2xl border border-border bg-surface p-4 sm:p-5">
                    <h3 className="font-bold">{failed ? 'No pudimos preparar tu QR' : expired ? 'El QR venció' : generating ? 'Estamos preparando tu QR' : g.status === 'CANCELLED' ? 'El QR fue cancelado' : 'Prepara tu pago'}</h3>
                    <p className="mt-2 text-sm text-muted-foreground">{generating ? 'Estamos comprobando la generación del QR. Conservamos tu orden para evitar un segundo cobro.' : failed ? 'Conservamos tu orden. Reintenta para comprobar el QR sin duplicar el cobro.' : 'Genera un QR exclusivo por el importe de tu orden.'}</p>
                    <button disabled={busy} onClick={() => act('generate')} className={digitalPurchaseClass + ' mt-4 sm:w-full sm:min-w-0'}>{busy ? 'Preparando…' : expired ? 'GENERAR NUEVO QR' : failed ? 'REINTENTAR QR' : 'GENERAR QR DE MI ORDEN'}</button>
                </div>}
            </div>
            <div className="rounded-2xl border border-border/60 bg-surface p-4 sm:p-5">
                <div className="flex items-center gap-2"><ShieldCheck size={20} className="shrink-0 text-brand" aria-hidden="true" /><h3 className="text-sm font-bold">Pago de tu orden · CobraFácil</h3></div>
                <p className="mt-3 text-sm text-muted-foreground">{g.collection?.bank ?? 'Banco Económico'}</p>
                {g.collection?.holder && <p className="mt-1 text-sm text-muted-foreground">Destinatario: {g.collection.holder}</p>}
                {g.expires_at && <p className="mt-1 text-sm text-muted-foreground">Vigente hasta {new Date(g.expires_at).toLocaleTimeString('es-BO', { timeZone: 'America/La_Paz', hour: '2-digit', minute: '2-digit' })}.</p>}
                <div className="mt-4 flex items-start gap-2 border-t border-border pt-4"><Clock3 size={18} className="mt-0.5 shrink-0 text-brand" aria-hidden="true" /><p className="text-sm leading-relaxed text-muted-foreground">La confirmación es automática. Al confirmar el banco, tendrás acceso a {product} en Mi JAKAWI de la cuenta beneficiaria.</p></div>
            </div>
        </div>
        {g.error && <p role="status" className="text-sm">{g.error}</p>}
        {error && <p role="alert" className="text-sm">{error}</p>}
    </section>;
}
