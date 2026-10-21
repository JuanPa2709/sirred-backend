<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * SiatVerificadorService
 *
 * Consults the official SIAT (Bolivia's Impuestos Nacionales) website
 * using the URL extracted from the NIT document QR code.
 *
 * It verifies:
 * 1. The contributor's NIT and name/razon social
 * 2. The contributor's overall status (ACTIVO)
 * 3. That at least one economic activity is related to DOCENCIA and is VIGENTE
 */
class SiatVerificadorService
{
    // Timeout in seconds for the HTTP request to SIAT
    const TIMEOUT_SECONDS = 10;

    // Keywords to detect a Docencia-related economic activity
    const DOCENCIA_KEYWORDS = [
        'DOCENCIA',
        'ENSEÑANZA',
        'ENSENANZA',
        'EDUCACION',
        'EDUCACIÓN',
        'UNIVERSITARIA',
        'PEDAGOGICA',
        'PEDAGÓGICA',
        'CAPACITACION',
        'CAPACITACIÓN',
        '853000', // Código CAEB para Docencia Universitaria
        '851000',
        '852000',
        '854000',
        '855000',
        // TEMPORAL PARA PRUEBAS:
        /*'CONSULTOR',
        'SERVICIOS',
        'PROFESIONAL',
        'TECNICO',
        'TÉCNICO',*/
    ];

    /**
     * Consults the SIAT verification page and returns structured verification data.
     *
     * @param string $siatUrl  The URL extracted from the QR code
     * @param string $ciDocente CI of the teacher for cross-validation
     * @param string $nombreDocente Full name of the teacher for cross-validation
     *
     * @return array {
     *   'conectado'                 => bool,   // Was SIAT reachable?
     *   'actividad_docencia_vigente'=> bool,   // Is a docencia activity VIGENTE?
     *   'contribuyente_activo'      => bool,   // Is the NIT status ACTIVO?
     *   'nit_extraido'             => string|null,
     *   'razon_social'             => string|null,
     *   'actividades'              => array,   // All activities found
     *   'actividad_docencia'       => array|null, // The matching docencia activity
     *   'error'                    => string|null,
     * }
     */
    public function verificar(string $siatUrl, string $ciDocente = '', string $nombreDocente = ''): array
    {
        $defaultResult = [
            'conectado'                  => false,
            'actividad_docencia_vigente' => false,
            'contribuyente_activo'       => false,
            'nit_extraido'              => null,
            'razon_social'              => null,
            'actividades'               => [],
            'actividad_docencia'        => null,
            'error'                      => null,
            'error_type'                 => null,
        ];

        try {
            // Extract UUID from $siatUrl
            if (preg_match('/([a-f0-9\-]{36})/', $siatUrl, $matches)) {
                $uuid = $matches[1];
            } else {
                return array_merge($defaultResult, [
                    'error' => 'URL de SIAT inválida, no contiene un identificador UUID.'
                ]);
            }

            $scriptPath = base_path('scripts/verificar_siat.py');
            // Supress stderr to avoid undetected_chromedriver deallocator errors in Windows
            $command = "C:/Python314/python.exe " . escapeshellarg($scriptPath) . " " . escapeshellarg($uuid) . " 2>nul";
            
            $output = shell_exec($command);
            
            if ($output === null) {
                \Log::error("SIAT Python script returned null");
                return array_merge($defaultResult, [
                    'error' => 'El comando de python falló o devolvió null'
                ]);
            }

            \Log::info("SIAT Python output (first 200 chars): " . substr($output, 0, 200));
            
            $json = json_decode($output, true);
            if (!$json || isset($json['error_type']) || isset($json['error'])) {
                \Log::error("SIAT Python script error or invalid JSON: " . $output);
                return array_merge($defaultResult, [
                    'error' => $json['message'] ?? $json['error'] ?? 'No se pudo extraer la información del SIAT.',
                    'error_type' => $json['error_type'] ?? 'UNKNOWN'
                ]);
            }

            $html = $json['html'];
            return $this->parseHtml($html, $defaultResult);

        } catch (\Throwable $e) {
            Log::error('Error inesperado al verificar NIT en SIAT via Python', ['error' => $e->getMessage()]);
            return array_merge($defaultResult, [
                'error' => 'Error interno al consultar Impuestos Nacionales localmente: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * Parses the SIAT HTML response to extract contributor and activity data.
     */
    private function parseHtml(string $html, array $result): array
    {
        $result['conectado'] = true;

        // ─── Extract NIT ─────────────────────────────────────────────────────────
        // The NIT appears as a large number on the page, typically in an <h2> or similar
        if (preg_match('/\b(\d{8,13})\b/', $html, $nitMatch)) {
            $result['nit_extraido'] = $nitMatch[1];
        }

        // ─── Extract Razón Social / Name ─────────────────────────────────────────
        // Look for "NOMBRE / RAZÓN SOCIAL" label and grab the following text
        if (preg_match('/NOMBRE\s*\/\s*RAZ[ÓO]N\s*SOCIAL.*?<[^>]*>\s*([^<]+)/ius', $html, $nameMatch)) {
            $result['razon_social'] = trim(strip_tags($nameMatch[1]));
        }

        // ─── Extract Estado Contribuyente ────────────────────────────────────────
        if (preg_match('/ESTADO\s*CONTRIBUYENTE.*?<[^>]*>\s*([A-ZÁÉÍÓÚÑ\s]+)\s*</ius', $html, $estadoMatch)) {
            $estado = strtoupper(trim($estadoMatch[1]));
            $result['contribuyente_activo'] = ($estado === 'ACTIVO');
        } elseif (stripos($html, 'ACTIVO') !== false) {
            // Fallback: look for the word ACTIVO in the page
            $result['contribuyente_activo'] = true;
        }

        // ─── Extract Economic Activities ─────────────────────────────────────────
        // Activities are typically in table rows. We look for rows containing
        // a code, a description, and a status (VIGENTE / NO VIGENTE)
        $activities = [];

        // Pattern: rows in an HTML table with activity code, name, and state
        preg_match_all(
            '/<tr[^>]*>.*?<td[^>]*>(\d{4,7})<\/td>.*?<td[^>]*>([^<]+)<\/td>.*?<td[^>]*>(VIGENTE|NO VIGENTE|SUSPENDIDA?)<\/td>.*?<\/tr>/isu',
            $html,
            $activityMatches,
            PREG_SET_ORDER
        );

        foreach ($activityMatches as $match) {
            $activities[] = [
                'codigo'      => trim($match[1]),
                'descripcion' => trim($match[2]),
                'estado'      => strtoupper(trim($match[3])),
            ];
        }

        // If table regex didn't catch activities, try a more lenient approach
        if (empty($activities)) {
            $activities = $this->parseActivitiesFallback($html);
        }

        $result['actividades'] = $activities;

        // ─── Detect Docencia Activity ─────────────────────────────────────────────
        $docenciaFound = false;
        foreach ($activities as $activity) {
            if ($this->isDocenciaActivity($activity)) {
                $docenciaFound = true;
                $result['actividad_docencia'] = $activity;
                if (strtoupper($activity['estado']) === 'VIGENTE') {
                    $result['actividad_docencia_vigente'] = true;
                }
                break;
            }
        }

        // Si la tabla no contenía docencia, buscar en texto plano (por si la actividad primaria está fuera de tabla)
        if (!$docenciaFound) {
            $fallbackActivities = $this->parseActivitiesFallback($html);
            if (!empty($fallbackActivities)) {
                $activities = array_merge($activities, $fallbackActivities);
                $result['actividades'] = $activities;
                $result['actividad_docencia'] = $fallbackActivities[0];
                if (strtoupper($fallbackActivities[0]['estado']) === 'VIGENTE') {
                    $result['actividad_docencia_vigente'] = true;
                }
            }
        }

        return $result;
    }

    /**
     * Fallback activity parser: uses keyword search when table parsing fails.
     * Looks for blocks of text containing activity descriptions near "VIGENTE" strings.
     */
    private function parseActivitiesFallback(string $html): array
    {
        $activities = [];
        $plainText  = strtoupper(strip_tags($html));

        foreach (self::DOCENCIA_KEYWORDS as $keyword) {
            if (strpos($plainText, $keyword) !== false) {
                // If keyword found, check if VIGENTE is nearby (within ~500 chars)
                $pos = strpos($plainText, $keyword);
                $context = substr($plainText, max(0, $pos - 100), 600);
                $estado = (strpos($context, 'VIGENTE') !== false) ? 'VIGENTE' : 'DESCONOCIDO';

                $activities[] = [
                    'codigo'      => '000000',
                    'descripcion' => $keyword . ' (detectado por coincidencia)',
                    'estado'      => $estado,
                ];
                break;
            }
        }

        return $activities;
    }

    /**
     * Determines if an activity is related to Docencia / teaching.
     */
    private function isDocenciaActivity(array $activity): bool
    {
        $descripcion = strtoupper($activity['descripcion'] ?? '');
        $codigo      = $activity['codigo'] ?? '';

        foreach (self::DOCENCIA_KEYWORDS as $keyword) {
            if (strpos($descripcion, $keyword) !== false || $codigo === $keyword) {
                return true;
            }
        }

        return false;
    }
}
