# ADR-009 — Motor de plantillas Mustache con catálogo de variables y versiones

Fecha: 2026-12-09 · Estado: **Aceptada** (2026-12-09, fase 3.0)

## Contexto
Los administradores editarán desde el panel cómo llegan los mensajes: textos, emojis, orden y visibilidad de campos,
variables dinámicas, plantillas por tipo de evento y por audiencia, vista previa, restauración y envío de prueba.
El editor no debe permitir ejecutar código ni romper los envíos.

## Decisión
- Sintaxis **Mustache** (sin lógica: no ejecuta código), con la librería oficial de PHP.
  - Variables: `{{placa}}`. Secciones para listas y condicionales: `{{#lotes}}…{{/lotes}}`, `{{^ganchos}}…{{/ganchos}}`.
  - `{{detalle_lotes}}` es una variable ya armada con el **fragmento de lote** (también editable) para quien no
    quiera usar secciones.
- **Sin escape HTML** al generar mensajes de WhatsApp (`{{conductor}}` con `&` o `'` sale tal cual); la vista previa
  del panel sí escapa, para evitar XSS.
- **Catálogo de variables por tipo de evento** (`notif.variables`). Al guardar se rechaza cualquier variable que no
  esté en el catálogo de ese tipo o una sección mal cerrada.
- **Versiones inmutables**: cada guardado crea una versión `borrador`; publicar la convierte en la versión activa.
  Restaurar = crear una versión nueva con el contenido de una anterior.
- Cada mensaje encolado guarda el id de la versión de plantilla usada.
- Vista previa en el panel con datos de ejemplo o de un viaje real elegido.
- Envío de prueba solo a personas `es_prueba`; obedece `WHATSAPP_MODE`.
- Precedencia: plantilla de la audiencia (rol) del destinatario → plantilla general del tipo.

## Alternativas
- Blade o Twig: más potentes, pero un editor de usuario con lógica es un riesgo y no hace falta.
- Generar los mensajes con IA: costo, latencia y riesgo de alterar datos. Descartado por requerimiento.

## Consecuencias
- La plantilla por defecto de salida reproduce exactamente el formato acordado (ver
  [notificaciones.md](../notificaciones.md)).
