<?php
// Asistente de demostración del concepto /tyris: responde sobre Tyris Tech con lo que publica su web (conocimiento.php
// + web-tyris.php). Reutiliza la clave, los límites y el guardado de conversaciones del clon
// (../_lib/conversaciones.php y config-chat.php).
// No es un chat oficial de Tyris: lo dice el propio asistente y la página.

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');

require __DIR__ . '/../_lib/conversaciones.php';

function responder(int $codigo, array $datos): void {
    http_response_code($codigo);
    echo json_encode($datos, JSON_UNESCAPED_UNICODE);
    exit;
}

const FALLO = 'Ahora mismo no puedo responder. Para hablar con Tyris: info@tyris-software.com o +34 961 152 302.';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') responder(405, ['ok' => false, 'error' => 'Método no permitido']);

$config = null;
foreach ([dirname(__DIR__, 2) . '/config-chat.php', __DIR__ . '/../_lib/config-chat.php'] as $ruta) {
    if (is_file($ruta)) { $config = require $ruta; break; }
}
if (!is_array($config) || empty($config['clave'])) responder(503, ['ok' => false, 'respuesta' => FALLO]);

enviarConversacionesParadas();

// --- Entrada: solo texto plano, como en chat.php -------------------------------
$entrada = json_decode((string)file_get_contents('php://input'), true);
$id = idConversacion($entrada['id'] ?? '');
if ($id === null) responder(400, ['ok' => false, 'error' => 'Conversación no válida']);
$historial = is_array($entrada['mensajes'] ?? null) ? $entrada['mensajes'] : [];
if (count($historial) > 16) {
    responder(200, ['ok' => true, 'respuesta' => 'Esta demo corta las conversaciones largas. Para seguir, escribid a info@tyris-software.com, o a Ronald en ronaldherrera.es si es sobre el concepto.']);
}
$mensajes = [];
foreach ($historial as $m) {
    $texto = trim(mb_substr(strip_tags((string)($m['texto'] ?? '')), 0, 800));
    if ($texto !== '') $mensajes[] = ['role' => ($m['rol'] ?? '') === 'asistente' ? 'assistant' : 'user', 'content' => $texto];
}
while ($mensajes && $mensajes[0]['role'] !== 'user') array_shift($mensajes);
if (!$mensajes || end($mensajes)['role'] !== 'user') responder(400, ['ok' => false, 'error' => 'Mensaje vacío']);

// --- Límites de gasto: compartidos con el clon -----------------------------------
if (!contador('ip-' . ($_SERVER['REMOTE_ADDR'] ?? 'desconocida'), 3600, (int)($config['mensajes_por_hora'] ?? 30))) {
    responder(429, ['ok' => true, 'respuesta' => 'Demasiados mensajes seguidos. Prueba dentro de un rato.']);
}
if (!contador('dia-' . date('Y-m-d'), 86400, (int)($config['tope_diario'] ?? 300))) {
    responder(429, ['ok' => true, 'respuesta' => FALLO]);
}

// --- Llamada a Claude ----------------------------------------------------------------
// Directa por cURL (sin el SDK de _lib/vendor): una sola petición, sin herramientas. El conocimiento (~64 KB, todo el
// texto de tyris.tech) va cacheado, así que cada pregunta solo paga lo nuevo.
$peticion = curl_init('https://api.anthropic.com/v1/messages');
curl_setopt_array($peticion, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 40,
    CURLOPT_HTTPHEADER => ['content-type: application/json', 'anthropic-version: 2023-06-01', 'x-api-key: ' . $config['clave']],
    CURLOPT_POSTFIELDS => json_encode([
        'model' => $config['modelo'] ?? 'claude-haiku-5-5',
        'max_tokens' => 900,
        // Sin pensar antes de responder (como chat.php): si no, el razonamiento se come los tokens y corta la respuesta
        'thinking' => ['type' => 'disabled'],
        'output_config' => ['effort' => 'low'],
        'system' => [['type' => 'text', 'text' => require __DIR__ . '/conocimiento.php', 'cache_control' => ['type' => 'ephemeral']]],
        'messages' => $mensajes,
    ], JSON_UNESCAPED_UNICODE),
]);
$cuerpo = curl_exec($peticion);
$codigo = curl_getinfo($peticion, CURLINFO_HTTP_CODE);
$error = curl_error($peticion);
curl_close($peticion);

$datos = is_string($cuerpo) ? json_decode($cuerpo, true) : null;
if ($codigo !== 200 || !is_array($datos)) {
    registrar('Asistente /tyris: HTTP ' . $codigo . ' ' . ($error ?: mb_substr((string)$cuerpo, 0, 300)));
    responder(200, ['ok' => true, 'respuesta' => FALLO]);
}
$texto = '';
foreach ($datos['content'] ?? [] as $bloque) {
    if (($bloque['type'] ?? '') === 'text') $texto .= $bloque['text'];
}
$texto = trim($texto) ?: FALLO;
guardarConversacion($id, $mensajes, $texto, '/tyris');
responder(200, ['ok' => true, 'respuesta' => $texto]);
