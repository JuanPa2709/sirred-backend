<?php

namespace App\Services;

/**
 * QrSiatExtractorService
 *
 * Reads a QR code from an uploaded NIT document image or PDF
 * and extracts the official SIAT verification URL embedded in it.
 *
 * Supported input: image files (JPG, PNG, GIF, BMP) or PDF (converted to image).
 */
class QrSiatExtractorService
{
    // Official SIAT domains considered valid
    const SIAT_DOMAINS = [
        'siat.impuestos.gob.bo',
        'sirete.impuestos.gob.bo',
        'impuestos.gob.bo',
    ];

    /**
     * Attempts to extract the SIAT URL from a file (image or PDF).
     *
     * @param string $filePath Absolute path to the uploaded file
     * @return array ['success' => bool, 'url' => string|null, 'error' => string|null]
     */
    public function extractUrl(string $filePath): array
    {
        $scriptPath = base_path('scripts/extract_qr.py');
        $command = "C:/Python314/python.exe " . escapeshellarg($scriptPath) . " " . escapeshellarg($filePath) . " 2>nul";
        
        $output = shell_exec($command);
        $url = $output ? trim($output) : null;

        if (!$url) {
            return [
                'success' => false,
                'url'     => null,
                'error'   => 'No se encontró un código QR legible en el documento. Asegúrese de que la imagen o PDF sea claro y el QR esté visible.',
            ];
        }

        // Validate that the URL points to an official SIAT domain
        if (!$this->isSiatUrl($url)) {
            return [
                'success' => false,
                'url'     => null,
                'error'   => 'El código QR detectado no pertenece al Servicio de Impuestos Nacionales de Bolivia (SIAT). Verifique que esté subiendo el Documento de Exhibición de NIT oficial.',
            ];
        }

        return [
            'success' => true,
            'url'     => $url,
            'error'   => null,
        ];
    }



    /**
     * Validates that the extracted URL belongs to an official SIAT domain.
     */
    private function isSiatUrl(string $url): bool
    {
        $parsed = parse_url($url);
        if (!isset($parsed['host'])) {
            return false;
        }

        $host = strtolower($parsed['host']);
        foreach (self::SIAT_DOMAINS as $domain) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                return true;
            }
        }

        return false;
    }
}
