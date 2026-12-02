import { JakawiImage } from '@/components/jakawi-image';

/** Keep the product and its confirmed amount together, including on small phones. */
export function DigitalCheckoutSummary({ name, cover, amount, label, note }: {
    name: string;
    cover?: string | null;
    amount: string;
    label: string;
    note?: string;
}) {
    return <section aria-label="Resumen de tu compra" data-testid="checkout-summary" className="flex items-center gap-3 rounded-2xl border border-border/70 bg-surface p-3 shadow-sm sm:gap-5 sm:p-5">
        {cover && <div className="h-18 w-12 shrink-0 overflow-hidden rounded-lg sm:h-24 sm:w-16 sm:rounded-xl"><JakawiImage src={cover} alt={name} loading="eager" className="h-full w-full object-contain" /></div>}
        <h2 className="min-w-0 flex-1 text-base leading-snug font-bold break-words sm:text-xl">{name}</h2>
        <div className="max-w-[44%] shrink-0 text-right">
            <p className="text-sm font-medium text-muted-foreground">{label}</p>
            <p data-testid="checkout-total" className="mt-1 text-2xl leading-tight font-extrabold tracking-tight break-words sm:text-3xl">{amount}</p>
            {note && <p className="mt-1 text-xs leading-snug text-brand sm:text-sm">{note}</p>}
        </div>
    </section>;
}
