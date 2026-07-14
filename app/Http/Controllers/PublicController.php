<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

use App\Models\Docente;
use App\Models\Corte;
use App\Services\RezagadoService;
use App\Services\SiatVerificadorService;

class PublicController extends Controller
{
    public function searchByCI(Request $request)
    {
        $request->validate(['ci' => 'required']);

        // Marcar automáticamente como REZAGADO los registros de periodos cerrados
        RezagadoService::marcarRezagadosAutomaticamente();

        $cortesActivos = Corte::where('estado', 1)->get();

        if ($cortesActivos->isEmpty()) {
            return response()->json(['message' => 'No hay ningún corte activo en este momento'], 404);
        }

        $docente = Docente::where('ci', $request->ci)->first();

        if (!$docente) {
            return response()->json(['message' => 'No se encontró información para este CI'], 404);
        }

        // ─── Re-verificación Silenciosa del NIT DESHABILITADA ──────────────────
        // Para evitar lentitud extrema (10s por búsqueda) y falsos negativos 
        // si el SIAT demora en cargar, ya NO re-verificamos el NIT en cada búsqueda.
        // if ($docente->enlace_verificacion_nit) {
        //     $this->reVerificarNitSilenciosamente($docente);
        // }

        $cortesIds = $cortesActivos->pluck('id');

        // Obtener facturaciones del corte activo
        $facturacionesCorteActivo = $docente->facturacions()
            ->with(['sedeCarrera.sede', 'sedeCarrera.carrera', 'corte'])
            ->whereIn('corte_id', $cortesIds)
            ->get();

        // Obtener facturaciones REZAGADO de cortes anteriores (para que pueda subirlas)
        $facturacionesRezagadas = $docente->facturacions()
            ->with(['sedeCarrera.sede', 'sedeCarrera.carrera', 'corte'])
            ->whereNotIn('corte_id', $cortesIds)
            ->where('estado_subida', 'REZAGADO')
            ->get();

        // Combinar ambas colecciones
        $facturaciones = $facturacionesCorteActivo->merge($facturacionesRezagadas);

        if ($facturaciones->isEmpty()) {
            return response()->json(['message' => 'No hay registros para este docente'], 404);
        }

        $cortesConFacturas = $facturaciones->pluck('corte_id')->unique()->toArray();
        $cortesReales = $cortesActivos->filter(function($corte) use ($cortesConFacturas) {
            return in_array($corte->id, $cortesConFacturas);
        })->values();

        $corteRegular = $cortesActivos->where('tipo_corte', 'REGULAR')->first() ?? $cortesActivos->first();

        // Reload docente to get updated estado_nit after silent re-verification
        $docente->refresh();

        return response()->json([
            'docente'             => $docente,
            'cortes_activos'      => $cortesReales,
            'facturaciones'       => $facturaciones,
            'periodo_facturacion' => $corteRegular ? [
                'fecha_inicio'    => $corteRegular->fecha_inicio_facturacion?->format('Y-m-d'),
                'fecha_fin'       => $corteRegular->fecha_fin_facturacion?->format('Y-m-d'),
                'estado'          => $corteRegular->getPeriodoStatus(),
                'dias_restantes'  => $corteRegular->getDiasRestantes(),
            ] : null,
            // NIT status info so the frontend can control UI access
            'nit_info' => [
                'estado_nit'              => $docente->estado_nit,
                'puede_subir_factura'     => $docente->puedeSubirFactura(),
                'ultima_verificacion_nit' => $docente->ultima_verificacion_nit?->toDateTimeString(),
                'tiene_documento_nit'     => !empty($docente->nit_documento_path),
            ],
        ]);
    }

    /**
     * Silently re-verifies the docente's NIT status against the SIAT.
     * Runs on every CI search when a stored SIAT URL exists.
     * If SIAT is offline, the current cached status is preserved (no update).
     */
    private function reVerificarNitSilenciosamente(Docente $docente): void
    {
        try {
            $siatService = new SiatVerificadorService();
            $result = $siatService->verificar(
                $docente->enlace_verificacion_nit,
                $docente->ci,
                $docente->nombre . ' ' . $docente->apellidos
            );

            if (!$result['conectado']) {
                // SIAT is offline — keep existing estado_nit, do not update
                return;
            }

            $nuevoEstado = $result['actividad_docencia_vigente']
                ? 'VERIFICADO'
                : 'INVALIDO';

            $docente->update([
                'estado_nit'              => $nuevoEstado,
                'ultima_verificacion_nit' => now(),
            ]);

        } catch (\Throwable $e) {
            // Silent fail — never crash the search due to a SIAT connectivity issue
            \Illuminate\Support\Facades\Log::warning('Silent NIT re-verification failed', [
                'docente_id' => $docente->id,
                'error'      => $e->getMessage(),
            ]);
        }
    }
}
