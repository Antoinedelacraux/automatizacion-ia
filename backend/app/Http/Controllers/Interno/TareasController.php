<?php

namespace App\Http\Controllers\Interno;

use App\Dominio\IA\ServicioPresupuesto;
use App\Dominio\Llegadas\ServicioSeguimiento;
use App\Dominio\Mantenimiento\ServicioMantenimiento;
use App\Dominio\Reportes\ServicioConsolidado;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Tareas programadas que dispara n8n (contrato C10): todas idempotentes, el backend usa su propio reloj. */
class TareasController
{
    public function __construct(
        private readonly ServicioSeguimiento $seguimiento,
        private readonly ServicioConsolidado $consolidado,
        private readonly ServicioPresupuesto $presupuesto,
        private readonly ServicioMantenimiento $mantenimiento,
    ) {}

    public function seguimiento(Request $request): JsonResponse
    {
        $request->validate(['ejecutada_en' => ['nullable', 'date']]);   // informativo: el backend usa su propio reloj

        return response()->json($this->seguimiento->ejecutar());
    }

    /** CA-M06: n8n la llama cada 5 min; el backend decide si ya es la hora y si hoy aún no se envió. */
    public function consolidado(Request $request): JsonResponse
    {
        $request->validate(['ejecutada_en' => ['nullable', 'date']]);

        return response()->json($this->consolidado->ejecutar());
    }

    /** RN-9.5 (ADR-021): alertas de gasto, apagado al tope mensual y reactivación del mes nuevo. Cada 5 min. */
    public function presupuesto(Request $request): JsonResponse
    {
        $request->validate(['ejecutada_en' => ['nullable', 'date']]);

        return response()->json($this->presupuesto->ejecutar());
    }

    /** ADR-021: conversaciones vencidas y atascados en cada corrida; purgas una vez al día desde mantenimiento.hora. */
    public function mantenimiento(Request $request): JsonResponse
    {
        $request->validate(['ejecutada_en' => ['nullable', 'date']]);

        return response()->json($this->mantenimiento->ejecutar());
    }
}
