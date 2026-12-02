# Español latinoamericano

COM utiliza `APP_LOCALE=es` y `APP_FALLBACK_LOCALE=es` en producción. Los catálogos
propios de Laravel están en `app/lang/es/`; el JSON complementa Fortify y los
mensajes del framework. No se modifican vendor ni reglas de seguridad.

Se conserva el glosario JAKAWI: Iniciar sesión, Crear cuenta, Restablecer contraseña,
Correo electrónico, Confirmar contraseña, Panel principal, Configuración, Pedido,
Membresía, Regalo, Beneficios, Canjear. Llaves de acceso y autenticación en dos pasos
son los términos visibles de seguridad. Partners conserva el nombre del programa.

Los estados internos se presentan con etiquetas en español mediante
`resources/js/lib/display-label.ts`; no se cambian valores, rutas o contratos.
No se cambia la zona horaria de almacenamiento. La presentación local usa Bolivia.

Comprobación focalizada: AuthenticationTest, PasswordResetTest y SpanishLanguageTest;
TypeScript, manifiesto de 118 páginas y navegador móvil/escritorio.
Operación y rollback independiente:
`python3 /srv/workspaces/jakawi/es-latam-evidence/release-com.py rollback`.
El rollback restaura imágenes y configuración previa, sin restaurar la base de datos.
