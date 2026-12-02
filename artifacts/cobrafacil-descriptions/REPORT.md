# Conceptos legibles CobraFácil

Base: `b492492f65ba30eb9fb117d6ff511674564c2e30`, con UX móvil ya publicada.

El generador compartido conserva su ciclo y envía `description` personalizado
para nuevos QR digitales y de membresía, incluidas regeneraciones. ASCII,
mayúsculas, primer nombre e inicial, máximo 80 caracteres, referencia JK/JKM
completa. Se conserva el nombre digital capturado para el beneficiario.

Ejemplos: `GLUTEOS PERFECTOS - JAVIER Q - JK-000007` y
`MEMBRESIA JAKAWI - JAVIER Q - JKM-000025`.

Se mantienen los UUID completos de orderId, cada paymentId del proveedor, los
importes y las referencias bancarias. El concepto no concilia pagos. Los QR
vigentes se reutilizan; ningún proceso reescribe sus descripciones.

Validación enfocada: CobraFacilTest, DigitalCheckoutTest y
MembershipBankCheckoutTest en PostgreSQL aislado mediante bin/jakawi-test.
Cubre normalización Unicode/ASCII, nombres, invitado y beneficiario por correo,
truncado, regeneraciones digitales y de membresía, conservación de intentos y
conciliación por identificadores técnicos aunque cambie el texto.

Publicación exclusivamente mediante `/opt/sites/jakawi.com/release-control.py`,
con fuente en `docker/new-server/cobrafacil-release-control.py`: build, prepare,
migrate (sin cambio de esquema), deploy, verify y promote. Build de una capa PHP
sobre las imágenes inmutables de la UX móvil; conserva todos sus assets.
Backup de DB, imágenes, Compose, release.env y controlador previo. Rollback
restaura imágenes/configuración de COM sin restaurar la base de datos.

La aceptación real se verifica con un QR nuevo sin pagar por el generador
existente, manteniendo la petición y respuesta en evidencia privada. No se
supone que todas las aplicaciones bancarias mostrarán el concepto. Los
productos, importes y pagos anteriores se verifican sin modificarlos.

Evidencias de pruebas, aceptación y release:
`/srv/workspaces/jakawi/com/cobrafacil-descriptions-evidence/`.
