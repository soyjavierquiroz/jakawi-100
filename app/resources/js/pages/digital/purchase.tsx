import { digitalMoney, type DigitalProductData } from '@/components/digital-card';
import { digitalPurchaseClass } from '@/components/digital-purchase-style';
import { JakawiImage } from '@/components/jakawi-image';
import { Head, Link, useForm } from '@inertiajs/react';

type Props = {
    product: DigitalProductData;
    authenticated: boolean;
    buyerName?: string | null;
    memberActive: boolean;
    canCollect: boolean;
    guestMode?: boolean;
    pendingOrderPrice?: string | null;
};

export default function DigitalPurchase({ product: p, authenticated, buyerName, memberActive, canCollect, guestMode = false, pendingOrderPrice = null }: Props) {
    const form = useForm({ name: '', email: '' });
    const choosing = !authenticated && !guestMode;
    const price = pendingOrderPrice ?? (memberActive && p.member_price !== null ? p.member_price : p.public_price);
    const saving = p.member_saving;
    const available = canCollect && !p.coming_soon && Number(p.public_price) > 0;
    const checkout = `/productos-digitales/${p.slug}/comprar`;
    const inputClass = 'min-h-13 w-full rounded-xl border border-border bg-background px-4 text-base outline-none focus:border-brand focus:ring-2 focus:ring-brand/15';

    return <>
        <Head title={`Tu orden · ${p.name}`}><meta name="robots" content="noindex,nofollow" /></Head>
        <main className="mx-auto max-w-2xl px-5 py-8 pb-24 font-discovery text-foreground sm:py-12">
            <Link href={`/productos-digitales/${p.slug}`} className="text-sm font-semibold text-brand underline underline-offset-4">Volver al producto</Link>
            <p className="mt-7 text-sm font-bold tracking-widest text-brand">{choosing ? 'TU COMPRA' : 'CONFIRMA TU COMPRA'}</p>
            <h1 className="mt-2 text-3xl font-extrabold tracking-tight sm:text-4xl">{choosing ? '¿YA ERES MIEMBRO JAKAWI?' : 'TU ORDEN'}</h1>
            {choosing && <p className="mt-3 text-base text-muted-foreground">Inicia sesión para aprovechar tu precio especial.</p>}

            <div className="mt-6 flex items-center gap-4 border-b border-border pb-5">
                {p.cover_url && <JakawiImage src={p.cover_url} alt={p.name} className="h-24 w-20 shrink-0 rounded-xl object-contain" loading="eager" />}
                <div className="min-w-0"><h2 className="text-xl font-bold break-words">{p.name}</h2><p className="mt-1 text-sm text-muted-foreground">Producto digital · Pago con QR</p></div>
            </div>
            <dl className="mt-5 space-y-3 text-base">
                <div className="flex justify-between gap-4"><dt>Precio regular</dt><dd>{digitalMoney(p.public_price, p.currency)}</dd></div>
                {p.member_price !== null && <div className="flex justify-between gap-4"><dt>{saving ? 'Precio especial de miembro' : 'Precio miembro'}</dt><dd className="font-bold">{digitalMoney(p.member_price, p.currency)}</dd></div>}
                {saving && <div className="flex justify-between gap-4 font-semibold text-brand"><dt>Ahorro con membresía</dt><dd>{digitalMoney(saving.amount, p.currency)} <span className="whitespace-nowrap">({saving.percent}%)</span></dd></div>}
            </dl>

            {choosing ? available ? <section aria-label="Elige cómo continuar" className="mt-7">
                <Link href="/login" className={digitalPurchaseClass + ' sm:w-full'}>INICIAR SESIÓN</Link>
                <p className="mt-3 text-center text-sm text-muted-foreground">Aplicaremos el precio miembro solo si tu membresía está activa.</p>
                <div className="mt-6 border-t border-border pt-5 text-center">
                    <Link href={checkout + '?invitado=1'} className="inline-flex min-h-13 w-full items-center justify-center rounded-2xl border border-border bg-background px-5 py-3 text-base font-bold transition-colors hover:bg-surface-muted focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-brand">COMPRAR COMO INVITADO</Link>
                    <p className="mt-3 text-base font-semibold">Precio regular · {digitalMoney(p.public_price, p.currency)}</p>
                    <p className="mt-1 text-sm text-muted-foreground">Continúa sin registrarte.</p>
                </div>
            </section> : <p role="status" className="mt-6 text-muted-foreground">La compra todavía no está disponible.</p> : <>
                <div className="mt-5 flex items-end justify-between gap-4 border-t border-border pt-5">
                    <p className="font-semibold">Total a pagar<span className="mt-1 block text-sm font-normal text-muted-foreground">{pendingOrderPrice ? 'Importe de tu pedido pendiente' : memberActive ? 'Membresía activa aplicada' : 'Precio regular'}</span></p>
                    <p className="text-3xl font-extrabold sm:text-4xl">{digitalMoney(price, p.currency)}</p>
                </div>
                {pendingOrderPrice && <p className="mt-3 text-sm text-muted-foreground">Tu pedido emitido conserva su importe. Si corresponde otro precio, podrás sustituirlo explícitamente antes de pagar.</p>}
                {available ? <form className="mt-6 space-y-4" onSubmit={e => { e.preventDefault(); form.post(checkout); }}>
                    {authenticated ? <p className="text-sm text-muted-foreground">Compras como <strong className="text-foreground">{buyerName ?? 'usuario JAKAWI'}</strong>. {memberActive ? 'Aplicamos tu membresía activa.' : 'Puedes continuar con el precio regular.'}</p> : <>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <label className="grid gap-2 text-sm font-semibold" htmlFor="buyer-name">Nombre<input id="buyer-name" autoComplete="name" maxLength={255} required value={form.data.name} onChange={e => form.setData('name', e.target.value)} className={inputClass} /></label>
                            <label className="grid gap-2 text-sm font-semibold" htmlFor="buyer-email">Correo electrónico<input id="buyer-email" autoComplete="email" type="email" maxLength={255} required value={form.data.email} onChange={e => form.setData('email', e.target.value)} className={inputClass} /></label>
                        </div>
                        <p className="text-sm text-muted-foreground">Conservaremos tu compra con este correo. Podrás completar tu cuenta después de pagar.</p>
                    </>}
                    <button disabled={form.processing} className={digitalPurchaseClass + ' sm:w-full'}>{form.processing ? 'Generando tu orden…' : 'GENERAR ORDEN DE PAGO'}</button>
                    <p className="text-center text-sm text-muted-foreground">Al confirmar, guardaremos tu orden y verás el QR para pagar.</p>
                    {!authenticated && <Link href={checkout} className="mx-auto block min-h-11 pt-2 text-center text-sm font-semibold text-brand underline underline-offset-4">Cambiar forma de compra</Link>}
                </form> : <p role="status" className="mt-6 text-muted-foreground">La compra todavía no está disponible.</p>}
            </>}
            {Object.values(form.errors).map((error, index) => <p key={index} role="alert" className="mt-3 text-destructive">{String(error)}</p>)}
        </main>
    </>;
}
