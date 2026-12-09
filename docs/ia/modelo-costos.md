# Modelo de IA, tokens y costos (v2)

Estado: **propuesta para revisión**. Precios de Anthropic según la tabla de la API (caché del 2026-11-03);
verificarlos en la consola antes de activar `AI_MODE=live`. Decisión en [ADR-003](../adr/003-modelo-ia-haiku.md).

## 1. Modelo
| Modelo | USD por millón de tokens (entrada / salida) | Uso |
|---|---|---|
| **Claude Haiku 5.5** (`claude-haiku-5-5`) | **0,10 / 0,50** (prompts ≤ 100K) | Por defecto: interpretar registros y operaciones |
| Claude Sonnet 5.5 | 2,00 / 10,00 | Solo si la evaluación lo justifica, y solo para esos casos |

Configuración: thinking desactivado, salida estructurada (`output_config.format`), `max_tokens` = mín(3 000, 800 +
120 × lotes detectados), prompt de
sistema estable (caché mínima de 512 tokens; con poco volumen la caché de 5 min rara vez se reutiliza, así que el
cálculo asume que no hay caché). Llamada desde n8n por HTTP; `AI_MODE=mock` usa respuestas fijas de fixtures.

## 2. Tokens por llamada
| Parte | Tokens aprox. |
|---|---|
| Sistema: reglas, intenciones, operaciones y ejemplos | 1 300 |
| JSON Schema de `Interpretacion` | 700 |
| Mensaje + contexto de conversación (si aplica) | 250 |
| **Entrada** | **≈ 2 250** |
| **Salida** (JSON compacto, hasta 3 operaciones o 2 lotes) | **≈ 400** |

Costo por llamada: Haiku ≈ **USD 0,000425**; Sonnet ≈ USD 0,0085.

## 3. Volumen y costo mensual
Supuestos: ≈ 1 800 mensajes de texto al mes (900 registros, 450 operaciones, 450 respuestas y otros) y +10 % de
reintentos. Las fotos no usan IA.

| Escenario | Llamadas / mes | Haiku 5.5 | Sonnet 5.5 |
|---|---|---|---|
| Realista: 15 % de registros, 90 % de operaciones, 20 % de otros con IA | ≈ 690 | **≈ USD 0,29** | ≈ USD 5,90 |
| Pesimista: 100 % de los mensajes con IA | ≈ 1 980 | ≈ USD 0,84 | ≈ USD 16,80 |

El tope de USD 20/mes queda como protección. Las respuestas simples (sí/no, opción, un valor) y las confirmaciones no
llaman a la IA.

**Evaluación con IA real (requiere tu autorización):** ≈ 150 llamadas con Haiku ≈ USD 0,07; comparación opcional con
Sonnet sobre los mismos casos ≈ USD 1,30.

## 4. Controles
1. Parámetros: `automatizacion.ia.activa`, `ia.presupuesto.mensual_usd` (20), `ia.presupuesto.diario_usd` (1),
   `ia.alertas_pct` (50/80/100), `ia.precios`, `ia.modelo`.
2. El backend revisa el gasto del día y del mes antes de cada llamada; si se alcanza un tope, no llama y pide el
   formato estándar.
3. Costo por llamada calculado con `usage` × `ia.precios`, guardado en `ia.llamadas`.
4. Caché de resultados por hash de entrada + versión de prompt + versión de schema.
5. Tope por persona: 30 llamadas al día; un pedido a la IA acepta un solo resultado (no se paga dos veces).
6. Segunda barrera fuera del sistema: límite de gasto en la consola de Anthropic (lo configuras tú).

## 5. Alternativa local
El parser determinista es el "procesamiento local" principal (costo cero). Un modelo local (Ollama u otro) en esta
PC sería lento, menos preciso en español con errores y ahorraría menos de USD 1 al mes: no se justifica.

## 6. Garantías contra datos inventados
Schema estricto → verificación de evidencia (cada valor nuevo o delta debe estar en el texto) → resolución de
catálogos en el backend → comparación del valor anterior mencionado con la BD → confirmación del usuario.
