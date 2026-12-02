import { useForm } from '@inertiajs/react';
import AdminLayout from './layout';

export default function SiteSettings({ showDemoBanner, membershipOffer, pioneerOffer }: { showDemoBanner: boolean; membershipOffer: { amount: string }; pioneerOffer: { amount: string; enabled: boolean } }) {
    const form = useForm({ show_demo_banner: showDemoBanner, membership_amount: membershipOffer.amount, pioneer_amount: pioneerOffer.amount, pioneer_enabled: pioneerOffer.enabled });
    return <AdminLayout title="Configuración">
        <form className="max-w-xl rounded-[var(--radius-card)] border border-border bg-surface p-5" onSubmit={event => { event.preventDefault(); form.put('/admin/settings', { preserveScroll: true }); }}>
            <h2 className="mb-4 text-xl font-bold">Oferta JAKAWI PIONERO</h2>
            <label className="grid gap-2 font-semibold">Pago único Pionero (BOB)<input type="number" min="1" max="99999.99" step="0.01" required value={form.data.pioneer_amount} onChange={event => form.setData('pioneer_amount', event.target.value)} className="min-h-12 rounded-xl border border-border bg-background px-4" /></label>
            {form.errors.pioneer_amount && <p role="alert" className="text-destructive">{form.errors.pioneer_amount}</p>}
            <label className="my-4 flex min-h-11 items-center justify-between gap-4 font-semibold">Abrir oferta Pionero<input type="checkbox" role="switch" checked={form.data.pioneer_enabled} onChange={event => form.setData('pioneer_enabled', event.target.checked)} className="size-6 accent-brand" /></label>
            {form.errors.pioneer_enabled && <p role="alert" className="text-destructive">{form.errors.pioneer_enabled}</p>}
            <p className="mb-6 text-sm text-muted-foreground">15 meses desde el lanzamiento oficial. 1 regalo digital, insignia permanente, 30% directo y hasta 50% Partners sujetos a habilitación oficial. Cerrar detiene nuevas órdenes; las emitidas y los derechos adquiridos se conservan.</p>
            <h2 className="mb-4 text-xl font-bold">Membresía estándar JAKAWI</h2>
            <label className="grid gap-2 font-semibold">Precio anual (BOB)<input type="number" min="1" max="99999.99" step="0.01" required value={form.data.membership_amount} onChange={event => form.setData('membership_amount', event.target.value)} className="min-h-12 rounded-xl border border-border bg-background px-4" /></label>
            <p className="my-3 text-sm text-muted-foreground">12 meses calendario. El nuevo precio se aplica a nuevas órdenes; las compras y membresías anteriores conservan sus condiciones.</p>
            {form.errors.membership_amount && <p role="alert" className="text-destructive">{form.errors.membership_amount}</p>}
            <label className="flex min-h-11 cursor-pointer items-center justify-between gap-5 font-semibold">
                Mostrar franja superior de DEMO
                <input type="checkbox" role="switch" checked={form.data.show_demo_banner} onChange={event => form.setData('show_demo_banner', event.target.checked)} className="size-6 shrink-0 accent-brand focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-brand" />
            </label>
            <p className="mt-3 text-sm text-muted-foreground">Controla la franja informativa en todo el sitio. El modo DEMO, las restricciones comerciales y la política de publicación se mantienen.</p>
            {form.errors.show_demo_banner && <p role="alert" className="mt-3 text-sm text-destructive">{form.errors.show_demo_banner}</p>}
            <button disabled={form.processing} className="mt-5 min-h-11 rounded-[var(--radius-control)] bg-brand px-5 font-semibold text-brand-foreground focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-brand disabled:opacity-50">Guardar ajustes</button>
            {form.recentlySuccessful && <p role="status" className="admin-notice admin-status-success mt-3 text-sm">Ajustes guardados.</p>}
        </form>
    </AdminLayout>;
}
