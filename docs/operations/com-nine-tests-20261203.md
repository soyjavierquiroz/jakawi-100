# COM: nueve expectativas heredadas de 7437fc1

Se contrastaron los nueve fallos del JUnit de la release `7437fc1` con la
implementación y su historial. Los nueve corresponden a expectativas obsoletas;
no se encontró un defecto funcional que requiera cambiar código de aplicación.
Solo cambian cuatro archivos de pruebas y esta explicación. Laravel permanece
13.43.0; no cambian dependencias, frontend, esquemas ni condiciones comerciales.

| Prueba heredada | Causa comprobada | Expectativa y protección actuales |
| --- | --- | --- |
| CobraFacil: `public_guest_payment_waits_for_verified_account_and_never_assigns_another_account` | `d49562e` prepara el beneficiario tras pago, sin autenticar al pagador. Esperaba propietario nulo y cero derechos incluso después de cobrar. | Un propietario pendiente y un derecho para ese propietario; repetir el pago no duplica. El pagador y otra cuenta no descargan ni completan la cuenta; sin capacidad de sesión no consultan la orden. |
| DigitalCheckout: `verified_new_guest_chooses_real_password_and_paid_order_gets_access_only_after_identity` | `d49562e` incorporó `PaidAccount` y Fortify para compras ya pagadas. El flujo anterior `/cuenta` sigue siendo para órdenes aún sin propietario. | Tras confirmación se prepara una cuenta, sin sesión. Un único aviso de acceso; token inválido, correo ajeno y token reutilizado se rechazan. El enlace del correo permite elegir contraseña y después iniciar sesión para descargar. No se crea una segunda cuenta. |
| CobraFacil: `membership_get_requires_confirmation_before_generating_and_hides_manual_qr` | `d49562e` dejó GET sin creación; `13d84c5` actualizó el formulario y CTA. Esperaba creación en GET y texto anterior. | GET no crea orden ni QR. POST explícito estándar crea uno; recargar y repetir POST lo reutilizan. Se conserva el bloqueo del QR manual. |
| CobraFacil: `status_membership_checkout_waits_automatically_and_applies_payment_once` | Presentación premium `13d84c5`/`9a44857`: cambiaron textos de espera y éxito. La ruta sin referencia presenta la membresía activa; la referencia presenta esa compra. | Consulta de la orden por referencia, espera automática, recuperación del estado pagado y procesamiento repetido con una sola membresía; sin formulario manual ni nuevo QR después del pago. |
| UnifiedMembership: `guest_pays_without_account_then_gets_one_pending_owner_and_no_session` | El CTA anterior se sustituyó por «GENERAR MI QR DE PAGO»; no había llegado a ejecutar las comprobaciones posteriores. | Formulario estándar explícito y GET sin orden; se mantienen cuenta pendiente única, correo sin verificar, ausencia de sesión, 12 meses, activación única y correo de acceso único. |
| CobraFacil: `explicit_renewal_extends_one_standard_membership_exactly_once` | `MembershipOffer::canRenew`, introducido en `d49562e`, exige los últimos 30 días. Intentaba renovar inmediatamente; además usaba 365 días en lugar de 12 meses calendario. | Renovación anticipada rechazada sin orden adicional; dentro de plazo extiende la misma membresía 12 meses calendario y el evento repetido no vuelve a extenderla. |
| CobraFacil: `membership_paid_uses_snapshot_and_immediately_qualifies_for_member_price` | `d49562e` trasladó la oferta a AppSetting y a 12 meses. Cambiaba configuración antigua, luego simulaba un pago cuyo importe no correspondía a la orden. | Oferta real de prueba 125,50; cambiarla a 130 después de emitir la orden conserva importe y 12 meses aceptados. Pago exacto repetido activa una sola membresía y el precio de miembro. |
| DigitalCatalog: `internal_partner_has_no_location_and_catalog_is_global` | `64d2188` incorporó categorías digitales; esperaba una lista vacía. | Catálogo global sin ubicación del partner, con categorías digitales configuradas; conserva privacidad del archivo y exclusión de borradores. |
| DigitalCatalog: `digital_filter_and_direct_catalog_share_search_sort_pagination_and_ignore_physical_filters` | `64d2188` permite categorías digitales, incluidas categorías compartidas como `cafe`; esa categoría no debe ignorarse. | Renombrada a `...apply_digital_categories_globally`. Ambas entradas aplican categorías válidas, normalizan inválidas y conservan búsqueda, orden, paginación y alcance global pese a la ciudad seleccionada. |

Fuentes de reglas: `MembershipOffer`, `MembershipBankCheckout`, `PaidAccount`,
`DigitalGuestCheckout`, `DigitalOrderController`, `PublicController` y
`DiscoveryService`; además `UnifiedMembershipTest`, `PioneerLaunchOfferTest` y
`PlrCategoriesTest`. Las pruebas existentes de webhook firmado, importe/moneda,
reintentos, segundo pago, cuentas existentes y condiciones Pionero se conservan.

La validación usa PostgreSQL aislado, HTTP bancario simulado y correo local/falso.
No crea cuentas, compras ni derechos de prueba en LIVE. El JUnit base, comparación,
resultados finales, SHA, backup y rollback se registran en
`/srv/workspaces/jakawi/com-nine-regressions-20261203`.
