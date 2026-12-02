# Compra digital compacta — JAKAWI.COM

Base LIVE: `98f3f6464589d5c323ddd77bf4bb021854209009`.

## Cambios

- Ficha: portada móvil de 96 × 128 px junto al nombre. Precio y compra inmediatamente después, antes de la descripción. Portada completa con object-contain, sin recortar el arte. En escritorio conserva dos columnas.
- Confirmación: un único resumen con portada, nombre e importe. El correo confirmado se presenta como texto con la opción de cambiarlo; nombre sólo cuando el flujo actual lo necesita. Precios comparativos en un desplegable después del CTA.
- Orden: resumen compartido con total a la derecha, título compacto, referencia copiable y progreso de tres pasos en una franja. QR de 200 px en móviles pequeños, 248 px desde 360 px y 280 px desde 640 px. El archivo descargado conserva su resolución original.
- CobraFácil: YA PAGUÉ consulta el mismo GET que el polling existente. Sólo el servidor confirma el pago. GUARDAR QR permanece junto a la acción principal; destinatario y vigencia después del QR en móvil y en columna lateral en escritorio.
- Se retira Seguir explorando. Se conservan copia del enlace, recuperación, correo, soporte y condiciones. La navegación inferior y la burbuja de comunidad se ocultan sólo durante checkout/orden. El aviso de instalar la PWA se oculta en las tres pantallas para no tapar acciones.
- CTAs con contraste, relieve sutil, foco visible, estados deshabilitados y altura táctil de 56 px.

## Verificación

- TypeScript, compilación de producción y manifest de 117 páginas Inertia.
- PHPUnit en PostgreSQL aislado: **100 pruebas, 1.329 assertions**. Incluye creación, precio público/miembro, destinatario por correo, acceso compartido, comprobantes, CobraFácil, cancelación previa a regenerar QR e idempotencia.
- Chromium: 320 × 568, 375 × 667, 390 × 844, 768 × 1024 y 1440 × 900. Producto, confirmación, usuario autenticado, QR pendiente/vencido/error/incierto, confirmado, beneficiario, comprobante manual, procesamiento, revisión y acceso restringido.
- Se comprueban QR completo above the fold, CTA de compra/orden, ausencia de overflow, descarga sin cambios y copia de enlace. YA PAGUÉ pendiente no habilita acceso.

Medidas a 390 px (coordenadas desde el inicio del viewport):

| Elemento | Antes | Después |
| --- | --- | --- |
| Inicio del CTA de producto | 909 px | 433 px |
| Inicio del CTA generar orden | 878 px | 416 px |
| QR | 679–995 px | 351–599 px |
| Altura del bloque de portada | 384 px | 128 px |

A 320 × 568 el QR queda completo entre 351–551 px. Las mediciones iniciales usan los assets LIVE anteriores y estados controlados equivalentes. La verificación LIVE posterior, capturas, scripts y logs se guardan en `/srv/workspaces/jakawi/com/digital-checkout-compact-evidence/`.

## Publicación y reversión

Sólo React/layout y estilos. Sin cambios PHP, migraciones, precios, configuración del proveedor ni contratos de API. Se conservan los assets previos para pestañas abiertas.

La publicación reemplaza únicamente app/web/worker/scheduler de COM, conservando DB y storage. El controlador conserva Compose, release.env e imágenes previas. Rollback: `python3 /opt/sites/jakawi.com/digital-checkout-compact-release.py rollback`. No restaura la base de datos ni pierde compras posteriores.
