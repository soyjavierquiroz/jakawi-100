import BenefitJourneyContext, { type BenefitJourney } from '@/components/benefit-journey-context';
import { Head, Link, router, usePage } from '@inertiajs/react';
import JourneyLayout from '@/layouts/journey-layout';

type ReturnIntent = { id: number; journey: 'EXPERIENCE' | 'BENEFIT' | 'UNLOCK' };
export default function Membresia({ price, durationMonths, membership, requestStatus, returnIntent, benefitJourney }: {
    benefitJourney?: BenefitJourney | null;
    price: number; durationDays: number; durationMonths: number;
    membership: { ends_at: string | null; confirmed_savings: string } | null;
    requestStatus: string | null; returnIntent: ReturnIntent | null;
}) {
    const { auth } = usePage().props;
    const label = returnIntent?.journey === 'EXPERIENCE' ? 'EXPERIENCIA' : returnIntent?.journey === 'BENEFIT' ? 'BENEFICIO' : 'DESBLOQUEO';
    return <JourneyLayout><Head title="Membresía JAKAWI" />
        <main className="mx-auto min-h-screen max-w-5xl px-4 pb-28 pt-12 text-foreground sm:px-8">
            {benefitJourney && <BenefitJourneyContext journey={benefitJourney} membership />}
            <p className="discovery-eyebrow text-brand">MEMBRESÍA JAKAWI</p>
            <h1 className="mt-4 max-w-3xl text-4xl font-extrabold tracking-tight sm:text-6xl">Vive más con JAKAWI</h1>
            <p className="mt-5 max-w-2xl text-lg text-muted-foreground">Accede a beneficios disponibles para miembros y a experiencias que requieren membresía. Algunos desbloqueos también pueden requerirla según su configuración.</p>
            <section className="mt-9 max-w-2xl rounded-[var(--radius-card)] border border-border bg-surface-elevated p-6 sm:p-8">
                <p className="discovery-eyebrow text-brand">MEMBRESÍA ANUAL</p>
                <p className="mt-3 text-5xl font-extrabold">Bs{price}</p>
                <p className="mt-2 font-semibold">{durationMonths} meses calendario desde la confirmación del pago</p>
                <ul className="mt-6 space-y-3 text-muted-foreground">
                    <li>✓ Beneficios disponibles para miembros</li>
                    <li>✓ Experiencias que requieren membresía</li>
                    <li>✓ Elegibilidad para desbloqueos cuando la configuración lo exija</li>
                    <li>✓ Tu cuenta gratuita y tus compras digitales se conservan siempre</li>
                </ul>
                {membership ? <div className="mt-8 rounded-2xl bg-brand-subtle p-4"><p className="font-extrabold">MEMBRESÍA ACTIVA</p><p className="mt-1 text-sm">Vigente hasta {membership.ends_at ? new Date(membership.ends_at).toLocaleDateString('es-BO') : 'el vencimiento definido por tus condiciones de pionero'}</p>{Number(membership.confirmed_savings) > 0 ? <p className="mt-2 text-sm">Ahorro realizado: Bs{membership.confirmed_savings}</p> : null}</div> : null}
                <div className="mt-7 grid gap-3 sm:flex sm:flex-wrap">
                    {membership ? <Link href="/mi-jakawi" className="discovery-primary-action funnel-primary-action">IR A MI JAKAWI</Link>
                        : <a href="/membresia/checkout" className="discovery-primary-action funnel-primary-action">ACTIVAR MI MEMBRESÍA</a>}
                    {membership && returnIntent ? <button type="button" onClick={() => router.post(`/membresia/volver/${returnIntent.id}`)} className="discovery-secondary-action">VOLVER A {label}</button> : null}
                </div>
            </section>
        </main>
    </JourneyLayout>;
}
