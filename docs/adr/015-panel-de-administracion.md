# ADR-015: Panel de administración sobre los servicios del dominio

- Estado: aceptada (fase 3.4, 2026-12-09)
- Relacionadas: ADR-007 (backend y panel), ADR-012 (parámetros con alcance)

## Contexto
La fase 3.4 crea las pantallas de personas, permisos, catálogos y parámetros. Las reglas RN-10 (sin autoasignación,
solo conceder lo que se tiene, siempre un administrador activo) y la regla «n8n y el panel usan los mismos servicios»
obligan a que el panel no escriba en la BD por su cuenta.

## Decisión
1. **Escrituras solo por `app/Dominio`**: `ServicioPersonas`, `ServicioMatriz`, `ServicioCatalogos` y
   `ServicioParametros` validan, aplican RN-10 en una transacción y auditan (antes/después). Los modelos Eloquent
   (`app/Models`) se usan solo para listar; las páginas de Filament llaman a los servicios desde
   `handleRecordCreation`/`handleRecordUpdate` o `->using()`. Un error de regla (`DatosInvalidos`) se muestra junto
   al campo y en una notificación.
2. **Sin borrado**: personas, números y catálogos se desactivan (el rol `app` no tiene `DELETE` en esas tablas).
   Desactivar a una persona cancela sus mensajes `pendiente`/`reintentar` y sus conversaciones abiertas (CA-P05).
3. **Autorización por pantalla** con `iam.permisos` (`panel.personas`, `panel.permisos`, `panel.catalogos`,
   `panel.parametros`) evaluados en cada petición con `EvaluadorPermisos`; un cambio en la matriz vale de inmediato.
   Editar la matriz exige además `panel.roles.admin`; la columna ADMIN es inmutable.
4. **Bloqueo por cuenta** (CA-P01): 5 intentos fallidos con el mismo correo bloquean esa cuenta 15 minutos
   (`RateLimiter` con la clave en hash SHA-256 del correo), además del límite por IP de Filament (5 por minuto).
5. **Números**: se guardan en formato internacional solo con dígitos; un celular peruano de 9 dígitos que empieza en
   9 recibe el prefijo 51. Un número no puede pertenecer a dos personas.
6. **Suscripciones validadas contra permisos**: solo tipos con `admite_suscripcion` y para fundos en los que la persona
   tiene el `permiso_requerido` del tipo. Las suscripciones a alertas operativas (`sistema.alerta`) propias no se
   pueden cambiar (RN-10.1).
7. **Quien tiene más que el gestor solo lo cambia un superadministrador**: si la persona editada es ADMIN o tiene un
   rol o permiso que el actor no puede conceder, sin `panel.roles.admin` solo se cambian su nombre y notas.
   Marcar `es_prueba` (en `allowlist` recibe WhatsApp real) también exige `panel.roles.admin`. RN-10.4 exige una
   persona activa que efectivamente pueda `panel.acceso`, `panel.personas` y `panel.roles.admin`, y los cambios de
   personas se serializan con un bloqueo consultivo de PostgreSQL.

## Consecuencias
- Una sola implementación de las reglas para el panel y para el bot; las pruebas del dominio cubren ambos.
- La pantalla de parámetros se genera desde `config.definiciones`: un parámetro nuevo aparece sin tocar código.
- El bloqueo por cuenta permite que un tercero bloquee una cuenta conocida durante 15 minutos (riesgo aceptado: el
  panel solo escucha en `127.0.0.1`).
