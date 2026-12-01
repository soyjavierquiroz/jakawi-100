import { digitalMoney, type DigitalProductData } from '@/components/digital-card';
import { digitalPurchaseClass } from '@/components/digital-purchase-style';
import { JakawiImage } from '@/components/jakawi-image';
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
    const inputClass = 'min-h-13 w-full rounded-xl border border-border bg-background px-4 text-base outline-none focus:border-brand focus:ring-2 focus:ring-brand/15';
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
        <main className="mx-auto max-w-2xl px-5 py-8 pb-24 font-discovery text-foreground sm:py-12">
            <Link href={`/productos-digitales/${p.slug}`} className="text-sm font-semibold text-brand underline underline-offset-4">Volver al producto</Link>
            <p className="mt-7 text-sm font-bold tracking-widest text-brand">CONFIRMA TU COMPRA</p>
            <h1 className="mt-2 text-3xl font-extrabold tracking-tight sm:text-4xl">TU ORDEN</h1>
            <div className="mt-6 flex items-center gap-4 border-b border-border pb-5">
                {p.cover_url && <JakawiImage src={p.cover_url} alt={p.name} className="h-24 w-20 shrink-0 rounded-xl object-contain" loading="eager" />}
                <div className="min-w-0"><h2 className="text-xl font-bold break-words">{p.name}</h2><p className="mt-1 text-sm text-muted-foreground">Producto digital · Pago con QR</p></div>
            </div>
            <dl className="mt-5 space-y-3 text-base">
                <div className="flex justify-between gap-4"><dt>Precio regular</dt><dd>{digitalMoney(p.public_price, p.currency)}</dd></div>
                {p.member_price !== null && <div className="flex justify-between gap-4"><dt>{saving ? 'Precio especial de miembro' : 'Precio miembro'}</dt><dd className="font-bold">{digitalMoney(p.member_price, p.currency)}</dd></div>}
                {saving && <div className="flex justify-between gap-4 font-semibold text-brand"><dt>Ahorro con membresía</dt><dd>{digitalMoney(saving.amount, p.currency)} <span className="whitespace-nowrap">({saving.percent}%)</span></dd></div>}
            </dl>
            {confirming && <div className="mt-5 flex items-end justify-between gap-4 border-t border-border pt-5">
                <p className="font-semibold">Total a pagar<span className="mt-1 block text-sm font-normal text-muted-foreground">{pendingOrderPrice ? 'Importe de tu pedido pendiente' : member ? 'Precio miembro aplicado' : 'Precio regular'}</span></p>
                <p className="text-3xl font-extrabold sm:text-4xl">{digitalMoney(price, quote?.currency ?? p.currency)}</p>
            </div>}
            {pendingOrderPrice && <p className="mt-3 text-sm text-muted-foreground">Tu pedido emitido conserva su importe. Si corresponde otro precio, podrás sustituirlo explícitamente antes de pagar.</p>}
            {available ? <form className="mt-6 space-y-4" onSubmit={e => {
                e.preventDefault();
                if (!confirming) { void checkEmail(); return; }
                form.transform(data => authenticated ? {} : { ...data, email: data.email.trim() });
                form.post(checkout, { onError: errors => {
                    if (!authenticated && errors.name) setQuote({ memberActive: false, amount: p.public_price ?? '', currency: p.currency });
                } });
            }}>
                {authenticated ? <p className="text-sm text-muted-foreground">Compras como <strong className="text-foreground">{buyerName ?? 'usuario JAKAWI'}</strong><span className="mt-1 block break-all">{buyerEmail}</span></p> : <>
                    <label className="grid gap-2 text-sm font-semibold" htmlFor="buyer-email">{quote ? 'Correo de la cuenta indicada' : '¿Tienes membresía JAKAWI? Escribe el correo asociado a tu cuenta.'}
                        <input id="buyer-email" autoComplete="email" type="email" maxLength={255} required readOnly={quote !== null} value={form.data.email} onChange={e => form.setData('email', e.target.value)} className={inputClass} />
                    </label>
                    {quote && !quote.memberActive && <label className="grid gap-2 text-sm font-semibold" htmlFor="buyer-name">Nombre<input id="buyer-name" autoComplete="name" maxLength={255} required value={form.data.name} onChange={e => form.setData('name', e.target.value)} className={inputClass} /></label>}
                    {!quote && <p className="text-sm text-muted-foreground">Usaremos este correo para aplicar el precio correspondiente y guardar tu compra.</p>}
                    {quote && !quote.memberActive && <p className="text-sm text-muted-foreground">Puedes comprar con el precio público y completar tu cuenta después de pagar.</p>}
                </>}
                {confirming && <p className="text-sm text-muted-foreground">Tu aplicación estará disponible en Mi JAKAWI de la cuenta indicada.</p>}
                <button disabled={checking || form.processing} className={digitalPurchaseClass + ' sm:w-full'}>{checking ? 'Consultando precio…' : form.processing ? 'Generando tu orden…' : confirming ? 'GENERAR ORDEN DE PAGO' : 'CONTINUAR'}</button>
                {confirming && <p className="text-center text-sm text-muted-foreground">Al confirmar, guardaremos tu orden y verás el QR para pagar.</p>}
                {!authenticated && quote && <button type="button" onClick={() => { setQuote(null); form.clearErrors(); setError(''); }} className="mx-auto block min-h-11 text-sm font-semibold text-brand underline underline-offset-4">Cambiar correo</button>}
            </form> : <p role="status" className="mt-6 text-muted-foreground">La compra todavía no está disponible.</p>}
            {[...Object.values(form.errors), ...(error ? [error] : [])].map((message, index) => <p key={index} role="alert" className="mt-3 text-destructive">{String(message)}</p>)}
        </main>
    </>;
}
