<?php

namespace App\Http\Controllers\Interno;

use App\Dominio\Llegadas\ServicioSeguimiento;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Tareas programadas que dispara n8n (contrato C10). Las demás tareas (presupuesto, consolidado…) llegan en sus fases. */
class TareasController
{
    public function __construct(private readonly ServicioSeguimiento $seguimiento) {}

    public function seguimiento(Request $request): JsonResponse
    {
        $request->validate(['ejecutada_en' => ['nullable', 'date']]);   // informativo: el backend usa su propio reloj

        return response()->json($this->seguimiento->ejecutar());
    }
}
