import { Head } from '@inertiajs/react';
import PioneerOffer, { type PioneerData } from '../components/pioneer-offer';
import { PublicFooter } from '@/components/public-footer';
export default function Pioneer({ offer }: { offer: PioneerData }) {
    return <><Head title="HAZTE JAKAWI PIONERO"><meta name="description" content={`15 meses de beneficios + un producto digital de regalo + ventajas exclusivas por Bs ${Number(offer.amount)}. Un solo pago anticipado.`} /></Head><PioneerOffer offer={offer} href="/membresia/checkout?oferta=pioneer" /><PublicFooter /></>;
}
