import { digitalMoney, type DigitalProductData } from '@/components/digital-card';
import { digitalPurchaseClass } from '@/components/digital-purchase-style';
import { DigitalCheckoutSummary } from '@/components/digital-checkout-summary';
import { Head, Link, useForm } from '@inertiajs/react';
import { useState } from 'react';

type Quote = { memberActive: boolean; amount: string; currency: string };
type Props = {
    product: DigitalProductData;
    authenticated: boolean;
    buyerName?: string | null;
    buyerEmail?: string | null;
    memberActive: boolean;
    canCollect: boolean;
    pendingOrderPrice?: string | null;
};

export default function DigitalPurchase({ product: p, authenticated, buyerName, buyerEmail, memberActive, canCollect, pendingOrderPrice = null }: Props) {
    const form = useForm({ name: '', email: '' });
    const [quote, setQuote] = useState<Quote | null>(null);
    const [checking, setChecking] = useState(false);
    const [error, setError] = useState('');
    const confirming = authenticated || quote !== null;
    const member = authenticated ? memberActive : quote?.memberActive ?? false;
    const price = pendingOrderPrice ?? quote?.amount ?? (member && p.member_price !== null ? p.member_price : p.public_price);
    const saving = p.member_saving;
    const available = canCollect && !p.coming_soon && Number(p.public_price) > 0;
    const checkout = `/productos-digitales/${p.slug}/comprar`;
    const inputClass = 'min-h-12 w-full rounded-xl border border-border bg-background px-4 text-base outline-none focus:border-brand focus:ring-2 focus:ring-brand/15';
    async function checkEmail() {
        if (checking) return;
        setChecking(true); setError(''); form.clearErrors();
        try {
            const xsrf = document.cookie.split('; ').find(cookie => cookie.startsWith('XSRF-TOKEN='))?.slice('XSRF-TOKEN='.length);
            const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content;
            const response = await fetch(`/productos-digitales/${p.slug}/cotizar`, {
                method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...(xsrf ? { 'X-XSRF-TOKEN': decodeURIComponent(xsrf) } : csrf ? { 'X-CSRF-TOKEN': csrf } : {}) },
                body: JSON.stringify({ email: form.data.email.trim() }),
            });
            if (!response.ok) throw new Error(response.status === 429 ? 'Espera un momento antes de volver a consultar.' : 'Revisa el correo e inténtalo de nuevo.');
            setQuote(await response.json() as Quote);
        } catch (reason) { setError(reason instanceof Error ? reason.message : 'No pudimos consultar el precio. Inténtalo de nuevo.'); }
        finally { setChecking(false); }
    }

    return <>
        <Head title={`Tu orden · ${p.name}`}><meta name="robots" content="noindex,nofollow" /></Head>
        <main className="mx-auto max-w-2xl px-4 pt-3 pb-12 font-discovery text-foreground sm:px-6 sm:pt-6">
            <Link href={`/productos-digitales/${p.slug}`} className="inline-flex min-h-11 items-center text-sm font-semibold text-brand underline underline-offset-4 focus-visible:outline-2 focus-visible:outline-brand">Volver al producto</Link>
            <h1 className="mt-1 text-2xl font-extrabold tracking-tight sm:text-3xl">TU ORDEN</h1>
            <div className="mt-4"><DigitalCheckoutSummary name={p.name} cover={p.cover_url} amount={digitalMoney(price, quote?.currency ?? p.currency)} label={confirming ? 'Total a pagar' : 'Precio regular'} note={pendingOrderPrice ? 'Importe de tu pedido' : member ? 'Precio miembro aplicado' : undefined} /></div>
            {available ? <form className="mt-4 space-y-3" onSubmit={e => {
                e.preventDefault();
                if (!confirming) { void checkEmail(); return; }
                form.transform(data => authenticated ? {} : { ...data, email: data.email.trim() });
                form.post(checkout, { onError: errors => {
                    if (!authenticated && errors.name) setQuote({ memberActive: false, amount: p.public_price ?? '', currency: p.currency });
                } });
            }}>
                {authenticated ? <p className="text-sm text-muted-foreground">Compras como <strong className="text-foreground">{buyerName ?? 'usuario JAKAWI'}</strong><span className="block break-all">{buyerEmail}</span></p> : <>
                    {quote ? <p className="text-sm text-muted-foreground">Correo de la cuenta indicada<strong className="block break-all font-semibold text-foreground">{form.data.email}</strong></p> : <label className="grid gap-1.5 text-sm font-semibold" htmlFor="buyer-email">Correo electrónico
                        <input id="buyer-email" autoComplete="email" type="email" maxLength={255} required value={form.data.email} onChange={e => form.setData('email', e.target.value)} className={inputClass} />
                    </label>}
                    {quote && !quote.memberActive && <label className="grid gap-1.5 text-sm font-semibold" htmlFor="buyer-name">Nombre<input id="buyer-name" autoComplete="name" maxLength={255} required value={form.data.name} onChange={e => form.setData('name', e.target.value)} className={inputClass} /></label>}
                </>}
                <button disabled={checking || form.processing} className={digitalPurchaseClass + ' sm:w-full'}>{checking ? 'Consultando precio…' : form.processing ? 'Generando tu orden…' : confirming ? 'GENERAR ORDEN DE PAGO' : 'CONTINUAR'}</button>
                <p className="text-sm leading-relaxed text-muted-foreground">{confirming ? 'Al confirmar, guardaremos tu orden y verás el QR para pagar. Tu aplicación estará en Mi JAKAWI de la cuenta indicada.' : '¿Tienes membresía? Usa el correo de tu cuenta para aplicar tu precio. También puedes comprar sin membresía.'}</p>
                {!authenticated && quote && <button type="button" onClick={() => { setQuote(null); form.clearErrors(); setError(''); }} className="mx-auto block min-h-11 text-sm font-semibold text-brand underline underline-offset-4">Cambiar correo</button>}
            </form> : <p role="status" className="mt-6 text-muted-foreground">La compra todavía no está disponible.</p>}
            {[...Object.values(form.errors), ...(error ? [error] : [])].map((message, index) => <p key={index} role="alert" className="mt-3 text-destructive">{String(message)}</p>)}
            {pendingOrderPrice && <p className="mt-4 text-sm text-muted-foreground">Tu pedido emitido conserva su importe. Si corresponde otro precio, podrás sustituirlo explícitamente antes de pagar.</p>}
            {p.member_price !== null && <details className="mt-4 border-t border-border pt-2 text-sm">
                <summary className="flex min-h-11 cursor-pointer items-center font-semibold text-brand">Precios y membresía</summary>
                <dl className="mt-2 space-y-2 text-muted-foreground">
                    <div className="flex justify-between gap-4"><dt>Precio regular</dt><dd>{digitalMoney(p.public_price, p.currency)}</dd></div>
                    <div className="flex justify-between gap-4"><dt>{saving ? 'Precio especial de miembro' : 'Precio miembro'}</dt><dd className="font-bold">{digitalMoney(p.member_price, p.currency)}</dd></div>
                    {saving && <div className="flex justify-between gap-4 font-semibold text-brand"><dt>Ahorro con membresía</dt><dd>{digitalMoney(saving.amount, p.currency)} <span className="whitespace-nowrap">({saving.percent}%)</span></dd></div>}
                </dl>
            </details>}
        </main>
    </>;
}
