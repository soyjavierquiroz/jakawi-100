# Seguridad npm COM — 3 de diciembre de 2026

Se conserva Laravel, PHP, React, Inertia y el código de aplicación. Se actualizan Vite 8.3.0 → 8.3.3 y ws 8.21.3 → 8.23.0. Vite requiere Rolldown `~1.2.11`; el lock resuelve 1.2.19, sus bindings y las dependencias auxiliares de esa rama. La restricción de Vite pasa a `^8.3.3`; el override de ws usa una versión corregida compatible con ambos consumidores (`^8.19.0` y `^8.20.0`).

Audit: 7 → 5 paquetes afectados en total; `--omit=dev`: 2 → 0. Vite y ws figuran en dependencies por las herramientas de compilación; no se ejecuta un servidor Node/Vite/Vitest en los contenedores LIVE. No se declara limpio el audit completo.

Quedan vite-plus (1 aviso agregado alto) y @vitest/browser, @vitest/browser-preview, @vitest/mocker y vitest (4 agregados moderados). Son herramientas de desarrollo; Vite+ también conserva su Vite integrado afectado. El parche del paquete Vite independiente no elimina esos avisos de Vite+. Vite+ 0.3.0 fija toda la familia Vitest en 4.1.11. La corrección de mocker existe en 4.1.12, pero no se fuerza una mezcla de las versiones que fija Vite+. npm propone Vite+ 1.9.0, un salto mayor que requiere una intervención independiente. El aviso del bootstrap de Vite+ tiene corrección desde 1.5.1. Mantener los servidores de desarrollo sin exposición pública y usar el registro npm oficial; no ejecutar proyectos externos con configuración de registro no revisada.

Fuentes: [Vite](https://github.com/vitejs/vite/security/advisories/GHSA-rq7h-c2jc-7f22), [ws](https://github.com/websockets/ws/security/advisories/GHSA-37g9-w4hg-h9qr), [Vitest](https://github.com/vitest-dev/vitest/security/advisories/GHSA-qxg6-89mg-rqv8), [Vite+](https://github.com/voidzero-dev/vite-plus/security/advisories/GHSA-5qr3-w62x-jmwx).

Wayfinder conserva los 239 helpers de LIVE, verificados por hash; rutas y backend no cambian. La regeneración en frío tiene el problema preexistente QUERY/Method bajo Laravel 13.43, documentado en la entrega WebAuthn anterior. Esta actualización no cambia el generador ni sustituye sus helpers. TypeScript y build se validan con esos helpers de producción.

Evidencia y rollback independiente: `/srv/workspaces/jakawi/security-npm-com-20261203`. Las pruebas usan PostgreSQL aislado y correo simulado; no se realizan pagos ni envíos reales.
