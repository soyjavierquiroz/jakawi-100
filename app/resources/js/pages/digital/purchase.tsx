import { digitalMoney, type DigitalProductData } from '@/components/digital-card';
import { digitalPurchaseClass } from '@/components/digital-purchase-style';
import { JakawiImage } from '@/components/jakawi-image';
import { Head, Link, useForm } from '@inertiajs/react';

export default function DigitalPurchase({ product: p, authenticated, buyerName, memberActive, canCollect, pendingOrderPrice = null }: {
    product: DigitalProductData; authenticated: boolean; buyerName?: string | null;
    memberActive: boolean; canCollect: boolean; pendingOrderPrice?: string | null;
}) {
    const form = useForm({ name: '', email: '' });
    const price = pendingOrderPrice ?? (memberActive && p.member_price ? p.member_price : p.public_price);
    const saving = Math.max(0, Number(p.public_price) - Number(p.member_price));
    const available = canCollect && !p.coming_soon && Number(p.public_price) > 0;
    const inputClass = 'min-h-13 w-full rounded-xl border border-border bg-background px-4 text-base outline-none focus:border-brand focus:ring-2 focus:ring-brand/15';
    return <>
        <Head title={`Comprar ${p.name}`}><meta name="robots" content="noindex,nofollow" /></Head>
        <main className="mx-auto max-w-2xl px-5 py-8 pb-20 font-discovery text-foreground sm:py-12">
            <Link href={`/productos-digitales/${p.slug}`} className="text-sm font-semibold text-brand underline underline-offset-4">Volver al producto</Link>
            <p className="mt-8 text-sm font-bold tracking-widest text-brand">TU COMPRA</p>
            <h1 className="mt-2 text-3xl font-extrabold tracking-tight sm:text-4xl">Tu próxima aplicación, a un paso</h1>
            <div className="mt-7 flex items-center gap-4 border-b border-border pb-6">
                {p.cover_url && <JakawiImage src={p.cover_url} alt={p.name} className="h-24 w-20 shrink-0 rounded-xl object-contain" loading="eager" />}
                <div className="min-w-0"><h2 className="text-xl font-bold break-words">{p.name}</h2><p className="mt-1 text-sm text-muted-foreground">Aplicación digital · Pago con QR</p></div>
            </div>
            <dl className="mt-5 space-y-2 text-sm">
                <div className="flex justify-between gap-4"><dt>Precio público</dt><dd>{digitalMoney(p.public_price, p.currency)}</dd></div>
                {p.member_price && <div className="flex justify-between gap-4"><dt>Con membresía activa</dt><dd className="font-bold">{digitalMoney(p.member_price, p.currency)}</dd></div>}
                {saving > 0 && p.member_price && <div className="flex justify-between gap-4 text-brand"><dt>Ahorro con membresía</dt><dd>{digitalMoney(String(saving), p.currency)}</dd></div>}
            </dl>
            <div className="mt-5 flex items-end justify-between gap-3 border-t border-border pt-5"><p className="font-semibold">Tu total <span className="mt-1 block text-sm font-normal text-muted-foreground">{pendingOrderPrice ? 'Precio de tu pedido pendiente' : memberActive ? 'Membresía activa aplicada' : 'Precio público'}</span></p><p className="text-3xl font-extrabold">{digitalMoney(price, p.currency)}</p></div>
            {available ? <form className="mt-7 space-y-4" onSubmit={e => { e.preventDefault(); form.post(`/productos-digitales/${p.slug}/comprar`); }}>
                {authenticated ? <p className="text-sm text-muted-foreground">Compras como <strong className="text-foreground">{buyerName ?? 'usuario JAKAWI'}</strong>. {memberActive ? 'Tu membresía activa se aplica automáticamente.' : 'Puedes continuar con el precio público.'}</p> : <>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <label className="grid gap-2 text-sm font-semibold" htmlFor="buyer-name">Nombre<input id="buyer-name" autoComplete="name" maxLength={255} required value={form.data.name} onChange={e => form.setData('name', e.target.value)} className={inputClass} /></label>
                        <label className="grid gap-2 text-sm font-semibold" htmlFor="buyer-email">Correo electrónico<input id="buyer-email" autoComplete="email" type="email" maxLength={255} required value={form.data.email} onChange={e => form.setData('email', e.target.value)} className={inputClass} /></label>
                    </div>
                    <p className="text-sm text-muted-foreground">Guardaremos tu compra con este correo. Completa tu cuenta después de pagar.</p>
                </>}
                <button disabled={form.processing} className={digitalPurchaseClass + ' sm:w-full'}>{form.processing ? 'Creando tu pedido…' : pendingOrderPrice ? `CONTINUAR PEDIDO · ${digitalMoney(price, p.currency)}` : `Continuar por ${digitalMoney(price, p.currency)}`}</button>
                {!authenticated && <p className="text-center text-sm text-muted-foreground">¿Ya eres miembro? <Link href="/login" preserveState className="font-bold text-brand underline underline-offset-4">Inicia sesión y paga {digitalMoney(p.member_price, p.currency)}</Link></p>}
                <p className="text-center text-sm text-muted-foreground">Verificaremos el pago para activar tu aplicación.</p>
            </form> : <p role="status" className="mt-6 text-muted-foreground">La compra todavía no está disponible.</p>}
            {Object.values(form.errors).map((error, index) => <p key={index} role="alert" className="mt-3 text-destructive">{String(error)}</p>)}
        </main>
    </>;
}
