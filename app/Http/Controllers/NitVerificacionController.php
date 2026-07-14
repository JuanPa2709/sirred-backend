<?php

namespace App\Http\Controllers;

use App\Models\Docente;
use App\Services\QrSiatExtractorService;
use App\Services\SiatVerificadorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class NitVerificacionController extends Controller
{
    // ─── Constantes de estado NIT ───────────────────────────────────────────────
    const ESTADO_VERIFICADO = 'VERIFICADO';
    const ESTADO_PENDIENTE  = 'PENDIENTE';
    const ESTADO_INVALIDO   = 'INVALIDO';

    /**
     * POST /public/docentes/{docente}/verificar-nit
     *
     * Public endpoint (no auth required).
     * Receives the NIT Exhibicion document (image or PDF),
     * reads the QR code, consults the SIAT, and updates the docente's NIT status.
     */
    public function verificarNit(Request $request, Docente $docente)
    {
        $request->validate([
            'nit_documento' => 'required|file|mimes:jpg,jpeg,png,gif,bmp,pdf|max:5120', // 5MB max
        ]);

        $qrService   = new QrSiatExtractorService();
        $siatService = new SiatVerificadorService();

        // ─── 1. Save uploaded document ──────────────────────────────────────────
        $file     = $request->file('nit_documento');
        $filename = $docente->ci . '_NIT_' . now()->format('YmdHis') . '.' . $file->getClientOriginalExtension();
        $path     = $file->storeAs('nits', $filename, 'public');
        $fullPath = Storage::disk('public')->path($path);

        // ─── 2. Extract QR URL from the document ────────────────────────────────
        $siatUrl = null;
        
        if ($request->has('siat_url') && str_contains($request->siat_url, 'impuestos.gob.bo')) {
            $siatUrl = $request->siat_url;
            // Optionally, we could log that frontend extraction succeeded
        } else {
            // Fallback to PHP backend extraction
            $qrResult = $qrService->extractUrl($fullPath);
            
            if (!$qrResult['success']) {
                // Delete the uploaded file since QR was not valid
                Storage::disk('public')->delete($path);
                return response()->json([
                    'message'    => $qrResult['error'],
                    'estado_nit' => null,
                ], 422);
            }
            $siatUrl = $qrResult['url'];
        }

        // ─── 3. Consult SIAT with the extracted URL ─────────────────────────────
        $siatResult = $siatService->verificar(
            $siatUrl,
            $docente->ci,
            $docente->nombre . ' ' . $docente->apellidos
        );

        // ─── 4. Determine final NIT state based on SIAT response ────────────────
        if (!$siatResult['conectado']) {
            $errorType = $siatResult['error_type'] ?? 'UNKNOWN';

            if ($errorType === 'SIAT_DOWN') {
                // SIAT is officially down or maintenance -> save document, mark as PENDIENTE
                $estadoNit = self::ESTADO_PENDIENTE;
                $mensaje   = '⚠️ ' . ($siatResult['error'] ?? 'El servidor del SIAT no está disponible temporalmente.') . '<br><br>Su documento ha sido guardado y su estado queda como <strong>Verificación Pendiente</strong>. Podrá subir su factura, y un administrador aprobará su NIT manualmente.';
                $httpCode  = 200;
            } else {
                // Network issue, slow loading, or unknown crash: reject and ask to retry
                Storage::disk('public')->delete($path);
                $path      = null;
                $siatUrl   = null;
                $estadoNit = null;
                
                // If the error is UNKNOWN (e.g. Python crash, null output), show a generic friendly message
                if ($errorType === 'UNKNOWN') {
                    $errorMsg = 'No se pudo completar la verificación por un problema de conexión temporal. Por favor, intente nuevamente.';
                } else {
                    $errorMsg = $siatResult['error'] ?? 'Ocurrió un error al verificar su NIT. Intente nuevamente.';
                }

                $mensaje  = '❌ ' . $errorMsg;
                $httpCode = 422;
            }
        } elseif (empty($siatResult['actividades']) && empty($siatResult['nit_extraido'])) {
            // SIAT online but page is an SPA or protected, could not read contents automatically
            $estadoNit = self::ESTADO_PENDIENTE;
            $mensaje   = '⚠️ Hemos conectado con el SIAT mediante el QR, pero su sistema actualizó y bloqueó la lectura automática de las actividades. Su documento queda como <strong>Verificación Pendiente</strong> y puede continuar con normalidad. Un administrador validará su QR manualmente.';
            $httpCode  = 200;
        } elseif (!$siatResult['actividad_docencia_vigente']) {
            // SIAT online, we read activities, but Docencia activity is NOT vigente → INVALIDO, reject
            // Delete the file since we don't need it (SIAT confirms the issue)
            Storage::disk('public')->delete($path);
            $path      = null;
            $siatUrl   = null;
            $estadoNit = null;

            $actividadesTexto = '';
            if (!empty($siatResult['actividades'])) {
                $actividadesTexto = ' Actividades encontradas: ' . implode(', ', array_column($siatResult['actividades'], 'descripcion'));
            }

            $mensaje  = '❌ Su NIT no cuenta con la actividad económica de <strong>Docencia</strong> vigente en Impuestos Nacionales.' . $actividadesTexto . ' Regularice su situación en el SIAT antes de intentar subir una factura.';
            $httpCode = 422;
        } else {
            // SIAT online and Docencia activity IS vigente → Check if names match
            $nombreDocenteNormalizado = $docente->nombre . ' ' . $docente->apellidos;
            $nombreSiat = $siatResult['razon_social'];
            
            if (!$this->nombresCoinciden($nombreSiat, $nombreDocenteNormalizado)) {
                // Deny verification due to identity mismatch
                Storage::disk('public')->delete($path);
                $path      = null;
                $siatUrl   = null;
                $estadoNit = null;
                
                $mensaje  = '❌ El documento del SIAT pertenece a <strong>' . ($nombreSiat ?? 'otra persona') . '</strong>, lo cual no coincide con el nombre del docente (<strong>' . $nombreDocenteNormalizado . '</strong>). Por favor suba su propio documento.';
                $httpCode = 422;
            } else {
                // All good
                $estadoNit = self::ESTADO_VERIFICADO;
                $actividad = $siatResult['actividad_docencia'];
                $mensaje   = '✅ NIT verificado correctamente. Actividad de Docencia vigente: <strong>' . ($actividad['descripcion'] ?? 'Docencia') . '</strong>. Ya puede subir su factura.';
                $httpCode  = 200;
            }
        }

        // ─── 5. Update docente record ────────────────────────────────────────────
        $updateData = [
            'estado_nit'                 => $estadoNit,
            'ultima_verificacion_nit'    => now(),
        ];

        if ($path) {
            // Delete old NIT document if there was one
            if ($docente->nit_documento_path) {
                Storage::disk('public')->delete($docente->nit_documento_path);
            }
            $updateData['nit_documento_path']    = $path;
            $updateData['enlace_verificacion_nit'] = $siatUrl;
        }

        if ($siatResult['nit_extraido']) {
            $updateData['nit'] = $siatResult['nit_extraido'];
        }

        $docente->update($updateData);

        return response()->json([
            'message'                    => $mensaje,
            'estado_nit'                 => $estadoNit,
            'actividad_docencia_vigente' => $siatResult['actividad_docencia_vigente'],
            'actividad_docencia'         => $siatResult['actividad_docencia'] ?? null,
            'conectado'                  => $siatResult['conectado'],
        ], $httpCode);
    }

    /**
     * POST /api/docentes/{docente}/reintentar-verificacion
     *
     * Admin endpoint (auth required).
     * Re-consults the SIAT using the stored URL for a PENDIENTE docente.
     */
    public function reintentarVerificacion(Docente $docente)
    {
        if (!$docente->enlace_verificacion_nit) {
            return response()->json([
                'message' => 'Este docente no tiene un enlace de verificación guardado. Debe subir el documento NIT primero.',
            ], 400);
        }

        $siatService = new SiatVerificadorService();
        $siatResult  = $siatService->verificar(
            $docente->enlace_verificacion_nit,
            $docente->ci,
            $docente->nombre . ' ' . $docente->apellidos
        );

        if (!$siatResult['conectado']) {
            return response()->json([
                'message'    => 'El servidor de Impuestos Nacionales sigue sin responder. Por favor intente más tarde o use la aprobación manual.',
                'estado_nit' => $docente->estado_nit,
                'conectado'  => false,
            ]);
        }

        if ($siatResult['actividad_docencia_vigente']) {
            $docente->update([
                'estado_nit'              => self::ESTADO_VERIFICADO,
                'ultima_verificacion_nit' => now(),
            ]);
            return response()->json([
                'message'    => '✅ NIT verificado correctamente. Actividad de Docencia vigente.',
                'estado_nit' => self::ESTADO_VERIFICADO,
                'conectado'  => true,
            ]);
        } else {
            $docente->update([
                'estado_nit'              => self::ESTADO_INVALIDO,
                'ultima_verificacion_nit' => now(),
            ]);
            return response()->json([
                'message'    => '❌ El NIT del docente no tiene actividad de Docencia vigente según el SIAT.',
                'estado_nit' => self::ESTADO_INVALIDO,
                'conectado'  => true,
            ]);
        }
    }

    /**
     * POST /api/docentes/{docente}/verificar-nit-manual
     *
     * Admin endpoint (auth required).
     * Allows admin to manually approve or invalidate a docente's NIT.
     * Used when SIAT is offline and admin reviews the document visually.
     */
    public function verificarNitManual(Request $request, Docente $docente)
    {
        $request->validate([
            'estado_nit' => 'required|in:VERIFICADO,INVALIDO',
        ]);

        $docente->update([
            'estado_nit'              => $request->estado_nit,
            'ultima_verificacion_nit' => now(),
        ]);

        $mensaje = $request->estado_nit === self::ESTADO_VERIFICADO
            ? '✅ NIT del docente aprobado manualmente.'
            : '❌ NIT del docente marcado como inválido manualmente.';

        return response()->json([
            'message'    => $mensaje,
            'estado_nit' => $request->estado_nit,
            'docente'    => $docente,
        ]);
    }

    /**
     * Compara si el nombre devuelto por el SIAT pertenece al mismo Docente registrado.
     * Flexibiliza el orden de los apellidos/nombres.
     */
    private function nombresCoinciden($nombreSiat, $nombreDocente)
    {
        if (!$nombreSiat || !$nombreDocente) return false;
        
        $unwanted_array = ['Š'=>'S', 'š'=>'s', 'Ž'=>'Z', 'ž'=>'z', 'À'=>'A', 'Á'=>'A', 'Â'=>'A', 'Ã'=>'A', 'Ä'=>'A', 'Å'=>'A', 'Æ'=>'A', 'Ç'=>'C', 'È'=>'E', 'É'=>'E',
                            'Ê'=>'E', 'Ë'=>'E', 'Ì'=>'I', 'Í'=>'I', 'Î'=>'I', 'Ï'=>'I', 'Ñ'=>'N', 'Ò'=>'O', 'Ó'=>'O', 'Ô'=>'O', 'Õ'=>'O', 'Ö'=>'O', 'Ø'=>'O', 'Ù'=>'U',
                            'Ú'=>'U', 'Û'=>'U', 'Ü'=>'U', 'Ý'=>'Y', 'Þ'=>'B', 'ß'=>'Ss', 'à'=>'A', 'á'=>'A', 'â'=>'A', 'ã'=>'A', 'ä'=>'A', 'å'=>'A', 'æ'=>'A', 'ç'=>'C',
                            'è'=>'E', 'é'=>'E', 'ê'=>'E', 'ë'=>'E', 'ì'=>'I', 'í'=>'I', 'î'=>'I', 'ï'=>'I', 'ð'=>'O', 'ñ'=>'N', 'ò'=>'O', 'ó'=>'O', 'ô'=>'O', 'õ'=>'O',
                            'ö'=>'O', 'ø'=>'O', 'ù'=>'U', 'ú'=>'U', 'û'=>'U', 'ü'=>'U', 'ý'=>'Y', 'þ'=>'B', 'ÿ'=>'Y' ];
        
        $cleanString = function($string) use ($unwanted_array) {
            $string = strtoupper($string);
            $string = strtr($string, $unwanted_array);
            return preg_replace('/[^A-Z0-9\s]/', '', $string);
        };
        
        $wordsDocente = explode(' ', $cleanString($nombreDocente));
        $wordsSiat = $cleanString($nombreSiat);
        
        $matches = 0;
        foreach($wordsDocente as $word) {
            if (strlen($word) > 2 && strpos($wordsSiat, $word) !== false) {
                $matches++;
            }
        }
        
        return $matches >= 2;
    }
}
