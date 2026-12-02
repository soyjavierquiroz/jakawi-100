import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { Clock3, Download, ShieldCheck } from 'lucide-react';
import { digitalPurchaseClass } from './digital-purchase-style';

import { watchGatewayStatus, gatewayConnectionError, gatewayRetryMessage, type GatewayView } from '@/lib/gateway-status';
export type { GatewayView } from '@/lib/gateway-status';

export function GatewayPayment({ gateway, endpoint, product, amount }: { gateway: GatewayView; endpoint: string; product: string; amount: string }) {
    const [g, setGateway] = useState(gateway);
    const [checking, setChecking] = useState(false);
    const [acting, setActing] = useState(false);
    const [error, setError] = useState('');
    const [watchVersion, restartWatcher] = useState(0);
    const [clock, setClock] = useState(Date.now());
    const watcher = useRef<ReturnType<typeof watchGatewayStatus> | null>(null);
    const cancelAction = useRef<(() => void) | null>(null);
    const busy = checking || acting;
    const expired = g.status === 'EXPIRED' || (g.status === 'PENDING' && !!g.expires_at && new Date(g.expires_at).getTime() <= clock);
    const generating = g.status === 'uncertain' || g.status === 'creating';
    const failed = g.status === 'failed' || (!expired && !generating && !g.qr && g.status === 'PENDING');
    useEffect(() => {
        setGateway(gateway); setChecking(false); setClock(Date.now());
        if (gateway.method !== 'cobrafacil') return;
        const status = watchGatewayStatus({ endpoint, initial: gateway, onChecking: setChecking, onError: setError,
            onResult: data => {
                setGateway(data.gateway); setClock(Date.now());
                if (data.paid || data.gateway.method !== gateway.method) router.reload({ only: ['order', 'gateway', 'validation', 'guest', 'beneficiary', 'canCollect'] });
            },
        });
        watcher.current = status;
        return () => { status.stop(); watcher.current = null; };
    }, [endpoint, gateway, watchVersion]);
    useEffect(() => () => cancelAction.current?.(), []);
    const act = (action: string) => {
        if (busy) return;
        watcher.current?.stop();
        setActing(true); setError('');
        const deadline = window.setTimeout(() => { cancelAction.current?.(); setActing(false); setError(gatewayConnectionError); }, 25000);
        router.post(endpoint, { action }, { preserveScroll: true,
            onCancelToken: token => { cancelAction.current = () => { window.clearTimeout(deadline); token.cancel(); }; },
            onError: errors => setError(Object.values(errors).join(' ')),
            onFinish: () => { window.clearTimeout(deadline); cancelAction.current = null; setActing(false); restartWatcher(v => v + 1); },
        });
    };
    if (g.method !== 'cobrafacil') return g.available ? <button disabled={busy} onClick={() => act('cobrafacil')} className="mt-5 min-h-12 font-bold text-brand underline">PAGAR CON COBRAFÁCIL</button> : null;
    return <section className="mt-4" aria-label="Pago con QR" aria-live="polite">
        <div className="grid items-start gap-5 md:grid-cols-[minmax(0,1fr)_minmax(0,0.9fr)] md:gap-8">
            <div>
                <div className="flex flex-wrap items-center justify-between gap-2"><h2 className="text-base font-bold">{g.status === 'PENDING' && !expired ? 'Esperando tu pago' : g.status === 'PAID' ? '¡Pago confirmado!' : 'Pago de tu orden'}</h2></div>
                {g.qr && g.status === 'PENDING' && !expired ? <>
                    <p className="mt-1 text-sm text-muted-foreground">Detectaremos automáticamente la confirmación de tu banco.</p>
                    <div className="mx-auto mt-2 w-fit max-w-full rounded-2xl border border-border bg-white p-2 shadow-sm"><img src={g.qr} alt={`QR exclusivo de esta orden · ${amount}`} width="340" height="340" className="mx-auto h-auto w-full max-w-[200px] min-[360px]:max-w-[248px] sm:max-w-[280px]" /></div>
                    <div className="mt-3 flex flex-wrap items-center justify-center gap-x-5 gap-y-2">
                        <a download="jakawi-orden.png" href={g.qr} className="inline-flex min-h-12 items-center justify-center gap-2 rounded-xl border border-border bg-surface px-4 text-sm font-bold shadow-sm transition-colors hover:bg-surface-muted focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-brand"><Download size={18} aria-hidden="true" />GUARDAR QR</a>
                        <button type="button" disabled={busy} onClick={() => void watcher.current?.check()} className="min-h-11 px-2 text-sm text-muted-foreground underline underline-offset-4 focus-visible:outline-2 focus-visible:outline-brand disabled:opacity-60">{checking ? 'Verificando…' : 'Verificar ahora'}</button>
                    </div>
                </> : <div className="mt-2 rounded-2xl border border-border bg-surface p-4 sm:p-5">
                    <h3 className="font-bold">{g.status === 'PAID' ? '¡Pago confirmado!' : failed ? 'No pudimos preparar tu QR' : expired ? 'El QR venció' : generating ? 'Estamos preparando tu QR' : g.status === 'CANCELLED' ? 'Este cobro fue cancelado' : 'Prepara tu pago'}</h3>
                    <p className="mt-2 text-sm text-muted-foreground">{g.status === 'PAID' ? 'Estamos preparando tu acceso automáticamente.' : generating ? 'Estamos comprobando la generación del QR. Conservamos tu orden para evitar un segundo cobro.' : failed ? 'Conservamos tu orden. Reintenta para comprobar el QR sin duplicar el cobro.' : 'Genera un QR exclusivo por el importe de tu orden.'}</p>
                    {g.status !== 'PAID' && <button disabled={busy} onClick={() => act('generate')} className={digitalPurchaseClass + ' mt-4 sm:w-full sm:min-w-0'}>{busy ? 'Preparando…' : expired ? 'GENERAR NUEVO QR' : failed ? 'REINTENTAR QR' : 'GENERAR QR DE MI ORDEN'}</button>}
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
        {(error || g.error) && <div role="alert" className="mt-3 text-sm"><p>{error || gatewayConnectionError}</p><p className="mt-1 text-muted-foreground">{gatewayRetryMessage}</p></div>}
    </section>;
}
