# Diseño del panel de administración

Estado: **propuesta para revisión** (v2). Tecnología: Laravel + Filament ([ADR-007](adr/007-backend-api-y-panel.md),
decisión D-01). Es independiente de la interfaz de n8n: nada de la operación diaria requiere tocar nodos, código ni
workflows.

## 1. Principios
- Usa los **mismos servicios de dominio** que la API de n8n: misma validación, auditoría y notificaciones.
- Cada pantalla y acción exige un permiso (`panel.*`, `viaje.*`, `evidencia.*`); los datos se filtran por los fundos
  de la persona.
- Responsive (móvil, tableta y escritorio), en español, contraste AA, navegable con teclado, modo claro y oscuro.
- Toda modificación queda en `core.audit_log` (antes/después, quién, cuándo, IP); las de viajes, en el historial.
- Asignación de roles y permisos con las salvaguardas de [RN-10](reglas-negocio.md): nadie se asigna nada a sí
  mismo, solo se concede lo que uno tiene y el rol ADMIN exige `panel.roles.admin`.
- Acceso: usuario del panel (correo + contraseña) vinculado a una persona; bloqueo tras intentos fallidos;
  2FA para administradores (deseable); sesión con vencimiento.

## 2. Mapa de módulos
| Módulo | Pantallas | Permiso |
|---|---|---|
| **Inicio** | Tarjetas: en tránsito, pendientes de foto, cerrados automáticamente hoy, cola con error, gasto de IA del mes, estado de servicios | `panel.acceso` |
| **Monitor de viajes** | Lista con filtros (placa, conductor, fundo, destino, estado, fechas) y pestañas por estado; detalle del viaje; exportación del resultado filtrado a CSV/Excel | `panel.monitor`, `viaje.ver` |
| **Evidencias** | Galería de fotos recibidas; bandeja de evidencias sin asignar, tardías y pendientes de elección | `evidencia.ver`, `evidencia.asignar` |
| **Personas** | Lista, alta y edición: nombre, activo, de prueba, números (WhatsApp), roles con fundos, excepciones de permiso, suscripciones, historial de actividad | `panel.personas` |
| **Roles y permisos** | Matriz rol × permiso con casillas; vista de permisos efectivos de una persona | `panel.permisos` |
| **Notificaciones** | Suscripciones por persona (matriz tipo × fundo con interruptores); sugerencias por rol | `panel.personas` |
| **Plantillas** | Lista por tipo y audiencia (en esta versión, la audiencia es un rol; grupos personalizados, más adelante); editor con vista previa; versiones; envío de prueba | `panel.plantillas.*` |
| **Catálogos** | Fundos (código, alias, prefijo), destinos, rutas (tiempo estimado), variedades, vehículos, conductores (licencia + persona) | `panel.catalogos` |
| **Parámetros** | Formulario generado desde `config.definiciones`, agrupado (seguimiento, cola, notificaciones, IA, automatizaciones, retención); valores por fundo, destino o ruta | `panel.parametros` |
| **Mensajería** | Cola: pendientes, enviados, simulados, por reintentar, fallidos e inciertos; reintentar o cancelar; mensajes entrantes y su resultado | `panel.cola`, `panel.monitor` |
| **IA** | Gasto del día y del mes frente a los topes, llamadas, tasa de validez, caché, intenciones activas | `panel.ia` |
| **Sistema** | Estado de PostgreSQL, n8n, Evolution (conexión de la instancia), cola, última ejecución de cada tarea, errores recientes | `panel.monitor` |

## 3. Pantallas clave
### 3.1 Detalle de viaje
- Cabecera: código, estado (insignia con color), placa, conductor, fundo → destino, salida, llegada, tiempo de
  traslado (o "sin evidencia").
- Pestañas: **Lotes** (con totales) · **Historial** (línea de tiempo por campo: quién, cuándo, canal, mensaje original,
  antes → después) · **Evidencias** (miniaturas) · **Mensajes** (enviados por este viaje y su estado).
- Acciones (según permiso y estado): Corregir (formulario que genera las mismas operaciones que WhatsApp), Agregar o
  eliminar lote, Cancelar (motivo obligatorio), Regularizar llegada, Reenviar notificación.

### 3.2 Editor de plantillas
```
┌ Tipo: Salida de camión · Audiencia: [General ▾] · Versión publicada: v3 ───────────────┐
│ Editor (Mustache)                          │ Vista previa  [Ejemplo ▾ | Viaje: PRC-…]  │
│ 🚛 SALIDA DE CAMIÓN                         │ 🚛 SALIDA DE CAMIÓN                        │
│ 📅 Fecha: {{fecha_salida}}                  │ 📅 Fecha: 28/11/2026                       │
│ …                                          │ …                                         │
│ Variables disponibles (clic para insertar):│ Validación: ✔ 15 variables válidas         │
│ placa · conductor · fundo · destino · …    │                                           │
├────────────────────────────────────────────┴───────────────────────────────────────────┤
│ Fragmento de lote [editable]  · [Guardar borrador] [Publicar] [Enviar prueba] [Versiones] │
└─────────────────────────────────────────────────────────────────────────────────────────┘
```
- Validación al escribir: variables fuera del catálogo del tipo, secciones sin cerrar, longitud máxima.
- Campos visibles y orden: se editan en el texto; atajos para insertar o quitar líneas de campo y emojis.
- Versiones: lista con autor, fecha y nota; **Restaurar** crea una versión nueva con ese contenido.
- Envío de prueba: elegir una persona marcada como de prueba; obedece `WHATSAPP_MODE`.

### 3.3 Persona
Formulario en secciones: Datos · Números (con verificación de formato E.164 y unicidad) · Roles y fundos (filas rol +
fundo o "todos") · Permisos especiales (permitir/denegar con motivo) · Notificaciones (matriz tipo × fundo) ·
Actividad (mensajes enviados y recibidos, operaciones, cambios de configuración).

### 3.4 Parámetros
Cada parámetro muestra descripción, unidad, rango y valor por defecto; los valores específicos por fundo, destino o
ruta aparecen como filas debajo del global, con la regla de precedencia explicada en pantalla.

## 4. Correcciones administrativas
Usan el ejecutor de operaciones con `canal = panel` e `interpretado_por = panel`: mismas validaciones, mismo
historial por campo, mismas notificaciones. Fuera de la ventana de corrección de WhatsApp, solo el panel puede
corregir (con permiso). No se pide confirmación por WhatsApp; el formulario muestra el resumen antes de guardar.

## 5. Exposición de red (D-10)
Por defecto `127.0.0.1:8090` (solo esta PC). Opciones para usarlo desde otros equipos o el móvil: red local con
HTTPS, VPN privada (Tailscale) o publicación con dominio y TLS. Se decide antes del piloto.
