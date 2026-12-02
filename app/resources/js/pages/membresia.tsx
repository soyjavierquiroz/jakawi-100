import BenefitJourneyContext, { type BenefitJourney } from '@/components/benefit-journey-context';
import { Head, Link, router } from '@inertiajs/react';
import { PublicFooter } from '@/components/public-footer';

type ReturnIntent = { id: number; journey: 'EXPERIENCE' | 'BENEFIT' | 'UNLOCK' };
const includes = [
    ['01', 'Más para ti, por menos.', 'Precios de miembro en productos digitales seleccionados. Elige lo que te interesa y compara el precio público con el tuyo.'],
    ['02', 'Tu ciudad tiene más para darte.', 'Beneficios de partners para salir, compartir y disfrutar. Consulta los locales, horarios y condiciones de cada propuesta.'],
    ['03', 'Haz espacio para nuevos planes.', 'Accede a las experiencias que requieren membresía. Cada una conserva su precio, sus fechas y sus cupos.'],
];
const questions = [
    ['¿Qué estoy pagando?', 'Un solo pago por 12 meses calendario de membresía estándar desde la confirmación. El precio anual se muestra antes de generar tu orden.'],
    ['¿Necesito una cuenta antes de comprar?', 'No. Puedes comprar con tu nombre y correo. Si ya tienes JAKAWI, usa ese mismo correo. Tras el pago te enviamos el acceso a tu cuenta gratuita.'],
    ['¿Todo está incluido en el precio?', 'La membresía habilita beneficios y precios especiales. Los productos y experiencias pueden tener un coste adicional. Revisa siempre disponibilidad, cupos y condiciones; comprar la membresía no realiza reservas ni inscripciones.'],
    ['¿También puedo participar en retos?', 'Depende de cada convocatoria: algunos permiten participar con cuenta gratuita y otros requieren membresía para participar o recibir el premio. No se garantiza un premio ni disponibilidad permanente.'],
    ['¿Esta compra me convierte en Pionero?', 'No. Esta es la oferta anual estándar. Los miembros Pionero existentes conservan sus condiciones particulares y su vigencia vinculada al lanzamiento oficial.'],
];
export default function Membresia({ price, durationMonths, membership, returnIntent, benefitJourney }: {
    benefitJourney?: BenefitJourney | null; price: string | number; durationDays: number; durationMonths: number;
    membership: { ends_at: string | null; confirmed_savings: string } | null;
    requestStatus: string | null; returnIntent: ReturnIntent | null;
}) {
    const amount = new Intl.NumberFormat('es-BO', { maximumFractionDigits: 2 }).format(Number(price));
    const label = returnIntent?.journey === 'EXPERIENCE' ? 'EXPERIENCIA' : returnIntent?.journey === 'BENEFIT' ? 'BENEFICIO' : 'DESBLOQUEO';
    return <><Head title="Membresía anual JAKAWI CLUB"><meta name="description" content="Disfruta precios de miembro en productos digitales, beneficios de partners y nuevas experiencias. Un solo pago por 12 meses de JAKAWI CLUB." /></Head>
        <main className="membership-sales">
            {benefitJourney && <div className="ms-shell"><BenefitJourneyContext journey={benefitJourney} membership /></div>}
            <section className="ms-shell ms-hero">
                <div className="ms-intro"><p className="ms-eyebrow">MEMBRESÍA ANUAL JAKAWI CLUB</p><h1>Que tus próximos planes<br /><em>te den más.</em></h1><p className="ms-lead">Más motivos para salir. Más por descubrir. Precios especiales para eso que quieres aprender y disfrutar.</p><p className="ms-description">Hazte miembro y abre la puerta a los beneficios de JAKAWI, en tu ciudad y en tu mundo digital.</p><a className="ms-explore" href="#que-incluye">Descubre lo que puedes disfrutar ↓</a></div>
                <aside className="ms-offer" aria-label="Oferta anual"><div className="ms-card-top"><span>JAKAWI CLUB</span><span>ANUAL</span></div><p className="ms-card-title">Un año.<br />Más posibilidades.</p><div className="ms-price">Bs {amount}<span> / año</span></div><p className="ms-payment">Un solo pago. {durationMonths} meses de membresía.</p><ul className="ms-checks"><li>Precios de miembro en productos digitales</li><li>Beneficios de partners</li><li>Experiencias con acceso para miembros</li></ul>
                    {membership ? <div className="ms-member"><strong>Tu membresía está activa</strong><p>{membership.ends_at ? `Vigente hasta ${new Date(membership.ends_at).toLocaleDateString('es-BO')}` : 'Conservas tus condiciones Pionero; la vigencia final se calcula desde el lanzamiento oficial.'}</p><Link href="/mi-jakawi" className="ms-cta">IR A MI JAKAWI <span aria-hidden>↗</span></Link>{returnIntent && <button onClick={() => router.post(`/membresia/volver/${returnIntent.id}`)} className="ms-return">VOLVER A {label}</button>}</div> : <><a href="/membresia/checkout?oferta=standard" className="ms-cta">ACTIVAR MI MEMBRESÍA <span aria-hidden>↗</span></a><p className="ms-card-note">QR CobraFácil · Confirmación automática<br />Compra sin registro previo</p></>}
                </aside>
            </section>
            <section id="que-incluye" className="ms-value"><div className="ms-shell"><p className="ms-eyebrow">LO QUE TE ESPERA COMO MIEMBRO</p><h2>Es encontrar más formas<br />de disfrutar lo que te gusta.</h2><div className="ms-includes">{includes.map(([number, title, description]) => <article key={number}><span className="ms-number">{number}</span><h3>{title}</h3><p>{description}</p></article>)}</div><p className="ms-conditions">Tú eliges qué aprovechar. Cada beneficio y experiencia tiene sus propias condiciones, fechas y disponibilidad.</p></div></section>
            <section className="ms-shell ms-how"><div><p className="ms-eyebrow">EMPIEZA SIN COMPLICARTE</p><h2>Elige. Paga. Disfruta.</h2></div><ol><li><strong>Un solo JAKAWI.</strong><p>Tu cuenta gratuita sigue siendo tuya. La membresía suma posibilidades.</p></li><li><strong>Tu QR, tu orden.</strong><p>Paga con CobraFácil. La confirmación llega automáticamente.</p></li><li><strong>Todo en Mi JAKAWI.</strong><p>Consulta tu membresía y continúa con el beneficio o experiencia que elegiste.</p></li></ol></section>
            <section className="ms-shell ms-faq"><p className="ms-eyebrow">ANTES DE DAR EL PASO</p><h2>Lo que necesitas saber.</h2>{questions.map(([question, answer]) => <details key={question}><summary>{question}<span aria-hidden>+</span></summary><p>{answer}</p></details>)}</section>
            {!membership && <section className="ms-shell ms-closing"><p className="ms-eyebrow">TU PRÓXIMO PLAN EMPIEZA AQUÍ</p><h2>Dale más posibilidades a tu año.</h2><p>Bs {amount} / año · Un solo pago. {durationMonths} meses de membresía.</p><a href="/membresia/checkout?oferta=standard" className="ms-cta">ACTIVAR MI MEMBRESÍA <span aria-hidden>↗</span></a></section>}
        </main>
    <PublicFooter /></>;
}
