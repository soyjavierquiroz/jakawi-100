import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { Check, CheckCircle2, Clock3, Copy, Download, ImagePlus, LockKeyhole } from 'lucide-react';
import { digitalMoney } from '@/components/digital-card';
import { digitalState } from '@/components/digital-state';
import { digitalPurchaseClass } from '@/components/digital-purchase-style';

type Guest = { name: string; email: string; recovery_url: string; email_sent: boolean; email_available: boolean; verification_pending: boolean; verified: boolean; account_exists: boolean | null; authenticated: boolean; matching_account: boolean };
type Props = {
    order: { reference: string; short_reference: string; product_name: string; product_slug: string; cover_url: string | null; public_price: string; status: string; amount: string; currency: string; expires_at: string | null; support_information: string | null; access_terms: string | null; member_at_purchase: boolean; collection: { bank: string; account: string; holder: string }; payments: { id: number; status: string; review_note: string | null }[]; delivery_type?: string; access: { id: number; status: string; delivery_status: string } | null; };
    beneficiary?: { email: string; payer: boolean; recovery_url: string | null } | null;
    canCollect: boolean; canReplace?: boolean; memberPrice?: string | null; guest?: Guest | null;
};
const secondary = 'inline-flex min-h-12 items-center justify-center gap-2 rounded-xl border border-border bg-background px-5 text-sm font-bold transition-colors hover:bg-surface-muted focus-visible:outline-2 focus-visible:outline-brand';
const input = 'min-h-12 w-full rounded-xl border border-border bg-background px-3 text-base focus:border-brand focus:outline-brand';

export default function Order({ order: o, canCollect, canReplace = false, memberPrice, guest = null, beneficiary = null }: Props) {
    const form = useForm({ receipt: null as File | null, reported_bank_reference: '', reported_paid_at: '' });
    const account = useForm({ password: '' });
    const action = useForm({ not_paid: true });
    const { flash } = usePage<{ flash: { success?: string; error?: string } }>().props;
    const [uploading, setUploading] = useState(false);
    const [copied, setCopied] = useState('');
    const [replacement, setReplacement] = useState(false);
    const file = useRef<HTMLInputElement>(null);
    const recovery = useRef<HTMLInputElement>(null);
    const base = `/mi-jakawi/productos-digitales/pedidos/${o.reference}`;
    const reviewing = o.payments.some(p => p.status === 'under_review');
    const payable = o.status === 'pending' && (!o.expires_at || new Date(o.expires_at).getTime() > Date.now());
    const canReport = o.status === 'pending' && !reviewing;
    const ready = o.access?.status === 'active' && o.access.delivery_status === 'ready';
    const rejected = o.payments[0]?.status === 'rejected';
    const StatusIcon = ready || o.status === 'confirmed' ? CheckCircle2 : Clock3;
    const status = ready ? 'Acceso disponible' : o.status === 'confirmed' ? 'Pago aprobado' : reviewing ? 'En revisión' : rejected && payable ? 'Requiere corrección' : payable ? 'Pendiente de pago' : digitalState(o.status);
    async function copy(value: string, kind: string) {
        try { await navigator.clipboard.writeText(value); setCopied(kind); } catch { if (kind === 'link') recovery.current?.select(); }
    }
    return <>
        <Head title={`${o.short_reference} · ${o.product_name}`}><meta name="robots" content="noindex,nofollow" /><meta name="referrer" content="no-referrer" /></Head>
        <main className="mx-auto max-w-4xl px-5 py-8 pb-24 font-discovery text-foreground sm:py-12">
            <Link className="text-sm font-semibold text-brand underline underline-offset-4" href={guest || beneficiary?.payer ? `/productos-digitales/${o.product_slug ?? ''}` : '/mi-jakawi/productos-digitales'}>{guest || beneficiary?.payer ? 'Seguir explorando' : 'Mis productos digitales'}</Link>
            <div className="mt-7 flex items-center gap-4">
                {o.cover_url && <img src={o.cover_url} alt={o.product_name} className="h-20 w-16 shrink-0 rounded-lg object-contain" />}
                <div className="min-w-0"><p className="text-sm font-bold text-brand">TU ORDEN</p><h1 className="mt-1 text-xl font-extrabold break-words sm:text-2xl">{o.product_name}</h1><button type="button" onClick={() => copy(o.short_reference, 'reference')} className="mt-2 inline-flex min-h-9 items-center gap-2 text-sm text-muted-foreground" aria-label="Copiar referencia del pedido">Pedido {o.short_reference} {copied === 'reference' ? <Check size={15} /> : <Copy size={15} />}</button></div>
            </div>
            {beneficiary && <p className="mt-5 text-sm text-muted-foreground">Cuenta beneficiaria: <strong className="break-all text-foreground">{beneficiary.email}</strong><span className="mt-1 block">Tu aplicación estará disponible en Mi JAKAWI de la cuenta indicada.</span></p>}
            <div className="mt-6 grid items-start gap-8 border-t border-border pt-6 md:grid-cols-[1.1fr_1fr] md:gap-12">
                <section aria-label="Pago de tu pedido">
                    <div className="flex items-end justify-between gap-4"><div><p className="text-sm text-muted-foreground">Total a pagar</p><p className="mt-1 text-4xl font-extrabold tracking-tight sm:text-5xl">{digitalMoney(o.amount, o.currency)}</p></div><p className="pb-1 text-sm font-semibold text-muted-foreground">{o.member_at_purchase ? 'Precio miembro' : 'Precio público'}</p></div>
                    {canReplace && <div className="mt-5 rounded-xl bg-brand/5 p-4 text-sm"><p>Tu pedido conserva {digitalMoney(o.amount, o.currency)}. Tu membresía permite una nueva compra por {digitalMoney(memberPrice ?? null, o.currency)}.</p>{replacement ? <><p className="mt-2">Confirma que aún no pagaste. Sustituiremos este pedido antes de mostrar el nuevo QR.</p><button disabled={action.processing} onClick={() => action.post(base + '/sustituir')} className="mt-3 min-h-11 font-bold text-brand underline">Aún no pagué · Crear pedido de miembro</button><button onClick={() => setReplacement(false)} className="ml-3 min-h-11 underline">Conservar pedido</button></> : <button onClick={() => setReplacement(true)} className="mt-2 min-h-11 font-bold text-brand underline">Usar mi precio de miembro antes de pagar</button>}</div>}
                    {payable && !reviewing && canCollect && <>
                        <h2 className="mt-7 text-lg font-bold">PAGA CON QR</h2>
                        <div className="mt-4 rounded-2xl border border-border/60 bg-white p-3 shadow-[0_8px_28px_-18px_rgba(0,0,0,0.3)]"><img src={base + '/qr'} alt={`QR bancario para pagar ${digitalMoney(o.amount, o.currency)}`} className="mx-auto max-h-96 w-full object-contain" /></div>
                        <p className="mt-4 font-bold break-words">{o.collection.holder}</p><p className="mt-1 text-sm text-muted-foreground">{o.collection.bank} · {o.collection.account}</p>
                        {o.expires_at && <p className="mt-2 text-sm text-muted-foreground">Pedido disponible hasta {new Date(o.expires_at).toLocaleString('es-BO', { timeZone: 'America/La_Paz' })}.</p>}
                        <a href={base + '/qr?download=1'} className={secondary + ' mt-5 w-full'}><Download size={18} /> GUARDAR QR</a>
                        <p className="mt-3 text-sm text-muted-foreground">En tu teléfono, guarda el QR y ábrelo desde tu aplicación bancaria.</p>
                    </>}
                    {canReport && !uploading && !rejected && <button type="button" className={digitalPurchaseClass + ' mt-5 sm:w-full sm:min-w-0'} onClick={() => { setUploading(true); setTimeout(() => file.current?.focus(), 0); }}>YA PAGUÉ</button>}
                    {payable && !reviewing && !canCollect && <p role="status" className="mt-6 text-sm">El QR ya no está disponible. Contacta con soporte antes de pagar.</p>}
                    {canReport && (uploading || rejected) && <form className="mt-6 space-y-4" onSubmit={e => { e.preventDefault(); form.post(base + '/comprobante', { forceFormData: true, preserveScroll: true }); }}>
                        <h2 className="text-lg font-bold">¿Ya realizaste el pago? Adjunta tu comprobante.</h2>
                        <label className="flex min-h-28 cursor-pointer flex-col items-center justify-center gap-2 rounded-2xl border-2 border-dashed border-brand/35 bg-brand/5 p-4 text-center text-sm font-semibold focus-within:outline-2 focus-within:outline-brand"><ImagePlus className="text-brand" size={25} /><span className="max-w-full break-all">{form.data.receipt?.name ?? 'Elegir de galería o archivos'}</span><span className="font-normal text-muted-foreground">Imagen o PDF · hasta 25 MB</span><input ref={file} required type="file" className="sr-only" accept="image/png,image/jpeg,application/pdf" onChange={e => form.setData('receipt', e.target.files?.[0] ?? null)} /></label>
                        <details className="text-sm"><summary className="min-h-10 cursor-pointer font-semibold">Añadir datos del pago (opcional)</summary><div className="mt-3 grid gap-4"><label className="grid gap-2">Referencia bancaria<input maxLength={150} value={form.data.reported_bank_reference} onChange={e => form.setData('reported_bank_reference', e.target.value)} className={input} /></label><label className="grid gap-2">Fecha y hora del pago (Bolivia)<input type="datetime-local" value={form.data.reported_paid_at} onChange={e => form.setData('reported_paid_at', e.target.value)} className={input + ' min-w-0'} /></label></div></details>
                        <button disabled={form.processing || !form.data.receipt} className={digitalPurchaseClass + ' sm:w-full sm:min-w-0'}>{form.processing ? 'Enviando…' : 'ENVIAR PARA REVISIÓN'}</button>
                        {form.progress && <p role="status" className="text-sm">Subiendo comprobante: {form.progress.percentage}%</p>}
                    </form>}
                </section>
                <div className="space-y-7">
                    <section role="status" className="border-b border-border pb-6"><div className="flex items-center gap-2"><StatusIcon size={21} className="shrink-0 text-brand" /><h2 className="text-lg font-bold">{status}</h2></div><p className="mt-3 text-sm leading-relaxed text-muted-foreground">{ready ? 'Tu aplicación está lista en Mis productos digitales.' : o.status === 'confirmed' && guest ? 'Verificamos el ingreso. Verifica tu correo y vincula tu cuenta para recibir el acceso.' : o.status === 'confirmed' && beneficiary?.payer ? 'El pago fue aprobado. La entrega se realiza exclusivamente en Mi JAKAWI de la cuenta indicada.' : o.status === 'confirmed' ? 'Estamos preparando tu acceso.' : reviewing ? 'Recibimos tu comprobante. Estamos verificando tu pago.' : rejected ? o.payments[0].review_note ?? 'Revisa tu comprobante y envía la corrección.' : payable ? 'Verificaremos el pago para activar tu aplicación.' : 'Si ya pagaste, contacta con soporte e indica la referencia antes de volver a pagar.'}</p>
                        {reviewing && <button onClick={() => router.reload({ only: ['order', 'canCollect', 'guest'] })} className="mt-3 min-h-11 text-sm font-bold text-brand underline">Actualizar estado</button>}
                        {ready && <a href={`/mi-jakawi/productos-digitales/accesos/${o.access!.id}/${o.delivery_type === 'hosted_app' ? 'app' : 'pdf'}`} className={digitalPurchaseClass + ' mt-5 sm:w-full sm:min-w-0'}>{o.delivery_type === 'hosted_app' ? 'ABRIR APLICACIÓN' : 'DESCARGAR MI PRODUCTO'}</a>}
                    </section>
                    {beneficiary?.payer && beneficiary.recovery_url && <section aria-label="Conserva tu pedido"><h2 className="font-bold">Tu orden está guardada</h2><p className="mt-2 text-sm text-muted-foreground">Puedes guardar este enlace privado para consultar el pago. No permite entrar a la cuenta beneficiaria.</p><a href={beneficiary.recovery_url} className={secondary + ' mt-3 w-full'}>Guardar enlace de mi pedido</a></section>}
                    {guest && <section aria-label="Conserva tu compra"><div className="flex items-center gap-2"><LockKeyhole size={20} className="text-brand" /><h2 className="font-bold">Tu compra está guardada</h2></div><p className="mt-3 text-sm text-muted-foreground">{guest.email_sent ? `Enviamos el enlace de tu compra a ${guest.email}.` : guest.email_available ? `Enviaremos el enlace de tu compra a ${guest.email}. Puedes continuar con el pago.` : 'El envío de correo no está disponible ahora. Guarda tu enlace privado para volver a este pedido.'}</p>
                        <details className="mt-2"><summary className="min-h-11 cursor-pointer text-sm font-semibold text-brand">Guardar pedido y regresar después</summary><p className="mt-2 text-sm text-muted-foreground">Enlace personal válido por 48 horas. No lo compartas.</p><input ref={recovery} aria-label="Enlace privado de recuperación" readOnly value={guest.recovery_url} className={input + ' mt-3 text-sm'} onFocus={e => e.target.select()} /><button onClick={() => copy(guest.recovery_url, 'link')} className={secondary + ' mt-3'}><Copy size={16} />{copied === 'link' ? 'Enlace copiado' : 'Copiar enlace privado'}</button></details>
                        {guest.verification_pending && !guest.verified ? <button disabled={action.processing} onClick={() => action.post(base + '/verificar', { preserveScroll: true })} className={secondary + ' mt-3 w-full'}>CONFIRMAR MI CORREO</button> : guest.verified ? <div className="mt-4"><p className="text-sm font-bold text-brand">Correo verificado</p>{guest.matching_account ? <button disabled={account.processing} onClick={() => account.post(base + '/cuenta')} className={secondary + ' mt-3 w-full'}>VINCULAR COMPRA A MI JAKAWI</button> : guest.account_exists || guest.authenticated ? <><p className="mt-2 text-sm text-muted-foreground">Inicia sesión con {guest.email} para vincular tu compra.</p>{guest.authenticated ? <button disabled={action.processing} onClick={() => action.post(base + '/cambiar-cuenta')} className={secondary + ' mt-3 w-full'}>CAMBIAR DE CUENTA Y CONTINUAR</button> : <a href={base + '/login'} className={secondary + ' mt-3 w-full'}>INICIAR SESIÓN Y CONTINUAR</a>}</> : <form className="mt-3 space-y-3" onSubmit={e => { e.preventDefault(); account.post(base + '/cuenta'); }}><label className="grid gap-2 text-sm font-semibold">Elige una contraseña para tu cuenta<input required type="password" autoComplete="new-password" minLength={8} value={account.data.password} onChange={e => account.setData('password', e.target.value)} className={input} /></label><button disabled={account.processing} className={secondary + ' w-full'}>COMPLETAR MI ACCESO</button></form>}</div> : <button disabled={action.processing} onClick={() => action.post(base + '/correo', { preserveScroll: true })} className="mt-2 min-h-11 text-sm font-bold text-brand underline">{guest.email_sent ? 'Reenviar enlace de verificación' : 'Enviar enlace de verificación'}</button>}
                        {!guest.authenticated && !guest.verified && <a href={base + '/login'} className="mt-2 block min-h-11 text-sm font-semibold text-brand underline">Ya tengo cuenta · Iniciar sesión</a>}
                    </section>}
                    <details className="text-sm text-muted-foreground"><summary className="min-h-11 cursor-pointer font-semibold">Condiciones y soporte</summary><p className="mt-3 whitespace-pre-wrap">{o.access_terms}</p><p className="mt-3 whitespace-pre-wrap">{o.support_information}</p><p className="mt-3">El QR es compartido por importe. El comprobante y la referencia bancaria permiten revisar tu pago.</p></details>
                </div>
            </div>
            {flash?.success && <p role="status" className="mt-5 text-sm font-semibold text-brand">{flash.success}</p>}
            {[...Object.values(form.errors), ...Object.values(account.errors), ...Object.values(action.errors), ...(flash?.error ? [flash.error] : [])].map((e, i) => <p role="alert" key={i} className="mt-3 text-sm text-destructive">{e}</p>)}
        </main>
    </>;
}
