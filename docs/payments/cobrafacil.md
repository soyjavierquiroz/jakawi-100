# CobraFácil en COM

El cliente `App\Payments\CobraFacil` y `GatewayCheckout` sirven a los pedidos
`DigitalOrder` y `MembershipBankPayment`. `gateway_payments` conserva los intentos
remotos, no sustituye los pedidos comerciales. `gateway_events` es un buzón durable
cifrado con la APP_KEY existente; QR cifrado en PostgreSQL, sin copias en MinIO.

## Concepto legible de los QR nuevos

El mismo `GatewayCheckout::generate` envía `description` al crear cada QR:

- Digital: `GLUTEOS PERFECTOS - JAVIER Q - JK-000007`.
- Membresía: `MEMBRESIA JAKAWI - JAVIER Q - JKM-000025`.

La referencia visible usa el ID del pedido, con seis cifras como mínimo. Se
reutiliza `DigitalGuestCheckout::shortReference` para productos. Los UUID de
`orderId` y los `paymentId` completos permanecen en backend; `description` no
interviene en conciliación ni sustituye la referencia bancaria.

El nombre digital procede de `buyer_name`, la copia inmutable del beneficiario
al comprar, incluso por correo y sin sesión. Si un pedido histórico carece de
esa copia, se usa su beneficiario vinculado. En membresías procede de `user.name`.
COM guarda un solo nombre completo: se toma su primera palabra y la inicial de
la siguiente cuando existe; sin apellido se conserva sólo el primer nombre.
No se deducen nombres del correo ni se consultan teléfono o identidad. Si el
nombre no contiene letras utilizables se emplea `CLIENTE`.

Se normalizan Unicode compuesto/descompuesto, tildes y ñ, se retiran emojis y
símbolos y se permiten únicamente letras ASCII mayúsculas, cifras, espacios y
guiones. Los correos y UUID pegados en un nombre se descartan; el nombre corto
del beneficiario no contiene cifras. No se altera la separación de palabras
reconocibles y se conserva la grafía alfanumérica del producto.

Máximo: 80 caracteres. El beneficiario ocupa hasta 24, con su inicial; después
se acorta el producto por palabras, o por caracteres si es una sola palabra
demasiado larga. La referencia del pedido se añade completa y nunca se trunca.
Aplica también a regeneraciones autorizadas por el ciclo actual de expiración
y cancelación. Reabrir un QR vigente no genera otro POST ni cambia su concepto.
Esta release no reescribe cobros emitidos, importes ni pagos existentes.

La aceptación del texto se comprueba enviando un QR nuevo de prueba sin pagar
por el generador actual y conservando privadamente la petición y la respuesta.
La aceptación de CobraFácil no garantiza que cada aplicación bancaria muestre
el mismo concepto. Evidencia de esta release:
`/srv/workspaces/jakawi/com/cobrafacil-descriptions-evidence/`.

## Instalación privada

Archivo del servidor: `/opt/sites/jakawi.com/cobrafacil.env`, propietario root,
modo 0600, incorporado como env_file de app, worker y scheduler. Nunca pegar claves
en chat, Git, comandos con valores ni evidencias. Variables:

```
COBRAFACIL_ENABLED=false
COBRAFACIL_API_KEY=
COBRAFACIL_SECRET=
COBRAFACIL_ACCOUNT=
COBRAFACIL_HOLDER=
```

ACCOUNT y HOLDER identifican la cuenta receptora del comercio en Banco Económico;
no sustituyen la cuenta histórica de los QR manuales. Cargar los valores mediante
el acceso administrativo privado habitual. Recrear app/worker/scheduler con el
control de release; verificar NTP (`timedatectl show -p NTPSynchronized`).

Verificar con un paymentId YA EXISTENTE del mismo comercio (no crea QR ni cobra):

```
docker exec jakawi-app-1 php artisan cobrafacil:verify PAYMENT_ID_EXISTENTE
```

La comprobación requiere una respuesta firmada/autenticada correcta y conserva
una marca en el cache de base de datos ligada a las credenciales y cuenta. Un 401
revoca esa marca. Cambiar claves/cuenta o vaciar cache obliga a verificar otra vez.
Poner ENABLED=true y recrear los tres servicios. CobraFácil pasa a ser principal
solo para órdenes nuevas y BOB cuando credenciales y verificación están presentes.
Órdenes históricas no cambian. No hay claves en Inertia, HTML ni JavaScript.
No se hizo una prueba real por ausencia de credenciales y autorización de pago.

Webhook en el perfil del comercio CobraFácil:

`https://jakawi.com/payments/cobrafacil/webhook`

Usa la misma clave secreta del comercio. Firma HMAC-SHA256 del cuerpo crudo, sin
timestamp; comparación constante. Los envíos API usan cuerpo exacto + timestamp
Unix, HMAC hexadecimal, desde Laravel. GET y cancelación tienen cuerpo vacío.
El endpoint no usa sesión ni CSRF: autentica los bytes originales con la firma.
Un evento válido se confirma 2xx después de guardarse cifrado, antes de activar.
La cola database existente `membership-notifications` procesa la activación.

## Recuperación, estados y protección

El scheduler existente ejecuta `cobrafacil:recover` cada minuto; rescata el buzón
pendiente y consulta hasta 10 intentos vencidos por turno, durante 30 días. El
navegador consulta solamente COM cada 5 segundos después de terminar la petición
anterior, con comprobación remota por
orden cada 45–60 segundos. Terminales se vuelven a comprobar cada hora para
conservar pagos tardíos. Cache/locks compartidos limitan todas las operaciones
API a 48/minuto, dejando margen al límite de 60. 429 aplaza el siguiente intento;
los fallos de estado esperan 2–5 minutos. Timeout 4 s conexión / 12 s total.

El comprobador compartido `resources/js/lib/gateway-status.ts` reemplaza los
bucles anteriores digital/membresía: no solapa consultas, limita también Verificar
ahora a esa cadencia y aplica un deadline de 16 s a fetch y lectura del JSON. Pausa
y aborta al ocultar la página; reanuda al volver. Limpia listeners/timers al salir
o desmontar y se detiene en PAID/EXPIRED/CANCELLED. La acción manual es secundaria;
no existe YA PAGUÉ para CobraFácil. PENDING conserva el QR y muestra Esperando tu
pago sin otorgar derechos. Los errores técnicos conservan el pedido y reintentan.
El siguiente paso de una compra confirmada se carga por la lógica actual.

El primer `payment.success` persiste `status=pending` explícitamente antes de
despachar `ProcessGatewayEvent` a database/membership-notifications. No se depende
de que Eloquent recargue el default de PostgreSQL para despachar la primera entrega.
El mismo despacho inmediato sirve a la recuperación por /status; los duplicados
mantienen el digest y la aprobación transaccional existentes. `paidAt` se interpreta
en Bolivia y se normaliza a UTC al persistir nuevos pagos, sin reescribir históricos.
Al volver a la pestaña se consulta inmediatamente, manteniendo una sola petición.
Incidente JK-000015 y medición aislada: `artifacts/cobrafacil-webhook-instant/REPORT.md`.

Nunca se reintenta automáticamente una generación de resultado incierto.
El intento se guarda antes de enviar el POST. Una pérdida sin paymentId bloquea
nuevos cobros hasta la vigencia fija de 30 minutos más 5 de margen; permite entonces
cambiar a manual. Los intentos con identificador requieren estado terminal o
cancelación confirmada antes de sustitución. Un webhook firmado también permite
recuperar el paymentId de una generación de respuesta perdida, usando el intento
interno de metadata o una coincidencia única de orden e importe. El pedido conserva su identificador
y precio; cada intento tiene su paymentId. Un nuevo evento tardío puede pagar el
pedido pero jamás duplicar acceso ni vigencia. Otro pago de pedido ya pagado se
retiene para revisión financiera, sin duplicar derechos.

El importe bruto determina el pago; comisión y neto informado se guardan aparte,
sin inferir una deducción. BankTransactionId es opcional; si llega después se
incorpora al registro. Un bloqueo global de referencia bancaria cubre proveedor,
pagos digitales, extractos y membresías manuales, incluyendo pagos reembolsados.
No se inventan referencias si la API no las informa.

La entrega usa `DigitalCheckout::grantPaidOrder`, verificación invitada existente
y `MembershipService`. La duración del plan se captura en la orden; la renovación
explícita extiende una membresía estándar una sola vez. Las pioneras no se
modifican: un pago sobrevenido con membresía pionera se conserva para revisión.
La alternativa manual requiere su QR original válido; si esa orden no dispone
de QR manual válido, se pide soporte sin mostrar otro importe o destinatario.

Los detalles de pagos existentes muestran proveedor, intentos, paymentId,
transacción bancaria, estado, fecha, comisión y neto informados. El bruto sigue
en las tablas financieras existentes. No se requiere otro dashboard.

## Prueba real pendiente, siempre con autorización expresa

Con claves verificadas y webhook configurado: autorizar un único cobro pequeño
sobre un producto de prueba autorizado con precio real fijado en backend; generar
una sola orden, pagar, comprobar acreditación bruta en Banco Económico, webhook,
referencia y comisión informada. Comparar el estado consultado. Reenviar el mismo
evento firmado debe mantener un único derecho. No cambiar precios de productos
reales ni emitir cobros de prueba sin autorización. Las pruebas automatizadas
usan HTTP falso y PostgreSQL de pruebas, sin sandbox ni pagos reales.

Contrato verificado contra la documentación oficial publicada en
https://cobrafacil.click/portal/docs (código de documentación servido por el sitio
oficial, 01-12-2026). El PDF referido en el encargo no estaba accesible como archivo
en esta sesión. Se verificaron generación, estado, cancelación, formatos, firmas,
hora Bolivia para paidAt y ausencia de reintento de webhook en esa documentación.
