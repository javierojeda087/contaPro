<?php
namespace App\Services;

/**
 * Cliente PHP del microservicio de emisión SIFEN (sifen-api).
 * El microservicio es un proyecto independiente: https://github.com/javierojeda087/api-sifen
 */
class SifenClientService {

    private const DEFAULT_API_URL = 'http://127.0.0.1:8085/api/v1/sifen';

    /** Estado que devuelve sifen-api cuando no hubo envío real a SIFEN (solo TEST sin certificado). */
    public const ESTADO_SIMULADO = 'SIMULADO';

    public static function getApiBaseUrl(?string $customUrl = null): string {
        if ($customUrl !== null && trim($customUrl) !== '') {
            $u = rtrim(trim($customUrl), '/');
            if (!str_ends_with($u, '/api/v1/sifen')) {
                if (!str_contains($u, '/api/')) {
                    $u .= '/api/v1/sifen';
                }
            }
            return $u;
        }
        $envUrl = getenv('SIFEN_API_URL') ?: ($_ENV['SIFEN_API_URL'] ?? '');
        if ($envUrl !== '') {
            return rtrim($envUrl, '/');
        }
        return self::DEFAULT_API_URL;
    }

    /**
     * Clave compartida con sifen-api. Es obligatoria y no tiene valor por defecto:
     * se define con la variable de entorno SIFEN_API_KEY o en config/sifen.local.php (fuera de git).
     */
    public static function getApiKey(): ?string {
        $key = getenv('SIFEN_API_KEY') ?: ($_ENV['SIFEN_API_KEY'] ?? '');
        if ($key === '') {
            $local = dirname(__DIR__, 2) . '/config/sifen.local.php';
            if (is_file($local)) {
                $cfg = require $local;
                $key = is_array($cfg) ? (string)($cfg['api_key'] ?? '') : '';
            }
        }
        $key = trim((string)$key);
        return $key !== '' ? $key : null;
    }

    private static function errorConfiguracion(): array {
        $msg = 'Falta configurar la clave del servicio SIFEN (SIFEN_API_KEY). No se envió nada a SIFEN.';
        return [
            'status'           => 'error',
            'estadoSifen'      => 'ERROR',
            'codigoRespuesta'  => 'CONFIG',
            'message'          => $msg,
            'mensajeRespuesta' => $msg,
        ];
    }

    private static function errorServicio(string $detalle, string $accion): array {
        $msg = "El servicio SIFEN no respondió ({$detalle}). {$accion}";
        return [
            'status'           => 'error',
            'estadoSifen'      => 'ERROR',
            'codigoRespuesta'  => 'SERVICIO_NO_DISPONIBLE',
            'message'          => $msg,
            'mensajeRespuesta' => $msg,
        ];
    }

    /**
     * Verifica la conexión con el microservicio Java Spring Boot (sifen-api).
     */
    public static function healthCheck(?string $customApiUrl = null): array {
        $baseUrl = self::getApiBaseUrl($customApiUrl);
        $res = self::httpRequest('GET', $baseUrl . '/health', null, 4);
        $online = $res !== null && ($res['status'] ?? '') === 'UP';
        return [
            'status'       => 'success',
            'online'       => $online,
            'claveOk'      => self::getApiKey() !== null,
            'endpoint'     => $baseUrl,
            'service'      => $res['service'] ?? 'ContaPro SIFEN API (Java Spring Boot)',
            'sifenVersion' => $res['sifenVersion'] ?? '150',
            'timestamp'    => $res['timestamp'] ?? date('c'),
            'modo'         => $online ? 'MICROSERVICIO_JAVA_ACTIVO' : 'SIN_SERVICIO',
            'message'      => $online
                ? 'Servicio SIFEN disponible.'
                : 'El microservicio SIFEN no respondió en ' . $baseUrl . '. No se pueden emitir documentos electrónicos hasta que esté disponible.',
        ];
    }

    /**
     * Emite un Documento Electrónico (DE v150) a través del microservicio Java sifen-api.
     * Si el servicio no está disponible NO se genera nada localmente: el comprobante queda sin emitir
     * para reintentarlo, y así nunca existen dos CDC distintos para el mismo número.
     */
    public static function emitirDocumento(array $payload, ?string $customApiUrl = null): array {
        if (self::getApiKey() === null) {
            return self::errorConfiguracion();
        }
        $baseUrl = self::getApiBaseUrl($customApiUrl);
        $error = '';
        $apiResp = self::httpRequest('POST', $baseUrl . '/emitir', $payload, 40, $error);
        if (!is_array($apiResp) || !isset($apiResp['status'])) {
            return self::errorServicio($error ?: 'sin respuesta', 'El comprobante quedó guardado sin emitir; reintente la emisión más tarde.');
        }
        if (($apiResp['status'] ?? '') === 'success' && empty($apiResp['cdc'])) {
            return self::errorServicio('respuesta sin CDC', 'El comprobante quedó guardado sin emitir.');
        }
        $apiResp['message'] = $apiResp['message'] ?? ($apiResp['mensajeRespuesta'] ?? '');
        $apiResp['origenMotor'] = 'JAVA_SPRING_BOOT';
        return $apiResp;
    }

    /**
     * Envía un Evento de Cancelación (tipo 1) a SIFEN a través del microservicio sifen-api.
     * Si el servicio no responde se devuelve error: nunca se informa una cancelación que no ocurrió.
     */
    public static function cancelarDocumento(array $payload, ?string $customApiUrl = null): array {
        return self::enviarEvento('/evento/cancelar', $payload, $customApiUrl, 'La cancelación no se realizó.');
    }

    /**
     * Envía un Evento de Inutilización de Numeración (tipo 2) a SIFEN a través del microservicio sifen-api.
     */
    public static function inutilizarNumeracion(array $payload, ?string $customApiUrl = null): array {
        return self::enviarEvento('/evento/inutilizar', $payload, $customApiUrl, 'La inutilización no se realizó.');
    }

    private static function enviarEvento(string $ruta, array $payload, ?string $customApiUrl, string $accion): array {
        if (self::getApiKey() === null) {
            return self::errorConfiguracion();
        }
        $baseUrl = self::getApiBaseUrl($customApiUrl);
        $error = '';
        $apiResp = self::httpRequest('POST', $baseUrl . $ruta, $payload, 30, $error);
        if (is_array($apiResp) && isset($apiResp['status'])) {
            return $apiResp;
        }
        return self::errorServicio($error ?: 'sin respuesta', $accion);
    }

    /**
     * Indica si SIFEN aceptó realmente un evento (cancelación/inutilización).
     * Un evento simulado solo se acepta fuera de producción.
     */
    public static function eventoAceptado(array $res, ?string $ambiente): bool {
        if (($res['status'] ?? '') !== 'success') {
            return false;
        }
        $estado = strtoupper(trim((string)($res['estadoEvento'] ?? '')));
        if ($estado === self::ESTADO_SIMULADO) {
            return !self::esProduccion($ambiente);
        }
        $codigo = trim((string)($res['codigoRespuesta'] ?? ''));
        return str_contains($estado, 'APROB') || $codigo === '0600';
    }

    public static function esProduccion(?string $ambiente): bool {
        $a = strtoupper(trim((string)$ambiente));
        return $a === 'PROD' || $a === 'PRODUCCION';
    }

    /**
     * Alias compatible con llamadas previas.
     */
    public static function queryByCdc(?string $cdcInput): array {
        return self::consultarCdc($cdcInput);
    }

    /**
     * Consulta y decodifica un CDC de 44 dígitos o una URL completa de QR de SIFEN.
     */
    public static function consultarCdc(?string $cdcOrQrInput, ?array $empresaCreds = null): array {
        $rawInput = trim((string)$cdcOrQrInput);
        $qrExtra = [];

        // Si el usuario pegó o escaneó una URL completa de QR de SIFEN, extraer CDC y montos del QR
        if (str_contains($rawInput, 'Id=') || str_contains($rawInput, 'cdc=') || str_contains($rawInput, 'http')) {
            $queryStr = parse_url($rawInput, PHP_URL_QUERY) ?: $rawInput;
            parse_str($queryStr, $qParams);
            if (!empty($qParams['Id'])) {
                $rawInput = (string)$qParams['Id'];
            } elseif (!empty($qParams['cdc'])) {
                $rawInput = (string)$qParams['cdc'];
            } elseif (preg_match('/([0-9]{44})/', $rawInput, $mCdc)) {
                $rawInput = $mCdc[1];
            }
            if (!empty($qParams['dTotGralOpe']) && is_numeric($qParams['dTotGralOpe'])) {
                $qrExtra['totalOperacion'] = (float)$qParams['dTotGralOpe'];
            }
            if (!empty($qParams['dTotIVA']) && is_numeric($qParams['dTotIVA'])) {
                $qrExtra['totalIva'] = (float)$qParams['dTotIVA'];
            }
            if (!empty($qParams['dRucRec'])) {
                $qrExtra['rucReceptor'] = (string)$qParams['dRucRec'];
            }
        }

        $cdc = preg_replace('/\D/', '', $rawInput);

        $resp = [
            'status'          => 'error',
            'valido'          => false,
            'cdc'             => $cdc,
            'cdcFormateado'   => self::formatearCdc($cdc),
            'codigoTipoDoc'   => '01',
            'tipoDoc'         => 'Factura',
            'tipoTimbrado'    => 'Electrónico',
            'nroTimbrado'     => '',
            'establecimiento' => '001',
            'puntoExpedicion' => '001',
            'numeroDocumento' => '',
            'nroFactura'      => '',
            'fechaFactura'    => '',
            'nombre'          => '',
            'ruc'             => '',
            'totalOperacion'  => 0,
            'totalIva'        => 0,
            'grav10'          => 0,
            'iva10'           => 0,
            'grav5'           => 0,
            'iva5'            => 0,
            'exentas'         => 0,
            'estadoSifen'     => 'No consultado',
            'moneda'          => 'PYG',
            'message'         => '',
        ];

        if (strlen($cdc) !== 44) {
            $resp['message'] = 'El CDC debe contener exactamente 44 dígitos numéricos.';
            return $resp;
        }

        $base43 = substr($cdc, 0, 43);
        $dvEsperado = self::calcularDvModulo11($base43);
        $dvReal = (int)$cdc[43];

        $tiDe = substr($cdc, 0, 2);
        $rucEm = ltrim(substr($cdc, 2, 8), '0') ?: '0';
        $dvEm = substr($cdc, 10, 1);
        $est = substr($cdc, 11, 3);
        $punExp = substr($cdc, 14, 3);
        $numDoc = substr($cdc, 17, 7);
        $fecStr = substr($cdc, 25, 8);

        $tipos = [
            '01' => 'Factura',
            '04' => 'Autofactura',
            '05' => 'Nota de Crédito',
            '06' => 'Nota de Débito',
            '07' => 'Nota de Remisión',
        ];

        $resp['valido']          = ($dvReal === $dvEsperado);
        $resp['status']          = $resp['valido'] ? 'success' : 'warning';
        $resp['codigoTipoDoc']   = $tiDe;
        $resp['tipoDoc']         = $tipos[$tiDe] ?? 'Factura';
        $resp['ruc']             = $rucEm . '-' . $dvEm;
        $resp['establecimiento'] = $est;
        $resp['puntoExpedicion'] = $punExp;
        $resp['numeroDocumento'] = $numDoc;
        $resp['nroFactura']      = $est . '-' . $punExp . '-' . $numDoc;
        $resp['dvCalculado']     = $dvEsperado;

        if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $fecStr, $m)) {
            $resp['fechaFactura'] = $m[1] . '-' . $m[2] . '-' . $m[3];
        }

        // Aplicar montos si vinieron en la URL del QR
        if (isset($qrExtra['totalOperacion'])) {
            $tot = (float)$qrExtra['totalOperacion'];
            $iva = (float)($qrExtra['totalIva'] ?? round($tot / 11));
            $resp['totalOperacion'] = $tot;
            $resp['totalIva'] = $iva;
            // Estimar grav10 o grav5 a partir de la relación entre Total e IVA
            if ($iva > 0) {
                if (abs($iva - round($tot / 11)) <= 5) {
                    $resp['grav10'] = $tot;
                    $resp['iva10']  = $iva;
                } elseif (abs($iva - round($tot / 21)) <= 5) {
                    $resp['grav5'] = $tot;
                    $resp['iva5']  = $iva;
                } else {
                    $resp['grav10'] = $tot;
                    $resp['iva10']  = $iva;
                }
            } else {
                $resp['exentas'] = $tot;
            }
        }

        // Buscar nombre del emisor vía RUC en base local o DNIT (turuc.com.py)
        try {
            $dnit = PersonaService::consultarRucDnit($resp['ruc']);
            if (!empty($dnit['found']) && !empty($dnit['razonSocial'])) {
                $resp['nombre'] = $dnit['razonSocial'];
            }
        } catch (\Throwable $ignored) {}

        $resp['estadoSifen'] = $resp['valido']
            ? 'CDC Válido (Módulo 11 verificado)'
            : "Dígito verificador no coincide (esperado {$dvEsperado})";
        $resp['message'] = $resp['estadoSifen'];

        // Consultar microservicio Java sifen-api si está activo
        $baseUrl = self::getApiBaseUrl($empresaCreds['sifen_api_url'] ?? null);
        $postBody = [
            'cdc'                 => $cdc,
            'ambiente'            => $empresaCreds['sifen_ambiente'] ?? 'TEST',
            'certificadoBase64'   => $empresaCreds['sifen_certificado_b64'] ?? null,
            'certificadoPassword' => $empresaCreds['sifen_certificado_pass'] ?? null,
        ];
        $apiData = self::httpRequest('POST', $baseUrl . '/consultar-cdc', $postBody, 6);
        if (is_array($apiData)) {
            if (!empty($apiData['razonSocialEmisor'])) {
                $resp['nombre'] = $apiData['razonSocialEmisor'];
            }
            if (!empty($apiData['nroTimbrado'])) {
                $resp['nroTimbrado'] = $apiData['nroTimbrado'];
            }
            if (!empty($apiData['totalOperacion']) && is_numeric($apiData['totalOperacion'])) {
                $resp['totalOperacion'] = (float)$apiData['totalOperacion'];
            }
            if (!empty($apiData['totalIva']) && is_numeric($apiData['totalIva'])) {
                $resp['totalIva'] = (float)$apiData['totalIva'];
            }
            if (!empty($apiData['grav10']) && is_numeric($apiData['grav10'])) {
                $resp['grav10'] = (float)$apiData['grav10'];
                $resp['iva10']  = round($resp['grav10'] / 11);
            }
            if (!empty($apiData['grav5']) && is_numeric($apiData['grav5'])) {
                $resp['grav5'] = (float)$apiData['grav5'];
                $resp['iva5']  = round($resp['grav5'] / 21);
            }
            if (!empty($apiData['exentas']) && is_numeric($apiData['exentas'])) {
                $resp['exentas'] = (float)$apiData['exentas'];
            }
            if (!empty($apiData['mensajeSifen'])) {
                $resp['estadoSifen'] = trim(($apiData['codigoRespuestaSifen'] ?? '') . ' - ' . $apiData['mensajeSifen'], ' -');
            }
        }

        return $resp;
    }

    /**
     * Cálculo oficial del Dígito Verificador Módulo 11 de la DNIT (factores 2..11).
     */
    public static function calcularDvModulo11(string $numero): int {
        $k = 2;
        $total = 0;
        for ($i = strlen($numero) - 1; $i >= 0; $i--) {
            if ($k > 11) $k = 2;
            $total += ((int)$numero[$i]) * $k;
            $k++;
        }
        $resto = $total % 11;
        return ($resto > 1) ? (11 - $resto) : 0;
    }

    public static function formatearCdc(string $cdc): string {
        $clean = preg_replace('/\D/', '', $cdc);
        if (strlen($clean) !== 44) return $cdc;
        return trim(chunk_split($clean, 4, ' '));
    }

    /**
     * Llamada HTTP al microservicio. Devuelve el JSON decodificado o null; en $error deja el motivo.
     * Se verifica el certificado TLS del servidor porque por este canal viajan el .p12 y su contraseña.
     * Solo para desarrollo con certificado autofirmado: SIFEN_API_TLS_INSECURE=1.
     */
    private static function httpRequest(string $method, string $url, ?array $body = null, int $timeoutSec = 10, ?string &$error = null): ?array {
        $error = '';
        $apiKey = self::getApiKey();
        $headers = ['Accept: application/json'];
        if ($apiKey !== null) {
            $headers[] = 'X-API-Key: ' . $apiKey;
        }
        $jsonBody = null;
        if ($body !== null) {
            $jsonBody = json_encode($body, JSON_UNESCAPED_UNICODE);
            $headers[] = 'Content-Type: application/json; charset=utf-8';
        }
        $verificarTls = (getenv('SIFEN_API_TLS_INSECURE') ?: '') !== '1';

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            $opts = [
                CURLOPT_CUSTOMREQUEST  => strtoupper($method),
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => min(5, $timeoutSec),
                CURLOPT_TIMEOUT        => $timeoutSec,
                CURLOPT_SSL_VERIFYPEER => $verificarTls,
                CURLOPT_SSL_VERIFYHOST => $verificarTls ? 2 : 0,
            ];
            if ($jsonBody !== null) {
                $opts[CURLOPT_POSTFIELDS] = $jsonBody;
            }
            curl_setopt_array($ch, $opts);
            $raw = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            curl_close($ch);

            if ($raw === false || $raw === '') {
                $error = $curlErr !== '' ? $curlErr : 'sin respuesta';
                return null;
            }
            if ($code === 401) {
                $error = 'clave SIFEN_API_KEY rechazada por el servicio';
                return null;
            }
            $decoded = json_decode((string)$raw, true);
            if ($code >= 200 && $code < 500 && is_array($decoded)) {
                return $decoded;
            }
            $error = 'HTTP ' . $code;
            return null;
        }

        // Alternativa con file_get_contents si cURL no está activo
        $httpOpts = [
            'method'        => strtoupper($method),
            'header'        => implode("\r\n", $headers),
            'timeout'       => $timeoutSec,
            'ignore_errors' => true,
        ];
        if ($jsonBody !== null) {
            $httpOpts['content'] = $jsonBody;
        }
        $ctx = stream_context_create([
            'http' => $httpOpts,
            'ssl'  => ['verify_peer' => $verificarTls, 'verify_peer_name' => $verificarTls],
        ]);
        $raw = @file_get_contents($url, false, $ctx);
        if (!is_string($raw) || $raw === '') {
            $error = 'sin respuesta';
            return null;
        }
        $statusLine = $http_response_header[0] ?? '';
        if (str_contains($statusLine, ' 401')) {
            $error = 'clave SIFEN_API_KEY rechazada por el servicio';
            return null;
        }
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        $error = 'respuesta no válida';
        return null;
    }
}
