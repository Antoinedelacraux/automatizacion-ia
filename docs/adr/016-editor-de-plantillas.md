# ADR-016: Editor de plantillas en el panel

- Estado: aceptada (fase 3.5, 2026-12-09)
- Relacionadas: ADR-009 (motor de plantillas), ADR-015 (panel sobre los servicios del dominio)

## Contexto
La fase 3.5 lleva al panel la edición de plantillas que el motor (ADR-009) ya resolvía: validación, versiones,
publicación y restauración. Faltaba decidir cómo se previsualiza con datos reales, cómo se crean plantillas por rol y
cómo se envía una prueba sin riesgo de WhatsApp real ni costos.

## Decisión
1. **Permisos en el servicio**: con actor (panel), guardar exige `panel.plantillas.editar`; publicar y restaurar,
   `panel.plantillas.publicar`; la prueba, `panel.plantillas.prueba`. Sin actor (migraciones, procesos) no se exige.
2. **Vista previa en vivo sin guardar** (`vistaPrevia`): valida y genera el texto con datos de ejemplo del catálogo o
   con los de un viaje real (`DatosViaje`), solo si el usuario tiene `viaje.ver` sobre el fundo de ese viaje. El
   texto se muestra escapado.
3. **Plantilla por rol** (audiencia): nace como borrador copiado de la versión publicada de la general; hasta que se
   publica, ese rol sigue recibiendo la general (RN-8.6).
4. **Envío de prueba por la cola**: se encola la última versión guardada **con datos de ejemplo** (un viaje real
   llevaría nombre y licencia de terceros a ese número; Ley 29733), con el prefijo «🧪 MENSAJE DE PRUEBA»,
   `es_prueba = true`, un solo intento y `dedupe_key` por versión, persona y minuto (un doble clic no duplica), solo
   para personas activas marcadas como de prueba. Así
   obedece `WHATSAPP_MODE` como cualquier envío: en `dry_run` queda `simulado`; en `allowlist`, solo personas de
   prueba. No se envía nada por fuera de la cola.
5. **Sin versiones vacías**: guardar un contenido igual a la última versión no crea otra versión; restaurar siempre
   crea una versión nueva (CA-T04).
6. **Sin IA**: el editor, la vista previa y los envíos usan solo el motor Mustache (CA-T08).

## Consecuencias
- La cola de mensajes muestra las pruebas como cualquier envío (con su `plantilla_version_id`).
- Las plantillas generales solo se crean por migración; desde el panel se agregan las de rol.
