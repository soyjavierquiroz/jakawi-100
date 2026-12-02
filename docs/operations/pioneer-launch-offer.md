# Oferta JAKAWI Pionero

COM conserva precio, cuentas, órdenes, CobraFácil, membresías y derechos. CLUB
publica la landing y entrega la atribución existente a COM. La oferta se administra
en `/admin/settings`: pago único y control de apertura independiente del estándar.
No usa el antiguo PRELAUNCH. Sin fecha oficial inventada; al llegar una fecha de
lanzamiento configurada se detienen nuevas órdenes Pionero.

- Landing COM: `/membresia`. Estándar explícito: `?oferta=standard`.
- Checkout: `/membresia/checkout?oferta=pioneer`. El formulario fija el producto;
  cada orden conserva precio y condiciones aun si la oferta se cierra después.
- API Pionero: `/api/membresia/oferta/pionero`. API estándar existente sin cambios.
- Tras pago confirmado, el servicio existente crea/reutiliza la cuenta gratuita,
  activa una membresía de tipo `pioneer`, registra `pioneer_entitlements` y reutiliza
  el regalo `welcome`. El bloqueo del usuario, la transacción de pago y los índices
  únicos impiden duplicados. No se elige producto durante el pago.
- La vigencia efectiva usa la política existente: lanzamiento + 15 meses calendario.
  La insignia se consulta independientemente de la membresía activa y no caduca.
- Regalo: `/mi-jakawi/regalo-pionero` conduce al catálogo de regalos o a la biblioteca
  si ya se canjeó. El enlace SES existente, Fortify y `PaidAccount` devuelven aquí.
  Se conserva el derecho pendiente después del vencimiento de la membresía Pionero.
- `pioneer:prepare-offer --open` agrega reconocimiento a los históricos, reutiliza
  su regalo único sin cambiar membresías y abre nuevas ventas. Es idempotente.
  Inventario observado al preparar esta entrega: **112 productos elegibles**.
- Las condiciones aceptadas registran 30% directo y hasta 50% Partners, con estado
  `pending_official_enablement`; Partners requiere postulación, aprobación y negocios
  pagados/activados. No se crean reglas, asientos ni saldos. CLUB mantiene atribución.

## Release y recuperación

`scripts/release-pioneer-offer.py` opera únicamente COM. Exige fuente confirmada,
pruebas focalizadas, manifest y revisión visual aprobados. Construye app/web sobre
las imágenes LIVE exactas, respalda DB y las imágenes previas, ejecuta la migración
aditiva, recrea app/web/worker/scheduler, habilita la oferta y verifica antes del
push de `main`. Evidencia privada: `/srv/workspaces/jakawi/com/pioneer-launch-evidence`.

Rollback: desde este worktree ejecutar `python3 scripts/release-pioneer-offer.py rollback`.
Restaura las imágenes exactas y Compose anteriores; conserva esquema y todos los
pagos, regalos y derechos. Nunca restaurar DB para deshacer compras posteriores.
Si ya existen órdenes Pionero nuevas, cerrar nuevas ventas antes del rollback y
conservar los eventos de pago pendientes hasta reponer el procesador compatible.
CLUB tiene su controlador y rollback independientes.

Validación bancaria exclusivamente simulada, sin cobros reales ni órdenes QA LIVE.
