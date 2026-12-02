import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { Clock3, Download } from 'lucide-react';
import { digitalPurchaseClass } from './digital-purchase-style';

export type GatewayView = { method: string; available: boolean; status: string | null; payment_id: string | null; expires_at: string | null; qr: string | null; error: string | null; collection?: { bank?: string; holder?: string } };

export function GatewayPayment({ gateway: g, endpoint, product, amount }: { gateway: GatewayView; endpoint: string; product: string; amount: string }) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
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
    if (g.method !== 'cobrafacil') return g.available ? <button disabled={busy} onClick={() => act('cobrafacil')} className="mt-5 min-h-12 font-bold text-brand underline">PAGAR CON COBRAFÁCIL</button> : null;
    return <section className="mt-7 space-y-6" aria-live="polite">
        <div className="grid items-start gap-7 md:grid-cols-2">
            <div><p className="text-sm font-bold text-brand">PASO 1 — PAGA CON ESTE QR</p>
                {g.qr && g.status === 'PENDING' && !expired ? <><div className="mt-4 rounded-2xl border border-border bg-white p-4"><img src={g.qr} alt={`QR exclusivo de esta orden · ${amount}`} width="340" height="340" className="mx-auto h-auto w-full max-w-sm" /></div><p className="mt-3 text-xl font-extrabold">{amount}</p><p className="mt-2 text-sm font-semibold text-brand">Esperando tu pago</p><a download="jakawi-orden.png" href={g.qr} className="mt-4 flex min-h-12 items-center justify-center gap-2 rounded-xl border border-border font-bold"><Download size={18} />GUARDAR QR</a><p className="mt-2 text-sm text-muted-foreground">QR exclusivo de tu orden · CobraFácil · {g.collection?.bank ?? 'Banco Económico'}.</p>{g.collection?.holder && <p className="mt-2 text-sm text-muted-foreground">Destinatario: {g.collection.holder}</p>}<p className="mt-2 text-sm text-muted-foreground">Vigente hasta {new Date(g.expires_at!).toLocaleTimeString('es-BO', {timeZone:'America/La_Paz',hour:'2-digit',minute:'2-digit'})}.</p></> : <div className="mt-4 rounded-2xl border border-border p-5"><h3 className="font-bold">{failed ? 'No pudimos preparar tu QR' : expired ? 'El QR venció' : generating ? 'Estamos preparando tu QR' : g.status === 'CANCELLED' ? 'El QR fue cancelado' : 'Prepara tu pago'}</h3><p className="mt-2 text-sm text-muted-foreground">{generating ? 'Estamos comprobando la generación del QR. Conservamos tu orden para evitar un segundo cobro.' : failed ? 'Conservamos tu orden. Reintenta para comprobar el QR sin duplicar el cobro.' : 'Genera un QR exclusivo por el importe de tu orden.'}</p><button disabled={busy} onClick={() => act('generate')} className={digitalPurchaseClass + ' mt-4 sm:w-full'}>{busy ? 'Preparando…' : expired ? 'GENERAR NUEVO QR' : failed ? 'REINTENTAR QR' : 'GENERAR QR DE MI ORDEN'}</button></div>}
            </div>
            <div className="rounded-2xl bg-brand/5 p-5"><p className="text-sm font-bold text-brand">PASO 2 — ESTAMOS CONFIRMANDO TU PAGO</p><Clock3 className="mt-5 animate-pulse text-brand motion-reduce:animate-none" size={32} /><p className="mt-4 leading-relaxed">Cuando tu banco confirme el pago, continuaremos automáticamente.</p><p className="mt-3 text-sm text-muted-foreground">Puedes conservar el enlace de tu orden y volver cuando lo necesites.</p></div>
        </div>
        <div className="border-t border-border pt-5"><p className="text-sm font-bold text-brand">PASO 3 — ACCEDE A {product.toLocaleUpperCase('es')}</p><p className="mt-2 text-sm text-muted-foreground">Tu compra quedará disponible en Mi JAKAWI de la cuenta beneficiaria.</p></div>
        {g.error && <p role="status" className="text-sm">{g.error}</p>}
        {error && <p role="alert" className="text-sm">{error}</p>}
    </section>;
}
