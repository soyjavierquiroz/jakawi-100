# Corrección prioritaria del checkout Pionero COM

La sesión, la búsqueda de pendientes de usuarios autenticados y la clave de
idempotencia de invitados reutilizaban órdenes sin distinguir la oferta. Además,
el índice anterior permitía una sola pendiente por usuario. Se reprodujo el
caso estándar → Pionero y la vuelta a estándar. LIVE contenía una orden anual
estándar CobraFácil pendiente; sin la referencia de la captura no se puede
identificar inequívocamente esa imagen.

La recuperación ahora distingue oferta y origen COM. Cada orden conserva sus
términos, importe, referencia y derechos. Un parámetro de oferta incompatible
con una referencia explícita responde 409; nunca convierte la orden. Las claves
históricas de invitados se recuperan únicamente para su oferta original. El
índice permite una pendiente por usuario, origen y oferta; no reescribe filas.
La oferta elegida se conserva al entrar por Fortify.

El cierre Pionero presenta precio real de la orden, pago único anticipado,
regalo digital de Bs 49 elegible después en Mi JAKAWI, 15 meses desde el
lanzamiento, insignia permanente, 30% y hasta 50%. Los beneficios se leen de los
términos aceptados. QR exclusivo CobraFácil, banco y destinatario almacenados,
descarga, vencimiento operativo independiente y confirmación automática. Se
conservan el procesamiento de pagos, SES, Fortify y el canje único existentes.
Estándar sigue mostrando 12 meses y sus propios términos.

Validación focalizada: 16 pruebas de oferta/checkout (333 aserciones), 16 de
CobraFácil (121 aserciones); TypeScript, build/manifest y PHP PASS. Navegador:
Pionero y estándar a 390×844 y 1440×1000, sin desbordamiento; QR Pionero completo
en el primer viewport móvil (232 px) y a la derecha en escritorio (280 px).
Polling EXPIRED, recuperación ERROR y bienvenida/CTA PAID comprobados. Solo
fixtures aisladas y pagos simulados; ningún pago bancario ni orden LIVE QA.

No se modificaron la landing CLUB, la landing COM, Mi JAKAWI, STORE ni CRM.
No se habilitan programas comerciales ni se inventan fechas, cupos o contadores.

Release canónico y evidencia: `/srv/workspaces/jakawi/com/pioneer-checkout-evidence/`.
`LIVE.json` registra SHA, resultado y respaldo; promoción a main solo después de
LIVE PASS. Rollback: `python3 /srv/workspaces/jakawi/com/pioneer-checkout-evidence/release.py rollback`.
Restaura imágenes/configuración del SHA `9a44857a2b7219137c4745a2837d557e548c8f1c`;
conserva el índice por oferta y todas las compras/derechos, sin restaurar DB.
