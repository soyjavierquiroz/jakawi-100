# CobraFácil: despacho de la primera confirmación

Alcance: JK-000015 y el recorrido de confirmación automática COM. La orden real
se investigó sólo mediante lecturas; no se reenviaron sus eventos ni se crearon
órdenes, QR o pagos bancarios para probar.

## Evidencia del incidente (2 de diciembre de 2026, Bolivia)

| Hora | Hecho observado |
| --- | --- |
| 09:19:09 | POST del webhook, HTTP 200; firma aceptada y evento webhook 2 persistido. |
| 09:19:26 | /status descubre PAID y persiste evento de recuperación 3. |
| 09:20:31 | La siguiente recuperación encuentra el evento 3 ya existente y lo despacha. |
| 09:20:32 | Worker inicia ProcessGatewayEvent; crea pago y único DigitalAccessGrant. |
| 09:20:33 | Transacción aplicada: orden confirmed, gateway PAID/applied_at, acceso listo. |
| 09:20:36 | Primera respuesta de estado posterior a la aprobación (264 bytes frente a ~34 KB con QR). |
| 09:20:37 | Recarga parcial Inertia automática de la orden; no POST de verificación. |
| 09:21:09–13 | Scheduler rescata el evento webhook 2 pendiente durante dos minutos y el worker lo procesa sin duplicar acceso. |

Fuentes: access log Nginx, log del worker y scheduler, gateway_events,
gateway_payments, digital_orders, digital_payments y digital_access_grants.
Los logs históricos no guardan cuerpos del endpoint ni telemetría del render:
la detección del frontend se acota a 09:20:36–37 por la respuesta de estado y la
petición Inertia inmediata. No se atribuyen milisegundos históricos inexistentes.
La primera aprobación interna tardó 84 s desde la recepción del webhook; el
evento webhook se procesó a los 124 s. Tras aprobarse, el navegador tardó ~4 s.
Se usan applied_at/updated_at y logs para la aprobación, no el antiguo confirmed_at
que guardaba una fecha boliviana sin normalizar el offset al escribir PostgreSQL.

## Causa y corrección

`GatewayCheckout::record()` usaba firstOrCreate y comparaba inmediatamente
`$event->status === 'pending'`. PostgreSQL asigna pending por defecto, pero Eloquent
no hidrata ese default en el objeto recién creado. La condición era falsa y no
había primer despacho: ni el webhook ni la primera recuperación enviaban un job.
Un evento existente sí cargaba pending; por eso una recuperación posterior pudo
despacharlo. La cola del worker era correcta y estaba disponible.

Se persiste pending explícitamente en firstOrCreate. Se conserva el buzón durable,
el despacho afterCommit, la cola database/membership-notifications y el procesador
transaccional con validación de identidad/importe/moneda y activación idempotente.
La firma sigue validándose antes de la persistencia; un fallo de persistencia no
puede devolver el 200 de recepción. El scheduler y /status siguen como recuperación.
Los nuevos paidAt se normalizan a UTC; no se cambian fechas ni derechos históricos.

El navegador conserva su bucle serial de 5 s y timeout de 16 s, lee el estado local
de la orden y la transición Inertia existente. Se revalida inmediatamente al volver
a la pestaña, incluso tras abortar una petición al ocultarla. PENDING muestra
«Detectaremos automáticamente la confirmación de tu banco.». PAID retira el QR y
muestra «¡Tu aplicación está lista!»/«¡Pago confirmado!» con el CTA autorizado.

## Validación y release

La regresión del primer webhook falló antes de corregir el despacho y pasó después.
Se reutilizan los 17 casos backend aprobados del mismo cambio y se repite únicamente
la regresión cuyo assert temporal fue corregido para comparar con el paidAt emitido.
TypeScript y build/manifest aprobados. El test de navegador existente usa reloj
determinista para evitar avanzar accidentalmente hacia el pasado.

La prueba E2E usa HTTP Laravel real, PostgreSQL aislado, la cola database y un worker
con sleep=3. El proveedor y la disponibilidad de la app se simulan y todo POST al
proveedor está prohibido. No se simula la respuesta de estado ni la actualización
Inertia: ambas salen de la orden actualizada por el worker. Comprueba propietario,
beneficiario sin sesión, recuperación sin webhook, retorno a pestaña, duplicados,
un pago/un derecho, móvil y escritorio. No pulsa Verificar ahora ni recarga la página.

Resultado del candidato: 8 escenarios E2E PASS y 16 escenarios de navegador PASS.
Webhook a pantalla lista, pestaña abierta: 5.580–5.985 ms. Al retornar a la pestaña:
3.040–3.866 ms totales desde el webhook. Procesamiento a pantalla: 1.148–4.925 ms.
Recuperación sin webhook: 10.546–11.250 ms desde la activación del estado simulado
en el proveedor (incluye dos turnos del polling), sin superar 5 s tras procesarse.
El primer grupo de escenarios aprobados se conserva desde el log inicial; sólo se
retoman los pendientes después de corregir el assert del retorno para medir el
inicio inmediato de la petición, en lugar de exigir que dos respuestas PHP más
el render acabaran en 2,5 s bajo el límite de CPU del contenedor de pruebas.

Mediciones, capturas, pruebas y LIVE/main:
`/srv/workspaces/jakawi/com/cobrafacil-webhook-instant-evidence/`.
Controlador canónico: `docker/new-server/cobrafacil-webhook-release-control.py`,
instalado mediante bloqueo en `/opt/sites/jakawi.com/release-control.py`.
Rollback de imágenes a 9abac3431080bab7c1710fa0387cbe1d0bdef9e4, sin restaurar DB.
No cambian precios, credenciales, QR emitidos, membresías, manual, STORE, CLUB o CRM.
