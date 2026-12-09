# ADR-005 — Identidad multicanal, permisos configurables y suscripciones por persona

Fecha: 2026-12-09 · Estado: **Aceptada** (2026-12-09, fase 3.0)

## Contexto
WhatsApp identifica al remitente por número o por LID; en el futuro se sumará Telegram. Los permisos deben ser
configurables y no depender solo del nombre del rol. Cada persona decide qué notificaciones recibe y de qué fundos.
Los teléfonos no deben estar en los workflows.

## Decisión
- `iam.personas` 1─* `iam.identidades (canal, tipo phone|lid|chat_id, identificador)`.
- **Permisos**: catálogo `iam.permisos`; matriz editable `iam.rol_permisos`; asignación de roles con alcance
  (`iam.persona_roles.fundo_id`, `NULL` = todos los fundos); excepciones por persona en `iam.persona_permisos`
  (`permitir` / `denegar`, con alcance de fundo). Evaluación: **denegar explícito > permitir explícito > rol**.
- **Suscripciones**: `notif.suscripciones (persona, tipo de notificación, fundo o todos, activa)`. Para recibir un
  tipo de un fundo, la persona necesita además el permiso `notif.<tipo>` sobre ese fundo. Las plantillas de
  suscripción por rol (`notif.suscripciones_rol`) solo precargan valores al dar de alta.
- Notificaciones dirigidas (confirmación al registrador, recordatorio al conductor, preguntas) no usan suscripción:
  van al actor del evento.
- Salvaguardas del panel: nadie se asigna roles ni permisos a sí mismo; solo se concede lo que uno tiene; ADMIN exige
  `panel.roles.admin` ([RN-10](../reglas-negocio.md)).
- Los workflows trabajan con `persona_id`; el número se resuelve solo al enviar.

## Consecuencias
- Agregar personas, fundos o canales no requiere cambios en los workflows.
- La administración se hace desde el panel ([panel-admin.md](../panel-admin.md)).
