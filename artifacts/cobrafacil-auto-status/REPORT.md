# CobraFácil: confirmación automática sin carga indefinida

Alcance COM: experiencia de consulta en producto digital y membresía. Se reemplazan
los dos bucles existentes del navegador por un único comprobador compartido;
no cambia el gateway de backend, la creación de órdenes o QR, ni la activación.

La consulta firmada del paymentId ya existente de Brigadeiros respondió PENDING
con identidad e importe válidos en 338 ms. No se generó otro cobro. Con los assets
anteriores y una respuesta retenida, el botón seguía en CONSULTANDO a los 17 s y
había tres peticiones concurrentes. Causa: fetch/response.json sin deadline y un
setInterval que no esperaba el fin de la petición anterior.

La consulta nueva tiene plazo total de 16 s, aborto y liberación en finally.
Una sola petición atiende tanto la comprobación automática como Verificar ahora;
el siguiente turno se agenda 5 s después de terminar. Visibilidad, navegación y
desmontaje limpian timers y abortan la petición. PAID/EXPIRED/CANCELLED detienen el
bucle. PENDING muestra Esperando tu pago y conserva el QR; un error técnico muestra
la recuperación sin rechazar el pago. PAID actualiza automáticamente el siguiente
paso existente; EXPIRED/CANCELLED conservan la regeneración de la misma orden.

Se mantienen sin cambios los límites del backend (45–60 s por intento, exclusión
mínima de 15 s, 48 llamadas/minuto globales y backoff de 429), el scheduler durable,
las firmas, precios, membresías, derechos, deduplicación y el flujo manual.

Validación focalizada: TypeScript, build/manifest, casos HTTP de estados y límites,
activación única digital/membresía, QR manual y escenarios compilados en móvil
390 px y desktop 1440 px. Los estados de prueba se interceptan en el navegador;
los tests financieros usan HTTP falso y PostgreSQL aislado. Ninguna orden, QR ni
pago real se crea para estas pruebas.

Release canónica: docker/new-server/cobrafacil-status-release-control.py.
Evidencia y resultado LIVE/main: /srv/workspaces/jakawi/com/cobrafacil-auto-status-evidence/.
Rollback restaura imágenes/Compose anteriores sin restaurar la base de datos.
