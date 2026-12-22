<?php
/**
 * Endpoint de contacto para hosting por FTP (sin Node/Vercel).
 *
 * Equivalente a api/contacto.js: valida el formulario (campos requeridos,
 * formato de correo, honeypot), verifica el reCAPTCHA contra Google, y envía
 * el correo con mail() de PHP a ventas@conext.com.mx.
 *
 * Configuración requerida: copia config.sample.php a config.php en este mismo
 * directorio y pon ahí el Secret Key real de reCAPTCHA. config.php no se sube
 * a git (ver .gitignore) para no exponer el secreto en el repositorio.
 */

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['estatus' => false, 'message' => 'Método no permitido.']);
    exit;
}

$configFile = __DIR__ . '/config.php';
$recaptchaSecret = null;
if (is_file($configFile)) {
    require $configFile;
    if (defined('RECAPTCHA_SECRET_KEY')) {
        $recaptchaSecret = RECAPTCHA_SECRET_KEY;
    }
}

function responder(bool $estatus, string $mensaje): void {
    echo json_encode(['estatus' => $estatus, 'message' => $mensaje]);
    exit;
}

function campoTexto(string $nombre): string {
    return isset($_POST[$nombre]) ? trim((string) $_POST[$nombre]) : '';
}

$nombre = campoTexto('nombre');
$empresa = campoTexto('empresa');
$correo = campoTexto('correo');
$telefono = campoTexto('telefono');
$producto = campoTexto('producto');
$mensaje = campoTexto('mensaje');
$origen = campoTexto('origen') ?: 'CONEXT LP';
$honeypot = campoTexto('empresa_web');
$recaptchaToken = campoTexto('g-recaptcha-response');

// Honeypot: si un bot llenó este campo oculto, respondemos "éxito" sin hacer nada más.
if ($honeypot !== '') {
    responder(true, 'Gracias, recibimos tu mensaje.');
}

$requeridos = compact('nombre', 'empresa', 'correo', 'telefono', 'producto', 'mensaje');
foreach ($requeridos as $valor) {
    if ($valor === '') {
        responder(false, 'Por favor completa todos los campos requeridos.');
    }
}

if (!filter_var($correo, FILTER_VALIDATE_EMAIL)) {
    responder(false, 'El correo proporcionado no es válido.');
}

function verificarRecaptcha(?string $secret, string $token): bool {
    if (!$secret || $token === '') {
        return false;
    }
    $ch = curl_init('https://www.google.com/recaptcha/api/siteverify');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['secret' => $secret, 'response' => $token]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);
    $respuesta = curl_exec($ch);
    curl_close($ch);
    if ($respuesta === false) {
        return false;
    }
    $data = json_decode($respuesta, true);
    return is_array($data) && !empty($data['success']);
}

if (!verificarRecaptcha($recaptchaSecret, $recaptchaToken)) {
    responder(false, 'No se pudo verificar el reCAPTCHA. Intenta de nuevo.');
}

// Quita saltos de línea de cualquier valor que vaya en un encabezado de correo,
// para evitar inyección de encabezados (header injection).
function limpiarParaEncabezado(string $valor): string {
    return str_replace(["\r", "\n"], '', $valor);
}

$destinatario = 'ventas@conext.com.mx';
$asunto = 'Nuevo contacto desde CONEXT LP: ' . $producto;
$cuerpo = "Origen: {$origen}\n"
    . "Nombre: {$nombre}\n"
    . "Empresa: {$empresa}\n"
    . "Correo: {$correo}\n"
    . "Teléfono: {$telefono}\n"
    . "Producto o material de interés: {$producto}\n\n"
    . "Mensaje:\n{$mensaje}\n";

$dominioHost = limpiarParaEncabezado($_SERVER['SERVER_NAME'] ?? 'conext-lp');
$encabezados = [
    'From: CONEXT LP <no-reply@' . $dominioHost . '>',
    'Reply-To: ' . limpiarParaEncabezado($correo),
    'Content-Type: text/plain; charset=utf-8',
];

$enviado = @mail($destinatario, $asunto, $cuerpo, implode("\r\n", $encabezados));

if (!$enviado) {
    error_log('contacto.php: mail() falló al enviar a ' . $destinatario);
    responder(false, 'No se pudo enviar tu mensaje. Escríbenos directo a ventas@conext.com.mx.');
}

responder(true, 'Gracias, recibimos tu mensaje. Un especialista de CONEXT te contactará a la brevedad.');
