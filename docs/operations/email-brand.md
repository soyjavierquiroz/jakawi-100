# Identidad de correo JAKAWI

Notificaciones reales: PurchaseAccessReady (digital, estándar y Pionero), DigitalOrderStatus (pedido pendiente, comprobante, acceso y restricción), MembershipBankActivated y SecureAccountAccess. Recuperación/verificación nativas Laravel/Fortify heredan la misma base. No hay campañas en base de datos ni otro Mailable en COM.

Base independiente: logo oficial exportado de `jakawi-logo.svg` a PNG (480 × 192, sin alterar la gráfica), servido por el propio dominio en `/email-assets/jakawi-logo.png`. Cabecera con ALT, tablas de 600 px, crema/blanco/coral, Arial, CSS inline, ajuste móvil y soporte condicional MSO. Enlaces alternativos discretos. HTML y texto plano.

Textos fijos en español; contenido comercial personalizado, variables, URLs, tokens, destinatarios, transporte, colas y condiciones de envío conservados. No se añaden enlaces de baja a transacciones; se conservan en campañas. No se ejecutan migraciones ni se cambian credenciales.

Verificación focalizada: `app/tests/Email/render.php`, con destinatario `email-brand@qa.invalid` y sin transporte de red, base de datos ni bootstrap de cron. Comprueba HTML/texto/MIME, marca, español, URLs y datos dinámicos. Vistas representativas revisadas a 390 y 900 px sin desbordamiento. Compatibilidad implementada con HTML para correo; no se afirma prueba en buzones reales Gmail/Outlook.

Publicación independiente con respaldo, LIVE PASS y promoción de main. Rollback de código/imágenes conserva datos. En CRM el repositorio es local y no tiene remoto configurado; no se crea origin ni se hace push.
