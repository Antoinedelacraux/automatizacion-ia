# ADR-008 — Evidencias fotográficas: archivos en volumen, metadatos en PostgreSQL, sin IA visual

Fecha: 2026-12-09 · Estado: **Aceptada** (2026-12-09, fase 3.0)

## Contexto
Los conductores envían fotos de llegada por WhatsApp. Hay que guardarlas como evidencia, asociarlas al viaje correcto
y mostrarlas en el panel, sin costo de IA.

## Decisión
- n8n descarga el medio desde Evolution (`getBase64FromMediaMessage`) y lo sube al backend; el backend es el único
  que escribe en el volumen `media`.
- Ruta `media/evidencias/AAAA/MM/<uuid>.jpg`; en `transporte.evidencias`: hash SHA-256 (detecta reenvíos), tamaño,
  tipo MIME, hora de recepción, remitente, mensaje de origen, viaje (o `NULL` si falta asignar) y estado.
- Límite de tamaño configurable (`MEDIA_MAX_MB`); solo `image/jpeg`, `image/png`, `image/webp`.
- El panel muestra las fotos con permiso `evidencia.ver` mediante enlaces temporales; cada consulta queda auditada.
- **Sin análisis de imagen con IA.** La validez se decide por reglas: remitente = conductor del viaje, viaje en estado
  que admite llegada, foto posterior a la salida. Se reevaluará solo ante una necesidad operativa concreta (p. ej.
  leer el número de guía).
- La hora de llegada es la hora de **envío** de la primera foto válida según WhatsApp (`messageTimestamp`); si la
  recepción se retrasó más de 10 min (caída), la hora se marca como no confiable. WhatsApp elimina los metadatos EXIF,
  así que no se usan.

## Alternativas
- Guardar la imagen en PostgreSQL (`bytea`): respaldos pesados y BD más lenta.
- Almacenamiento en la nube (S3): costo y datos personales fuera de la empresa; posible en el futuro.

## Consecuencias
- El volumen `media` necesita su propio respaldo y una retención (12 meses por defecto, configurable).
