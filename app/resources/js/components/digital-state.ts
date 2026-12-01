export const digitalState = (state: string) =>
    ({
        pending: 'Pendiente',
        confirmed: 'Confirmado',
        expired: 'Vencido',
        refunded: 'Reembolsado',
        under_review: 'Pendiente de verificación',
        rejected: 'Rechazado',
        active: 'Habilitado',
        revoked: 'Revocado',
        suspended: 'Acceso temporalmente restringido',
        ready: 'PDF disponible',
        failed: 'Entrega pendiente de corrección',
    })[state] ?? state;
