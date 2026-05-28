<?php
use Swoole\Http\Server;
use Swoole\Http\Request;
use Swoole\Http\Response;

$server = new Server("0.0.0.0", 8080);

// Set document root and enable static file serving so Swoole can serve CSS, JS, images, etc.
$server->set([
    'document_root' => __DIR__,
    'enable_static_handler' => true,
    'static_handler_locations' => ['/theme', '/pix', '/lib', '/pluginfile.php'],
]);

$server->on("start", function (Server $server) {
    echo "Swoole HTTP server is started at http://0.0.0.0:8080\n";
});

$server->on("request", function (Request $request, Response $response) {
    $uri = $request->server['request_uri'];
    
    // Default to index.php if requesting directory
    if ($uri === '/' || substr($uri, -1) === '/') {
        $uri .= 'index.php';
    }
    
    $script_file = __DIR__ . $uri;
    
    // Check if the requested PHP file exists
    if (!file_exists($script_file) || !is_file($script_file) || pathinfo($script_file, PATHINFO_EXTENSION) !== 'php') {
        $response->status(404);
        $response->end("File not found: " . htmlspecialchars($uri));
        return;
    }
    
    // Backup current environment and globals
    $old_server = $_SERVER;
    $old_get = $_GET;
    $old_post = $_POST;
    $old_files = $_FILES;
    $old_cookie = $_COOKIE;
    
    // Setup superglobals for this specific request
    $_GET = $request->get ?? [];
    $_POST = $request->post ?? [];
    $_COOKIE = $request->cookie ?? [];
    $_FILES = $request->files ?? [];
    
    // Build $_SERVER
    $_SERVER = [];
    foreach ($request->server as $key => $value) {
        $_SERVER[strtoupper($key)] = $value;
    }
    foreach ($request->header as $key => $value) {
        $header_key = 'HTTP_' . strtoupper(str_replace('-', '_', $key));
        $_SERVER[$header_key] = $value;
    }
    
    // Set typical CGI variables
    $_SERVER['SCRIPT_FILENAME'] = $script_file;
    $_SERVER['SCRIPT_NAME'] = $uri;
    $_SERVER['PHP_SELF'] = $uri;
    $_SERVER['DOCUMENT_ROOT'] = __DIR__;
    
    // Capture output
    ob_start();
    try {
        // Run the PHP script
        include $script_file;
        $output = ob_get_clean();
    } catch (\Throwable $e) {
        ob_end_clean();
        $response->status(500);
        $response->end("Execution error: " . $e->getMessage() . "\n" . $e->getTraceAsString());
        return;
    }
    
    // Send headers set by PHP header()
    foreach (headers_list() as $header) {
        if (strpos($header, ':') !== false) {
            list($key, $value) = explode(':', $header, 2);
            $response->header(trim($key), trim($value));
        }
    }
    
    // Clear headers so they don't leak to the next request
    if (function_exists('header_remove')) {
        header_remove();
    }
    
    // Restore original state to prevent leakage
    $_SERVER = $old_server;
    $_GET = $old_get;
    $_POST = $old_post;
    $_FILES = $old_files;
    $_COOKIE = $old_cookie;
    
    $response->end($output);
});

$server->start();
