<?php

namespace App\Http\Controllers\Interno;

use App\Dominio\Llegadas\ServicioSeguimiento;
use App\Dominio\Reportes\ServicioConsolidado;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Tareas programadas que dispara n8n (contrato C10). Presupuesto y mantenimiento llegan en sus fases. */
class TareasController
{
    public function __construct(
        private readonly ServicioSeguimiento $seguimiento,
        private readonly ServicioConsolidado $consolidado,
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
}
